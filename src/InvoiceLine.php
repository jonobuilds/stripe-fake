<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * One line of an invoice: a period of a subscription, or an invoice item. An item can still change while the invoice is a
 * draft, and its line changes with it.
 *
 * @internal
 */
final class InvoiceLine
{
    public readonly string $id;

    /**
     * What a request says about the line of a subscription, which leaves the subscription alone. Null for what it does not say. Checked in Stripe test mode on 2026-12-31.
     *
     * @link https://docs.stripe.com/api/invoice-line-item/update
     *
     * @var array{discounts: list<Discount>, taxRates: list<Record>, taxAmounts: list<array{rate: Record, amount: int, taxable: int, reason: string|null}>, metadata: array<array-key, mixed>}|null
     */
    public ?array $own = null;

    /**
     * @param  array{start: int, end: int}|null  $period  What it pays for, which stays the same when the subscription goes on. An invoice item has its own.
     * @param  PricePart|null  $part  What it bills of the price. An invoice item bills the whole.
     */
    private function __construct(
        public readonly InvoiceItem|SubscriptionItem $item,
        private readonly ?Subscription $subscription,
        public readonly string $product = '',
        private readonly ?array $period = null,
        private readonly ?PricePart $part = null,
        private readonly string $description = '',
        ?string $id = null,
    ) {
        $this->id = $id ?? ($item instanceof InvoiceItem ? $item->lineId : Id::make('il'));
    }

    /**
     * What a subscription costs for a period. A tiered price can have several lines.
     *
     * @param  array{start: int, end: int}|null  $period  The current one when null.
     * @return non-empty-list<self>
     */
    public static function ofPeriod(Subscription $subscription, SubscriptionItem $item, string $product, ?array $period = null): array
    {
        // With the classic billing mode, the line of a later trial goes back to the first one. Checked in Stripe test mode on 2026-12-29.
        ['start' => $start, 'end' => $end] = $subscription->periodOf($item);
        $start = $subscription->isTrialPeriod() && $subscription->isClassic() ? $subscription->trialStart ?? $start : $start;
        // One that ends before its trial still shows the whole trial, unless an update made that shorter. Checked in Stripe test mode on 2026-12-29.
        $end = $subscription->isTrialPeriod() && $subscription->isClassic() ? $subscription->trialEnd ?? $end : $end;
        $period ??= ['start' => $start, 'end' => $end];

        return $subscription->isTrialPeriod() && ! $item->isMetered() // Usage says itself whether it was free.
            ? [self::ofNothing($subscription, $item, $product, $period, isTrial: true)]
            : array_map(fn (PricePart $part): self => new self($item, $subscription, $product, $period, $part, $item->trial === null ? self::describe($part, $product, $item->price) : "Trial offer for {$part->quantity} × {$product}"), $item->price->parts($item->quantity));
    }

    /**
     * A period that is billed ahead, or one that is shorter than usual after a trial offer.
     *
     * @param  array{start: int, end: int, length: int}  $period  The length is that of a whole one.
     * @return non-empty-list<self>
     */
    public static function ahead(Subscription $subscription, SubscriptionItem $item, string $product, array $period): array
    {
        return array_map(
            fn (PricePart $part): self => new self($item, $subscription, $product, ['start' => $period['start'], 'end' => $period['end']], new PricePart($part->quantity, $part->unit, Periods::share($part->amount, $period['end'] - $period['start'], $period['length']), $part->tier), self::describe($part, $product, $item->price)),
            $item->price->parts($item->quantity),
        );
    }

    /**
     * The one line of a trial, or of a first period that is billed by usage. Not even a tier with a flat amount costs anything then.
     *
     * Checked in Stripe test mode on 2026-12-28.
     *
     * @param  array{start: int, end: int}  $period
     */
    public static function ofNothing(Subscription $subscription, SubscriptionItem $item, string $product, array $period, bool $isTrial = false): self
    {
        $isTrial = $isTrial || $subscription->isTrialPeriod();
        $part = new PricePart($item->quantity, $isTrial ? '0' : $item->price->unit(), 0);

        $description = match (true) {
            ! $isTrial => self::describe($item->price->parts($item->quantity)[0], $product, $item->price),
            ! $subscription->isClassic() => "Free trial for {$item->quantity} × {$product}",
            $item->isMetered() => "{$item->quantity} × {$product} (Free trial)",
            default => "Trial period for {$product}",
        };

        return new self($item, $subscription, $product, $period, $part, $description);
    }

    /** Such as "1 × Gold (at $20.00 / month)". Checked in Stripe test mode on 2027-01-01. */
    private static function describe(PricePart $part, string $product, Price $price): string
    {
        return ($part->unit === null ? '' : "{$part->quantity} × ")."{$product} ({$price->written($part)})";
    }

    /** @param  string|null  $id  Of the line that this one takes the place of. */
    public static function ofItem(InvoiceItem $item, ?string $id = null): self
    {
        return new self($item, $item->subscription, id: $id);
    }

    /** The same again as an item of its own, for the revision of its invoice. Checked in Stripe test mode on 2026-12-30. */
    public function copied(Invoice $invoice): InvoiceItem
    {
        $copy = new InvoiceItem($invoice->customer->id, $this->item->price, $this->quantity(), $this->amount(), $invoice->account, $invoice->now());
        $copy->description = $this->description();
        $copy->period = $this->period();
        $copy->isDiscountable = $this->isDiscountable();
        $copy->discounts = $this->discounts();
        $copy->taxRates = $this->taxRates();
        $copy->taxAmounts = $this->countedTaxes();
        $copy->metadata = $this->own['metadata'] ?? $this->item->metadata;
        $copy->clock = $invoice->customer->clock?->id;

        return $copy;
    }

    /** @return list<Discount> */
    public function discounts(): array
    {
        return $this->own['discounts'] ?? $this->item->discounts;
    }

    /** @return list<Record> */
    public function taxRates(): array
    {
        return $this->own['taxRates'] ?? $this->item->taxRates;
    }

    /** @return list<array{rate: Record, amount: int, taxable: int, reason: string|null}> That a request counted itself. */
    public function countedTaxes(): array
    {
        return $this->own['taxAmounts'] ?? ($this->item instanceof InvoiceItem ? $this->item->taxAmounts : []);
    }

    /** @return array<array-key, mixed> Those of a subscription are what it has now. See https://docs.stripe.com/api/invoice-line-item/object#invoice_line_item_object-metadata */
    public function metadata(): array
    {
        return $this->own['metadata'] ?? ($this->item instanceof InvoiceItem ? $this->item->metadata : $this->subscription->metadata ?? []);
    }

    public function description(): ?string
    {
        return $this->item instanceof InvoiceItem ? $this->item->description : $this->description;
    }

    public function amount(): int
    {
        return $this->part->amount ?? ($this->item instanceof InvoiceItem ? $this->item->amount : 0);
    }

    /** What is left after the discounts that a proration itemizes. */
    public function net(): int
    {
        return $this->item instanceof InvoiceItem && $this->part === null ? $this->item->net() : $this->amount();
    }

    public function quantity(): int
    {
        return $this->part->quantity ?? $this->item->quantity;
    }

    /** What one unit costs, or one package. Null for what a tier costs once. */
    public function unitAmount(): ?string
    {
        return $this->item instanceof InvoiceItem ? $this->item->unitAmount() : $this->part?->unit;
    }

    /** A discount takes nothing off what a change of a subscription costs, because that counts it already. */
    public function isDiscountable(): bool
    {
        return ! $this->item instanceof InvoiceItem || $this->item->isDiscountable;
    }

    /** @return array{start: int, end: int} */
    public function period(): array
    {
        return $this->item instanceof InvoiceItem ? $this->item->period : $this->period ?? ['start' => 0, 'end' => 0];
    }

    /**
     * @link https://docs.stripe.com/api/invoice-line-item/object
     *
     * @return array<string, mixed>
     */
    public function toArray(Invoice $invoice, ApiVersion $version, Sums $sums): array
    {
        $withoutTax = $this->net() - $sums->inside($this->id);
        $discounts = array_map(fn (array $one): array => ['amount' => $one['amount'], 'discount' => $one['discount']->id], $sums->discounts[$this->id]);
        $item = $this->item instanceof InvoiceItem ? $this->item : null;
        $subscription = $invoice->isApart || ($item?->isLeftOver && $this->subscription?->isClassic()) ? null : $this->subscription;
        $ofSubscription = match (true) {
            $item === null => $this->item,
            $item->isLeftOver => null,
            default => $item->subscriptionItem,
        };
        $unitAmount = $this->unitAmount();
        $isProration = $item !== null && $item->isProration;
        $credited = ['credited_items' => $item?->credits?->line() ?? $this->creditedInPreview($invoice)];
        $price = $this->item->price;
        $quantity = $this->quantity();

        $line = Specification::only('line_item', [
            'id' => $invoice->isPreview ? 'il_tmp_'.substr($this->id, 3) : $this->id,
            'object' => 'line_item',
            'amount' => $this->amount(),
            'currency' => $price->currency,
            'description' => $item === null ? $this->description : $item->description,
            'discount_amounts' => $discounts,
            'discountable' => $this->isDiscountable(),
            'discounts' => array_column($this->discounts(), 'id'),
            'livemode' => false,
            'metadata' => (object) $this->metadata(),
            'period' => $this->period(),
            'quantity' => $quantity,
            'amount_excluding_tax' => $withoutTax,
            ...($item === null ? [] : ['invoice_item' => $item->id]),
            'price' => $price->toArray($version),
            'proration' => $isProration,
            'proration_details' => $credited,
            'subscription' => $subscription?->id,
            ...($ofSubscription === null ? [] : ['subscription_item' => $ofSubscription->id]),
            'tax_amounts' => self::taxAmounts($sums->taxes[$this->id]),
            'tax_rates' => TaxRates::show($this->taxRates(), $version),
            'type' => $item === null ? 'subscription' : 'invoiceitem',
            'unit_amount_excluding_tax' => match (true) {
                $quantity === 0 => null,
                // Stripe takes the tax of one unit off what a whole package costs. Checked in Stripe test mode on 2026-12-28.
                $withoutTax !== $this->net() && $price->transform !== null && ! $isProration => (string) Rounding::nearest((float) $unitAmount - $sums->inside($this->id) / $quantity),
                $withoutTax !== $this->net() => (string) Rounding::nearest($withoutTax / $quantity),
                default => $unitAmount,
            },
            'invoice' => match (true) {
                ! $invoice->isPreview => $invoice->id,
                ! $invoice->isKept => null, // Checked in Stripe test mode on 2026-12-28.
                default => $invoice->shownId(),
            },
            'parent' => $ofSubscription === null ? [
                'invoice_item_details' => [
                    'invoice_item' => $this->item->id,
                    'proration' => $isProration,
                    'proration_details' => $credited,
                    'subscription' => $subscription?->id,
                ],
                'subscription_item_details' => null,
                'type' => 'invoice_item_details',
            ] : [
                'invoice_item_details' => null,
                'subscription_item_details' => [
                    'invoice_item' => $item?->id,
                    'proration' => $isProration,
                    'proration_details' => $credited,
                    'subscription' => $subscription?->id,
                    'subscription_item' => $ofSubscription->id,
                ],
                'type' => 'subscription_item_details',
            ],
            'pretax_credit_amounts' => [...array_map(fn (array $one): array => $one + ['type' => 'discount'], $discounts), ...Credits::show($sums->credits[$this->id] ?? [])],
            'pricing' => [
                'price_details' => ['price' => $price->id, 'product' => $price->product],
                'type' => 'price_details',
                'unit_amount_decimal' => $isProration ? null : $unitAmount,
            ],
            'quantity_decimal' => $this->item instanceof InvoiceItem && $this->item->decimal !== null ? $this->item->decimal : (string) $quantity,
            'subtotal' => $withoutTax,
            'taxes' => self::taxes($sums->taxes[$this->id]),
        ], $version);

        // The specification still lists the subscription, but Stripe test mode has it in the parent alone. Checked on 2026-12-28.
        // Its plan is in no specification, and older versions show it. Checked on 2026-12-30.
        return $version->isBefore(ApiVersion::March2025)
            ? $line + ['plan' => $price->recurring === null ? null : Plans::of($price)->toArray($version)]
            : array_diff_key($line, ['subscription' => 1]);
    }

    /**
     * What a line gives back that is on the same preview, because it waits for an invoice too. Checked in Stripe test mode on 2026-12-29.
     *
     * @return array{invoice: string, invoice_line_items: list<string>}|null
     */
    private function creditedInPreview(Invoice $invoice): ?array
    {
        $credits = $this->item instanceof InvoiceItem ? $this->item->credits : null;
        foreach ($invoice->isPreview ? $invoice->lines() : [] as $line) {
            if ($line->item instanceof InvoiceItem && $credits?->isFor($line->item) === true) {
                return ['invoice' => $invoice->shownId(), 'invoice_line_items' => ['il_tmp_'.substr($line->id, 3)]];
            }
        }

        return null;
    }

    /**
     * How a line and an invoice show their taxes.
     *
     * @link https://docs.stripe.com/changelog/basil/2025-03-31/invoice-tax-configurations
     *
     * @param  list<array{rate: Record, amount: int, taxable: int, reason: string|null}>  $taxes
     * @return list<array<string, mixed>>
     */
    public static function taxes(array $taxes): array
    {
        return array_map(fn (array $tax): array => [
            'amount' => $tax['amount'],
            'tax_behavior' => $tax['rate']->is('inclusive') ? 'inclusive' : 'exclusive',
            'tax_rate_details' => ['tax_rate' => $tax['rate']->id],
            'taxability_reason' => $tax['reason'] ?? 'not_available',
            'type' => 'tax_rate_details',
            'taxable_amount' => $tax['taxable'],
        ], $taxes);
    }

    /**
     * The same before 2025-03-31.basil.
     *
     * @param  list<array{rate: Record, amount: int, taxable: int, reason: string|null}>  $taxes
     * @return list<array<string, mixed>>
     */
    public static function taxAmounts(array $taxes): array
    {
        return array_map(fn (array $tax): array => [
            'amount' => $tax['amount'],
            'inclusive' => $tax['rate']->is('inclusive'),
            'tax_rate' => $tax['rate']->id,
            'taxability_reason' => $tax['reason'],
            'taxable_amount' => $tax['taxable'],
        ], $taxes);
    }
}
