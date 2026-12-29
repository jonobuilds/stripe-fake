<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\CheckoutPage;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Price;

/** Stories about amounts in several currencies, and about prices that the customer chooses. */
final class CurrencyStories
{
    private const THANKS = ['success_url' => 'https://shop.test/thanks'];

    private const PRODUCT = ['product_data' => ['name' => CatalogueScenarios::NAME]];

    private const MONTHLY = ['recurring' => ['interval' => 'month']];

    private const IN_EUR = ['currency_options' => ['eur' => ['unit_amount' => 1200]]];

    private const CHOSEN = ['custom_unit_amount' => ['enabled' => true, 'minimum' => 500, 'maximum' => 5000, 'preset' => 1000]];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [...self::amounts(), ...self::uses(), ...self::chosen()];
    }

    /** @param  array<string, mixed>  $extra */
    private static function price(Story $story, array $extra): string
    {
        return self::tidy($story, $story->stripe->prices->create($extra + ['currency' => 'gbp'] + (isset($extra['custom_unit_amount']) ? [] : ['unit_amount' => 1000]) + self::PRODUCT))->id;
    }

    /** Takes the price and its product out of use at the end. */
    private static function tidy(Story $story, Price $price): Price
    {
        $story->remove(function () use ($story, $price): void {
            $story->stripe->products->update((string) $price->product, ['active' => false, 'default_price' => '']);
            $story->stripe->prices->update($price->id, ['active' => false]);
        });

        return $price;
    }

    /** @return array<string, Closure(Story): void> */
    private static function amounts(): array
    {
        return [
            'a price in several currencies' => function (Story $story): void {
                $prices = $story->stripe->prices;
                $new = fn (array $options) => self::tidy($story, $prices->create(['currency' => 'gbp', 'unit_amount' => 1000, 'currency_options' => $options, 'expand' => ['currency_options']] + self::PRODUCT));
                $id = $story->tell('created', fn () => $new(['usd' => ['unit_amount' => 1500, 'tax_behavior' => 'exclusive'], 'eur' => ['unit_amount' => 1200]]))->id;
                $story->tell('found', fn () => $prices->retrieve($id));
                $story->tell('whole', fn () => $prices->retrieve($id, ['expand' => ['currency_options']]));
                $story->tell('listed by another currency', fn () => $prices->all(['currency' => 'eur', 'limit' => 1])->data[0]->id === $id);
                $change = fn (mixed $options) => $prices->update($id, ['currency_options' => $options, 'expand' => ['currency_options']]);
                $story->tell('one more', fn () => $change(['jpy' => ['unit_amount' => 1300]]));
                $story->tell('changed', fn () => $change(['eur' => ['unit_amount' => 1300]]));
                $story->tell('without an amount', fn () => $change(['chf' => ['tax_behavior' => 'exclusive']]));
                $story->tell('its own', fn () => $change(['gbp' => ['unit_amount' => 1]]));
                $story->tell('one less', fn () => $change(['eur' => '']));
                $story->tell('none', fn () => $change(''));
                $story->tell('new with its own', fn () => $new(['gbp' => ['unit_amount' => 1]]));
                $story->tell('new without an amount', fn () => $new(['eur' => ['tax_behavior' => 'exclusive']]));
                $story->tell('new with both amounts', fn () => $new(['eur' => ['unit_amount' => 1, 'unit_amount_decimal' => '1']]));
                $story->tell('new with a negative amount', fn () => $new(['eur' => ['unit_amount' => -1]]));
                $story->tell('new with capitals', fn () => $new(['EUR' => ['unit_amount' => 1]]));
                $tiers = fn (int $first): array => ['tiers' => [['up_to' => 5, 'unit_amount' => $first], ['up_to' => 'inf', 'unit_amount' => 50]]];
                $story->tell('with tiers', fn () => self::tidy($story, $prices->create(['currency' => 'gbp', 'billing_scheme' => 'tiered', 'tiers_mode' => 'graduated', 'currency_options' => ['eur' => $tiers(120)], 'expand' => ['currency_options']] + $tiers(100) + self::MONTHLY + self::PRODUCT)));
            },
            'a currency that a price has already' => function (Story $story): void {
                $prices = $story->stripe->prices;
                $new = fn (array $eur, array $extra) => self::tidy($story, $prices->create($extra + ['currency' => 'gbp', 'currency_options' => ['eur' => $eur]] + self::PRODUCT))->id;
                $change = fn (string $id, array $eur) => $prices->update($id, ['currency_options' => ['eur' => $eur], 'expand' => ['currency_options']]);
                $id = $new(['unit_amount' => 1200], ['unit_amount' => 1000]);
                $story->tell('the same', fn () => $change($id, ['unit_amount' => 1200]));
                $story->tell('exclusive', fn () => $change($id, ['unit_amount' => 1200, 'tax_behavior' => 'exclusive']));
                $story->tell('exclusive again', fn () => $change($id, ['unit_amount_decimal' => '1200', 'tax_behavior' => 'exclusive']));
                $story->tell('inclusive', fn () => $change($id, ['unit_amount' => 1200, 'tax_behavior' => 'inclusive']));
                $story->tell('unspecified', fn () => $change($id, ['unit_amount' => 1200, 'tax_behavior' => 'unspecified']));
                $story->tell('without a tax_behavior', fn () => $change($id, ['unit_amount' => 1200]));
                $story->tell('found', fn () => $prices->retrieve($id, ['expand' => ['currency_options']]));
                $story->tell('only a tax_behavior', fn () => $change($id, ['tax_behavior' => 'exclusive']));
                $story->tell('another amount', fn () => $change($id, ['unit_amount' => 1300, 'tax_behavior' => 'exclusive']));
                $story->tell('another decimal amount', fn () => $change($id, ['unit_amount_decimal' => '1200.5']));
                $custom = $new(['custom_unit_amount' => ['enabled' => true, 'preset' => 1200]], ['custom_unit_amount' => ['enabled' => true, 'preset' => 1000]]);
                $story->tell('the same choice', fn () => $change($custom, ['custom_unit_amount' => ['enabled' => true, 'preset' => 1200]]));
                $story->tell('another choice', fn () => $change($custom, ['custom_unit_amount' => ['enabled' => true]]));
                $tiers = fn (int $first): array => ['tiers' => [['up_to' => 5, 'unit_amount' => $first], ['up_to' => 'inf', 'unit_amount' => 50]]];
                $tiered = $new($tiers(120), ['billing_scheme' => 'tiered', 'tiers_mode' => 'graduated'] + $tiers(100) + self::MONTHLY);
                $story->tell('the same tiers', fn () => $change($tiered, $tiers(120) + ['tax_behavior' => 'exclusive']));
                $story->tell('other tiers', fn () => $change($tiered, $tiers(130) + ['tax_behavior' => 'exclusive']));
            },
            'a coupon in several currencies' => function (Story $story): void {
                $coupons = $story->stripe->coupons;
                $id = $story->coupon(['amount_off' => 300, 'currency' => 'gbp', 'currency_options' => ['eur' => ['amount_off' => 350]]]);
                $story->tell('found', fn () => $coupons->retrieve($id));
                $story->tell('whole', fn () => $coupons->retrieve($id, ['expand' => ['currency_options']]));
                $change = fn (array $options) => $coupons->update($id, ['currency_options' => $options, 'expand' => ['currency_options']]);
                $story->tell('one more', fn () => $change(['usd' => ['amount_off' => 400]]));
                $story->tell('changed', fn () => $change(['eur' => ['amount_off' => 360]]));
                $story->tell('its own', fn () => $change(['gbp' => ['amount_off' => 1]]));
                $story->tell('a percentage', fn () => $coupons->create(['percent_off' => 5, 'currency_options' => ['eur' => ['amount_off' => 350]]]));
                $code = $story->stripe->promotionCodes->create((Version::isBefore('2025-09-30.clover') ? ['coupon' => $id] : ['promotion' => ['type' => 'coupon', 'coupon' => $id]]) + [
                    'restrictions' => ['minimum_amount' => 2100, 'minimum_amount_currency' => 'gbp', 'currency_options' => ['eur' => ['minimum_amount' => 2500]]],
                ]);
                $story->remove(fn () => $story->stripe->promotionCodes->update($code->id, ['active' => false]));
                $story->tell('code', fn () => $story->stripe->promotionCodes->retrieve($code->id, ['expand' => ['restrictions.currency_options']]));
                $price = self::price($story, self::IN_EUR);
                foreach ([2, 3] as $quantity) {
                    $session = $story->stripe->checkout->sessions->create(['mode' => 'payment', 'currency' => 'eur', 'allow_promotion_codes' => true, 'line_items' => [['price' => $price, 'quantity' => $quantity]]] + self::THANKS)->id;
                    $story->entersCode("{$quantity} of them", $session, $code->code);
                    $story->tell("total of {$quantity}", fn () => $story->stripe->checkout->sessions->retrieve($session));
                }
            },
            'a shipping rate in several currencies' => function (Story $story): void {
                $rates = $story->stripe->shippingRates;
                $whole = ['expand' => ['fixed_amount.currency_options']];
                $id = $story->tell('created', fn () => $rates->create(['display_name' => 'Post', 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => 350, 'currency' => 'gbp', 'currency_options' => ['eur' => ['amount' => 400]]]] + $whole))->id;
                $story->remove(fn () => $rates->update($id, ['active' => false]));
                $story->tell('found', fn () => $rates->retrieve($id));
                $change = fn (array $options) => $rates->update($id, ['fixed_amount' => ['currency_options' => $options]] + $whole);
                $story->tell('one more', fn () => $change(['usd' => ['amount' => 500, 'tax_behavior' => 'inclusive']]));
                $story->tell('another amount', fn () => $change(['eur' => ['amount' => 450]]));
                $story->tell('with tax', fn () => $change(['eur' => ['tax_behavior' => 'inclusive']]));
                $story->tell('its own', fn () => $change(['gbp' => ['amount' => 1]]));
                $story->tell('listed by another currency', fn () => array_filter($rates->all(['currency' => 'eur', 'limit' => 5])->data, fn ($rate): bool => $rate->id === $id) !== []);
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function uses(): array
    {
        return [
            'checkout in another currency' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $price = self::price($story, self::IN_EUR);
                $customer = $story->customer(null);
                $line = ['price' => $price, 'quantity' => 2];
                $post = fn (array $options = []): array => ['shipping_options' => [['shipping_rate_data' => ['display_name' => 'Post', 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => 350, 'currency' => 'gbp'] + $options]]]];
                $rate = $story->stripe->shippingRates->create($post(['currency_options' => ['eur' => ['amount' => 400]]])['shipping_options'][0]['shipping_rate_data'])->id;
                $story->remove(fn () => $story->stripe->shippingRates->update($rate, ['active' => false]));
                $new = fn (array $extra) => $sessions->create($extra + ['mode' => 'payment', 'line_items' => [$line], 'currency' => 'eur', 'customer' => $customer] + self::THANKS);
                $coupon = $story->coupon(['amount_off' => 300, 'currency' => 'gbp', 'currency_options' => ['eur' => ['amount_off' => 350]]]);
                $id = $story->tell('created', fn () => $new(['discounts' => [['coupon' => $coupon]], 'expand' => ['line_items'], 'shipping_options' => [['shipping_rate' => $rate]]]))->id;
                $story->completes($id);
                $story->tell('paid', fn () => $sessions->retrieve($id, ['expand' => ['payment_intent']]));
                $story->tell('without a currency', fn () => $new(['currency' => 'gbp']));
                $story->tell('a currency that it does not have', fn () => $new(['currency' => 'jpy']));
                $story->tell('beside a price without it', fn () => $new(['line_items' => [$line, ['price' => self::price($story, []), 'quantity' => 1]]]));
                $story->tell('shipping without it', fn () => $new($post()));
                $story->tell('new shipping with it', fn () => $new($post(['currency_options' => ['eur' => ['amount' => 400]]])));
                $link = $story->tell('link', fn () => $story->stripe->paymentLinks->create(['line_items' => [$line], 'currency' => 'eur', 'expand' => ['line_items']]))->id;
                $story->remove(fn () => $story->stripe->paymentLinks->update($link, ['active' => false]));
            },
            'subscriptions in another currency' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer('pm_card_visa');
                $price = self::price($story, self::IN_EUR + self::MONTHLY);
                $new = fn (array $extra) => $stripe->subscriptions->create($extra + ['customer' => $customer, 'items' => [['price' => $price]], 'currency' => 'eur', 'expand' => ['latest_invoice']]);
                $preview = fn (array $extra) => Version::isBefore('2025-03-31.basil')
                    ? $stripe->invoices->upcoming(['customer' => $customer, 'subscription_items' => [['price' => $price]]] + $extra)
                    : $stripe->invoices->createPreview(['customer' => $customer, 'subscription_details' => ['items' => [['price' => $price]]]] + $extra);
                $story->tell('preview', fn () => $preview(['currency' => 'eur']));
                $story->tell('a currency that it does not have', fn () => $new(['currency' => 'jpy']));
                $story->tell('beside a price without it', fn () => $new(['items' => [['price' => $price], ['price' => self::price($story, self::MONTHLY)]]]));
                $id = $story->tell('created', fn () => $new(['add_invoice_items' => [['price' => self::price($story, ['currency_options' => ['eur' => ['unit_amount' => 70]]])]]]))->id;
                $story->tell('preview of the next', fn () => $preview([]));
                $story->tell('another in the first currency', fn () => $new(['currency' => 'gbp']));
                $item = $stripe->subscriptions->retrieve($id)->items->data[0]->id;
                $story->tell('a price without it', fn () => $stripe->subscriptions->update($id, ['items' => [['id' => $item, 'price' => self::price($story, self::MONTHLY)]]]));
                $story->tell('another price', fn () => $stripe->subscriptions->update($id, ['items' => [['id' => $item, 'price' => self::price($story, ['currency_options' => ['eur' => ['unit_amount' => 2400]]] + self::MONTHLY)]]]));
            },
            'invoice items in several currencies' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $priced = fn (string $price): array => Version::isBefore('2025-03-31.basil') ? ['price' => $price] : ['pricing' => ['price' => $price]];
                $both = self::price($story, self::IN_EUR);
                $other = self::price($story, ['currency_options' => ['eur' => ['unit_amount' => 1300]]]);
                $one = self::price($story, []);
                $archived = self::price($story, self::IN_EUR);
                $stripe->products->update((string) $stripe->prices->retrieve($archived)->product, ['default_price' => '']);
                $stripe->prices->update($archived, ['active' => false]);
                $new = fn (string $price, array $extra = []) => $stripe->invoiceItems->create($extra + ['customer' => $customer] + $priced($price));
                $story->tell('a currency that it does not have', fn () => $new($both, ['currency' => 'jpy']));
                $story->tell('archived', fn () => $new($archived));
                $story->tell('archived in another currency', fn () => $new($archived, ['currency' => 'eur']));
                $item = $story->tell('the first', fn () => $new($both, ['currency' => 'eur']))->id;
                $story->tell('another price', fn () => $stripe->invoiceItems->update($item, $priced($other)));
                $story->tell('a price without it', fn () => $stripe->invoiceItems->update($item, $priced($one)));
                $story->tell('in the currency of the customer', fn () => $new($both));
                $story->tell('without that currency', fn () => $new($one));
                $story->tell('in the one of the request', fn () => $new($both, ['currency' => 'gbp']));
                foreach (['gbp', 'eur'] as $currency) {
                    $invoice = $stripe->invoices->create(['customer' => $customer, 'currency' => $currency, 'pending_invoice_items_behavior' => 'exclude'])->id;
                    $story->remove(fn () => $stripe->invoices->delete($invoice));
                    $story->tell("on an invoice in {$currency}", fn () => $new($both, ['invoice' => $invoice]));
                    $story->tell("without that currency on an invoice in {$currency}", fn () => $new($one, ['invoice' => $invoice]));
                }
                $story->tell('another currency than its invoice', fn () => $new($both, ['invoice' => $invoice, 'currency' => 'gbp']));
            },
            'checkout in the currency of the customer' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $customer = $story->customer(null);
                $story->stripe->invoiceItems->create(['customer' => $customer, 'amount' => 500, 'currency' => 'eur']);
                $line = fn (string $price): array => ['price' => $price, 'quantity' => 1];
                $both = $line(self::price($story, self::IN_EUR + self::MONTHLY));
                $one = $line(self::price($story, self::MONTHLY));
                $new = fn (array $lines, array $extra = []) => $sessions->create($extra + ['mode' => 'subscription', 'customer' => $customer, 'line_items' => $lines] + self::THANKS);
                $id = $story->tell('created', fn () => $new([$both]))->id;
                $story->tell('without that currency', fn () => $new([$one]));
                $story->tell('beside a price without it', fn () => $new([$both, $one]));
                $story->tell('its currency, which the price does not have', fn () => $new([$one], ['currency' => 'eur']));
                $story->tell('another currency', fn () => $new([$both], ['currency' => 'gbp']));
                $story->tell('one payment', fn () => $new([$line(self::price($story, self::IN_EUR))], ['mode' => 'payment']));
                $story->completes($id);
                $story->tell('paid', fn () => $story->soon(fn () => $sessions->retrieve($id, ['expand' => ['subscription']]), fn ($session): bool => $session->status === 'complete' && $session->invoice !== null));
            },
            'a subscription from checkout in another currency' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $id = $sessions->create(['mode' => 'subscription', 'customer' => $story->customer(null), 'currency' => 'eur', 'line_items' => [['price' => self::price($story, self::IN_EUR + self::MONTHLY), 'quantity' => 1]]] + self::THANKS)->id;
                $story->completes($id);
                $story->tell('paid', fn () => $story->soon(fn () => $sessions->retrieve($id, ['expand' => ['subscription', 'invoice']]), fn ($session): bool => $session->status === 'complete' && $session->invoice !== null));
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function chosen(): array
    {
        return [
            'prices that a customer chooses' => function (Story $story): void {
                $new = fn (array $custom, array $extra = []) => self::tidy($story, $story->stripe->prices->create($extra + ['currency' => 'gbp', 'custom_unit_amount' => $custom + ['enabled' => true]] + self::PRODUCT));
                $story->tell('created', fn () => $new(['minimum' => 500, 'maximum' => 5000, 'preset' => 1000]));
                $story->tell('open', fn () => $new([]));
                $story->tell('in several currencies', fn () => $new(['preset' => 1000], ['currency_options' => ['eur' => ['custom_unit_amount' => ['enabled' => true, 'preset' => 1200]]], 'expand' => ['currency_options']]));
                $story->tell('another kind in another currency', fn () => $new([], self::IN_EUR));
                $story->tell('not enabled', fn () => $new(['enabled' => false]));
                $story->tell('with an amount', fn () => $new([], ['unit_amount' => 5]));
                $story->tell('every month', fn () => $new([], self::MONTHLY));
                $story->tell('a preset below the minimum', fn () => $new(['minimum' => 500, 'preset' => 100]));
                $story->tell('a preset above the maximum', fn () => $new(['maximum' => 500, 'preset' => 1000]));
                $story->tell('a minimum above the maximum', fn () => $new(['minimum' => 500, 'maximum' => 100]));
                $story->tell('a tiny minimum', fn () => $new(['minimum' => 1]));
                $story->tell('a tiny preset', fn () => $new(['preset' => 1]));
                $story->tell('a huge maximum', fn () => $new(['maximum' => 1_000_001]));
            },
            'checkout with an amount that the customer chooses' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $price = self::price($story, self::CHOSEN);
                $customer = $story->customer(null);
                $new = fn (array $extra = [], array $line = []) => $sessions->create($extra + ['mode' => 'payment', 'customer' => $customer, 'line_items' => [$line + ['price' => $price, 'quantity' => 1]]] + self::THANKS);
                $id = $story->tell('created', fn () => $new(['invoice_creation' => ['enabled' => true], 'expand' => ['line_items']]))->id;
                $line = $sessions->allLineItems($id)->data[0]->id;
                foreach ([499, 5001, 500, 2500] as $amount) {
                    $story->changesPage("chooses {$amount}", $id, ['updated_line_item_amount' => ['line_item_id' => $line, 'unit_amount' => $amount]], fn (CheckoutPage $page) => $page->choosesAmount($amount));
                }
                $story->tell('chosen', fn () => $sessions->retrieve($id, ['expand' => ['line_items']]));
                $story->completes($id);
                $story->tell('paid', fn () => $story->soon(fn () => $sessions->retrieve($id, ['expand' => ['payment_intent', 'invoice']]), fn ($session): bool => $session->invoice !== null));
                $story->tell('two', fn () => $new([], ['quantity' => 2]));
                $story->tell('two lines', fn () => $new(['line_items' => [['price' => $price, 'quantity' => 1], ['price' => self::price($story, []), 'quantity' => 1]]]));
                $story->tell('another quantity', fn () => $new([], ['adjustable_quantity' => ['enabled' => true]]));
                $story->tell('with a discount', fn () => $new(['discounts' => [['coupon' => $story->coupon(['percent_off' => 25])]]]));
                $story->tell('with promotion codes', fn () => $new(['allow_promotion_codes' => true]));
                $story->tell('an invoice item', fn () => $story->stripe->invoiceItems->create(['customer' => $customer] + (Version::isBefore('2025-03-31.basil') ? ['price' => $price] : ['pricing' => ['price' => $price]])));
                $story->tell('a quote', fn () => $story->stripe->quotes->create(['line_items' => [['price' => $price]]]));
                $story->tell('a link with codes', fn () => $story->stripe->paymentLinks->create(['line_items' => [['price' => $price, 'quantity' => 1]], 'allow_promotion_codes' => true]));
                $story->tell('a link for two', fn () => $story->stripe->paymentLinks->create(['line_items' => [['price' => $price, 'quantity' => 2]]]));
            },
        ];
    }
}
