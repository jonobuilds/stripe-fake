<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Invoice;
use Stripe\StripeClient;

/** Stories about invoices that an application makes itself, and about the balance of a customer. */
final class InvoiceStories
{
    private const WORK = ['amount' => 1000, 'currency' => 'gbp', 'description' => 'Work'];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        $stories = [];
        foreach (['pm_card_visa', 'pm_card_chargeCustomerFail', 'pm_card_authenticationRequired', null] as $card) {
            foreach (['paying it' => [], 'collecting it' => ['auto_advance' => true]] as $how => $params) {
                $stories['invoice with '.($card ?? 'no card')." by {$how}"] = self::steps($card, $params, [
                    'finalized' => fn (StripeClient $stripe, string $id) => $stripe->invoices->finalizeInvoice($id),
                    'paid' => fn (StripeClient $stripe, string $id) => $stripe->invoices->pay($id),
                    'paid again' => fn (StripeClient $stripe, string $id) => $stripe->invoices->pay($id),
                ]);
            }
            $stories['pay a draft with '.($card ?? 'no card')] = self::steps($card, [], ['paid' => fn (StripeClient $stripe, string $id) => $stripe->invoices->pay($id)]);
        }
        foreach (['nothing' => 0, 'a credit' => -500, 'too little' => 10] as $name => $amount) {
            $stories["invoice for {$name}"] = self::steps('pm_card_visa', [], [
                'finalized' => fn (StripeClient $stripe, string $id) => $stripe->invoices->finalizeInvoice($id),
                'paid' => fn (StripeClient $stripe, string $id) => $stripe->invoices->pay($id),
            ], ['amount' => $amount] + self::WORK);
        }

        return [...$stories, ...self::endings(), ...self::items(), ...self::balances(), ...self::mistakes()];
    }

    /** @return array<string, Closure(Story): void> */
    private static function endings(): array
    {
        $finalize = fn (StripeClient $stripe, string $id) => $stripe->invoices->finalizeInvoice($id);
        $void = fn (StripeClient $stripe, string $id) => $stripe->invoices->voidInvoice($id);
        $giveUp = fn (StripeClient $stripe, string $id) => $stripe->invoices->markUncollectible($id);
        $elsewhere = fn (StripeClient $stripe, string $id) => $stripe->invoices->pay($id, ['paid_out_of_band' => true]);
        $pay = fn (StripeClient $stripe, string $id) => $stripe->invoices->pay($id);

        return [
            'void an invoice' => self::steps('pm_card_visa', [], ['void a draft' => $void, 'finalized' => $finalize, 'void' => $void, 'void again' => $void, 'paid' => $pay, 'marked' => $giveUp]),
            'give up on an invoice' => self::steps('pm_card_visa', [], ['mark a draft' => $giveUp, 'finalized' => $finalize, 'marked' => $giveUp, 'marked again' => $giveUp, 'paid' => $pay]),
            'void an invoice that was given up' => self::steps('pm_card_visa', [], ['finalized' => $finalize, 'marked' => $giveUp, 'void' => $void]),
            'pay an invoice elsewhere' => self::steps('pm_card_visa', [], ['finalized' => $finalize, 'paid' => $elsewhere, 'paid again' => $elsewhere, 'void' => $void]),
            'send an invoice' => self::steps('pm_card_visa', ['collection_method' => 'send_invoice', 'days_until_due' => 30], ['sent' => fn (StripeClient $stripe, string $id) => $stripe->invoices->sendInvoice($id), 'paid' => $pay]),
            'send an invoice that is charged' => self::steps('pm_card_visa', [], ['finalized' => $finalize, 'sent' => fn (StripeClient $stripe, string $id) => $stripe->invoices->sendInvoice($id)]),
            'change an invoice' => self::steps('pm_card_visa', ['description' => 'Thanks', 'footer' => 'Bye', 'metadata' => ['a' => 'b'], 'statement_descriptor' => 'WORK'], [
                'changed' => fn (StripeClient $stripe, string $id) => $stripe->invoices->update($id, ['description' => '', 'metadata' => ['c' => 'd'], 'auto_advance' => true]),
                'finalized' => $finalize,
                'metadata' => fn (StripeClient $stripe, string $id) => $stripe->invoices->update($id, ['metadata' => ['e' => 'f']]),
                'description' => fn (StripeClient $stripe, string $id) => $stripe->invoices->update($id, ['description' => 'x']),
                'deleted' => fn (StripeClient $stripe, string $id) => $stripe->invoices->delete($id),
                'finalized again' => $finalize,
            ]),
            'delete an invoice' => self::steps('pm_card_visa', [], ['deleted' => fn (StripeClient $stripe, string $id) => $stripe->invoices->delete($id), 'deleted again' => fn (StripeClient $stripe, string $id) => $stripe->invoices->delete($id)]),
            'another card for an invoice' => self::steps('pm_card_chargeCustomerFail', [], [
                'finalized' => $finalize,
                'declined' => $pay,
                'not attached' => fn (StripeClient $stripe, string $id) => $stripe->invoices->pay($id, ['payment_method' => 'pm_card_visa']),
                'paid' => fn (StripeClient $stripe, string $id, string $customer) => $stripe->invoices->pay($id, ['payment_method' => $stripe->paymentMethods->attach('pm_card_visa', ['customer' => $customer])->id]),
            ]),
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function items(): array
    {
        return [
            'keep invoice items' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $price = $stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 700, 'product_data' => ['name' => CatalogueScenarios::NAME]]);
                $work = $story->tell('work', fn () => $stripe->invoiceItems->create(['customer' => $customer, 'metadata' => ['a' => 'b']] + self::WORK));
                $story->tell('priced', fn () => $stripe->invoiceItems->create(['customer' => $customer, 'quantity' => 3] + self::ofPrice($price->id)));
                $story->tell('inline', fn () => $stripe->invoiceItems->create(['customer' => $customer, 'price_data' => ['currency' => 'gbp', 'product' => (string) $price->product, 'unit_amount' => 250], 'quantity' => 2]));
                $story->tell('changed', fn () => $stripe->invoiceItems->update($work->id, ['amount' => 1500, 'description' => 'More work']));
                $story->tell('quantity', fn () => $stripe->invoiceItems->update($work->id, ['quantity' => 3]));
                $story->tell('found', fn () => $stripe->invoiceItems->retrieve($work->id));
                $story->tell('all', fn () => $stripe->invoiceItems->all(['customer' => $customer]));
                $invoice = $story->tell('invoice', fn () => $stripe->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include']));
                $story->tell('lines', fn () => $stripe->invoices->allLines($invoice->id));
                $story->tell('on the invoice', fn () => $stripe->invoiceItems->retrieve($work->id));
                $story->tell('more', fn () => $stripe->invoiceItems->create(['customer' => $customer, 'invoice' => $invoice->id, 'amount' => 200, 'currency' => 'gbp']));
                $story->tell('fewer', fn () => $stripe->invoiceItems->delete($work->id));
                $story->tell('finalized', fn () => $stripe->invoices->finalizeInvoice($invoice->id));
                $story->tell('too late', fn () => $stripe->invoiceItems->create(['customer' => $customer, 'invoice' => $invoice->id] + self::WORK));
                $story->tell('gone', fn () => $stripe->invoiceItems->retrieve($work->id));
            },
            'bill waiting items with a renewal' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $id = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)]]])->id;
                $stripe->invoiceItems->create(['customer' => $customer] + self::WORK);
                $story->tell('for the subscription', fn () => $stripe->invoiceItems->create(['customer' => $customer, 'subscription' => $id] + self::WORK));
                $story->periodEnds($id, fn ($times) => $times->renews());
                PlanStories::look($story, 'renewed', $id);
            },
            'invoice for a subscription' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $id = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)]]])->id;
                $stripe->invoiceItems->create(['customer' => $customer, 'subscription' => $id] + self::WORK);
                $stripe->invoiceItems->create(['customer' => $customer] + self::WORK);
                $invoice = $story->tell('invoice', fn () => $stripe->invoices->create(['customer' => $customer, 'subscription' => $id]));
                $story->tell('finalized', fn () => $stripe->invoices->finalizeInvoice($invoice->id));
                $story->tell('paid', fn () => $stripe->invoices->pay($invoice->id));
                PlanStories::look($story, 'after', $id);
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function balances(): array
    {
        return [
            'balance of a customer' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $credit = $story->tell('credit', fn () => $stripe->customers->createBalanceTransaction($customer, ['amount' => -700, 'currency' => 'gbp', 'description' => 'Sorry', 'metadata' => ['a' => 'b']]));
                $story->tell('changed', fn () => $stripe->customers->updateBalanceTransaction($customer, $credit->id, ['description' => 'So sorry']));
                $story->tell('found', fn () => $stripe->customers->retrieveBalanceTransaction($customer, $credit->id));
                $story->tell('zero', fn () => $stripe->customers->createBalanceTransaction($customer, ['amount' => 0, 'currency' => 'gbp']));
                $story->tell('no amount', fn () => $stripe->customers->createBalanceTransaction($customer, ['currency' => 'gbp']));
                $story->tell('unknown', fn () => $stripe->customers->retrieveBalanceTransaction($customer, 'cbtxn_doesNotExist'));
                $stripe->invoiceItems->create(['customer' => $customer] + self::WORK);
                $invoice = $story->tell('draft', fn () => $stripe->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include']));
                $story->tell('finalized', fn () => $stripe->invoices->finalizeInvoice($invoice->id));
                $story->tell('used', fn () => $stripe->customers->retrieve($customer));
                $story->tell('void', fn () => $stripe->invoices->voidInvoice($invoice->id));
                $story->tell('back', fn () => $stripe->customers->retrieve($customer));
                $story->tell('all', fn () => $stripe->customers->allBalanceTransactions($customer));
            },
            'balance for a renewal' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $id = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)]]])->id;
                $stripe->customers->createBalanceTransaction($customer, ['amount' => -1500, 'currency' => 'gbp']);
                foreach (['first', 'second'] as $period) {
                    $story->periodEnds($id, fn ($times) => $times->renews());
                    PlanStories::look($story, $period, $id);
                }
                $story->tell('all', fn () => $stripe->customers->allBalanceTransactions($customer));
            },
            'balance that a customer starts with' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                // The first amount is in the currency of the account, so another one is chosen first.
                $stripe->customers->createBalanceTransaction($customer, ['amount' => 100, 'currency' => 'gbp']);
                $story->tell('charged', fn () => $stripe->customers->update($customer, ['balance' => 300]));
                $story->tell('all', fn () => $stripe->customers->allBalanceTransactions($customer));
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function mistakes(): array
    {
        return ['make invoices with mistakes' => function (Story $story): void {
            $stripe = $story->stripe;
            $customer = $story->customer();
            $recurring = SubscriptionScenarios::price($stripe);
            $story->tell('no customer', fn () => $stripe->invoices->create([]));
            $story->tell('unknown customer', fn () => $stripe->invoices->create(['customer' => 'cus_doesNotExist']));
            $story->tell('sent without a date', fn () => $stripe->invoices->create(['customer' => $customer, 'collection_method' => 'send_invoice']));
            $story->tell('unknown', fn () => $stripe->invoices->retrieve('in_doesNotExist'));
            $story->tell('item without a customer', fn () => $stripe->invoiceItems->create(self::WORK));
            $story->tell('item without a currency', fn () => $stripe->invoiceItems->create(['customer' => $customer, 'amount' => 1]));
            $story->tell('item with a recurring price', fn () => $stripe->invoiceItems->create(['customer' => $customer] + self::ofPrice($recurring)));
            $story->tell('item on an unknown invoice', fn () => $stripe->invoiceItems->create(['customer' => $customer, 'invoice' => 'in_doesNotExist'] + self::WORK));
            $story->tell('item with an amount and a quantity', fn () => $stripe->invoiceItems->create(['customer' => $customer, 'quantity' => 2] + self::WORK));
            $story->tell('unknown item', fn () => $stripe->invoiceItems->retrieve('ii_doesNotExist'));
        }];
    }

    /**
     * An invoice for one item, and what is left of it after every step.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, Closure(StripeClient, string, string): mixed>  $steps
     * @param  array<string, mixed>  $item
     * @return Closure(Story): void
     */
    private static function steps(?string $card, array $params, array $steps, array $item = self::WORK): Closure
    {
        return function (Story $story) use ($card, $params, $steps, $item): void {
            $stripe = $story->stripe;
            $customer = $story->customer($card);
            $stripe->invoiceItems->create(['customer' => $customer] + $item);
            $invoice = $story->tell('created', fn () => $stripe->invoices->create($params + ['customer' => $customer, 'pending_invoice_items_behavior' => 'include']));
            assert($invoice instanceof Invoice);
            foreach ($steps as $name => $step) {
                $story->tell($name, fn () => $step($stripe, $invoice->id, $customer));
                $story->tell("{$name}: left", fn () => $stripe->invoices->retrieve($invoice->id));
                $story->tell("{$name}: payment", function () use ($stripe, $invoice) {
                    $seen = $stripe->invoices->retrieve($invoice->id, ['expand' => Version::isBefore('2025-03-31.basil') ? [] : ['payments']])->toArray();
                    $payment = Version::isBefore('2025-03-31.basil') ? $seen['payment_intent'] : $seen['payments']['data'][0]['payment']['payment_intent'] ?? null;

                    return $payment === null ? null : $stripe->paymentIntents->retrieve($payment);
                });
            }
            $story->tell('customer', fn () => $stripe->customers->retrieve($customer));
        };
    }

    /** @return array<string, mixed> */
    private static function ofPrice(string $id): array
    {
        return Version::isBefore('2025-03-31.basil') ? ['price' => $id] : ['pricing' => ['price' => $id]];
    }
}
