<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\SubscriptionTimes;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Subscription;

/** Stories about the last invoice of a subscription that ends with its period. */
final class EndingStories
{
    private const AT_THE_END = ['cancel_at_period_end' => true];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        $stories = [];
        foreach (Version::isBefore('2025-06-30.basil') ? [''] : ['classic', 'flexible'] as $mode) {
            $extra = $mode === '' ? [] : ['billing_mode' => ['type' => $mode]];
            $name = $mode === '' ? '' : ", {$mode}";
            $stories += [
                "end with usage{$name}" => self::used($extra),
                "end on a day with usage{$name}" => self::used($extra, days: 12),
                "end with nothing used{$name}" => self::used($extra, isUsed: false),
                "end with prorations that wait{$name}" => self::story($extra, function (Story $story, Subscription $subscription): void {
                    $story->daysPass(10, $subscription->id);
                    $story->tell('changed', fn () => $story->stripe->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 3]]]));
                    $story->tell('set to end', fn () => $story->stripe->subscriptions->update($subscription->id, self::AT_THE_END));
                    self::end($story, $subscription);
                }),
            ];
        }

        return $stories + [
            'end with usage and a card that is declined' => self::used([], card: 'pm_card_chargeCustomerFail'),
            'end with usage and an invoice that is sent' => self::used(['collection_method' => 'send_invoice', 'days_until_due' => 5]),
            'end a trial with usage' => self::used(['trial_period_days' => 6]),
        ];
    }

    /**
     * A plan with a fixed price and one that is billed by usage. Usage records are older than meters.
     *
     * @param  array<string, mixed>  $extra
     * @param  int|null  $days  When it ends, if not with its period.
     * @param  string|null  $card  The one that the customer has at the end.
     */
    private static function used(array $extra, ?int $days = null, bool $isUsed = true, ?string $card = null): Closure
    {
        return self::story($extra, function (Story $story, Subscription $subscription) use ($days, $isUsed, $card): void {
            $stripe = $story->stripe;
            $end = $days === null ? self::AT_THE_END : ['cancel_at' => time() + $days * 86400, 'proration_behavior' => 'none'];
            $story->tell('set to end', fn () => $stripe->subscriptions->update($subscription->id, $end));
            $meter = $subscription->items->data[1]->price->recurring->meter ?? null;
            if ($isUsed && $meter === null) {
                $stripe->subscriptionItems->createUsageRecord($subscription->items->data[1]->id, ['quantity' => 70, 'timestamp' => time()]);
            } elseif ($isUsed) {
                $stripe->billing->meterEvents->create(['event_name' => $stripe->billing->meters->retrieve($meter)->event_name, 'payload' => ['stripe_customer_id' => (string) $subscription->customer, 'value' => '70'], 'timestamp' => time()]);
                $minute = intdiv(time(), 60) * 60;
                for ($try = 0; $story->isReal() && $try < 30; $try++) { // The clock has to stand still until Stripe has counted it.
                    sleep(3);
                    $sums = $stripe->billing->meters->allEventSummaries($meter, ['customer' => (string) $subscription->customer, 'start_time' => $minute - 300, 'end_time' => $minute + 300])->data;
                    if (array_sum(array_column($sums, 'aggregated_value')) > 0) {
                        sleep(15); // Invoices can come after the summaries.
                        break;
                    }
                }
            }
            if ($card !== null) {
                $story->chooseCard($card);
            }
            self::end($story, $subscription);
        }, isMetered: true);
    }

    private static function end(Story $story, Subscription $subscription): void
    {
        $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->ends());
        PlanStories::look($story, 'ended', $subscription->id);
        $story->tell('invoices', fn () => $story->stripe->invoices->all(['subscription' => $subscription->id]));
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  Closure(Story, Subscription): void  $next
     */
    private static function story(array $extra, Closure $next, bool $isMetered = false): Closure
    {
        return function (Story $story) use ($extra, $next, $isMetered): void {
            $stripe = $story->stripe;
            $customer = $story->customer(hasClock: true);
            $items = [['price' => SubscriptionScenarios::price($stripe)]];
            if ($isMetered) {
                $recurring = ['interval' => 'month', 'usage_type' => 'metered'];
                if (! Version::isBefore('2025-03-31.basil')) {
                    $recurring['meter'] = $stripe->billing->meters->create(['display_name' => 'stripe-fake contract test', 'event_name' => 'stripe_fake_'.bin2hex(random_bytes(4)), 'default_aggregation' => ['formula' => 'sum']])->id;
                    $story->remove(fn () => $stripe->billing->meters->deactivate($recurring['meter']));
                }
                $items[] = ['price' => SubscriptionScenarios::price($stripe, ['unit_amount' => 10, 'recurring' => $recurring])];
            }
            $next($story, $story->tell('created', fn (): Subscription => $stripe->subscriptions->create(['customer' => $customer, 'items' => $items] + $extra)));
        };
    }
}
