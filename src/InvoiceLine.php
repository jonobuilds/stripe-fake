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

    /** @var array{start: int, end: int} The period that it pays for, which stays the same when the subscription goes on. */
    private array $period = ['start' => 0, 'end' => 0];

    private int $amount = 0;

    private string $description = '';

    private bool $isTrial = false;

    /** @param  array{start: int, end: int}|null  $period */
    private function __construct(
        public readonly InvoiceItem|SubscriptionItem $item,
        private readonly ?Subscription $subscription,
        public readonly string $product = '',
        ?array $period = null,
        ?string $id = null,
    ) {
        if ($item instanceof InvoiceItem) {
            $this->id = $id ?? $item->lineId;

            return;
        }
        assert($subscription !== null);
        $this->id = Id::make('il');
        $this->isTrial = $subscription->isTrialPeriod();
        $this->period = $period ?? ['start' => $subscription->periodStart, 'end' => $subscription->periodEnd];
        $this->amount = $this->isTrial ? 0 : $item->costs();
        $this->description = ($this->isTrial ? 'Trial of ' : '')."{$item->quantity} × {$product}"; // In the fake's own words.
    }

    /**
     * What a subscription costs for a period.
     *
     * @param  array{start: int, end: int}|null  $period  The current one when null.
     */
    public static function ofPeriod(Subscription $subscription, SubscriptionItem $item, string $product, ?array $period = null): self
    {
        return new self($item, $subscription, $product, $period);
    }

    /** @param  string|null  $id  Of the line that this one takes the place of. */
    public static function ofItem(InvoiceItem $item, ?string $id = null): self
    {
        return new self($item, $item->subscription, id: $id);
    }

    public function description(): ?string
    {
        return $this->item instanceof InvoiceItem ? $this->item->description : $this->description;
    }

    public function amount(): int
    {
        return $this->item instanceof InvoiceItem ? $this->item->amount : $this->amount;
    }

    /** A discount takes nothing off what a change of a subscription costs, because that counts it already. */
    public function isDiscountable(): bool
    {
        return ! $this->item instanceof InvoiceItem || $this->item->isDiscountable;
    }

    /** @return array{start: int, end: int} */
    public function period(): array
    {
        return $this->item instanceof InvoiceItem ? $this->item->period : $this->period;
    }

    /**
     * @link https://docs.stripe.com/api/invoice-line-item/object
     *
     * @return array<string, mixed>
     */
    public function toArray(Invoice $invoice, ApiVersion $version, Sums $sums): array
    {
        $withoutTax = $this->amount() - $sums->inside($this->id);
        $discounts = array_map(fn (array $one): array => ['amount' => $one['amount'], 'discount' => $one['discount']->id], $sums->discounts[$this->id]);
        $item = $this->item instanceof InvoiceItem ? $this->item : null;
        $ofSubscription = $item === null ? $this->item : $item->subscriptionItem;
        $unitAmount = match (true) {
            $item !== null => $item->unitAmount(),
            $this->isTrial => '0',
            default => $this->item->price->amount,
        };
        $isProration = $item !== null && $item->isProration;
        $credited = ['credited_items' => $item?->credits?->line()];
        $price = $this->item->price;

        $line = Specification::only('line_item', [
            'id' => $invoice->isPreview ? 'il_tmp_'.substr($this->id, 3) : $this->id,
            'object' => 'line_item',
            'amount' => $this->amount(),
            'currency' => $price->currency,
            'description' => $item === null ? $this->description : $item->description,
            'discount_amounts' => $discounts,
            'discountable' => $this->isDiscountable(),
            'discounts' => array_column($this->item->discounts, 'id'),
            'livemode' => false,
            'metadata' => (object) ($item === null ? $this->subscription->metadata ?? [] : $item->metadata), // What the subscription has now. See https://docs.stripe.com/api/invoice-line-item/object#invoice_line_item_object-metadata
            'period' => $this->period(),
            'quantity' => $this->item->quantity,
            'amount_excluding_tax' => $withoutTax,
            ...($item === null ? [] : ['invoice_item' => $item->id]),
            'price' => $price->toArray($version),
            'proration' => $isProration,
            'proration_details' => $credited,
            'subscription' => $this->subscription?->id,
            ...($ofSubscription === null ? [] : ['subscription_item' => $ofSubscription->id]),
            'tax_amounts' => self::taxAmounts($sums->taxes[$this->id]),
            'tax_rates' => TaxRates::show($this->item->taxRates, $version),
            'type' => $item === null ? 'subscription' : 'invoiceitem',
            'unit_amount_excluding_tax' => match (true) {
                $this->item->quantity === 0 => null,
                $withoutTax !== $this->amount() => (string) Rounding::nearest($withoutTax / $this->item->quantity),
                default => $unitAmount,
            },
            'invoice' => match (true) {
                ! $invoice->isPreview => $invoice->id,
                $version->isBefore(ApiVersion::March2025) => null, // Checked in Stripe test mode on 2026-12-28.
                default => "upcoming_{$invoice->id}",
            },
            'parent' => $ofSubscription === null ? [
                'invoice_item_details' => [
                    'invoice_item' => $this->item->id,
                    'proration' => false,
                    'proration_details' => $credited,
                    'subscription' => $this->subscription?->id,
                ],
                'subscription_item_details' => null,
                'type' => 'invoice_item_details',
            ] : [
                'invoice_item_details' => null,
                'subscription_item_details' => [
                    'invoice_item' => $item?->id,
                    'proration' => $isProration,
                    'proration_details' => $credited,
                    'subscription' => $this->subscription?->id,
                    'subscription_item' => $ofSubscription->id,
                ],
                'type' => 'subscription_item_details',
            ],
            'pretax_credit_amounts' => array_map(fn (array $one): array => $one + ['type' => 'discount'], $discounts),
            'pricing' => [
                'price_details' => ['price' => $price->id, 'product' => $price->product],
                'type' => 'price_details',
                'unit_amount_decimal' => $isProration ? null : $unitAmount,
            ],
            'quantity_decimal' => (string) $this->item->quantity,
            'subtotal' => $withoutTax,
            'taxes' => self::taxes($sums->taxes[$this->id]),
        ], $version);

        // The specification still lists the subscription, but Stripe test mode has it in the parent alone. Checked on 2026-12-28.
        return $version->isBefore(ApiVersion::March2025) ? $line : array_diff_key($line, ['subscription' => 1]);
    }

    /**
     * How a line and an invoice show their taxes.
     *
     * @link https://docs.stripe.com/changelog/basil/2025-03-31/invoice-tax-configurations
     *
     * @param  list<array{rate: Record, amount: int, taxable: int}>  $taxes
     * @return list<array<string, mixed>>
     */
    public static function taxes(array $taxes): array
    {
        return array_map(fn (array $tax): array => [
            'amount' => $tax['amount'],
            'tax_behavior' => $tax['rate']->is('inclusive') ? 'inclusive' : 'exclusive',
            'tax_rate_details' => ['tax_rate' => $tax['rate']->id],
            'taxability_reason' => 'not_available',
            'type' => 'tax_rate_details',
            'taxable_amount' => $tax['taxable'],
        ], $taxes);
    }

    /**
     * The same before 2025-03-31.basil.
     *
     * @param  list<array{rate: Record, amount: int, taxable: int}>  $taxes
     * @return list<array<string, mixed>>
     */
    public static function taxAmounts(array $taxes): array
    {
        return array_map(fn (array $tax): array => [
            'amount' => $tax['amount'],
            'inclusive' => $tax['rate']->is('inclusive'),
            'tax_rate' => $tax['rate']->id,
            'taxability_reason' => null,
            'taxable_amount' => $tax['taxable'],
        ], $taxes);
    }
}
