<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a request wants to change about the items and periods of a subscription, and how that is paid.
 *
 * @internal
 */
final readonly class PlanChange
{
    /**
     * @param  non-empty-list<SubscriptionItem>  $items  All items after the change.
     * @param  'always_invoice'|'create_prorations'|'none'  $proration
     * @param  int|null  $from  From when it is prorated. Now when null.
     * @param  bool  $restarts  Whether a new billing cycle starts now.
     * @param  int|null  $trialEnd  When the trial now ends. Null when that stays the same.
     * @param  bool  $endsTrial  Whether the trial ends now.
     * @param  bool  $isLater  Whether the invoice for it waits for an hour, as with a schedule.
     * @param  list<InvoiceItem>  $fees  What it bills once.
     * @param  'allow_incomplete'|'default_incomplete'|'error_if_incomplete'|'pending_if_incomplete'  $payment
     */
    public function __construct(
        public array $items,
        public string $proration = 'create_prorations',
        public ?int $from = null,
        public bool $restarts = false,
        public ?int $trialEnd = null,
        public bool $endsTrial = false,
        public string $payment = 'allow_incomplete',
        public bool $isOffSession = false,
        public bool $isLater = false,
        public array $fees = [],
    ) {}

    /** @param  list<InvoiceItem>  $fees */
    public function later(array $fees = []): self
    {
        return new self($this->items, $this->proration, $this->from, $this->restarts, $this->trialEnd, $this->endsTrial, $this->payment, $this->isOffSession, isLater: true, fees: $fees);
    }

    /** @param  list<InvoiceItem>  $fees */
    public function with(array $fees): self
    {
        return new self($this->items, $this->proration, $this->from, $this->restarts, $this->trialEnd, $this->endsTrial, $this->payment, $this->isOffSession, $this->isLater, $fees);
    }

    public function changes(Subscription $subscription): bool
    {
        return $this->items !== $subscription->items || $this->restarts || $this->endsTrial || $this->trialEnd !== null;
    }
}
