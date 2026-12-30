<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;

/** Stories about what an invoice says beside its lines, previews with extra lines, and lists with filters. */
final class InvoiceDetailStories
{
    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [
            'extra fields, a number and shipping on an invoice' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $stripe->invoiceItems->create(['customer' => $customer, 'amount' => 1000, 'currency' => 'gbp']);
                $address = ['name' => 'Sam', 'phone' => '+441134960000', 'address' => ['line1' => '1 High Street', 'city' => 'Leeds', 'postal_code' => 'LS1 1AA', 'country' => 'GB']];
                $rate = self::rate($story);
                $number = 'T-'.bin2hex(random_bytes(6));
                $invoice = $story->tell('draft', fn () => $stripe->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include', 'custom_fields' => [['name' => 'Order', 'value' => '12'], ['name' => 'Buyer', 'value' => 'Sam']],
                    'shipping_cost' => ['shipping_rate' => $rate], 'shipping_details' => $address] + (Version::isBefore('2023-10-16') ? [] : ['number' => $number, 'issuer' => ['type' => 'self']])))->id;
                $story->tell('five fields', fn () => $stripe->invoices->update($invoice, ['custom_fields' => array_fill(0, 5, ['name' => 'a', 'value' => 'b'])]));
                $story->tell('a long name', fn () => $stripe->invoices->update($invoice, ['custom_fields' => [['name' => str_repeat('a', 41), 'value' => 'b']]]));
                $story->tell('a field without a value', fn () => $stripe->invoices->update($invoice, ['custom_fields' => [['name' => 'a']]]));
                $story->tell('an unknown shipping rate', fn () => $stripe->invoices->update($invoice, ['shipping_cost' => ['shipping_rate' => 'shr_doesNotExist']]));
                $story->tell('details without an address', fn () => $stripe->invoices->update($invoice, ['shipping_details' => ['name' => 'Sam']]));
                $story->tell('no shipping', fn () => $stripe->invoices->update($invoice, ['shipping_cost' => '', 'shipping_details' => '', 'custom_fields' => '']));
                $story->tell('a rate of its own', fn () => $stripe->invoices->update($invoice, ['shipping_cost' => ['shipping_rate_data' => ['display_name' => 'Van', 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => 250, 'currency' => 'gbp']]], 'footer' => 'Thanks']));
                if (! Version::isBefore('2023-10-16')) {
                    $story->tell('a long number', fn () => $stripe->invoices->update($invoice, ['number' => str_repeat('1', 27)]));
                    $other = $stripe->invoices->create(['customer' => $customer])->id;
                    $story->tell('a number twice', fn () => $stripe->invoices->update($other, ['number' => $number]));
                    $stripe->invoices->delete($other);
                }
                $story->tell('final', fn () => $stripe->invoices->finalizeInvoice($invoice, ['auto_advance' => false]));
                foreach (['custom_fields' => [['name' => 'a', 'value' => 'b']], 'shipping_details' => $address, 'shipping_cost' => ['shipping_rate' => $rate], 'footer' => 'x'] as $name => $value) {
                    $story->tell("{$name} when final", fn () => $stripe->invoices->update($invoice, [$name => $value]));
                }
                $story->tell('paid', fn () => $stripe->invoices->pay($invoice));
            },
            'an invoice that counts from another day' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $stripe->invoiceItems->create(['customer' => $customer, 'amount' => 1000, 'currency' => 'gbp']);
                $invoice = $story->tell('draft', fn () => $stripe->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include', 'effective_at' => $story->start - 86400]))->id;
                $story->tell('in the future', fn () => $stripe->invoices->update($invoice, ['effective_at' => $story->start + 86400]));
                $story->tell('not a time', fn () => $stripe->invoices->update($invoice, ['effective_at' => 'soon']));
                $story->tell('final', fn () => $stripe->invoices->finalizeInvoice($invoice));
                $second = $stripe->invoices->create(['customer' => $customer, 'effective_at' => $story->start - 86400])->id;
                $story->tell('unset', fn () => $stripe->invoices->update($second, ['effective_at' => '']));
                if (Version::isBefore('2024-10-28.acacia')) {
                    return;
                }
                $story->tell('final by itself, without auto_advance', fn () => $stripe->invoices->update($second, ['automatically_finalizes_at' => $story->start + 86400]));
                $story->tell('final by itself', fn () => $stripe->invoices->update($second, ['auto_advance' => true, 'automatically_finalizes_at' => $story->start + 86400]));
                $story->tell('not any more', fn () => $stripe->invoices->update($second, ['automatically_finalizes_at' => '']));
            },
            'an invoice of a customer finalizes and collects by itself' => function (Story $story): void {
                if (Version::isBefore('2024-10-28.acacia')) {
                    return;
                }
                $stripe = $story->stripe;
                $clock = self::clock($story);
                $customer = $stripe->customers->create(['test_clock' => $clock, 'payment_method' => 'pm_card_visa', 'invoice_settings' => ['default_payment_method' => 'pm_card_visa']])->id;
                $story->follow($customer);
                $stripe->invoiceItems->create(['customer' => $customer, 'amount' => 1000, 'currency' => 'gbp']);
                $invoice = $story->tell('draft', fn () => $stripe->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include', 'auto_advance' => true, 'automatically_finalizes_at' => $story->start + 3 * 86400]))->id;
                self::goTo($story, $clock, $story->start + 2 * 86400);
                $story->tell('after two days', fn () => $stripe->invoices->retrieve($invoice));
                self::goTo($story, $clock, $story->start + 4 * 86400);
                $story->tell('after four days', fn () => $stripe->invoices->retrieve($invoice));
            },
            'correct an invoice with a revision' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $stripe->invoiceItems->create(['customer' => $customer, 'amount' => 1000, 'currency' => 'gbp', 'description' => 'Work']);
                $invoice = $stripe->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include', 'custom_fields' => [['name' => 'Order', 'value' => '12']], 'footer' => 'Thanks'])->id;
                $revise = fn (string $of, array $params = []) => $stripe->invoices->create(['from_invoice' => ['invoice' => $of, 'action' => 'revision']] + $params);
                $story->tell('of a draft', fn () => $revise($invoice));
                $stripe->invoices->finalizeInvoice($invoice);
                $story->tell('of an unknown invoice', fn () => $revise('in_doesNotExist'));
                $story->tell('with a customer', fn () => $revise($invoice, ['customer' => $customer]));
                $revision = $story->tell('revision', fn () => $revise($invoice))->id;
                $story->tell('corrected', fn () => $stripe->invoices->update($revision, ['custom_fields' => [['name' => 'Order', 'value' => '13']]]));
                $story->tell('final', fn () => $stripe->invoices->finalizeInvoice($revision));
                $story->tell('the first', fn () => $stripe->invoices->retrieve($invoice));
                $story->tell('of the void one', fn () => $revise($invoice));
                $second = $revise($revision)->id;
                $stripe->invoices->finalizeInvoice($second);
                $story->tell('the first after two', fn () => $stripe->invoices->retrieve($invoice));
                $stripe->invoices->pay($second);
                $story->tell('of a paid one', fn () => $revise($second));
            },
            'what a customer says about their invoices' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $story->tell('settings', fn () => $stripe->customers->update($customer, ['invoice_settings' => ['custom_fields' => [['name' => 'Buyer', 'value' => 'Sam']], 'footer' => 'Thanks', 'rendering_options' => ['amount_tax_display' => 'include_inclusive_tax']]]));
                $story->tell('five fields', fn () => $stripe->customers->update($customer, ['invoice_settings' => ['custom_fields' => array_fill(0, 5, ['name' => 'a', 'value' => 'b'])]]));
                $story->tell('an unknown display', fn () => $stripe->customers->update($customer, ['invoice_settings' => ['rendering_options' => ['amount_tax_display' => 'x']]]));
                $stripe->invoiceItems->create(['customer' => $customer, 'amount' => 1000, 'currency' => 'gbp']);
                $invoice = $story->tell('invoice', fn () => $stripe->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include']))->id;
                $story->tell('without the fields', fn () => $stripe->customers->update($customer, ['invoice_settings' => ['custom_fields' => '', 'footer' => '']]));
                $story->tell('the same invoice', fn () => $stripe->invoices->finalizeInvoice($invoice));
                $story->tell('a prefix with a space', fn () => $stripe->customers->update($customer, ['invoice_prefix' => 'A B']));
                $prefix = 'T'.strtoupper(bin2hex(random_bytes(4)));
                $story->tell('a prefix', fn () => $stripe->customers->update($customer, ['invoice_prefix' => $prefix]));
                if (! Version::isBefore('2025-09-30.clover')) {
                    $made = $story->tell('a business', fn () => $stripe->customers->create(['business_name' => 'Example Ltd', 'individual_name' => 'Alex']))->id;
                    $story->tell('without a person', fn () => $stripe->customers->update($made, ['individual_name' => '']));
                    $stripe->customers->delete($made);
                    $made = $story->tell('a person', fn () => $stripe->customers->create(['individual_name' => 'Alex']))->id;
                    $stripe->customers->delete($made);
                }
            },
            'preview an invoice with extra lines' => function (Story $story): void {
                $stripe = $story->stripe;
                if (Version::isBefore('2024-10-28.acacia')) {
                    return;
                }
                $customer = $story->customer();
                $price = $stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 1000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'stripe-fake contract test']])->id;
                $waiting = $stripe->invoiceItems->create(['customer' => $customer, 'amount' => 300, 'currency' => 'gbp', 'description' => 'Waiting'])->id;
                $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]]])->id;
                $waiting = $stripe->invoiceItems->create(['customer' => $customer, 'amount' => 300, 'currency' => 'gbp', 'description' => 'Waiting'])->id;
                $preview = fn (array $items, array $more = []) => $stripe->invoices->createPreview(['customer' => $customer, 'invoice_items' => $items] + $more);
                $story->tell('extra', fn () => $preview([['amount' => 500, 'currency' => 'gbp', 'description' => 'Extra']], ['subscription' => $subscription]));
                $story->tell('without the subscription', fn () => $preview([['amount' => 500, 'currency' => 'gbp', 'description' => 'Extra'], ['price_data' => ['currency' => 'gbp', 'product' => $stripe->prices->retrieve($price)->product, 'unit_amount' => 50], 'quantity' => 3]]));
                $story->tell('changed', fn () => $preview([['invoiceitem' => $waiting, 'amount' => 200]], ['subscription' => $subscription]));
                $story->tell('an unknown item', fn () => $preview([['invoiceitem' => 'ii_doesNotExist', 'amount' => 200]], ['subscription' => $subscription]));
                $story->tell('another currency', fn () => $preview([['amount' => 500, 'currency' => 'usd']], ['subscription' => $subscription]));
                $story->tell('with a change', fn () => $preview([['amount' => 500, 'currency' => 'gbp']], ['subscription' => $subscription, 'subscription_details' => ['cancel_at_period_end' => true]]));
                $story->tell('resume_at', fn () => $stripe->invoices->createPreview(['customer' => $customer, 'subscription' => $subscription, 'subscription_details' => ['resume_at' => 'now']]));
                $story->tell('issuer', fn () => $stripe->invoices->createPreview(['customer' => $customer, 'subscription' => $subscription, 'issuer' => ['type' => 'self']]));
                foreach (['later' => 10, 'earlier' => -5] as $name => $days) {
                    $story->tell("a new one from {$name}", fn () => $stripe->invoices->createPreview(['customer' => $customer, 'subscription_details' => ['items' => [['price' => $price]], 'start_date' => $story->start + $days * 86400]]));
                }
                $story->tell('a new one from earlier, without the part', fn () => $stripe->invoices->createPreview(['customer' => $customer, 'subscription_details' => ['items' => [['price' => $price]], 'start_date' => $story->start - 5 * 86400, 'proration_behavior' => 'none']]));
                $story->tell('start of the old one', fn () => $stripe->invoices->createPreview(['customer' => $customer, 'subscription' => $subscription, 'subscription_details' => ['start_date' => $story->start - 86400]]));
            },
            'filter lists of billing' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $product = $stripe->products->create(['name' => 'stripe-fake contract test', 'shippable' => true, 'url' => 'https://example.com/'.$customer])->id;
                $price = $stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 1000, 'recurring' => ['interval' => 'month'], 'product' => $product])->id;
                $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]]]);
                $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'collection_method' => 'send_invoice', 'days_until_due' => 7]);
                $stripe->invoiceItems->create(['customer' => $customer, 'amount' => 700, 'currency' => 'gbp']);
                $stripe->customers->createBalanceTransaction($customer, ['amount' => 100, 'currency' => 'gbp']);
                $times = ['lately' => ['gte' => $story->start - 3600], 'long ago' => ['lt' => 1000000]];
                foreach ($times as $name => $range) {
                    $story->tell("subscriptions: {$name}", fn () => $stripe->subscriptions->all(['customer' => $customer, 'created' => $range]));
                    $story->tell("period start: {$name}", fn () => count($stripe->subscriptions->all(['customer' => $customer, 'current_period_start' => $range])->data));
                    $story->tell("period end: {$name}", fn () => count($stripe->subscriptions->all(['customer' => $customer, 'current_period_end' => $range])->data));
                    $story->tell("invoices: {$name}", fn () => count($stripe->invoices->all(['customer' => $customer, 'created' => $range])->data));
                    $story->tell("due: {$name}", fn () => $stripe->invoices->all(['customer' => $customer, 'due_date' => $range]));
                    $story->tell("items: {$name}", fn () => $stripe->invoiceItems->all(['customer' => $customer, 'created' => $range]));
                    $story->tell("prices: {$name}", fn () => $stripe->prices->all(['product' => $product, 'created' => $range]));
                    if (! Version::isBefore('2025-11-17.clover')) {
                        $story->tell("balance: {$name}", fn () => $stripe->customers->allBalanceTransactions($customer, ['created' => $range]));
                    }
                }
                foreach (['charge_automatically', 'send_invoice', 'x'] as $method) {
                    $story->tell("subscriptions: {$method}", fn () => $stripe->subscriptions->all(['customer' => $customer, 'collection_method' => $method]));
                }
                $story->tell('taxed', fn () => $stripe->subscriptions->all(['customer' => $customer, 'automatic_tax' => ['enabled' => true]]));
                $story->tell('licensed', fn () => $stripe->prices->all(['product' => $product, 'recurring' => ['usage_type' => 'licensed']]));
                $story->tell('metered', fn () => $stripe->prices->all(['product' => $product, 'recurring' => ['usage_type' => 'metered']]));
                $story->tell('products by address', fn () => $stripe->products->all(['url' => 'https://example.com/'.$customer]));
                $story->tell('products that ship', fn () => $stripe->products->all(['url' => 'https://example.com/'.$customer, 'shippable' => false]));
            },
            'lists leave out what has a test clock' => function (Story $story): void {
                $stripe = $story->stripe;
                $email = 'stripe-fake-'.bin2hex(random_bytes(6)).'@example.com';
                $customer = $stripe->customers->create(['test_clock' => self::clock($story), 'email' => $email, 'payment_method' => 'pm_card_visa', 'invoice_settings' => ['default_payment_method' => 'pm_card_visa']])->id;
                $price = $stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 1000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'stripe-fake contract test']])->id;
                $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]]])->id;
                $story->tell('customers', fn () => count($stripe->customers->all(['email' => $email])->data));
                $story->tell('subscriptions of the price', fn () => count($stripe->subscriptions->all(['price' => $price])->data));
                $story->tell('subscriptions of the customer', fn () => count($stripe->subscriptions->all(['price' => $price, 'customer' => $customer])->data));
                $story->tell('invoices of the subscription', fn () => count($stripe->invoices->all(['subscription' => $subscription])->data));
            },
            'more about a product' => function (Story $story): void {
                $stripe = $story->stripe;
                $features = Version::isBefore('2024-04-10') ? 'features' : 'marketing_features';
                $size = ['height' => 1.5, 'length' => 2, 'weight' => 3, 'width' => 4];
                $product = $story->tell('made', fn () => $stripe->products->create(['name' => 'stripe-fake contract test', $features => [['name' => 'Fast'], ['name' => 'Small']], 'package_dimensions' => $size]))->id;
                $story->tell('part of a size', fn () => $stripe->products->update($product, ['package_dimensions' => ['height' => 1]]));
                $story->tell('too many decimals', fn () => $stripe->products->update($product, ['package_dimensions' => ['height' => 1.555] + $size]));
                $story->tell('sixteen features', fn () => $stripe->products->update($product, [$features => array_fill(0, 16, ['name' => 'x'])]));
                $story->tell('a long feature', fn () => $stripe->products->update($product, [$features => [['name' => str_repeat('x', 81)]]]));
                $story->tell('neither', fn () => $stripe->products->update($product, [$features => '', 'package_dimensions' => '']));
                $stripe->products->delete($product);
            },
        ];
    }

    /** A test clock of the API, which the fake has too. */
    public static function clock(Story $story): string
    {
        $clocks = $story->stripe->testHelpers->testClocks;
        $clock = $clocks->create(['frozen_time' => $story->start, 'name' => 'stripe-fake contract test'])->id;
        $story->remove(fn () => $clocks->delete($clock));

        return $clock;
    }

    public static function goTo(Story $story, string $clock, int $time): void
    {
        $clocks = $story->stripe->testHelpers->testClocks;
        $clocks->advance($clock, ['frozen_time' => $time]);
        for ($tries = 0; $tries < 300 && $clocks->retrieve($clock)->status !== 'ready'; $tries++) {
            sleep(1);
        }
    }

    private static function rate(Story $story): string
    {
        $rate = $story->stripe->shippingRates->create(['display_name' => 'Post', 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => 400, 'currency' => 'gbp']])->id;
        $story->remove(fn () => $story->stripe->shippingRates->update($rate, ['active' => false]));

        return $rate;
    }
}
