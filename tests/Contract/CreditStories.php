<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Invoice;

/** Stories about credit notes, which take something off an invoice. */
final class CreditStories
{
    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [
            'credit an open invoice' => self::story([1000, 500], false, function (Story $story, Invoice $invoice) {
                $notes = $story->stripe->creditNotes;
                $story->tell('preview', fn () => $notes->preview(['invoice' => $invoice->id, 'amount' => 300]));
                $id = $story->tell('created', fn () => $notes->create(['invoice' => $invoice->id, 'amount' => 300, 'reason' => 'duplicate', 'memo' => 'Sorry', 'metadata' => ['a' => 'b']]))->id;
                $story->tell('invoice', fn () => $story->stripe->invoices->retrieve($invoice->id));
                $story->tell('payment', fn () => $story->stripe->paymentIntents->all(['customer' => (string) $invoice->customer]));
                $story->tell('changed', fn () => $notes->update($id, ['memo' => 'Really sorry', 'metadata' => ['c' => 'd']]));
                $story->tell('found', fn () => $notes->retrieve($id, ['expand' => ['invoice']]));
                $story->tell('lines', fn () => $notes->allLines($id));
                $story->tell('all', fn () => $notes->all(['invoice' => $invoice->id]));
                $story->tell('voided', fn () => $notes->voidCreditNote($id));
                $story->tell('invoice again', fn () => $story->stripe->invoices->retrieve($invoice->id));
                $story->tell('voided again', fn () => $notes->voidCreditNote($id));
            }),
            'credit all of an open invoice' => self::story([1000, 500], false, function (Story $story, Invoice $invoice) {
                $notes = $story->stripe->creditNotes;
                $id = $story->tell('created', fn () => $notes->create(['invoice' => $invoice->id, 'amount' => 1500]))->id;
                $story->tell('payment', fn () => $story->stripe->paymentIntents->all(['customer' => (string) $invoice->customer]));
                $story->tell('invoice', fn () => $story->stripe->invoices->retrieve($invoice->id));
                $story->tell('voided', fn () => $notes->voidCreditNote($id));
                $story->tell('more', fn () => $notes->create(['invoice' => $invoice->id, 'amount' => 100]));
            }),
            'credit lines of an invoice' => self::story([1000, 500], false, function (Story $story, Invoice $invoice) {
                $notes = $story->stripe->creditNotes;
                $lines = [
                    ['type' => 'invoice_line_item', 'invoice_line_item' => $invoice->lines->data[0]->id, 'quantity' => 1],
                    ['type' => 'custom_line_item', 'description' => 'Late', 'quantity' => 2, 'unit_amount' => 50],
                ];
                $story->tell('preview', fn () => $notes->preview(['invoice' => $invoice->id, 'lines' => $lines]));
                $story->tell('preview of lines', fn () => $notes->previewLines(['invoice' => $invoice->id, 'lines' => $lines]));
                $story->tell('created', fn () => $notes->create(['invoice' => $invoice->id, 'lines' => $lines]));
                $story->tell('part of a line', fn () => $notes->create(['invoice' => $invoice->id, 'lines' => [['type' => 'invoice_line_item', 'invoice_line_item' => $invoice->lines->data[1]->id, 'amount' => 100]]]));
                $story->tell('invoice', fn () => $story->stripe->invoices->retrieve($invoice->id));
            }),
            'credit a paid invoice with a refund' => self::story([1000, 500], true, function (Story $story, Invoice $invoice) {
                $notes = $story->stripe->creditNotes;
                $story->tell('nothing chosen', fn () => $notes->create(['invoice' => $invoice->id, 'amount' => 300]));
                $story->tell('created', fn () => $notes->create(['invoice' => $invoice->id, 'amount' => 300, 'refund_amount' => 300]));
                $story->tell('invoice', fn () => $story->stripe->invoices->retrieve($invoice->id));
                $story->tell('refunds', fn () => $story->stripe->refunds->all(['payment_intent' => SubscriptionScenarios::paymentOf($story->stripe, $invoice)]));
                $story->tell('charges', fn () => $story->stripe->charges->all(['customer' => (string) $invoice->customer]));
                $story->tell('rest', fn () => $notes->create(['invoice' => $invoice->id, 'amount' => 1200, 'refund_amount' => 1200]));
                $story->tell('more', fn () => $notes->create(['invoice' => $invoice->id, 'amount' => 100, 'refund_amount' => 100]));
            }),
            'credit a paid invoice with credit' => self::story([1000], true, function (Story $story, Invoice $invoice) {
                $notes = $story->stripe->creditNotes;
                $id = $story->tell('created', fn () => $notes->create(['invoice' => $invoice->id, 'amount' => 400, 'credit_amount' => 400]))->id;
                $story->tell('customer', fn () => $story->stripe->customers->retrieve((string) $invoice->customer));
                $story->tell('balance', fn () => $story->stripe->customers->allBalanceTransactions((string) $invoice->customer));
                $story->tell('mixed', fn () => $notes->create(['invoice' => $invoice->id, 'amount' => 500, 'credit_amount' => 200, 'refund_amount' => 200, 'out_of_band_amount' => 100]));
                $story->tell('voided', fn () => $notes->voidCreditNote($id));
                $story->tell('invoice', fn () => $story->stripe->invoices->retrieve($invoice->id));
            }),
            'credit with an earlier refund' => self::story([1000], true, function (Story $story, Invoice $invoice) {
                $refund = $story->stripe->refunds->create(['payment_intent' => SubscriptionScenarios::paymentOf($story->stripe, $invoice), 'amount' => 250])->id;
                $given = Version::isBefore('2025-03-31.basil') ? ['refund' => $refund] : ['refunds' => [['refund' => $refund, 'amount_refunded' => 250]]];
                $story->tell('created', fn () => $story->stripe->creditNotes->create(['invoice' => $invoice->id, 'amount' => 250] + $given));
                $story->tell('again', fn () => $story->stripe->creditNotes->create(['invoice' => $invoice->id, 'amount' => 250] + $given));
            }),
            'credit an invoice with tax and a discount' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $rate = $story->taxRate();
                $coupon = $story->coupon(['percent_off' => 10, 'duration' => 'once']);
                $stripe->invoiceItems->create(['customer' => $customer, 'amount' => 1000, 'currency' => 'gbp', 'description' => 'Mug']);
                $invoice = $stripe->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include', 'default_tax_rates' => [$rate], 'discounts' => [['coupon' => $coupon]], 'auto_advance' => false]);
                $invoice = $stripe->invoices->finalizeInvoice($invoice->id);
                $story->tell('by amount', fn () => $stripe->creditNotes->create(['invoice' => $invoice->id, 'amount' => 108]));
                $story->tell('by line', fn () => $stripe->creditNotes->create(['invoice' => $invoice->id, 'lines' => [['type' => 'invoice_line_item', 'invoice_line_item' => $invoice->lines->data[0]->id, 'amount' => 200]]]));
                $story->tell('own tax', fn () => $stripe->creditNotes->create(['invoice' => $invoice->id, 'lines' => [['type' => 'custom_line_item', 'description' => 'Late', 'quantity' => 1, 'unit_amount' => 100, 'tax_rates' => [$rate]]]]));
                $story->tell('invoice', fn () => $stripe->invoices->retrieve($invoice->id));
            },
            'credit with mistakes' => self::story([1000], false, function (Story $story, Invoice $invoice) {
                $stripe = $story->stripe;
                $notes = $stripe->creditNotes;
                $draft = $stripe->invoices->create(['customer' => (string) $invoice->customer, 'auto_advance' => false])->id;
                foreach ([
                    'no invoice' => ['amount' => 100],
                    'unknown invoice' => ['invoice' => 'in_doesNotExist', 'amount' => 100],
                    'draft' => ['invoice' => $draft, 'amount' => 100],
                    'nothing' => ['invoice' => $invoice->id],
                    'too much' => ['invoice' => $invoice->id, 'amount' => 1001],
                    'zero' => ['invoice' => $invoice->id, 'amount' => 0],
                    'negative' => ['invoice' => $invoice->id, 'amount' => -5],
                    'refund of an open one' => ['invoice' => $invoice->id, 'amount' => 100, 'refund_amount' => 100],
                    'reason' => ['invoice' => $invoice->id, 'amount' => 100, 'reason' => 'mood'],
                    'unknown line' => ['invoice' => $invoice->id, 'lines' => [['type' => 'invoice_line_item', 'invoice_line_item' => 'il_doesNotExist', 'quantity' => 1]]],
                    'line without an amount' => ['invoice' => $invoice->id, 'lines' => [['type' => 'custom_line_item', 'description' => 'x']]],
                ] as $name => $params) {
                    $story->tell($name, fn () => $notes->create($params));
                }
                $story->tell('unknown', fn () => $notes->retrieve('cn_doesNotExist'));
                $story->tell('unknown to void', fn () => $notes->voidCreditNote('cn_doesNotExist'));
            }),
        ];
    }

    /**
     * An invoice of a customer, which they paid or did not.
     *
     * @param  list<int>  $amounts
     * @param  Closure(Story, Invoice): mixed  $then
     * @return Closure(Story): void
     */
    private static function story(array $amounts, bool $isPaid, Closure $then): Closure
    {
        return function (Story $story) use ($amounts, $isPaid, $then): void {
            $stripe = $story->stripe;
            $customer = $story->customer();
            foreach ($amounts as $amount) {
                $stripe->invoiceItems->create(['customer' => $customer, 'amount' => $amount, 'currency' => 'gbp', 'description' => 'Mug']);
            }
            $invoice = $stripe->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include', 'auto_advance' => false]);
            $invoice = $stripe->invoices->finalizeInvoice($invoice->id);
            $then($story, $isPaid ? $stripe->invoices->pay($invoice->id) : $invoice);
        };
    }
}
