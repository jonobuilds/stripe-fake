<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\ScheduleTimes;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Checkout\Session;
use Stripe\Price;
use Stripe\StripeObject;
use Stripe\Subscription;

/** What happens on the page of Checkout and of a payment link when the bank of the customer asks them to authenticate, which takes a real browser. */
final class BrowserStories
{
    private const THANKS = ['success_url' => 'https://example.com/thanks'];

    private const ASKS = '4000002760003184';

    private const REFUSED = '4000000000000002';

    private const PAYS = '4242424242424242';

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        $mugs = ['price_data' => ['currency' => 'usd', 'unit_amount' => 1000, 'product_data' => ['name' => 'Mug']], 'quantity' => 2];
        $plan = ['price_data' => ['currency' => 'usd', 'unit_amount' => 1000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Tea']], 'quantity' => 1];
        // In dollars, because Stripe shows a customer in the US other prices in dollars too, and the browser can be there.
        $asks = fn (array $params, array $expand): Closure => function (Story $story) use ($params, $expand): void {
            $sessions = $story->stripe->checkout->sessions;
            $session = $sessions->create($params + ['customer' => $story->customer(null)] + self::THANKS);
            $story->paysOnPage($session, [[self::ASKS, 'fail']]);
            $story->tell('failed', fn () => $sessions->retrieve($session->id, ['expand' => $expand]));
            $story->paysOnPage($session, [[self::ASKS, 'complete']]);
            $story->tell('authenticated', fn () => $sessions->retrieve($session->id, ['expand' => $expand]));
        };
        $without = function (Session $session): Session { // Whether Stripe also makes an account for a new customer depends on the settings of the account.
            foreach ([$session, $session->subscription, $session->invoice] as $one) {
                if ($one instanceof StripeObject) {
                    unset($one->customer_account);
                }
            }

            return $session;
        };
        $link = fn (array $params, array $cards, array $expand): Closure => function (Story $story) use ($params, $cards, $expand, $without): void {
            $stripe = $story->stripe;
            $price = $stripe->prices->create($params['price_data'])->id;
            $link = $stripe->paymentLinks->create(['line_items' => [['price' => $price, 'quantity' => $params['quantity']]], 'metadata' => ['a' => 'b'], 'after_completion' => ['type' => 'redirect', 'redirect' => ['url' => 'https://example.com/thanks']], 'payment_method_types' => ['card']] + (isset($params['price_data']['recurring']) ? [] : ['payment_intent_data' => ['capture_method' => 'automatic']]));
            $story->paysOnPage($link, $cards);
            $made = $story->tell('made', fn () => $without($stripe->checkout->sessions->all(['payment_link' => $link->id])->data[0]))->id;
            $session = $story->tell('paid', fn () => $without($stripe->checkout->sessions->retrieve($made, ['expand' => $expand])));
            if ($session->customer !== null) {
                $story->follow($session->customer);
            }
        };

        $portal = fn (array $features, Closure $flow, array $does = [], bool $isLater = false): Closure => function (Story $story) use ($plan, $features, $flow, $does, $isLater): void {
            $stripe = $story->stripe;
            $customer = $story->customer(hasClock: $isLater);
            [$small, $large] = array_map(fn (int $amount): Price => $stripe->prices->create(['unit_amount' => $amount, 'product_data' => ['name' => "Plan of {$amount}"]] + $plan['price_data']), [1000, 3000]);
            $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $large->id]]]);
            $offered = isset($features['subscription_update']) ? ['subscription_update' => $features['subscription_update'] + ['enabled' => true, 'default_allowed_updates' => ['price'], 'products' => array_map(fn (Price $price): array => ['product' => (string) $price->product, 'prices' => [$price->id]], [$small, $large])]] : [];
            $settings = $stripe->billingPortal->configurations->create(['features' => $offered + $features, 'business_profile' => ['headline' => 'Hello']])->id;
            $story->remove(fn () => $stripe->billingPortal->configurations->update($settings, ['active' => false]));
            $visit = $stripe->billingPortal->sessions->create(['customer' => $customer, 'configuration' => $settings, 'flow_data' => ['after_completion' => ['type' => 'redirect', 'redirect' => ['return_url' => 'https://example.com/back']]] + $flow($subscription, $small->id)]);
            $story->usesPortal($visit, $does);
            $story->tell('subscription', fn () => $stripe->subscriptions->retrieve($subscription->id, ['expand' => ['schedule', 'latest_invoice']]));
            if ($isLater) {
                $story->phaseEnds((string) $stripe->subscriptions->retrieve($subscription->id)->schedule, fn (ScheduleTimes $schedule) => $schedule->phaseEnds());
                $story->tell('later', fn () => $stripe->subscriptions->retrieve($subscription->id, ['expand' => ['latest_invoice']]));
                $story->tell('schedules', fn () => $stripe->subscriptionSchedules->all(['customer' => $customer]));

                return;
            }
            $story->tell('customer', fn () => $stripe->customers->retrieve($customer, ['expand' => ['invoice_settings.default_payment_method']]));
            $story->tell('setups', fn () => $stripe->setupIntents->all(['customer' => $customer, 'expand' => ['data.latest_attempt']]));
        };
        $cancels = fn (Subscription $subscription): array => ['type' => 'subscription_cancel', 'subscription_cancel' => ['subscription' => $subscription->id]];
        $changes = fn (Subscription $subscription, string $price): array => ['type' => 'subscription_update_confirm', 'subscription_update_confirm' => ['subscription' => $subscription->id, 'items' => [['id' => $subscription->items->data[0]->id, 'price' => $price, 'quantity' => 1]]]];
        $cards = ['payment_method_update' => ['enabled' => true]];

        return [
            'portal where a customer cancels at the end' => $portal(['subscription_cancel' => ['enabled' => true, 'mode' => 'at_period_end', 'cancellation_reason' => ['enabled' => true, 'options' => ['too_expensive', 'other']]]], $cancels, ['feedback' => 'too_expensive']),
            'portal where a customer cancels at once' => $portal(['subscription_cancel' => ['enabled' => true, 'mode' => 'immediately', 'proration_behavior' => 'create_prorations']], $cancels),
            'portal where a customer changes the plan at once' => $portal($cards + ['subscription_update' => ['proration_behavior' => 'always_invoice']], $changes),
            ...(Version::isBefore('2024-10-28.acacia') ? [] : [ // The specification has no schedule_at_period_end before.
                'portal where a customer changes the plan at the end' => $portal($cards + ['subscription_update' => ['proration_behavior' => 'none', 'schedule_at_period_end' => ['conditions' => [['type' => 'decreasing_item_amount']]]]], $changes),
                'portal where a customer changes the plan at the end, and time passes' => $portal($cards + ['subscription_update' => ['proration_behavior' => 'none', 'schedule_at_period_end' => ['conditions' => [['type' => 'decreasing_item_amount']]]]], $changes, isLater: true),
            ]),
            'checkout page to save a card that is declined' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $session = $sessions->create(['mode' => 'setup', 'currency' => 'usd', 'customer' => $story->customer(null)] + self::THANKS);
                $story->paysOnPage($session, [[self::REFUSED, null], [self::ASKS, 'fail']]);
                $story->tell('declined', fn () => $sessions->retrieve($session->id, ['expand' => ['setup_intent.latest_attempt']]));
            },
            'checkout page where the bank asks' => $asks(['mode' => 'payment', 'line_items' => [$mugs], 'payment_intent_data' => ['capture_method' => 'automatic']], ['payment_intent.latest_charge']),
            'checkout page for a subscription where the bank asks' => $asks(['mode' => 'subscription', 'line_items' => [$plan]], ['subscription', 'invoice']),
            'checkout page for a subscription without a customer' => function (Story $story) use ($plan, $without): void {
                $sessions = $story->stripe->checkout->sessions;
                $session = $sessions->create(['mode' => 'subscription', 'line_items' => [$plan]] + self::THANKS);
                $story->paysOnPage($session, [[self::PAYS, null]]);
                $paid = $story->tell('paid', fn () => $without($sessions->retrieve($session->id, ['expand' => ['subscription', 'invoice']])));
                $story->follow($paid->customer);
            },
            ...(Version::isBefore('2023-10-16') ? [] : ['payment link that takes one payment' => function (Story $story): void {
                $of = $story->stripe->paymentLinks;
                $price = $story->stripe->prices->create(['currency' => 'usd', 'unit_amount' => 1500, 'product_data' => ['name' => 'Mug']])->id;
                $link = $of->create(['line_items' => [['price' => $price, 'quantity' => 1]], 'restrictions' => ['completed_sessions' => ['limit' => 1]], 'after_completion' => ['type' => 'redirect', 'redirect' => ['url' => 'https://example.com/thanks']]]);
                $story->paysOnPage($link, [[self::PAYS, null]]);
                $story->tell('paid', fn () => $of->retrieve($link->id));
                $story->tell('another limit', fn () => $of->update($link->id, ['restrictions' => ['completed_sessions' => ['limit' => 2]]]));
                $story->remove(fn () => $of->update($link->id, ['active' => false]));
            }]),
            'checkout page that makes a customer' => function (Story $story) use ($mugs, $without): void {
                $sessions = $story->stripe->checkout->sessions;
                $session = $sessions->create(['mode' => 'payment', 'line_items' => [$mugs], 'customer_creation' => 'always'] + self::THANKS);
                $story->paysOnPage($session, [[self::PAYS, null]]);
                $paid = $story->tell('paid', fn () => $without($sessions->retrieve($session->id)));
                $story->follow($paid->customer);
            },
            'checkout page to save a card where the bank asks' => $asks(['mode' => 'setup', 'currency' => 'usd'], ['setup_intent.latest_attempt']),
            'payment link that is paid' => $link($mugs, [[self::PAYS, null]], ['payment_intent.latest_charge']),
            'payment link where the bank asks' => $link($mugs, [[self::REFUSED, null], [self::ASKS, 'fail'], [self::ASKS, 'complete']], ['payment_intent.latest_charge']),
            'payment link for a subscription' => $link($plan, [[self::PAYS, null]], ['subscription', 'invoice']),
        ];
    }
}
