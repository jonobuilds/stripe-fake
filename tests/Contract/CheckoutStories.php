<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Checkout\Session;
use Stripe\PaymentLink;

/** Stories about Checkout, payment links, shipping rates and the customer portal. */
final class CheckoutStories
{
    private const THANKS = ['success_url' => 'https://shop.test/thanks'];

    private const MUGS = ['price_data' => ['currency' => 'gbp', 'unit_amount' => 1000, 'product_data' => ['name' => 'Mug', 'description' => 'Blue']], 'quantity' => 2];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [...self::payments(), ...self::others(), ...self::dated(), ...self::mistakes(), ...self::links(), ...self::portal()];
    }

    /** @return array<string, Closure(Story): void> */
    private static function payments(): array
    {
        return [
            'checkout' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $id = $story->tell('created', fn () => $sessions->create(['mode' => 'payment', 'line_items' => [self::MUGS]] + self::THANKS))->id;
                $story->tell('found', fn () => $sessions->retrieve($id));
                $story->tell('lines', fn () => $sessions->allLineItems($id));
                $story->tell('with lines', fn () => $sessions->retrieve($id, ['expand' => ['line_items']]));
                $story->completes($id);
                $paid = $story->tell('paid', fn () => $sessions->retrieve($id, ['expand' => ['payment_intent.latest_charge']]));
                $story->tell('by payment', fn () => $sessions->all(['payment_intent' => $paid->payment_intent->id]));
                $story->tell('expired after that', fn () => $sessions->expire($id));
            },
            'checkout with everything' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $customer = $story->customer(null);
                $price = $story->stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 1500, 'product_data' => ['name' => 'stripe-fake contract test']])->id;
                $id = $story->tell('created', fn () => $sessions->create([
                    'mode' => 'payment', 'customer' => $customer, 'line_items' => [['price' => $price, 'quantity' => 3], self::MUGS], 'client_reference_id' => 'order-7', 'metadata' => ['order' => '7'],
                    'payment_intent_data' => ['description' => 'Order 7', 'metadata' => ['a' => 'b'], 'capture_method' => 'manual', 'setup_future_usage' => 'off_session'],
                    'cancel_url' => 'https://shop.test/basket', 'locale' => 'en', 'submit_type' => 'book', 'billing_address_collection' => 'auto', 'allow_promotion_codes' => true, 'expires_at' => time() + 7200,
                ] + self::THANKS))->id;
                $story->completes($id);
                $story->tell('paid', fn () => $sessions->retrieve($id, ['expand' => ['payment_intent']]));
                $story->tell('of the customer', fn () => $sessions->all(['customer' => $customer]));
                $story->tell('customer', fn () => $story->stripe->customers->retrieve($customer));
                $story->tell('cards', fn () => count($story->stripe->customers->allPaymentMethods($customer)->data));
            },
            'checkout for a new customer' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $id = $story->tell('created', fn () => $sessions->create(['mode' => 'payment', 'line_items' => [self::MUGS], 'customer_creation' => 'always', 'customer_email' => 'sam@example.com'] + self::THANKS))->id;
                $story->completes($id);
                $customer = $story->tell('paid', fn () => $sessions->retrieve($id, ['expand' => ['customer', 'payment_intent']]))->customer->id;
                $story->follow($customer);
            },
            'checkout with a discount' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $id = $story->tell('created', fn () => $sessions->create(['mode' => 'payment', 'line_items' => [self::MUGS], 'customer' => $story->customer(null), 'discounts' => [['coupon' => $story->coupon(['percent_off' => 25])]]] + self::THANKS))->id;
                $story->tell('in parts', fn () => $sessions->retrieve($id, ['expand' => ['total_details.breakdown', 'line_items.data.discounts']]));
                $story->completes($id);
                $story->tell('paid', fn () => $sessions->retrieve($id, ['expand' => ['payment_intent']]));
            },
            'checkout with everything off' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $id = $story->tell('created', fn () => $sessions->create(['mode' => 'payment', 'line_items' => [self::MUGS], 'customer' => $story->customer(null), 'discounts' => [['coupon' => $story->coupon(['percent_off' => 100])]]] + self::THANKS))->id;
                $story->completes($id, null);
                $story->tell('paid', fn () => $sessions->retrieve($id));
            },
            'checkout with tax' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $id = $story->tell('created', fn () => $sessions->create(['mode' => 'payment', 'line_items' => [['tax_rates' => [$story->taxRate()]] + self::MUGS, ['tax_rates' => [$story->taxRate(['inclusive' => true])]] + self::MUGS], 'customer' => $story->customer(null)] + self::THANKS))->id;
                $story->tell('in parts', fn () => $sessions->retrieve($id, ['expand' => ['total_details.breakdown', 'line_items.data.taxes']]));
            },
            'checkout with shipping' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $id = $story->tell('created', fn () => $sessions->create(['mode' => 'payment', 'line_items' => [self::MUGS], 'customer' => $story->customer(null), 'shipping_options' => [['shipping_rate_data' => ['display_name' => 'Post', 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => 350, 'currency' => 'gbp']]]]] + self::THANKS))->id;
                $story->completes($id);
                $story->tell('paid', fn () => $sessions->retrieve($id, ['expand' => ['payment_intent', 'shipping_cost.shipping_rate']]));
            },
            'checkout with an invoice' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $id = $story->tell('created', fn () => $sessions->create(['mode' => 'payment', 'line_items' => [self::MUGS], 'customer' => $story->customer(null), 'invoice_creation' => ['enabled' => true, 'invoice_data' => ['description' => 'Thanks', 'metadata' => ['a' => 'b']]]] + self::THANKS))->id;
                $story->completes($id);
                $story->tell('paid', fn () => $story->soon(fn () => $sessions->retrieve($id, ['expand' => ['invoice', 'payment_intent']]), fn ($session): bool => $session->invoice !== null));
            },
            'checkout with a card that is declined' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $id = $sessions->create(['mode' => 'payment', 'line_items' => [self::MUGS], 'customer' => $story->customer(null)] + self::THANKS)->id;
                $story->completes($id, 'visa_chargeDeclined');
                $story->tell('declined', fn () => $sessions->retrieve($id));
                $story->completes($id);
                $story->tell('paid', fn () => $sessions->retrieve($id, ['expand' => ['payment_intent']]));
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function others(): array
    {
        $subscribe = fn (Closure $params, ?string $card = 'visa'): Closure => function (Story $story) use ($params, $card): void {
            $sessions = $story->stripe->checkout->sessions;
            $id = $story->tell('created', fn () => $sessions->create(['mode' => 'subscription', 'line_items' => [['price' => SubscriptionScenarios::price($story->stripe), 'quantity' => 1]]] + $params($story) + self::THANKS))->id;
            $story->tell('lines', fn () => $sessions->allLineItems($id));
            $story->completes($id, $card);
            if (str_contains($card ?? '', 'Declined')) {
                $story->tell('declined', fn () => $sessions->retrieve($id, ['expand' => ['subscription', 'invoice', 'customer']]));
                $story->completes($id);
            }
            $paid = $story->tell('paid', fn () => $story->soon(fn () => $sessions->retrieve($id, ['expand' => ['subscription', 'invoice', 'customer']]), fn ($session): bool => $session->status === 'complete'));
            if ($paid?->customer !== null) {
                $story->follow($paid->customer->id);
            }
        };

        return [
            'checkout for a subscription' => $subscribe(fn (Story $story): array => ['customer_email' => 'sam@example.com']),
            'checkout for a subscription of a customer' => $subscribe(fn (Story $story): array => ['customer' => $story->customer(null), 'subscription_data' => ['metadata' => ['a' => 'b'], 'description' => 'Plan']]),
            'checkout for a trial' => $subscribe(fn (Story $story): array => ['customer' => $story->customer(null), 'subscription_data' => ['trial_period_days' => 14]]),
            'checkout for a trial without a card' => $subscribe(fn (Story $story): array => ['customer' => $story->customer(null), 'payment_method_collection' => 'if_required', 'subscription_data' => ['trial_period_days' => 14, 'trial_settings' => ['end_behavior' => ['missing_payment_method' => 'cancel']]]], null),
            'checkout for a subscription with a card that is declined' => $subscribe(fn (Story $story): array => ['customer' => $story->customer(null)], 'visa_chargeDeclined'),
            'checkout for a subscription with a discount' => $subscribe(fn (Story $story): array => ['customer' => $story->customer(null), 'discounts' => [['coupon' => $story->coupon(['percent_off' => 25, 'duration' => 'once'])]]]),
            'checkout to save a card' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $customer = $story->customer(null);
                $id = $story->tell('created', fn () => $sessions->create(['mode' => 'setup', 'customer' => $customer, 'currency' => 'gbp', 'setup_intent_data' => ['metadata' => ['a' => 'b'], 'description' => 'Card']] + self::THANKS))->id;
                $story->completes($id);
                $story->tell('saved', fn () => $sessions->retrieve($id, ['expand' => ['setup_intent']]));
                $story->tell('cards', fn () => count($story->stripe->customers->allPaymentMethods($customer)->data));
            },
            'checkout for a plan with a fee' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $plan = SubscriptionScenarios::price($story->stripe);
                $id = $story->tell('created', fn () => $sessions->create(['mode' => 'subscription', 'customer' => $story->customer(null), 'line_items' => [['price' => $plan, 'quantity' => 1], self::MUGS]] + self::THANKS))->id;
                $story->completes($id);
                $story->tell('paid', fn () => $sessions->retrieve($id, ['expand' => ['subscription.latest_invoice']]));
            },
            'subscribe with a fee' => function (Story $story): void {
                $stripe = $story->stripe;
                $fee = $stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 500, 'product_data' => ['name' => 'stripe-fake contract test']])->id;
                $story->tell('created', fn () => $stripe->subscriptions->create(['customer' => $story->customer(), 'items' => [['price' => SubscriptionScenarios::price($stripe)]], 'add_invoice_items' => [['price' => $fee, 'quantity' => 2]], 'expand' => ['latest_invoice']]));
            },
            'checkout to save a card without a customer' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $id = $story->tell('created', fn () => $sessions->create(['mode' => 'setup'] + (Version::isBefore('2026-09-30.endive') ? ['payment_method_types' => ['card']] : ['currency' => 'gbp']) + self::THANKS))->id;
                $story->completes($id);
                $story->tell('saved', fn () => $sessions->retrieve($id, ['expand' => ['setup_intent']]));
            },
            'checkout with many settings' => function (Story $story): void {
                $settings = [
                    'quantity' => ['line_items' => [self::MUGS + ['adjustable_quantity' => ['enabled' => true, 'maximum' => 5]]], 'expand' => ['line_items']],
                    'phone' => ['phone_number_collection' => ['enabled' => true]],
                    'tax id' => ['tax_id_collection' => ['enabled' => true]],
                    'address' => ['shipping_address_collection' => ['allowed_countries' => ['GB', 'FR']]],
                    'words' => ['custom_text' => ['submit' => ['message' => 'Thanks']]],
                    'recovery' => ['after_expiration' => ['recovery' => ['enabled' => true]]],
                    'no tax' => ['automatic_tax' => ['enabled' => false]],
                    'fields' => ['custom_fields' => [
                        ['key' => 'size', 'label' => ['type' => 'custom', 'custom' => 'Size'], 'type' => 'dropdown', 'dropdown' => ['options' => [['label' => 'Small', 'value' => 's'], ['label' => 'Large', 'value' => 'l']]]],
                        ['key' => 'note', 'label' => ['type' => 'custom', 'custom' => 'Note'], 'type' => 'text', 'optional' => true],
                        ['key' => 'age', 'label' => ['type' => 'custom', 'custom' => 'Age'], 'type' => 'numeric'],
                    ]],
                    'plan' => ['mode' => 'subscription', 'line_items' => [['price' => SubscriptionScenarios::price($story->stripe), 'quantity' => 1, 'adjustable_quantity' => ['enabled' => true]]], 'subscription_data' => ['description' => 'x'], 'expand' => ['line_items']],
                ];
                foreach ($settings as $name => $params) {
                    $story->tell($name, fn () => $story->stripe->checkout->sessions->create($params + ['mode' => 'payment', 'line_items' => [self::MUGS]] + self::THANKS));
                }
            },
            'checkout with a payment method' => function (Story $story): void {
                $story->tell('created', fn () => $story->stripe->checkout->sessions->create(['mode' => 'payment', 'line_items' => [self::MUGS], 'payment_method_types' => ['card']] + self::THANKS));
            },
            'checkout inside a page' => function (Story $story): void {
                $isOlder = Version::isBefore('2026-03-25.dahlia');
                $story->tell('created', fn () => $story->stripe->checkout->sessions->create(['mode' => 'payment', 'line_items' => [self::MUGS], 'ui_mode' => $isOlder ? 'embedded' : 'embedded_page', 'return_url' => 'https://shop.test/back']));
            },
            'expire a checkout' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $id = $sessions->create(['mode' => 'payment', 'line_items' => [self::MUGS], 'customer' => $story->customer(null), 'metadata' => ['a' => 'b']] + self::THANKS)->id;
                if (! Version::isBefore('2024-06-20')) { // The first releases with this API version have no method for it yet.
                    $story->tell('changed', fn () => $story->stripe->request('post', "/v1/checkout/sessions/{$id}", ['metadata' => ['c' => 'd']], []));
                }
                $story->tell('expired', fn () => $sessions->expire($id));
                $story->tell('again', fn () => $sessions->expire($id));
                $story->tell('unknown', fn () => $sessions->retrieve('cs_test_doesNotExist'));
                $story->tell('unknown to expire', fn () => $sessions->expire('cs_test_doesNotExist'));
                if (! Version::isBefore('2023-10-16')) {
                    $story->tell('not complete', fn () => $sessions->all(['customer' => $sessions->retrieve($id)->customer, 'status' => 'complete']));
                }
            },
        ];
    }

    /** @return array<string, Closure(Story): void> A subscription that is billed on another day than the one on which the customer pays. */
    private static function dated(): array
    {
        $subscribe = fn (Closure $params, ?int $later = null, string $card = 'visa'): Closure => function (Story $story) use ($params, $later, $card): void {
            $sessions = $story->stripe->checkout->sessions;
            $given = $params($story) + ['line_items' => [['price' => SubscriptionScenarios::price($story->stripe, ['unit_amount' => 3000]), 'quantity' => 2]]];
            $given['subscription_data'] = array_filter($given['subscription_data'] + ['billing_cycle_anchor' => time() + 10 * 86400], fn (mixed $value): bool => $value !== null);
            $id = $story->tell('created', fn () => $sessions->create(['mode' => 'subscription', 'customer' => $story->customer(null)] + $given + self::THANKS))->id;
            $story->tell('lines', fn () => $sessions->allLineItems($id));
            $story->completes($id, $card, later: $later);
            if ($card !== 'visa') {
                $story->completes($id);
            }
            $paid = $story->tell('paid', fn () => $story->soon(fn () => $sessions->retrieve($id, ['expand' => ['subscription', 'invoice']]), fn ($session): bool => $session->status === 'complete'));
            $story->tell('next', fn () => $story->stripe->subscriptions->retrieve($paid->subscription->id, ['expand' => ['latest_invoice']]));
        };
        $free = ['proration_behavior' => 'none'];

        return [
            'checkout with a billing date' => $subscribe(fn (): array => ['subscription_data' => []]),
            'checkout with a billing date after a decline' => $subscribe(fn (): array => ['subscription_data' => []], card: 'visa_chargeDeclined'),
            'checkout with a billing date, a coupon and a tax' => $subscribe(fn (Story $story): array => ['subscription_data' => ['proration_behavior' => 'create_prorations', 'default_tax_rates' => [$story->taxRate()]], 'discounts' => [['coupon' => $story->coupon(['percent_off' => 33.3, 'duration' => 'once'])]]]),
            'checkout with a billing date and a fee' => $subscribe(fn (Story $story): array => ['subscription_data' => [], 'line_items' => [['price' => SubscriptionScenarios::price($story->stripe, ['unit_amount' => 3000]), 'quantity' => 1], self::MUGS]]),
            'checkout that is free until the billing date' => $subscribe(fn (): array => ['subscription_data' => $free, 'payment_method_collection' => 'if_required'], 6000),
            'checkout that is free until the billing date, with a coupon' => $subscribe(fn (Story $story): array => ['subscription_data' => $free, 'discounts' => [['coupon' => $story->coupon(['amount_off' => 500, 'currency' => 'gbp', 'duration' => 'once'])]]], 5500),
            ...(Version::isBefore('2023-10-16') ? [] : ['checkout with an issuer' => $subscribe(fn (): array => ['subscription_data' => ['billing_cycle_anchor' => null, 'invoice_settings' => ['issuer' => ['type' => 'self']]]])]),
            ...(Version::isBefore('2025-06-30.basil') ? [] : ['checkout with a billing date in the other mode' => $subscribe(fn (Story $story): array => ['subscription_data' => ['billing_mode' => ['type' => Version::isBefore('2025-09-30.clover') ? 'flexible' : 'classic']], 'discounts' => [['coupon' => $story->coupon(['percent_off' => 33.3])]]])]),
            ...(Version::isBefore('2026-06-24.dahlia') ? [] : ['checkout with a day of the month' => $subscribe(fn (): array => ['subscription_data' => ['billing_cycle_anchor' => null, 'billing_cycle_anchor_config' => ['day_of_month' => 15, 'hour' => 12, 'minute' => 0, 'second' => 0]]])]),
            'mistakes with a trial in checkout' => function (Story $story): void {
                $price = SubscriptionScenarios::price($story->stripe);
                $create = fn (array $data, array $more = []): Closure => fn () => $story->stripe->checkout->sessions->create($more + ['mode' => 'subscription', 'line_items' => [['price' => $price, 'quantity' => 1]], 'subscription_data' => $data] + self::THANKS);
                $story->tell('in the past', $create(['trial_end' => time() - 86400]));
                $story->tell('a day', $create(['trial_end' => time() + 86400]));
                $story->tell('almost two days', $create(['trial_end' => time() + 2 * 86400 - 60]));
                $story->tell('two days', fn (): string => $create(['trial_end' => time() + 2 * 86400 + 5])()->object);
                $story->tell('too long', $create(['trial_end' => time() + 731 * 86400]));
                $story->tell('no days', $create(['trial_period_days' => 0]));
                $story->tell('one day', fn (): string => $create(['trial_period_days' => 1])()->object);
                $story->tell('too many days', $create(['trial_period_days' => 731]));
                $story->tell('both', $create(['trial_period_days' => 3, 'trial_end' => time() + 5 * 86400]));
                $clock = ['customer' => $story->customer(null, hasClock: true)];
                $story->tell('a day with a test clock', $create(['trial_end' => time() + 86400], $clock));
            },
            'mistakes with a billing date in checkout' => function (Story $story): void {
                $price = SubscriptionScenarios::price($story->stripe);
                $create = fn (array $data, array $more = []): Closure => fn () => $story->stripe->checkout->sessions->create($more + ['mode' => 'subscription', 'line_items' => [['price' => $price, 'quantity' => 1]], 'subscription_data' => $data] + self::THANKS);
                $date = ['billing_cycle_anchor' => time() + 10 * 86400];
                $story->tell('in the past', $create(['billing_cycle_anchor' => time() - 3600]));
                $story->tell('too late', $create(['billing_cycle_anchor' => time() + 40 * 86400]));
                $story->tell('with a trial', $create($date + ['trial_period_days' => 5]));
                $story->tell('with the end of a trial', $create($date + ['trial_end' => time() + 5 * 86400]));
                $story->tell('proration without a date', $create(['proration_behavior' => 'none']));
                $story->tell('free with a fee', $create($date + ['proration_behavior' => 'none'], ['line_items' => [['price' => $price, 'quantity' => 1], self::MUGS]]));
                $story->tell('with an amount off', $create($date, ['discounts' => [['coupon' => $story->coupon(['amount_off' => 500, 'currency' => 'gbp'])]]]));
                $story->tell('another proration', $create($date + ['proration_behavior' => 'always_invoice']));
                if (! Version::isBefore('2023-10-16')) {
                    $story->tell('no account of the issuer', $create(['invoice_settings' => ['issuer' => ['type' => 'account']]]));
                    $story->tell('an unknown issuer', $create(['invoice_settings' => ['issuer' => ['type' => 'account', 'account' => 'acct_1NoSuchAccount000']]]));
                }
                if (! Version::isBefore('2026-06-24.dahlia')) {
                    $story->tell('two dates', $create($date + ['billing_cycle_anchor_config' => ['day_of_month' => 15]]));
                    $story->tell('no such day', $create(['billing_cycle_anchor_config' => ['day_of_month' => 40]]));
                    $story->tell('a day with a trial', $create(['billing_cycle_anchor_config' => ['day_of_month' => 15], 'trial_period_days' => 5]));
                }
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function mistakes(): array
    {
        return ['mistakes in checkout' => function (Story $story): void {
            $create = fn (array $params) => fn () => $story->stripe->checkout->sessions->create($params);
            $plan = SubscriptionScenarios::price($story->stripe);
            $payment = ['mode' => 'payment', 'line_items' => [self::MUGS]] + self::THANKS;
            $story->tell('no mode', $create(['line_items' => [self::MUGS]] + self::THANKS));
            $story->tell('no lines', $create(['mode' => 'payment'] + self::THANKS));
            $story->tell('no page', $create(['mode' => 'payment', 'line_items' => [self::MUGS]]));
            $story->tell('a plan', $create(['line_items' => [['price' => $plan, 'quantity' => 1]]] + $payment));
            $story->tell('no plan', $create(['mode' => 'subscription'] + $payment));
            $story->tell('unknown price', $create(['line_items' => [['price' => 'price_doesNotExist', 'quantity' => 1]]] + $payment));
            $story->tell('no quantity', $create(['line_items' => [array_diff_key(self::MUGS, ['quantity' => 1])]] + $payment));
            $story->tell('unknown customer', $create(['customer' => 'cus_doesNotExist'] + $payment));
            $story->tell('customer and address', $create(['customer' => $story->customer(null), 'customer_email' => 'a@example.com'] + $payment));
            $story->tell('unknown coupon', $create(['discounts' => [['coupon' => 'doesNotExist']]] + $payment));
            $story->tell('discount and codes', $create(['discounts' => [['coupon' => $story->coupon(['percent_off' => 25])]], 'allow_promotion_codes' => true] + $payment));
            $story->tell('soon', $create(['expires_at' => time() + 60] + $payment));
            $story->tell('late', $create(['expires_at' => time() + 90000] + $payment));
            $story->tell('subscription data', $create(['subscription_data' => ['description' => 'x']] + $payment));
            $story->tell('payment data', $create(['mode' => 'subscription', 'line_items' => [['price' => $plan, 'quantity' => 1]], 'payment_intent_data' => ['description' => 'x']] + $payment));
            $story->tell('lines for a card', $create(['mode' => 'setup'] + $payment));
            $story->tell('too little', $create(['line_items' => [['price_data' => ['unit_amount' => 10] + self::MUGS['price_data'], 'quantity' => 1]]] + $payment));
            $story->tell('nothing', $create(['line_items' => [['price_data' => ['unit_amount' => 0] + self::MUGS['price_data'], 'quantity' => 1]]] + $payment));
        }];
    }

    /** @return array<string, Closure(Story): void> */
    private static function links(): array
    {
        return [
            'payment links' => function (Story $story): void {
                $stripe = $story->stripe;
                $price = $stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 1500, 'product_data' => ['name' => 'stripe-fake contract test']])->id;
                $id = $story->tell('created', fn () => $stripe->paymentLinks->create(['line_items' => [['price' => $price, 'quantity' => 2]], 'metadata' => ['a' => 'b']]))->id;
                $story->tell('found', fn () => $stripe->paymentLinks->retrieve($id));
                $story->tell('lines', fn () => $stripe->paymentLinks->allLineItems($id));
                $story->tell('with lines', fn () => $stripe->paymentLinks->retrieve($id, ['expand' => ['line_items']]));
                $story->tell('changed', fn () => $stripe->paymentLinks->update($id, ['active' => false, 'metadata' => ['c' => 'd'], 'after_completion' => ['type' => 'redirect', 'redirect' => ['url' => 'https://shop.test']], 'allow_promotion_codes' => true]));
                $story->tell('last one that is not active', fn () => $stripe->paymentLinks->all(['active' => false, 'limit' => 1])->data[0]);
                $plan = $story->tell('for a plan', fn () => $stripe->paymentLinks->create(['line_items' => [['price' => SubscriptionScenarios::price($stripe), 'quantity' => 1]], 'subscription_data' => ['trial_period_days' => 7]]));
                $story->remove(fn () => $stripe->paymentLinks->update($plan->id, ['active' => false]));
                $story->tell('unknown', fn () => $stripe->paymentLinks->retrieve('plink_doesNotExist'));
                $story->tell('unknown price', fn () => $stripe->paymentLinks->create(['line_items' => [['price' => 'price_doesNotExist', 'quantity' => 1]]]));
                $story->tell('without lines', fn () => $stripe->paymentLinks->create([]));
            },
            'payment link that is partly filled in' => function (Story $story): void {
                $of = $story->stripe->paymentLinks;
                $price = $story->stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 1500, 'product_data' => ['name' => 'stripe-fake contract test']])->id;
                $rate = fn (string $currency): string => $story->stripe->shippingRates->create(['display_name' => 'Post', 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => 350, 'currency' => $currency]])->id;
                $make = function (array $params) use ($of, $price, $story): PaymentLink {
                    $link = $of->create($params + ['line_items' => [['price' => $price, 'quantity' => 1]]]);
                    $story->remove(fn () => $of->update($link->id, ['active' => false]));

                    return $link;
                };
                $field = ['key' => 'size', 'label' => ['type' => 'custom', 'custom' => 'Size'], 'type' => 'text'];
                $invoice = fn (?array $data, bool $isOn = true): array => ['invoice_creation' => ['enabled' => $isOn] + ($data === null ? [] : ['invoice_data' => $data])];
                $story->tell('made with fields', fn () => $make(['custom_fields' => [$field, ['key' => 'age', 'type' => 'numeric', 'numeric' => ['minimum_length' => 2]] + $field]]));
                $story->tell('made with an invoice', fn () => $make($invoice(['footer' => 'Thanks'])));
                $story->tell('made with terms', fn () => $make(['consent_collection' => ['terms_of_service' => 'none']]));
                $story->tell('made for a payment with a trial', fn () => $make(['subscription_data' => ['trial_period_days' => 5]]));
                $id = $make([])->id;
                foreach ([
                    'fields' => ['custom_fields' => [$field, ['key' => 'age', 'type' => 'numeric', 'optional' => true] + $field]],
                    'a list to choose from' => ['custom_fields' => [['type' => 'dropdown', 'dropdown' => ['options' => [['label' => 'Large', 'value' => 'l']]]] + $field]],
                    'no fields' => ['custom_fields' => ''],
                    'invoice' => $invoice(null),
                    'invoice with a footer' => $invoice(['footer' => 'Thanks', 'metadata' => ['a' => 'b'], 'rendering_options' => ['amount_tax_display' => 'exclude_tax']]),
                    'invoice with a description too' => $invoice(['description' => 'Mugs', 'metadata' => ['c' => 'd']]),
                    'no invoice' => $invoice(null, false),
                    'metadata of the payment' => ['payment_intent_data' => ['metadata' => ['a' => 'b']]],
                    'other metadata of the payment' => ['payment_intent_data' => ['metadata' => ['c' => 'd']]],
                    'text' => ['custom_text' => ['submit' => ['message' => 'Hello']]],
                    'after' => ['after_completion' => ['type' => 'hosted_confirmation']],
                    'subscription data' => ['subscription_data' => ['description' => 'Tea']],
                    ...(Version::isBefore('2026-08-26.dahlia') ? [] : [ // The specification has no such update before.
                        'shipping' => ['shipping_options' => [['shipping_rate' => $rate('gbp')]]],
                        'shipping in euros' => ['shipping_options' => [['shipping_rate' => $rate('eur')]]],
                        'unknown shipping' => ['shipping_options' => [['shipping_rate' => 'shr_doesNotExist']]],
                        'no shipping' => ['shipping_options' => ''],
                        'terms' => ['consent_collection' => ['payment_method_reuse_agreement' => ['position' => 'auto']]],
                    ]),
                    ...(Version::isBefore('2024-06-20') ? [] : [
                        'tax ID' => ['tax_id_collection' => ['enabled' => true]],
                        'no tax ID' => ['tax_id_collection' => ['enabled' => false]],
                    ]),
                    ...(Version::isBefore('2023-10-16') ? [] : [
                        'description of the payment' => ['payment_intent_data' => ['description' => 'Mugs']],
                        'another text' => ['custom_text' => ['after_submit' => ['message' => 'Bye']]],
                        'a limit' => ['restrictions' => ['completed_sessions' => ['limit' => 5]]],
                        'a higher limit' => ['restrictions' => ['completed_sessions' => ['limit' => 7]]],
                        'a limit of nothing' => ['restrictions' => ['completed_sessions' => ['limit' => 0]]],
                        'no limit' => ['restrictions' => ''],
                    ]),
                    ...(Version::isBefore('2025-10-29.clover') ? [] : [
                        'name of a business' => ['name_collection' => ['business' => ['enabled' => true]]],
                        'name of a person too' => ['name_collection' => ['individual' => ['enabled' => true, 'optional' => true]]],
                        'the same again' => ['name_collection' => ['individual' => ['enabled' => true]]],
                        'without the person' => ['name_collection' => ['individual' => ['enabled' => false]]],
                        'optional but off' => ['name_collection' => ['business' => ['enabled' => false, 'optional' => true]]],
                        'no names' => ['name_collection' => ''],
                    ]),
                ] as $step => $change) {
                    $story->tell($step, fn () => $of->update($id, $change));
                }
            },
            'payment link for a plan that is partly filled in' => function (Story $story): void {
                $of = $story->stripe->paymentLinks;
                $make = function (array $data) use ($of, $story): PaymentLink {
                    $link = $of->create(['line_items' => [['price' => SubscriptionScenarios::price($story->stripe), 'quantity' => 1]]] + ($data === [] ? [] : ['subscription_data' => $data]));
                    $story->remove(fn () => $of->update($link->id, ['active' => false]));

                    return $link;
                };
                $story->tell('made with metadata', fn () => $make(['metadata' => ['a' => 'b']]));
                $id = $story->tell('made', fn () => $make([]))->id;
                foreach ([
                    'metadata' => ['metadata' => ['a' => 'b']],
                    'other metadata' => ['metadata' => ['c' => 'd']],
                    ...(Version::isBefore('2025-02-24.acacia') ? [] : [
                        'trial' => ['trial_period_days' => 5],
                        'no trial' => ['trial_period_days' => ''],
                        'trial of no days' => ['trial_period_days' => 0],
                    ]),
                    ...(Version::isBefore('2023-10-16') ? [] : [
                        'end of a trial' => ['trial_settings' => ['end_behavior' => ['missing_payment_method' => 'cancel']]],
                        ...(Version::isBefore('2026-10-28.endive') ? [] : ['footer' => ['invoice_settings' => ['footer' => 'Thanks']]]),
                        'issuer' => ['invoice_settings' => ['issuer' => ['type' => 'self']]],
                    ]),
                ] as $step => $data) {
                    $story->tell($step, fn () => $of->update($id, ['subscription_data' => $data]));
                }
            },
            'checkout session that is partly filled in' => function (Story $story): void {
                $create = fn (array $params): Session => $story->stripe->checkout->sessions->create($params + ['mode' => 'payment', 'line_items' => [self::MUGS], 'success_url' => 'https://example.com']);
                $story->tell('terms', fn () => $create(['consent_collection' => ['terms_of_service' => 'none']]));
                $story->tell('no tax ID', fn () => $create(['tax_id_collection' => ['enabled' => false]]));
                if (Version::isBefore('2025-09-30.clover')) {
                    return;
                }
                foreach (['business' => ['business' => ['enabled' => true]], 'person' => ['individual' => ['enabled' => false]], 'both' => ['business' => ['enabled' => true], 'individual' => ['enabled' => true, 'optional' => true]], 'optional but off' => ['business' => ['enabled' => false, 'optional' => true]]] as $step => $names) {
                    $story->tell("name of {$step}", fn () => $create(['name_collection' => $names]));
                }
                $icon = ['type' => 'url', 'url' => 'https://example.com/icon.png'];
                foreach ([
                    'nothing' => null, 'background' => ['background_color' => '#112233'], 'border' => ['border_style' => 'pill'], 'button' => ['button_color' => '#ABCDEF'], 'name' => ['display_name' => 'Shop'],
                    'font' => ['font_family' => 'roboto'], 'icon' => ['icon' => $icon], 'logo' => ['logo' => $icon], 'color that is none' => ['background_color' => 'red'], 'no color' => ['button_color' => ''], 'no border' => ['border_style' => ''],
                ] as $step => $branding) {
                    $story->tell("look: {$step}", function () use ($branding, $create): array {
                        $shown = $create($branding === null ? [] : ['branding_settings' => $branding])->branding_settings->toArray();

                        return ['look' => isset($branding['display_name']) ? $shown : array_diff_key($shown, ['display_name' => 1])]; // Else it is the name of the account.
                    });
                }
            },
            'shipping rates' => function (Story $story): void {
                $rates = $story->stripe->shippingRates;
                $id = $story->tell('created', fn () => $rates->create(['display_name' => 'Post', 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => 350, 'currency' => 'gbp'], 'delivery_estimate' => ['minimum' => ['unit' => 'day', 'value' => 2], 'maximum' => ['unit' => 'day', 'value' => 4]], 'metadata' => ['a' => 'b']]))->id;
                $story->tell('found', fn () => $rates->retrieve($id));
                $story->tell('changed', fn () => $rates->update($id, ['active' => false, 'metadata' => ['c' => 'd']]));
                $story->tell('last one that is not active', fn () => $rates->all(['active' => false, 'currency' => 'gbp', 'limit' => 1])->data[0]);
                $story->tell('without an amount', fn () => $rates->create(['display_name' => 'Post', 'type' => 'fixed_amount']));
                $story->tell('without a name', fn () => $rates->create(['type' => 'fixed_amount', 'fixed_amount' => ['amount' => 350, 'currency' => 'gbp']]));
                $story->tell('unknown', fn () => $rates->retrieve('shr_doesNotExist'));
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function portal(): array
    {
        return ['customer portal' => function (Story $story): void {
            $portal = $story->stripe->billingPortal;
            $customer = $story->customer(null);
            if ($portal->configurations->all(['is_default' => true])->data === []) {
                $portal->configurations->create(['features' => ['invoice_history' => ['enabled' => true]], 'business_profile' => ['headline' => 'Hello']]); // The first one becomes the default for good.
            }
            $id = $story->tell('settings', fn () => $portal->configurations->create(['features' => ['invoice_history' => ['enabled' => true], 'customer_update' => ['enabled' => true, 'allowed_updates' => ['email']], 'subscription_cancel' => ['enabled' => true]], 'business_profile' => ['headline' => 'Hello'], 'metadata' => ['a' => 'b']]))->id;
            $story->remove(fn () => $portal->configurations->update($id, ['active' => false]));
            $story->tell('found', fn () => $portal->configurations->retrieve($id));
            $story->tell('changed', fn () => $portal->configurations->update($id, ['metadata' => ['c' => 'd'], 'features' => ['payment_method_update' => ['enabled' => true]]]));
            $story->tell('visit', fn () => $portal->sessions->create(['customer' => $customer, 'return_url' => 'https://shop.test/account', 'configuration' => $id]));
            $story->tell('for a card', fn () => $portal->sessions->create(['customer' => $customer, 'configuration' => $id, 'flow_data' => ['type' => 'payment_method_update']]));
            $story->tell('unknown customer', fn () => $portal->sessions->create(['customer' => 'cus_doesNotExist', 'configuration' => $id]));
            $story->tell('unknown settings', fn () => $portal->sessions->create(['customer' => $customer, 'configuration' => 'bpc_doesNotExist']));
            if (! Version::isBefore('2025-12-15.clover')) {
                $story->tell('without a customer', fn () => $portal->sessions->create(['configuration' => $id]));
            }
            $story->tell('unknown', fn () => $portal->configurations->retrieve('bpc_doesNotExist'));
            $story->tell('not active', fn () => $portal->configurations->update($id, ['active' => false]));
        }];
    }
}
