<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use RuntimeException;

/** Platform fees, transfers and thresholds in the phases of a schedule. They need an account that is switched on for Connect. */
final class PhaseShareStories
{
    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [
            'fees in the phases of a schedule' => function (Story $story): void {
                $stripe = $story->stripe;
                [$customer, $price, $seller] = [$story->customer(hasClock: true), self::price($story), self::seller($story)];
                $month = ['items' => [['price' => $price]], ...self::month()];
                $schedule = $story->tell('new', fn () => $stripe->subscriptionSchedules->create([
                    'customer' => $customer, 'start_date' => 'now', 'default_settings' => ['application_fee_percent' => 10, 'transfer_data' => ['destination' => $seller], 'on_behalf_of' => $seller],
                    'phases' => [$month, ['application_fee_percent' => 20.5, 'transfer_data' => ['destination' => $seller]] + $month, ['transfer_data' => ['destination' => $seller]] + $month],
                ]));
                foreach (['first', 'second', 'third'] as $number => $name) {
                    $number > 0 && $story->phaseEnds($schedule->id, fn ($fake) => $fake->phaseEnds());
                    $now = $story->tell("{$name} phase", fn () => $stripe->subscriptions->retrieve($schedule->subscription));
                    $story->tell("invoice of the {$name} phase", fn () => $stripe->invoices->retrieve($now->latest_invoice));
                }
            },
            'fees that no schedule takes' => function (Story $story): void {
                $stripe = $story->stripe;
                [$customer, $price, $seller] = [$story->customer(), self::price($story), self::seller($story)];
                $to = ['transfer_data' => ['destination' => $seller]];
                foreach ([
                    'without an account' => [['application_fee_percent' => 10], []], 'without an account in the settings' => [[], ['application_fee_percent' => 10]],
                    'too much' => [['application_fee_percent' => 101] + $to, []], 'too many places' => [['application_fee_percent' => 1.234] + $to, []],
                    'a share too' => [['application_fee_percent' => 10, 'transfer_data' => ['destination' => $seller, 'amount_percent' => 50]], []],
                    'an unknown account' => [['transfer_data' => ['destination' => 'acct_nope']], []], 'an unknown account in the settings' => [[], ['transfer_data' => ['destination' => 'acct_nope']]],
                    'for an unknown account' => [['on_behalf_of' => 'acct_nope'], []], 'a share for nobody' => [['transfer_data' => ['amount_percent' => 50]], []],
                    'an account in the settings' => [['application_fee_percent' => 10], $to], 'a share' => [['transfer_data' => ['destination' => $seller, 'amount_percent' => 50]], []],
                ] as $name => [$phase, $settings]) {
                    $story->tell($name, fn () => $stripe->subscriptionSchedules->create(['customer' => $customer, 'start_date' => $story->start + 86400, 'default_settings' => $settings + ['billing_cycle_anchor' => 'automatic'], 'phases' => [$phase + ['items' => [['price' => $price]], ...self::month()]]]));
                }
            },
            'fees of a subscription with a schedule' => function (Story $story): void {
                $stripe = $story->stripe;
                [$customer, $price, $seller] = [$story->customer(hasClock: true), self::price($story), self::seller($story)];
                $subscription = $story->tell('subscription', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'on_behalf_of' => $seller, 'transfer_data' => ['destination' => $seller], 'application_fee_percent' => 5]))->id;
                $schedule = $story->tell('schedule', fn () => $stripe->subscriptionSchedules->create(['from_subscription' => $subscription]))->id;
                $story->daysPass(3, $subscription);
                $story->tell('another fee', fn () => $stripe->subscriptions->update($subscription, ['application_fee_percent' => 9]));
                $story->tell('followed', fn () => $stripe->subscriptionSchedules->retrieve($schedule));
                $story->tell('for nobody', fn () => $stripe->subscriptions->update($subscription, ['on_behalf_of' => '']));
                $story->tell('followed again', fn () => $stripe->subscriptionSchedules->retrieve($schedule));
            },
            'thresholds in the phases of a schedule' => function (Story $story): void {
                if (! Version::isBefore('2025-03-31.basil') && Version::isBefore('2025-05-28.basil')) {
                    return;
                }
                $stripe = $story->stripe;
                [$customer, $price] = [$story->customer(hasClock: true), self::price($story)];
                $new = fn (array $phase, array $item = [], array $settings = ['billing_cycle_anchor' => 'automatic']) => $stripe->subscriptionSchedules->create([
                    'customer' => $customer, 'start_date' => 'now', 'default_settings' => $settings, 'phases' => [['items' => [['price' => $price]], ...self::month()], $phase + ['items' => [['price' => $price] + $item], ...self::month()]],
                ]);
                $story->tell('too low', fn () => $new(['billing_thresholds' => ['amount_gte' => 10]]));
                $story->tell('no usage', fn () => $new([], ['billing_thresholds' => ['usage_gte' => 0]]));
                $schedule = $story->tell('both', fn () => $new(['billing_thresholds' => ['amount_gte' => 5000]], ['billing_thresholds' => ['usage_gte' => 7]], ['billing_thresholds' => ['amount_gte' => 7000, 'reset_billing_cycle_anchor' => true]]));
                $story->tell('first phase', fn () => $stripe->subscriptions->retrieve($schedule->subscription));
                $story->phaseEnds($schedule->id, fn ($fake) => $fake->phaseEnds());
                $story->tell('second phase', fn () => $stripe->subscriptions->retrieve($schedule->subscription));
            },
        ];
    }

    /** @return array<string, mixed> */
    private static function month(): array
    {
        return Version::isBefore('2025-07-30.basil') ? ['iterations' => 1] : ['duration' => ['interval' => 'month', 'interval_count' => 1]];
    }

    private static function price(Story $story): string
    {
        return $story->stripe->prices->create(['currency' => 'usd', 'unit_amount' => 1000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'stripe-fake contract test']])->id;
    }

    /** An account that takes payments and transfers. The sandbox has some, and a new one would need its details first. */
    private static function seller(Story $story): string
    {
        if (! $story->isReal()) {
            $id = $story->stripe->accounts->create(['type' => 'custom', 'country' => 'US', 'capabilities' => ['card_payments' => ['requested' => true], 'transfers' => ['requested' => true]]])->id;
            $story->inTheFake(fn (StripeFake $fake) => $fake->connectedAccount($id)->finishesOnboarding());

            return $id;
        }
        $oldest = null; // Other stories make accounts and delete them again.
        foreach ($story->stripe->accounts->all(['limit' => 100])->autoPagingIterator() as $account) {
            if ($account->country === 'US' && ($account->capabilities->transfers ?? null) === 'active' && ($account->capabilities->card_payments ?? null) === 'active') {
                $oldest = $account->id;
            }
        }

        return $oldest ?? throw new RuntimeException('The sandbox has no connected account that takes payments and transfers.');
    }
}
