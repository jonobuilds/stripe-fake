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
     * @param  InvoiceItem|non-empty-list<InvoiceLine>  $source  A tiered price can have several lines.
     * @param  string|null  $invoice  The invoice of the line. An invoice item knows its own.
     * @param  int  $off  What discounts took off the whole period, which nobody gets back.
     */
    public function __construct(
        public Price $price,
        public int $quantity,
        public string $product,
        public array $period,
        public int $length,
        private InvoiceItem|array $source,
        private ?string $invoice = null,
        public int $off = 0,
    ) {}

    public function until(int $end): self
    {
        return new self($this->price, $this->quantity, $this->product, ['start' => $this->period['start'], 'end' => min($end, $this->period['end'])], $this->length, $this->source, $this->invoice, $this->off);
    }

    public function isFor(InvoiceItem $item): bool
    {
        return $this->source === $item;
    }

    /** @return list<string> The discounts in its amount, which can be used up by now. */
    public function countedDiscounts(): array
    {
        return $this->source instanceof InvoiceItem ? $this->source->countedDiscounts() : [];
    }

    /**
     * How the invoice item of a credit names it.
     *
     * @return array<string, mixed>
     */
    public function creditedByItem(): array
    {
        $line = $this->line();

        return $line === null && $this->source instanceof InvoiceItem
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

        return $this->source->invoice === null ? null : ['invoice' => $this->source->invoice->id, 'invoice_line_items' => [$this->source->lineId]];
    }
}
