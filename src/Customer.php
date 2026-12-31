<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/** @internal */
final class Customer
{
    public readonly string $id;

    public readonly int $created;

    public bool $isDeleted = false;

    public ?string $email = null;

    public ?string $name = null;

    public ?string $phone = null;

    public ?string $businessName = null;

    public ?string $individualName = null;

    /** @var array{custom_fields: list<array{name: string, value: string}>|null, footer: string|null, rendering_options: array{amount_tax_display: string|null, template: string|null}|null} What their invoices say. */
    public array $invoiceSettings = ['custom_fields' => null, 'footer' => null, 'rendering_options' => null];

    /** The first part of the numbers of their invoices, when a request chose it. */
    public ?string $invoicePrefix = null;

    public ?string $description = null;

    /** @var array<string, string|null>|null */
    public ?array $address = null;

    /** @var array<array-key, mixed> */
    public array $metadata = [];

    public ?string $defaultPaymentMethod = null;

    /** Their first card or bank account from before payment methods, or the one that was chosen since. */
    public ?string $defaultSource = null;

    /** @var array<array-key, mixed>|null */
    public ?array $shipping = null;

    /** @var list<string> */
    public array $locales = [];

    public string $taxExempt = 'none';

    /** Which can tell Stripe Tax where they are. */
    public ?string $ipAddress = null;

    /** @var (Closure(self): array<string, mixed>)|null What Stripe Tax knows about them. */
    public ?Closure $tax = null;

    /** Only the older API version can give a customer one. */
    public ?Discount $discount = null;

    /** The currency of their last subscription. */
    public ?string $currency = null;

    /** Whether they failed to pay an invoice that was left to them. */
    public bool $isDelinquent = false;

    /** The test clock that decides which time it is for them. */
    public ?Record $clock = null;

    /** @var (Closure(): list<Record>)|null Their tax IDs. */
    public ?Closure $taxIds = null;

    /** @var (Closure(): list<Source>)|null Their cards and bank accounts from before payment methods, the default first. */
    public ?Closure $sources = null;

    /** Where their billing credits are. */
    public ?Credits $credits = null;

    public int $invoices = 0;

    /** What they owe, or have as credit when it is negative, in their own currency. */
    public int $balance = 0;

    /** @var array<string, int> The same in other currencies, which Stripe keeps apart. */
    private array $otherBalances = [];

    /** @var array<string, CustomerBalanceTransaction> By ID, oldest first. */
    public array $balanceTransactions = [];

    public function __construct(public readonly ?string $account, ?Record $clock = null)
    {
        $this->id = Id::make('cus');
        $this->clock = $clock;
        $this->created = $this->now();
    }

    public function now(): int
    {
        return $this->clock?->number('frozen_time') ?? Clock::now();
    }

    /** @return list<Discount> */
    public function discounts(): array
    {
        return $this->discount === null ? [] : [$this->discount];
    }

    public function nextInvoiceNumber(): string
    {
        return sprintf('%s-%04d', $this->invoicePrefix(), ++$this->invoices);
    }

    public function balanceIn(string $currency): int
    {
        return $currency === ($this->currency ?? $currency) ? $this->balance : $this->otherBalances[$currency] ?? 0;
    }

    /**
     * @link https://docs.stripe.com/billing/customer/balance
     *
     * @param  'adjustment'|'applied_to_invoice'|'credit_note'|'initial'|'invoice_overpaid'|'invoice_too_small'|'unapplied_from_invoice'  $type
     */
    public function addToBalance(int $amount, string $currency, string $type, ?Invoice $invoice = null): CustomerBalanceTransaction
    {
        $this->currency ??= $currency; // The first amount decides which currency is theirs.
        $balance = $this->balanceIn($currency) + $amount;
        if ($currency === $this->currency) {
            $this->balance = $balance;
        } else {
            $this->otherBalances[$currency] = $balance;
        }
        $transaction = new CustomerBalanceTransaction($this->id, $type, $amount, $currency, $balance, $invoice?->id, $invoice?->now());
        if ($type === 'unapplied_from_invoice') {
            $undone = array_filter($this->balanceTransactions, fn (CustomerBalanceTransaction $other): bool => $other->invoice === $invoice?->id);
            $transaction->metadata = ['reversed_transaction' => array_key_last($undone)]; // Checked in Stripe test mode on 2026-12-28.
        }

        return $this->balanceTransactions[$transaction->id] = $transaction;
    }

    public function invoicePrefix(): string
    {
        return $this->invoicePrefix ?? strtoupper(substr(hash('sha256', $this->id), 0, 8));
    }

    /**
     * @link https://docs.stripe.com/api/customers/object
     * @link https://docs.stripe.com/api/customers/delete "deleted customers can still be retrieved"
     *
     * @return array<string, mixed>
     */
    public function toArray(ApiVersion $version): array
    {
        if ($this->isDeleted) {
            return ['id' => $this->id, 'object' => 'customer', 'deleted' => true];
        }

        return Specification::only('customer', [
            'id' => $this->id,
            'object' => 'customer',
            'address' => $this->address,
            'balance' => $this->balance,
            'created' => $this->created,
            'currency' => $this->currency,
            'default_source' => $this->defaultSource,
            'delinquent' => $this->isDelinquent,
            'description' => $this->description,
            'discount' => $this->discount?->toArray($version),
            'email' => $this->email,
            'invoice_prefix' => $this->invoicePrefix(),
            'invoice_settings' => [
                'custom_fields' => $this->invoiceSettings['custom_fields'],
                'default_payment_method' => $this->defaultPaymentMethod,
                'footer' => $this->invoiceSettings['footer'],
                'rendering_options' => $this->invoiceSettings['rendering_options'],
            ],
            'livemode' => false,
            'metadata' => (object) $this->metadata,
            'name' => $this->name,
            'next_invoice_sequence' => $this->invoices + 1,
            'phone' => $this->phone,
            'preferred_locales' => $this->locales,
            'shipping' => $this->shipping,
            'tax_exempt' => $this->taxExempt,
            'test_clock' => $this->clock?->id,
            'customer_account' => null,
            ...($this->businessName === null ? [] : ['business_name' => $this->businessName]),
            ...($this->individualName === null ? [] : ['individual_name' => $this->individualName]),
        ], $version);
    }
}
