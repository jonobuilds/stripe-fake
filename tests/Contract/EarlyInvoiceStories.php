<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;

/** Stories about what a subscription bills beside its periods, and what its invoices say. */
final class EarlyInvoiceStories
{
    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [
            'what a subscription says about its invoices' => function (Story $story): void {
                if (Version::isBefore('2026-06-24.dahlia')) {
                    return;
                }
                $stripe = $story->stripe;
                $customer = $story->customer();
                $stripe->customers->update($customer, ['invoice_settings' => ['footer' => 'Of the customer', 'custom_fields' => [['name' => 'Buyer', 'value' => 'Sam']]]]);
                $price = self::price($story, 1000);
                $subscription = $story->tell('new', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'invoice_settings' => ['footer' => 'Thanks', 'description' => 'For you', 'custom_fields' => [['name' => 'Order', 'value' => '1']]]]));
                $story->tell('its invoice', fn () => $stripe->invoices->retrieve($subscription->latest_invoice));
                $story->tell('another footer', fn () => $stripe->subscriptions->update($subscription->id, ['invoice_settings' => ['footer' => 'Bye']]));
                $story->tell('five fields', fn () => $stripe->subscriptions->update($subscription->id, ['invoice_settings' => ['custom_fields' => array_fill(0, 5, ['name' => 'a', 'value' => 'b'])]]));
                $story->tell('preview', fn () => $stripe->invoices->createPreview(['subscription' => $subscription->id]));
                $story->tell('those of the customer', fn () => $stripe->subscriptions->update($subscription->id, ['invoice_settings' => ['footer' => '', 'custom_fields' => '', 'description' => '']]));
                $stripe->invoiceItems->create(['customer' => $customer, 'subscription' => $subscription->id, 'amount' => 300, 'currency' => 'gbp']);
                $story->tell('an invoice of your own', fn () => $stripe->invoices->create(['customer' => $customer, 'subscription' => $subscription->id]));
            },
            'bill something once with an update' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                [$price, $dearer, $once] = [self::price($story, 1000), self::price($story, 3000), self::once($story, 400)];
                $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]]]);
                $update = fn (array $params) => $stripe->subscriptions->update($subscription->id, $params);
                $waiting = fn () => $stripe->invoiceItems->all(['customer' => $customer, 'pending' => true]);
                $story->tell('alone', fn () => $update(['add_invoice_items' => [['price' => $once, 'quantity' => 2]]]));
                $story->tell('it waits', $waiting);
                $story->tell('at once', fn () => $update(['add_invoice_items' => [['price' => $once]], 'proration_behavior' => 'always_invoice']));
                $story->tell('a recurring price', fn () => $update(['add_invoice_items' => [['price' => $price]]]));
                $item = $subscription->items->data[0]->id;
                $story->tell('with a change', fn () => $update(['items' => [['id' => $item, 'price' => $dearer]], 'add_invoice_items' => [['price' => $once]], 'proration_date' => $subscription->created]));
                $story->tell('all wait', $waiting);
                $billed = $story->tell('with a change at once', fn () => $update(['items' => [['id' => $item, 'price' => $price]], 'add_invoice_items' => [['price' => $once, 'quantity' => 3]], 'proration_behavior' => 'always_invoice']));
                $story->tell('the invoice', fn () => $stripe->invoices->retrieve($billed->latest_invoice));
                $story->tell('still waiting', $waiting);
            },
            'the time of something billed once' => function (Story $story): void {
                if (Version::isBefore('2026-05-27.dahlia')) {
                    return;
                }
                $stripe = $story->stripe;
                $customer = $story->customer();
                $once = self::once($story, 400);
                $time = fn (string $type, ?int $at = null): array => ['type' => $type] + ($at === null ? [] : ['timestamp' => $at]);
                $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => self::price($story, 1000)]]])->id;
                foreach ([
                    'of the period' => ['start' => $time('max_item_period_start'), 'end' => $time('min_item_period_end')], 'from now' => ['start' => $time('now'), 'end' => $time('min_item_period_end')],
                    'chosen' => ['start' => $time('timestamp', $story->start - 86400), 'end' => $time('timestamp', $story->start + 40 * 86400)],
                    'half chosen' => ['start' => $time('now'), 'end' => $time('timestamp', $story->start + 86400)], 'without a time' => ['start' => $time('timestamp'), 'end' => $time('min_item_period_end')],
                    'another type' => ['start' => $time('x'), 'end' => $time('min_item_period_end')], 'without an end' => ['start' => $time('now')],
                ] as $name => $period) {
                    $story->tell($name, fn () => $stripe->subscriptions->update($subscription, ['add_invoice_items' => [['price' => $once, 'period' => $period, 'discountable' => false, 'metadata' => ['for' => $name]]]]));
                }
                $story->tell('they wait', fn () => $stripe->invoiceItems->all(['customer' => $customer, 'pending' => true]));
                $new = $story->tell('a new one', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => self::price($story, 500)]], 'add_invoice_items' => [['price' => $once, 'discountable' => false, 'period' => ['start' => $time('timestamp', $story->start), 'end' => $time('timestamp', $story->start + 86400)]]]]));
                $story->tell('its invoice', fn () => $stripe->invoices->retrieve($new->latest_invoice));
            },
            'bill what waits every week' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $price = self::price($story, 1000);
                $new = fn (array $interval) => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'pending_invoice_item_interval' => $interval]);
                $story->tell('too long', fn () => $new(['interval' => 'month']));
                $story->tell('without an interval', fn () => $new(['interval_count' => 2]));
                $story->tell('an unknown interval', fn () => $new(['interval' => 'x']));
                $story->tell('none at all', fn () => $new(['interval' => 'day', 'interval_count' => 0]));
                $subscription = $story->tell('every week', fn () => $new(['interval' => 'week']))->id;
                $stripe->invoiceItems->create(['customer' => $customer, 'amount' => 300, 'currency' => 'gbp', 'description' => 'One']);
                $stripe->invoiceItems->create(['customer' => $customer, 'amount' => 270, 'currency' => 'gbp', 'description' => 'Two', 'subscription' => $subscription]);
                $story->daysPass(8, $subscription);
                $first = $story->tell('after a week', fn () => $stripe->subscriptions->retrieve($subscription));
                $story->tell('its invoice', fn () => $stripe->invoices->retrieve($first->latest_invoice));
                $story->daysPass(8, $subscription);
                $story->tell('nothing waited', fn () => $stripe->subscriptions->retrieve($subscription));
                $story->tell('every three days', fn () => $stripe->subscriptions->update($subscription, ['pending_invoice_item_interval' => ['interval' => 'day', 'interval_count' => 3]]));
                $story->tell('not any more', fn () => $stripe->subscriptions->update($subscription, ['pending_invoice_item_interval' => '']));
            },
            'thresholds of a subscription' => function (Story $story): void {
                if (! Version::isBefore('2025-03-31.basil') && Version::isBefore('2025-05-28.basil')) {
                    return;
                }
                $stripe = $story->stripe;
                $customer = $story->customer();
                [$price, $other] = [self::price($story, 1000), self::price($story, 200)];
                $new = fn (array $params, array $item = []) => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price] + $item]] + $params);
                $story->tell('too low', fn () => $new(['billing_thresholds' => ['amount_gte' => 49]]));
                $story->tell('no usage', fn () => $new([], ['billing_thresholds' => ['usage_gte' => 0]]));
                $subscription = $story->tell('both', fn () => $new(['billing_thresholds' => ['amount_gte' => 5000]], ['billing_thresholds' => ['usage_gte' => 7]]));
                $item = $subscription->items->data[0]->id;
                $story->tell('with a new period', fn () => $stripe->subscriptions->update($subscription->id, ['billing_thresholds' => ['reset_billing_cycle_anchor' => true]]));
                $story->tell('of an item', fn () => $stripe->subscriptionItems->update($item, ['billing_thresholds' => ['usage_gte' => 9]]));
                $story->tell('kept', fn () => $stripe->subscriptionItems->update($item, ['metadata' => ['a' => 'b']]));
                $story->tell('of a new item', fn () => $stripe->subscriptionItems->create(['subscription' => $subscription->id, 'price' => $other, 'billing_thresholds' => ['usage_gte' => 4], 'proration_behavior' => 'none']));
                $story->tell('not of the item', fn () => $stripe->subscriptionItems->update($item, ['billing_thresholds' => '']));
                $story->tell('none', fn () => $stripe->subscriptions->update($subscription->id, ['billing_thresholds' => '']));
            },
            'bill usage once it costs enough' => fn (Story $story) => self::reach($story, ['billing_thresholds' => ['amount_gte' => 2000]], []),
            'bill usage once it costs enough, with a new period' => fn (Story $story) => self::reach($story, ['billing_thresholds' => ['amount_gte' => 2000, 'reset_billing_cycle_anchor' => true]], []),
            'bill usage once there is enough' => fn (Story $story) => self::reach($story, [], ['billing_thresholds' => ['usage_gte' => 200]]),
            'how a subscription wants to be paid' => function (Story $story): void {
                $stripe = $story->stripe;
                $in = function (string $currency) use ($story, $stripe): Closure {
                    $customer = $story->customer();
                    $price = $stripe->prices->create(['currency' => $currency, 'unit_amount' => 1000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'stripe-fake contract test']])->id;

                    return fn (array $options, array $sent = ['collection_method' => 'send_invoice', 'days_until_due' => 5]) => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'payment_settings' => ['payment_method_options' => $options]] + $sent);
                };
                [$dollars, $euros] = [$in('usd'), $in('eur')];
                $story->tell('a debit in Canada', fn () => $dollars(['acss_debit' => ['mandate_options' => ['transaction_type' => 'personal'], 'verification_method' => 'instant']]));
                $story->tell('another check', fn () => $dollars(['acss_debit' => ['verification_method' => 'x']]));
                $story->tell('a debit in the US', fn () => $dollars(['us_bank_account' => ['verification_method' => 'instant', 'financial_connections' => ['permissions' => ['payment_method', 'balances']]]]));
                $story->tell('a mandate for a card', fn () => $dollars(['card' => ['mandate_options' => ['amount' => 2000, 'amount_type' => 'maximum']]], []));
                $story->tell('a mandate for nothing', fn () => $dollars(['card' => ['mandate_options' => ['amount' => 0]]], []));
                $story->tell('a long description', fn () => $dollars(['card' => ['mandate_options' => ['description' => str_repeat('a', 201)]]], []));
                $story->tell('another currency', fn () => $euros(['acss_debit' => ['verification_method' => 'instant']]));
                $story->tell('charged automatically', fn () => $euros(['bancontact' => ['preferred_language' => 'nl']], []));
                $subscription = $story->tell('in Dutch', fn () => $euros(['bancontact' => ['preferred_language' => 'nl']]));
                $story->tell('its invoice', fn () => $stripe->invoices->retrieve($subscription->latest_invoice));
                $story->tell('in French', fn () => $stripe->subscriptions->update($subscription->id, ['payment_settings' => ['payment_method_options' => ['bancontact' => ['preferred_language' => 'fr']]]]));
                $story->tell('in no language', fn () => $stripe->subscriptions->update($subscription->id, ['payment_settings' => ['payment_method_options' => ['bancontact' => '']]]));
                $other = $story->customer();
                $story->tell('an invoice', fn () => $stripe->invoices->create(['customer' => $other, 'currency' => 'eur', 'collection_method' => 'send_invoice', 'days_until_due' => 5, 'payment_settings' => ['payment_method_options' => ['bancontact' => ['preferred_language' => 'de']]]]));
                $story->tell('an invoice in another currency', fn () => $stripe->invoices->create(['customer' => $other, 'currency' => 'eur', 'payment_settings' => ['payment_method_options' => ['acss_debit' => ['verification_method' => 'instant']]]]));
            },
            'the trial of a plan' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $product = ['product' => ['name' => 'stripe-fake contract test']];
                $plan = $stripe->plans->create(['currency' => 'gbp', 'amount' => 1000, 'interval' => 'month', 'trial_period_days' => 5] + $product)->id;
                $short = $stripe->plans->create(['currency' => 'gbp', 'amount' => 500, 'interval' => 'month', 'trial_period_days' => 3] + $product)->id;
                $new = fn (array $plans, array $params) => $stripe->subscriptions->create(['customer' => $customer, 'items' => array_map(fn (string $one): array => ['plan' => $one], $plans)] + $params);
                $story->tell('from the plan', fn () => $new([$plan], ['trial_from_plan' => true]));
                $story->tell('from two plans', fn () => $new([$short, $plan], ['trial_from_plan' => true]));
                $story->tell('not from the plan', fn () => $new([$plan], ['trial_from_plan' => false]));
                $story->tell('with another one', fn () => $new([$plan], ['trial_from_plan' => true, 'trial_period_days' => 4]));
                $story->tell('a plan without one', fn () => $new([self::price($story, 700)], ['trial_from_plan' => true]));
            },
            'items with a price of their own' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $price = self::price($story, 1000);
                $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]]])->id;
                $data = ['currency' => 'gbp', 'unit_amount' => 700, 'recurring' => ['interval' => 'month'], 'product' => $stripe->prices->retrieve($price)->product];
                $item = $story->tell('new', fn () => $stripe->subscriptionItems->create(['subscription' => $subscription, 'price_data' => $data, 'proration_behavior' => 'none']))->id;
                $story->tell('changed', fn () => $stripe->subscriptionItems->update($item, ['price_data' => ['unit_amount' => 900] + $data, 'proration_behavior' => 'none']));
                $story->tell('with a price', fn () => $stripe->subscriptionItems->create(['subscription' => $subscription, 'price' => $price, 'price_data' => $data]));
                $story->tell('without a price', fn () => $stripe->subscriptionItems->create(['subscription' => $subscription]));
                $story->tell('another interval', fn () => $stripe->subscriptionItems->create(['subscription' => $subscription, 'price_data' => ['recurring' => ['interval' => 'day', 'interval_count' => 2]] + $data]));
            },
            'a trial that leaves the billing date' => function (Story $story): void {
                if (Version::isBefore('2026-09-30.endive')) {
                    return;
                }
                $stripe = $story->stripe;
                $customer = $story->customer();
                $settings = ['trial_settings' => ['end_behavior' => ['missing_payment_method' => 'create_invoice', 'billing_cycle_anchor' => 'unchanged']]];
                $new = fn (array $params) => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => self::price($story, 1000)]]] + $params);
                $story->tell('with a trial', fn () => $new(['trial_period_days' => 5] + $settings));
                $subscription = $story->tell('without one', fn () => $new($settings))->id;
                $story->tell('with a trial then', fn () => $stripe->subscriptions->update($subscription, ['trial_end' => $story->start + 10 * 86400]));
                $story->tell('from now', fn () => $stripe->subscriptions->update($subscription, ['trial_settings' => ['end_behavior' => ['billing_cycle_anchor' => 'now', 'missing_payment_method' => 'cancel']]]));
            },
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $item
     */
    private static function reach(Story $story, array $params, array $item): void
    {
        if (Version::isBefore('2025-05-28.basil')) {
            return;
        }
        $stripe = $story->stripe;
        $customer = $story->customer(hasClock: true);
        $name = 'sfct_'.bin2hex(random_bytes(6));
        $meter = $stripe->billing->meters->create(['display_name' => 'stripe-fake contract test', 'event_name' => $name, 'default_aggregation' => ['formula' => 'sum']])->id;
        $story->remove(fn () => $stripe->billing->meters->deactivate($meter));
        $usage = $stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 10, 'recurring' => ['interval' => 'month', 'usage_type' => 'metered', 'meter' => $meter], 'product_data' => ['name' => 'stripe-fake contract test']])->id;
        $new = $story->tell('new', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => self::price($story, 1000)], ['price' => $usage] + $item]] + $params));
        [$subscription, $first] = [$new->id, $new->latest_invoice];
        $use = function (int $number, Closure $isCounted) use ($story, $stripe, $name, $customer): void {
            $stripe->billing->meterEvents->create(['event_name' => $name, 'payload' => ['stripe_customer_id' => $customer, 'value' => (string) $number]]);
            for ($tries = 0; $story->isReal() && $tries < 60 && ! $isCounted(); $tries++) { // Stripe takes a while to notice, and a clock can be ahead by then.
                sleep(5);
            }
        };
        $use(170, fn (): bool => $stripe->invoices->createPreview(['subscription' => $subscription])->total === 2700);
        $story->daysPass(1, $subscription);
        $story->tell('not enough', fn () => $stripe->subscriptions->retrieve($subscription));
        $use(40, fn (): bool => $stripe->subscriptions->retrieve($subscription)->latest_invoice !== $first);
        $story->daysPass(1, $subscription);
        $after = $story->tell('enough', fn () => $stripe->subscriptions->retrieve($subscription));
        $story->tell('the invoice', fn () => $stripe->invoices->retrieve($after->latest_invoice));
        $story->tell('preview', fn () => $stripe->invoices->createPreview(['subscription' => $subscription]));
        $story->periodEnds($subscription, fn ($fake) => $fake->renews());
        $next = $story->tell('next period', fn () => $stripe->subscriptions->retrieve($subscription));
        $story->tell('its invoice', fn () => $stripe->invoices->retrieve($next->latest_invoice));
    }

    public static function price(Story $story, int $amount): string
    {
        return $story->stripe->prices->create(['currency' => 'gbp', 'unit_amount' => $amount, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'stripe-fake contract test']])->id;
    }

    public static function once(Story $story, int $amount): string
    {
        return $story->stripe->prices->create(['currency' => 'gbp', 'unit_amount' => $amount, 'product_data' => ['name' => 'stripe-fake contract test']])->id;
    }
}
