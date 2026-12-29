<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use stdClass;

/**
 * What an AI agent gives a shop, so that it can charge the card of the agent's customer within limits.
 *
 * Stripe's specification of stable API versions does not have it, so its fields are here. Checked in Stripe test mode on 2026-12-29.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/shared-payment/granted-token/object?api-version=2026-09-30.preview
 */
final class SharedPaymentToken
{
    public readonly string $id;

    public readonly int $created;

    public ?int $deactivatedAt = null;

    /** consumed, expired or revoked. */
    public ?string $deactivatedReason = null;

    public int $amountCaptured = 0;

    /** The last payment that was confirmed with it, which can still be unfinished. */
    public ?PaymentIntent $payment = null;

    /**
     * @param  PaymentMethod  $card  The customer's, which the shop never sees itself.
     * @param  array{interval: string, interval_count: int}|null  $recurring
     * @param  array<array-key, mixed>  $metadata
     */
    public function __construct(
        public readonly ?string $account,
        public readonly PaymentMethod $card,
        public readonly string $currency,
        public readonly int $maxAmount,
        public int $expiresAt,
        public readonly ?array $recurring,
        private readonly array $metadata,
    ) {
        $this->id = Id::make('spt');
        $this->created = Clock::now();
    }

    public function isActive(): bool
    {
        return $this->deactivatedReason === null;
    }

    /** Whether a payment that has not ended yet was confirmed with it. */
    public function isInUse(): bool
    {
        return in_array($this->payment?->status, ['processing', 'requires_action', 'requires_capture', 'requires_confirmation'], true);
    }

    public function deactivate(string $reason, int $at): void
    {
        $this->deactivatedReason = $reason;
        $this->deactivatedAt = $at;
    }

    /**
     * @param  bool  $isPreview  Only a .preview version shows whether the limit is for each month or the like.
     * @return array<string, mixed>
     */
    public function toArray(ApiVersion $version, bool $isPreview = false): array
    {
        return [
            'id' => $this->id,
            'object' => 'shared_payment.granted_token',
            'agent_details' => ['network_business_profile' => 'profile_test_61StripeFakeAgent'],
            'created' => $this->created,
            'deactivated_at' => $this->deactivatedAt,
            'deactivated_reason' => $this->deactivatedReason,
            'livemode' => false,
            'payment_method_details' => $this->isActive()
                ? ['billing_details' => $this->card->billingDetails->toArray($version), 'card' => $this->card->shared(), 'type' => $this->card->type()]
                : null,
            'shared_metadata' => $this->metadata === [] ? new stdClass : $this->metadata,
            'usage_details' => ['amount_captured' => ['currency' => $this->currency, 'value' => $this->amountCaptured]],
            'usage_limits' => [
                'currency' => $this->currency,
                'expires_at' => $this->expiresAt,
                'max_amount' => $this->maxAmount,
                ...($isPreview ? [
                    'recurring' => $this->recurring,
                    'recurring_interval' => ($this->recurring['interval_count'] ?? null) === 1 && $this->recurring['interval'] !== 'day' ? $this->recurring['interval'] : null,
                ] : []),
            ],
        ];
    }
}
