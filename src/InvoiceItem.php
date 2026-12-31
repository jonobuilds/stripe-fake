<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Something to bill a customer for: what the application adds itself, or what Stripe charges or credits when a
 * subscription changes. It waits for an invoice when it has none.
 *
 * @internal
 *
 * @link https://docs.stripe.com/invoicing/invoice-items
 */
final class InvoiceItem
{
    public readonly string $id;

    public readonly string $lineId;

    public readonly int $created;

    /** @var array{start: int, end: int} */
    public array $period;

    /** @var array{start: int|null, end: int|null, isFromNow: bool}|null What a request says about the time of a fee. */
    public ?array $chosenPeriod = null;

    public ?Invoice $invoice = null;

    public ?string $description = null;

    public bool $isDiscountable = true;

    /** Whether it costs nothing because a trial comes first. */
    public bool $isInTrial = false;

    /** @var array<array-key, mixed> */
    public array $metadata = [];

    /** @var list<Discount> */
    public array $discounts = [];

    /** @var list<Record> */
    public array $taxRates = [];

    /** @var list<array{rate: Record, amount: int, taxable: int, reason: string|null}> What a request said about the taxes of its line, whatever the amount becomes. */
    public array $taxAmounts = [];

    public ?Subscription $subscription = null;

    public ?SubscriptionItem $subscriptionItem = null;

    /** The ID of the test clock of its customer. */
    public ?string $clock = null;

    public bool $isProration = false;

    public bool $isDeleted = false;

    /** What it gives back. */
    public ?Debit $credits = null;

    /** @var list<string> Those that its amount counts already. */
    private array $countedDiscounts = [];

    /** @var list<array{discount: Discount, amount: int}> What discounts take off its amount, when its subscription itemizes them. */
    public array $itemized = [];

    /** @var list<array{discount: Discount, amount: int}> The same when it does not itemize them. */
    private array $included = [];

    /** Whether the line of its invoice shows the discounts that it counts. */
    public bool $listsDiscounts = false;

    /** Whether it was made with the flexible billing mode, which leaves less of it to change. Checked in Stripe test mode on 2026-12-29. */
    private bool $isFrozen = false;

    /** Whether it still waited when its subscription ended with a credit, or with its period. */
    public bool $isLast = false;

    /**
     * Whether it waited until its subscription ended. Its line then names the subscription item no more, and in the classic billing mode
     * the subscription neither. Checked in Stripe test mode on 2026-12-29.
     */
    public bool $isLeftOver = false;

    /** @var array<string, mixed>|null */
    private ?array $creditedItems = null;

    /** The quantity when it is no whole number. */
    public ?string $decimal = null;

    public function __construct(
        public readonly string $customer,
        public Price $price,
        public int $quantity,
        public int $amount,
        public readonly ?string $account,
        ?int $created = null,
    ) {
        $this->id = Id::make('ii');
        $this->lineId = Id::make('il');
        $this->created = $created ?? Clock::now();
        $this->period = ['start' => $this->created, 'end' => $this->created];
    }

    /** A fee is for this period, unless the request says otherwise. */
    public function covers(int $start, int $end, int $now): void
    {
        $this->period = ['start' => $this->chosenPeriod['start'] ?? (($this->chosenPeriod['isFromNow'] ?? false) ? $now : $start), 'end' => $this->chosenPeriod['end'] ?? $end];
    }

    /**
     * What a change of a subscription costs or gives back for the rest of a period.
     *
     * @param  Debit|null  $credits  What it gives back. Null when it costs something.
     * @param  list<array{discount: Discount, amount: int}>  $discounts  What is to come off the amount.
     * @param  bool  $isForEnd  Whether it is for a subscription that ends earlier.
     */
    public static function proration(Subscription $subscription, SubscriptionItem $item, Price $price, int $quantity, int $amount, string $description, int $start, int $end, ?Debit $credits, array $discounts = [], bool $isForEnd = false): self
    {
        $proration = new self($subscription->customer, $price, $quantity, $amount - Periods::off($discounts), $subscription->account, $subscription->now());
        $proration->subscription = $subscription;
        $proration->clock = $subscription->clock;
        $proration->subscriptionItem = $item;
        $proration->included = $discounts;
        $proration->taxRates = $subscription->isClassic() || $item->taxRates !== [] ? $item->taxRates : $credits?->taxRates() ?? [];
        $proration->isProration = true;
        $proration->isDiscountable = false;
        $proration->description = $description;
        $proration->period = ['start' => $start, 'end' => $end];
        $proration->metadata = [];
        $proration->credits = $credits;
        $proration->isFrozen = ! $subscription->isClassic();
        $proration->countedDiscounts = $subscription->isClassic() ? [] : array_values(array_unique([...array_column([...$item->discounts, ...$subscription->discounts], 'id'), ...$credits?->countedDiscounts() ?? []]));
        if ($subscription->mode === BillingMode::Itemized) {
            $proration->itemize();
        }
        $proration->creditedItems = $credits?->creditedByItem($subscription->isClassic() && ! $isForEnd);

        return $proration;
    }

    /** Shows its amount without its discounts, and those apart. */
    public function itemize(): void
    {
        $this->amount += Periods::off($this->included);
        [$this->itemized, $this->included] = [[...$this->itemized, ...$this->included], []];
    }

    /** What is left of its amount after the discounts that it itemizes. */
    public function net(): int
    {
        return $this->amount - Periods::off($this->itemized);
    }

    /**
     * An invoice takes it. The line then shows the discounts that it counts, unless one of them is over, or the subscription is.
     * Checked in Stripe test mode on 2026-12-30.
     */
    public function takenBy(Invoice $invoice): void
    {
        $this->invoice = $invoice;
        $own = $this->subscription === null || $this->subscription->hasEnded() ? [] : array_column($this->subscription->allDiscounts(), 'id');
        $this->listsDiscounts = $this->countedDiscounts !== [] && array_diff($this->countedDiscounts, $own) === [];
    }

    /** @return list<string> */
    public function countedDiscounts(): array
    {
        return $this->countedDiscounts;
    }

    /**
     * Whether Stripe shows more about a proration. The classic billing mode does so for what it gives back only, without naming a discount,
     * and nothing does at the end of a subscription. After a migration it does for older ones too. Checked in Stripe test mode on 2026-12-29.
     */
    private function isExplained(): bool
    {
        return $this->isProration && ! $this->isLast && ($this->credits !== null || $this->subscription?->isClassic() === false);
    }

    /** Whether it can still change, because its invoice is not final. */
    public function isEditable(): bool
    {
        return $this->invoice === null || $this->invoice->status === 'draft';
    }

    /** What one of them costs, in the smallest unit of the currency. */
    public function unitAmount(): ?string
    {
        if ($this->price->custom !== null) {
            return (string) $this->amount;
        }
        if (! $this->isProration) {
            return $this->price->amount;
        }

        return (string) ($this->quantity === 0 ? 0 : Rounding::nearest($this->amount / $this->quantity));
    }

    /** @return list<Discount> Those that are not for one invoice only. */
    public function lastingDiscounts(): array
    {
        return Discount::lasting($this->discounts);
    }

    /**
     * @link https://docs.stripe.com/api/invoiceitems/object
     *
     * @return array<string, mixed>
     */
    public function toArray(ApiVersion $version): array
    {
        if ($this->isDeleted) {
            return ['id' => $this->id, 'object' => 'invoiceitem', 'deleted' => true];
        }

        return Specification::only('invoiceitem', [
            'id' => $this->id,
            'object' => 'invoiceitem',
            'amount' => $this->amount,
            'currency' => $this->price->currency,
            'customer' => $this->customer,
            'date' => $this->created,
            'description' => $this->description,
            'discountable' => $this->isDiscountable,
            'discounts' => array_column($this->discounts, 'id'),
            'invoice' => $this->invoice?->id,
            'livemode' => false,
            'metadata' => (object) $this->metadata,
            'period' => $this->period,
            'proration' => $this->isProration,
            'quantity' => $this->quantity,
            'tax_rates' => TaxRates::show($this->taxRates, $version),
            'test_clock' => $this->clock,
            'price' => $this->price->toArray($version),
            'subscription' => $this->isLast ? null : $this->subscription?->id,
            ...($this->subscriptionItem === null || $this->isLast ? [] : ['subscription_item' => $this->subscriptionItem->id]),
            // For a proration Stripe test mode shows the whole amount here. Checked on 2026-12-28.
            'unit_amount' => $this->isProration ? $this->amount : Price::whole($this->price->amount),
            'unit_amount_decimal' => $this->isProration ? (string) $this->amount : $this->price->amount,
            'customer_account' => null,
            'frozen_fields' => $this->isFrozen ? ['pricing', 'quantity', 'discounts'] : [],
            'invoicing_rules' => [],
            ...($this->isProration || ! $this->isDiscountable ? ['net_amount' => $this->net()] : []),
            'parent' => $this->subscription === null || $this->isLast ? null : [
                'subscription_details' => [
                    'subscription' => $this->subscription->id,
                    ...($this->subscriptionItem === null ? [] : ['subscription_item' => $this->subscriptionItem->id]),
                ],
                'type' => 'subscription_details',
            ],
            'pricing' => [
                'price_details' => ['price' => $this->price->id, 'product' => $this->price->product],
                'type' => 'price_details',
                'unit_amount_decimal' => $this->isProration ? null : $this->price->amount,
            ],
            ...($this->isExplained() ? ['proration_details' => ['credited_items' => $this->creditedItems, 'discount_amounts' => $this->itemized === []
                ? array_map(fn (string $discount): array => ['amount' => 0, 'discount' => $discount], $this->countedDiscounts)
                : array_map(fn (array $one): array => ['amount' => $one['amount'], 'discount' => $one['discount']->id], $this->itemized)]] : []),
            'quantity_decimal' => $this->decimal ?? (string) $this->quantity,
        ], $version) + ($version->isBefore(ApiVersion::March2025) ? ['plan' => $this->price->recurring === null ? null : Plans::of($this->price)->toArray($version)] : []); // Checked in Stripe test mode on 2026-12-30.
    }
}
