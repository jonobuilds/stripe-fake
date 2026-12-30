<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a subscription item was billed for last. When it changes, Stripe gives the unused part of that back.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/subscriptions/prorations
 */
final readonly class Debit
{
    /**
     * @param  array{start: int, end: int}  $period  The time that it pays for.
     * @param  int  $length  How long the period would be if it was billed whole.
     * @param  InvoiceItem|non-empty-list<InvoiceLine>|null  $source  A tiered price can have several lines. Null when the time was not billed, which the classic billing mode gives back all the same.
     * @param  string|null  $invoice  The invoice of the line. An invoice item knows its own.
     * @param  list<array{discount: Discount, amount: int}>  $discounts  What each of them took off the whole period, which nobody gets back.
     * @param  list<Record>  $taxRates  Of its invoice.
     * @param  int|null  $span  That time before some of it was given back. Null when that is the period.
     */
    public function __construct(
        public Price $price,
        public int $quantity,
        public string $product,
        public array $period,
        public int $length,
        private InvoiceItem|array|null $source,
        private ?string $invoice = null,
        public array $discounts = [],
        private array $taxRates = [],
        private ?int $span = null,
    ) {}

    /** How long the time was that it paid for at first. */
    public function span(): int
    {
        return $this->span ?? $this->period['end'] - $this->period['start'];
    }

    /** What all discounts took off the whole period. */
    public function off(): int
    {
        return array_sum(array_column($this->discounts, 'amount'));
    }

    /**
     * What a credit for something that was invoiced takes over from it. Only the flexible billing mode does so. Checked in Stripe test mode on 2026-12-30.
     *
     * @return list<Record>
     */
    public function taxRates(): array
    {
        return $this->source instanceof InvoiceItem ? $this->source->invoice->taxRates ?? [] : $this->taxRates;
    }

    public function until(int $end): self
    {
        return new self($this->price, $this->quantity, $this->product, ['start' => $this->period['start'], 'end' => min($end, $this->period['end'])], $this->length, $this->source, $this->invoice, $this->discounts, $this->taxRates, $this->span());
    }

    public function isFor(InvoiceItem $item): bool
    {
        return $this->source === $item;
    }

    /** @return list<string> The discounts in its amount, which can be used up by now. */
    public function countedDiscounts(): array
    {
        return $this->source instanceof InvoiceItem ? $this->source->countedDiscounts() : array_column(array_column($this->discounts, 'discount'), 'id');
    }

    /**
     * How the invoice item of a credit names it. The classic billing mode names an invoice item also when it is on an invoice, unless the subscription now ends earlier. Checked in Stripe test mode on 2026-12-30.
     *
     * @return array<string, mixed>|null
     */
    public function creditedByItem(bool $isClassic): ?array
    {
        if ($this->source === null) {
            return null;
        }
        $line = $this->line();

        return ($line === null || $isClassic) && $this->source instanceof InvoiceItem
            ? ['invoice_item' => $this->source->id, 'type' => 'invoice_item']
            : ['invoice_line_item_details' => $line, 'type' => 'invoice_line_items'];
    }

    /**
     * How the invoice line of a credit names it. Null while what it gives back is on no invoice itself.
     *
     * @return array{invoice: string, invoice_line_items: list<string>}|null
     */
    public function line(): ?array
    {
        if (is_array($this->source)) {
            return ['invoice' => (string) $this->invoice, 'invoice_line_items' => array_column($this->source, 'id')];
        }

        return $this->source?->invoice === null ? null : ['invoice' => $this->source->invoice->id, 'invoice_line_items' => [$this->source->lineId]];
    }
}
