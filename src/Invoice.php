<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * An invoice for one period of a subscription. The first one is finalised at once, and the others start as a draft.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/subscriptions/overview
 */
final class Invoice
{
    public readonly string $id;

    public readonly int $created;

    public readonly int $amount;

    public readonly ?string $account;

    private const HOUR = 60 * 60;

    /** Stripe chooses the time of each retry. This is the fake's own: https://docs.stripe.com/billing/revenue-recovery/smart-retries */
    private const UNTIL_NEXT_ATTEMPT = 48 * self::HOUR;

    /** @var 'draft'|'open'|'paid'|'void' */
    public string $status = 'draft';

    public ?PaymentIntent $payment = null;

    /** Set when the invoice is finalised. */
    public ?string $number = null;

    public bool $isAttempted = false;

    public int $attemptCount = 0;

    /** Whether Stripe goes on trying to collect the money. */
    public bool $isCollecting = false;

    /** When Stripe tries again by itself. */
    public ?int $nextAttemptAt = null;

    /** Whether it starts the subscription. */
    public readonly bool $isFirst;

    /** @var array{start: int, end: int} What came before it. For the first invoice that is nothing. */
    private readonly array $period;

    private ?int $finalizedAt = null;

    private readonly string $paymentId;

    private ?int $paidAt = null;

    private ?int $voidedAt = null;

    /** @var array<string, mixed> The customer as they were when the invoice was finalised. */
    private readonly array $customer;

    /** @var array<array-key, mixed> */
    private readonly array $metadata;

    /** @var list<string>|null */
    private readonly ?array $paymentMethodTypes;

    /** @param  list<InvoiceLine>  $lines */
    public function __construct(public readonly Subscription $subscription, Customer $customer, private readonly array $lines)
    {
        $this->id = Id::make('in');
        $this->paymentId = Id::make('inpay');
        $this->created = $subscription->periodStart;
        $this->isFirst = $subscription->latestInvoice === null;
        $this->period = ['start' => $subscription->latestInvoice->lines[0]->period['start'] ?? $this->created, 'end' => $this->created];
        $this->account = $subscription->account;
        $this->amount = array_sum(array_map(fn (InvoiceLine $line): int => $line->amount, $lines));
        $this->customer = [
            'customer' => $customer->id,
            'customer_address' => $customer->address,
            'customer_email' => $customer->email,
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
        ];
        $this->metadata = $subscription->metadata;
        $this->paymentMethodTypes = $subscription->paymentMethodTypes;
    }

    /** @link https://docs.stripe.com/billing/invoices/subscription "Stripe waits one hour" before it finalises the invoice of a renewal. */
    public function collectLater(): void
    {
        $this->isCollecting = true;
        $this->nextAttemptAt = $this->created + self::HOUR;
    }

    public function finalize(string $number): void
    {
        $this->status = 'open';
        $this->number = $number;
        $this->finalizedAt = $this->nextAttemptAt ?? $this->created;
        $this->nextAttemptAt = null;
        $this->subscription->moveTo($this->finalizedAt);
    }

    public function planNextAttempt(): void
    {
        $this->nextAttemptAt = $this->subscription->now() + self::UNTIL_NEXT_ATTEMPT;
    }

    public function stopCollecting(): void
    {
        $this->isCollecting = false;
        $this->nextAttemptAt = null;
    }

    /** How attempts are counted comes from Stripe test mode, checked on 2026-12-28. The first one counts, and what the customer does after it does not. */
    public function pay(): void
    {
        $this->status = 'paid';
        $this->isAttempted = true;
        $this->attemptCount = $this->amount === 0 ? 0 : max(1, $this->attemptCount);
        $this->stopCollecting();
        $this->paidAt = $this->subscription->now();
    }

    public function fail(): void
    {
        $this->isAttempted = true;
        $this->attemptCount = max(1, $this->attemptCount);
    }

    /** @link https://docs.stripe.com/api/invoices/void */
    public function void(): void
    {
        $this->status = 'void';
        $this->stopCollecting();
        $this->voidedAt = $this->subscription->now();
    }

    /**
     * Newer API versions show this only when a request asks for it with expand.
     *
     * @link https://docs.stripe.com/api/invoice-payment/object
     *
     * @return array<string, mixed>
     */
    public function payments(): array
    {
        return [
            'object' => 'list',
            'data' => $this->payment === null ? [] : [[
                'id' => $this->paymentId,
                'object' => 'invoice_payment',
                'amount_paid' => $this->status === 'paid' ? $this->amount : null,
                'amount_requested' => $this->amount,
                'created' => $this->finalizedAt,
                'currency' => $this->subscription->currency,
                'invoice' => $this->id,
                'is_default' => true,
                'livemode' => false,
                'payment' => ['payment_intent' => $this->payment->id, 'type' => 'payment_intent'],
                'status' => ['draft' => 'open', 'open' => 'open', 'paid' => 'paid', 'void' => 'canceled'][$this->status],
                'status_transitions' => ['canceled_at' => $this->voidedAt, 'paid_at' => $this->paidAt],
            ]],
            'has_more' => false,
            'url' => '/v1/invoices/payments',
        ];
    }

    /**
     * What the browser needs to pay. Shown only when a request asks for it with expand.
     *
     * @link https://docs.stripe.com/api/invoices/object#invoice_object-confirmation_secret
     *
     * @return array<string, string>|null
     */
    public function confirmationSecret(): ?array
    {
        return $this->payment === null ? null : ['client_secret' => $this->payment->clientSecret(), 'type' => 'payment_intent'];
    }

    /**
     * @link https://docs.stripe.com/api/invoices/object
     *
     * @return array<string, mixed>
     */
    public function toArray(ApiVersion $version): array
    {
        $isOlder = $version === ApiVersion::August2023;
        $isPaid = $this->status === 'paid';
        $isDraft = $this->status === 'draft';

        return [
            'id' => $this->id,
            'object' => 'invoice',
            'account_country' => null, // The country and name of your business.
            'account_name' => null,
            'account_tax_ids' => null,
            'amount_due' => $this->amount,
            'amount_paid' => $isPaid ? $this->amount : 0,
            'amount_remaining' => $isPaid ? 0 : $this->amount,
            'amount_shipping' => 0,
            'application' => null,
            'attempt_count' => $this->attemptCount,
            'attempted' => $this->isAttempted,
            'auto_advance' => $this->isCollecting,
            'automatic_tax' => ['enabled' => false, 'status' => null, ...($isOlder ? [] : ['disabled_reason' => null, 'liability' => null, 'provider' => null])],
            'billing_reason' => $this->isFirst ? 'subscription_create' : 'subscription_cycle',
            'collection_method' => 'charge_automatically',
            'created' => $this->created,
            'currency' => $this->subscription->currency,
            'custom_fields' => null,
            ...$this->customer,
            'customer_shipping' => null,
            'customer_tax_exempt' => 'none',
            'customer_tax_ids' => [],
            'default_payment_method' => null,
            'default_source' => null,
            'default_tax_rates' => [],
            'description' => null,
            'discounts' => [],
            'due_date' => null,
            'effective_at' => $this->finalizedAt,
            'ending_balance' => $isDraft ? null : 0,
            'footer' => null,
            'from_invoice' => null,
            'hosted_invoice_url' => $isDraft ? null : "https://invoice.stripe.com/i/{$this->id}",
            'invoice_pdf' => $isDraft ? null : "https://pay.stripe.com/invoice/{$this->id}/pdf",
            'last_finalization_error' => null,
            'latest_revision' => null,
            'lines' => [
                'object' => 'list',
                'data' => array_map(fn (InvoiceLine $line): array => $line->toArray($this, $version), $this->lines),
                'has_more' => false,
                'url' => "/v1/invoices/{$this->id}/lines",
            ],
            'livemode' => false,
            'metadata' => (object) [],
            'next_payment_attempt' => $this->nextAttemptAt,
            'number' => $this->number,
            'on_behalf_of' => null,
            'payment_settings' => ['default_mandate' => null, 'payment_method_options' => null, 'payment_method_types' => $this->paymentMethodTypes],
            'period_end' => $this->period['end'],
            'period_start' => $this->period['start'],
            'post_payment_credit_notes_amount' => 0,
            'pre_payment_credit_notes_amount' => 0,
            'receipt_number' => null,
            'rendering' => null,
            'shipping_cost' => null,
            'shipping_details' => null,
            'starting_balance' => 0,
            'statement_descriptor' => null,
            'status' => $this->status,
            'status_transitions' => ['finalized_at' => $this->finalizedAt, 'marked_uncollectible_at' => null, 'paid_at' => $this->paidAt, 'voided_at' => $this->voidedAt],
            'subtotal' => $this->amount,
            'subtotal_excluding_tax' => $this->amount,
            'test_clock' => null,
            'total' => $this->amount,
            'total_discount_amounts' => [],
            'total_excluding_tax' => $this->amount,
            'webhooks_delivered_at' => $this->created,
            ...($isOlder ? [
                'application_fee_amount' => null,
                'charge' => $this->payment?->latestCharge?->id,
                'discount' => null,
                'paid' => $isPaid,
                'paid_out_of_band' => false,
                'payment_intent' => $this->payment?->id,
                'quote' => null,
                'subscription' => $this->subscription->id,
                'subscription_details' => ['metadata' => (object) $this->metadata],
                'tax' => null,
                'total_tax_amounts' => [],
                'transfer_data' => null,
            ] : [
                'amount_overpaid' => 0,
                'amount_paid_off_stripe' => 0, // The specification requires it, but Stripe test mode leaves it out. Checked on 2026-12-28.
                'automatically_finalizes_at' => $isDraft ? $this->nextAttemptAt : null,
                'customer_account' => null,
                'issuer' => ['type' => 'self'],
                'parent' => [
                    'quote_details' => null,
                    'subscription_details' => ['metadata' => (object) $this->metadata, 'subscription' => $this->subscription->id],
                    'type' => 'subscription_details',
                ],
                'total_pretax_credit_amounts' => [],
                'total_taxes' => [],
            ]),
        ];
    }
}
