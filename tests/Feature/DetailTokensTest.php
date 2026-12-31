<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

it('makes and changes an account with a token', function () {
    $token = stripe()->tokens->create(['account' => ['business_type' => 'individual', 'individual' => ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'id_number' => '000000000'], 'tos_shown_and_accepted' => true]]);
    $account = stripe()->accounts->create(['type' => 'custom', 'country' => 'US', 'account_token' => $token->id, 'capabilities' => ['transfers' => ['requested' => true]]]);
    $company = stripe()->tokens->create(['account' => ['company' => ['name' => 'Pots Ltd']]]);
    $changed = stripe()->accounts->update($account->id, ['account_token' => $company->id]);

    expect($token->id)->toStartWith('ct_')
        ->and($token->type)->toBe('account')
        ->and($token->used)->toBeFalse()
        ->and($token->toArray())->not->toHaveKey('_given')
        ->and($account->business_type)->toBe('individual')
        ->and($account->individual->first_name)->toBe('Ada')
        ->and($account->individual->id_number_provided)->toBeTrue()
        ->and($account->tos_acceptance->date)->toBeInt()
        ->and($changed->company->name)->toBe('Pots Ltd')
        ->and(stripe()->tokens->retrieve($token->id)->used)->toBeTrue();
});

it('makes a person with a token, which works once', function () {
    $account = stripe()->accounts->create(['type' => 'custom', 'country' => 'US', 'capabilities' => ['transfers' => ['requested' => true]]]);
    $token = stripe()->tokens->create(['person' => ['first_name' => 'Grace', 'relationship' => ['owner' => true, 'percent_ownership' => 60]]]);
    $person = stripe()->accounts->createPerson($account->id, ['person_token' => $token->id]);

    expect($token->id)->toStartWith('cpt_')
        ->and($person->first_name)->toBe('Grace')
        ->and($person->relationship->owner)->toBeTrue()
        ->and(refusal(fn () => stripe()->accounts->createPerson($account->id, ['person_token' => $token->id])))->toBe([400, 'token_already_used', 'person_token'])
        ->and(refusal(fn () => stripe()->accounts->update($account->id, ['account_token' => 'ct_unknown'])))->toBe([400, 'resource_missing', 'account_token']);
});
