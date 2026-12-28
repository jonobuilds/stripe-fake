<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What the bank does with a payout, after your application made it.
 *
 * @link https://docs.stripe.com/connect/manage-connected-account-payouts
 */
final readonly class PayoutTimes
{
    /** @internal */
    public function __construct(private Payouts $payouts, private string $id) {}

    /** The money is in the bank account. Stripe sends payout.updated and payout.paid. */
    public function arrives(): void
    {
        $this->payouts->arrive($this->id);
    }

    /**
     * The bank sends the money back, also some days after the payout was paid. Stripe sends payout.failed and
     * account.external_account.updated.
     *
     * @link https://docs.stripe.com/api/payouts/failures
     */
    public function fails(string $code = 'no_account'): void
    {
        $this->payouts->fail($this->id, $code, BankFailures::message($code));
    }
}
