<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use Stripe\Account;
use Stripe\Exception\InvalidRequestException;

// Which accounts can ask for what. Everything here was checked in Stripe test mode on 2027-01-01, from a platform in the United States.

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** @param  list<string>  $names */
function wanting(array $names, array $extra = []): Account
{
    return stripe()->accounts->create($extra + ['type' => 'custom', 'country' => 'US', 'capabilities' => array_fill_keys($names, ['requested' => true])]);
}

const TO_BE_PAID = ['card_payments', 'transfers'];

it('only takes a capability that the country of the account has', function () {
    $german = wanting([...TO_BE_PAID, 'sepa_debit_payments'], ['country' => 'DE']);

    expect($german->capabilities->sepa_debit_payments)->toBe('inactive')
        ->and(fn () => wanting([...TO_BE_PAID, 'sepa_debit_payments'], ['country' => 'AE']))->toThrow(InvalidRequestException::class, 'The sepa_debit_payments capability is not requestable for accounts in AE.')
        ->and(fn () => stripe()->accounts->updateCapability($german->id, 'boleto_payments', ['requested' => true]))->toThrow(InvalidRequestException::class, 'The boleto_payments capability is not requestable for accounts in DE.')
        ->and(fn () => stripe()->accounts->updateCapability($german->id, 'giropay_payments', ['requested' => true]))->toThrow(InvalidRequestException::class, 'The giropay_payments capability is deprecated.')
        ->and(fn () => stripe()->accounts->updateCapability($german->id, 'nonsense', ['requested' => true]))->toThrow(InvalidRequestException::class, 'Unknown capability: nonsense.');
});

it('needs some capabilities together with others', function (array $names, array $extra, string $message) {
    expect(fn () => wanting($names, $extra))->toThrow(InvalidRequestException::class, $message);
})->with([
    [[], [], 'You must request one or more of the following capabilities: transfers.'],
    [['klarna_payments'], ['type' => 'express'], 'You must request one or more of the following capabilities: transfers.'],
    [['card_payments'], ['type' => 'express'], 'Accounts do not currently support `card_payments` without `transfers`.'],
    [['transfers'], ['type' => 'standard'], 'You cannot request the `transfers` capability without the `card_payments` capability'],
    [['transfers'], ['country' => 'DE'], 'When requesting the `transfers` capability for accounts in DE, you must either specify the `recipient` service agreement'],
    [[...TO_BE_PAID, 'fpx_payments'], ['country' => 'MY'], 'The fpx_payments capability requires `business_type` to be provided.'],
    [[...TO_BE_PAID, 'card_issuing'], ['type' => 'express'], "card_issuing capability can only be requested for connected accounts that don't use a Stripe-hosted dashboard (requested expressdashboard)"],
    [TO_BE_PAID, ['country' => 'KE'], 'You cannot request the `card_payments` capability for accounts in KE.'],
    [[], ['country' => 'KE', 'type' => 'express'], 'The full service agreement is not supported for accounts in KE.'],
    [[], ['country' => 'UG', 'type' => 'express'], 'UG is not currently supported by Stripe.'],
]);

it('keeps the transfers of an account that needs them', function () {
    $paid = wanting(TO_BE_PAID)->id;
    $helped = wanting(['transfers'])->id;
    $drop = fn (string $id): Closure => fn () => stripe()->accounts->updateCapability($id, 'transfers', ['requested' => false]);

    expect($drop($paid))->toThrow(InvalidRequestException::class, 'Accounts do not currently support `card_payments` without `transfers`.')
        ->and($drop($helped))->toThrow(InvalidRequestException::class, 'Cannot unrequest transfers, as at least one of the following capabilities must be requested: transfers.');
});

it('takes the days of a payout schedule together with its interval', function () {
    $id = wanting(TO_BE_PAID)->id;
    $set = fn (array $schedule): array => stripe()->accounts->update($id, ['settings' => ['payouts' => ['schedule' => $schedule]]])->settings->payouts->schedule->toArray();

    expect($set(['interval' => 'weekly', 'weekly_anchor' => 'friday']))->toMatchArray(['interval' => 'weekly', 'weekly_anchor' => 'friday'])
        ->and(fn () => $set(['interval' => 'weekly']))->toThrow(InvalidRequestException::class, 'Must provide weekly_anchor or weekly_payout_days if interval is weekly')
        ->and(fn () => $set(['weekly_anchor' => 'monday']))->toThrow(InvalidRequestException::class, 'Can only provide weekly_anchor if interval is weekly')
        ->and(fn () => $set(['delay_days' => 1]))->toThrow(InvalidRequestException::class, "You cannot lower this merchant's delay below 2");
});

it('does not check a person who has no role', function () {
    $id = wanting(TO_BE_PAID, ['business_type' => 'company'])->id;
    $guest = stripe()->accounts->createPerson($id, ['first_name' => 'Jenny']);
    $owner = stripe()->accounts->createPerson($id, ['relationship' => ['representative' => true]]);

    expect($guest->verification->status)->toBe('unverified')
        ->and($guest->verification->details)->toBe('This person does not need to be verified to enable account capabilities')
        ->and($owner->verification->details)->toBeNull()
        ->and(fn () => stripe()->accounts->updatePerson($id, $guest->id, ['relationship' => ['representative' => true]]))
        ->toThrow(InvalidRequestException::class, "An account can only have one representative. To change the representative's information, update the existing representative ({$owner->id}).");
});

it('knows the last four of a whole number', function () {
    $id = wanting(TO_BE_PAID, ['business_type' => 'company'])->id;
    $person = stripe()->accounts->createPerson($id, ['id_number' => '000000000']);

    expect($person->id_number_provided)->toBeTrue()
        ->and($person->ssn_last_4_provided)->toBeTrue()
        ->and(isset($person->address_kana))->toBeFalse();
});

it('keeps a phone number with its country', function () {
    $account = wanting(TO_BE_PAID, ['business_profile' => ['support_phone' => '(415) 555-2671']]);

    expect($account->business_profile->support_phone)->toBe('+14155552671');
});

it('lets a component do what Stripe lets it do by default', function () {
    onlySince('2026-12-16');
    $components = stripe()->accountSessions->create(['account' => wanting(TO_BE_PAID)->id, 'components' => [
        'payments' => ['enabled' => true, 'features' => ['refund_management' => false]], 'payouts' => ['enabled' => true],
    ]])->components;

    expect($components->payments->features->toArray())->toMatchArray(['capture_payments' => true, 'dispute_management' => true, 'refund_management' => false, 'destination_on_behalf_of_charge_management' => false])
        ->and($components->payouts->features->toArray())->toMatchArray(['external_account_collection' => true, 'instant_payouts' => false])
        ->and($components->balances->features->external_account_collection)->toBeFalse()
        ->and($components->account_onboarding->features->external_account_collection)->toBeTrue();
});

it('asks for what one capability needs, and lets the others work', function () {
    $id = wanting([...TO_BE_PAID, 'bacs_debit_payments', 'tax_reporting_us_1099_misc'], ['business_type' => 'individual'])->id;
    $of = fn (string $name): array => stripe()->accounts->retrieveCapability($id, $name)->toArray();

    expect($of('bacs_debit_payments')['requirements']['currently_due'])->toContain('business_profile.support_email')
        ->and($of('card_payments')['requirements']['currently_due'])->not->toContain('business_profile.support_email')
        ->and(stripe()->accounts->retrieve($id)->requirements->currently_due)->toContain('business_profile.support_email')
        ->and($of('tax_reporting_us_1099_misc')['status'])->toBe('active')
        ->and($of('tax_reporting_us_1099_misc')['requirements'])->toMatchArray(['currently_due' => ['individual.address.city', 'individual.address.line1', 'individual.address.postal_code', 'individual.address.state'], 'disabled_reason' => null]);
});

it('takes payments while one capability still waits for a field', function () {
    $id = wanting([...TO_BE_PAID, 'bacs_debit_payments'], [
        'business_type' => 'individual', 'business_profile' => ['mcc' => '5734', 'url' => 'https://accessible.stripe.com'], 'external_account' => 'btok_us_verified',
        'individual' => ['first_name' => 'Jenny', 'last_name' => 'Rosen', 'dob' => ['day' => 1, 'month' => 1, 'year' => 1901], 'email' => 'jenny@example.com', 'phone' => '0000000000', 'ssn_last_4' => '0000',
            'address' => ['line1' => 'address_full_match', 'city' => 'Schenectady', 'state' => 'NY', 'postal_code' => '12345']],
        'tos_acceptance' => ['date' => 1700000000, 'ip' => '8.8.8.8'],
    ])->id;
    $this->fake->timePasses('5 minutes');
    $account = stripe()->accounts->retrieve($id);

    expect($account->charges_enabled)->toBeTrue()
        ->and($account->requirements->currently_due)->toBe(['business_profile.support_email'])
        ->and($account->requirements->past_due)->toBe(['business_profile.support_email'])
        ->and($account->requirements->disabled_reason)->toBeNull()
        ->and($account->capabilities->toArray())->toBe(['bacs_debit_payments' => 'inactive', 'card_payments' => 'active', 'transfers' => 'active']);

    $done = stripe()->accounts->update($id, ['business_profile' => ['support_email' => 'help@example.com']]);

    expect($done->capabilities->bacs_debit_payments)->toBe('active')->and($done->requirements->currently_due)->toBe([]);
});
