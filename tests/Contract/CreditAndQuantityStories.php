<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;

/** Stories about quantities with a fraction, and what a credit note gives back beside its lines. */
final class CreditAndQuantityStories
{
    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        $stories = [
            'credit what sending the goods cost' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                [$rate, $other] = [InvoiceDetailStories::rate($story), InvoiceDetailStories::rate($story)];
                $invoice = self::sent($story, $customer, $rate);
                $notes = $stripe->creditNotes;
                $credit = ['shipping_cost' => ['shipping_rate' => $rate]];
                $story->tell('nothing', fn () => $notes->create(['invoice' => $invoice]));
                $story->tell('an unknown rate', fn () => $notes->create(['invoice' => $invoice, 'shipping_cost' => ['shipping_rate' => 'shr_doesNotExist']]));
                $story->tell('another rate', fn () => $notes->create(['invoice' => $invoice, 'shipping_cost' => ['shipping_rate' => $other]]));
                $story->tell('an empty rate', fn () => $notes->create(['invoice' => $invoice, 'shipping_cost' => ['shipping_rate' => '']]));
                $story->tell('before the invoice', fn () => $notes->create(['invoice' => $invoice, 'amount' => 100, 'effective_at' => $story->start - 86400]));
                $story->tell('preview', fn () => $notes->preview(['invoice' => $invoice] + $credit));
                $story->tell('with an amount', fn () => $notes->create(['invoice' => $invoice, 'amount' => 100] + $credit + (Version::isBefore('2024-06-20') ? [] : ['email_type' => 'none'])));
                $story->tell('twice', fn () => $notes->create(['invoice' => $invoice] + $credit));
                $story->tell('the invoice', fn () => $stripe->invoices->retrieve($invoice));
                $paid = self::sent($story, $customer, $rate);
                $stripe->invoices->pay($paid);
                $story->tell('of a paid invoice', fn () => $notes->create(['invoice' => $paid, 'credit_amount' => 400] + $credit));
                $story->tell('the paid invoice', fn () => $stripe->invoices->retrieve($paid));
                $bare = $stripe->invoices->create(['customer' => $customer, 'currency' => 'gbp'])->id;
                $stripe->invoiceItems->create(['customer' => $customer, 'invoice' => $bare, 'amount' => 1000, 'currency' => 'gbp']);
                $stripe->invoices->finalizeInvoice($bare, ['auto_advance' => false]);
                $story->tell('without shipping', fn () => $notes->create(['invoice' => $bare] + $credit));
            },
        ];
        if (Version::isBefore('2026-03-25')) {
            return $stories;
        }

        return $stories + [
            'quantities with a fraction' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $price = EarlyInvoiceStories::once($story, 333);
                $items = $stripe->invoiceItems;
                $invoice = $stripe->invoices->create(['customer' => $customer, 'currency' => 'gbp'])->id;
                $on = ['customer' => $customer, 'invoice' => $invoice];
                $priced = $on + ['pricing' => ['price' => $price]];
                $item = $story->tell('half', fn () => $items->create($priced + ['quantity_decimal' => '2.500']))->id;
                foreach (['both' => ['quantity_decimal' => '2.5', 'quantity' => 2], 'too fine' => ['quantity_decimal' => '1.1234567890123'], 'below zero' => ['quantity_decimal' => '-1'], 'a word' => ['quantity_decimal' => 'two'], 'nothing' => ['quantity_decimal' => '']] as $what => $given) {
                    $story->tell($what, fn () => $items->create($priced + $given));
                }
                $story->tell('with an amount', fn () => $items->create($on + ['amount' => 700, 'currency' => 'gbp', 'quantity_decimal' => '3.5']));
                $story->tell('a finer amount', fn () => $items->create($on + ['unit_amount_decimal' => '10.5', 'currency' => 'gbp', 'quantity_decimal' => '1.5']));
                $story->tell('changed', fn () => $items->update($item, ['quantity_decimal' => '3.5']));
                $story->tell('another unit', fn () => $items->update($item, ['unit_amount_decimal' => '100']));
                $story->tell('whole again', fn () => $items->update($item, ['quantity' => 4]));
                $lines = $story->tell('added', fn () => $stripe->invoices->addLines($invoice, ['lines' => [['pricing' => ['price' => $price], 'quantity_decimal' => '0.5']]]))->lines->data;
                $added = array_values(array_filter($lines, fn ($line) => $line->quantity_decimal === '0.5'))[0]->id;
                $story->tell('a line changed', fn () => $stripe->invoices->updateLine($invoice, $added, ['quantity_decimal' => '1.25']));
                $story->tell('final', fn () => $stripe->invoices->finalizeInvoice($invoice, ['auto_advance' => false]));
                $story->tell('a preview', fn () => $stripe->invoices->createPreview(['customer' => $customer, 'invoice_items' => [['price' => $price, 'quantity_decimal' => '1.5']]]));
            },
        ];
    }

    private static function sent(Story $story, string $customer, string $rate): string
    {
        $stripe = $story->stripe;
        $invoice = $stripe->invoices->create(['customer' => $customer, 'currency' => 'gbp', 'shipping_cost' => ['shipping_rate' => $rate]])->id;
        $stripe->invoiceItems->create(['customer' => $customer, 'invoice' => $invoice, 'amount' => 1000, 'currency' => 'gbp']);
        $stripe->invoices->finalizeInvoice($invoice, ['auto_advance' => false]);

        return $invoice;
    }
}
