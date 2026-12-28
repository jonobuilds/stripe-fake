<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** @internal */
final class Subscription
{
    public readonly string $id;

    /** @var 'active'|'canceled'|'incomplete'|'incomplete_expired'|'past_due'|'paused'|'trialing'|'unpaid' */
    public string $status = 'incomplete';

    public int $periodStart;

    public int $periodEnd;

    public ?string $defaultPaymentMethod = null;

    /** Whether the card that pays becomes the default of the subscription. */
    public string $saveDefaultPaymentMethod = 'off';

    /** @var list<string>|null */
    public ?array $paymentMethodTypes = null;

    /** What happens when the trial ends and there is no card. */
    public string $whenTrialEndsWithoutCard = 'create_invoice';

    public ?string $description = null;

    /** @var array<array-key, mixed> */
    public array $metadata = [];

    public ?Invoice $latestInvoice = null;

    public ?SetupIntent $pendingSetup = null;

    public bool $cancelsAtPeriodEnd = false;

    public ?int $canceledAt = null;

    public ?int $endedAt = null;

    public ?string $cancellationReason = null;

    public ?string $cancellationComment = null;

    public ?string $cancellationFeedback = null;

    public ?int $pausedAt = null;

    /** The periods since the billing cycle began, with the current one. */
    private int $periods;

    /** How many seconds this subscription is ahead of the clock of the test. */
    private int $ahead = 0;

    /** @param  non-empty-list<SubscriptionItem>  $items  All with the same interval. */
    public function __construct(
        public readonly string $customer,
        public readonly string $currency,
        public readonly array $items,
        public readonly int $created,
        public readonly ?int $trialEnd,
        public readonly ?string $account,
    ) {
        $this->id = Id::make('sub');
        $this->periodStart = $created;
        $this->periodEnd = $trialEnd ?? $items[0]->price->periodEnd($created);
        $this->periods = $trialEnd === null ? 1 : 0;
    }

    /** The time for this subscription. After a renewal that is later than for the test. */
    public function now(): int
    {
        return time() + $this->ahead;
    }

    /** Time never goes back. */
    public function moveTo(int $time): void
    {
        $this->ahead = max($this->ahead, $time - time());
    }

    /** The next period starts when this one, or the trial, is over. */
    public function startNextPeriod(): void
    {
        $this->periodStart = $this->periodEnd;
        $this->periodEnd = $this->items[0]->price->periodEnd($this->billingCycleStart(), ++$this->periods);
        $this->moveTo($this->periodStart);
        if ($this->status === 'trialing') {
            $this->status = 'active';
        }
    }

    public function hasEnded(): bool
    {
        return in_array($this->status, ['canceled', 'incomplete_expired'], true);
    }

    public function has(string $price): bool
    {
        return array_filter($this->items, fn (SubscriptionItem $item): bool => $item->price->id === $price) !== [];
    }

    /** Asking again renews the time. Checked in Stripe test mode on 2026-12-28. */
    public function cancelAtPeriodEnd(): void
    {
        $this->cancelsAtPeriodEnd = true;
        $this->canceledAt = $this->now();
        $this->cancellationReason = 'cancellation_requested';
    }

    /** It forgets why it was going to end. Checked in Stripe test mode on 2026-12-28. */
    public function keep(): void
    {
        $this->cancelsAtPeriodEnd = false;
        $this->canceledAt = null;
        $this->cancellationReason = $this->cancellationComment = $this->cancellationFeedback = null;
    }

    /** One that was already going to end keeps the time at which that was asked for. Checked in Stripe test mode on 2026-12-28. */
    public function cancelNow(): void
    {
        $this->status = $this->status === 'incomplete' ? 'incomplete_expired' : 'canceled';
        $this->cancelsAtPeriodEnd = false;
        $this->endedAt = $this->now();
        $this->canceledAt ??= $this->endedAt;
        $this->cancellationReason = 'cancellation_requested';
    }

    /** The period that was its last one is over. */
    public function reachPeriodEnd(): void
    {
        $this->status = 'canceled';
        $this->endedAt = $this->periodEnd;
        $this->canceledAt ??= $this->periodEnd;
        $this->cancellationReason = 'cancellation_requested';
        $this->moveTo($this->periodEnd);
    }

    /** The first payment was not made in time. */
    public function expire(): void
    {
        $this->status = 'incomplete_expired';
        $this->cancelsAtPeriodEnd = false;
        $this->endedAt = $this->now();
        $this->canceledAt ??= $this->endedAt;
    }

    /** Stripe has given up on an invoice. */
    public function endUnpaid(): void
    {
        $this->status = 'canceled';
        $this->endedAt = $this->now();
        $this->canceledAt ??= $this->endedAt;
        $this->cancellationReason = 'payment_failed';
    }

    /** The trial is over and there is no card. */
    public function pause(): void
    {
        $this->moveTo($this->periodEnd);
        $this->status = 'paused';
        $this->pausedAt = $this->periodEnd;
    }

    private function billingCycleStart(): int
    {
        return $this->trialEnd ?? $this->created;
    }

    /**
     * @link https://docs.stripe.com/api/subscriptions/object
     *
     * @return array<string, mixed>
     */
    public function toArray(ApiVersion $version): array
    {
        $isOlder = $version === ApiVersion::August2023;

        return [
            'id' => $this->id,
            'object' => 'subscription',
            'application' => null,
            'application_fee_percent' => null,
            'automatic_tax' => ['enabled' => false, ...($isOlder ? [] : ['disabled_reason' => null, 'liability' => null])],
            'billing_cycle_anchor' => $this->billingCycleStart(),
            'billing_thresholds' => null,
            'cancel_at' => $this->cancelsAtPeriodEnd ? $this->periodEnd : null,
            'cancel_at_period_end' => $this->cancelsAtPeriodEnd,
            'canceled_at' => $this->canceledAt,
            'cancellation_details' => [
                'comment' => $this->cancellationComment,
                'feedback' => $this->cancellationFeedback,
                'reason' => $this->cancellationReason,
                ...($isOlder ? [] : ['feedback_option' => null]),
            ],
            'collection_method' => 'charge_automatically',
            'created' => $this->created,
            'currency' => $this->currency,
            'customer' => $this->customer,
            'days_until_due' => null,
            'default_payment_method' => $this->defaultPaymentMethod,
            'default_source' => null,
            'default_tax_rates' => [],
            'description' => $this->description,
            'ended_at' => $this->endedAt,
            'items' => [
                'object' => 'list',
                'data' => array_map(fn (SubscriptionItem $item): array => $item->toArray($this, $version), $this->items),
                'has_more' => false,
                'url' => "/v1/subscription_items?subscription={$this->id}",
            ],
            'latest_invoice' => $this->latestInvoice?->id,
            'livemode' => false,
            'metadata' => (object) $this->metadata,
            'next_pending_invoice_item_invoice' => null,
            'on_behalf_of' => null,
            'pause_collection' => null,
            'payment_settings' => [
                'payment_method_options' => null,
                'payment_method_types' => $this->paymentMethodTypes,
                'save_default_payment_method' => $this->saveDefaultPaymentMethod,
            ],
            'pending_invoice_item_interval' => null,
            'pending_setup_intent' => $this->pendingSetup?->id,
            'pending_update' => null,
            'schedule' => null,
            'start_date' => $this->created,
            'status' => $this->status,
            'test_clock' => null,
            'transfer_data' => null,
            'trial_end' => $this->trialEnd,
            'trial_settings' => ['end_behavior' => [
                'missing_payment_method' => $this->whenTrialEndsWithoutCard,
                ...($isOlder ? [] : ['billing_cycle_anchor' => 'now']),
            ]],
            'trial_start' => $this->trialEnd === null ? null : $this->created,
            ...($isOlder ? [
                'current_period_end' => $this->periodEnd,
                'current_period_start' => $this->periodStart,
                'discount' => null,
            ] : [
                'billing_cycle_anchor_config' => null,
                'billing_mode' => ['flexible' => ['proration_discounts' => 'included'], 'type' => 'flexible', 'updated_at' => $this->created],
                'billing_schedules' => [],
                'collection_details' => null,
                'customer_account' => null,
                'discounts' => [],
                'invoice_settings' => ['account_tax_ids' => null, 'custom_fields' => null, 'description' => null, 'footer' => null, 'issuer' => ['type' => 'self']],
                'managed_payments' => ['enabled' => false],
                ...($this->status === 'paused' ? ['status_details' => ['paused' => [
                    'subscription' => ['type' => 'trial_end_without_payment_method'],
                    'transitioned_at' => $this->pausedAt,
                    'type' => 'subscription',
                ]]] : []),
            ]),
        ];
    }
}
