<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;

// The answers were checked in Stripe test mode on 2026-12-30.

beforeEach(function () {
    $this->fake = StripeFake::install();
});

const WHOLE_SELLER = [
    'type' => 'custom', 'country' => 'US', 'business_type' => 'individual', 'capabilities' => ['card_payments' => ['requested' => true], 'transfers' => ['requested' => true]],
    'business_profile' => ['mcc' => '5734', 'url' => 'https://www.tea.example.com'], 'tos_acceptance' => ['date' => 1798675200, 'ip' => '8.8.8.8'], 'external_account' => 'btok_us_verified',
    'individual' => [
        'first_name' => 'Jenny', 'last_name' => 'Rosen', 'email' => 'jenny@example.com', 'phone' => '0000000000', 'dob' => ['day' => 1, 'month' => 1, 'year' => 1901], 'ssn_last_4' => '0000',
        'address' => ['line1' => 'address_full_match', 'city' => 'Oakland', 'state' => 'CA', 'postal_code' => '94612'],
    ],
];

it('lets an account take payments a minute after it gave everything', function () {
    $account = stripe()->accounts->create(WHOLE_SELLER);

    expect($account->requirements->currently_due)->toBe([])
        ->and($account->requirements->disabled_reason)->toBe('requirements.pending_verification')
        ->and($account->details_submitted)->toBeTrue()
        ->and($account->charges_enabled)->toBeFalse()
        ->and($account->capabilities->toArray())->toBe(['card_payments' => 'pending', 'transfers' => 'active']);

    $this->fake->timePasses('1 minute');
    $account = stripe()->accounts->retrieve($account->id);

    expect($account->charges_enabled)->toBeTrue()
        ->and($account->payouts_enabled)->toBeTrue()
        ->and($account->capabilities->card_payments)->toBe('active')
        ->and($account->individual->verification->status)->toBe('verified')
        ->and($this->fake->lastEvent('account.updated')->decoded()->data->object->charges_enabled)->toBeTrue();
});

it('asks by country and type of business', function (string $country, ?string $business, array $asked, array $not) {
    $due = stripe()->accounts->create(array_filter(['country' => $country, 'business_type' => $business]) + array_intersect_key(WHOLE_SELLER, ['type' => 1, 'capabilities' => 1]))->requirements->currently_due;

    expect($due)->toContain(...$asked)->and(array_intersect($due, $not))->toBe([]);
})->with([
    'unknown' => ['US', null, ['business_type', 'representative.first_name', 'external_account'], ['representative.ssn_last_4']],
    'a person in the US' => ['US', 'individual', ['individual.ssn_last_4', 'individual.address.state'], ['business_type', 'company.tax_id']],
    'a company in Germany' => ['DE', 'company', ['company.tax_id', 'owners.first_name'], ['company.address.state']],
    'a person in Japan' => ['JP', 'individual', ['individual.first_name_kana', 'individual.address_kanji.town'], ['individual.first_name']],
]);

it('asks one that only gets transfers for little', function () {
    $given = array_diff_key(WHOLE_SELLER, ['individual' => 1, 'capabilities' => 1]) + ['individual' => ['first_name' => 'Jenny', 'last_name' => 'Rosen'], 'capabilities' => ['transfers' => ['requested' => true]]];
    $account = stripe()->accounts->create($given);

    expect($account->payouts_enabled)->toBeTrue()->and($account->requirements->eventually_due)->toContain('individual.ssn_last_4');

    $account = stripe()->accounts->update($account->id, ['capabilities' => ['card_payments' => ['requested' => true]]]);

    expect($account->payouts_enabled)->toBeFalse()
        ->and($account->requirements->currently_due)->toContain('individual.ssn_last_4')
        ->and($account->capabilities->toArray())->toBe(['card_payments' => 'inactive', 'transfers' => 'active']);
});

it('asks each person of a company', function () {
    $id = stripe()->accounts->create(array_diff_key(WHOLE_SELLER, ['individual' => 1, 'business_type' => 1]) + ['business_type' => 'company'])->id;
    $owner = stripe()->accounts->createPerson($id, ['first_name' => 'Kathleen', 'relationship' => ['owner' => true]]);
    $account = stripe()->accounts->retrieve($id);

    expect($owner->requirements->currently_due)->toBe(['email', 'last_name'])
        ->and($account->requirements->currently_due)->toContain("{$owner->id}.email")->not->toContain('owners.email', 'company.owners_provided')
        ->and($account->company->owners_provided)->toBeTrue();
});

it('names the business on statements', function (array $given, string $text, string $prefix, ?string $shown) {
    $settings = stripe()->accounts->create($given + array_diff_key(WHOLE_SELLER, ['business_profile' => 1]))->settings;

    expect($settings->payments->statement_descriptor)->toBe($text)
        ->and($settings->card_payments->statement_descriptor_prefix)->toBe($prefix)
        ->and($settings->dashboard->display_name)->toBe($shown);
})->with([
    'its address' => [['business_profile' => ['url' => 'https://www.tea.example.com']], 'TEA.EXAMPLE.COM', 'TEA.EXAMPL', 'tea.example'],
    'its name' => [['business_profile' => ['name' => 'Jenny Tea', 'url' => 'https://tea.example.com']], 'JENNY TEA', 'JENNY TEA', 'Jenny Tea'],
    'its owner' => [[], 'JENNY ROSEN', 'JENNY ROSE', null],
    'your words' => [['settings' => ['payments' => ['statement_descriptor' => 'TEA AND MUGS']], 'business_profile' => ['url' => 'https://tea.example.com']], 'TEA AND MUGS', 'TEA.EXAMPL', 'tea.example'],
])->skip(Version::isBefore('2023-10-16'), 'Only the address counted then.');

it('refuses accounts that Stripe does not make', function (array $given, ?string $param) {
    expect(refusal(fn () => stripe()->accounts->create($given))[2])->toBe($param);
})->with([
    'nothing asked for' => [['type' => 'custom', 'country' => 'US'], 'requested_capabilities'],
    'cards without transfers' => [['type' => 'express', 'country' => 'US', 'capabilities' => ['card_payments' => ['requested' => true]]], null],
    'transfers alone abroad' => [['type' => 'express', 'country' => 'GB', 'capabilities' => ['transfers' => ['requested' => true]]], 'requested_capabilities'],
    'transfers alone of a standard account' => [['type' => 'standard', 'country' => 'US', 'capabilities' => ['transfers' => ['requested' => true]]], 'requested_capabilities'],
    'an unknown capability' => [['type' => 'express', 'country' => 'US', 'capabilities' => ['flying' => ['requested' => true]]], 'capabilities[flying]'],
    'one person in the Emirates' => [['type' => 'express', 'country' => 'AE', 'business_type' => 'individual'], 'business_type'],
]);

it('takes a recipient abroad for transfers alone', function () {
    $account = stripe()->accounts->create(['type' => 'custom', 'country' => 'GB', 'capabilities' => ['transfers' => ['requested' => true]], 'tos_acceptance' => ['service_agreement' => 'recipient']]);

    expect($account->requirements->currently_due)->not->toContain('business_profile.mcc');
});

it('signs nobody in before onboarding, and rejects an account once', function () {
    $id = stripe()->accounts->create(['type' => 'express', 'country' => 'US'])->id;

    expect(refusal(fn () => stripe()->accounts->createLoginLink($id)))->toBe([400, null, null]);
    $this->fake->connectedAccount($id)->finishesOnboarding();
    expect(stripe()->accounts->createLoginLink($id)->url)->toBeString()
        ->and(stripe()->accounts->reject($id, ['reason' => 'terms_of_service'])->charges_enabled)->toBeFalse()
        ->and(refusal(fn () => stripe()->accounts->reject($id, ['reason' => 'other'])))->toBe([400, null, null]);
});

it('sends a payout back from a test bank account that fails', function (string $token, string $code) {
    $id = stripe()->accounts->create(WHOLE_SELLER)->id;
    $this->fake->timePasses('1 minute');
    stripe()->paymentIntents->create(['amount' => 5000, 'currency' => 'usd', 'confirm' => true, 'payment_method' => 'pm_card_bypassPending', 'transfer_data' => ['destination' => $id], 'return_url' => 'https://example.com']);
    $bank = stripe()->accounts->createExternalAccount($id, ['external_account' => $token])->id;
    $payout = stripe()->payouts->create(['amount' => 1000, 'currency' => 'usd', 'destination' => $bank], ['stripe_account' => $id]);

    $this->fake->timePasses('10 seconds');

    expect($payout->status)->toBe('pending')
        ->and(stripe()->payouts->retrieve($payout->id, [], ['stripe_account' => $id]))->status->toBe('failed')->failure_code->toBe($code)
        ->and(stripe()->accounts->retrieveExternalAccount($id, $bank)->status)->toBe('errored')
        ->and(stripe()->balance->retrieve([], ['stripe_account' => $id])->available[0]->amount)->toBe(5000);
})->with([['btok_us_verified_noAccount', 'no_account'], ['btok_us_verified_accountClosed', 'account_closed']]);
