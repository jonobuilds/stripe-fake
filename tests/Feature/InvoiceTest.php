<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Contract\PlanStories;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Invoice;

/*
 * Invoices that the application makes itself. Every status, amount, error and event comes from Stripe test mode, checked
 * on 2026-12-28.
 *
 * https://docs.stripe.com/invoicing/integration
 */

const FINALIZED = ['payment_intent.created', 'invoice.updated', 'invoice.finalized'];
const INCLUDE_ITEMS = ['pending_invoice_items_behavior' => 'include'];

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** A draft of 10.00 for work done. */
function draftFor(string $customer, array $extra = [], int $amount = 1000): Invoice
{
    stripe()->invoiceItems->create(['customer' => $customer, 'amount' => $amount, 'currency' => 'gbp', 'description' => 'Work']);

    return stripe()->invoices->create($extra + INCLUDE_ITEMS + ['customer' => $customer]);
}

function openFor(string $customer, array $extra = [], int $amount = 1000): Invoice
{
    return stripe()->invoices->finalizeInvoice(draftFor($customer, $extra, $amount)->id);
}

/** The status of the payment of an invoice, and what it is for. */
function paymentFor(Invoice $invoice): array
{
    $invoice = stripe()->invoices->retrieve($invoice->id, ['expand' => [Version::isBefore('2025-03-31.basil') ? 'payment_intent' : 'payments']]);
    $payment = Version::isBefore('2025-03-31.basil') ? $invoice->payment_intent : stripe()->paymentIntents->retrieve($invoice->payments->data[0]->payment->payment_intent);

    return [$payment->status, $payment->amount, $payment->description];
}

it('makes, finalises and pays an invoice', function () {
    $customer = member();
    $draft = draftFor($customer, ['description' => 'Thank you', 'metadata' => ['order' => '7']]);

    expect([$draft->status, $draft->billing_reason, $draft->total, $draft->amount_due, $draft->auto_advance, $draft->number])->toBe(['draft', 'manual', 1000, 1000, false, null])
        ->and([$draft->description, $draft->metadata->toArray()])->toBe(['Thank you', ['order' => '7']])
        ->and($draft->lines->data[0]->description)->toBe('Work');

    $open = null;
    $finalizing = listenTo(function () use ($draft, &$open) {
        $open = stripe()->invoices->finalizeInvoice($draft->id);
    });

    expect($open->status)->toBe('open')
        ->and($open->number)->not->toBeNull()
        ->and($open->hosted_invoice_url)->toStartWith('https://')
        ->and(paymentFor($open))->toBe(['requires_confirmation', 1000, 'Payment for Invoice'])
        ->and($finalizing)->toBe(FINALIZED);

    $paid = null;
    $paying = listenTo(function () use ($draft, &$paid) {
        $paid = stripe()->invoices->pay($draft->id);
    });

    expect([$paid->status, $paid->amount_paid, $paid->amount_remaining, $paid->attempt_count])->toBe(['paid', 1000, 0, 1])
        ->and($paying)->toBe(['charge.succeeded', 'payment_intent.succeeded', 'invoice.updated', 'invoice.paid', 'invoice.payment_succeeded']);
    expect($this->fake)->toHaveCaptured(1000, 'gbp');
});

it('pays a draft in one go', function () {
    $draft = draftFor(member());
    $events = listenTo(fn () => stripe()->invoices->pay($draft->id));

    expect(stripe()->invoices->retrieve($draft->id)->status)->toBe('paid')
        ->and($events)->toBe(['payment_intent.created', 'charge.succeeded', 'payment_intent.succeeded', 'invoice.updated', 'invoice.finalized', 'invoice.paid', 'invoice.payment_succeeded']);
});

it('leaves a declined invoice open for another card', function () {
    $customer = member(BROKEN);
    $open = openFor($customer);
    $error = thrownBy(fn () => stripe()->invoices->pay($open->id));

    expect($error)->toBeInstanceOf(CardException::class)
        ->and($error->getDeclineCode())->toBe('generic_decline')
        ->and($error->getError()->payment_intent->status)->toBe('requires_payment_method')
        ->and(progress(stripe()->invoices->retrieve($open->id)))->toBe(['open', true, 1, false, false]);

    expect(stripe()->invoices->pay($open->id, ['payment_method' => savedCard($customer)])->status)->toBe('paid');
});

it('lets a test choose how the payment of an invoice ends', function () {
    $open = openFor(member());
    $this->fake->nextConfirmation()->declines('insufficient_funds');

    expect(thrownBy(fn () => stripe()->invoices->pay($open->id))->getDeclineCode())->toBe('insufficient_funds')
        ->and(stripe()->invoices->pay($open->id)->status)->toBe('paid');
});

it('waits for the customer to authenticate the payment of an invoice', function () {
    $open = openFor(member('pm_card_authenticationRequired'));
    $error = thrownBy(fn () => stripe()->invoices->pay($open->id));

    expect($error)->toBeInstanceOf(CardException::class)
        ->and($error->getError()->code)->toBe('invoice_payment_intent_requires_action')
        ->and(progress(stripe()->invoices->retrieve($open->id)))->toBe(['open', true, 0, false, false])
        ->and(paymentFor($open)[0])->toBe('requires_action');
});

it('needs a card to pay an invoice', function () {
    $open = openFor(member(null));
    $error = thrownBy(fn () => stripe()->invoices->pay($open->id));

    expect([$error->getHttpStatus(), $error->getError()->code, $error->getError()->param])->toBe([402, 'missing', 'card'])
        ->and(progress(stripe()->invoices->retrieve($open->id)))->toBe(['open', true, 1, false, false]);
    expect(thrownBy(fn () => stripe()->invoices->pay($open->id, ['payment_method' => 'pm_card_visa']))->getError()->param)->toBe('payment_method');
});

it('records an invoice that was paid elsewhere', function () {
    $open = openFor(member(null));
    $events = listenTo(fn () => stripe()->invoices->pay($open->id, ['paid_out_of_band' => true]));
    $paid = stripe()->invoices->retrieve($open->id);

    expect($paid->status)->toBe('paid')
        ->and($paid->amount_paid)->toBe(Version::isBefore('2025-03-31.basil') ? 0 : 1000)
        ->and($events)->toBe(['invoice.updated', 'invoice.paid', 'payment_intent.canceled']);
    expect($this->fake)->toHaveCapturedTimes(0);
});

it('voids an invoice or gives up on it', function () {
    $open = openFor(member());
    $marking = listenTo(fn () => stripe()->invoices->markUncollectible($open->id));

    expect(stripe()->invoices->retrieve($open->id)->status)->toBe('uncollectible')
        ->and($marking)->toBe(['invoice.updated', 'invoice.marked_uncollectible']);

    $voiding = listenTo(fn () => stripe()->invoices->voidInvoice($open->id));

    expect(stripe()->invoices->retrieve($open->id)->status)->toBe('void')
        ->and(paymentFor($open)[0])->toBe('canceled')
        ->and($voiding)->toBe(['invoice.updated', 'invoice.voided', 'payment_intent.canceled']);
});

it('takes the money of an invoice that was given up on', function () {
    $open = openFor(member());
    stripe()->invoices->markUncollectible($open->id);

    expect(stripe()->invoices->pay($open->id)->status)->toBe('paid');
});

it('sends an invoice that the customer pays themselves', function () {
    $draft = draftFor(member(null), ['collection_method' => 'send_invoice', 'days_until_due' => 30]);
    $events = listenTo(fn () => stripe()->invoices->sendInvoice($draft->id));
    $sent = stripe()->invoices->retrieve($draft->id);

    expect([$sent->status, $sent->collection_method, $sent->due_date])->toBe(['open', 'send_invoice', $draft->created + 30 * DAY])
        ->and($events)->toBe([...FINALIZED, 'invoice.sent']);
});

it('refuses steps that do not fit the status', function (callable $before, callable $step) {
    $draft = draftFor(member());
    $before($draft->id);
    $error = thrownBy(fn () => $step($draft->id));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and([$error->getHttpStatus(), $error->getError()->code])->toBe([400, null]);
})->with([
    'void a draft' => [fn () => null, fn ($id) => stripe()->invoices->voidInvoice($id)],
    'give up on a draft' => [fn () => null, fn ($id) => stripe()->invoices->markUncollectible($id)],
    'send one that is charged' => [fn () => null, fn ($id) => stripe()->invoices->sendInvoice($id)],
    'finalise twice' => [fn ($id) => stripe()->invoices->finalizeInvoice($id), fn ($id) => stripe()->invoices->finalizeInvoice($id)],
    'delete an open one' => [fn ($id) => stripe()->invoices->finalizeInvoice($id), fn ($id) => stripe()->invoices->delete($id)],
    'pay twice' => [fn ($id) => stripe()->invoices->pay($id), fn ($id) => stripe()->invoices->pay($id)],
    'void a paid one' => [fn ($id) => stripe()->invoices->pay($id), fn ($id) => stripe()->invoices->voidInvoice($id)],
    'change a paid one' => [fn ($id) => stripe()->invoices->pay($id), fn ($id) => stripe()->invoices->update($id, ['description' => 'x'])],
    'pay a void one' => [function ($id) {
        stripe()->invoices->finalizeInvoice($id);
        stripe()->invoices->voidInvoice($id);
    }, fn ($id) => stripe()->invoices->pay($id)],
]);

it('changes and deletes a draft', function () {
    $customer = member();
    $draft = draftFor($customer);
    $changed = stripe()->invoices->update($draft->id, ['description' => 'New', 'footer' => 'Bye', 'auto_advance' => true, 'metadata' => ['a' => 'b']]);

    expect([$changed->description, $changed->footer, $changed->auto_advance, $changed->metadata->toArray()])->toBe(['New', 'Bye', true, ['a' => 'b']])
        ->and($changed->next_payment_attempt)->toBeGreaterThan($draft->created);

    $events = listenTo(fn () => expect(stripe()->invoices->delete($draft->id)->isDeleted())->toBeTrue());

    expect($events)->toBe(['invoiceitem.deleted', 'invoice.deleted'])
        ->and(thrownBy(fn () => stripe()->invoices->retrieve($draft->id))->getHttpStatus())->toBe(404)
        ->and(stripe()->invoiceItems->all(['customer' => $customer])->data)->toBe([]);
});

it('settles an invoice that costs nothing, or too little to charge', function (int $amount, int $due, int $balance) {
    $customer = member();
    $invoice = openFor($customer, amount: $amount);

    expect([$invoice->status, $invoice->total, $invoice->amount_due, $invoice->ending_balance, $invoice->attempt_count])->toBe(['paid', $amount, $due, $balance, 0])
        ->and(stripe()->customers->retrieve($customer)->balance)->toBe($balance);
    expect($this->fake)->toHaveCapturedTimes(0);
})->with(['nothing' => [0, 0, 0], 'a credit' => [-500, 0, -500], 'too little' => [10, 0, 10]]);

it('keeps, changes and removes invoice items', function () {
    $customer = member();
    $mug = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 700, 'product_data' => ['name' => 'Mug']])->id;
    $priced = stripe()->invoiceItems->create(['customer' => $customer, 'quantity' => 2] + (Version::isBefore('2025-03-31.basil') ? ['price' => $mug] : ['pricing' => ['price' => $mug]]));
    $work = stripe()->invoiceItems->create(['customer' => $customer, 'amount' => 1000, 'currency' => 'gbp']);

    expect([$priced->amount, $priced->description, $priced->quantity])->toBe([1400, 'Mug', 2])
        ->and(stripe()->invoiceItems->update($work->id, ['amount' => 1500, 'description' => 'More'])->amount)->toBe(1500)
        ->and(stripe()->invoiceItems->update($work->id, ['quantity' => 3])->amount)->toBe(4500)
        ->and(array_column(stripe()->invoiceItems->all(['customer' => $customer])->data, 'id'))->toBe([$work->id, $priced->id])
        ->and(stripe()->invoiceItems->delete($work->id)->isDeleted())->toBeTrue()
        ->and(thrownBy(fn () => stripe()->invoiceItems->retrieve($work->id))->getHttpStatus())->toBe(404);
});

it('adds an item to a draft, but not to an open invoice', function () {
    $customer = member();
    $draft = stripe()->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'exclude']);
    $item = stripe()->invoiceItems->create(['customer' => $customer, 'invoice' => $draft->id, 'amount' => 1000, 'currency' => 'gbp']);

    expect($item->invoice)->toBe($draft->id)
        ->and(stripe()->invoices->retrieve($draft->id)->total)->toBe(1000)
        ->and(stripe()->invoiceItems->update($item->id, ['amount' => 900])->amount)->toBe(900)
        ->and(stripe()->invoices->finalizeInvoice($draft->id)->total)->toBe(900)
        ->and(thrownBy(fn () => stripe()->invoiceItems->create(['customer' => $customer, 'invoice' => $draft->id, 'amount' => 1, 'currency' => 'gbp']))->getError()->code)->toBe('invoice_not_editable')
        ->and(thrownBy(fn () => stripe()->invoiceItems->update($item->id, ['amount' => 1]))->getHttpStatus())->toBe(400)
        ->and(thrownBy(fn () => stripe()->invoiceItems->delete($item->id))->getHttpStatus())->toBe(400);
});

it('names what is missing for an invoice or an item', function (callable $call, ?string $code, ?string $param) {
    $error = thrownBy(fn () => $call(member()));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and([$error->getHttpStatus(), $error->getError()->code, $error->getError()->param])->toBe([400, $code, $param]);
})->with([
    'invoice without customer' => [fn () => stripe()->invoices->create([]), 'parameter_missing', null],
    'invoice for an unknown customer' => [fn () => stripe()->invoices->create(['customer' => 'cus_unknown']), 'resource_missing', 'customer'],
    'invoice to send without a date' => [fn ($customer) => stripe()->invoices->create(['customer' => $customer, 'collection_method' => 'send_invoice']), null, null],
    'item without customer' => [fn () => stripe()->invoiceItems->create(['amount' => 1, 'currency' => 'gbp']), 'parameter_missing', null],
    'item without currency' => [fn ($customer) => stripe()->invoiceItems->create(['customer' => $customer, 'amount' => 1]), null, null],
    'item with a recurring price' => [fn ($customer) => stripe()->invoiceItems->create(['customer' => $customer] + (Version::isBefore('2025-03-31.basil') ? ['price' => monthly()] : ['pricing' => ['price' => monthly()]])), null, 'price'],
    'item for an unknown invoice' => [fn ($customer) => stripe()->invoiceItems->create(['customer' => $customer, 'amount' => 1, 'currency' => 'gbp', 'invoice' => 'in_unknown']), 'resource_missing', 'invoice'],
    'item with quantity and amount' => [fn ($customer) => stripe()->invoiceItems->create(['customer' => $customer, 'amount' => 1, 'quantity' => 2, 'currency' => 'gbp']), null, 'amount'],
]);

it('puts what waits for a customer on the next invoice of their subscription', function () {
    $subscription = subscribe();
    stripe()->invoiceItems->create(['customer' => $subscription->customer, 'amount' => 250, 'currency' => 'gbp', 'description' => 'Extra']);
    $this->fake->subscription($subscription->id)->renews();
    $invoice = invoiceOf(again($subscription));

    expect($invoice->total)->toBe(1250)
        ->and(array_column($invoice->lines->data, 'amount'))->toBe([250, 1000]);
});

it('lists the lines of an invoice', function () {
    $customer = member();
    stripe()->invoiceItems->create(['customer' => $customer, 'amount' => 250, 'currency' => 'gbp']);
    $lines = stripe()->invoices->allLines(draftFor($customer)->id, ['limit' => 1]);

    expect($lines->data)->toHaveCount(1)
        ->and($lines->has_more)->toBeTrue();
});

it('uses the balance of a customer for their next invoice', function () {
    $customer = member();
    $credit = stripe()->customers->createBalanceTransaction($customer, ['amount' => -700, 'currency' => 'gbp', 'description' => 'Sorry']);

    expect([$credit->object, $credit->type, $credit->amount, $credit->ending_balance])->toBe(['customer_balance_transaction', 'adjustment', -700, -700])
        ->and(stripe()->customers->retrieve($customer)->balance)->toBe(-700);

    $draft = draftFor($customer);
    $open = stripe()->invoices->finalizeInvoice($draft->id);

    expect([$draft->amount_due, $draft->starting_balance, $draft->ending_balance])->toBe([300, -700, null])
        ->and([$open->amount_due, $open->starting_balance, $open->ending_balance])->toBe([300, -700, 0])
        ->and(paymentFor($open)[1])->toBe(300)
        ->and(stripe()->customers->retrieve($customer)->balance)->toBe(0);

    stripe()->invoices->voidInvoice($open->id);

    expect(stripe()->customers->retrieve($customer)->balance)->toBe(-700)
        ->and(array_map(fn ($transaction) => [$transaction->type, $transaction->amount], stripe()->customers->allBalanceTransactions($customer)->data))
        ->toBe([['unapplied_from_invoice', -700], ['applied_to_invoice', 700], ['adjustment', -700]]);
});

it('sets the balance of a customer', function () {
    $customer = member();

    expect(stripe()->customers->update($customer, ['balance' => 50])->balance)->toBe(50)
        ->and(stripe()->customers->create(['balance' => -20])->balance)->toBe(-20);
    $transaction = stripe()->customers->allBalanceTransactions($customer)->data[0];
    stripe()->customers->updateBalanceTransaction($customer, $transaction->id, ['description' => 'New']);

    expect(stripe()->customers->retrieveBalanceTransaction($customer, $transaction->id)->description)->toBe('New')
        ->and(thrownBy(fn () => stripe()->customers->retrieveBalanceTransaction($customer, 'cbtxn_unknown'))->getHttpStatus())->toBe(404)
        ->and(thrownBy(fn () => stripe()->customers->createBalanceTransaction($customer, ['amount' => 0, 'currency' => 'gbp']))->getHttpStatus())->toBe(400);
});

it('pays the open invoice of a subscription', function () {
    $subscription = subscribe(extra: ['payment_behavior' => 'default_incomplete']);

    expect(stripe()->invoices->pay($subscription->latest_invoice)->status)->toBe('paid')
        ->and(again($subscription)->status)->toBe('active');
});

it('shows what the next invoice will be', function () {
    $subscription = subscribe(extra: ['items' => [['price' => weekly(700)]]]);
    $items = [['id' => $subscription->items->data[0]->id, 'price' => weekly(1400)]];
    $at = periodOf($subscription)[0] + 3 * DAY;
    $preview = fn (array $change = []) => Version::isBefore('2025-03-31.basil')
        ? stripe()->invoices->upcoming(['subscription' => $subscription->id] + array_combine(array_map(fn ($name) => "subscription_{$name}", array_keys($change)), $change))
        : stripe()->invoices->createPreview(['subscription' => $subscription->id] + ($change === [] ? [] : ['subscription_details' => $change]));

    expect($preview()->total)->toBe(700)
        ->and($preview()->billing_reason)->toBe('upcoming')
        ->and($preview()->period_end)->toBe(periodOf($subscription)[1])
        ->and(array_column($preview(['items' => $items, 'proration_date' => $at])->lines->data, 'amount'))->toBe([-400, 800, 1400])
        ->and($preview(['items' => $items, 'proration_date' => $at, 'proration_behavior' => 'always_invoice'])->total)->toBe(400)
        ->and(again($subscription)->toArray())->toEqual($subscription->toArray())
        ->and(stripe()->invoiceItems->all(['customer' => $subscription->customer])->data)->toBe([]);
});

// Checked in Stripe test mode on 2026-12-28.
it('changes some details of an invoice that is final', function (?string $end, string $field, bool $isAllowed) {
    $invoice = openFor(customer());
    if ($end !== null) {
        stripe()->invoices->{$end}($invoice->id, $end === 'pay' ? ['paid_out_of_band' => true] : []);
    }
    $change = fn () => stripe()->invoices->update($invoice->id, [$field => $field === 'auto_advance' ? true : 'New']);

    if ($isAllowed) {
        expect($change()->{$field})->toBe('New');
    } else {
        expect(thrownBy($change)->getStripeParam())->toBe($field);
    }
})->with([
    'open' => [null, 'description', true],
    'given up' => ['markUncollectible', 'footer', true],
    'given up, but still collecting' => ['markUncollectible', 'auto_advance', false],
    'paid' => ['pay', 'description', false],
    'paid, for the statement' => ['pay', 'statement_descriptor', true],
    'void' => ['voidInvoice', 'footer', false],
]);

// Checked in Stripe test mode on 2026-12-28.
it('bills what waits for a customer with the invoice for their subscription', function () {
    $subscription = subscribe();
    stripe()->invoiceItems->create(['customer' => $subscription->customer, 'amount' => 300, 'currency' => 'gbp']);
    stripe()->invoiceItems->create(['customer' => $subscription->customer, 'subscription' => $subscription->id, 'amount' => 200, 'currency' => 'gbp']);

    expect(stripe()->invoices->create(['customer' => $subscription->customer, 'subscription' => $subscription->id])->total)->toBe(500);
});

// Checked in Stripe test mode on 2026-12-28.
it('says why an invoice was given up, until it is paid', function () {
    $invoice = openFor(customer());

    expect(stripe()->invoices->markUncollectible($invoice->id)->status_details->uncollectible->reason)->toBe('user_forgiven')
        ->and(stripe()->invoices->pay($invoice->id, ['paid_out_of_band' => true])->toArray())->not->toHaveKey('status_details');
})->skip(Version::isBefore('2026-09-30.endive'));

// Checked in Stripe test mode on 2026-12-28.
it('lists money that did not go through Stripe', function () {
    $invoice = openFor(customer());
    stripe()->invoices->pay($invoice->id, ['paid_out_of_band' => true]);

    expect(array_map(fn ($payment): array => [$payment->payment->type, $payment->status], stripe()->invoicePayments->all(['invoice' => $invoice->id])->data))
        ->toBe([['payment_record', 'paid'], ['payment_intent', 'canceled']]);
})->skip(Version::isBefore('2025-10-29.clover'));

// https://docs.stripe.com/api/invoices/create_preview#create_create_preview-subscription_details-trial_end
it('shows the first invoice after a trial that ends on another day', function (int $days) {
    $subscription = subscribe(extra: ['items' => [['price' => weekly(700)]], 'trial_period_days' => 14]);
    $end = $subscription->trial_end + $days * DAY;
    $change = $days === 0 ? [] : ['trial_end' => $end];
    $preview = Version::isBefore('2025-03-31.basil')
        ? stripe()->invoices->upcoming(['subscription' => $subscription->id] + ($change === [] ? [] : ['subscription_trial_end' => $end]))
        : stripe()->invoices->createPreview(['subscription' => $subscription->id] + ($change === [] ? [] : ['subscription_details' => $change]));

    expect($preview->total)->toBe(700)
        ->and($preview->period_end)->toBe($end)
        ->and($preview->created)->toBe($end) // Compared with Stripe test mode in tests/Contract/DiscountStories.php.
        ->and([$preview->lines->data[0]->period->start, $preview->lines->data[0]->period->end])->toBe([$end, $end + 7 * DAY]);
})->with(['the same day' => [0], 'later' => [5], 'earlier' => [-5]]);

// Laravel Cashier 15 shows these with upcomingInvoice(). Checked in Stripe test mode with 2023-10-16 and 2025-02-24.acacia on 2026-12-29.
it('previews the invoice items that wait, without a subscription', function () {
    $customer = customer();
    $upcoming = fn (array $params = []) => stripe()->invoices->upcoming(['customer' => $customer] + $params);
    $none = thrownBy($upcoming);
    $rate = stripe()->taxRates->create(['display_name' => 'VAT', 'percentage' => 20, 'inclusive' => false])->id;
    $coupon = stripe()->coupons->create(['percent_off' => 50, 'duration' => 'once'])->id;
    stripe()->customers->createBalanceTransaction($customer, ['amount' => -30, 'currency' => 'gbp']);
    stripe()->invoiceItems->create(['customer' => $customer, 'amount' => 100, 'currency' => 'gbp', 'description' => 'A']);
    stripe()->invoiceItems->create(['customer' => $customer, 'amount' => 200, 'currency' => 'gbp', 'description' => 'B', 'tax_rates' => [$rate]]);

    $preview = $upcoming();

    expect([$none->getHttpStatus(), $none->getStripeCode()])->toBe([404, 'invoice_upcoming_none'])
        ->and([$preview->total, $preview->tax, $preview->amount_due, $preview->starting_balance])->toBe([340, 40, 310, -30])
        ->and([$preview->billing_reason, $preview->status, $preview->subscription, $preview->next_payment_attempt])->toBe(['upcoming', 'draft', null, null])
        ->and(array_column($preview->lines->data, 'description'))->toBe(['B', 'A'])
        ->and($preview->toArray())->not->toHaveKey('id')
        ->and($upcoming(['discounts' => [['coupon' => $coupon]]])->total)->toBe(170)
        ->and(thrownBy(fn () => $upcoming(['currency' => 'usd']))->getStripeCode())->toBe('invoice_upcoming_none')
        ->and(thrownBy(fn () => $upcoming(['subscription_proration_behavior' => 'none']))->getHttpStatus())->toBe(400)
        ->and(stripe()->invoiceItems->all(['customer' => $customer, 'pending' => true])->data)->toHaveCount(2);

    stripe()->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include']);

    expect(thrownBy($upcoming)->getStripeCode())->toBe('invoice_upcoming_none');
})->skip(! Version::isBefore('2025-03-31.basil'), 'Newer versions have no such endpoint, and need a subscription for a preview.');

/** A customer who still owes 3.00, for two items. */
function owing(string $card = 'pm_card_visa'): string
{
    $customer = customer();
    stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => savedCard($customer, $card)]]);
    foreach ([100, 200] as $amount) {
        stripe()->invoiceItems->create(['customer' => $customer, 'amount' => $amount, 'currency' => 'gbp']);
    }

    return $customer;
}

function waitingItems(string $customer): int
{
    return count(stripe()->invoiceItems->all(['customer' => $customer, 'pending' => true])->data);
}

// Checked in Stripe test mode with 2023-10-16 and 2026-04-22.dahlia on 2026-12-29.
it('bills what waits with the first invoice of a subscription', function (Closure $extra, array $amounts) {
    $customer = owing();
    $created = array_count_values(eventTypes())['invoiceitem.created'];

    $subscription = stripe()->subscriptions->create($extra() + ['customer' => $customer, 'items' => [['price' => monthly()]], 'expand' => ['latest_invoice']]);

    expect(array_column($subscription->latest_invoice->lines->data, 'amount'))->toBe($amounts)
        ->and($subscription->latest_invoice->total)->toBe(array_sum($amounts))
        ->and(waitingItems($customer))->toBe(0)
        ->and(array_count_values(eventTypes())['invoiceitem.created'] - $created)->toBe(count($amounts) - 3);

    $time = $this->fake->subscription($subscription->id);
    $subscription->status === 'trialing' ? $time->trialEnds() : $time->renews();
    expect(invoiceOf(again($subscription))->total)->toBe(1000);
})->with([
    'at once' => [fn () => [], [200, 100, 1000]],
    'in a trial' => [fn () => ['trial_period_days' => 7], [200, 100, 0]],
    'after a fee' => [fn () => ['add_invoice_items' => [['price' => stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 55, 'product_data' => ['name' => 'Fee']])->id]]], [55, 200, 100, 1000]],
]);

it('bills what waits after the part of a first period', function () {
    $customer = owing();

    $invoice = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]], 'billing_cycle_anchor' => time() + 10 * DAY, 'expand' => ['latest_invoice']])->latest_invoice;

    expect(array_slice(array_column($invoice->lines->data, 'amount'), 1))->toBe([200, 100])->and(waitingItems($customer))->toBe(0);
});

it('leaves what waits when a subscription bills nothing yet', function () {
    $customer = owing();

    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]], 'billing_cycle_anchor' => time() + 10 * DAY, 'proration_behavior' => 'none']);

    expect($subscription->latest_invoice)->toBeNull()->and(waitingItems($customer))->toBe(2);
});

it('leaves what waits when a subscription does not start', function () {
    $customer = owing('pm_card_chargeCustomerFail');
    $classic = Version::isBefore('2025-06-30.basil') ? [] : ['billing_mode' => ['type' => 'classic']];

    $error = thrownBy(fn () => stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]], 'payment_behavior' => 'error_if_incomplete'] + $classic));

    expect($error)->toBeInstanceOf(CardException::class)->and(waitingItems($customer))->toBe(2);
});

it('leaves what waits when a quote or Checkout starts the subscription', function () {
    $customer = owing();
    $price = monthly();
    $quote = stripe()->quotes->create(['customer' => $customer, 'line_items' => [['price' => $price]]])->id;
    stripe()->quotes->finalizeQuote($quote);
    $byQuote = stripe()->subscriptions->retrieve(stripe()->quotes->accept($quote)->subscription);
    $session = stripe()->checkout->sessions->create(['mode' => 'subscription', 'customer' => $customer, 'line_items' => [['price' => $price, 'quantity' => 1]], 'success_url' => 'https://shop.test/thanks'])->id;
    $this->fake->checkout($session)->completes();
    $inCheckout = stripe()->subscriptions->retrieve(stripe()->checkout->sessions->retrieve($session)->subscription);

    expect([invoiceOf($byQuote)->total, invoiceOf($inCheckout)->total, waitingItems($customer)])->toBe([1000, 1000, 2]);
});

it('previews a new subscription with what waits', function () {
    $customer = owing();
    $preview = fn (array $details = []): array => array_column(PlanStories::preview(stripe(), ['customer' => $customer], ['items' => [['price' => monthly()]]] + $details)->lines->data, 'amount');

    expect($preview())->toBe([200, 100, 1000])->and($preview(['trial_end' => time() + 10 * DAY]))->toBe([200, 100, 0])->and(waitingItems($customer))->toBe(2);
});
