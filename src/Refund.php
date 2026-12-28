<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** @internal */
final class Refund
{
    public readonly string $id;

    public readonly int $created;

    public string $status = 'succeeded';

    public readonly string $balanceTransaction;

    /** @var array{failure_reason: string, failure_balance_transaction: string}|null */
    public ?array $failure = null;

    /** What it took back from the connected account that had got the money. */
    public ?string $transferReversal = null;

    /** @param  array<array-key, mixed>  $metadata */
    public function __construct(
        public readonly PaymentIntent $payment,
        public readonly int $amount,
        public readonly ?string $reason,
        public array $metadata,
    ) {
        $this->id = Id::make('re');
        $this->created = time();
        $this->balanceTransaction = Id::make('txn');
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
        return [
            'id' => $this->id,
            'object' => 'refund',
            'amount' => $this->amount,
            'balance_transaction' => $this->balanceTransaction,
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
            ...($version !== ApiVersion::August2023 && $this->status === 'pending' ? ['pending_reason' => 'insufficient_funds'] : []),
            ...($version === ApiVersion::August2023 ? [] : [
                'application' => $this->payment->application(),
                'customer' => $this->payment->customer,
                'customer_account' => null,
                // Stripe adds the reference later.
                'destination_details' => ['card' => ['reference_status' => 'pending', 'reference_type' => 'acquirer_reference_number', 'type' => 'refund'], 'type' => 'card'],
                'payment_method' => $this->payment->paymentMethod,
            ]),
        ];
    }
}
