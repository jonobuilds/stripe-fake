<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Charge;
use Stripe\Collection;

/** Stories about money that a platform shares with its connected accounts through invoices, subscriptions, Checkout, payment links and quotes. */
final class ShareSandboxStories
{
    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [...self::invoices(), ...self::subscriptions(), ...self::pages(), ...self::direct()];
    }

    /** @return array<string, Closure(Story): void> */
    private static function invoices(): array
    {
        $stories = [];
        $terms = [
            'a fee' => fn (string $seller): array => ['application_fee_amount' => 200, 'transfer_data' => ['destination' => $seller]],
            'an amount to pass on' => fn (string $seller): array => ['transfer_data' => ['destination' => $seller, 'amount' => 800]],
            'the seller as merchant' => fn (string $seller): array => ['application_fee_amount' => 200, 'on_behalf_of' => $seller, 'transfer_data' => ['destination' => $seller]],
        ];
        foreach ($terms as $name => $of) {
            $stories["share an invoice with {$name}"] = function (Story $story) use ($of): void {
                $stripe = $story->stripe;
                $seller = $story->seller();
                $customer = $story->customer();
                $stripe->invoiceItems->create(['customer' => $customer, 'amount' => 1000, 'currency' => 'usd']);
                $invoice = $story->tell('created', fn () => $stripe->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include', 'auto_advance' => false] + $of($seller)));
                $story->tell('changed', fn () => $stripe->invoices->update($invoice->id, ['description' => 'Tea']));
                $story->tell('finalized', fn () => $stripe->invoices->finalizeInvoice($invoice->id));
                $story->tell('paid', fn () => $stripe->invoices->pay($invoice->id));
                self::money($story, $customer, 'after that');
                $charge = $stripe->charges->all(['customer' => $customer])->data[0]->id;
                $story->tell('refunded', fn () => $stripe->refunds->create(['charge' => $charge, 'amount' => 500, 'reverse_transfer' => true]));
                self::money($story, $customer, 'refunded: after that');
            };
        }
        $stories['tax an invoice of a seller'] = function (Story $story): void {
            $story->inTheFake(fn (StripeFake $fake) => $fake->chargesTax(0, country: 'US'));
            $stripe = $story->stripe;
            $seller = $story->seller();
            $customer = $story->customer();
            $stripe->customers->update($customer, ['address' => ['country' => 'US', 'state' => 'CA', 'postal_code' => '94111']]);
            $stripe->invoiceItems->create(['customer' => $customer, 'amount' => 1000, 'currency' => 'usd', 'tax_behavior' => 'exclusive']);
            $create = fn (array $params) => fn () => $stripe->invoices->create(['customer' => $customer, 'on_behalf_of' => $seller, 'auto_advance' => false] + $params);
            $story->tell('nobody named', $create(['automatic_tax' => ['enabled' => true]]));
            $story->tell('the platform', $create(['automatic_tax' => ['enabled' => true, 'liability' => ['type' => 'self']]]));
            $invoice = $story->tell('the seller', $create(['automatic_tax' => ['enabled' => true, 'liability' => ['type' => 'account', 'account' => $seller]]]));
            $story->tell('nobody behind it', fn () => $stripe->invoices->update($invoice->id, ['on_behalf_of' => '']));
            $plan = ['automatic_tax' => ['enabled' => true, 'liability' => ['type' => 'account', 'account' => $seller]], 'line_items' => [['price' => self::monthly($story, ['tax_behavior' => 'exclusive']), 'quantity' => 1]]];
            $story->tell('a quote', fn () => $stripe->quotes->create(['customer' => $customer] + $plan));
            $story->tell('a quote of the seller', fn () => $stripe->quotes->create(['customer' => $customer, 'on_behalf_of' => $seller] + $plan));
            $story->tell('Checkout', fn () => $stripe->checkout->sessions->create(['mode' => 'subscription', 'success_url' => 'https://example.com'] + $plan));
            $story->tell('a payment link', fn () => $stripe->paymentLinks->create($plan));
            $subscription = ['customer' => $customer, 'items' => [['price' => $plan['line_items'][0]['price']]], 'automatic_tax' => $plan['automatic_tax']];
            $story->tell('a subscription', fn () => $stripe->subscriptions->create($subscription));
            $story->tell('a subscription of the seller', fn () => $stripe->subscriptions->create(['on_behalf_of' => $seller] + $subscription));
        };
        if (Version::isBefore('2023-10-16')) { // Its specification has no liability.
            unset($stories['tax an invoice of a seller']);
        }
        $stories['share an invoice in ways that make no sense'] = function (Story $story): void {
            $stripe = $story->stripe;
            $seller = $story->seller();
            $customer = $story->customer();
            $wrong = [
                'fee without an account' => ['application_fee_amount' => 200],
                'both' => ['application_fee_amount' => 200, 'transfer_data' => ['destination' => $seller, 'amount' => 800]],
                'unknown account' => ['transfer_data' => ['destination' => 'acct_doesNotExist1']],
                'negative fee' => ['application_fee_amount' => -1, 'transfer_data' => ['destination' => $seller]],
                'unknown merchant' => ['on_behalf_of' => 'acct_doesNotExist1'],
            ];
            foreach ($wrong as $name => $params) {
                $story->tell($name, fn () => $stripe->invoices->create(['customer' => $customer, 'auto_advance' => false] + $params));
            }
            $stripe->invoiceItems->create(['customer' => $customer, 'amount' => 1000, 'currency' => 'usd']);
            $all = ['customer' => $customer, 'pending_invoice_items_behavior' => 'include', 'auto_advance' => false];
            $large = $story->tell('fee above the total', fn () => $stripe->invoices->create($all + ['application_fee_amount' => 2000, 'transfer_data' => ['destination' => $seller]]));
            if ($large !== null) {
                $story->tell('without a fee', fn () => $stripe->invoices->update($large->id, ['application_fee_amount' => '']));
                $story->tell('finalized', fn () => $stripe->invoices->finalizeInvoice($large->id));
                $story->tell('paid', fn () => $stripe->invoices->pay($large->id));
            }
        };

        return $stories;
    }

    /** @return array<string, Closure(Story): void> */
    private static function subscriptions(): array
    {
        $stories = [];
        $terms = [
            'a fee' => fn (string $seller): array => ['application_fee_percent' => 12.5, 'transfer_data' => ['destination' => $seller]],
            'a percentage to pass on' => fn (string $seller): array => ['transfer_data' => ['destination' => $seller, 'amount_percent' => 33.33]],
            'the seller as merchant' => fn (string $seller): array => ['application_fee_percent' => 10, 'on_behalf_of' => $seller, 'transfer_data' => ['destination' => $seller]],
        ];
        foreach ($terms as $name => $of) {
            $stories["share a subscription with {$name}"] = function (Story $story) use ($of): void {
                $stripe = $story->stripe;
                $seller = $story->seller();
                $customer = $story->customer(hasClock: true);
                $subscription = $story->tell('created', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => self::monthly($story)]]] + $of($seller)));
                self::money($story, $customer, 'after that');
                $story->tell('invoice', fn () => $stripe->invoices->retrieve($subscription->latest_invoice));
                $story->tell('preview of two', fn () => Version::isBefore('2025-03-31.basil') ? null : $stripe->invoices->createPreview(['subscription' => $subscription->id, 'subscription_details' => ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 2]]]]));
                $story->periodEnds($subscription->id, fn ($times) => $times->renews());
                self::money($story, $customer, 'renewed');
                $story->tell('renewed: invoice', fn () => $stripe->invoices->retrieve($stripe->subscriptions->retrieve($subscription->id)->latest_invoice));
            };
        }
        $stories['change how a subscription is shared'] = function (Story $story): void {
            $stripe = $story->stripe;
            $seller = $story->seller();
            $customer = $story->customer(hasClock: true);
            $price = self::monthly($story);
            $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'application_fee_percent' => 10, 'transfer_data' => ['destination' => $seller]]);
            $update = fn (array $params) => fn () => $stripe->subscriptions->update($subscription->id, $params);
            $story->tell('another fee', $update(['application_fee_percent' => 20]));
            $story->tell('two decimals', $update(['application_fee_percent' => 20.25]));
            $story->tell('three decimals', $update(['application_fee_percent' => 20.255]));
            $story->tell('too much', $update(['application_fee_percent' => 101]));
            $story->tell('nothing', $update(['application_fee_percent' => 0]));
            $story->tell('both', $update(['application_fee_percent' => 10, 'transfer_data' => ['destination' => $seller, 'amount_percent' => 50]]));
            $story->tell('no fee', $update(['application_fee_percent' => '']));
            $story->tell('a percentage', $update(['transfer_data' => ['destination' => $seller, 'amount_percent' => 50]]));
            $story->tell('more than everything', $update(['transfer_data' => ['destination' => $seller, 'amount_percent' => 150]]));
            $story->tell('a merchant', $update(['on_behalf_of' => $seller]));
            $story->tell('two of them', $update(['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 2]], 'proration_behavior' => 'always_invoice']));
            self::money($story, $customer, 'two of them: after that');
            $story->tell('alone', $update(['transfer_data' => '', 'on_behalf_of' => '']));
            $story->tell('fee without an account', $update(['application_fee_percent' => 5]));
            $story->periodEnds($subscription->id, fn ($times) => $times->renews());
            self::money($story, $customer, 'renewed');
        };
        $stories['share a subscription in ways that make no sense'] = function (Story $story): void {
            $seller = $story->seller();
            $base = ['customer' => $story->customer(), 'items' => [['price' => self::monthly($story)]]];
            $wrong = [
                'fee without an account' => ['application_fee_percent' => 10],
                'too much' => ['application_fee_percent' => 101, 'transfer_data' => ['destination' => $seller]],
                'unknown account' => ['transfer_data' => ['destination' => 'acct_doesNotExist1']],
                'both' => ['application_fee_percent' => 10, 'transfer_data' => ['destination' => $seller, 'amount_percent' => 90]],
                'unknown merchant' => ['on_behalf_of' => 'acct_doesNotExist1'],
            ];
            foreach ($wrong as $name => $params) {
                $story->tell($name, fn () => $story->stripe->subscriptions->create($base + $params));
            }
        };

        return $stories;
    }

    /** @return array<string, Closure(Story): void> */
    private static function pages(): array
    {
        $urls = ['success_url' => 'https://example.com/done', 'cancel_url' => 'https://example.com/back'];

        return [
            'share a payment in Checkout' => function (Story $story) use ($urls): void {
                $stripe = $story->stripe;
                $seller = $story->seller();
                $customer = $story->customer(null);
                $once = $stripe->prices->create(['currency' => 'usd', 'unit_amount' => 2000, 'product_data' => ['name' => 'stripe-fake contract test']])->id;
                $of = ['mode' => 'payment', 'customer' => $customer, 'line_items' => [['price' => $once, 'quantity' => 1]]] + $urls;
                $session = $story->tell('created', fn () => $stripe->checkout->sessions->create($of + ['payment_intent_data' => ['application_fee_amount' => 150, 'on_behalf_of' => $seller, 'transfer_data' => ['destination' => $seller]]]));
                $story->completes($session->id);
                $story->tell('completed', fn () => $stripe->checkout->sessions->retrieve($session->id));
                self::later($story, $customer);
                $story->tell('fee without an account', fn () => $stripe->checkout->sessions->create($of + ['payment_intent_data' => ['application_fee_amount' => 150]]));
                $story->tell('fee above the total', fn () => $stripe->checkout->sessions->create($of + ['payment_intent_data' => ['application_fee_amount' => 2500, 'transfer_data' => ['destination' => $seller]]]));
                $story->tell('unknown account', fn () => $stripe->checkout->sessions->create($of + ['payment_intent_data' => ['transfer_data' => ['destination' => 'acct_doesNotExist1']]]));
            },
            'share an invoice that Checkout makes' => function (Story $story) use ($urls): void {
                $stripe = $story->stripe;
                $seller = $story->seller();
                $customer = $story->customer(null);
                $once = $stripe->prices->create(['currency' => 'usd', 'unit_amount' => 2000, 'product_data' => ['name' => 'stripe-fake contract test']])->id;
                $session = $story->tell('created', fn () => $stripe->checkout->sessions->create(['mode' => 'payment', 'customer' => $customer, 'line_items' => [['price' => $once, 'quantity' => 1]], 'invoice_creation' => ['enabled' => true], 'payment_intent_data' => ['application_fee_amount' => 150, 'on_behalf_of' => $seller, 'transfer_data' => ['destination' => $seller]]] + $urls));
                $story->completes($session->id);
                $invoice = $story->soon(fn () => $stripe->checkout->sessions->retrieve($session->id)->invoice, fn ($id) => $id !== null);
                $story->tell('invoice', fn () => $stripe->invoices->retrieve((string) $invoice));
                self::later($story, $customer);
            },
            'share a subscription in Checkout' => function (Story $story) use ($urls): void {
                $stripe = $story->stripe;
                $seller = $story->seller();
                $customer = $story->customer(null);
                $of = ['mode' => 'subscription', 'customer' => $customer, 'line_items' => [['price' => self::monthly($story), 'quantity' => 1]]] + $urls;
                $session = $story->tell('created', fn () => $stripe->checkout->sessions->create($of + ['subscription_data' => ['application_fee_percent' => 10, 'transfer_data' => ['destination' => $seller]]]));
                $story->completes($session->id);
                $done = $story->tell('completed', fn () => $stripe->checkout->sessions->retrieve($session->id));
                $story->tell('subscription', fn () => $stripe->subscriptions->retrieve((string) $done->subscription));
                self::money($story, $customer, 'after that');
                $story->tell('fee without an account', fn () => $stripe->checkout->sessions->create($of + ['subscription_data' => ['application_fee_percent' => 10]]));
                $story->tell('unknown account', fn () => $stripe->checkout->sessions->create($of + ['subscription_data' => ['transfer_data' => ['destination' => 'acct_doesNotExist1']]]));
                $merchant = $story->tell('a merchant', fn () => $stripe->checkout->sessions->create($of + ['subscription_data' => ['on_behalf_of' => $seller, 'transfer_data' => ['destination' => $seller, 'amount_percent' => 50]]]));
                $story->completes($merchant->id);
                $id = $stripe->checkout->sessions->retrieve($merchant->id)->subscription;
                $story->tell('a merchant: subscription', fn () => $stripe->subscriptions->retrieve((string) $id));
            },
            'share what a payment link sells' => function (Story $story): void {
                $stripe = $story->stripe;
                $seller = $story->seller();
                $once = $stripe->prices->create(['currency' => 'usd', 'unit_amount' => 2000, 'product_data' => ['name' => 'stripe-fake contract test']])->id;
                $of = ['line_items' => [['price' => $once, 'quantity' => 1]]];
                $monthly = ['line_items' => [['price' => self::monthly($story), 'quantity' => 1]]];
                $off = fn ($link) => $link === null ? null : $story->remove(fn () => $stripe->paymentLinks->update($link->id, ['active' => false]));
                $off($story->tell('payment', fn () => $stripe->paymentLinks->create($of + ['application_fee_amount' => 150, 'transfer_data' => ['destination' => $seller]])));
                $off($story->tell('part of it', fn () => $stripe->paymentLinks->create($of + ['on_behalf_of' => $seller, 'transfer_data' => ['destination' => $seller, 'amount' => 1500]])));
                $off($story->tell('subscription', fn () => $stripe->paymentLinks->create($monthly + ['application_fee_percent' => 5, 'transfer_data' => ['destination' => $seller]])));
                $off($story->tell('percentage of a payment', fn () => $stripe->paymentLinks->create($of + ['application_fee_percent' => 5, 'transfer_data' => ['destination' => $seller]])));
                $off($story->tell('amount of a subscription', fn () => $stripe->paymentLinks->create($monthly + ['application_fee_amount' => 5, 'transfer_data' => ['destination' => $seller]])));
                $off($story->tell('a merchant', fn () => $stripe->paymentLinks->create($monthly + ['on_behalf_of' => $seller])));
                $off($story->tell('a fee and an amount', fn () => $stripe->paymentLinks->create($of + ['application_fee_amount' => 5, 'transfer_data' => ['destination' => $seller, 'amount' => 500]])));
                $off($story->tell('an amount of a subscription', fn () => $stripe->paymentLinks->create($monthly + ['transfer_data' => ['destination' => $seller, 'amount' => 500]])));
                $off($story->tell('more than the total', fn () => $stripe->paymentLinks->create($of + ['transfer_data' => ['destination' => $seller, 'amount' => 5000]])));
                $off($story->tell('a negative fee', fn () => $stripe->paymentLinks->create($of + ['application_fee_amount' => -1, 'transfer_data' => ['destination' => $seller]])));
                $off($story->tell('unknown account', fn () => $stripe->paymentLinks->create($of + ['transfer_data' => ['destination' => 'acct_doesNotExist1']])));
                $off($story->tell('fee without an account', fn () => $stripe->paymentLinks->create($of + ['application_fee_amount' => 5])));
            },
            'share what a quote sells' => function (Story $story): void {
                $stripe = $story->stripe;
                $seller = $story->seller();
                $customer = $story->customer();
                $of = ['customer' => $customer, 'line_items' => [['price' => self::monthly($story)]]];
                $quote = $story->tell('created', fn () => $stripe->quotes->create($of + ['application_fee_percent' => 10, 'on_behalf_of' => $seller, 'transfer_data' => ['destination' => $seller]]));
                $stripe->quotes->finalizeQuote($quote->id);
                $done = $story->tell('accepted', fn () => $stripe->quotes->accept($quote->id));
                $story->tell('subscription', fn () => $stripe->subscriptions->retrieve((string) $done->subscription));
                self::money($story, $customer, 'after that');
                $once = $stripe->prices->create(['currency' => 'usd', 'unit_amount' => 2000, 'product_data' => ['name' => 'stripe-fake contract test']])->id;
                $sold = ['customer' => $customer, 'line_items' => [['price' => $once]]];
                $second = $story->tell('for one payment', fn () => $stripe->quotes->create($sold + ['application_fee_amount' => 100, 'transfer_data' => ['destination' => $seller]]));
                $stripe->quotes->finalizeQuote($second->id);
                $done = $story->tell('for one payment: accepted', fn () => $stripe->quotes->accept($second->id));
                $story->tell('for one payment: invoice', fn () => $stripe->invoices->retrieve((string) $done->invoice));
                $wrong = [
                    'percentage of a payment' => $sold + ['application_fee_percent' => 10, 'transfer_data' => ['destination' => $seller]],
                    'amount of a subscription' => $of + ['application_fee_amount' => 10, 'transfer_data' => ['destination' => $seller]],
                    'part of a payment' => $sold + ['transfer_data' => ['destination' => $seller, 'amount_percent' => 50]],
                    'amount to pass on of a subscription' => $of + ['transfer_data' => ['destination' => $seller, 'amount' => 500]],
                ];
                foreach ($wrong as $name => $params) {
                    $draft = $story->tell($name, fn () => $stripe->quotes->create($params));
                    $story->tell("{$name}: finalized", fn () => $stripe->quotes->finalizeQuote($draft->id));
                }
                $story->tell('both', fn () => $stripe->quotes->create($sold + ['application_fee_amount' => 10, 'transfer_data' => ['destination' => $seller, 'amount' => 500]]));
                $story->tell('two fees', fn () => $stripe->quotes->create($of + ['application_fee_amount' => 10, 'application_fee_percent' => 10, 'transfer_data' => ['destination' => $seller]]));
                $story->tell('fee without an account', fn () => $stripe->quotes->create($of + ['application_fee_percent' => 10]));
            },
        ];
    }

    /** @return array<string, Closure(Story): void> Payments that the seller takes, from which the platform keeps a fee. */
    private static function direct(): array
    {
        return [
            'keep a fee of what a seller sells' => function (Story $story): void {
                $stripe = $story->stripe;
                $seller = $story->seller('standard');
                $on = ['stripe_account' => $seller];
                $customer = $stripe->customers->create(['name' => 'Sam', 'description' => 'stripe-fake contract test'], $on)->id;
                $story->remove(fn () => $stripe->customers->delete($customer, [], $on));
                $story->follow($customer, $seller);
                $card = $stripe->paymentMethods->attach('pm_card_visa', ['customer' => $customer], $on)->id;
                $stripe->customers->update($customer, ['invoice_settings' => ['default_payment_method' => $card]], $on);
                $payment = $story->tell('payment', fn () => $stripe->paymentIntents->create(['amount' => 2000, 'currency' => 'usd', 'customer' => $customer, 'payment_method' => $card, 'confirm' => true, 'off_session' => true, 'application_fee_amount' => 150, 'capture_method' => 'automatic', 'expand' => ['latest_charge']], $on));
                $fee = $payment->latest_charge->application_fee ?? null;
                $story->tell('its fee', fn () => $stripe->applicationFees->retrieve((string) $fee));
                $story->tell('refunded', fn () => $stripe->refunds->create(['payment_intent' => $payment->id, 'amount' => 1000, 'refund_application_fee' => true], $on));
                $story->tell('its fee after that', fn () => $stripe->applicationFees->retrieve((string) $fee));
                $stripe->invoiceItems->create(['customer' => $customer, 'amount' => 1000, 'currency' => 'usd'], $on);
                $invoice = $story->tell('invoice', fn () => $stripe->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include', 'auto_advance' => false, 'application_fee_amount' => 100], $on));
                $story->tell('invoice: paid', fn () => $stripe->invoices->pay($invoice->id, [], $on));
                $price = $stripe->prices->create(['currency' => 'usd', 'unit_amount' => 1000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'stripe-fake contract test']], $on)->id;
                $subscription = $story->tell('subscription', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'application_fee_percent' => 10], $on));
                $story->tell('subscription: invoice', fn () => $stripe->invoices->retrieve((string) $subscription->latest_invoice, [], $on));
                $story->tell('charges', fn () => self::whole($story, ['customer' => $customer, 'expand' => ['data.application_fee']], $on));
                $story->tell('too much', fn () => $stripe->paymentIntents->create(['amount' => 2000, 'currency' => 'usd', 'application_fee_amount' => 2500], $on));
            },
        ];
    }

    /** @param  array<string, mixed>  $more */
    private static function monthly(Story $story, array $more = []): string
    {
        return $story->stripe->prices->create(['currency' => 'usd', 'unit_amount' => 1000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'stripe-fake contract test']] + $more)->id;
    }

    /** Every charge of the customer, with what was passed on and kept. */
    private static function money(Story $story, string $customer, string $step): void
    {
        $story->tell("{$step}: charges", function () use ($story, $customer): Collection {
            $charges = self::whole($story, ['customer' => $customer, 'expand' => ['data.transfer', 'data.application_fee']]);
            foreach ($charges->data as $charge) { // Within hours Stripe said both pass and null of the same renewal.
                unset($charge->payment_method_details->card->checks);
            }

            return $charges;
        });
    }

    /** What a payment in Checkout passed on and kept. Stripe works out the rest of the charge later. */
    private static function later(Story $story, string $customer): void
    {
        $charge = self::whole($story, ['customer' => $customer, 'expand' => ['data.transfer', 'data.application_fee']])->data[0];
        $story->tell('its transfer', fn () => $story->stripe->transfers->retrieve($charge->transfer->id));
        $story->tell('its fee', fn () => $story->stripe->applicationFees->retrieve($charge->application_fee->id));
    }

    /**
     * Stripe passes the money on and takes the fee a moment after the charge.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, string>  $on
     * @return Collection<Charge>
     */
    private static function whole(Story $story, array $params, array $on = []): Collection
    {
        return $story->soon(fn () => $story->stripe->charges->all($params, $on), function (Collection $charges) use ($on): bool {
            foreach ($charges->data as $charge) {
                if ($charge->application_fee_amount !== null && ($charge->application_fee->balance_transaction ?? null) === null || $on === [] && $charge->transfer_data !== null && ! isset($charge->transfer->id)) {
                    return false;
                }
            }

            return true;
        });
    }
}
