<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * A change of what a customer owes or has as credit.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/customer/balance
 */
final class CustomerBalanceTransaction
{
    public readonly string $id;

    public readonly int $created;

    public ?string $description = null;

    public ?string $creditNote = null;

    /** The page in Checkout that started the subscription of its invoice. */
    public ?string $checkoutSession = null;

    /** @var array<array-key, mixed> */
    public array $metadata = [];

    /** @param  'adjustment'|'applied_to_invoice'|'credit_note'|'initial'|'invoice_overpaid'|'invoice_too_small'|'unapplied_from_invoice'  $type */
    public function __construct(
        public readonly string $customer,
        public readonly string $type,
        public readonly int $amount,
        public readonly string $currency,
        public readonly int $endingBalance,
        public readonly ?string $invoice,
        ?int $created = null,
    ) {
        $this->id = Id::make('cbtxn');
        $this->created = $created ?? Clock::now();
    }

    /**
     * @link https://docs.stripe.com/api/customer_balance_transactions/object
     *
     * @return array<string, mixed>
     */
    public function toArray(ApiVersion $version): array
    {
        return Specification::only('customer_balance_transaction', [
            'id' => $this->id,
            'object' => 'customer_balance_transaction',
            'amount' => $this->amount,
            'created' => $this->created,
            'credit_note' => $this->creditNote,
            'currency' => $this->currency,
            'customer' => $this->customer,
            'description' => $this->description,
            'ending_balance' => $this->endingBalance,
            'invoice' => $this->checkoutSession === null ? $this->invoice : null,
            'livemode' => false,
            'metadata' => (object) $this->metadata,
            'type' => $this->type,
            'checkout_session' => $this->checkoutSession,
            'customer_account' => null,
        ], $version);
    }
}
