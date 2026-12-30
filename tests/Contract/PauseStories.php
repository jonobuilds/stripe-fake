<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\SubscriptionTimes;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Subscription;

/** Stories about subscriptions that pause, that end on a date, that send invoices and that choose the day of their billing. */
final class PauseStories
{
    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [...self::collections(), ...self::resuming(), ...self::dates(), ...self::invoices()];
    }

    /** @return array<string, Closure(Story): void> */
    private static function collections(): array
    {
        $stories = [];
        foreach (['void', 'keep_as_draft', 'mark_uncollectible'] as $behaviour) {
            $stories["pause the collection with {$behaviour}"] = self::story(function (Story $story, Subscription $subscription) use ($behaviour) {
                $subscriptions = $story->stripe->subscriptions;
                $story->tell('paused', fn () => $subscriptions->update($subscription->id, ['pause_collection' => ['behavior' => $behaviour]]));
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->renews());
                PlanStories::look($story, 'renewed', $subscription->id);
                $story->tell('goes on', fn () => $subscriptions->update($subscription->id, ['pause_collection' => '']));
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->renews());
                PlanStories::look($story, 'renewed again', $subscription->id);
            });
        }

        return $stories + [
            'pause the collection until a day' => self::story(function (Story $story, Subscription $subscription) {
                $subscriptions = $story->stripe->subscriptions;
                $end = $subscription->items->data[0]->current_period_end ?? $subscription->current_period_end;
                $story->tell('paused', fn () => $subscriptions->update($subscription->id, ['pause_collection' => ['behavior' => 'void', 'resumes_at' => $end + 5 * 86400]]));
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->renews());
                PlanStories::look($story, 'renewed', $subscription->id);
                $story->daysPass(6, $subscription->id);
                PlanStories::look($story, 'after that day', $subscription->id);
            }),
            'pause with mistakes' => self::story(function (Story $story, Subscription $subscription) {
                foreach ([
                    'no behaviour' => ['pause_collection' => ['resumes_at' => time() + 86400 * 40]],
                    'unknown behaviour' => ['pause_collection' => ['behavior' => 'maybe']],
                    'in the past' => ['pause_collection' => ['behavior' => 'void', 'resumes_at' => time() - 86400]],
                ] as $name => $params) {
                    $story->tell($name, fn () => $story->stripe->subscriptions->update($subscription->id, $params));
                }
                $story->tell('resume an active one', fn () => $story->stripe->subscriptions->resume($subscription->id));
                $story->tell('resume an unknown one', fn () => $story->stripe->subscriptions->resume('sub_doesNotExist'));
            }),
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function resuming(): array
    {
        $stories = [];
        foreach ([
            'resume' => ['pm_card_visa', []],
            'resume without a card' => [null, []],
            'resume with a card that is declined' => ['pm_card_chargeCustomerFail', []],
            'resume with a card that needs authentication' => ['pm_card_authenticationRequired', []],
            'resume from now' => ['pm_card_visa', ['now', 'none']],
            'resume with the same days' => ['pm_card_visa', ['unchanged', 'create_prorations']],
            'resume with the same days and an invoice' => ['pm_card_visa', ['unchanged', 'always_invoice']],
        ] as $name => [$card, $how]) {
            $stories[$name] = function (Story $story) use ($card, $how): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null, hasClock: true);
                $id = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)]], 'trial_period_days' => 7, 'trial_settings' => ['end_behavior' => ['missing_payment_method' => 'pause']]])->id;
                $story->periodEnds($id, fn (SubscriptionTimes $times) => $times->trialEnds(), hoursLater: 0);
                PlanStories::look($story, 'paused', $id);
                $story->daysPass(1, $id);
                if ($card !== null) {
                    $story->chooseCard($card);
                }
                $anchor = $how === [] ? [] : ['billing_cycle_anchor' => Version::isBefore('2026-09-30.endive') ? $how[0] : ['type' => $how[0]], 'proration_behavior' => $how[1]];
                $story->tell('resumed', fn () => $stripe->subscriptions->resume($id, $anchor));
                PlanStories::look($story, 'after that', $id);
                $setup = $stripe->subscriptions->retrieve($id)->pending_setup_intent;
                $story->tell('setup', fn () => $setup === null ? null : $stripe->setupIntents->retrieve((string) $setup));
                if ($card === 'pm_card_visa') {
                    $latest = (string) $stripe->subscriptions->retrieve($id)->latest_invoice;
                    $story->tell('paid', fn () => $stripe->invoices->pay($latest));
                    PlanStories::look($story, 'paid', $id);
                }
            };
        }

        return $stories + ['resume from a day' => function (Story $story): void {
            $stripe = $story->stripe;
            $customer = $story->customer(null, hasClock: true);
            $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)], ['price' => SubscriptionScenarios::price($stripe, ['unit_amount' => 3000])]], 'trial_period_days' => 7, 'trial_settings' => ['end_behavior' => ['missing_payment_method' => 'pause']]]);
            $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->trialEnds(), hoursLater: 0);
            $story->daysPass(6, $subscription->id);
            $story->chooseCard('pm_card_visa');
            $anchor = fn (string $type): array => ['billing_cycle_anchor' => Version::isBefore('2026-09-30.endive') ? $type : ['type' => $type]];
            foreach (['from now' => [9, 'now'], 'before the pause' => [6, 'unchanged'], 'after the period' => [50, 'unchanged']] as $name => [$day, $type]) {
                $story->tell($name, fn () => $stripe->subscriptions->resume($subscription->id, $anchor($type) + ['proration_date' => $subscription->start_date + $day * 86400]));
            }
            $story->tell('resumed', fn () => $stripe->subscriptions->resume($subscription->id, $anchor('unchanged') + ['proration_date' => $subscription->start_date + 9 * 86400]));
            PlanStories::look($story, 'after that', $subscription->id);
        }, 'change a paused subscription' => function (Story $story): void {
            $stripe = $story->stripe;
            $customer = $story->customer(null, hasClock: true);
            $price = SubscriptionScenarios::price($stripe);
            $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'trial_period_days' => 7, 'trial_settings' => ['end_behavior' => ['missing_payment_method' => 'pause']]]);
            $id = $subscription->id;
            $item = $subscription->items->data[0]->id;
            $story->periodEnds($id, fn (SubscriptionTimes $times) => $times->trialEnds(), hoursLater: 0);
            $change = ['items' => [['id' => $item, 'price' => SubscriptionScenarios::price($stripe, ['unit_amount' => 3000]), 'quantity' => 2]]];
            foreach (['proration_behavior' => 'none', 'trial_end' => time() + 86400 * 30, 'cancel_at_period_end' => true] as $name => $value) {
                $story->tell("with {$name}", fn () => $stripe->subscriptions->update($id, [$name => $value] + $change));
            }
            $story->tell('from now', fn () => $stripe->subscriptions->update($id, $change + ['billing_cycle_anchor' => Version::isBefore('2026-09-30.endive') ? 'now' : ['type' => 'now']]));
            $story->tell('dearer', fn () => $stripe->subscriptions->update($id, $change));
            $added = $story->tell('one more', fn () => $stripe->subscriptionItems->create(['subscription' => $id, 'price' => $price]));
            $story->tell('more of it', fn () => $stripe->subscriptionItems->update($added->id, ['quantity' => 3]));
            $story->tell('prorated', fn () => $stripe->subscriptionItems->update($added->id, ['quantity' => 4, 'proration_behavior' => 'always_invoice']));
            $story->tell('taken away', fn () => $stripe->subscriptionItems->delete($added->id));
            PlanStories::look($story, 'after that', $id);
            $story->chooseCard('pm_card_visa');
            $story->tell('resumed', fn () => $stripe->subscriptions->resume($id));
            PlanStories::look($story, 'resumed', $id);
        }, 'cancel after a trial while items wait' => self::itemsWait(2000), 'cancel after a trial while a credit waits' => self::itemsWait(-2000), 'resume and do not pay' => function (Story $story): void {
            $stripe = $story->stripe;
            $customer = $story->customer(null, hasClock: true);
            $id = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)]], 'trial_period_days' => 7, 'trial_settings' => ['end_behavior' => ['missing_payment_method' => 'pause']]])->id;
            $story->periodEnds($id, fn (SubscriptionTimes $times) => $times->trialEnds(), hoursLater: 0);
            $story->tell('resumed', fn () => $stripe->subscriptions->resume($id));
            $story->daysPass(1, $id, fn (SubscriptionTimes $times) => $times->expires());
            PlanStories::look($story, 'after a day', $id);
        }];
    }

    /**
     * A trial ends without a card, and with it the subscription.
     *
     * @return Closure(Story): void
     */
    private static function itemsWait(int $amount): Closure
    {
        return function (Story $story) use ($amount): void {
            $stripe = $story->stripe;
            $customer = $story->customer(null, hasClock: true);
            $id = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)]], 'trial_period_days' => 7, 'trial_settings' => ['end_behavior' => ['missing_payment_method' => 'cancel']]])->id;
            $stripe->invoiceItems->create(['customer' => $customer, 'currency' => 'gbp', 'amount' => 700]);
            $stripe->invoiceItems->create(['customer' => $customer, 'subscription' => $id, 'currency' => 'gbp', 'amount' => $amount]);
            $story->periodEnds($id, fn (SubscriptionTimes $times) => $times->trialEnds());
            PlanStories::look($story, 'after the trial', $id);
            $story->tell('invoices', fn () => $stripe->invoices->all(['customer' => $customer]));
        };
    }

    /** @return array<string, Closure(Story): void> */
    private static function dates(): array
    {
        $stories = [];
        foreach (['create_prorations', 'none'] as $how) {
            $stories["bill on another day with {$how}"] = function (Story $story) use ($how): void {
                $customer = $story->customer(hasClock: true);
                $anchor = time() + 10 * 86400;
                $id = $story->tell('created', fn () => $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($story->stripe)]], 'billing_cycle_anchor' => $anchor, 'proration_behavior' => $how]))->id;
                PlanStories::look($story, 'at first', $id);
                $story->periodEnds($id, fn (SubscriptionTimes $times) => $times->renews());
                PlanStories::look($story, 'renewed', $id);
            };
        }

        foreach ([
            'begin in the past' => ['backdate_start_date' => -10],
            'begin more than a month ago' => ['backdate_start_date' => -40],
            'begin in the past without an invoice' => ['backdate_start_date' => -10, 'proration_behavior' => 'none'],
            'begin in the past and bill on another day' => ['backdate_start_date' => -10, 'billing_cycle_anchor' => 5],
            'bill on another day with two of them' => ['billing_cycle_anchor' => 10, 'quantity' => 2],
            'bill on another day with a coupon' => ['billing_cycle_anchor' => 10, 'coupon' => 50],
            'bill on another day with a coupon for one invoice' => ['billing_cycle_anchor' => 10, 'coupon' => 50, 'duration' => 'once'],
            'bill on another day with a fee' => ['billing_cycle_anchor' => 10, 'fee' => 1500],
            'bill on another day with a fee and nothing before' => ['billing_cycle_anchor' => 10, 'fee' => 1500, 'proration_behavior' => 'none'],
        ] + (Version::isBefore('2023-10-16') ? [] : ['bill on the first of the month' => ['billing_cycle_anchor_config' => ['day_of_month' => 1]], 'bill on a day and time' => ['billing_cycle_anchor_config' => ['day_of_month' => 31, 'hour' => (int) gmdate('G', time()), 'minute' => (int) gmdate('i', time()), 'second' => 0]]]) as $name => $params) {
            $stories[$name] = function (Story $story) use ($params): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $item = ['price' => SubscriptionScenarios::price($stripe), 'quantity' => $params['quantity'] ?? 1];
                if (isset($params['coupon'])) {
                    $coupon = $story->coupon(['percent_off' => 50, 'duration' => $params['duration'] ?? 'forever']);
                    $params['discounts'] = [['coupon' => $coupon]];
                    if (Version::isBefore('2025-03-31.basil')) {
                        $params['coupon'] = $coupon;
                        unset($params['discounts']);
                    } else {
                        unset($params['coupon']);
                    }
                }
                if (isset($params['fee'])) {
                    $params['add_invoice_items'] = [['price' => $stripe->prices->create(['currency' => 'gbp', 'unit_amount' => $params['fee'], 'product_data' => ['name' => CatalogueScenarios::NAME]])->id]];
                }
                unset($params['quantity'], $params['duration'], $params['fee']);
                $params = array_map(fn (mixed $value): mixed => is_int($value) ? time() + $value * 86400 : $value, $params);
                $id = $story->tell('created', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [$item]] + $params))->id;
                PlanStories::look($story, 'at first', $id);
                $own = $stripe->subscriptions->retrieve($id)->items->data[0]->id;
                $story->tell('dearer', fn () => $stripe->subscriptions->update($id, ['items' => [['id' => $own, 'price' => SubscriptionScenarios::price($stripe, ['unit_amount' => 3000])]]]));
                PlanStories::look($story, 'after that', $id);
                $story->periodEnds($id, fn (SubscriptionTimes $times) => $times->renews());
                PlanStories::look($story, 'renewed', $id);
            };
        }

        return $stories + [
            'end on a day' => self::story(function (Story $story, Subscription $subscription) {
                $subscriptions = $story->stripe->subscriptions;
                $end = $subscription->items->data[0]->current_period_end ?? $subscription->current_period_end;
                $story->tell('later', fn () => $subscriptions->update($subscription->id, ['cancel_at' => $end + 5 * 86400]));
                $story->tell('never', fn () => $subscriptions->update($subscription->id, ['cancel_at' => '']));
                $story->tell('with prorations', fn () => $subscriptions->update($subscription->id, ['cancel_at' => $end - 5 * 86400]));
                PlanStories::look($story, 'after that', $subscription->id);
                $story->tell('not prorated', fn () => $subscriptions->update($subscription->id, ['cancel_at' => $end - 3 * 86400, 'proration_behavior' => 'none']));
                $story->tell('a bit later', fn () => $subscriptions->update($subscription->id, ['cancel_at' => $end - 86400]));
                $story->tell('never after that', fn () => $subscriptions->update($subscription->id, ['cancel_at' => '']));
                $story->tell('waiting', fn () => $story->stripe->invoiceItems->all(['customer' => (string) $subscription->customer, 'pending' => true]));
                $story->tell('in the past', fn () => $subscriptions->update($subscription->id, ['cancel_at' => time() - 86400]));
                $story->tell('both', fn () => $subscriptions->update($subscription->id, ['cancel_at' => $end + 86400, 'cancel_at_period_end' => true]));
            }),
            'end in the first month' => function (Story $story): void {
                foreach (['create_prorations', 'none'] as $how) {
                    $customer = $story->customer(hasClock: true);
                    $id = $story->tell("created with {$how}", fn () => $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($story->stripe)]], 'cancel_at' => time() + 10 * 86400, 'proration_behavior' => $how]))->id;
                    PlanStories::look($story, "with {$how}", $id);
                }
            },
            'end on a day from the start' => function (Story $story): void {
                $customer = $story->customer(hasClock: true);
                $id = $story->tell('created', fn () => $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($story->stripe)]], 'cancel_at' => time() + 45 * 86400, 'proration_behavior' => 'none']))->id;
                $story->periodEnds($id, fn (SubscriptionTimes $times) => $times->renews());
                PlanStories::look($story, 'renewed', $id);
                $story->daysPass(20, $id, fn (SubscriptionTimes $times) => $times->ends());
                PlanStories::look($story, 'ended', $id);
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function invoices(): array
    {
        return [
            'send invoices' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null, hasClock: true);
                $subscription = $story->tell('created', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)]], 'collection_method' => 'send_invoice', 'days_until_due' => 14]));
                PlanStories::look($story, 'at first', $subscription->id);
                $story->tell('sent', fn () => $stripe->invoices->sendInvoice((string) $subscription->latest_invoice));
                $story->tell('paid', fn () => $stripe->invoices->pay((string) $subscription->latest_invoice, ['paid_out_of_band' => true]));
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->renews());
                PlanStories::look($story, 'renewed', $subscription->id);
            },
            'send invoices from now on' => self::story(function (Story $story, Subscription $subscription) {
                $subscriptions = $story->stripe->subscriptions;
                $story->tell('without days', fn () => $subscriptions->update($subscription->id, ['collection_method' => 'send_invoice']));
                $story->tell('changed', fn () => $subscriptions->update($subscription->id, ['collection_method' => 'send_invoice', 'days_until_due' => 7]));
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->renews());
                PlanStories::look($story, 'renewed', $subscription->id);
                $story->tell('charged again', fn () => $subscriptions->update($subscription->id, ['collection_method' => 'charge_automatically']));
            }),
            'change the plan while sending invoices' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)]], 'collection_method' => 'send_invoice', 'days_until_due' => 14]);
                $story->daysPass(10, $subscription->id);
                PlanStories::look($story, 'after ten days', $subscription->id);
                $item = $subscription->items->data[0]->id;
                $story->tell('dearer', fn () => $stripe->subscriptions->update($subscription->id, ['items' => [['id' => $item, 'price' => SubscriptionScenarios::price($stripe, ['unit_amount' => 3000])]], 'proration_behavior' => 'always_invoice']));
                PlanStories::look($story, 'after that', $subscription->id);
                $story->tell('canceled', fn () => $stripe->subscriptions->cancel($subscription->id));
                PlanStories::look($story, 'in the end', $subscription->id);
            },
            'pay a sent invoice too late' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null, hasClock: true);
                $id = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)]], 'collection_method' => 'send_invoice', 'days_until_due' => 5])->id;
                $story->daysPass(6, $id);
                PlanStories::look($story, 'after six days', $id);
                $story->tell('paid', fn () => $stripe->invoices->pay((string) $stripe->subscriptions->retrieve($id)->latest_invoice, ['paid_out_of_band' => true]));
                PlanStories::look($story, 'paid', $id);
            },
            'try before sending invoices' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null, hasClock: true);
                $id = $story->tell('created', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)]], 'collection_method' => 'send_invoice', 'days_until_due' => 14, 'trial_period_days' => 7]))->id;
                PlanStories::look($story, 'at first', $id);
                $story->periodEnds($id, fn (SubscriptionTimes $times) => $times->trialEnds());
                PlanStories::look($story, 'after the trial', $id);
            },
            'send invoices with mistakes' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $items = ['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)]]];
                $story->tell('without days', fn () => $stripe->subscriptions->create($items + ['collection_method' => 'send_invoice']));
                $story->tell('days without invoices', fn () => $stripe->subscriptions->create($items + ['days_until_due' => 5]));
                $story->tell('anchor in the past', fn () => $stripe->subscriptions->create($items + ['billing_cycle_anchor' => time() - 86400]));
                $story->tell('anchor too late', fn () => $stripe->subscriptions->create($items + ['billing_cycle_anchor' => time() + 86400 * 60]));
                $story->tell('begins later', fn () => $stripe->subscriptions->create($items + ['backdate_start_date' => time() + 86400]));
                $story->tell('ends before it begins', fn () => $stripe->subscriptions->create($items + ['cancel_at' => time() - 86400]));
            },
        ];
    }

    /**
     * A subscription of which ten days have gone by.
     *
     * @param  Closure(Story, Subscription): mixed  $then
     * @return Closure(Story): void
     */
    private static function story(Closure $then): Closure
    {
        return function (Story $story) use ($then): void {
            $customer = $story->customer(hasClock: true);
            $subscription = $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($story->stripe)]]]);
            $story->daysPass(10, $subscription->id);
            $then($story, $subscription);
        };
    }
}
