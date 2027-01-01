<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\InvalidRequestException;
use Stripe\Invoice;
use Stripe\Quote;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** What an invoice for a new subscription to this price says. */
function wordsFor(array $price, int $quantity = 1, array $extra = []): array
{
    $id = stripe()->prices->create($price + ['currency' => 'usd', 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Gold']])->id;
    $subscription = stripe()->subscriptions->create($extra + ['customer' => member(), 'items' => [['price' => $id, 'quantity' => $quantity]], 'expand' => ['latest_invoice']]);

    return array_column($subscription->latest_invoice->lines->toArray()['data'], 'description');
}

// Everything here was checked in Stripe test mode on 2027-01-01.
it('says on an invoice what was bought, and for how much', function (array $price, int $quantity, string $words) {
    expect(wordsFor($price, $quantity))->toBe([$words]);
})->with([
    'a month' => [['unit_amount' => 2000], 1, '1 × Gold (at $20.00 / month)'],
    'a year' => [['unit_amount' => 2000, 'currency' => 'gbp', 'recurring' => ['interval' => 'year']], 3, '3 × Gold (at £20.00 / year)'],
    'three months' => [['unit_amount' => 123456, 'currency' => 'eur', 'recurring' => ['interval' => 'month', 'interval_count' => 3]], 1, '1 × Gold (at €1,234.56 / every 3 months)'],
    'yen' => [['unit_amount' => 2000, 'currency' => 'jpy', 'recurring' => ['interval' => 'week', 'interval_count' => 2]], 1, '1 × Gold (at ¥2,000 / every 2 weeks)'],
    'kroner' => [['unit_amount' => 2000, 'currency' => 'sek'], 1, '1 × Gold (at 20.00 kr / month)'],
    'less than a cent' => [['unit_amount_decimal' => '0.5', 'recurring' => ['interval' => 'day']], 1000, '1000 × Gold (at $0.005 / day)'],
    'many decimals' => [['unit_amount_decimal' => '1234.5678'], 1, '1 × Gold (at $12.345678 / month)'],
    'nothing' => [['unit_amount' => 0], 1, '1 × Gold (at $0.00 / month)'],
    'packages' => [['unit_amount' => 500, 'transform_quantity' => ['divide_by' => 3, 'round' => 'up']], 7, '7 × Gold (at $5.00 per 3 units / month)'],
]);

it('says which tier a line is for', function (string $mode, array $words) {
    $tiers = [['up_to' => 5, 'unit_amount' => 100], ['up_to' => 10, 'unit_amount' => 80, 'flat_amount' => 300], ['up_to' => 'inf', 'flat_amount' => 900]];

    expect(wordsFor(['billing_scheme' => 'tiered', 'tiers_mode' => $mode, 'tiers' => $tiers], 7))->toBe($words);
})->with([
    'graduated' => ['graduated', ['5 × Gold (Tier 1 at $1.00 / month)', '2 × Gold (Tier 2 at $0.80 / month)', 'Gold (Tier 2 at $3.00 / month)']],
    'volume' => ['volume', ['7 × Gold (Tier 2 at $0.80 / month)', 'Gold (Tier 2 at $3.00 / month)']],
]);

it('says that a trial is free', function () {
    onlySince('2025-06-30');
    $trial = ['trial_period_days' => 3];

    expect(wordsFor(['unit_amount' => 500], 3, $trial + ['billing_mode' => ['type' => 'flexible']]))->toBe(['Free trial for 3 × Gold'])
        ->and(wordsFor(['unit_amount' => 500], 3, $trial + ['billing_mode' => ['type' => 'classic']]))->toBe(['Trial period for Gold']);
});

it('previews an invoice without a customer', function () {
    onlySince('2025-03-31');
    $preview = stripe()->invoices->createPreview(['subscription_details' => ['items' => [['price' => monthly(2000)]]]]);
    $single = stripe()->invoices->createPreview(['invoice_items' => [['amount' => 500, 'currency' => 'usd']]]);

    expect($preview->total)->toBe(2000)->and($preview->billing_reason)->toBe('subscription_create')->and($preview->customer)->toStartWith('cus_')
        ->and($single->total)->toBe(500)->and($single->currency)->toBe('usd')
        ->and(stripe()->customers->all()->data)->toBe([])
        ->and(refusal(fn () => stripe()->invoices->createPreview(['currency' => 'usd'])))->toBe([400, null, null]);
});

it('charges the saved card when a subscription names other payment methods', function () {
    $subscription = stripe()->subscriptions->create(['customer' => member(), 'items' => [['price' => monthly(2000, 'usd')]], 'payment_settings' => ['payment_method_types' => ['cashapp']]]);

    expect($subscription->status)->toBe('active')->and(paymentOf($subscription)->payment_method_types)->toBe(['cashapp', 'card']);
});

it('takes empty metadata for a new subscription, and for nothing else', function () {
    $empty = fn (string $name, array $extra): array => refusal(fn () => stripe()->{$name}->create($extra + ['metadata' => '']));
    $refused = [400, 'parameter_invalid_empty', 'metadata'];

    expect(stripe()->subscriptions->create(['customer' => member(), 'items' => [['price' => monthly()]], 'metadata' => ''])->metadata->toArray())->toBe([])
        ->and($empty('paymentIntents', ['amount' => 500, 'currency' => 'usd']))->toBe($refused)
        ->and($empty('setupIntents', []))->toBe($refused)
        ->and($empty('prices', ['currency' => 'usd', 'unit_amount' => 5, 'product_data' => ['name' => 'Gold']]))->toBe($refused);
});

it('takes empty cancellation details of a subscription that goes on', function () {
    $subscription = subscribe();

    expect(stripe()->subscriptions->update($subscription->id, ['cancellation_details' => ['comment' => '', 'feedback' => '']])->cancellation_details->comment)->toBeNull();
});

it('refuses settings of the customer portal that contradict each other', function (array $features, ?string $code, ?string $param) {
    expect(refusal(fn () => stripe()->billingPortal->configurations->create(['features' => $features, 'business_profile' => ['headline' => 'Plans']])))->toBe([400, $code, $param]);
})->with([
    'prorations at the end' => [['subscription_cancel' => ['enabled' => true, 'mode' => 'at_period_end', 'proration_behavior' => 'create_prorations']], null, null],
    'an invoice for a cancellation' => [['subscription_cancel' => ['enabled' => true, 'mode' => 'immediately', 'proration_behavior' => 'always_invoice']], null, 'features[subscription_cancel][proration_behavior]'],
    'one reason' => [['subscription_cancel' => ['enabled' => true, 'cancellation_reason' => ['enabled' => true, 'options' => ['other']]]], null, null],
    'no reasons' => [['subscription_cancel' => ['enabled' => true, 'cancellation_reason' => ['enabled' => true]]], 'parameter_missing', 'features[subscription_cancel][cancellation_reason][options]'],
    'nothing to change' => [['customer_update' => ['enabled' => true]], 'parameter_missing', 'features[customer_update][allowed_updates]'],
]);

it('refuses a page of the customer portal without a scheme', function () {
    $create = fn (array $extra): array => refusal(fn () => stripe()->billingPortal->configurations->create($extra + ['features' => ['invoice_history' => ['enabled' => true]]]));

    expect($create(['default_return_url' => 'example']))->toBe([400, 'url_invalid', 'default_return_url'])
        ->and($create(['business_profile' => ['privacy_policy_url' => 'example']]))->toBe([400, 'url_invalid', 'business_profile[privacy_policy_url]']);
});

it('leads back to the login page only when there is one', function () {
    onlySince('2026-12-16');
    $open = fn (string $customer, array $extra = []): array => refusal(fn () => stripe()->billingPortal->sessions->create($extra + ['customer' => $customer, 'after_expiration' => ['type' => 'customer_login']]));
    $known = stripe()->customers->create(['email' => 'sam@example.com'])->id;
    $features = ['features' => ['invoice_history' => ['enabled' => true]]];
    $with = stripe()->billingPortal->configurations->create($features + ['login_page' => ['enabled' => true]])->id;

    expect($open(stripe()->customers->create()->id))->toBe([400, null, null])
        ->and($open($known, ['configuration' => stripe()->billingPortal->configurations->create($features)->id]))->toBe([400, null, null])
        ->and(stripe()->billingPortal->sessions->create(['customer' => $known, 'configuration' => $with, 'after_expiration' => ['type' => 'customer_login']])->customer)->toBe($known);
});

it('checks the features of a customer session', function (array $components, ?string $code, ?string $param) {
    onlySince('2024-06-20');
    expect(refusal(fn () => stripe()->customerSessions->create(['customer' => customer(), 'components' => $components])))->toBe([400, $code, $param]);
})->with([
    'nothing on' => [['buy_button' => ['enabled' => false]], null, 'components'],
    'usage without saving' => [['payment_element' => ['enabled' => true, 'features' => ['payment_method_save_usage' => 'on_session']]], null, null],
    'removing what is not shown' => [['payment_element' => ['enabled' => true, 'features' => ['payment_method_remove' => 'enabled']]], null, 'components'],
    'too many' => [['payment_element' => ['enabled' => true, 'features' => ['payment_method_redisplay' => 'enabled', 'payment_method_redisplay_limit' => 11]]], 'parameter_invalid_integer', 'components[payment_element][features][payment_method_redisplay_limit]'],
]);

it('fills in the features of a customer session', function () {
    onlySince('2025-09-30');
    $of = fn (string $name): array => stripe()->customerSessions->create(['customer' => customer(), 'components' => [$name => ['enabled' => true]]])->components->toArray();

    expect($of('customer_sheet')['customer_sheet']['features'])->toBe(['payment_method_allow_redisplay_filters' => ['always'], 'payment_method_remove' => 'disabled'])
        ->and($of('mobile_payment_element')['mobile_payment_element']['features']['payment_method_save'])->toBe('disabled')
        ->and($of('buy_button')['payment_element'])->toBe(['enabled' => false, 'features' => null]);
});

it('checks the state of a tax rate', function (array $place, bool $isFine) {
    $create = fn () => stripe()->taxRates->create($place + ['display_name' => 'Tax', 'percentage' => 5, 'inclusive' => false]);

    $isFine ? expect($create()->state)->toBe($place['state']) : expect(refusal($create))->toBe([400, null, null]);
})->with([
    'a code' => [['country' => 'US', 'state' => 'CA'], true],
    'small letters' => [['country' => 'US', 'state' => 'ca'], false],
    'an unknown code' => [['country' => 'US', 'state' => 'ZZ'], false],
    'a name' => [['country' => 'DE', 'state' => 'Bayern'], false],
    'another country' => [['country' => 'DE', 'state' => 'BY'], true],
    'no country' => [['state' => 'CA'], false],
]);

it('delivers within 100 days', function (array $estimate, ?string $code, ?string $param) {
    $rate = ['display_name' => 'Post', 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => 500, 'currency' => 'usd'], 'delivery_estimate' => $estimate];

    expect(refusal(fn () => stripe()->shippingRates->create($rate)))->toBe([400, $code, $param]);
})->with([
    'days' => [['maximum' => ['unit' => 'day', 'value' => 101]], null, null],
    'working days' => [['maximum' => ['unit' => 'business_day', 'value' => 73]], null, null],
    'hours' => [['maximum' => ['unit' => 'hour', 'value' => 2401]], 'parameter_invalid_integer', 'delivery_estimate[maximum][value]'],
    'nothing' => [['minimum' => ['unit' => 'hour', 'value' => 0]], 'parameter_invalid_integer', 'delivery_estimate[minimum][value]'],
    'the wrong way round' => [['minimum' => ['unit' => 'day', 'value' => 4], 'maximum' => ['unit' => 'day', 'value' => 3]], null, 'delivery_estimate'],
]);

it('needs an address to ship to', function () {
    expect(refusal(fn () => stripe()->customers->create(['shipping' => ['name' => 'Sam']])))->toBe([400, 'parameter_missing', 'shipping[address]']);
});

it('refuses invoices, their items and quotes that lack something or say too much', function () {
    $customer = member();
    $words = fn (Closure $call): string => thrownBy($call)->getMessage();
    $quote = fn (array $extra): Closure => fn () => stripe()->quotes->create($extra + ['customer' => $customer, 'line_items' => [['price' => monthly()]]]);

    expect($words(fn () => stripe()->invoices->create(['customer' => $customer, 'days_until_due' => 5])))->toContain("if invoice collection method is 'send_invoice'")
        ->and($words(fn () => stripe()->invoices->create(['customer' => $customer, 'collection_method' => 'send_invoice'])))->toContain("you must specify 'due_date' or 'days_until_due'")
        ->and($words(fn () => stripe()->invoiceItems->create(['customer' => $customer, 'currency' => 'usd'])))->toContain('You must specify pricing for the invoice item')
        ->and($words(fn () => stripe()->invoiceItems->create(['customer' => $customer])))->toContain('You must specify a `currency`')
        ->and($words(fn () => stripe()->invoiceItems->create(['customer' => $customer, 'currency' => 'usd', 'amount' => 500, 'unit_amount_decimal' => '5'])))->toContain('only specify one of these parameters: amount, unit_amount_decimal')
        ->and($words($quote(['subscription_data' => ['effective_date' => 'current_period_end']])))->toContain('when updating a subscription');
});

it('puts the account that a quote names on its invoices', function () {
    onlySince('2023-10-16');
    $account = stripe()->accounts->create(['type' => 'express', 'country' => 'GB', 'capabilities' => ['card_payments' => ['requested' => true], 'transfers' => ['requested' => true]]])->id;
    $quote = fn (array $issuer): Quote => stripe()->quotes->create(['customer' => member(), 'line_items' => [['price' => monthly()]], 'invoice_settings' => ['issuer' => $issuer]]);
    expect(refusal(fn () => $quote(['type' => 'account'])))->toBe([400, null, 'invoice_settings[issuer][account]']);

    $made = $quote(['type' => 'account', 'account' => $account]);
    stripe()->quotes->finalizeQuote($made->id);

    expect(stripe()->subscriptions->retrieve(stripe()->quotes->accept($made->id)->subscription, ['expand' => ['latest_invoice']])->latest_invoice->issuer->account)->toBe($account);
});

it('previews a new subscription whose bills count from another day', function () {
    onlySince('2026-09-30');
    $now = time();
    $preview = fn (array $anchor, array $more = []): Invoice => stripe()->invoices->createPreview(['customer' => customer(), 'subscription_details' => ['items' => [['price' => monthly(3000, 'usd')]], 'billing_cycle_anchor' => $anchor] + $more]);
    $later = $preview(['type' => 'timestamp', 'timestamp' => $now + 10 * 24 * 60 * 60]);
    $whole = $preview(['type' => 'timestamp', 'timestamp' => $now + 10 * 24 * 60 * 60], ['proration_behavior' => 'none']);

    expect($later->total)->toBeGreaterThan(900)->toBeLessThan(1100)
        ->and($later->lines->data[0]->period->end)->toBe($now + 10 * 24 * 60 * 60)
        ->and($whole->total)->toBe(3000)
        ->and($whole->lines->data[0]->period->start)->toBe($now + 10 * 24 * 60 * 60)
        ->and($preview(['type' => 'now'])->total)->toBe(3000)
        ->and(fn () => $preview(['type' => 'timestamp']))->toThrow(InvalidRequestException::class, 'Must provide `timestamp` if you provide `type=timestamp`')
        ->and(fn () => $preview(['type' => 'timestamp', 'timestamp' => $now + 90 * 24 * 60 * 60]))->toThrow(InvalidRequestException::class, 'billing_cycle_anchor cannot be later than next natural billing date');
});

it('opens the customer portal only on behalf of an account that exists', function () {
    expect(fn () => stripe()->billingPortal->sessions->create(['customer' => customer(), 'on_behalf_of' => 'acct_nope']))
        ->toThrow(InvalidRequestException::class, "No such destination: 'acct_nope'");
});
