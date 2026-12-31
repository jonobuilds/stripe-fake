<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Generator;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * One way in which the life of a subscriber can go, a step at a time. The customer, the bank and you in the Dashboard act by themselves, so your
 * application learns of each step from a webhook only.
 *
 * @link https://docs.stripe.com/billing/subscriptions/overview#subscription-statuses
 */
final class AccessStory
{
    /** @internal */
    public const OF_TRIALS = ['trial', 'cancelled_trial', 'unpaid_trial'];

    /** @internal */
    public const ALL = [...self::OF_TRIALS, 'renewal', 'failed_renewal', 'cancellation', 'refund', 'dispute'];

    private const DAY = 24 * 60 * 60;

    /** Stripe charges the card for a renewal an hour after the period ends. */
    private const UNTIL_PAID = 60 * 60 + 60;

    /** The retries of Stripe end long before this, but an account that leaves a subscription past_due never ends it. */
    private const MOST_DAYS_OF_RETRIES = 100;

    /** @var Generator<int, string> What happens, one after the other. */
    private readonly Generator $steps;

    private bool $hasBegun = false;

    /** What you decide about the payment for the current period. */
    private ?string $concern = null;

    /**
     * @internal
     *
     * @param  (Closure(DateTimeInterface): mixed)|null  $travel  Moves the clock of the application.
     */
    public function __construct(
        private readonly Billing $billing,
        private readonly Renewals $renewals,
        private readonly Disputes $disputes,
        private readonly Inside $inside,
        private readonly Events $events,
        private readonly Calendar $calendar,
        private readonly string $id,
        public readonly string $name,
        private readonly ?Closure $travel = null,
    ) {
        if (! in_array($name, self::ALL, true)) {
            throw new StripeFakeException("There is no story '{$name}'. Choose one of these: ".implode(', ', self::ALL).'.');
        }
        $subscription = $this->subscription();
        $this->ensureUsual($subscription);
        if ($subscription->status !== 'trialing' && in_array($name, self::OF_TRIALS, true)) {
            throw new StripeFakeException("The story '{$name}' needs a subscription in a trial. The status of {$id} is {$subscription->status}.");
        }
        $this->steps = $this->tell();
    }

    /**
     * The next step happens. The first one is that the customer has subscribed.
     *
     * @return bool False when the story is over.
     */
    public function goesOn(): bool
    {
        if ($this->hasBegun) {
            $this->steps->next();
        }
        $this->hasBegun = true;

        return $this->steps->valid();
    }

    /** Who should have access now. Ask after your application has had its webhooks, because it may do something at Stripe when it gets them. */
    public function expects(): AccessStep
    {
        if (! $this->hasBegun || ! $this->steps->valid()) {
            throw new StripeFakeException($this->hasBegun ? 'The story is over.' : 'The story has not begun. Call goesOn() first.');
        }
        $status = $this->subscription()->status;
        $choice = match ($status) {
            'trialing', 'active' => $this->concern,
            'past_due' => 'pastDue',
            default => null,
        };

        return new AccessStep($this->name, $this->steps->current(), $status, $choice === null ? in_array($status, ['trialing', 'active'], true) : null, $choice);
    }

    /** @return Generator<int, string> */
    private function tell(): Generator
    {
        $isTrial = $this->subscription()->status === 'trialing';
        yield $isTrial ? 'the customer starts a trial' : 'the customer subscribes';
        if ($isTrial && $this->name !== 'cancelled_trial' && $this->name !== 'unpaid_trial') {
            $this->renew();
            yield 'the trial ends and the card is charged';
        }
        yield from match ($this->name) {
            'cancelled_trial' => $this->cancelled('the trial ends'),
            'unpaid_trial' => $this->unpaid('the trial ends and the card is declined'),
            'renewal' => $this->renewed(),
            'failed_renewal' => $this->failed(),
            'cancellation' => $this->reconsidered(),
            'refund' => $this->refunded(),
            'dispute' => $this->disputed(),
            default => [],
        };
        if ($this->goesOnAtStripe()) {
            $this->ask('DELETE /v1/subscriptions/{id}');
            yield 'the subscription is cancelled at once';
        }
    }

    /** @return Generator<int, string> */
    private function renewed(): Generator
    {
        if ($this->goesOnAtStripe()) {
            $this->renew();
            yield 'the renewal is paid';
        }
    }

    /** @return Generator<int, string> */
    private function failed(): Generator
    {
        if ($this->goesOnAtStripe()) {
            $this->renew(isDeclined: true);
            yield 'the renewal is declined';
        }
        if ($this->goesOnAtStripe()) {
            $this->renewals->declining = null;
            $this->retryUntil(fn (Subscription $subscription): bool => $subscription->status !== 'past_due');
            yield 'a retry is paid';
        }
        yield from $this->unpaid('the next renewal is declined');
    }

    /** @return Generator<int, string> */
    private function unpaid(string $happens): Generator
    {
        if ($this->goesOnAtStripe()) {
            $this->renew(isDeclined: true);
            yield $happens;
        }
        if ($this->goesOnAtStripe()) {
            $this->renewals->declining = $this->id;
            $this->retryUntil(fn (Subscription $subscription): bool => $subscription->status !== 'past_due' || $subscription->latestInvoice?->nextAttemptAt === null);
            $this->renewals->declining = null;
            yield 'the last retry fails';
        }
    }

    /** @return Generator<int, string> */
    private function cancelled(string $end): Generator
    {
        if ($this->goesOnAtStripe()) {
            $this->ask('POST /v1/subscriptions/{id}', ['cancel_at_period_end' => 'true']);
            yield 'the customer cancels, for the end of the '.($this->subscription()->status === 'trialing' ? 'trial' : 'period');
        }
        if ($this->goesOnAtStripe()) {
            $this->goTo($this->subscription()->periodEnd + 60);
            yield $end;
        }
    }

    /** @return Generator<int, string> */
    private function reconsidered(): Generator
    {
        if ($this->goesOnAtStripe()) {
            $this->ask('POST /v1/subscriptions/{id}', ['cancel_at_period_end' => 'true']);
            yield 'the customer cancels, for the end of the period';
        }
        if ($this->goesOnAtStripe()) {
            $this->ask('POST /v1/subscriptions/{id}', ['cancel_at_period_end' => 'false']);
            yield 'the customer wants to stay after all';
        }
        if ($this->goesOnAtStripe()) {
            $this->renew();
            yield 'the renewal is paid';
        }
        yield from $this->cancelled('the period ends');
    }

    /** @return Generator<int, string> */
    private function refunded(): Generator
    {
        if ($this->goesOnAtStripe()) {
            $this->ask('POST /v1/refunds', ['payment_intent' => $this->payment()]);
            $this->concern = 'refunded';
            yield 'you refund the payment in the Dashboard';
        }
        yield from $this->renewed();
    }

    /** @return Generator<int, string> */
    private function disputed(): Generator
    {
        if ($this->goesOnAtStripe()) {
            $dispute = $this->dispute();
            yield 'the customer disputes the payment';
            $this->disputes->decide($dispute, isWon: true);
            $this->concern = null;
            yield 'you win the dispute';
        }
        yield from $this->renewed();
        if ($this->goesOnAtStripe()) {
            $dispute = $this->dispute();
            yield 'the customer disputes that payment too';
            $this->disputes->decide($dispute, isWon: false);
            yield 'you lose the dispute';
        }
    }

    private function dispute(): Record
    {
        $dispute = $this->disputes->open($this->disputes->chargeOf($this->payment()), 'fraudulent', false);
        $this->concern = 'disputed';

        return $dispute;
    }

    /** The period or trial ends, and an hour later Stripe charges the card. */
    private function renew(bool $isDeclined = false): void
    {
        $subscription = $this->subscription();
        if ($this->renewals->amount($subscription) === 0) {
            throw new StripeFakeException("The next period of the subscription {$this->id} costs nothing, so nothing can be charged, declined or refunded. Subscribe the customer to a price that costs something.");
        }
        $this->renewals->declining = $isDeclined ? $this->id : null;
        try {
            $this->goTo($subscription->periodEnd + self::UNTIL_PAID);
        } finally {
            $this->renewals->declining = null;
        }
        $this->concern = null;
        $expected = $isDeclined ? 'past_due' : 'active';
        if (! $subscription->hasEnded() && $subscription->status !== $expected) {
            throw new StripeFakeException("The subscription {$this->id} should be {$expected} after this renewal, but it is {$subscription->status}. Subscribe the customer with a card that can be charged later, such as pm_card_visa.");
        }
    }

    /** @param  Closure(Subscription): bool  $isOver */
    private function retryUntil(Closure $isOver): void
    {
        $subscription = $this->subscription();
        $last = $this->calendar->clock->read() + self::MOST_DAYS_OF_RETRIES * self::DAY;
        while (! $isOver($subscription)) {
            $next = $subscription->latestInvoice?->nextAttemptAt;
            // The attempts of an earlier invoice have times of their own, so look at least once a day.
            $time = min($next ?? PHP_INT_MAX, $this->calendar->clock->read() + self::DAY);
            if ($time > $last) {
                return;
            }
            $this->goTo(max($time, $this->calendar->clock->read() + 1));
        }
    }

    private function goTo(int $time): void
    {
        if (! $this->calendar->clock->isFollowing()) {
            $this->calendar->goUntil($time);
        } elseif ($this->travel === null) {
            throw new StripeFakeException('The time follows the clock of your application, so the check has to move that one. Pass travel, such as $this->travelTo(...) in Laravel.');
        }
        if ($this->travel === null) {
            return;
        }
        ($this->travel)((new DateTimeImmutable("@{$time}"))->setTimezone(new DateTimeZone(date_default_timezone_get())));
        $this->calendar->catchUp();
        if ($this->calendar->clock->read() < $time) {
            throw new StripeFakeException('The time follows the clock of your application, and travel did not move it. It has to go to the time that it is given.');
        }
    }

    /** @param  array<string, string>  $params */
    private function ask(string $endpoint, array $params = []): void
    {
        $id = str_contains($endpoint, '{id}') ? $this->id : '';
        $this->inside->call($endpoint, $params, $this->subscription()->account, $this->events->version(), $id);
    }

    private function payment(): string
    {
        return $this->subscription()->latestInvoice->payment->id
            ?? throw new StripeFakeException("The latest invoice of the subscription {$this->id} has no payment, so there is nothing to refund or dispute.");
    }

    /** Your application may have cancelled it itself, for example because of a dispute. */
    private function goesOnAtStripe(): bool
    {
        return ! $this->subscription()->hasEnded();
    }

    private function subscription(): Subscription
    {
        return $this->billing->onAnyAccount($this->id) ?? throw new StripeFakeException("There is no subscription '{$this->id}' in this test. Return the ID of the one that your application has made, such as sub_123.");
    }

    private function ensureUsual(Subscription $subscription): void
    {
        $why = match (true) {
            ! in_array($subscription->status, ['trialing', 'active'], true) => "its status is {$subscription->status}. Pay for it first",
            $subscription->clock !== null => 'its customer has a test clock. Leave that out, because the check lets the time pass itself',
            $subscription->collectionMethod === 'send_invoice' => 'its invoices are sent to the customer, and the check is about cards that Stripe charges by itself',
            $subscription->endsWithPeriod() => 'it is set to end already',
            $this->renewals->card($subscription)?->type() !== PaymentTypes::CARD => 'its customer has no card that Stripe can charge for the next period. Save one, such as pm_card_visa',
            default => null,
        };
        if ($why !== null) {
            throw new StripeFakeException("The story of the subscription {$this->id} cannot begin: {$why}.");
        }
    }
}
