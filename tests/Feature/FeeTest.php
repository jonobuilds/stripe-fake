<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\BalanceTransaction;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentIntent;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

function payIn(string $currency, int $amount = 1000, string $card = 'pm_card_visa'): PaymentIntent
{
    return stripe()->paymentIntents->create(confirmed($card, ['amount' => $amount, 'currency' => $currency, 'capture_method' => 'automatic', 'expand' => ['latest_charge.balance_transaction']]));
}

/** @return array{int, int, int, string, float|null} */
function moneyOf(BalanceTransaction $money): array
{
    return [$money->amount, $money->fee, $money->net, $money->currency, $money->exchange_rate];
}

function newestMoney(): BalanceTransaction
{
    return stripe()->balanceTransactions->all(['limit' => 1])->data[0];
}

// The fees and amounts of these payments in Stripe test mode on 2026-12-30.
it('takes a fee from every payment', function () {
    $this->fake->settlesIn('gbp');
    $this->fake->chargesFees(3.15, 20);
    $money = payIn('gbp')->latest_charge->balance_transaction;

    expect(moneyOf($money))->toBe([1000, 52, 948, 'gbp', null])
        ->and($money->fee_details[0]->toArray())->toMatchArray(['amount' => 52, 'currency' => 'gbp', 'description' => 'Stripe processing fees', 'type' => 'stripe_fee']);
});

it('converts payments in another currency, and takes a fee for that', function (string $currency, int $amount, array $money) {
    $this->fake->settlesIn('gbp', ['usd' => 0.786426, 'jpy' => 0.483954, 'eur' => 0.834366], 2);
    $this->fake->chargesFees(3.15, 20);

    expect(moneyOf(payIn($currency, $amount)->latest_charge->balance_transaction))->toBe($money);
})->with([
    ['usd', 1000, [786, 61, 725, 'gbp', 0.786426]],
    ['jpy', 1000, [484, 45, 439, 'gbp', 0.483954]],
    ['eur', 777, [648, 53, 595, 'gbp', 0.834366]],
]);

it('keeps the fee when it gives money back, and rounds the refunds to the whole', function () {
    $this->fake->settlesIn('gbp', ['eur' => 0.834366], 2);
    $this->fake->chargesFees(3.15, 20);
    $id = payIn('eur')->id;

    expect(moneyOf(stripe()->refunds->create(['payment_intent' => $id, 'amount' => 300, 'expand' => ['balance_transaction']])->balance_transaction))->toBe([-250, 0, -250, 'gbp', 0.834366])
        ->and(moneyOf(stripe()->refunds->create(['payment_intent' => $id, 'expand' => ['balance_transaction']])->balance_transaction))->toBe([-584, 0, -584, 'gbp', 0.834366]);
});

it('takes a fee for a dispute', function () {
    $this->fake->settlesIn('gbp', ['usd' => 0.786426]);
    $this->fake->chargesFees(0, dispute: 2000);
    payIn('usd', card: 'pm_card_createDispute');

    expect(moneyOf(newestMoney()))->toBe([-786, 2000, -2786, 'gbp', null])
        ->and(newestMoney()->fee_details[0]->description)->toBe('Dispute fee');
});

it('takes a fee for a direct debit that fails', function () {
    $this->fake->settlesIn('usd');
    $this->fake->chargesFees(0, failedDebit: 400);
    byBankAccount('pm_usBankAccount_noAccount');
    $this->fake->lastPayment()->failsToSettle('no_account');

    expect(newestMoney()->fee)->toBe(400);
});

it('has the balance in the currency of the account', function () {
    $this->fake->settlesIn('gbp', ['usd' => 0.5]);
    payIn('usd', card: 'pm_card_bypassPending');
    payIn('gbp', card: 'pm_card_bypassPending');

    expect(stripe()->balance->retrieve()->available)->toHaveCount(1)
        ->and(stripe()->balance->retrieve()->available[0]->toArray())->toMatchArray(['amount' => 1500, 'currency' => 'gbp']);
});

it('keeps a currency that the account keeps', function () {
    $this->fake->settlesIn('gbp', ['eur' => null]);

    expect(moneyOf(payIn('eur')->latest_charge->balance_transaction))->toBe([1000, 0, 1000, 'eur', null]);
});

// Word for word from Stripe test mode, except for the first word.
it('checks the smallest amount in the currency of the account', function () {
    $this->fake->settlesIn('gbp', ['usd' => 0.786426]);

    expect(fn () => stripe()->paymentIntents->create(['amount' => 5, 'currency' => 'usd']))->toThrow(InvalidRequestException::class, '$0.05 converts to approximately £0.04');
});

it('stops when it does not know a rate', function () {
    $this->fake->settlesIn('gbp', ['usd' => 0.79]);

    expect(fn () => payIn('eur'))->toThrow(StripeFakeException::class, 'eur');
    StripeFake::finish();
});

it('takes nothing and converts nothing by itself, also after a test that did', function () {
    $this->fake->settlesIn('gbp', ['usd' => 0.79]);
    $this->fake->chargesFees(1.5, 20);
    StripeFake::finish();
    StripeFake::install();

    expect(moneyOf(payIn('usd')->latest_charge->balance_transaction))->toBe([1000, 0, 1000, 'usd', null]);
});
