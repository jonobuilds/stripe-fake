<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** @internal */
final class Refund
{
    public readonly string $id;

    /** Tells which of two in the same second came first. */
    public readonly int $madeAt;

    public readonly int $created;

    public string $status = 'succeeded';

    public readonly string $balanceTransaction;

    /** @var array{failure_reason: string, failure_balance_transaction: string}|null */
    public ?array $failure = null;

    /** What it took back from the connected account that had got the money. */
    public ?string $transferReversal = null;

    /**
     * @param  array<array-key, mixed>  $metadata
     * @param  bool  $isRelease  Whether Stripe made it, for money that was held but never taken.
     */
    public function __construct(
        public readonly PaymentIntent $payment,
        public readonly int $amount,
        public readonly ?string $reason,
        public array $metadata,
        public readonly bool $isRelease = false,
    ) {
        $this->id = Id::make('re');
        $this->madeAt = hrtime(true);
        $this->created = time();
        $this->balanceTransaction = Id::make('txn');
    }

    /** What the balance of the account says about it. */
    public function about(): string
    {
        $description = $this->payment->latestCharge?->description;

        return 'REFUND FOR CHARGE'.($description === null ? '' : " ({$description})");
    }

    /** @link https://docs.stripe.com/refunds#failed-refunds The money comes back to the business. */
    public function fail(string $reason): void
    {
        $this->status = 'failed';
        $this->failure = ['failure_reason' => $reason, 'failure_balance_transaction' => Id::make('txn')];
    }

    /**
     * @link https://docs.stripe.com/api/refunds/object
     *
     * @return array<string, mixed>
     */
    public function toArray(ApiVersion $version): array
    {
        return Specification::only('refund', [
            'id' => $this->id,
            'object' => 'refund',
            'amount' => $this->amount,
            'balance_transaction' => $this->isRelease && $this->payment->amountReceived === 0 ? null : $this->balanceTransaction, // No money moved then.
            'charge' => $this->payment->latestCharge?->id,
            'created' => $this->created,
            'currency' => $this->payment->currency,
            'metadata' => (object) $this->metadata,
            'payment_intent' => $this->payment->id,
            'reason' => $this->reason,
            'receipt_number' => null,
            'source_transfer_reversal' => null,
            'status' => $this->status,
            'transfer_reversal' => $this->transferReversal,
            ...($this->failure ?? []),
            // Stripe test mode gives this reason for its pending test card, checked on 2026-12-28.
            ...($this->status === 'pending' ? ['pending_reason' => 'insufficient_funds'] : []),
            'application' => $this->payment->application(),
            'customer' => $this->payment->customer,
            'customer_account' => null,
            // Stripe adds the reference later. Checked in Stripe test mode on 2026-12-29 for the money that it releases.
            'destination_details' => $this->isRelease ? ['card' => ['type' => 'pending'], 'type' => 'card'] : ['card' => ['reference_status' => 'pending', 'reference_type' => 'acquirer_reference_number', 'type' => 'refund'], 'type' => 'card'],
            'payment_method' => $this->payment->paymentMethod,
        ], $version);
    }
}
