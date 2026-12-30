<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Customer;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Refund;

// Refunds, disputes, limits and invoices of payments that are not made by card. The stories compare the same with Stripe.

const SENT_BY_TRANSFER = ['payment_settings' => [
    'payment_method_types' => ['customer_balance'],
    'payment_method_options' => ['customer_balance' => ['funding_type' => 'bank_transfer', 'bank_transfer' => ['type' => 'gb_bank_transfer']]],
], 'collection_method' => 'send_invoice', 'days_until_due' => 7];

beforeEach(function () {
    $this->fake = StripeFake::install();
});

function buyer(): Customer
{
    return stripe()->customers->create(['email' => 'sam@example.com']);
}

function transfer(string $customer, int $amount): void
{
    stripe()->testHelpers->customers->fundCashBalance($customer, ['amount' => $amount, 'currency' => 'gbp']);
}

/** @param  array<string, mixed>  $extra */
function refundOfTransfer(string $customer, array $extra = []): Refund
{
    transfer($customer, 2000);
    $payment = stripe()->paymentIntents->create([
        'amount' => 2000, 'currency' => 'gbp', 'customer' => $customer, 'confirm' => true, 'payment_method_data' => ['type' => 'customer_balance'],
        'payment_method_options' => SENT_BY_TRANSFER['payment_settings']['payment_method_options'],
    ] + methodTypes('customer_balance'));

    return stripe()->refunds->create(['payment_intent' => $payment->id] + $extra);
}

// https://docs.stripe.com/refunds#refunds-requiring-action
it('asks the customer where the money of a bank transfer should go', function () {
    $refund = refundOfTransfer(buyer()->id);
    expect([$refund->status, $refund->next_action->type, $refund->next_action->display_details->email_sent->email_sent_to])->toBe(['requires_action', 'display_details', 'sam@example.com']);

    $this->fake->lastRefund()->getsBankDetails();
    expect(stripe()->refunds->retrieve($refund->id)->status)->toBe('pending');

    $this->fake->lastRefund()->succeeds();
    expect(stripe()->refunds->retrieve($refund->id)->status)->toBe('succeeded');
});

it('gives the money back to the business when such a refund is canceled', function () {
    $refund = refundOfTransfer(buyer()->id);
    stripe()->refunds->cancel($refund->id);

    expect(stripe()->refunds->retrieve($refund->id)->status)->toBe('canceled')
        ->and($this->fake->refunded('gbp'))->toBe(0)
        ->and(fn () => $this->fake->lastRefund()->getsBankDetails())->toThrow(StripeFakeException::class);
});

it('needs an email address for such a refund', function () {
    expect(fn () => refundOfTransfer(stripe()->customers->create()->id))->toThrow(InvalidRequestException::class, 'instructions_email')
        ->and(refundOfTransfer(stripe()->customers->create()->id, ['instructions_email' => 'alex@example.com'])->status)->toBe('requires_action');
});

it('does not cancel the refund of a card', function () {
    $refund = stripe()->refunds->create(['payment_intent' => paid()]);

    expect(fn () => stripe()->refunds->cancel($refund->id))->toThrow(InvalidRequestException::class);
});

// Checked in Stripe test mode on 2026-12-30.
it('refunds a direct debit that is on its way, and forgets that when the bank refuses it', function (bool $pays, string $status) {
    $refund = stripe()->refunds->create(['payment_intent' => byBankAccount('pm_usBankAccount_success')->id, 'amount' => 300]);
    expect($refund->status)->toBe('pending');

    $pays ? $this->fake->lastPayment()->settles() : $this->fake->lastPayment()->failsToSettle('no_account');
    expect(stripe()->refunds->retrieve($refund->id)->status)->toBe($status);
    if ($pays) {
        $this->fake->timePasses('1 minute');
        expect(stripe()->refunds->retrieve($refund->id)->status)->toBe('succeeded');
    }
})->with(['paid' => [true, 'pending'], 'not paid' => [false, 'failed']]);

// https://docs.stripe.com/disputes/categories
it('loses a dispute about a direct debit at once', function () {
    $payment = byBankAccount('pm_usBankAccount_success');
    expect(fn () => $this->fake->disputePayment($payment->id))->toThrow(StripeFakeException::class);

    $this->fake->lastPayment()->settles();
    $this->fake->disputePayment($payment->id);
    $dispute = stripe()->disputes->all()->data[0];

    expect([$dispute->status, $dispute->reason, $dispute->amount])->toBe(['lost', 'debit_not_authorized', 2000])
        ->and(eventTypes())->toContain('charge.dispute.created', 'charge.dispute.closed')
        ->and(fn () => stripe()->disputes->update($dispute->id, ['evidence' => ['uncategorized_text' => 'winning_evidence']]))->toThrow(InvalidRequestException::class);
});

// https://docs.stripe.com/testing#non-card-payments
it('refuses a debit above the limits of Stripe', function (string $account, string $code, string $class) {
    $error = thrownBy(fn () => byBankAccount($account));

    expect($error)->toBeInstanceOf($class)->and($error->getStripeCode())->toBe($code);
})->with([
    'a limit' => ['pm_usBankAccount_weeklyLimitExceeded', 'charge_exceeds_source_limit', CardException::class],
    'fraud' => ['pm_usBankAccount_riskLevelHighest', 'payment_intent_payment_attempt_failed', CardException::class],
]);

// https://docs.stripe.com/billing/subscriptions/bank-transfers
it('pays the invoices of a subscription with the bank transfers of its customer', function () {
    $customer = buyer()->id;
    $id = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly(2000)]]] + SENT_BY_TRANSFER)->id;
    $first = stripe()->invoices->finalizeInvoice(stripe()->subscriptions->retrieve($id)->latest_invoice);
    expect(stripe()->invoices->retrieve($first->id)->status)->toBe('open');

    transfer($customer, 1500);
    expect(stripe()->invoices->retrieve($first->id)->status)->toBe('open');
    transfer($customer, 2500);
    expect(stripe()->invoices->retrieve($first->id)->status)->toBe('paid');

    $this->fake->subscription($id)->renews(); // The rest of the money is there already.
    $second = stripe()->subscriptions->retrieve($id, ['expand' => ['latest_invoice']])->latest_invoice;
    expect($second->id)->not->toBe($first->id)->and($second->status)->toBe('paid')
        ->and(stripe()->customers->retrieveCashBalance($customer)->available?->gbp ?? 0)->toBe(0);
});

it('does not charge a bank transfer automatically', function () {
    $settings = array_intersect_key(SENT_BY_TRANSFER, ['payment_settings' => 1]);

    expect(refusal(fn () => stripe()->subscriptions->create(['customer' => customer(), 'items' => [['price' => monthly()]]] + $settings)))->toBe([400, null, 'payment_settings[payment_method_types]']);
});
