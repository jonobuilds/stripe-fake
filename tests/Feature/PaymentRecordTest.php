<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Invoice;
use Stripe\PaymentRecord;

/*
 * Payments that were made without Stripe, and invoices that are paid in parts. Checked in Stripe test mode on 2026-12-30. The stories in
 * tests/Contract/PaymentRecordStories.php compare every answer.
 *
 * https://docs.stripe.com/payments/payment-records
 */

beforeEach(function () {
    $this->fake = StripeFake::install();
    if (! Version::has('PaymentRecord')) {
        $this->markTestSkipped('Payment records are newer than this version.');
    }
});

function reported(string $customer, int $amount = 1000, ?string $outcome = 'guaranteed', array $more = []): PaymentRecord
{
    return stripe()->paymentRecords->reportPayment($more + [
        'amount_requested' => ['currency' => 'gbp', 'value' => $amount],
        'customer_details' => ['customer' => $customer],
        'initiated_at' => time() - 100,
        'payment_method_details' => ['type' => 'custom', 'custom' => ['display_name' => 'Cheque']],
        'processor_details' => ['type' => 'custom', 'custom' => ['payment_reference' => 'cheque 7']],
        ...($outcome === null ? [] : ['outcome' => $outcome, $outcome => ["{$outcome}_at" => time() - 50]]),
    ]);
}

function openFor(string $customer, int $amount = 1000): Invoice
{
    $invoice = stripe()->invoices->create(['customer' => $customer, 'currency' => 'gbp', 'auto_advance' => false]);
    stripe()->invoiceItems->create(['customer' => $customer, 'invoice' => $invoice->id, 'amount' => $amount, 'currency' => 'gbp']);

    return stripe()->invoices->finalizeInvoice($invoice->id);
}

it('pays an invoice with a cheque', function () {
    $invoice = openFor($customer = member(null));
    $record = reported($customer);
    $events = listenTo(fn () => stripe()->invoices->attachPayment($invoice->id, ['payment_record' => $record->id]));
    $paid = stripe()->invoices->retrieve($invoice->id, ['expand' => ['payments', 'amount_paid_off_stripe']]);

    expect([$paid->status, $paid->amount_paid, $paid->amount_paid_off_stripe])->toBe(['paid', 1000, 1000])
        ->and($paid->payments->data[0]->payment->payment_record)->toBe($record->id)
        ->and($events)->toContain('invoice.paid')
        ->and($this->fake)->not->toHaveCaptured(1000, 'gbp');
});

it('makes a subscription active once its first invoice is paid elsewhere', function () {
    $subscription = subscribe(null, ['payment_behavior' => 'default_incomplete']);
    $invoice = invoiceOf($subscription);
    $part = thrownBy(fn () => stripe()->invoices->attachPayment($invoice->id, ['payment_record' => reported($subscription->customer, $invoice->amount_due - 100)->id]));
    stripe()->invoices->attachPayment($invoice->id, ['payment_record' => reported($subscription->customer, $invoice->amount_due)->id]);

    expect($part->getHttpStatus())->toBe(400)
        ->and($subscription->status)->toBe('incomplete')
        ->and(again($subscription)->status)->toBe('active');
});

it('tells when a payment record of an open invoice fails', function () {
    $invoice = openFor($customer = member(null));
    $record = reported($customer, outcome: null);
    stripe()->invoices->attachPayment($invoice->id, ['payment_record' => $record->id]);
    $events = listenTo(fn () => stripe()->paymentRecords->reportPaymentAttemptFailed($record->id, ['failed_at' => time()]));
    $after = stripe()->invoices->retrieve($invoice->id);
    stripe()->paymentRecords->reportPaymentAttempt($record->id, ['initiated_at' => time(), 'outcome' => 'guaranteed', 'guaranteed' => ['guaranteed_at' => time()]]);

    expect($events)->toBe(['invoice.updated', 'invoice.payment_failed'])
        ->and([$after->status, $after->attempted])->toBe(['open', true])
        ->and(stripe()->invoices->retrieve($invoice->id)->status)->toBe('open'); // As with Stripe, a later success does not pay it.
});

it('lists payment records and their attempts', function () {
    $first = reported($customer = member(null), outcome: 'failed');
    $second = reported($customer);
    stripe()->paymentRecords->reportPaymentAttempt($first->id, ['initiated_at' => time()]);
    $all = stripe()->request('get', '/v1/payment_records', ['created_after' => $first->created], []);
    $attempts = stripe()->paymentAttemptRecords->all(['payment_record' => $first->id]);

    expect(array_column($all->data, 'id'))->toEqualCanonicalizing([$first->id, $second->id])
        ->and($attempts->data)->toHaveCount(2)
        ->and(array_column($attempts->data, 'payment_record'))->toBe([$first->id, $first->id])
        ->and(stripe()->request('get', '/v1/payment_records', ['created_before' => $first->created], [])->data)->toBe([]);
});

it('knows the custom payment methods that a test names', function () {
    $this->fake->hasCustomPaymentMethod('cpmt_cheque', 'Paper cheque');
    $record = reported(member(null), more: ['payment_method_details' => ['type' => 'custom', 'custom' => ['type' => 'cpmt_cheque']]]);

    expect($record->payment_method_details->custom->toArray())->toBe(['display_name' => 'Paper cheque', 'type' => 'cpmt_cheque'])
        ->and(fn () => $this->fake->hasCustomPaymentMethod('cheque', 'Paper cheque'))->toThrow(StripeFakeException::class);
});

it('refunds the attached payment of an invoice with a credit note', function () {
    $invoice = openFor($customer = member());
    $payment = stripe()->paymentIntents->create(confirmed(extra: ['amount' => 1000, 'customer' => $customer]));
    stripe()->invoices->attachPayment($invoice->id, ['payment_intent' => $payment->id]);
    stripe()->creditNotes->create(['invoice' => $invoice->id, 'amount' => 300, 'refund_amount' => 300]);

    expect(stripe()->refunds->all(['payment_intent' => $payment->id])->data[0]->amount)->toBe(300);
});
