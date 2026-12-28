<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * What happens to a subscription as time passes. The clock of your test does not move.
 *
 * Compared with a test clock in Stripe test mode on 2026-12-28.
 *
 * @link https://docs.stripe.com/billing/testing/test-clocks
 */
final readonly class SubscriptionTimes
{
    /** @internal */
    public function __construct(private Billing $billing, private Events $events, private string $id) {}

    /**
     * The period or trial is over, and with it the subscription that was set to end then.
     *
     * @link https://docs.stripe.com/billing/subscriptions/cancel
     *
     * @return WebhookEvent customer.subscription.deleted
     */
    public function ends(): WebhookEvent
    {
        $subscription = $this->running();
        if (! $subscription->cancelsAtPeriodEnd) {
            throw new StripeFakeException("The subscription {$this->id} would be renewed at the end of its period, because cancel_at_period_end is false. stripe-fake does not support renewals yet.");
        }
        if ($subscription->status === 'incomplete') {
            throw new StripeFakeException("The first payment of the subscription {$this->id} is still open, so Stripe gives it up before its period ends. stripe-fake does not support that yet.");
        }
        $subscription->reachPeriodEnd();

        return $this->events->record('customer.subscription.deleted', $subscription);
    }

    /**
     * Stripe announces the end of a trial three days before, or at once when the trial is shorter.
     *
     * @link https://docs.stripe.com/billing/subscriptions/trials
     *
     * @return WebhookEvent customer.subscription.trial_will_end
     */
    public function trialWillEnd(): WebhookEvent
    {
        $subscription = $this->running();

        return $subscription->status === 'trialing'
            ? $this->events->record('customer.subscription.trial_will_end', $subscription)
            : throw new StripeFakeException("The subscription {$this->id} is not in a trial. Its status is {$subscription->status}.");
    }

    private function running(): Subscription
    {
        $subscription = $this->billing->onAnyAccount($this->id)
            ?? throw new StripeFakeException("There is no subscription '{$this->id}' in this test. Create it through stripe-php first.");

        return $subscription->hasEnded()
            ? throw new StripeFakeException("The subscription {$this->id} has ended already. Its status is {$subscription->status}.")
            : $subscription;
    }
}
