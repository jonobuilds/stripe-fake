<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use Stripe\StripeClient;
use Stripe\Subscription;
use Stripe\Util\ApiVersion;

/** Stories about changes of a plan, which Stripe prorates. */
final class PlanStories
{
    private const NOW = ['proration_behavior' => 'always_invoice'];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        $stories = [];
        foreach ([
            'to a dearer plan' => ['price' => ['unit_amount' => 2000]],
            'to a cheaper plan' => ['price' => ['unit_amount' => 300]],
            'to a free plan' => ['price' => ['unit_amount' => 0]],
            'to three' => ['quantity' => 3],
            'to none' => ['quantity' => 0],
            'to a yearly plan' => ['price' => ['unit_amount' => 9000, 'recurring' => ['interval' => 'year']]],
        ] as $name => $item) {
            foreach (['create_prorations', 'always_invoice', 'none'] as $how) {
                $stories["change {$name} with {$how}"] = self::story([], fn (Story $story, Subscription $subscription) => self::change($story, 'changed', $subscription, $item, ['proration_behavior' => $how]));
            }
        }

        return [...$stories, ...self::chains(), ...self::problems(), ...self::trials(), ...self::endings(), ...self::previews()];
    }

    /** @return array<string, Closure(Story): void> */
    private static function chains(): array
    {
        return [
            'change twice, then renew' => self::story([], function (Story $story, Subscription $subscription) {
                self::change($story, 'dearer', $subscription, ['price' => ['unit_amount' => 2000]]);
                self::change($story, 'cheaper', $subscription, ['price' => ['unit_amount' => 500]]);
                $story->periodEnds($subscription->id, fn ($times) => $times->renews());
                self::look($story, 'renewed', $subscription->id);
            }),
            'wait with one change and pay the next' => self::story([], function (Story $story, Subscription $subscription) {
                self::change($story, 'waits', $subscription, ['quantity' => 2]);
                self::change($story, 'paid', $subscription, ['quantity' => 5], self::NOW);
            }),
            'change from a free plan' => self::story([['price' => ['unit_amount' => 0]]], fn (Story $story, Subscription $subscription) => self::change($story, 'changed', $subscription, ['price' => ['unit_amount' => 2000]])),
            'upgrade that waits for its payment' => self::story([], function (Story $story, Subscription $subscription, string $customer) {
                $stripe = $story->stripe;
                $wait = self::NOW + ['payment_behavior' => 'pending_if_incomplete'];
                self::pays($story, $customer, 'pm_card_chargeCustomerFail');
                self::change($story, 'declined', $subscription, ['price' => ['unit_amount' => 3000]], $wait);
                $story->tell('something else', fn () => $stripe->subscriptions->update($subscription->id, ['metadata' => ['a' => 'b']]));
                self::change($story, 'another way', $subscription, ['quantity' => 2], ['proration_behavior' => 'none']);
                self::change($story, 'again', $subscription, ['price' => ['unit_amount' => 2000], 'quantity' => 2], $wait);
                self::pays($story, $customer, 'pm_card_visa');
                $story->tell('paid', fn () => $stripe->invoices->pay((string) $stripe->subscriptions->retrieve($subscription->id)->latest_invoice));
                self::look($story, 'after it was paid', $subscription->id);
            }),
            'upgrade that waits for the bank' => self::story([], function (Story $story, Subscription $subscription, string $customer) {
                $wait = self::NOW + ['payment_behavior' => 'pending_if_incomplete'];
                self::pays($story, $customer, 'pm_card_authenticationRequired');
                self::change($story, 'waits', $subscription, ['price' => ['unit_amount' => 3000]], $wait);
                $story->tell('void', fn () => $story->stripe->invoices->voidInvoice((string) $story->stripe->subscriptions->retrieve($subscription->id)->latest_invoice));
                self::look($story, 'after void', $subscription->id);
            }),
            'upgrade that nobody pays' => self::story([], function (Story $story, Subscription $subscription, string $customer) {
                self::pays($story, $customer, 'pm_card_chargeCustomerFail');
                self::change($story, 'declined', $subscription, ['price' => ['unit_amount' => 3000]], self::NOW + ['payment_behavior' => 'pending_if_incomplete']);
                $story->daysPass(1, $subscription->id, fn ($times) => $times->expires());
                self::look($story, 'a day later', $subscription->id);
            }),
            'upgrade that waits when the subscription is cancelled' => self::story([], function (Story $story, Subscription $subscription, string $customer) {
                self::pays($story, $customer, 'pm_card_chargeCustomerFail');
                self::change($story, 'declined', $subscription, ['price' => ['unit_amount' => 3000]], self::NOW + ['payment_behavior' => 'pending_if_incomplete']);
                $story->tell('cancelled', fn () => $story->stripe->subscriptions->cancel($subscription->id));
                self::look($story, 'after it was cancelled', $subscription->id);
            }),
            'upgrade that waits when its invoice is written off' => self::story([], function (Story $story, Subscription $subscription, string $customer) {
                self::pays($story, $customer, 'pm_card_chargeCustomerFail');
                self::change($story, 'declined', $subscription, ['price' => ['unit_amount' => 3000]], self::NOW + ['payment_behavior' => 'pending_if_incomplete']);
                $story->tell('written off', fn () => $story->stripe->invoices->markUncollectible((string) $story->stripe->subscriptions->retrieve($subscription->id)->latest_invoice));
                self::look($story, 'after it was written off', $subscription->id);
            }),
            'upgrade that waits when the period ends' => self::story([], function (Story $story, Subscription $subscription, string $customer) {
                self::pays($story, $customer, 'pm_card_chargeCustomerFail');
                self::change($story, 'declined', $subscription, ['price' => ['unit_amount' => 3000]], self::NOW + ['payment_behavior' => 'pending_if_incomplete']);
                self::pays($story, $customer, 'pm_card_visa');
                $story->periodEnds($subscription->id, fn ($times) => $times->renews());
                self::look($story, 'after the renewal', $subscription->id);
            }, ['billing_cycle_anchor' => time() + 252 * 3600]),
            'upgrade with a new period that waits' => self::story([], function (Story $story, Subscription $subscription, string $customer) {
                $stripe = $story->stripe;
                self::pays($story, $customer, 'pm_card_chargeCustomerFail');
                self::change($story, 'declined', $subscription, ['price' => ['unit_amount' => 9000, 'recurring' => ['interval' => 'year']]], self::NOW + ['payment_behavior' => 'pending_if_incomplete', 'billing_cycle_anchor' => self::isOld() ? 'now' : ['type' => 'now']]);
                self::pays($story, $customer, 'pm_card_visa');
                $story->tell('paid', fn () => $stripe->invoices->pay((string) $stripe->subscriptions->retrieve($subscription->id)->latest_invoice));
                self::look($story, 'after it was paid', $subscription->id);
            }),
            'change the quantity, then the price' => self::story([], function (Story $story, Subscription $subscription) {
                self::change($story, 'three', $subscription, ['quantity' => 3], ['proration_behavior' => 'none']);
                self::change($story, 'dearer', $subscription, ['price' => ['unit_amount' => 2000]], ['proration_behavior' => 'none']);
            }),
            'start the period again' => self::story([], function (Story $story, Subscription $subscription) {
                $anchor = ['billing_cycle_anchor' => self::isOld() ? 'now' : ['type' => 'now']];
                $story->tell('restarted', fn () => $story->stripe->subscriptions->update($subscription->id, $anchor));
                self::look($story, 'after', $subscription->id);
                self::change($story, 'with a dearer plan', $subscription, ['price' => ['unit_amount' => 2000]], $anchor);
            }),
            'add and remove items' => self::story([], function (Story $story, Subscription $subscription) {
                $stripe = $story->stripe;
                $extra = SubscriptionScenarios::price($stripe, ['unit_amount' => 500]);
                $item = $story->tell('added', fn () => $stripe->subscriptionItems->create(['subscription' => $subscription->id, 'price' => $extra, 'quantity' => 2, 'metadata' => ['a' => 'b']]));
                $story->tell('all', fn () => $stripe->subscriptionItems->all(['subscription' => $subscription->id]));
                $story->tell('changed', fn () => $stripe->subscriptionItems->update($item->id, ['quantity' => 4, 'metadata' => ['c' => 'd']]));
                $story->tell('found', fn () => $stripe->subscriptionItems->retrieve($item->id));
                $story->tell('removed', fn () => $stripe->subscriptionItems->delete($item->id));
                $story->tell('the last one', fn () => $stripe->subscriptionItems->delete($subscription->items->data[0]->id));
                self::look($story, 'after', $subscription->id);
            }),
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function problems(): array
    {
        $stories = [];
        foreach (['pm_card_chargeCustomerFail', 'pm_card_authenticationRequired', null] as $card) {
            foreach (['allow_incomplete', 'default_incomplete', 'error_if_incomplete'] as $payment) {
                $stories['pay the difference with '.($card ?? 'no card')." and {$payment}"] = self::story([], function (Story $story, Subscription $subscription, string $customer) use ($card, $payment) {
                    $card === null
                        ? $story->stripe->paymentMethods->detach((string) $story->stripe->customers->retrieve($customer)->invoice_settings->default_payment_method)
                        : $story->chooseCard($card);
                    self::change($story, 'changed', $subscription, ['price' => ['unit_amount' => 2000]], self::NOW + ['payment_behavior' => $payment]);
                });
            }
        }

        return $stories + [
            'change with mistakes' => self::story([], function (Story $story, Subscription $subscription) {
                $stripe = $story->stripe;
                $id = $subscription->items->data[0]->id;
                $same = (string) $subscription->items->data[0]->price->id;
                $dollars = SubscriptionScenarios::price($stripe, ['currency' => 'usd']);
                $once = $stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 100, 'product_data' => ['name' => CatalogueScenarios::NAME]])->id;
                foreach ([
                    'last one' => ['items' => [['id' => $id, 'deleted' => true]]],
                    'unknown item' => ['items' => [['id' => 'si_doesNotExist', 'quantity' => 2]]],
                    'same price' => ['items' => [['price' => $same]]],
                    'unknown price' => ['items' => [['id' => $id, 'price' => 'price_doesNotExist']]],
                    'other currency' => ['items' => [['id' => $id, 'price' => $dollars]]],
                    'price for one payment' => ['items' => [['id' => $id, 'price' => $once]]],
                    'no price' => ['items' => [['quantity' => 2]]],
                    'negative' => ['items' => [['id' => $id, 'quantity' => -1]]],
                    'empty' => ['items' => ''],
                    'behaviour' => ['proration_behavior' => 'maybe'],
                    'payment' => ['payment_behavior' => 'maybe'],
                    'too early' => ['items' => [['id' => $id, 'quantity' => 2]], 'proration_date' => time() - 86400],
                    'too late' => ['items' => [['id' => $id, 'quantity' => 2]], 'proration_date' => time() + 86400 * 60],
                ] as $name => $params) {
                    $story->tell($name, fn () => $stripe->subscriptions->update($subscription->id, $params));
                }
                $story->tell('item without a price', fn () => $stripe->subscriptionItems->create(['subscription' => $subscription->id]));
                $story->tell('item without a subscription', fn () => $stripe->subscriptionItems->create(['price' => $same]));
                $story->tell('list without a subscription', fn () => $stripe->subscriptionItems->all());
                $story->tell('item that is not there', fn () => $stripe->subscriptionItems->retrieve('si_doesNotExist'));
            }),
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function trials(): array
    {
        $trial = ['trial_period_days' => 30];

        return [
            'change the plan in a trial' => self::story([], fn (Story $story, Subscription $subscription) => self::change($story, 'changed', $subscription, ['price' => ['unit_amount' => 2000]]), $trial),
            'end a trial now' => self::story([], function (Story $story, Subscription $subscription) {
                $story->tell('ended', fn () => $story->stripe->subscriptions->update($subscription->id, ['trial_end' => 'now']));
                self::look($story, 'after', $subscription->id);
            }, $trial),
            'make a trial longer' => self::story([], function (Story $story, Subscription $subscription) {
                $story->tell('longer', fn () => $story->stripe->subscriptions->update($subscription->id, ['trial_end' => $subscription->trial_end + 10 * 86400]));
                self::look($story, 'after', $subscription->id);
            }, $trial),
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function endings(): array
    {
        $stories = [];
        foreach (['prorate' => ['prorate' => true], 'invoice now' => ['invoice_now' => true], 'prorate and invoice now' => ['prorate' => true, 'invoice_now' => true]] as $name => $params) {
            $stories["cancel with {$name}"] = self::story([], function (Story $story, Subscription $subscription) use ($params) {
                $story->tell('canceled', fn () => $story->stripe->subscriptions->cancel($subscription->id, $params));
                self::look($story, 'after', $subscription->id);
            });
        }

        return $stories;
    }

    /** @return array<string, Closure(Story): void> */
    private static function previews(): array
    {
        return ['preview' => self::story([], function (Story $story, Subscription $subscription) {
            $item = $subscription->items->data[0]->id;
            $price = SubscriptionScenarios::price($story->stripe, ['unit_amount' => 2000]);
            $story->tell('next', fn () => self::preview($story->stripe, ['subscription' => $subscription->id]));
            $story->tell('changed', fn () => self::preview($story->stripe, ['subscription' => $subscription->id], ['items' => [['id' => $item, 'price' => $price]]]));
            $story->tell('changed and paid now', fn () => self::preview($story->stripe, ['subscription' => $subscription->id], ['items' => [['id' => $item, 'price' => $price]]] + self::NOW));
            $story->tell('new', fn () => self::preview($story->stripe, ['customer' => (string) $subscription->customer], ['items' => [['price' => $price, 'quantity' => 2]]]));
            $story->tell('unknown', fn () => self::preview($story->stripe, ['subscription' => 'sub_doesNotExist']));
            $story->stripe->subscriptions->update($subscription->id, ['cancel_at_period_end' => true]);
            $story->tell('ending', fn () => self::preview($story->stripe, ['subscription' => $subscription->id]));
        })];
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $change
     */
    private static function preview(StripeClient $stripe, array $params, array $change = []): mixed
    {
        return self::isOld()
            ? $stripe->invoices->upcoming($params + array_combine(array_map(fn (string $name): string => "subscription_{$name}", array_keys($change)), $change))
            : $stripe->invoices->createPreview($params + ($change === [] ? [] : ['subscription_details' => $change]));
    }

    /**
     * A subscription of which ten days have gone by.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  Closure(Story, Subscription, string): mixed  $then
     * @param  array<string, mixed>  $extra
     * @return Closure(Story): void
     */
    private static function story(array $items, Closure $then, array $extra = []): Closure
    {
        return function (Story $story) use ($items, $then, $extra): void {
            $customer = $story->customer(hasClock: true);
            $items = array_map(fn (array $item): array => ['price' => SubscriptionScenarios::price($story->stripe, $item['price'])] + $item, $items === [] ? [['price' => []]] : $items);
            $subscription = $story->stripe->subscriptions->create(['customer' => $customer, 'items' => $items] + $extra);
            $story->daysPass(10, $subscription->id);
            $then($story, $subscription, $customer);
        };
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $extra
     */
    private static function change(Story $story, string $step, Subscription $subscription, array $item, array $extra = []): void
    {
        if (isset($item['price'])) {
            $item['price'] = SubscriptionScenarios::price($story->stripe, $item['price']);
        }
        $story->tell($step, fn () => $story->stripe->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id] + $item]] + $extra));
        self::look($story, "after {$step}", $subscription->id);
    }

    /** The subscription, its latest invoice, what waits for the next one and the customer. */
    public static function look(Story $story, string $step, string $id): void
    {
        $stripe = $story->stripe;
        $subscription = $stripe->subscriptions->retrieve($id);
        $story->tell("{$step}: subscription", fn () => $subscription);
        if ($subscription->latest_invoice !== null) {
            $story->tell("{$step}: invoice", fn () => $stripe->invoices->retrieve((string) $subscription->latest_invoice));
        }
        $story->tell("{$step}: payment", function () use ($stripe, $subscription) {
            $payment = $subscription->latest_invoice === null ? null : SubscriptionScenarios::payment($stripe, $subscription);

            return $payment === null ? null : $stripe->paymentIntents->retrieve($payment);
        });
        $story->tell("{$step}: waiting", fn () => $stripe->invoiceItems->all(['customer' => (string) $subscription->customer, 'pending' => true]));
        $story->tell("{$step}: customer", fn () => $stripe->customers->retrieve((string) $subscription->customer));
    }

    /** From now on the customer pays with another card. */
    private static function pays(Story $story, string $customer, string $card): void
    {
        $id = $story->stripe->paymentMethods->attach($card, ['customer' => $customer])->id;
        $story->stripe->customers->update($customer, ['invoice_settings' => ['default_payment_method' => $id]]);
    }

    private static function isOld(): bool
    {
        return ApiVersion::CURRENT === '2023-08-16';
    }
}
