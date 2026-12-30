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

    public ?Invoice $invoice = null;

    public ?string $description = null;

    public bool $isDiscountable = true;

    /** @var array<array-key, mixed> */
    public array $metadata = [];

    /** @var list<Discount> */
    public array $discounts = [];

    /** @var list<Record> */
    public array $taxRates = [];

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

    /**
     * What a change of a subscription costs or gives back for the rest of a period.
     *
     * @param  Debit|null  $credits  What it gives back. Null when it costs something.
     */
    public static function proration(Subscription $subscription, SubscriptionItem $item, Price $price, int $quantity, int $amount, string $description, int $start, int $end, ?Debit $credits): self
    {
        $proration = new self($subscription->customer, $price, $quantity, $amount, $subscription->account, $subscription->now());
        $proration->subscription = $subscription;
        $proration->clock = $subscription->clock;
        $proration->subscriptionItem = $item;
        $proration->taxRates = $item->taxRates;
        $proration->isProration = true;
        $proration->isDiscountable = false;
        $proration->description = $description;
        $proration->period = ['start' => $start, 'end' => $end];
        $proration->metadata = [];
        $proration->credits = $credits;
        $proration->isFrozen = ! $subscription->isClassic();
        $proration->countedDiscounts = $subscription->isClassic() ? [] : array_values(array_unique([...array_column([...$subscription->discounts, ...$item->discounts], 'id'), ...$credits?->countedDiscounts() ?? []]));
        $proration->creditedItems = $credits?->creditedByItem();

        return $proration;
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
        return array_values(array_filter($this->discounts, fn (Discount $discount): bool => ! $discount->isOnce()));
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
            ...($this->isProration ? ['net_amount' => $this->amount] : []),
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
            ...($this->isExplained() ? ['proration_details' => ['credited_items' => $this->creditedItems, 'discount_amounts' => array_map(fn (string $discount): array => ['amount' => 0, 'discount' => $discount], $this->countedDiscounts)]] : []),
            'quantity_decimal' => (string) $this->quantity,
        ], $version);
    }
}
