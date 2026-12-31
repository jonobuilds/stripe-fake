<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use stdClass;

/**
 * What a transfer looks like for the connected account that gets it: a payment by your platform, whose ID begins with py_.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/transfers/object#transfer_object-destination_payment
 */
final class ReceivedPayment
{
    public readonly string $id;

    public readonly int $created;

    public readonly string $balanceTransaction;

    /** What your platform took back. */
    public int $returned = 0;

    public ?string $fee = null;

    public ?int $feeAmount = null;

    /** @param  array<array-key, mixed>  $texts  Its description and metadata, when your platform gave them. */
    public function __construct(
        private readonly Record $transfer,
        public readonly string $account,
        private readonly int $amount,
        private readonly string $currency,
        private readonly array $texts = [],
    ) {
        $this->id = Id::make('py');
        $this->created = Clock::now();
        $this->balanceTransaction = Id::make('txn');
    }

    /** @return array<string, mixed> */
    public function toArray(ApiVersion $version): array
    {
        $empty = array_fill_keys([
            'customer', 'failure_balance_transaction', 'failure_code', 'failure_message', 'on_behalf_of', 'outcome', 'payment_intent',
            'payment_method', 'receipt_email', 'receipt_number', 'receipt_url', 'review', 'shipping', 'statement_descriptor', 'statement_descriptor_suffix',
            'transfer_data', 'transfer_group', 'calculated_statement_descriptor', ...($version->isBefore(ApiVersion::March2025) ? ['invoice'] : []),
        ], null);

        return [
            'id' => $this->id,
            'object' => 'charge',
            'amount' => $this->amount,
            'amount_captured' => $this->amount,
            'amount_refunded' => $this->returned,
            'application' => $this->fee === null ? null : Accounts::APPLICATION,
            'application_fee' => $this->fee,
            'application_fee_amount' => $this->feeAmount,
            'balance_transaction' => $this->balanceTransaction,
            'billing_details' => (new BillingDetails)->toArray($version),
            'captured' => true,
            'created' => $this->created,
            'currency' => $this->currency,
            'description' => $this->texts['description'] ?? null,
            'disputed' => false,
            'fraud_details' => new stdClass,
            'livemode' => false,
            'metadata' => (object) ($this->texts['metadata'] ?? []),
            'paid' => true,
            'payment_method_details' => ['stripe_account' => new stdClass, 'type' => 'stripe_account'],
            'refunded' => $this->returned === $this->amount,
            'source_transfer' => $this->transfer->id,
            'status' => 'succeeded',
            ...$empty,
        ];
    }
}
