<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\CheckoutPage;
use JonoBuilds\StripeFake\Tests\Version;

/** Stories about what a customer enters on the page of Checkout: promotion codes and where it is sent. */
final class PageStories
{
    private const THANKS = ['success_url' => 'https://shop.test/thanks'];

    private const MUGS = ['price_data' => ['currency' => 'gbp', 'unit_amount' => 1000, 'product_data' => ['name' => 'Mug']], 'quantity' => 2];

    private const PAYMENT = ['mode' => 'payment', 'line_items' => [self::MUGS], 'allow_promotion_codes' => true] + self::THANKS;

    private const HOME = ['name' => 'Alex', 'address' => ['line1' => '1 High Street', 'city' => 'Leeds', 'country' => 'GB', 'postal_code' => 'LS1 1AA']];

    private const ASKS = ['shipping_address_collection' => ['allowed_countries' => ['GB']]];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [...self::codes(), ...self::addresses()];
    }

    /**
     * @param  array<string, mixed>  $coupon
     * @param  array<string, mixed>  $extra
     * @return array{string, string} Its ID and what a customer types.
     */
    private static function code(Story $story, array $coupon = ['percent_off' => 25], array $extra = []): array
    {
        $id = $story->coupon($coupon);
        $code = $story->stripe->promotionCodes->create($extra + (Version::isBefore('2025-09-30.clover') ? ['coupon' => $id] : ['promotion' => ['type' => 'coupon', 'coupon' => $id]]));
        $story->remove(fn () => $story->stripe->promotionCodes->update($code->id, ['active' => false]));

        return [$code->id, $code->code];
    }

    /** @return array<string, Closure(Story): void> */
    private static function codes(): array
    {
        $subscribe = fn (array $coupon, array $extra = []): Closure => function (Story $story) use ($coupon, $extra): void {
            $sessions = $story->stripe->checkout->sessions;
            [$id, $code] = self::code($story, $coupon);
            $session = $sessions->create($extra + ['mode' => 'subscription', 'customer' => $story->customer(null), 'allow_promotion_codes' => true, 'line_items' => [['price' => SubscriptionScenarios::price($story->stripe), 'quantity' => 1]]] + self::THANKS)->id;
            $story->entersCode('code', $session, $code);
            $story->tell('entered', fn () => $sessions->retrieve($session));
            $story->completes($session);
            $story->tell('paid', fn () => $story->soon(fn () => $sessions->retrieve($session, ['expand' => ['subscription', 'invoice']]), fn ($session): bool => $session->status === 'complete' && $session->invoice !== null));
            $story->tell('code afterwards', fn () => $story->stripe->promotionCodes->retrieve($id));
        };

        // Before 2025-03-31.basil the invoice is final by then, and the page refuses the code.
        $afterDecline = fn (array $coupon): Closure => function (Story $story) use ($coupon): void {
            $sessions = $story->stripe->checkout->sessions;
            $customer = $story->customer(null);
            $session = $sessions->create(['mode' => 'subscription', 'customer' => $customer, 'allow_promotion_codes' => true, 'line_items' => [['price' => SubscriptionScenarios::price($story->stripe), 'quantity' => 1]]] + self::THANKS)->id;
            $story->completes($session, 'chargeDeclined');
            $story->entersCode('code', $session, self::code($story, $coupon)[1]);
            $story->completes($session);
            $story->tell('paid', fn () => $story->soon(fn () => $sessions->retrieve($session, ['expand' => ['subscription', Version::isBefore('2025-03-31.basil') ? 'invoice' : 'invoice.payments']]), fn ($session): bool => $session->status === 'complete' && $session->invoice !== null));
            $story->tell('payments', fn () => $story->stripe->paymentIntents->all(['customer' => $customer]));
        };

        return [
            'a promotion code in checkout' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                [$id, $code] = self::code($story, extra: ['max_redemptions' => 1]);
                $session = $sessions->create(['customer' => $story->customer(null)] + self::PAYMENT)->id;
                $story->entersCode('code', $session, strtolower($code));
                $story->tell('entered', fn () => $sessions->retrieve($session, ['expand' => ['total_details.breakdown', 'line_items.data.discounts']]));
                $story->tell('code before', fn () => $story->stripe->promotionCodes->retrieve($id));
                $story->completes($session);
                $story->tell('paid', fn () => $sessions->retrieve($session, ['expand' => ['payment_intent']]));
                $story->tell('code afterwards', fn () => $story->stripe->promotionCodes->retrieve($id));
            },
            'a promotion code for all of it in checkout' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                [, $code] = self::code($story, ['percent_off' => 100]);
                $session = $sessions->create(['customer' => $story->customer(null)] + self::PAYMENT)->id;
                $story->entersCode('code', $session, $code);
                $story->completes($session, null);
                $story->tell('paid', fn () => $sessions->retrieve($session));
            },
            'another promotion code in checkout' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $session = $sessions->create(['customer' => $story->customer(null)] + self::PAYMENT)->id;
                $story->entersCode('one', $session, self::code($story)[1]);
                $story->entersCode('another', $session, self::code($story, ['amount_off' => 300, 'currency' => 'gbp'])[1]);
                $story->tell('entered', fn () => $sessions->retrieve($session));
            },
            'a promotion code with an invoice in checkout' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $session = $sessions->create(['customer' => $story->customer(null), 'invoice_creation' => ['enabled' => true]] + self::PAYMENT)->id;
                $story->entersCode('code', $session, self::code($story)[1]);
                $story->completes($session);
                $story->tell('paid', fn () => $story->soon(fn () => $sessions->retrieve($session, ['expand' => ['invoice', 'payment_intent']]), fn ($session): bool => $session->invoice !== null));
            },
            'a promotion code for a subscription in checkout' => $subscribe(['percent_off' => 25]),
            'a promotion code for the first month in checkout' => $subscribe(['amount_off' => 300, 'currency' => 'gbp', 'duration' => 'once']),
            'a promotion code for a trial in checkout' => $subscribe(['percent_off' => 25, 'duration' => 'repeating', 'duration_in_months' => 3], ['subscription_data' => ['trial_period_days' => 14]]),
            'a promotion code for all of a subscription in checkout' => $subscribe(['percent_off' => 100]),
            'a promotion code after a decline in checkout' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $session = $sessions->create(['customer' => $story->customer(null)] + self::PAYMENT)->id;
                $story->completes($session, 'chargeDeclined');
                $payment = $sessions->retrieve($session)->payment_intent;
                $story->entersCode('code', $session, self::code($story, ['percent_off' => 100])[1]);
                $story->tell('entered', fn () => $sessions->retrieve($session));
                $story->completes($session, null);
                $story->tell('paid', fn () => $sessions->retrieve($session));
                $story->tell('payment', fn () => $story->soon(fn () => $story->stripe->paymentIntents->retrieve($payment), fn ($payment): bool => $payment->status === 'canceled'));
            },
            'a promotion code for a subscription after a decline in checkout' => $afterDecline(['percent_off' => 25]),
            'a promotion code for all of a subscription after a decline in checkout' => $afterDecline(['percent_off' => 100]),
            'cheaper shipping after a promotion code in checkout' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $option = fn (string $name, int $amount): array => ['shipping_rate_data' => ['display_name' => $name, 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => $amount, 'currency' => 'gbp']]];
                $session = $sessions->create(['customer' => $story->customer(null), 'shipping_options' => [$option('Post', 350), $option('Free', 0)]] + self::PAYMENT);
                [$post, $free] = array_map(fn ($option): string => (string) $option->shipping_rate, $session->shipping_options);
                $story->entersCode('code', $session->id, self::code($story, ['amount_off' => 1990, 'currency' => 'gbp'])[1]);
                $story->changesPage('free', $session->id, ['shipping_rate' => $free], fn (CheckoutPage $page) => $page->choosesShipping($free));
                $story->tell('too little', fn () => $sessions->retrieve($session->id));
                $story->changesPage('post', $session->id, ['shipping_rate' => $post], fn (CheckoutPage $page) => $page->choosesShipping($post));
                $story->completes($session->id);
                $story->tell('paid', fn () => $sessions->retrieve($session->id));
            },
            'promotion codes that checkout refuses' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $refuses = function (string $step, string $code, array $extra = []) use ($story, $stripe): void {
                    $session = $stripe->checkout->sessions->create($extra + self::PAYMENT)->id;
                    $story->entersCode($step, $session, $code);
                    $story->tell("total with {$step}", fn () => $stripe->checkout->sessions->retrieve($session)->amount_total);
                };
                $refuses('an unknown code', 'NOSUCHCODE1');
                [$id, $code] = self::code($story);
                $refuses('an ID', $id);
                $stripe->promotionCodes->update($id, ['active' => false]);
                $refuses('a code that is not active', $code);
                $refuses('a small order', self::code($story, extra: ['restrictions' => ['minimum_amount' => 2001, 'minimum_amount_currency' => 'gbp']])[1]);
                $refuses('a large order', self::code($story, extra: ['restrictions' => ['minimum_amount' => 2000, 'minimum_amount_currency' => 'gbp']])[1]);
                $refuses('a minimum in another currency', self::code($story, extra: ['restrictions' => ['minimum_amount' => 100, 'minimum_amount_currency' => 'usd']])[1]);
                [, $own] = self::code($story, extra: ['customer' => $customer]);
                $refuses('a code of a customer without one', $own);
                $refuses('a code of this customer', $own, ['customer' => $customer]);
                [, $first] = self::code($story, extra: ['restrictions' => ['first_time_transaction' => true]]);
                $refuses('a first payment without a customer', $first);
                $refuses('a first payment', $first, ['customer' => $customer]);
                $stripe->paymentIntents->create(['amount' => 500, 'currency' => 'gbp', 'customer' => $customer, 'payment_method' => 'pm_card_visa', 'confirm' => true, 'return_url' => 'https://shop.test']);
                $refuses('a second payment', $first, ['customer' => $customer]);
                [, $good] = self::code($story);
                $refuses('a page without codes', $good, ['allow_promotion_codes' => false]);
                $refuses('a coupon in another currency', self::code($story, ['amount_off' => 300, 'currency' => 'usd'])[1]);
                $refuses('a coupon for something else', self::code($story, ['percent_off' => 25, 'applies_to' => ['products' => [$stripe->prices->retrieve(SubscriptionScenarios::price($stripe))->product]]])[1]);
                $refuses('too little left', self::code($story, ['amount_off' => 1990, 'currency' => 'gbp'])[1]);
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function addresses(): array
    {
        $post = ['shipping_rate_data' => ['display_name' => 'Post', 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => 350, 'currency' => 'gbp']]];
        $courier = ['shipping_rate_data' => ['display_name' => 'Courier', 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => 900, 'currency' => 'gbp']]];

        return [
            'an address for the shipping in checkout' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $id = $sessions->create(['customer' => $story->customer(null)] + self::ASKS + self::PAYMENT)->id;
                $story->completes($id, shipping: self::HOME);
                $story->tell('paid', fn () => $sessions->retrieve($id, ['expand' => ['payment_intent.latest_charge', 'customer']]));
            },
            'the shipping address of a new customer in checkout' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $id = $sessions->create(['customer_creation' => 'always'] + self::ASKS + self::PAYMENT)->id;
                $story->completes($id, shipping: self::HOME);
                $story->follow($story->tell('paid', fn () => $sessions->retrieve($id, ['expand' => ['payment_intent', 'customer']]))->customer->id);
            },
            'the shipping address of a customer that checkout may change' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $id = $sessions->create(['customer' => $story->customer(null), 'customer_update' => ['shipping' => 'auto']] + self::ASKS + self::PAYMENT)->id;
                $story->completes($id, shipping: self::HOME);
                $story->tell('paid', fn () => $sessions->retrieve($id, ['expand' => ['customer']]));
            },
            'another shipping option in checkout' => function (Story $story) use ($post, $courier): void {
                $sessions = $story->stripe->checkout->sessions;
                $session = $sessions->create(['customer' => $story->customer(null), 'shipping_options' => [$post, $courier]] + self::ASKS + self::PAYMENT);
                $rate = $session->shipping_options[1]->shipping_rate;
                $story->entersCode('code', $session->id, self::code($story)[1]);
                $story->changesPage('courier', $session->id, ['shipping_rate' => $rate], fn (CheckoutPage $page) => $page->choosesShipping($rate));
                $story->tell('chosen', fn () => $sessions->retrieve($session->id));
                $story->changesPage('unknown', $session->id, ['shipping_rate' => 'shr_doesNotExist'], fn (CheckoutPage $page) => $page->choosesShipping('shr_doesNotExist'));
                $story->completes($session->id, shipping: self::HOME);
                $story->tell('paid', fn () => $sessions->retrieve($session->id, ['expand' => ['payment_intent', 'shipping_cost.shipping_rate']]));
            },
            'shipping with an invoice in checkout' => function (Story $story) use ($post): void {
                $sessions = $story->stripe->checkout->sessions;
                $id = $sessions->create(['customer' => $story->customer(null), 'invoice_creation' => ['enabled' => true], 'shipping_options' => [$post]] + self::ASKS + self::PAYMENT)->id;
                $story->completes($id, shipping: self::HOME);
                $story->tell('paid', fn () => $story->soon(fn () => $sessions->retrieve($id, ['expand' => ['invoice', 'payment_intent']]), fn ($session): bool => $session->invoice !== null));
            },
            'a known shipping address in checkout' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $id = $sessions->create(['customer' => $story->customer(null), 'payment_intent_data' => ['shipping' => self::HOME]] + self::PAYMENT)->id;
                $story->completes($id);
                $story->tell('paid', fn () => $sessions->retrieve($id, ['expand' => ['payment_intent']]));
                $story->tell('both', fn () => $sessions->create(['payment_intent_data' => ['shipping' => self::HOME]] + self::ASKS + self::PAYMENT));
            },
        ];
    }
}
