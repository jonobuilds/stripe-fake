<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/** Makes the next request of any kind fail before Stripe does anything. */
final readonly class NextRequest
{
    /** @internal */
    public function __construct(private OutcomeQueue $queue) {}

    /**
     * The connection fails before the request reaches Stripe. stripe-php throws an ApiConnectionException, the same
     * one as when only the response is lost, so your code cannot tell the two apart.
     *
     * @link https://docs.stripe.com/error-low-level#network-errors
     *
     * @param  int  $times  How many attempts fail. stripe-php makes one more than its max_network_retries.
     */
    public function losesConnectionBeforeSending(int $times = 1): void
    {
        if ($times < 1) {
            throw new StripeFakeException('At least one attempt has to fail.');
        }
        for (; $times > 1; $times--) {
            $this->queue->add(new PlannedOutcome(Outcome::LosesConnection, plannedBy: 'nextRequest()->losesConnectionBeforeSending()'));
        }
        $this->queue->add(new PlannedOutcome(Outcome::LosesConnection, plannedBy: 'nextRequest()->losesConnectionBeforeSending()'));
    }

    /**
     * Stripe refuses the request because there were too many. stripe-php throws a RateLimitException.
     *
     * @link https://docs.stripe.com/rate-limits
     */
    public function isRateLimited(): void
    {
        $this->queue->add(new PlannedOutcome(Outcome::IsRateLimited, plannedBy: 'nextRequest()->isRateLimited()'));
    }

    /**
     * Something goes wrong at Stripe. stripe-php throws an ApiErrorException. Stripe repeats the error for the same idempotency key.
     *
     * @link https://docs.stripe.com/error-low-level#server-errors
     *
     * @param  int  $status  From 500 to 599.
     * @param  bool  $afterTheWork  Stripe did what the request asks for, and failed after that. Your code cannot tell.
     */
    public function hasServerError(int $status = 500, bool $afterTheWork = false): void
    {
        if ($status < 500 || $status > 599) {
            throw new StripeFakeException("The status of a server error is from 500 to 599, not {$status}.");
        }
        $this->queue->add(new PlannedOutcome($afterTheWork ? Outcome::WorksButHasServerError : Outcome::HasServerError, (string) $status, 'nextRequest()->hasServerError()'));
    }
}
