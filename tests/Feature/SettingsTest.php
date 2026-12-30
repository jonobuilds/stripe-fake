<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

// https://docs.stripe.com/api/apps/secret_store Checked in Stripe test mode on 2026-12-28.
it('keeps the secrets of an app', function () {
    $of = stripe()->apps->secrets;
    $about = ['name' => 'token', 'scope' => ['type' => 'account']];
    $of->create($about + ['payload' => 'old']);
    $secret = $of->create($about + ['payload' => 'new']);

    expect(isset($secret->payload))->toBeFalse()
        ->and($of->find($about + ['expand' => ['payload']])->payload)->toBe('new')
        ->and($of->all(['scope' => ['type' => 'account']])->data)->toHaveCount(1)
        ->and($of->deleteWhere($about)->deleted)->toBeTrue()
        ->and(thrownBy(fn () => $of->find($about))->getHttpStatus())->toBe(404);
});

// https://docs.stripe.com/api/billing/alert Checked in Stripe test mode on 2026-12-28.
it('keeps alerts about usage', function () {
    $meter = stripe()->billing->meters->create(['display_name' => 'Calls', 'event_name' => 'calls', 'default_aggregation' => ['formula' => 'sum']])->id;
    $of = stripe()->billing->alerts;
    $alert = $of->create(['alert_type' => 'usage_threshold', 'title' => 'Many calls', Version::isBefore('2024-09-30.acacia') ? 'usage_threshold_config' : 'usage_threshold' => ['gte' => 100, 'meter' => $meter, 'recurrence' => 'one_time']]);

    expect($alert->status)->toBe('active')
        ->and($of->deactivate($alert->id)->status)->toBe('inactive')
        ->and($of->activate($alert->id)->status)->toBe('active')
        ->and($of->all(['meter' => $meter])->data)->toHaveCount(1)
        ->and($of->all(['meter' => 'mtr_other'])->data)->toBe([])
        ->and($of->archive($alert->id)->status)->toBe('archived')
        ->and(thrownBy(fn () => $of->retrieve($alert->id))->getHttpStatus())->toBe(404);
})->skip(! Version::has('Billing\Alert'), 'Alerts are newer than this version.');

// https://docs.stripe.com/api/payment_method_domains
it('registers a domain for wallets', function () {
    $of = stripe()->paymentMethodDomains;
    $domain = $of->create(['domain_name' => 'shop.test']);

    expect($domain->apple_pay->status)->toBe('active')
        ->and($domain->enabled)->toBeTrue()
        ->and($of->update($domain->id, ['enabled' => false])->enabled)->toBeFalse()
        ->and($of->validate($domain->id)->id)->toBe($domain->id)
        ->and($of->all(['domain_name' => 'shop.test'])->data)->toHaveCount(1)
        ->and($of->all(['domain_name' => 'other.test'])->data)->toBe([]);
});

// https://docs.stripe.com/api/payment_method_configurations
it('chooses which payment methods are offered', function () {
    $of = stripe()->paymentMethodConfigurations;
    $default = $of->all()->data[0];
    $own = $of->create(['name' => 'Shop', 'klarna' => ['display_preference' => ['preference' => 'on']], 'card' => ['display_preference' => ['preference' => 'off']]]);

    expect($default->is_default)->toBeTrue()
        ->and($default->card->available)->toBeTrue()
        ->and($own->klarna->available)->toBeTrue()
        ->and($own->card->available)->toBeFalse()
        ->and($of->update($own->id, ['name' => 'Other'])->klarna->display_preference->value)->toBe('on')
        ->and($of->all()->data)->toHaveCount(2);
});

// https://docs.stripe.com/api/balance-settings
it('changes when money is paid out', function () {
    $of = stripe()->balanceSettings;
    $of->update(['payments' => ['payouts' => ['schedule' => ['interval' => 'weekly', 'weekly_payout_days' => ['friday']], 'statement_descriptor' => 'SHOP'], 'settlement_timing' => ['delay_days_override' => 7]]]);
    $payments = $of->retrieve()->payments;

    expect($payments->payouts->schedule->interval)->toBe('weekly')
        ->and($payments->payouts->statement_descriptor)->toBe('SHOP')
        ->and($payments->settlement_timing->delay_days)->toBe(7)
        ->and($payments->debit_negative_balances)->toBeTrue();
})->skip(! Version::has('BalanceSettings'), 'Balance settings are newer than this version.');

// Checked in Stripe test mode on 2026-12-28.
it('has no templates for invoices', function () {
    expect(stripe()->invoiceRenderingTemplates->all()->data)->toBe([])
        ->and(thrownBy(fn () => stripe()->invoiceRenderingTemplates->retrieve('inrtem_nope'))->getStripeParam())->toBe('template');
})->skip(! Version::has('InvoiceRenderingTemplate'), 'Templates are newer than this version.');

// Checked in Stripe test mode on 2026-12-30.
it('refuses settings that Stripe refuses', function (Closure $call, ?string $param) {
    expect(thrownBy($call)->getStripeParam())->toBe($param);
})->with([
    'a domain with a port' => [fn () => stripe()->paymentMethodDomains->create(['domain_name' => 'example.com:8000']), 'domain_name'],
    'a domain with a path' => [fn () => stripe()->paymentMethodDomains->create(['domain_name' => 'https://example.com/shop']), 'domain_name'],
    'a configuration without a name' => [fn () => stripe()->paymentMethodConfigurations->create(['card' => ['display_preference' => ['preference' => 'on']]]), null],
    'every event and one more' => [fn () => stripe()->webhookEndpoints->create(['url' => 'https://example.com', 'enabled_events' => ['*', 'invoice.paid']]), null],
]);

it('registers a domain only once', function () {
    $first = stripe()->paymentMethodDomains->create(['domain_name' => 'shop.example.com']);
    $again = stripe()->paymentMethodDomains->create(['domain_name' => 'https://shop.example.com', 'enabled' => false]);

    expect([$again->id, $again->enabled])->toBe([$first->id, false]);
});

it('asks only one endpoint about purchases', function () {
    $ask = fn () => stripe()->webhookEndpoints->create(['url' => 'https://example.com', 'enabled_events' => ['issuing_authorization.request']]);
    $first = $ask();
    expect($ask)->toThrow(InvalidRequestException::class);
    stripe()->webhookEndpoints->update($first->id, ['disabled' => true]);

    expect($ask()->status)->toBe('enabled');
});

it('checks the balance settings', function (array $payments, string $param) {
    if (! Version::has('BalanceSettings', 'update')) {
        $this->markTestSkipped('This release has no balance settings.');
    }

    expect(thrownBy(fn () => stripe()->balanceSettings->update(['payments' => $payments]))->getStripeParam())->toBe($param);
})->with([
    'a long wait' => [['settlement_timing' => ['delay_days_override' => 32]], 'payments[settlement_timing][delay_days_override]'],
    'a weekly payout without a day' => [['payouts' => ['schedule' => ['interval' => 'weekly']]], 'payments[payouts][schedule][interval]'],
    'a day that no month has' => [['payouts' => ['schedule' => ['interval' => 'monthly', 'monthly_payout_days' => [32]]]], 'payments[payouts][schedule][monthly_payout_days][0]'],
    'less than nothing' => [['payouts' => ['minimum_balance_by_currency' => ['usd' => -1]]], 'payments[payouts][minimum_balance_by_currency][usd]'],
    'a long descriptor' => [['payouts' => ['statement_descriptor' => str_repeat('A', 23)]], 'payments[payouts][statement_descriptor]'],
]);
