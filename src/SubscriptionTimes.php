<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * What happens to a subscription as time passes. The clock of your test does not move, but the times that Stripe
 * writes on the subscription and its invoices do.
 *
 * Compared with a test clock in Stripe test mode on 2026-12-28.
 *
 * @link https://docs.stripe.com/billing/testing/test-clocks
 */
final readonly class SubscriptionTimes
{
    /** @internal */
    public const AFTER_RETRIES = ['canceled', 'unpaid', 'past_due'];

    /** @internal */
    public function __construct(private Billing $billing, private Renewals $renewals, private Events $events, private SubscriptionSchedules $schedules, private string $id) {}

    /**
     * The period is over and the next one starts. Stripe makes an invoice and charges the card, which decides how that
     * ends: a card that is declined leaves the subscription past_due.
     *
     * @link https://docs.stripe.com/billing/invoices/subscription
     */
    public function renews(): void
    {
        $subscription = $this->renewable();
        if ($subscription->status === 'trialing') {
            throw new StripeFakeException("The subscription {$this->id} is in a trial. Use trialEnds().");
        }
        $this->happens(fn () => $this->renewals->renew($subscription));
    }

    /**
     * Some days of the current period go by. What your application then changes is prorated from that moment.
     *
     * @link https://docs.stripe.com/billing/subscriptions/prorations
     */
    public function daysPass(int $days): void
    {
        $subscription = $this->running();
        $time = $subscription->now() + $days * 24 * 60 * 60;
        if ($days < 1 || ($time >= $subscription->periodEnd && $subscription->status !== 'paused')) {
            $left = intdiv($subscription->periodEnd - $subscription->now(), 24 * 60 * 60);
            throw new StripeFakeException("The current period of the subscription {$this->id} has {$left} whole days left, so {$days} days cannot pass in it. Use ".($subscription->status === 'trialing' ? 'trialEnds()' : 'renews()').' for the next one.');
        }
        if ($subscription->phaseEnd !== null && $time >= $subscription->phaseEnd) {
            throw $this->phaseEndsFirst($subscription);
        }
        $this->ensureNoPause($subscription, $time);
        $this->happens(fn () => $this->renewals->pass($subscription, $time));
    }

    /**
     * The period or trial is over, and the card is declined. The subscription is past_due and Stripe will try again.
     *
     * @link https://docs.stripe.com/declines/codes
     */
    public function failsToRenew(string $declineCode = 'generic_decline'): void
    {
        CardDecline::ensureSupported($declineCode);

        $this->happens(fn () => $this->renewals->renew($this->chargeable(), new PlannedOutcome(Outcome::Declines, $declineCode)));
    }

    /**
     * The period or trial is over, and the bank wants the customer to authenticate the payment. The subscription is
     * past_due until they do.
     *
     * @link https://docs.stripe.com/billing/subscriptions/overview#requires-action
     */
    public function renewalRequiresAction(): void
    {
        $this->happens(fn () => $this->renewals->renew($this->chargeable(), new PlannedOutcome(Outcome::RequiresAction)));
    }

    /**
     * Stripe tries the latest invoice again, with the card that the customer has now.
     *
     * @link https://docs.stripe.com/billing/revenue-recovery/smart-retries
     */
    public function retries(): void
    {
        $this->happens(fn () => $this->renewals->retry($this->failed()));
    }

    /** Stripe tries the latest invoice again, and the card is declined. */
    public function retryFails(string $declineCode = 'generic_decline'): void
    {
        CardDecline::ensureSupported($declineCode);

        $invoice = $this->failed();
        $this->ensureCard($this->started());
        $this->happens(fn () => $this->renewals->retry($invoice, new PlannedOutcome(Outcome::Declines, $declineCode)));
    }

    /**
     * The last retry fails too, and Stripe stops trying.
     *
     * @link https://docs.stripe.com/billing/revenue-recovery/smart-retries
     *
     * @param  string  $status  What the settings of your Stripe account do then: 'canceled', 'unpaid' or 'past_due'.
     */
    public function stopsRetrying(string $status): void
    {
        if (! in_array($status, self::AFTER_RETRIES, true)) {
            throw new StripeFakeException("When Stripe stops trying, a subscription becomes 'canceled', 'unpaid' or 'past_due', not '{$status}'. The settings of your Stripe account say which.");
        }
        $this->happens(fn () => $this->renewals->giveUp($this->failed(), $status));
    }

    /**
     * The trial is over. Stripe charges the card, or does what trial_settings says when there is none.
     *
     * @link https://docs.stripe.com/billing/subscriptions/trials
     */
    public function trialEnds(): void
    {
        $this->happens(fn () => $this->renewals->endTrial($this->withoutPhaseEnd($this->inTrial())));
    }

    /**
     * The first payment was not made within 23 hours, so the subscription is incomplete_expired.
     *
     * @link https://docs.stripe.com/billing/subscriptions/overview
     */
    public function expires(): void
    {
        $subscription = $this->running();
        if ($subscription->pendingUpdate !== null) {
            $this->happens(fn () => $this->billing->dropPendingUpdate($subscription));

            return;
        }
        if ($subscription->status !== 'incomplete') {
            throw new StripeFakeException("Only a subscription whose first payment is still open expires. Its status is {$subscription->status}.");
        }
        $this->happens(fn () => $this->billing->expire($subscription));
    }

    /**
     * The period or trial is over, and with it the subscription that was set to end then.
     *
     * @link https://docs.stripe.com/billing/subscriptions/cancel
     *
     * @return WebhookEvent customer.subscription.deleted
     */
    public function ends(): WebhookEvent
    {
        $subscription = $this->withoutPhaseEnd($this->started());
        if (! $subscription->endsWithPeriod()) {
            throw new StripeFakeException("The subscription {$this->id} goes on after its period, because it is not set to end then. Use ".($subscription->status === 'trialing' ? 'trialEnds()' : 'renews()').'.');
        }

        return $this->happens(fn (): WebhookEvent => $this->renewals->end($subscription));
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
        return $this->events->record('customer.subscription.trial_will_end', $this->inTrial());
    }

    /**
     * Stripe announces a renewal some days before, as the setting "Upcoming renewal events" of your account says.
     *
     * @link https://docs.stripe.com/billing/subscriptions/webhooks
     *
     * @return WebhookEvent invoice.upcoming
     */
    public function willRenew(): WebhookEvent
    {
        $subscription = $this->renewable();
        if ($subscription->collectionMethod === 'send_invoice') {
            throw new StripeFakeException("The subscription {$this->id} has collection_method=send_invoice, and Stripe does not announce such a renewal.");
        }

        return $this->renewals->announce($subscription);
    }

    /**
     * Everything that comes with it is sent at the time that the subscription has reached, as at Stripe.
     *
     * @template T
     *
     * @param  Closure(): T  $what
     * @return T
     */
    private function happens(Closure $what): mixed
    {
        return Clock::atOnce(fn (): mixed => $this->events->inTimeOf($this->running(), $what));
    }

    private function inTrial(): Subscription
    {
        $subscription = $this->running();

        return $subscription->status === 'trialing'
            ? $subscription
            : throw new StripeFakeException("The subscription {$this->id} is not in a trial. Its status is {$subscription->status}.");
    }

    /** One that goes on when its period is over. */
    private function renewable(): Subscription
    {
        $subscription = $this->withoutPhaseEnd($this->started());

        return $subscription->endsWithPeriod()
            ? throw new StripeFakeException("The subscription {$this->id} is set to end with its period. Use ends().")
            : $subscription;
    }

    /** One whose next invoice makes Stripe charge a card. */
    private function chargeable(): Subscription
    {
        $subscription = $this->renewable();
        if ($subscription->status === 'unpaid') {
            throw new StripeFakeException("The subscription {$this->id} is unpaid, so Stripe makes its invoices without charging the card. Use renews().");
        }
        if ($this->renewals->amount($subscription) === 0) {
            throw new StripeFakeException("The next period of the subscription {$this->id} costs nothing, so there is no payment. Use renews() or trialEnds().");
        }
        $this->ensureCard($subscription);

        return $subscription;
    }

    /** The latest invoice, which Stripe will try again. */
    private function failed(): Invoice
    {
        $subscription = $this->started();
        $invoice = $subscription->latestInvoice;
        if ($invoice?->payment?->status === 'requires_action') {
            throw new StripeFakeException("The latest invoice of the subscription {$this->id} waits for the customer to authenticate, and Stripe does not try again. Use browser() with its payment.");
        }
        if ($invoice?->isAwaited === true) {
            throw new StripeFakeException("The money for the latest invoice of the subscription {$this->id} is on its way. Use lastPayment()->settles() or lastPayment()->failsToSettle() first.");
        }
        if ($invoice === null || $invoice->status !== 'open' || $invoice->nextAttemptAt === null) {
            throw new StripeFakeException("The subscription {$this->id} has nothing to try again: Stripe plans no other attempt for its latest invoice. Its status is {$subscription->status}.");
        }

        return $invoice;
    }

    private function ensureCard(Subscription $subscription): void
    {
        if ($this->renewals->card($subscription) === null) {
            throw new StripeFakeException("The subscription {$this->id} has no card that could be declined. Without one it fails by itself.");
        }
    }

    /** One whose schedule has nothing to do before the period is over. */
    private function withoutPhaseEnd(Subscription $subscription): Subscription
    {
        $this->ensureNoPause($subscription, $subscription->periodEnd);

        return $subscription->phaseEnd !== null && $subscription->phaseEnd <= $subscription->periodEnd ? throw $this->phaseEndsFirst($subscription) : $subscription;
    }

    private function ensureNoPause(Subscription $subscription, int $until): void
    {
        $pause = $this->schedules->nextPause($subscription);
        if ($pause !== null && $pause <= $until) {
            $isPaused = $subscription->status === 'paused';
            throw new StripeFakeException("The schedule {$subscription->schedule} ".($isPaused ? 'lets the subscription go on' : 'pauses the subscription')." {$this->id} first. Use subscriptionSchedule('{$subscription->schedule}')->".($isPaused ? 'resumes()' : 'pauses()').'.');
        }
    }

    private function phaseEndsFirst(Subscription $subscription): StripeFakeException
    {
        return new StripeFakeException("The current phase of the schedule {$subscription->schedule} ends first, and it changes the subscription {$this->id}. Use subscriptionSchedule('{$subscription->schedule}')->phaseEnds().");
    }

    /** One that reaches the end of its period. */
    private function started(): Subscription
    {
        $subscription = $this->running();

        return match ($subscription->status) {
            'incomplete' => throw new StripeFakeException("The first payment of the subscription {$this->id} is still open, so Stripe gives it up before its period ends. Use expires()."),
            'paused' => throw new StripeFakeException("The subscription {$this->id} is paused, so its periods do not go on. Resume it through stripe-php first."),
            default => $subscription,
        };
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
