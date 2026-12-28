<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** @internal */
final readonly class InvoiceLine
{
    public string $id;

    public int $amount;

    private string $description;

    private bool $isTrial;

    /** @var array{start: int, end: int} The period that it pays for, which stays the same when the subscription goes on. */
    public array $period;

    /** @var array<array-key, mixed> */
    private array $metadata;

    public function __construct(private Subscription $subscription, private SubscriptionItem $item, string $product)
    {
        $this->id = Id::make('il');
        $this->period = ['start' => $subscription->periodStart, 'end' => $subscription->periodEnd];
        $this->isTrial = $subscription->trialEnd === $subscription->periodEnd;
        $this->amount = $this->isTrial ? 0 : $item->price->total($item->quantity);
        $this->description = ($this->isTrial ? 'Trial of ' : '')."{$item->quantity} × {$product}"; // In the fake's own words.
        $this->metadata = $subscription->metadata;
    }

    /**
     * @link https://docs.stripe.com/api/invoice-line-item/object
     *
     * @return array<string, mixed>
     */
    public function toArray(Invoice $invoice, ApiVersion $version): array
    {
        $unitAmount = $this->isTrial ? '0' : $this->item->price->amount;

        return [
            'id' => $this->id,
            'object' => 'line_item',
            'amount' => $this->amount,
            'currency' => $this->subscription->currency,
            'description' => $this->description,
            'discount_amounts' => [],
            'discountable' => true,
            'discounts' => [],
            'livemode' => false,
            'metadata' => (object) $this->metadata,
            'period' => $this->period,
            'quantity' => $this->item->quantity,
            ...($version === ApiVersion::August2023 ? [
                'amount_excluding_tax' => $this->amount,
                'price' => $this->item->price->toArray($version),
                'proration' => false,
                'proration_details' => ['credited_items' => null],
                'subscription' => $this->subscription->id,
                'subscription_item' => $this->item->id,
                'tax_amounts' => [],
                'tax_rates' => [],
                'type' => 'subscription',
                'unit_amount_excluding_tax' => $this->item->quantity === 0 ? null : $unitAmount,
            ] : [
                'invoice' => $invoice->id,
                'parent' => [
                    'invoice_item_details' => null,
                    'subscription_item_details' => [
                        'invoice_item' => null,
                        'proration' => false,
                        'proration_details' => ['credited_items' => null],
                        'subscription' => $this->subscription->id,
                        'subscription_item' => $this->item->id,
                    ],
                    'type' => 'subscription_item_details',
                ],
                'pretax_credit_amounts' => [],
                'pricing' => [
                    'price_details' => ['price' => $this->item->price->id, 'product' => $this->item->price->product],
                    'type' => 'price_details',
                    'unit_amount_decimal' => $unitAmount,
                ],
                'quantity_decimal' => (string) $this->item->quantity,
                'subtotal' => $this->amount,
                'taxes' => [],
            ]),
        ];
    }
}
