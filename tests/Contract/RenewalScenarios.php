<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\SubscriptionTimes;
use Stripe\StripeClient;

/** The scenarios in which time passes for a subscription. */
final class RenewalScenarios
{
    private const SAVE = ['payment_settings' => ['save_default_payment_method' => 'on_subscription']];

    /** @return array<string, Closure(StripeClient, StripeFake|null): array<string, mixed>> */
    public static function all(): array
    {
        $scenarios = [];
        foreach (['pm_card_chargeCustomerFail', 'pm_card_authenticationRequired', 'pm_card_authenticationRequiredOnSetup', 'pm_card_authenticationRequiredSetupForOffSession', 'pm_card_threeDSecure2Required'] as $card) {
            $scenarios["renew with {$card}"] = self::for('pm_card_visa', [], function (StripeClient $stripe, Clock $clock, string $id) use ($card) {
                $clock->chooseCard($card);

                return ['renewed' => self::renew($stripe, $clock, $id)];
            });
            $scenarios["try again with {$card}"] = self::for('pm_card_visa', [], function (StripeClient $stripe, Clock $clock, string $id) use ($card) {
                $clock->chooseCard('pm_card_chargeCustomerFail');
                self::renew($stripe, $clock, $id);
                $clock->chooseCard($card);
                $clock->nextAttempt($id, fn (SubscriptionTimes $times) => $times->retries());

                return ['tried' => self::view($stripe, $id)];
            });
        }

        return [...$scenarios, ...self::renewals(), ...self::recoveries(), ...self::trials(), ...self::endings()];
    }

    /** @return array<string, Closure(StripeClient, StripeFake|null): array<string, mixed>> */
    private static function renewals(): array
    {
        return [
            'renew twice' => self::for('pm_card_visa', [], fn (StripeClient $stripe, Clock $clock, string $id) => [
                'first' => self::renew($stripe, $clock, $id),
                'second' => self::renew($stripe, $clock, $id),
            ]),
            'renew with details that changed' => self::for('pm_card_visa', self::SAVE + ['metadata' => ['a' => 'b']], function (StripeClient $stripe, Clock $clock, string $id) {
                $stripe->customers->update($clock->customer, ['name' => 'Alex', 'phone' => '1']);
                $stripe->subscriptions->update($id, ['metadata' => ['c' => 'd'], 'description' => 'Plan']);

                return ['renewed' => self::renew($stripe, $clock, $id)];
            }),
            'renew several prices' => self::for('pm_card_visa', ['items' => [['price' => ['unit_amount' => 1000], 'quantity' => 3], ['price' => ['unit_amount_decimal' => '10.5']]]], fn (StripeClient $stripe, Clock $clock, string $id) => [
                'renewed' => self::renew($stripe, $clock, $id),
            ]),
            'renew without a card' => self::for('pm_card_visa', [], function (StripeClient $stripe, Clock $clock, string $id) {
                $stripe->paymentMethods->detach((string) $stripe->customers->retrieve($clock->customer)->invoice_settings->default_payment_method);

                return ['renewed' => self::renew($stripe, $clock, $id)];
            }),
            'renew for free' => self::for('pm_card_visa', ['items' => [['price' => ['unit_amount' => 0]]]], fn (StripeClient $stripe, Clock $clock, string $id) => [
                'renewed' => self::renew($stripe, $clock, $id),
            ]),
            'renew for free with a setup that was left open' => self::for('pm_card_visa', ['items' => [['price' => ['unit_amount' => 0]]], 'payment_behavior' => 'default_incomplete'], fn (StripeClient $stripe, Clock $clock, string $id) => [
                'renewed' => self::renew($stripe, $clock, $id),
            ]),
        ];
    }

    /** @return array<string, Closure(StripeClient, StripeFake|null): array<string, mixed>> */
    private static function recoveries(): array
    {
        return [
            'pay after a renewal was declined' => self::for('pm_card_visa', self::SAVE, function (StripeClient $stripe, Clock $clock, string $id) {
                self::breakCard($stripe, $clock, $id);
                self::renew($stripe, $clock, $id);

                return self::payWith($stripe, $id, ['pm_card_visa_chargeDeclined', 'pm_card_authenticationRequired', 'pm_card_visa']);
            }),
            'pay after a renewal that needs authentication' => self::for('pm_card_visa', [], function (StripeClient $stripe, Clock $clock, string $id) {
                $clock->chooseCard('pm_card_authenticationRequired');
                self::renew($stripe, $clock, $id);

                return self::payWith($stripe, $id, ['pm_card_visa_chargeDeclined', 'pm_card_visa']);
            }),
            'pay with another card of the customer' => self::for('pm_card_visa', self::SAVE, function (StripeClient $stripe, Clock $clock, string $id) {
                self::breakCard($stripe, $clock, $id);
                self::renew($stripe, $clock, $id);

                return self::payWith($stripe, $id, [$stripe->paymentMethods->attach('pm_card_mastercard', ['customer' => $clock->customer])->id]);
            }),
            'try again with a new card of the subscription' => self::for('pm_card_visa', self::SAVE, function (StripeClient $stripe, Clock $clock, string $id) {
                self::breakCard($stripe, $clock, $id);
                self::renew($stripe, $clock, $id);
                $stripe->subscriptions->update($id, ['default_payment_method' => $stripe->paymentMethods->attach('pm_card_visa', ['customer' => $clock->customer])->id]);
                $clock->nextAttempt($id, fn (SubscriptionTimes $times) => $times->retries());

                return ['tried' => self::view($stripe, $id)];
            }),
            'pay the older of two open invoices first' => self::for('pm_card_visa', ['items' => [['price' => ['recurring' => ['interval' => 'day']]]]], function (StripeClient $stripe, Clock $clock, string $id) {
                $clock->chooseCard('pm_card_chargeCustomerFail');
                self::renew($stripe, $clock, $id);
                $older = (string) SubscriptionScenarios::payment($stripe, $stripe->subscriptions->retrieve($id));
                $seen = ['second' => self::renew($stripe, $clock, $id)];
                $stripe->paymentIntents->confirm($older, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://example.com']);

                return $seen + ['older' => self::view($stripe, $id)] + self::payWith($stripe, $id, ['pm_card_visa']);
            }),
        ];
    }

    /** @return array<string, Closure(StripeClient, StripeFake|null): array<string, mixed>> */
    private static function trials(): array
    {
        $end = fn (?string $card, array $extra = []) => self::for($card, $extra + ['trial_period_days' => 2], function (StripeClient $stripe, Clock $clock, string $id) {
            $clock->periodEnds($id, fn (SubscriptionTimes $times) => $times->trialEnds());

            return ['over' => self::view($stripe, $id)];
        });
        $without = fn (string $setting) => ['trial_settings' => ['end_behavior' => ['missing_payment_method' => $setting]]];

        return [
            'end a trial' => $end('pm_card_visa'),
            'end a trial, then renew' => self::for('pm_card_visa', ['trial_period_days' => 2], function (StripeClient $stripe, Clock $clock, string $id) {
                $clock->periodEnds($id, fn (SubscriptionTimes $times) => $times->trialEnds());

                return ['renewed' => self::renew($stripe, $clock, $id)];
            }),
            'end a trial with a card that is declined' => $end('pm_card_chargeCustomerFail'),
            'end a trial without a card' => $end(null),
            'end a trial without a card, and cancel' => $end(null, $without('cancel')),
            'end a trial without a card, and pause' => $end(null, $without('pause')),
            'end a trial with a card, set to pause' => $end('pm_card_visa', $without('pause')),
            'end a trial with a setup that was left open' => $end('pm_card_visa', ['payment_behavior' => 'default_incomplete']),
            'end a trial that was set to end' => $end('pm_card_visa', ['cancel_at_period_end' => true]),
        ];
    }

    /** @return array<string, Closure(StripeClient, StripeFake|null): array<string, mixed>> */
    private static function endings(): array
    {
        $expire = fn (?string $card, array $extra = []) => self::for($card, $extra, function (StripeClient $stripe, Clock $clock, string $id) {
            $clock->daysPass(1, $id, fn (SubscriptionTimes $times) => $times->expires());

            return ['expired' => self::view($stripe, $id)];
        });

        return [
            'let the first payment expire' => $expire(null, ['payment_behavior' => 'default_incomplete']),
            'let the first payment expire after a decline' => $expire('pm_card_chargeCustomerFail'),
            'let the first payment expire during authentication' => $expire('pm_card_authenticationRequired'),
            'cancel a past due subscription, then pay' => self::for('pm_card_visa', [], function (StripeClient $stripe, Clock $clock, string $id) {
                $clock->chooseCard('pm_card_chargeCustomerFail');
                self::renew($stripe, $clock, $id);
                $stripe->subscriptions->cancel($id);
                $canceled = SubscriptionScenarios::viewOnce($stripe, $id, fn () => ! $stripe->invoices->retrieve((string) $stripe->subscriptions->retrieve($id)->latest_invoice)->auto_advance);

                return ['canceled' => $canceled] + self::payWith($stripe, $id, ['pm_card_visa']);
            }),
            'end a past due subscription with its period' => self::for('pm_card_visa', ['items' => [['price' => ['recurring' => ['interval' => 'day']]]]], function (StripeClient $stripe, Clock $clock, string $id) {
                $clock->chooseCard('pm_card_chargeCustomerFail');
                self::renew($stripe, $clock, $id);
                $stripe->subscriptions->update($id, ['cancel_at_period_end' => true]);
                $clock->periodEnds($id, fn (SubscriptionTimes $times) => $times->ends());

                return ['over' => self::view($stripe, $id)];
            }),
            // The account of the contract tests cancels subscriptions after the last retry.
            'stop trying' => self::for('pm_card_visa', [], function (StripeClient $stripe, Clock $clock, string $id) {
                $clock->chooseCard('pm_card_chargeCustomerFail');
                self::renew($stripe, $clock, $id);
                $clock->daysPass(25, $id, fn (SubscriptionTimes $times) => $times->stopsRetrying('canceled'));
                $seen = self::view($stripe, $id);
                unset($seen['invoice']['attempt_count']); // Stripe has tried nine times by then.

                return ['over' => $seen];
            }, withEvents: false),
        ];
    }

    /**
     * Subscribes, runs the rest of a scenario and adds the events.
     *
     * @param  array<string, mixed>  $extra
     * @param  Closure(StripeClient, Clock, string): array<string, mixed>  $scenario
     * @return Closure(StripeClient, StripeFake|null): array<string, mixed>
     */
    private static function for(?string $card, array $extra, Closure $scenario, bool $withEvents = true): Closure
    {
        return function (StripeClient $stripe, ?StripeFake $fake) use ($card, $extra, $scenario, $withEvents): array {
            $clock = new Clock($stripe, $fake, $card);
            try {
                $items = array_map(fn (array $item): array => ['price' => SubscriptionScenarios::price($stripe, $item['price'])] + $item, $extra['items'] ?? [['price' => []]]);
                $id = $stripe->subscriptions->create(['customer' => $clock->customer, 'items' => $items] + $extra)->id;
                $seen = $scenario($stripe, $clock, $id);

                return $withEvents ? $seen + ['events' => $clock->events()] : $seen;
            } finally {
                $clock->delete();
            }
        };
    }

    /** The card of the subscription itself is now one that is declined. */
    private static function breakCard(StripeClient $stripe, Clock $clock, string $id): void
    {
        $stripe->subscriptions->update($id, ['default_payment_method' => $stripe->paymentMethods->attach('pm_card_chargeCustomerFail', ['customer' => $clock->customer])->id]);
    }

    /** @return array<string, mixed> */
    private static function renew(StripeClient $stripe, Clock $clock, string $id): array
    {
        $clock->periodEnds($id, fn (SubscriptionTimes $times) => $times->renews());

        return self::view($stripe, $id);
    }

    /**
     * @param  list<string>  $cards
     * @return array<string, mixed>
     */
    private static function payWith(StripeClient $stripe, string $id, array $cards): array
    {
        $payment = (string) SubscriptionScenarios::payment($stripe, $stripe->subscriptions->retrieve($id));
        $seen = [];
        foreach ($cards as $try => $card) {
            $seen["pay {$try}"] = Scenarios::observe(fn () => $stripe->paymentIntents->confirm($payment, ['payment_method' => $card, 'return_url' => 'https://example.com']));
            $seen["after {$try}"] = self::view($stripe, $id);
        }

        return $seen;
    }

    /** @return array<string, mixed> With some times that the other scenarios leave out. */
    private static function view(StripeClient $stripe, string $id): array
    {
        $subscription = $stripe->subscriptions->retrieve($id);
        $invoice = $stripe->invoices->retrieve((string) $subscription->latest_invoice);
        $hours = fn (?int $time, int $since): ?int => $time === null ? null : (int) round(($time - $since) / 3600);
        $default = $subscription->default_payment_method;

        return SubscriptionScenarios::view($stripe, $id) + ['times' => [
            'invoice' => $hours($invoice->created, $subscription->created),
            'finalized' => $hours($invoice->status_transitions->finalized_at, $invoice->created),
            'effective' => $hours($invoice->effective_at, $invoice->created),
            'days until it ended' => $subscription->cancellation_details->reason === 'payment_failed' ? null : intdiv((int) $hours($subscription->ended_at, $subscription->created) + 1, 24),
        ], 'default card' => $default === null ? null : $stripe->paymentMethods->retrieve((string) $default)->card->last4];
    }
}
