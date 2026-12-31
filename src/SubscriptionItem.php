<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** @internal */
final readonly class SubscriptionItem
{
    public string $id;

    public int $created;

    /**
     * @param  array<array-key, mixed>  $metadata
     * @param  list<Debit>  $debits  What was billed for its current period, which a change gives back in part.
     * @param  list<Discount>  $discounts
     * @param  list<Record>  $taxRates
     * @param  array{number: int, time: int}|null  $countsFrom  The last report of use before it got its price, and when that was. Null for its first price.
     * @param  int|null  $usageThreshold  How much use makes an invoice before the period is over.
     * @param  int|null  $since  When a trial offer was over, in the middle of a period.
     */
    public function __construct(
        public Price $price,
        public int $quantity,
        public array $metadata,
        ?int $created = null,
        ?string $id = null,
        public array $debits = [],
        public array $discounts = [],
        public array $taxRates = [],
        public ?array $countsFrom = null,
        public ?int $usageThreshold = null,
        public ?OfferedTrial $trial = null,
        public ?int $since = null,
    ) {
        $this->id = $id ?? Id::make('si');
        $this->created = $created ?? Clock::now();
    }

    /**
     * @param  array<array-key, mixed>  $metadata
     * @param  list<Discount>  $discounts
     * @param  list<Record>  $taxRates
     */
    public function changedTo(Price $price, int $quantity, array $metadata, array $discounts, array $taxRates): self
    {
        return new self($price, $quantity, $metadata, $this->created, $this->id, $this->debits, $discounts, $taxRates, $this->countsFrom, $this->usageThreshold, $price === $this->price ? $this->trial : null, $this->since);
    }

    /**
     * A meter counts for the price that an item has. Usage records count for the last one. Checked in Stripe test mode on 2026-12-29.
     *
     * @param  int  $number  The last report until now.
     */
    public function countedFrom(int $number, int $time): self
    {
        return new self($this->price, $this->quantity, $this->metadata, $this->created, $this->id, $this->debits, $this->discounts, $this->taxRates, ['number' => $number, 'time' => $time], $this->usageThreshold, $this->trial, $this->since);
    }

    /** @param  list<Debit>  $debits */
    public function withDebits(array $debits): self
    {
        return new self($this->price, $this->quantity, $this->metadata, $this->created, $this->id, $debits, $this->discounts, $this->taxRates, $this->countsFrom, $this->usageThreshold, $this->trial, $this->since);
    }

    /** With what the same item was billed, and from when its use counts. */
    public function billedAs(self $other): self
    {
        return new self($this->price, $this->quantity, $this->metadata, $this->created, $this->id, $other->debits, $this->discounts, $this->taxRates, $other->countsFrom, $this->usageThreshold, $this->trial, $this->since);
    }

    /** From now on it has the price of a trial offer, or no longer. */
    public function inTrial(?OfferedTrial $trial): self
    {
        return new self($this->price, $this->quantity, $this->metadata, $this->created, $this->id, $this->debits, $this->discounts, $this->taxRates, $this->countsFrom, $this->usageThreshold, $trial, $this->since);
    }

    /** With the price that follows its trial. */
    public function afterTrial(): self
    {
        return $this->trial === null ? $this : new self($this->trial->next, $this->quantity, $this->metadata, $this->created, $this->id, $this->debits, $this->discounts, $this->taxRates, $this->countsFrom, $this->usageThreshold, null, $this->trial->end);
    }

    /** @link https://docs.stripe.com/api/subscriptions/create#create_subscription-items-billing_thresholds */
    public function billedFrom(?int $usage): self
    {
        return new self($this->price, $this->quantity, $this->metadata, $this->created, $this->id, $this->debits, $this->discounts, $this->taxRates, $this->countsFrom, $usage, $this->trial, $this->since);
    }

    /** Until when it was billed. Zero when nothing of that is left. */
    public function billedEnd(): int
    {
        return max([0, ...array_map(fn (Debit $debit): int => $debit->period['end'], $this->debits)]);
    }

    /** @param  list<Discount>  $discounts */
    public function withDiscounts(array $discounts): self
    {
        return $this->changedTo($this->price, $this->quantity, $this->metadata, $discounts, $this->taxRates);
    }

    /** @param  bool  $isMore  Whether it adds to what was billed before, for a time that this did not cover. */
    public function billedWith(Debit $debit, bool $isMore): self
    {
        return $this->withDebits($isMore ? [...$this->debits, $debit] : [$debit]);
    }

    public function billedUntil(int $end): self
    {
        $debits = array_values(array_filter($this->debits, fn (Debit $debit): bool => $debit->period['start'] < $end));

        return $this->withDebits(array_map(fn (Debit $debit): Debit => $debit->until($end), $debits));
    }

    public function isMetered(): bool
    {
        return $this->price->isMetered();
    }

    /** For the invoice line of what was used. */
    public function used(int $quantity): self
    {
        return $this->changedTo($this->price, $quantity, $this->metadata, $this->discounts, $this->taxRates);
    }

    public function costs(): int
    {
        return $this->price->total($this->quantity);
    }

    public function costsTheSameAs(self $other): bool
    {
        return $this->price === $other->price && $this->quantity === $other->quantity && $this->trial === $other->trial;
    }

    /**
     * @link https://docs.stripe.com/api/subscription_items/object
     *
     * @return array<string, mixed>
     */
    public function toArray(Subscription $subscription, ApiVersion $version): array
    {
        ['start' => $start, 'end' => $end] = $subscription->periodOf($this);

        return Specification::only('subscription_item', [
            'id' => $this->id,
            'object' => 'subscription_item',
            'billing_thresholds' => $this->usageThreshold === null ? null : ['usage_gte' => $this->usageThreshold],
            'created' => $this->created,
            'metadata' => (object) $this->metadata,
            'price' => $this->price->toArray($version),
            ...($this->isMetered() ? [] : ['quantity' => $this->quantity]),
            'subscription' => $subscription->id,
            'tax_rates' => TaxRates::show($this->taxRates, $version),
            'current_period_end' => $end,
            'current_period_start' => $subscription->status === 'paused' && ! $subscription->isClassic() ? max($start, $this->created) : $start, // Checked in Stripe test mode on 2026-12-30.
            'current_trial' => $this->trial?->toArray(),
            'discounts' => array_column($this->discounts, 'id'),
        ], $version) + ['plan' => Plans::of($this->price)->toArray($version)]; // Every version still shows it. Checked in Stripe test mode on 2026-12-30.
    }
}
