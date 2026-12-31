<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Everything that happens to the subscriptions of a customer until a time, one after the other.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/testing/test-clocks
 */
final class TimePassing implements Deadlines
{
    private const DAY = 86400;

    private const DAYS_BEFORE_TRIAL_ENDS = 3;

    /**
     * How many days before a renewal Stripe announces it. A setting of the account, "Upcoming renewal events", whose standard value Stripe does
     * not document. It was this in Stripe test mode on 2026-12-29, where a renewal within that time of the last one was not announced at all.
     *
     * @link https://docs.stripe.com/billing/subscriptions/webhooks
     */
    private int $daysBeforeRenewal = 7;

    /**
     * What the settings of the account do after the last retry. Null when the test has not said so.
     *
     * @var 'canceled'|'past_due'|'unpaid'|null
     */
    public ?string $afterLastRetry = null;

    /** @var (Closure(Customer): list<array{int, Closure(): mixed}>)|null What happens to the invoices of a customer with a test clock that have no subscription. */
    public ?Closure $ofInvoices = null;

    public function __construct(private readonly Library $library, private readonly Vault $vault, private readonly Billing $billing, private readonly Renewals $renewals, private readonly SubscriptionSchedules $schedules, private readonly Events $events) {}

    public function announceRenewals(int $days): void
    {
        if ($days < 1) {
            throw new StripeFakeException("Stripe announces a renewal at least a day before it, not {$days} days.");
        }
        if ($this->billing->allSubscriptions() !== []) {
            throw new StripeFakeException('For a subscription that is there already, Stripe follows this setting only from its next period. Say it before the test creates a subscription.');
        }
        $this->daysBeforeRenewal = $days;
    }

    /** Everything that happens to customers without a test clock, in the time of the fake. */
    public function deadlines(): array
    {
        $all = [];
        foreach ($this->library->everywhere('subscription_schedule') as $schedule) {
            if ($schedule->text('status') === 'not_started' && $this->vault->customer((string) $schedule->text('customer'), $schedule->account)?->clock === null) {
                $all[] = [SubscriptionSchedules::startsAt($schedule), fn () => $this->schedules->start($schedule->id)];
            }
        }
        foreach ($this->billing->allSubscriptions() as $subscription) {
            if ($subscription->clock === null && ! $subscription->hasEnded()) {
                foreach ([$this->announcement($subscription), $this->early($subscription), $this->next($subscription), $this->resumption($subscription), $this->overdue($subscription)] as $one) {
                    $all[] = $one === null ? null : $this->inTimeOf($subscription, ...$one);
                }
            }
        }
        foreach ($this->billing->allInvoices() as $invoice) {
            $subscription = $invoice->subscription;
            if ($subscription !== null && $subscription->clock === null && $invoice->isDraft() && $invoice->isCollecting && $invoice->finalizesAt() !== null) {
                $all[] = $this->inTimeOf($subscription, $invoice->finalizesAt(), fn () => $this->renewals->pass($subscription, (int) $invoice->finalizesAt()));
            }
        }

        return array_values(array_filter($all));
    }

    /**
     * A test may have moved a subscription ahead by itself, and then it stays that much ahead.
     *
     * @param  Closure(): mixed  $step
     * @return array{int, Closure(): mixed}
     */
    private function inTimeOf(Subscription $subscription, int $time, Closure $step): array
    {
        return [$time - $subscription->ahead(), function () use ($step): void {
            $this->renewals->waiting->isOn = true; // As in pass().
            try {
                $step();
            } finally {
                $this->renewals->waiting->isOn = false;
            }
        }];
    }

    /** @return array{int, Closure(): mixed}|null When an invoice is due before the period is over. */
    private function early(Subscription $subscription): ?array
    {
        $time = $this->renewals->early->next($subscription);

        return $time === null || $time >= $subscription->periodEnd ? null : [$time, fn () => $this->renewals->pass($subscription, $time)];
    }

    /** @return array{int, Closure(): mixed}|null When a pause of the collection ends. */
    private function resumption(Subscription $subscription): ?array
    {
        $time = $subscription->pausedCollection['resumes_at'] ?? null;

        return $time === null ? null : [$time, fn () => $this->renewals->pass($subscription, $time)];
    }

    /** @return array{int, Closure(): mixed}|null When an invoice that was sent should have been paid. */
    private function overdue(Subscription $subscription): ?array
    {
        $invoice = $subscription->latestInvoice;

        return $invoice?->status === 'open' && $invoice->isSent() && $invoice->dueDate !== null && $subscription->status === 'active'
            ? [$invoice->dueDate, fn () => $this->renewals->pass($subscription, (int) $invoice->dueDate)]
            : null;
    }

    public function pass(Customer $customer, int $until): void
    {
        $this->renewals->waiting->isOn = true; // An invoice stays a draft for an hour, and the time may stop before that.
        try {
            while (($next = $this->earliest($customer, $until)) !== null) {
                ($next[1])();
            }
            foreach ($this->billing->running($customer->id) as $subscription) {
                $this->renewals->pass($subscription, $until);
            }
            $customer->credits?->settle($customer, $until);
        } finally {
            $this->renewals->waiting->isOn = false;
        }
    }

    /** @return array{int, Closure(): mixed}|null What happens first, and when. Null when nothing does any more. */
    private function earliest(Customer $customer, int $until): ?array
    {
        $all = [];
        foreach ($this->library->records('subscription_schedule', $customer->account) as $schedule) {
            if ($schedule->text('customer') === $customer->id && $schedule->text('status') === 'not_started') {
                $all[] = [SubscriptionSchedules::startsAt($schedule), fn () => $this->schedules->start($schedule->id)];
            }
        }
        foreach ($this->billing->running($customer->id) as $subscription) {
            $all[] = $this->announcement($subscription);
            $all[] = $this->early($subscription);
            $all[] = $this->next($subscription);
        }
        foreach ($this->billing->subscriptions($customer->account) as $subscription) {
            $last = $subscription->latestInvoice;
            if ($subscription->customer === $customer->id && $subscription->hasEnded() && $last?->isDraft() === true && $last->isCollecting && $last->finalizesAt() !== null) {
                $all[] = [$last->finalizesAt(), fn () => $this->renewals->pass($subscription, (int) $last->finalizesAt())];
            }
        }
        $all = [...$all, ...($this->ofInvoices === null ? [] : ($this->ofInvoices)($customer))];
        $all = array_filter($all, fn (?array $one): bool => $one !== null && $one[0] <= $until);
        usort($all, fn (array $one, array $other): int => $one[0] <=> $other[0]);

        return $all[0] ?? null;
    }

    /** @return array{int, Closure(): mixed}|null When Stripe tells that the subscription is going to renew. */
    private function announcement(Subscription $subscription): ?array
    {
        $time = $subscription->periodEnd - $this->daysBeforeRenewal * self::DAY;
        $renews = in_array($subscription->status, ['active', 'past_due', 'trialing'], true) && ! $subscription->endsWithPeriod() && $subscription->collectionMethod === 'charge_automatically'
            && ($subscription->phaseEnd === null || $subscription->phaseEnd >= $subscription->periodEnd); // The first invoice of a phase that begins within a period is not announced. Checked in Stripe test mode on 2026-12-30.
        // A trial of exactly that long is announced as it begins, and a period of that length is not. Checked in Stripe test mode on 2026-12-29.
        $isInTime = $subscription->status === 'trialing'
            ? ($time === $subscription->periodStart || $time >= max($subscription->periodStart, $subscription->now())) && $subscription->announcedEnd !== $subscription->periodEnd
            : $time > max($subscription->periodStart, $subscription->now());

        return ! $renews || ! $isInTime || $this->schedules->stopsBeforeRenewal($subscription) ? null : [$time, function () use ($subscription, $time): void {
            $this->renewals->pass($subscription, $time);
            $subscription->announcedEnd = $subscription->periodEnd;
            $this->renewals->announce($subscription);
        }];
    }

    /** @return array{int, Closure(): mixed}|null */
    private function next(Subscription $subscription): ?array
    {
        if ($subscription->status === 'incomplete') {
            return [$subscription->created + Billing::TIME_TO_START, fn () => $this->billing->expire($subscription)];
        }
        if ($subscription->status === 'paused') {
            return $this->nextInPause($subscription);
        }
        $pause = $this->schedules->nextPause($subscription);
        if ($pause !== null && $pause <= min($subscription->periodEnd, $subscription->phaseEnd ?? PHP_INT_MAX, $this->attempt($subscription)->nextAttemptAt ?? PHP_INT_MAX, $subscription->latestInvoice?->isDraft() === true ? $subscription->latestInvoice->finalizesAt() ?? PHP_INT_MAX : PHP_INT_MAX)) {
            return [$pause, fn () => $this->events->inTimeOf($subscription, fn () => $this->schedules->passPause((string) $subscription->schedule))];
        }
        if ($subscription->pendingUpdate !== null && $subscription->pendingUpdate['expires'] <= $subscription->periodEnd) {
            return [$subscription->pendingUpdate['expires'], fn () => $this->billing->dropPendingUpdate($subscription)];
        }
        $warning = $subscription->periodEnd - self::DAYS_BEFORE_TRIAL_ENDS * self::DAY;
        // A shorter trial was announced when it began.
        if ($subscription->status === 'trialing' && ! $subscription->isTrialEndTold && $warning > $subscription->now()) {
            return [$warning, fn () => $this->warnOfTrialEnd($subscription, $warning)];
        }
        $offer = $this->nextOfferEnd($subscription);
        if ($offer !== null && $offer[1] <= min($subscription->periodEnd, $subscription->latestInvoice?->isDraft() === true ? $subscription->latestInvoice->finalizesAt() ?? PHP_INT_MAX : PHP_INT_MAX)) {
            return [$offer[1], function () use ($subscription, $offer): void {
                $this->renewals->pass($subscription, $offer[1]);
                $subscription->offersTold[] = $offer[0];
                $this->events->record('customer.subscription.trial_will_end', $subscription);
            }];
        }
        // The invoice of the period that has just begun may still be a draft while Stripe goes on trying an earlier one.
        $draft = $subscription->latestInvoice;
        $attempt = $this->attempt($subscription);
        $firstAttempt = $draft?->isDraft() === true && $draft->isCollecting ? $draft->finalizesAt() : null;
        if ($attempt?->nextAttemptAt !== null && $attempt->nextAttemptAt <= min($subscription->periodEnd, $subscription->phaseEnd ?? PHP_INT_MAX) && ($firstAttempt === null || $attempt->nextAttemptAt < $firstAttempt)) {
            return [$attempt->nextAttemptAt, fn () => $this->tryAgain($attempt, $subscription)];
        }
        if ($firstAttempt !== null) {
            return [$firstAttempt, fn () => $this->renewals->pass($subscription, $firstAttempt)];
        }
        if ($subscription->phaseEnd !== null && $subscription->phaseEnd <= $subscription->periodEnd && $subscription->schedule !== null) {
            return [$subscription->phaseEnd, fn () => $this->schedules->endPhase((string) $subscription->schedule)];
        }

        return [$subscription->periodEnd, fn () => match (true) {
            $subscription->status === 'trialing' => $this->renewals->endTrial($subscription),
            $subscription->endsWithPeriod() => $this->renewals->end($subscription),
            default => $this->renewals->renew($subscription),
        }];
    }

    /**
     * Its periods stand still. Its invoices, its schedule and the day of its end do not.
     *
     * @link https://docs.stripe.com/billing/subscriptions/pause
     *
     * @return array{int, Closure(): mixed}|null
     */
    private function nextInPause(Subscription $subscription): ?array
    {
        $attempt = $this->attempt($subscription);
        $pause = $this->schedules->nextPause($subscription);
        $steps = [];
        if ($subscription->pendingUpdate !== null) {
            $steps[] = [$subscription->pendingUpdate['expires'], fn () => $this->billing->dropPendingUpdate($subscription)];
        }
        foreach ($this->billing->invoices($subscription->account) as $invoice) {
            if ($invoice->subscription === $subscription && $invoice->isDraft() && $invoice->isCollecting && $invoice->finalizesAt() !== null) {
                $steps[] = [$invoice->finalizesAt(), fn () => $this->renewals->pass($subscription, (int) $invoice->finalizesAt())];
            }
        }
        if ($attempt?->nextAttemptAt !== null) {
            $steps[] = [$attempt->nextAttemptAt, fn () => $this->tryAgain($attempt, $subscription)];
        }
        if ($pause !== null && ! $this->schedules->hasPhaseAt($subscription, $pause)) {
            $steps[] = [$pause, fn () => $this->events->inTimeOf($subscription, fn () => $this->schedules->passPause((string) $subscription->schedule))];
        }
        if ($subscription->phaseEnd !== null) {
            $steps[] = [$subscription->phaseEnd, fn () => $this->schedules->endPhase((string) $subscription->schedule)];
        } elseif ($subscription->cancelAt !== null) {
            $steps[] = [$subscription->cancelAt, fn () => $this->renewals->end($subscription)];
        }
        if ($pause !== null) {
            $steps[] = [$pause, fn () => $this->events->inTimeOf($subscription, fn () => $this->schedules->passPause((string) $subscription->schedule))];
        }
        usort($steps, fn (array $one, array $other): int => $one[0] <=> $other[0]);

        return $steps[0] ?? null;
    }

    private function tryAgain(Invoice $invoice, Subscription $subscription): void
    {
        if ($invoice->attemptCount >= $this->billing->retries->count()) {
            $status = $this->afterLastRetry ?? ($subscription->clock === null ? 'canceled' : null);
            if ($status !== null) {
                $this->renewals->giveUp($invoice, $status, null);

                return;
            }
            throw new StripeFakeException("The invoice {$invoice->id} failed {$invoice->attemptCount} times. How often Stripe tries again, and what comes then, is in the settings of your account. Say so with afterLastRetry(), or advance the test clock less and use subscription('{$subscription->id}')->stopsRetrying().");
        }
        $this->renewals->retry($invoice);
    }

    /** @return array{string, int}|null The item whose trial offer ends first, and when Stripe tells that. */
    private function nextOfferEnd(Subscription $subscription): ?array
    {
        $ends = [];
        foreach ($subscription->items as $item) {
            $time = ($item->trial->end ?? 0) - self::DAYS_BEFORE_TRIAL_ENDS * self::DAY;
            if ($time > $subscription->now() && ! in_array($item->id, $subscription->offersTold, true)) {
                $ends[$item->id] = $time;
            }
        }

        return $ends === [] ? null : [(string) array_search(min($ends), $ends, true), min($ends)];
    }

    private function warnOfTrialEnd(Subscription $subscription, int $time): void
    {
        $subscription->isTrialEndTold = true;
        $this->events->record('customer.subscription.trial_will_end', $subscription);
    }

    /** The failed invoice whose turn it is first. Stripe tries each of them on its own days. Checked with a test clock on 2026-12-30. */
    private function attempt(Subscription $subscription): ?Invoice
    {
        $all = array_filter($this->billing->invoices($subscription->account), fn (Invoice $invoice): bool => $invoice->subscription === $subscription
            && $invoice->status === 'open' && $invoice->attemptCount > 0 && $invoice->nextAttemptAt !== null && ! $invoice->isSent() && $invoice->payment?->status !== 'requires_action');
        usort($all, fn (Invoice $one, Invoice $other): int => $one->nextAttemptAt <=> $other->nextAttemptAt);

        return $all[0] ?? null;
    }
}
