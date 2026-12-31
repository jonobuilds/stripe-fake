<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\ReportContents;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;

/* Rules of connected accounts and payouts that were checked in Stripe test mode on 2026-12-31, unless a test says otherwise. */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

it('has no access to an account that is gone', function (Closure $end) {
    $id = $this->fake->connectAccount()->id;
    stripe()->customers->create([], ['stripe_account' => $id]);
    $end($this->fake, $id);

    $lost = thrownBy(fn () => stripe()->customers->create([], ['stripe_account' => $id]));
    expect([$lost->getHttpStatus(), $lost->getStripeCode()])->toBe([403, 'account_invalid']);
    $this->fake->connectAccount($id);
    expect(stripe()->customers->create([], ['stripe_account' => $id])->object)->toBe('customer');
})->with([
    'deleted' => [fn (StripeFake $fake, string $id) => stripe()->accounts->delete($id)],
    'disconnected' => [fn (StripeFake $fake, string $id) => $fake->connectedAccount($id)->disconnects()],
]);

it('can lose an account before the first request', function () {
    $id = $this->fake->connectAccount()->id;

    expect($this->fake->connectedAccount($id)->disconnects()->type)->toBe('account.application.deauthorized');
});

it('takes no payments for an account that only gets transfers', function () {
    $id = stripe()->accounts->create([
        'type' => 'custom', 'country' => 'US', 'business_type' => 'individual', 'capabilities' => ['transfers' => ['requested' => true]], 'individual' => ['first_name' => 'Jenny', 'last_name' => 'Rosen'],
        'business_profile' => ['url' => 'https://accessible.stripe.com'], 'tos_acceptance' => ['date' => time(), 'ip' => '8.8.8.8'], 'external_account' => 'btok_us_verified',
    ])->id;
    $pay = fn (array $more = [], array $options = []) => stripe()->paymentIntents->create($more + ['amount' => 500, 'currency' => 'usd', 'confirm' => true, 'payment_method' => 'pm_card_visa', 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']], $options);

    expect(stripe()->accounts->retrieve($id)->charges_enabled)->toBeTrue()
        ->and(refusal(fn () => $pay([], ['stripe_account' => $id]))[0])->toBe(400)
        ->and(thrownBy(fn () => $pay(['on_behalf_of' => $id]))->getMessage())->toContain('without the `card_payments` capability')
        ->and($pay(['transfer_data' => ['destination' => $id]])->status)->toBe('succeeded');
});

it('shows one payout schedule at both places', function () {
    $id = $this->fake->connectAccount()->id;
    $set = fn (array $schedule): array => stripe()->accounts->update($id, ['settings' => ['payouts' => ['schedule' => $schedule]]])->settings->payouts->schedule->toArray();
    $own = ['stripe_account' => $id];
    $balance = fn (): array => stripe()->balanceSettings->retrieve([], $own)->payments->payouts->schedule->toArray();

    expect($set(['interval' => 'weekly', 'weekly_payout_days' => ['monday', 'tuesday'], 'delay_days' => 5]))->toBe(['delay_days' => 5, 'interval' => 'weekly', 'weekly_payout_days' => ['monday', 'tuesday']])
        ->and($set(['interval' => 'weekly', 'weekly_payout_days' => ['friday']]))->toEqualCanonicalizing(['delay_days' => 5, 'interval' => 'weekly', 'weekly_anchor' => 'friday', 'weekly_payout_days' => ['friday']])
        ->and($balance())->toBe(['interval' => 'weekly', 'weekly_payout_days' => ['friday']])
        ->and($set(['interval' => 'weekly', 'weekly_anchor' => 'wednesday'])['weekly_payout_days'])->toBe(['wednesday']);

    stripe()->balanceSettings->update(['payments' => ['payouts' => ['schedule' => ['interval' => 'manual']]]], $own);
    expect(stripe()->accounts->retrieve($id)->settings->payouts->schedule->toArray())->toBe(['delay_days' => 5, 'interval' => 'manual']);
    $set(['interval' => 'monthly', 'monthly_anchor' => 31]);
    expect($balance())->toBe(['interval' => 'monthly', 'monthly_payout_days' => [31]]);
})->skip(fn () => Version::isBefore('2025-09-30.clover'), 'There are no balance settings in this API version.');

describe('payouts', function () {
    beforeEach(function () {
        $this->id = $this->fake->connectAccount()->id;
        $this->of = ['stripe_account' => $this->id];
        stripe()->paymentIntents->create(['amount' => 10000, 'currency' => 'usd', 'confirm' => true, 'payment_method' => 'pm_card_bypassPending', 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']], $this->of);
        $this->pay = fn (array $more = []) => stripe()->payouts->create($more + ['amount' => 100, 'currency' => 'usd'], $this->of);
    });

    it('waits until the account is in order', function () {
        $this->fake->connectedAccount($this->id)->needsInformation('individual.verification.document');

        expect(stripe()->accounts->retrieve($this->id)->payouts_enabled)->toBeFalse()
            ->and(refusal($this->pay))->toBe([400, 'payouts_not_allowed', null]);
        $this->fake->timePasses('5 days');
        expect(stripe()->payouts->all([], $this->of)->data)->toBe([]);
    });

    // https://docs.stripe.com/api/external_account_bank_accounts/object#account_bank_account_object-status
    it('sends no scheduled payouts to a bank account that failed', function () {
        $first = ($this->pay)()->id;
        $this->fake->payout($first)->fails('account_closed');
        $this->fake->timePasses('5 days');

        expect(array_column(stripe()->payouts->all([], $this->of)->data, 'id'))->toBe([$first])
            ->and(($this->pay)()->status)->toBe('pending');
    });

    // https://docs.stripe.com/currencies#special-cases
    it('pays out whole hundreds of some currencies', function (string $currency) {
        expect(thrownBy(fn () => ($this->pay)(['amount' => 150, 'currency' => $currency]))->getMessage())->toContain('evenly divisible by 100');
    })->with(['huf', 'twd']);

    it('is fast to a bank that can do that', function (string $country, bool $isPossible) {
        $id = $this->fake->connectAccount(country: $country)->id;
        $currency = stripe()->accounts->retrieve($id)->default_currency;
        stripe()->paymentIntents->create(['amount' => 1000000, 'currency' => $currency, 'confirm' => true, 'payment_method' => 'pm_card_bypassPending', 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']], ['stripe_account' => $id]);
        $pay = fn () => stripe()->payouts->create(['amount' => 5000, 'currency' => $currency, 'method' => 'instant'], ['stripe_account' => $id]);

        $isPossible ? expect($pay()->method)->toBe('instant') : expect(refusal($pay))->toBe([400, 'instant_payouts_unsupported', null]);
    })->with([['US', true], ['JP', false]]);
});

it('changes nothing of an account when Stripe refuses a part', function () {
    $id = stripe()->accounts->create(['type' => 'custom', 'country' => 'US', 'email' => 'old@example.com', 'capabilities' => ['transfers' => ['requested' => true]]])->id;
    $change = fn () => stripe()->accounts->update($id, ['email' => 'new@example.com', 'capabilities' => ['card_payments' => ['requested' => true]], 'external_account' => 'btok_doesNotExist']);

    expect(refusal($change)[0])->toBe(400);
    $account = stripe()->accounts->retrieve($id);
    expect([$account->email, array_keys($account->capabilities->toArray())])->toBe(['old@example.com', ['transfers']]);
});

it('takes the ID of your own account', function () {
    $own = stripe()->accounts->retrieve()->id;
    $customer = customer();

    expect(stripe()->customers->retrieve($customer, [], ['stripe_account' => $own])->id)->toBe($customer);
});

it('takes a currency in capitals', function () {
    $id = $this->fake->connectAccount()->id;
    paid('pm_card_bypassPending');
    $currency = stripe()->balance->retrieve()->available[0]->currency;

    expect(stripe()->transfers->create(['amount' => 100, 'currency' => strtoupper($currency), 'destination' => $id])->currency)->toBe($currency);
});

// https://docs.stripe.com/api/file_links/object#file_link_object-expired
it('ends a link to a file in time', function () {
    $path = tempnam(sys_get_temp_dir(), 'file');
    file_put_contents($path, 'words');
    $file = stripe()->files->create(['purpose' => 'dispute_evidence', 'file' => fopen($path, 'r')])->id;
    $link = stripe()->fileLinks->create(['file' => $file, 'expires_at' => time() + 3600])->id;
    $this->fake->timePasses('2 hours');
    $after = stripe()->fileLinks->retrieve($link);

    expect([$after->expired, $after->url])->toBe([true, null]);
});

// Each dinar has 1000 fils. https://docs.stripe.com/currencies#three-decimal
it('counts three decimal places in the summary of a report', function () {
    expect(ReportContents::decimal(12340, 'kwd'))->toBe('12.34')
        ->and(ReportContents::decimal(1234, 'usd'))->toBe('12.34')
        ->and(ReportContents::decimal(1234, 'jpy'))->toBe('1234.00');
});
