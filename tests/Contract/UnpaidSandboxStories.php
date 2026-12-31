<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Subscription;

/** Stories about subscriptions that stay unpaid after the last retry, which is a setting of the account. */
final class UnpaidSandboxStories
{
    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        $flexible = ! Version::isBefore('2025-06-30.basil');
        $stories = [
            'unpaid: pay what is owed' => self::story(function (Story $story, Subscription $subscription) {
                $invoices = $story->stripe->invoices;
                $older = self::latest($story, $subscription);
                $story->goesOn(20);
                PlanStories::look($story, 'renewed', $subscription->id);
                $draft = self::latest($story, $subscription);
                $story->tell('pay the older', fn () => $invoices->pay($older));
                $story->tell('after the older', fn () => $story->stripe->subscriptions->retrieve($subscription->id));
                $story->tell('pay the draft', fn () => $invoices->pay($draft));
                PlanStories::look($story, 'paid', $subscription->id);
                $story->goesOn(31);
                PlanStories::look($story, 'a month later', $subscription->id);
            }),
            'unpaid: pay only the latest' => self::story(function (Story $story, Subscription $subscription) {
                $story->goesOn(20);
                $story->tell('pay the draft', fn () => $story->stripe->invoices->pay(self::latest($story, $subscription)));
                PlanStories::look($story, 'paid', $subscription->id);
            }),
            'unpaid: finalize and void the latest' => self::story(function (Story $story, Subscription $subscription) {
                $invoices = $story->stripe->invoices;
                $older = self::latest($story, $subscription);
                $story->goesOn(20);
                $draft = self::latest($story, $subscription);
                $story->tell('finalized', fn () => $invoices->finalizeInvoice($draft));
                $story->tell('after that', fn () => $story->stripe->subscriptions->retrieve($subscription->id));
                $story->tell('voided', fn () => $invoices->voidInvoice($draft));
                $story->tell('after the void', fn () => $story->stripe->subscriptions->retrieve($subscription->id));
                $story->tell('pay the older', fn () => $invoices->pay($older));
                PlanStories::look($story, 'paid', $subscription->id);
            }),
            'unpaid: end it at once' => self::story(function (Story $story, Subscription $subscription) {
                $story->goesOn(20);
                $story->tell('canceled', fn () => $story->stripe->subscriptions->cancel($subscription->id));
                PlanStories::look($story, 'after that', $subscription->id);
            }),
            'unpaid: end it with the period' => self::story(function (Story $story, Subscription $subscription) {
                $story->tell('to end', fn () => $story->stripe->subscriptions->update($subscription->id, ['cancel_at_period_end' => true]));
                $story->goesOn(20);
                PlanStories::look($story, 'ended', $subscription->id);
            }),
            'unpaid: pause the collection' => self::story(function (Story $story, Subscription $subscription) {
                $story->tell('paused', fn () => $story->stripe->subscriptions->update($subscription->id, ['pause_collection' => ['behavior' => 'void']]));
                $story->goesOn(20);
                PlanStories::look($story, 'renewed', $subscription->id);
            }),
        ];
        foreach (['voidInvoice', 'markUncollectible'] as $how) {
            $stories["unpaid: {$how}"] = self::story(function (Story $story, Subscription $subscription) use ($how) {
                $story->tell('given up', fn () => $story->stripe->invoices->{$how}(self::latest($story, $subscription)));
                PlanStories::look($story, 'after that', $subscription->id);
                $story->goesOn(20);
                PlanStories::look($story, 'renewed', $subscription->id);
            });
        }
        $trial = fn (Story $story): array => ['trial_end' => $story->now() + 5 * 86400];
        $now = Version::isBefore('2026-09-30.endive') ? 'now' : ['type' => 'now'];
        $changes = [
            'later' => fn (): array => [],
            'at once' => fn (): array => ['proration_behavior' => 'always_invoice'],
            'at once or not at all' => fn (): array => ['proration_behavior' => 'always_invoice', 'payment_behavior' => 'error_if_incomplete'],
            'at once when it is paid' => fn (): array => ['proration_behavior' => 'always_invoice', 'payment_behavior' => 'pending_if_incomplete'],
            'with a new period' => fn (): array => ['billing_cycle_anchor' => $now],
            'with a new period or not at all' => fn (): array => ['billing_cycle_anchor' => $now, 'payment_behavior' => 'error_if_incomplete'],
            'at once and pay later' => fn (): array => ['proration_behavior' => 'always_invoice', 'payment_behavior' => 'default_incomplete'],
        ];
        foreach ($changes as $name => $params) {
            $stories["unpaid: change the plan {$name}"] = self::story(function (Story $story, Subscription $subscription) use ($params) {
                $story->tell('changed', fn () => $story->stripe->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 3]]] + $params()));
                PlanStories::look($story, 'after that', $subscription->id);
                $story->goesOn(20);
                PlanStories::look($story, 'renewed', $subscription->id);
            });
        }
        foreach (['at once', 'at once or not at all', 'at once when it is paid', 'with a new period'] as $name) {
            $stories["unpaid: change what is declined {$name}"] = self::story(function (Story $story, Subscription $subscription) use ($changes, $name) {
                $story->tell('changed', fn () => $story->stripe->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 3]]] + $changes[$name]()));
                PlanStories::look($story, 'after that', $subscription->id);
            }, 'pm_card_chargeCustomerFail');
        }
        foreach (['a trial' => [], 'a trial without prorations' => ['proration_behavior' => 'none']] as $name => $params) {
            $stories["unpaid: begin {$name}"] = self::story(function (Story $story, Subscription $subscription) use ($trial, $params) {
                $story->tell('changed', fn () => $story->stripe->subscriptions->update($subscription->id, $trial($story) + $params));
                PlanStories::look($story, 'after that', $subscription->id);
                $story->goesOn(6);
                PlanStories::look($story, 'trial over', $subscription->id);
            });
        }

        $all = [];
        foreach ($stories as $name => $tell) {
            $all[$name] = fn (Story $story) => $tell($story, []);
            if ($flexible && str_contains($name, 'change the plan') || $flexible && str_contains($name, 'begin')) {
                $all["{$name}, classic"] = fn (Story $story) => $tell($story, ['billing_mode' => ['type' => 'classic']]);
            }
        }

        return $all;
    }

    private static function latest(Story $story, Subscription $subscription): string
    {
        return (string) $story->stripe->subscriptions->retrieve($subscription->id)->latest_invoice;
    }

    /**
     * Stripe gave up the second invoice, and then the customer has a card that works.
     *
     * @param  Closure(Story, Subscription): void  $tell
     * @return Closure(Story, array<string, mixed>): void
     */
    private static function story(Closure $tell, string $card = 'pm_card_visa'): Closure
    {
        return function (Story $story, array $params) use ($tell, $card): void {
            $stripe = $story->stripe;
            $story->inTheFake(fn (StripeFake $fake) => $fake->afterLastRetry('unpaid'));
            $customer = $story->customer(hasClock: true, isClockOfBoth: true);
            $price = $stripe->prices->create(['currency' => 'usd', 'unit_amount' => 1000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'stripe-fake contract test']])->id;
            $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]]] + $params);
            $story->chooseCard('pm_card_chargeCustomerFail');
            $story->retriesFail($subscription->id);
            PlanStories::look($story, 'given up', $subscription->id);
            $story->chooseCard($card);
            $tell($story, $stripe->subscriptions->retrieve($subscription->id));
        };
    }
}
