<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What the bank does with a transfer into a financial account.
 *
 * @link https://docs.stripe.com/treasury/add-funds#transfer-lifecycle
 */
final readonly class InboundTransferTimes
{
    /** @internal */
    public function __construct(private InboundTransfers $transfers, public string $id) {}

    /** The bank pays, and the money is available. */
    public function succeeds(): void
    {
        $this->transfers->succeed($this->transfers->named($this->id));
    }

    /** The bank does not pay. */
    public function fails(string $reason = 'insufficient_funds'): void
    {
        $this->transfers->fail($this->transfers->named($this->id), $reason);
    }

    /** The bank takes the money back, also days after it paid. */
    public function isReturned(string $reason = 'bank_debit_not_authorized'): void
    {
        $this->transfers->return($this->transfers->named($this->id), $reason);
    }
}
