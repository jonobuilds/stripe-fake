<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Invoice;
use Stripe\PaymentIntent;

/** Stories about payments that were made without Stripe, and about invoices that are paid in parts. */
final class PaymentRecordStories
{
    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        $records = [
            'report a payment made elsewhere' => function (Story $story): void {
                $of = $story->stripe->paymentRecords;
                $at = $story->start;
                $report = fn (string $step, array $params) => $story->tell($step, fn () => $of->reportPayment($params + self::payment($story)));
                $report('open', ['description' => 'Rent', 'metadata' => ['a' => 'b'], 'customer_presence' => 'off_session', 'shipping_details' => ['name' => 'Sam', 'address' => ['country' => 'GB']]]);
                $report('guaranteed', ['outcome' => 'guaranteed', 'guaranteed' => ['guaranteed_at' => $at - 50]]);
                $report('failed', ['outcome' => 'failed', 'failed' => ['failed_at' => $at - 50]]);
                $report('canceled', ['outcome' => 'canceled', 'canceled' => ['canceled_at' => $at - 50]]);
                $report('no details', ['outcome' => 'guaranteed']);
                $report('no outcome', ['guaranteed' => ['guaranteed_at' => $at - 50]]);
                $report('other details', ['outcome' => 'failed', 'guaranteed' => ['guaranteed_at' => $at - 50]]);
                $report('too early', ['outcome' => 'guaranteed', 'guaranteed' => ['guaranteed_at' => $at - 5000]]);
                $report('in the future', ['initiated_at' => $at + 5000]);
                $report('nothing', ['amount_requested' => ['currency' => 'gbp', 'value' => 0]]);
                $report('unknown currency', ['amount_requested' => ['currency' => 'zzz', 'value' => 100]]);
                $customer = $story->customer(null);
                $report('customer', ['customer_details' => ['customer' => $customer]]);
                $report('customer and email', ['customer_details' => ['customer' => $customer, 'email' => 'sam@example.com']]);
                $report('unknown customer', ['customer_details' => ['customer' => 'cus_none']]);
                $report('bad email', ['customer_details' => ['email' => 'nope']]);
                $report('bad phone', ['customer_details' => ['phone' => '123']]);
                $report('billing details', ['payment_method_details' => ['type' => 'custom', 'custom' => ['display_name' => 'Cash'], 'billing_details' => ['name' => 'Sam', 'address' => ['city' => 'Leeds', 'country' => 'GB']]]]);
                $report('unknown country', ['payment_method_details' => ['type' => 'custom', 'custom' => ['display_name' => 'Cash'], 'billing_details' => ['address' => ['country' => 'XX']]]]);
                $report('no way to pay', ['payment_method_details' => ['custom' => ['display_name' => 'Cash']]]);
                $report('unnamed way to pay', ['payment_method_details' => ['type' => 'custom', 'custom' => ['metadata' => 'x']]]);
                $report('unknown type', ['payment_method_details' => ['type' => 'custom', 'custom' => ['type' => 'cpmt_none']]]);
                $report('unknown payment method', ['payment_method_details' => ['payment_method' => 'pm_none']]);
            },
            'try a reported payment again' => function (Story $story): void {
                $of = $story->stripe->paymentRecords;
                $at = $story->start;
                $id = $of->reportPayment(['description' => 'Rent', 'metadata' => ['a' => 'b']] + self::payment($story))->id;
                $story->tell('informed', fn () => $of->reportPaymentAttemptInformational($id, ['metadata' => ['c' => 'd'], 'customer_details' => ['name' => 'Sam', 'email' => 'sam@example.com'], 'shipping_details' => ['name' => 'Sam']]));
                $story->tell('informed of the customer again', fn () => $of->reportPaymentAttemptInformational($id, ['customer_details' => ['name' => 'Sam']]));
                $story->tell('emptied', fn () => $of->reportPaymentAttemptInformational($id, ['description' => '', 'shipping_details' => '']));
                $story->tell('second attempt while open', fn () => $of->reportPaymentAttempt($id, ['initiated_at' => $at - 40]));
                $story->tell('failed too early', fn () => $of->reportPaymentAttemptFailed($id, ['failed_at' => $at - 5000]));
                $story->tell('failed', fn () => $of->reportPaymentAttemptFailed($id, ['failed_at' => $at - 30, 'metadata' => ['e' => 'f']]));
                $story->tell('failed twice', fn () => $of->reportPaymentAttemptFailed($id, ['failed_at' => $at - 30]));
                $story->tell('third attempt', fn () => $of->reportPaymentAttempt($id, ['initiated_at' => $at - 20, 'metadata' => ['g' => 'h'], 'payment_method_details' => ['type' => 'custom', 'custom' => ['display_name' => 'Cash']], 'outcome' => 'guaranteed', 'guaranteed' => ['guaranteed_at' => $at - 10]]));
                $story->tell('one more', fn () => $of->reportPaymentAttempt($id, ['initiated_at' => $at - 5]));
                $story->tell('canceled', fn () => $of->reportPaymentAttemptCanceled($id, ['canceled_at' => $at]));
                $story->tell('attempts', fn () => $story->stripe->paymentAttemptRecords->all(['payment_record' => $id]));
                $other = $of->reportPayment(self::payment($story))->id;
                $story->tell('other canceled', fn () => $of->reportPaymentAttemptCanceled($other, ['canceled_at' => $at]));
                $story->tell('attempt after that', fn () => $of->reportPaymentAttempt($other, ['initiated_at' => $at]));
                $over = $of->reportPayment(['outcome' => 'canceled', 'canceled' => ['canceled_at' => $at - 50]] + self::payment($story))->id;
                $story->tell('attempt after being canceled at once', fn () => $of->reportPaymentAttempt($over, ['initiated_at' => $at]));
                $story->tell('unknown', fn () => $of->reportPaymentAttemptCanceled('pr_none', ['canceled_at' => $at]));
                $story->tell('get unknown', fn () => $of->retrieve('pr_none'));
                $story->tell('attempts of unknown', fn () => $story->stripe->paymentAttemptRecords->all(['payment_record' => 'pr_none']));
                $attempt = $of->retrieve($id)->latest_payment_attempt_record;
                $story->tell('one attempt', fn () => $story->stripe->paymentAttemptRecords->retrieve($attempt));
            },
            'refund a reported payment' => function (Story $story): void {
                $of = $story->stripe->paymentRecords;
                $id = $of->reportPayment(['outcome' => 'guaranteed', 'guaranteed' => ['guaranteed_at' => $story->start - 50]] + self::payment($story))->id;
                $refund = fn (string $step, string $reference, array $params = []) => $story->tell($step, fn () => $of->reportRefund($id, $params + self::refund($story, $reference)));
                $refund('a part', 'one', ['amount' => ['currency' => 'gbp', 'value' => 300], 'metadata' => ['a' => 'b']]);
                $refund('again', 'one', ['amount' => ['currency' => 'gbp', 'value' => 300]]);
                $refund('too much', 'two', ['amount' => ['currency' => 'gbp', 'value' => 701]]);
                $refund('nothing', 'two', ['amount' => ['currency' => 'gbp', 'value' => 0]]);
                $refund('other currency', 'two', ['amount' => ['currency' => 'eur', 'value' => 100]]);
                $refund('too early', 'two', ['refunded' => ['refunded_at' => $story->start - 5000]]);
                $refund('the rest', 'two');
                $refund('more', 'three');
                $id = $of->reportPayment(self::payment($story))->id;
                $refund('unpaid', 'one');
            },
            'pay an invoice with payment records' => function (Story $story): void {
                $customer = $story->customer(null);
                $of = $story->stripe->invoices;
                $invoice = self::invoice($story, $customer)->id;
                $attach = fn (string $step, int $amount, array $more = []) => $story->tell($step, fn () => $of->attachPayment($invoice, ['payment_record' => $story->stripe->paymentRecords->reportPayment($more + ['amount_requested' => ['currency' => 'gbp', 'value' => $amount], 'customer_details' => ['customer' => $customer]] + ['outcome' => 'guaranteed', 'guaranteed' => ['guaranteed_at' => $story->start - 50]] + self::payment($story))->id]));
                $attach('a part', 400);
                $attach('too much', 601);
                $attach('other currency', 100, ['amount_requested' => ['currency' => 'eur', 'value' => 100]]);
                $attach('of nobody', 100, ['customer_details' => ['name' => 'Sam']]);
                $story->tell('unknown', fn () => $of->attachPayment($invoice, ['payment_record' => 'pr_none']));
                $story->tell('nothing', fn () => $of->attachPayment($invoice));
                $story->tell('void', fn () => $of->voidInvoice($invoice));
                $story->tell('after a part', fn () => $of->retrieve($invoice, ['expand' => ['payments', 'amount_paid_off_stripe']]));
                $attach('the rest', 600);
                $attach('more', 100);
                $story->tell('paid', fn () => $of->retrieve($invoice, ['expand' => ['payments']]));
            },
            'pay the rest of an invoice elsewhere' => function (Story $story): void {
                $customer = $story->customer(null);
                $of = $story->stripe->invoices;
                $invoice = self::invoice($story, $customer)->id;
                $of->attachPayment($invoice, ['payment_intent' => self::paid($story, $customer, 400)->id]);
                $story->tell('elsewhere', fn () => $of->pay($invoice, ['paid_out_of_band' => true]));
                $payments = $story->tell('payments', fn () => $story->stripe->invoicePayments->all(['invoice' => $invoice]));
                foreach ($payments->data as $payment) {
                    if ($payment->payment->type === 'payment_record') {
                        $story->tell('its record', fn () => array_diff_key($story->stripe->paymentRecords->retrieve($payment->payment->payment_record)->toArray(), array_flip(['id', 'created', 'description', 'latest_payment_attempt_record', 'customer_details', 'processor_details', 'reported_by'])));
                    }
                }
            },
            'credit a reported refund' => function (Story $story): void {
                $customer = $story->customer(null);
                $of = $story->stripe->invoices;
                $invoice = self::invoice($story, $customer)->id;
                $record = $story->stripe->paymentRecords->reportPayment(['customer_details' => ['customer' => $customer], 'outcome' => 'guaranteed', 'guaranteed' => ['guaranteed_at' => $story->start - 50]] + self::payment($story))->id;
                $of->attachPayment($invoice, ['payment_record' => $record]);
                $story->stripe->paymentRecords->reportRefund($record, ['amount' => ['currency' => 'gbp', 'value' => 300]] + self::refund($story, 'one'));
                $credit = fn (string $step, int $amount, array $refund) => $story->tell($step, fn () => $story->stripe->creditNotes->create(['invoice' => $invoice, 'amount' => $amount, 'refunds' => [$refund]]));
                $named = fn (string $group, string $of): array => ['type' => 'payment_record_refund', 'payment_record_refund' => ['payment_record' => $of, 'refund_group' => $group]];
                $credit('unknown refund', 300, $named('two', $record));
                $credit('unknown record', 300, $named('one', 'pr_none'));
                $credit('without a type', 300, array_diff_key($named('one', $record), ['type' => 1]));
                $credit('a part', 100, $named('one', $record) + ['amount_refunded' => 100]);
                $credit('too much', 300, $named('one', $record));
                $credit('the rest', 200, $named('one', $record) + ['amount_refunded' => 200]);
                $story->tell('by Stripe', fn () => $story->stripe->creditNotes->create(['invoice' => $invoice, 'amount' => 100, 'refund_amount' => 100]));
                $story->tell('at the end', fn () => $of->retrieve($invoice));
            },
        ];
        $parts = [
            'pay an invoice in parts' => function (Story $story): void {
                $customer = $story->customer();
                $of = $story->stripe->invoices;
                $invoice = self::invoice($story, $customer);
                $first = self::paid($story, $customer, 400)->id;
                $story->tell('a part', fn () => $of->attachPayment($invoice->id, ['payment_intent' => $first]));
                $story->tell('its payments', fn () => $of->retrieve($invoice->id, ['expand' => ['payments']]));
                $story->tell('the same again', fn () => $of->attachPayment($invoice->id, ['payment_intent' => $first]));
                $story->tell('too much', fn () => $of->attachPayment($invoice->id, ['payment_intent' => self::paid($story, $customer, 700)->id]));
                $story->tell('of somebody else', fn () => $of->attachPayment($invoice->id, ['payment_intent' => self::paid($story, $story->stripe->customers->create(['description' => 'stripe-fake contract test'])->id, 100)->id]));
                $story->tell('the rest by card', fn () => $of->pay($invoice->id));
                $story->tell('at the end', fn () => $of->retrieve($invoice->id, ['expand' => ['payments']]));
            },
            'attach a payment that is not finished' => function (Story $story): void {
                $customer = $story->customer(null);
                $of = $story->stripe->invoices;
                $invoice = self::invoice($story, $customer)->id;
                $payment = self::begin($story, $customer, 1000)->id;
                $other = self::begin($story, $customer, 300)->id;
                $story->tell('attached', fn () => $of->attachPayment($invoice, ['payment_intent' => $payment]));
                $of->attachPayment($invoice, ['payment_intent' => $other]);
                $story->stripe->paymentIntents->cancel($other);
                $story->tell('with one that is canceled', fn () => $of->retrieve($invoice, ['expand' => ['payments']]));
                $story->stripe->paymentIntents->confirm($payment, ['payment_method' => 'pm_card_visa']);
                $story->tell('succeeded', fn () => $story->soon(fn () => $of->retrieve($invoice, ['expand' => ['payments']]), fn (Invoice $now): bool => $now->status === 'paid'));
            },
            'leave a small rest of an invoice' => function (Story $story): void {
                $customer = $story->customer(null);
                $invoice = self::invoice($story, $customer)->id;
                $story->tell('all but 20', fn () => $story->stripe->invoices->attachPayment($invoice, ['payment_intent' => self::paid($story, $customer, 980)->id]));
                $story->tell('customer', fn () => $story->stripe->customers->retrieve($customer));
            },
            'credit an invoice that is paid in parts' => function (Story $story): void {
                $customer = $story->customer(null);
                $of = $story->stripe->invoices;
                $invoice = self::invoice($story, $customer)->id;
                $of->attachPayment($invoice, ['payment_intent' => self::paid($story, $customer, 400)->id]);
                $credit = fn (string $step, array $params) => $story->tell($step, fn () => $story->stripe->creditNotes->create(['invoice' => $invoice] + $params));
                $credit('some of the rest', ['amount' => 200]);
                $credit('more than all', ['amount' => 801]);
                $credit('some that was paid', ['amount' => 500]);
                $credit('with a credit', ['amount' => 500, 'credit_amount' => 100]);
                $story->tell('at the end', fn () => $of->retrieve($invoice));
            },
        ];

        return (Version::has('PaymentRecord') ? $records : []) + (Version::has('Invoice', 'attachPayment') ? $parts : []);
    }

    /** @return array<string, mixed> */
    private static function payment(Story $story): array
    {
        return [
            'amount_requested' => ['currency' => 'gbp', 'value' => 1000],
            'initiated_at' => $story->start - 100,
            'payment_method_details' => ['type' => 'custom', 'custom' => ['display_name' => 'Cheque']],
            'processor_details' => ['type' => 'custom', 'custom' => ['payment_reference' => 'cheque 1']],
        ];
    }

    /** @return array<string, mixed> */
    private static function refund(Story $story, string $reference): array
    {
        return ['outcome' => 'refunded', 'refunded' => ['refunded_at' => $story->start - 20], 'processor_details' => ['type' => 'custom', 'custom' => ['refund_reference' => $reference]]];
    }

    private static function invoice(Story $story, string $customer): Invoice
    {
        $invoice = $story->stripe->invoices->create(['customer' => $customer, 'currency' => 'gbp', 'auto_advance' => false, 'description' => 'stripe-fake contract test']);
        $story->stripe->invoiceItems->create(['customer' => $customer, 'invoice' => $invoice->id, 'amount' => 1000, 'currency' => 'gbp']);

        return $story->stripe->invoices->finalizeInvoice($invoice->id);
    }

    private static function begin(Story $story, string $customer, int $amount): PaymentIntent
    {
        return $story->stripe->paymentIntents->create(['customer' => $customer, 'amount' => $amount, 'currency' => 'gbp', 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']]);
    }

    private static function paid(Story $story, string $customer, int $amount): PaymentIntent
    {
        return $story->stripe->paymentIntents->confirm(self::begin($story, $customer, $amount)->id, ['payment_method' => 'pm_card_visa']);
    }
}
