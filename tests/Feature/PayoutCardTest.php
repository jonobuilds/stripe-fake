<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;

// https://docs.stripe.com/connect/payouts-debit-cards What Stripe answers was checked in Stripe test mode on 2026-12-30.

beforeEach(function () {
    $this->fake = StripeFake::install();
    $this->id = $this->fake->connectAccount('acct_seller')->id;
    $this->seller = ['stripe_account' => $this->id];
});

function debitCard(string $token = 'tok_visa_debit', array $more = [], string $account = 'acct_seller'): mixed
{
    return stripe()->accounts->createExternalAccount($account, ['external_account' => $token] + $more);
}

function earned(int $amount = 10000): void
{
    stripe()->paymentIntents->create(confirmed('pm_card_bypassPending', ['amount' => $amount, 'currency' => 'usd']), ['stripe_account' => 'acct_seller']);
}

it('adds a debit card to a connected account', function () {
    $card = debitCard(more: ['metadata' => ['a' => 'b']]);

    expect($card->id)->toStartWith('card_')
        ->and(array_intersect_key($card->toArray(), array_flip(['object', 'account', 'available_payout_methods', 'brand', 'country', 'currency', 'cvc_check', 'default_for_currency', 'exp_month', 'funding', 'last4', 'metadata', 'status'])))->toEqual([
            'object' => 'card', 'account' => $this->id, 'available_payout_methods' => ['standard', 'instant'], 'brand' => 'Visa', 'country' => 'US', 'currency' => 'usd', 'cvc_check' => 'pass',
            'default_for_currency' => false, 'exp_month' => 12, 'funding' => 'debit', 'last4' => '5556', 'metadata' => ['a' => 'b'], 'status' => 'new',
        ])
        ->and($this->fake->lastEvent('account.external_account.created')->decoded()->data->object->id)->toBe($card->id);
});

it('makes an account with a debit card', function () {
    $account = stripe()->accounts->create(['type' => 'custom', 'country' => 'US', 'capabilities' => ['transfers' => ['requested' => true]], 'external_account' => 'tok_mastercard_debit_us_transferSuccess']);

    expect($account->external_accounts->data)->toHaveCount(1)
        ->and([$account->external_accounts->data[0]->last4, $account->external_accounts->data[0]->brand, $account->external_accounts->data[0]->default_for_currency])->toBe(['8210', 'MasterCard', true])
        ->and($account->requirements->currently_due)->not->toContain('external_account');
});

it('lists cards and bank accounts together', function () {
    $card = debitCard()->id;
    $bank = stripe()->accounts->createExternalAccount($this->id, ['external_account' => 'btok_us_verified']);
    $list = fn (array $params = []): array => array_column(stripe()->accounts->allExternalAccounts($this->id, $params)->toArray()['data'], 'id');
    $default = $list()[0];

    expect($list())->toBe([$default, $bank->id, $card])
        ->and($list(['object' => 'card']))->toBe([$card])
        ->and($list(['object' => 'bank_account']))->toBe([$default, $bank->id])
        ->and($bank->available_payout_methods)->toBe(['standard', 'instant'])
        ->and(stripe()->accounts->retrieveExternalAccount($this->id, $card)->object)->toBe('card');

    stripe()->accounts->updateExternalAccount($this->id, $card, ['default_for_currency' => true]);
    expect($list())->toBe([$card, $bank->id, $default])
        ->and(stripe()->accounts->retrieveExternalAccount($this->id, $default)->default_for_currency)->toBeFalse()
        ->and(fn () => stripe()->accounts->deleteExternalAccount($this->id, $card))->toThrow('default external account');
});

it('changes and deletes a card', function () {
    $id = debitCard()->id;

    $card = stripe()->accounts->updateExternalAccount($this->id, $id, ['exp_month' => 11, 'exp_year' => 2099, 'name' => 'Jenny Rosen', 'address_line1' => '1 Main Street', 'address_zip' => '94111']);
    expect([$card->exp_month, $card->exp_year, $card->name, $card->address_line1_check, $card->address_zip_check])->toBe([11, 2099, 'Jenny Rosen', 'pass', 'pass'])
        ->and(thrownBy(fn () => stripe()->accounts->updateExternalAccount($this->id, $id, ['account_holder_name' => 'x']))->getStripeCode())->toBe('parameter_unknown')
        ->and(thrownBy(fn () => stripe()->accounts->updateExternalAccount($this->id, $id, ['exp_month' => 13]))->getStripeCode())->toBe('invalid_expiry_month')
        ->and(stripe()->accounts->deleteExternalAccount($this->id, $id)->toArray())->toBe(['id' => $id, 'object' => 'card', 'currency' => 'usd', 'deleted' => true])
        ->and(thrownBy(fn () => stripe()->accounts->retrieveExternalAccount($this->id, $id))->getHttpStatus())->toBe(404);
});

it('refuses other cards', function (string $token, ?string $code, ?string $param = null) {
    $error = thrownBy(fn () => debitCard($token));

    expect([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()?->param])->toBe([400, $code, $param]);
})->with([
    'a credit card' => ['tok_visa', 'invalid_card_type'],
    'American Express' => ['tok_amex', 'invalid_card_type'],
    'a prepaid card' => ['tok_mastercard_prepaid', 'instant_payouts_unsupported'],
    'a card of another country' => ['tok_visa_debit_gb_transferSuccess', null],
    'no card' => ['tok_nope', 'resource_missing', 'external_account'],
]);

it('takes the debit cards of other countries', function (string $country, string $token, string $currency) {
    $id = $this->fake->connectAccount(country: $country)->id;

    expect(debitCard($token, account: $id)->currency)->toBe($currency);
})->with([['GB', 'tok_visa_debit_gb_transferSuccess', 'gbp'], ['DE', 'tok_mastercard_debit_fr_transferSuccess', 'eur'], ['SG', 'tok_visa_debit_sg_transferFail', 'sgd']]);

it('pays out to a card', function () {
    earned();
    $card = debitCard()->id;

    $payout = stripe()->payouts->create(['amount' => 4000, 'currency' => 'usd', 'method' => 'instant', 'destination' => $card], $this->seller);
    expect([$payout->type, $payout->destination, $payout->status, $payout->arrival_date])->toBe(['card', $card, 'pending', $payout->created]);

    $this->fake->payout($payout->id)->arrives();
    expect(stripe()->payouts->retrieve($payout->id, [], $this->seller)->status)->toBe('paid')
        ->and(array_column(stripe()->payouts->all(['destination' => $card], $this->seller)->toArray()['data'], 'id'))->toBe([$payout->id])
        ->and(fn () => stripe()->payouts->reverse($payout->id, [], $this->seller))->toThrow('United States or Canada');
});

it('pays out to the card when it is the default', function () {
    earned();
    $card = debitCard(more: ['default_for_currency' => true])->id;

    expect(stripe()->payouts->create(['amount' => 100, 'currency' => 'usd'], $this->seller)->destination)->toBe($card);
});

it('fails for the card that always does', function () {
    earned();
    $payout = stripe()->payouts->create(['amount' => 4000, 'currency' => 'usd', 'destination' => debitCard('tok_visa_debit_us_transferFail')->id], $this->seller)->id;

    $this->fake->timePasses('2 days');

    $payout = stripe()->payouts->retrieve($payout, [], $this->seller);
    expect([$payout->status, $payout->failure_code])->toBe(['failed', 'declined'])
        ->and(stripe()->balance->retrieve([], $this->seller)->available[0]->amount)->toBeGreaterThan(4000);
});

it('makes no instant payout to a card that takes none', function () {
    earned();
    $card = debitCard('tok_visa_debit_us_instantPayoutUnsupported');
    $pay = fn (string $method): mixed => stripe()->payouts->create(['amount' => 100, 'currency' => 'usd', 'method' => $method, 'destination' => $card->id], $this->seller);

    expect($card->available_payout_methods)->toBe(['standard'])
        ->and(thrownBy(fn () => $pay('instant'))->getStripeCode())->toBe('instant_payouts_unsupported')
        ->and($pay('standard')->status)->toBe('pending');
});

it('makes a token of a bank account', function () {
    $token = stripe()->tokens->create(['bank_account' => ['country' => 'US', 'currency' => 'usd', 'account_holder_name' => 'Jenny Rosen', 'account_holder_type' => 'individual', 'routing_number' => '110000000', 'account_number' => '000123456789']]);

    expect($token->id)->toStartWith('btok_')
        ->and([$token->type, $token->used, $token->bank_account->last4, $token->bank_account->account_holder_name, $token->bank_account->status])->toBe(['bank_account', false, '6789', 'Jenny Rosen', 'new']);

    $bank = stripe()->accounts->createExternalAccount($this->id, ['external_account' => $token->id]);
    expect([$bank->object, $bank->last4, $bank->account])->toBe(['bank_account', '6789', $this->id])
        ->and(stripe()->tokens->retrieve($token->id)->used)->toBeTrue()
        ->and(thrownBy(fn () => debitCard($token->id))->getStripeCode())->toBe('token_already_used')
        ->and(thrownBy(fn () => stripe()->tokens->create(['bank_account' => ['country' => 'US']]))->getError()->param)->toBe('bank_account[account_number]');
});

it('shows a test token of a bank account', function () {
    $token = stripe()->tokens->retrieve('btok_us_verified');

    expect([$token->type, $token->bank_account->status, $token->bank_account->routing_number])->toBe(['bank_account', 'verified', '110000000'])
        ->and($token->bank_account->toArray())->not->toHaveKey('available_payout_methods');
});
