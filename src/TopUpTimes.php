<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What the bank does with a top-up, after your application made it.
 *
 * @link https://docs.stripe.com/connect/top-ups
 */
final readonly class TopUpTimes
{
    /** @internal */
    public function __construct(private TopUps $topUps, private string $id) {}

    /** The money is in your Stripe balance. Stripe sends topup.succeeded. */
    public function succeeds(): void
    {
        $this->topUps->succeed($this->id);
    }

    /** The bank refuses it. Stripe sends topup.failed. */
    public function fails(string $code = 'insufficient_funds'): void
    {
        $this->topUps->fail($this->id, $code, BankFailures::message($code));
    }

    /** The bank takes the money back after it came, such as for a debit that your bank account did not allow. Stripe sends topup.reversed. */
    public function reverses(): void
    {
        $this->topUps->reverse($this->id);
    }
}
