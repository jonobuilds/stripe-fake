<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use stdClass;

/**
 * One attempt to take money, as a payment shows it when "latest_charge" is expanded.
 *
 * It keeps what the payment and the card were like at that moment, and follows what happens to the money.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/charges/object
 */
final class Charge
{
    /**
     * What the bank advises after each of Stripe's test cards that decline: advice_code, network_advice_code and
     * network_decline_code. Checked in Stripe test mode on 2026-12-28. For other declines they stay null.
     */
    private const ADVICE = [
        'card_velocity_exceeded' => ['try_again_later', '02', '61'],
        'expired_card' => ['confirm_card_data', '03', '54'],
        'generic_decline' => ['try_again_later', null, '01'],
        'incorrect_cvc' => ['confirm_card_data', '03', 'N7'],
        'insufficient_funds' => ['try_again_later', '02', '51'],
        'lost_card' => ['do_not_try_again', '01', '41'],
        'processing_error' => ['try_again_later', null, '06'],
        'stolen_card' => ['do_not_try_again', '01', '43'],
    ];

    public readonly string $id;

    private readonly int $created;

    private readonly string $balanceTransaction;

    private readonly int $amount;

    private readonly PaymentMethod $card;

    private readonly ?string $customer;

    private readonly ?string $description;

    /** @var array<array-key, mixed> */
    private readonly array $metadata;

    private readonly ?string $statementDescriptorSuffix;

    private readonly ?string $transferGroup;

    /** @var list<Refund> */
    private array $refunds = [];

    /**
     * @param  array<string, string>|null  $failure  The error, when the bank turned it down.
     * @param  bool  $isDelayed  The money takes days to arrive.
     */
    public function __construct(
        private readonly PaymentIntent $payment,
        PaymentMethod $card,
        private readonly ?array $failure = null,
        private readonly bool $isDelayed = false,
    ) {
        $this->id = Id::make('ch');
        $this->created = time();
        $this->balanceTransaction = Id::make('txn');
        $this->amount = $payment->amount;
        $this->card = clone $card;
        $this->customer = $payment->customer;
        $this->description = $payment->description;
        $this->metadata = $payment->metadata;
        $this->statementDescriptorSuffix = $payment->statementDescriptorSuffix;
        $this->transferGroup = $payment->transferGroup;
    }

    public function addRefund(Refund $refund): void
    {
        $this->refunds[] = $refund;
    }

    /** What Stripe shows while money is on its way, and after a refund failed, was never compared with Stripe test mode. */
    public function isKnown(): bool
    {
        $hasFailedRefund = array_filter($this->refunds, fn (Refund $refund): bool => $refund->status === 'failed') !== [];

        return ! $hasFailedRefund && (! $this->isDelayed || $this->payment->status === 'succeeded');
    }

    /** @return array<string, mixed> */
    public function toArray(ApiVersion $version): array
    {
        $captured = $this->payment->amountReceived;
        $isCaptured = $captured > 0;
        $returned = array_sum(array_map(fn (Refund $refund): int => $refund->amount, $this->refunds));
        $released = $this->released($version, $captured);

        return [
            'id' => $this->id,
            'object' => 'charge',
            'amount' => $this->amount,
            'amount_captured' => $captured,
            'amount_refunded' => $returned + $released,
            'application' => null,
            'application_fee' => null,
            'application_fee_amount' => null,
            'balance_transaction' => $isCaptured && ! $this->waitsForBalance() ? $this->balanceTransaction : null,
            'billing_details' => $this->card->billingDetails->toArray($version),
            // The real one starts with the name of your business.
            'calculated_statement_descriptor' => substr('STRIPE-FAKE'.($this->statementDescriptorSuffix === null ? '' : "* {$this->statementDescriptorSuffix}"), 0, 22),
            'captured' => $isCaptured,
            'created' => $this->created,
            'currency' => $this->payment->currency,
            'customer' => $this->customer,
            'description' => $this->description,
            'disputed' => false,
            'failure_balance_transaction' => null,
            'failure_code' => $this->failure['code'] ?? null,
            'failure_message' => $this->failure['message'] ?? null,
            'fraud_details' => new stdClass,
            'livemode' => false,
            'metadata' => (object) $this->metadata,
            'on_behalf_of' => null,
            'outcome' => $this->outcome($version),
            'paid' => $this->failure === null,
            'payment_intent' => $this->payment->id,
            'payment_method' => $this->card->id,
            'payment_method_details' => ['card' => $this->cardDetails($version), 'type' => 'card'],
            'radar_options' => new stdClass,
            'receipt_email' => $this->payment->receiptEmail, // Changes with the payment, unlike the rest. Checked in Stripe test mode on 2026-12-28.
            'receipt_number' => null,
            'receipt_url' => $this->failure === null ? "https://pay.stripe.com/receipts/payment/{$this->id}" : null,
            'refunded' => ($isCaptured && $returned === $captured) || $released === $this->amount,
            'review' => null,
            'shipping' => null,
            'source_transfer' => null,
            'statement_descriptor' => null,
            'statement_descriptor_suffix' => $this->statementDescriptorSuffix,
            'status' => $this->failure === null ? 'succeeded' : 'failed',
            'transfer_data' => null,
            'transfer_group' => $this->transferGroup,
            ...($version === ApiVersion::August2023 ? ['invoice' => $this->payment->invoice?->id] : []),
        ];
    }

    /** The older version counts money that was held but never taken as refunded. Checked in Stripe test mode on 2026-12-28. */
    private function released(ApiVersion $version, int $captured): int
    {
        $isOver = in_array($this->payment->status, ['succeeded', 'canceled'], true);

        return $version === ApiVersion::August2023 && $this->failure === null && $isOver ? $this->amount - $captured : 0;
    }

    /**
     * With automatic_async Stripe adds the balance transaction some time after the payment. In Stripe test mode it
     * was still missing after two seconds, and there after a refund. Checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/payments/payment-intents/asynchronous-capture
     */
    private function waitsForBalance(): bool
    {
        return $this->payment->captureMethod === 'automatic_async' && $this->refunds === [];
    }

    /**
     * @link https://docs.stripe.com/api/charges/object#charge_object-outcome
     *
     * @return array<string, mixed>
     */
    private function outcome(ApiVersion $version): array
    {
        $reason = $this->failure === null ? null : $this->failure['decline_code'] ?? $this->failure['code'];
        [$advice, $networkAdvice, $networkDecline] = self::ADVICE[$reason ?? ''] ?? [null, null, null];

        return [
            'network_status' => $reason === null ? 'approved_by_network' : 'declined_by_network',
            'reason' => $reason,
            'risk_level' => 'normal',
            'risk_score' => 20,
            'seller_message' => $reason === null ? 'Payment complete.' : "The bank returned the decline code `{$reason}`.",
            'type' => $reason === null ? 'authorized' : 'issuer_declined',
            ...($version === ApiVersion::August2023 ? [] : [
                'advice_code' => $advice,
                'network_advice_code' => $networkAdvice,
                'network_decline_code' => $networkDecline,
            ]),
        ];
    }

    /**
     * @link https://docs.stripe.com/api/charges/object#charge_object-payment_method_details-card
     *
     * @return array<string, mixed>
     */
    private function cardDetails(ApiVersion $version): array
    {
        [$brand, $last4, $funding, $country] = TestCards::details($this->card->testCard);

        return [
            'amount_authorized' => $this->failure === null ? $this->amount : null,
            'brand' => $brand,
            'checks' => [...$this->card->billingDetails->checks('pass'), 'cvc_check' => 'pass'],
            'country' => $country,
            'exp_month' => $this->card->expiryMonth,
            'exp_year' => $this->card->expiryYear,
            'extended_authorization' => ['status' => 'disabled'],
            'fingerprint' => $this->card->fingerprint(),
            'funding' => $funding,
            'incremental_authorization' => ['status' => 'unavailable'],
            'installments' => null,
            'last4' => $last4,
            'mandate' => null,
            'multicapture' => ['status' => 'unavailable'],
            'network' => $brand,
            'network_token' => ['used' => false],
            'overcapture' => ['maximum_amount_capturable' => $this->amount, 'status' => 'unavailable'],
            'three_d_secure' => null,
            'wallet' => null,
            ...($version === ApiVersion::August2023 ? [] : [
                'authorization_code' => $this->failure === null ? '123456' : null,
                'electronic_commerce_indicator' => '07',
                'network_transaction_id' => '123456789012345',
                'regulated_status' => 'unregulated',
                'transaction_link_id' => null,
                // Seven days in Stripe test mode, checked on 2026-12-28.
                ...($this->payment->captureMethod === 'manual' && $this->failure === null ? ['capture_before' => $this->created + 7 * 24 * 60 * 60] : []),
            ]),
        ];
    }
}
