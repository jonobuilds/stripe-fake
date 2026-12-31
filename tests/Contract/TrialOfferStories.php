<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;

/** Stories about trial offers, and about your own reasons for customers who cancel. */
final class TrialOfferStories
{
    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [...(Version::isBefore('2026-08-26') ? [] : self::reasons()), ...(Version::isBefore('2026-09-30') ? [] : self::offers())];
    }

    /** @return array<string, Closure(Story): void> */
    private static function reasons(): array
    {
        return [
            'reasons of your own for cancelling' => function (Story $story): void {
                $options = $story->stripe->billing->feedbackOptions;
                $option = $story->tell('made', fn () => $options->create(['description' => 'I moved away']))->id;
                $gone = $options->create(['description' => 'Something else'])->id;
                $story->remove(fn () => $options->deactivate($option));
                $story->tell('without a text', fn () => $options->create([]));
                $story->tell('an empty text', fn () => $options->create(['description' => '']));
                $story->tell('a long text', fn () => $options->create(['description' => str_repeat('a', 101)]));
                $story->tell('changed', fn () => $options->update($option, ['description' => 'I moved']));
                $story->tell('found', fn () => $options->retrieve($option));
                $story->tell('unknown', fn () => $options->retrieve('fo_doesNotExist'));
                $story->tell('a status that is none', fn () => $options->all(['status' => 'gone']));
                $story->tell('off', fn () => $options->deactivate($gone));
                $story->tell('off again', fn () => $options->deactivate($gone));
                $story->tell('changed when off', fn () => $options->update($gone, ['description' => 'x']));
                $subscriptions = $story->stripe->subscriptions;
                $subscription = $subscriptions->create(['customer' => $story->customer(), 'items' => [['price' => EarlyInvoiceStories::price($story, 1000)]]])->id;
                $story->tell('for one that goes on', fn () => $subscriptions->update($subscription, ['cancellation_details' => ['feedback_option' => $option]]));
                $story->tell('an unknown reason', fn () => $subscriptions->update($subscription, ['cancel_at_period_end' => true, 'cancellation_details' => ['feedback_option' => 'fo_doesNotExist']]));
                $story->tell('set to end', fn () => $subscriptions->update($subscription, ['cancel_at_period_end' => true, 'cancellation_details' => ['feedback_option' => $option]]));
                $story->tell('no reason after all', fn () => $subscriptions->update($subscription, ['cancellation_details' => ['feedback_option' => '']]));
                $story->tell('ended', fn () => $subscriptions->cancel($subscription, ['cancellation_details' => ['feedback_option' => $option, 'comment' => 'Bye']]));
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function offers(): array
    {
        return [
            'make a trial offer' => function (Story $story): void {
                $offers = $story->stripe->productCatalog->trialOffers;
                [$cheap, $full, $once] = [EarlyInvoiceStories::price($story, 100), EarlyInvoiceStories::price($story, 1000), EarlyInvoiceStories::once($story, 500)];
                $dollars = $story->stripe->prices->create(['currency' => 'usd', 'unit_amount' => 100, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'stripe-fake contract test']])->id;
                $duration = ['type' => 'relative', 'relative' => ['iterations' => 2]];
                $ending = ['transition' => ['price' => $full]];
                $good = ['price' => $cheap, 'duration' => $duration, 'end_behavior' => $ending];
                $offer = $story->tell('made', fn () => $offers->create($good + ['nickname' => 'Two months']))->id;
                foreach ([
                    'without a price' => array_diff_key($good, ['price' => 1]), 'without a time' => array_diff_key($good, ['duration' => 1]), 'without an end' => array_diff_key($good, ['end_behavior' => 1]),
                    'a time without a length' => ['duration' => ['type' => 'relative']] + $good, 'no periods' => ['duration' => ['type' => 'relative', 'relative' => ['iterations' => 0]]] + $good,
                    'an unknown price' => ['price' => 'price_doesNotExist'] + $good, 'an unknown next price' => ['end_behavior' => ['transition' => ['price' => 'price_doesNotExist']]] + $good,
                    'a price for one payment' => ['price' => $once] + $good, 'another currency' => ['price' => $dollars] + $good,
                ] as $what => $params) {
                    $story->tell($what, fn () => $offers->create($params));
                }
                $story->tell('found', fn () => $offers->retrieve($offer));
                $story->tell('unknown', fn () => $offers->retrieve('to_doesNotExist'));
                $story->tell('by its price', fn () => $offers->all(['prices' => [$cheap]]));
                $story->tell('off', fn () => $offers->update($offer, ['active' => false]));
                $customer = $story->customer();
                $new = fn (array $item, array $more = []) => $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [$item]] + $more);
                $story->tell('one that is off', fn () => $new(['current_trial' => ['trial_offer' => $offer]]));
                $offers->update($offer, ['active' => true]);
                $story->tell('an unknown offer', fn () => $new(['current_trial' => ['trial_offer' => 'to_doesNotExist']]));
                $story->tell('an empty offer', fn () => $new(['current_trial' => ['trial_offer' => '']]));
                $story->tell('with a price', fn () => $new(['price' => $full, 'current_trial' => ['trial_offer' => $offer]]));
                $story->tell('with a trial', fn () => $new(['current_trial' => ['trial_offer' => $offer]], ['trial_period_days' => 5]));
                $story->tell('the classic billing mode', fn () => $new(['current_trial' => ['trial_offer' => $offer]], ['billing_mode' => ['type' => 'classic']]));
                $offers->update($offer, ['active' => false]);
            },
            'a trial offer from its start to its end' => function (Story $story): void {
                $stripe = $story->stripe;
                $offer = self::offer($story, 300, 1000);
                $subscription = $story->tell('new', fn () => $stripe->subscriptions->create(['customer' => $story->customer(hasClock: true), 'items' => [['current_trial' => ['trial_offer' => $offer]], ['price' => EarlyInvoiceStories::price($story, 500)]]]));
                $story->tell('its invoice', fn () => $stripe->invoices->retrieve($subscription->latest_invoice));
                $story->tell('what comes', fn () => $stripe->invoices->createPreview(['subscription' => $subscription->id]));
                self::periodEnds($story, $subscription->id);
                $after = $story->tell('after the trial', fn () => $stripe->subscriptions->retrieve($subscription->id));
                $story->tell('the next invoice', fn () => $stripe->invoices->retrieve($after->latest_invoice));
            },
            'a free trial offer of two periods' => function (Story $story): void {
                $stripe = $story->stripe;
                $offer = self::offer($story, 0, 1000, 2);
                $subscription = $story->tell('new', fn () => $stripe->subscriptions->create(['customer' => $story->customer(hasClock: true), 'items' => [['current_trial' => ['trial_offer' => $offer]]]]));
                self::periodEnds($story, $subscription->id);
                $story->tell('the second period', fn () => $stripe->subscriptions->retrieve($subscription->id));
                self::periodEnds($story, $subscription->id);
                $after = $story->tell('after the trial', fn () => $stripe->subscriptions->retrieve($subscription->id));
                $story->tell('the invoice', fn () => $stripe->invoices->retrieve($after->latest_invoice));
            },
            'a trial offer that keeps the billing date' => function (Story $story): void {
                $stripe = $story->stripe;
                $offer = self::offer($story, 50, 1000, 1, 'week');
                $subscription = $story->tell('new', fn () => $stripe->subscriptions->create(['customer' => $story->customer(hasClock: true), 'items' => [['current_trial' => ['trial_offer' => $offer]]], 'trial_settings' => ['end_behavior' => ['billing_cycle_anchor' => 'unchanged']]]));
                self::periodEnds($story, $subscription->id);
                $after = $story->tell('after the trial', fn () => $stripe->subscriptions->retrieve($subscription->id));
                $story->tell('the invoice', fn () => $stripe->invoices->retrieve($after->latest_invoice));
            },
            'change an item to a trial offer and back' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                [$price, $full] = [EarlyInvoiceStories::price($story, 500), EarlyInvoiceStories::price($story, 1000)];
                $offer = self::offer($story, 300, 1000, 2);
                $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]]]);
                $item = $subscription->items->data[0]->id;
                $change = fn (array $given) => $stripe->subscriptions->update($subscription->id, ['items' => [['id' => $item] + $given]]);
                $story->daysPass(10, $subscription->id);
                $story->tell('to the offer', fn () => $change(['current_trial' => ['trial_offer' => $offer]]));
                $story->tell('with a trial', fn () => $stripe->subscriptions->update($subscription->id, ['trial_end' => 'now', 'items' => [['id' => $item, 'current_trial' => ['trial_offer' => $offer]]]]));
                $story->daysPass(5, $subscription->id);
                $story->tell('two of them', fn () => $change(['quantity' => 2]));
                $story->tell('what waits', fn () => $stripe->invoiceItems->all(['customer' => $customer, 'pending' => true]));
                $left = $story->tell('to a price', fn () => $change(['price' => $full]));
                $story->tell('the invoice', fn () => $stripe->invoices->retrieve($left->latest_invoice));
            },
            'add a trial offer to a subscription that runs' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $offer = self::offer($story, 300, 1000);
                $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => EarlyInvoiceStories::price($story, 500)]]])->id;
                $story->daysPass(10, $subscription);
                $story->tell('added', fn () => $stripe->subscriptions->update($subscription, ['items' => [['current_trial' => ['trial_offer' => $offer]]]]));
                self::periodEnds($story, $subscription, 'the period of the first item');
                self::periodEnds($story, $subscription, 'the trial', item: 1);
            },
        ];
    }

    private static function offer(Story $story, int $amount, int $next, int $periods = 1, string $interval = 'month'): string
    {
        $offers = $story->stripe->productCatalog->trialOffers;
        $price = $story->stripe->prices->create(['currency' => 'gbp', 'unit_amount' => $amount, 'recurring' => ['interval' => $interval], 'product_data' => ['name' => 'stripe-fake contract test']])->id;
        $offer = $offers->create(['price' => $price, 'duration' => ['type' => 'relative', 'relative' => ['iterations' => $periods]], 'end_behavior' => ['transition' => ['price' => EarlyInvoiceStories::price($story, $next)]]])->id;
        $story->remove(fn () => $offers->update($offer, ['active' => false]));

        return $offer;
    }

    /** @param  string|null  $what  To look at the subscription and its invoice afterwards. */
    private static function periodEnds(Story $story, string $subscription, ?string $what = null, int $item = 0): void
    {
        $story->periodEnds($subscription, fn ($its) => $its->renews(), item: $item);
        if ($what !== null) {
            $now = $story->tell($what, fn () => $story->stripe->subscriptions->retrieve($subscription));
            $story->tell("{$what}: its invoice", fn () => $story->stripe->invoices->retrieve($now->latest_invoice));
        }
    }
}
