<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Subscription;

/** Stories about coupons and promotion codes, and about what they take off. */
final class DiscountStories
{
    private const WORK = ['amount' => 1000, 'currency' => 'gbp', 'description' => 'Work'];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [...self::coupons(), ...self::codes(), ...self::subscriptions(), ...self::invoices(), ...self::customers()];
    }

    /** @return array<string, Closure(Story): void> */
    private static function coupons(): array
    {
        $refused = [];
        foreach ([
            'without a discount' => ['duration' => 'once'],
            'with two discounts' => ['duration' => 'once', 'percent_off' => 10, 'amount_off' => 100, 'currency' => 'gbp'],
            'of nothing' => ['percent_off' => 0],
            'of more than everything' => ['percent_off' => 101],
            'of a negative amount' => ['amount_off' => -1, 'currency' => 'gbp'],
            'of an amount in no currency' => ['amount_off' => 100],
            'without months' => ['percent_off' => 10, 'duration' => 'repeating'],
            'with months that it does not need' => ['percent_off' => 10, 'duration' => 'once', 'duration_in_months' => 2],
            'with zero months' => ['percent_off' => 10, 'duration' => 'repeating', 'duration_in_months' => 0],
            'with an unknown duration' => ['percent_off' => 10, 'duration' => 'always'],
            'to use before yesterday' => ['percent_off' => 10, 'redeem_by' => time() - 86400],
            'to use zero times' => ['percent_off' => 10, 'max_redemptions' => 0],
            'for an unknown product' => ['percent_off' => 10, 'applies_to' => ['products' => ['prod_doesNotExist']]],
            'with a long name' => ['percent_off' => 10, 'name' => str_repeat('a', 41)],
        ] as $name => $params) {
            $refused["coupon {$name}"] = fn (Story $story) => $story->tell('created', fn () => $story->stripe->coupons->create($params));
        }

        return $refused + [
            'coupons' => function (Story $story): void {
                $stripe = $story->stripe;
                $coupon = $story->tell('percent', fn () => $stripe->coupons->create(['percent_off' => 12.5, 'name' => 'Spring', 'metadata' => ['a' => 'b']]));
                $story->tell('found', fn () => $stripe->coupons->retrieve($coupon->id, ['expand' => ['applies_to', 'currency_options']]));
                $story->tell('changed', fn () => $stripe->coupons->update($coupon->id, ['name' => 'Summer', 'metadata' => ['c' => 'd']]));
                $story->tell('more off', fn () => $stripe->coupons->update($coupon->id, ['percent_off' => 20]));
                $story->tell('same ID', fn () => $stripe->coupons->create(['id' => $coupon->id, 'percent_off' => 5]));
                $story->tell('the last one', fn () => $stripe->coupons->all(['limit' => 1])->data[0]->name);
                $story->tell('deleted', fn () => $stripe->coupons->delete($coupon->id));
                $story->tell('after', fn () => $stripe->coupons->retrieve($coupon->id));
                $story->tell('deleted again', fn () => $stripe->coupons->delete($coupon->id));
                $id = 'own-'.bin2hex(random_bytes(6));
                $story->tell('own ID', fn () => $stripe->coupons->create(['id' => $id, 'amount_off' => 500, 'currency' => 'GBP', 'duration' => 'repeating', 'duration_in_months' => 3, 'max_redemptions' => 2, 'redeem_by' => time() + 86400])->id === $id);
                $story->tell('own', fn () => $stripe->coupons->retrieve($id, ['expand' => ['currency_options']]));
                $story->tell('own deleted', fn () => $stripe->coupons->delete($id)->deleted);
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function codes(): array
    {
        return [
            'promotion codes' => function (Story $story): void {
                $stripe = $story->stripe;
                $coupon = $story->coupon(['percent_off' => 25]);
                $code = 'FAKE'.strtoupper(bin2hex(random_bytes(6)));
                $first = $story->tell('created', fn () => $stripe->promotionCodes->create(self::of($coupon) + ['code' => $code, 'metadata' => ['a' => 'b'], 'max_redemptions' => 5]));
                $story->tell('same code', fn () => $stripe->promotionCodes->create(self::of($coupon) + ['code' => strtolower($code)]));
                $story->tell('without a code', fn () => $stripe->promotionCodes->create(self::of($coupon) + ['restrictions' => ['first_time_transaction' => true, 'minimum_amount' => 1000, 'minimum_amount_currency' => 'gbp']]));
                $story->tell('found', fn () => $stripe->promotionCodes->retrieve($first->id));
                $story->tell('by code', fn () => $stripe->promotionCodes->all(['code' => $code]));
                $story->tell('by code in small letters', fn () => $stripe->promotionCodes->all(['code' => strtolower($code)]));
                $story->tell('by coupon', fn () => $stripe->promotionCodes->all(['coupon' => $coupon]));
                $story->tell('stopped', fn () => $stripe->promotionCodes->update($first->id, ['active' => false, 'metadata' => ['c' => 'd']]));
                $story->tell('used again', fn () => $stripe->promotionCodes->create(self::of($coupon) + ['code' => $code]));
                $story->tell('started again', fn () => $stripe->promotionCodes->update($first->id, ['active' => true]));
                $story->tell('active ones', fn () => $stripe->promotionCodes->all(['coupon' => $coupon, 'active' => true]));
                $story->tell('of an unknown coupon', fn () => $stripe->promotionCodes->create(self::of('doesNotExist')));
                $story->tell('for an unknown customer', fn () => $stripe->promotionCodes->create(self::of($coupon) + ['customer' => 'cus_doesNotExist']));
                $story->tell('expired', fn () => $stripe->promotionCodes->create(self::of($coupon) + ['expires_at' => time() - 60]));
                $story->tell('with a space', fn () => $stripe->promotionCodes->create(self::of($coupon) + ['code' => 'A B']));
                $story->tell('minimum without a currency', fn () => $stripe->promotionCodes->create(self::of($coupon) + ['restrictions' => ['minimum_amount' => 1000]]));
                $story->tell('unknown', fn () => $stripe->promotionCodes->retrieve('promo_doesNotExist'));
            },
            'promotion codes that a customer cannot use' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $other = $stripe->customers->create(['name' => 'Kit'])->id;
                $coupon = $story->coupon(['percent_off' => 25]);
                $try = fn (string $step, array $params) => $story->tell($step, function () use ($stripe, $customer, $coupon, $params) {
                    $code = $stripe->promotionCodes->create(self::of($coupon) + $params);
                    if (isset($params['active'])) {
                        $stripe->promotionCodes->update($code->id, ['active' => false]);
                    }

                    return $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)]]] + self::with($code->id, 'promotion_code'))->status;
                });
                $try('of another customer', ['customer' => $other]);
                $try('stopped', ['active' => true]);
                $try('too small', ['restrictions' => ['minimum_amount' => 5000, 'minimum_amount_currency' => 'gbp']]);
                $try('once', ['max_redemptions' => 1]);
                $try('first time only', ['restrictions' => ['first_time_transaction' => true]]);
                $stripe->customers->delete($other);
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function subscriptions(): array
    {
        $stories = [];
        foreach ([
            '25% for ever' => ['percent_off' => 25],
            '25% once' => ['percent_off' => 25, 'duration' => 'once'],
            '33.3% for ever' => ['percent_off' => 33.3],
            '3.00 once' => ['amount_off' => 300, 'currency' => 'gbp', 'duration' => 'once'],
            'more than it costs' => ['amount_off' => 5000, 'currency' => 'gbp', 'duration' => 'once'],
            'everything for a month' => ['percent_off' => 100, 'duration' => 'repeating', 'duration_in_months' => 1],
        ] as $name => $params) {
            $stories["subscribe with {$name} off"] = function (Story $story) use ($params): void {
                $coupon = $story->coupon($params);
                $subscription = self::subscribe($story, self::with($coupon));
                self::discountsOf($story, 'at first', $subscription);
                $story->tell('coupon', fn () => $story->stripe->coupons->retrieve($coupon));
                $story->periodEnds($subscription->id, fn ($times) => $times->renews());
                PlanStories::look($story, 'renewed', $subscription->id);
                self::discountsOf($story, 'renewed', $subscription);
            };
        }

        return $stories + (Version::isBefore('2023-10-16') ? [] : [
            'subscribe with two discounts' => function (Story $story): void {
                $discounts = [['coupon' => $story->coupon(['percent_off' => 10])], ['coupon' => $story->coupon(['amount_off' => 100, 'currency' => 'gbp'])]];
                $subscription = self::subscribe($story, ['discounts' => $discounts]);
                self::discountsOf($story, 'at first', $subscription);
            },
            'subscribe with a discount on an item' => function (Story $story): void {
                $stripe = $story->stripe;
                $coupon = $story->coupon(['percent_off' => 50]);
                $story->customer(hasClock: true);
                $customer = $story->customer();
                $items = [['price' => SubscriptionScenarios::price($stripe), 'discounts' => [['coupon' => $coupon]]], ['price' => SubscriptionScenarios::price($stripe, ['unit_amount' => 400])]];
                $subscription = $story->tell('created', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => $items]));
                if ($subscription !== null) {
                    PlanStories::look($story, 'after', $subscription->id);
                }
            },
        ]) + [
            'subscribe with a promotion code' => function (Story $story): void {
                $code = $story->stripe->promotionCodes->create(self::of($story->coupon(['percent_off' => 25])))->id;
                $subscription = self::subscribe($story, self::with($code, 'promotion_code'));
                self::discountsOf($story, 'at first', $subscription);
                $story->tell('code', fn () => $story->stripe->promotionCodes->retrieve($code));
            },
            'start and stop a discount' => function (Story $story): void {
                $stripe = $story->stripe;
                $subscription = self::subscribe($story, []);
                $coupon = $story->coupon(['percent_off' => 25]);
                $story->tell('started', fn () => $stripe->subscriptions->update($subscription->id, self::with($coupon)));
                self::discountsOf($story, 'started', $subscription);
                $story->tell('same again', fn () => $stripe->subscriptions->update($subscription->id, ['metadata' => ['a' => 'b']]));
                $story->tell('another', fn () => $stripe->subscriptions->update($subscription->id, self::with($story->coupon(['percent_off' => 10]))));
                self::discountsOf($story, 'another', $subscription);
                $story->tell('removed', fn () => $stripe->subscriptions->deleteDiscount($subscription->id));
                $story->tell('removed again', fn () => $stripe->subscriptions->deleteDiscount($subscription->id));
                $story->tell('after', fn () => $stripe->subscriptions->retrieve($subscription->id));
                $stripe->subscriptions->update($subscription->id, self::with($coupon));
                $story->tell('emptied', fn () => $stripe->subscriptions->update($subscription->id, [Version::isBefore('2025-03-31.basil') ? 'coupon' : 'discounts' => '']));
            },
            'change the plan with a discount' => self::change(['percent_off' => 25]),
            'change the plan with an amount off' => self::change(['amount_off' => 300, 'currency' => 'gbp']),
            'change the plan after a discount' => self::change(['percent_off' => 25, 'duration' => 'once']),
            'subscribe with a coupon that cannot be used' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $price = SubscriptionScenarios::price($stripe);
                $used = $story->coupon(['percent_off' => 10, 'max_redemptions' => 1]);
                foreach (['unknown' => 'doesNotExist', 'first' => $used, 'used up' => $used, 'other currency' => $story->coupon(['amount_off' => 100, 'currency' => 'usd'])] as $step => $coupon) {
                    $story->tell($step, fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]]] + self::with($coupon))->status);
                }
                $story->tell('used coupon', fn () => $stripe->coupons->retrieve($used));
                $story->tell('unknown code', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]]] + self::with('promo_doesNotExist', 'promotion_code')));
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function invoices(): array
    {
        return [
            'invoice with a discount' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $coupon = $story->coupon(['percent_off' => 15]);
                $stripe->invoiceItems->create(['customer' => $customer] + self::WORK);
                $stripe->invoiceItems->create(['customer' => $customer, 'amount' => 333, 'discountable' => false] + self::WORK);
                $draft = $story->tell('draft', fn () => $stripe->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include', 'discounts' => [['coupon' => $coupon]]]));
                $story->tell('with the discount', fn () => $stripe->invoices->retrieve($draft->id, ['expand' => ['discounts']]));
                $story->tell('another', fn () => $stripe->invoices->update($draft->id, ['discounts' => [['coupon' => $story->coupon(['amount_off' => 50, 'currency' => 'gbp'])]]]));
                $story->tell('without', fn () => $stripe->invoices->update($draft->id, ['discounts' => '']));
                $story->tell('back', fn () => $stripe->invoices->update($draft->id, ['discounts' => [['coupon' => $coupon]]]));
                $story->tell('paid', fn () => $stripe->invoices->pay($draft->id));
                $story->tell('coupon', fn () => $stripe->coupons->retrieve($coupon));
            },
            'invoice item with a discount' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $item = $story->tell('item', fn () => $stripe->invoiceItems->create(['customer' => $customer, 'discounts' => [['coupon' => $story->coupon(['percent_off' => 50])]]] + self::WORK));
                $story->tell('expanded', fn () => $stripe->invoiceItems->retrieve($item->id, ['expand' => ['discounts']]));
                $stripe->invoiceItems->create(['customer' => $customer] + self::WORK);
                $story->tell('draft', fn () => $stripe->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include', 'discounts' => [['coupon' => $story->coupon(['amount_off' => 301, 'currency' => 'gbp'])]]]));
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function customers(): array
    {
        return [
            'discount of a customer' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $coupon = $story->coupon(['percent_off' => 25]);
                $story->tell('given', fn () => $stripe->customers->update($customer, ['coupon' => $coupon]));
                $story->tell('discount', fn () => $stripe->request('get', "/v1/customers/{$customer}/discount", [], null));
                $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)]]]);
                PlanStories::look($story, 'subscribed', $subscription->id);
                $story->tell('removed', fn () => $stripe->customers->deleteDiscount($customer));
                $story->tell('removed again', fn () => $stripe->customers->deleteDiscount($customer));
                $story->tell('after', fn () => $stripe->customers->retrieve($customer));
            },
            'preview with a discount' => function (Story $story): void {
                $stripe = $story->stripe;
                $subscription = self::subscribe($story, self::with($story->coupon(['percent_off' => 25])));
                $preview = fn (array $params) => Version::isBefore('2025-03-31.basil') ? $stripe->invoices->upcoming($params) : $stripe->invoices->createPreview($params);
                $story->tell('next', fn () => $preview(['subscription' => $subscription->id]));
                $other = $story->coupon(['amount_off' => 200, 'currency' => 'gbp']);
                $story->tell('with another', fn () => $preview(['subscription' => $subscription->id] + self::with($other)));
                $story->tell('without', fn () => $preview(['subscription' => $subscription->id, Version::isBefore('2025-03-31.basil') ? 'coupon' : 'discounts' => '']));
                $story->tell('other coupon', fn () => $stripe->coupons->retrieve($other));
            },
        ];
    }

    /**
     * @param  array<string, mixed>  $coupon
     * @return Closure(Story): void
     */
    private static function change(array $coupon): Closure
    {
        return function (Story $story) use ($coupon): void {
            $stripe = $story->stripe;
            $subscription = self::subscribe($story, self::with($story->coupon($coupon)));
            $dearer = SubscriptionScenarios::price($stripe, ['unit_amount' => 2000]);
            $story->tell('changed', fn () => $stripe->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'price' => $dearer]], 'proration_behavior' => 'always_invoice']));
            PlanStories::look($story, 'after', $subscription->id);
        };
    }

    /**
     * The older API version takes one discount for a subscription, and names it in another way.
     *
     * @return array<string, mixed>
     */
    public static function with(string $coupon, string $kind = 'coupon'): array
    {
        return Version::isBefore('2025-03-31.basil') ? [$kind => $coupon] : ['discounts' => [[$kind => $coupon]]];
    }

    /** @return array<string, mixed> */
    private static function of(string $coupon): array
    {
        return Version::isBefore('2025-09-30.clover') ? ['coupon' => $coupon] : ['promotion' => ['type' => 'coupon', 'coupon' => $coupon]];
    }

    /** @param  array<string, mixed>  $extra */
    private static function subscribe(Story $story, array $extra): Subscription
    {
        $customer = $story->customer(hasClock: true);
        $subscription = $story->tell('subscribed', fn () => $story->stripe->subscriptions->create($extra + ['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($story->stripe)]]]));
        PlanStories::look($story, 'first', $subscription->id);

        return $subscription;
    }

    private static function discountsOf(Story $story, string $step, Subscription $subscription): void
    {
        $story->tell("{$step}: discount", function () use ($story, $subscription) {
            $found = Version::isBefore('2025-03-31.basil') ? $story->stripe->subscriptions->retrieve($subscription->id)->discount : ($story->stripe->subscriptions->retrieve($subscription->id, ['expand' => ['discounts']])->discounts[0] ?? null);

            return $found ?? 'none';
        });
    }
}
