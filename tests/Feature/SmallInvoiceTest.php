<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Invoice;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** A final invoice for one piece of work. */
function invoiceFor(string $customer, int $amount): Invoice
{
    stripe()->invoiceItems->create(['customer' => $customer, 'amount' => $amount, 'currency' => 'gbp']);
    $draft = stripe()->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include']);

    return stripe()->invoices->finalizeInvoice($draft->id);
}

/** @return list<list<mixed>> The type, the amount and the balance after it, oldest first. */
function movesOf(string $customer): array
{
    return array_map(fn ($move) => [$move->type, $move->amount, $move->ending_balance], array_reverse(stripe()->customers->allBalanceTransactions($customer)->data));
}

// https://docs.stripe.com/billing/customer/balance
it('leaves an invoice that is too small for the next one', function () {
    $customer = member();
    [$first, $second, $third] = [invoiceFor($customer, 10), invoiceFor($customer, 15), invoiceFor($customer, 20)];

    expect([$first->status, $first->amount_due, $first->ending_balance])->toBe(['paid', 0, 10])
        ->and([$second->status, $second->starting_balance, $second->ending_balance])->toBe(['paid', 10, 25])
        ->and([$third->status, $third->starting_balance, $third->ending_balance, $third->amount_due])->toBe(['open', 25, 0, 45])
        ->and($this->fake)->toHaveCapturedTimes(0)
        ->and(movesOf($customer))->toBe([
            ['invoice_too_small', 10, 10],
            ['applied_to_invoice', -10, 0],
            ['invoice_too_small', 25, 25],
            ['applied_to_invoice', -25, 0],
        ]);
    stripe()->invoices->pay($third->id);
    expect($this->fake)->toHaveCaptured(45, 'gbp');
});

it('leaves what a credit does not cover when that is too small', function () {
    $customer = member();
    stripe()->customers->createBalanceTransaction($customer, ['amount' => -990, 'currency' => 'gbp']);

    expect(invoiceFor($customer, 1000)->status)->toBe('paid')
        ->and(array_slice(movesOf($customer), 1))->toBe([['applied_to_invoice', 990, 0], ['invoice_too_small', 10, 10]]);
});

it('leaves what a credit note does not cover when that is too small', function () {
    $customer = member();
    $invoice = invoiceFor($customer, 1000)->id;
    stripe()->creditNotes->create(['invoice' => $invoice, 'amount' => 990]);
    $after = stripe()->invoices->retrieve($invoice);

    expect([$after->status, $after->amount_due, $after->amount_remaining])->toBe(['paid', 0, 0])
        ->and(movesOf($customer))->toBe([['invoice_too_small', 10, 10]])
        ->and(eventTypes())->toContain('invoice.paid')->toContain('payment_intent.canceled')
        ->and(stripe()->paymentIntents->all()->data[0]->toArray())->toMatchArray(['amount' => 1000, 'status' => 'canceled', 'cancellation_reason' => 'duplicate'])
        ->and($this->fake)->toHaveCapturedTimes(0);
});

it('asks for less after a credit note that leaves enough', function () {
    stripe()->creditNotes->create(['invoice' => invoiceFor(member(), 1000)->id, 'amount' => 970]);

    expect(stripe()->paymentIntents->all()->data[0]->amount)->toBe(30);
});

it('starts a subscription that is too small to charge, and sets up a card', function () {
    $customer = member(null);
    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly(10)]], 'expand' => ['latest_invoice', 'pending_setup_intent']]);

    expect($subscription->status)->toBe('active')
        ->and([$subscription->latest_invoice->status, $subscription->latest_invoice->ending_balance])->toBe(['paid', 10])
        ->and($subscription->pending_setup_intent->status)->toBe('requires_payment_method')
        ->and(stripe()->subscriptions->create(['customer' => member(), 'items' => [['price' => monthly(10)]]])->pending_setup_intent)->toBeNull()
        ->and(eventTypes())->toContain('setup_intent.succeeded')->not->toContain('payment_intent.created');
});

it('charges a small subscription once enough has come together', function () {
    $customer = member();
    $id = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly(10)]]])->id;
    $balances = [];
    foreach ([1, 2, 3] as $period) {
        $this->fake->subscription($id)->renews();
        $balances[] = stripe()->customers->retrieve($customer)->balance;
    }

    expect($balances)->toBe([20, 0, 10])->and($this->fake)->toHaveCaptured(30, 'gbp')->toHaveCapturedTimes(1);
});

it('completes a page in Checkout for a small subscription', function () {
    $page = stripe()->checkout->sessions->create(['mode' => 'subscription', 'customer' => $customer = member(), 'success_url' => 'https://shop.test', 'line_items' => [['price' => monthly(10), 'quantity' => 1]]])->id;
    $complete = fn () => $this->fake->checkout($page)->completes();
    if (Version::isBefore('2025-03-31.basil')) {
        expect($complete)->toThrow(StripeFakeException::class, 'too small to charge');

        return;
    }
    $complete();
    $move = stripe()->customers->allBalanceTransactions($customer)->data[0];

    expect(stripe()->checkout->sessions->retrieve($page)->payment_status)->toBe('paid')
        ->and([$move->type, $move->amount])->toBe(['invoice_too_small', 10])
        ->and(stripe()->customers->retrieve($customer)->balance)->toBe(10);
});

it('says once what a small subscription leaves, with the flexible billing mode', function (?string $mode) {
    stripe()->customers->createBalanceTransaction($customer = member(), ['amount' => -990, 'currency' => 'gbp']);
    $id = stripe()->subscriptions->create(($mode === null ? [] : ['billing_mode' => ['type' => $mode]]) + ['customer' => $customer, 'items' => [['price' => monthly()]]])->id;
    $isOlder = $mode === null ? Version::isBefore('2025-09-30.clover') : $mode === 'classic';

    expect(array_slice(movesOf($customer), 1))->toBe($isOlder ? [['applied_to_invoice', 990, 0], ['invoice_too_small', 10, 10]] : [['invoice_too_small', 1000, 10]]);

    stripe()->customers->createBalanceTransaction($customer, ['amount' => -1000, 'currency' => 'gbp']);
    $this->fake->subscription($id)->renews();
    expect(array_slice(movesOf($customer), $isOlder ? 4 : 3))->toBe($isOlder
        ? [['applied_to_invoice', 990, 0], ['invoice_too_small', 10, 10]]
        : [['invoice_too_small', 10, -980], ['applied_to_invoice', 990, 10]]);
})->with(['the usual mode' => [null]] + (Version::isBefore('2025-06-30.basil') ? [] : ['classic' => ['classic'], 'flexible' => ['flexible']]));
