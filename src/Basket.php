<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What somebody buys in Checkout, with a payment link or with a quote, and what it comes to.
 *
 * @internal
 */
final readonly class Basket
{
    private Sums $sums;

    /**
     * @param  list<InvoiceLine>  $lines  Each of an invoice item.
     * @param  list<Discount>  $discounts
     * @param  list<Record>  $rates  For the lines without tax rates of their own.
     * @param  array<string, array<string, mixed>>  $extras  What else a line shows, by line.
     * @param  array<string, int>  $off  What the discount takes off the lines for a part of a period, by line.
     * @param  AutomaticTax|null  $automaticTax  Null when it is off.
     * @param  Record|null  $shippingRate  Where the shipping comes from.
     */
    public function __construct(public array $lines, public array $discounts, public array $rates = [], private array $extras = [], public int $shipping = 0, private array $off = [], public ?AutomaticTax $automaticTax = null, public ?Record $shippingRate = null)
    {
        $this->sums = Sums::of($lines, $discounts, $rates, $off, $automaticTax, $shippingRate === null ? null : ['rate' => $shippingRate, 'amount' => $shipping]);
    }

    /**
     * @param  list<Discount>  $discounts
     * @param  list<Record>  $rates
     */
    public function with(array $discounts, array $rates, int $shipping): self
    {
        return new self($this->lines, $discounts, $rates, $this->extras, $shipping, $this->off, $this->automaticTax, $this->shippingRate);
    }

    /** The same with automatic tax, or without it. */
    public function taxed(?AutomaticTax $tax): self
    {
        return new self($this->lines, $this->discounts, $this->rates, $this->extras, $this->shipping, $this->off, $tax, $this->shippingRate);
    }

    /** The same, sent in this way. */
    public function sentWith(Record $rate): self
    {
        return new self($this->lines, $this->discounts, $this->rates, $this->extras, ShippingRates::amount($rate, $this->currency()) ?? 0, $this->off, $this->automaticTax, $rate);
    }

    /** @return array<string, mixed>|null What a session or an invoice shows about sending it. */
    public function shippingCost(): ?array
    {
        if ($this->shippingRate === null) {
            return null;
        }
        $taxes = $this->sums->taxes[Sums::SHIPPING] ?? [];
        $onTop = array_filter($taxes, fn (array $tax): bool => ! $tax['rate']->is('inclusive'));

        return [
            'amount_subtotal' => $this->shipping,
            'amount_tax' => array_sum(array_column($taxes, 'amount')),
            'amount_total' => $this->shipping + array_sum(array_column($onTop, 'amount')),
            'shipping_rate' => $this->shippingRate->id,
        ];
    }

    /** @return array<string, mixed> What else a line shows, such as its metadata. */
    public function extrasOf(InvoiceLine $line): array
    {
        return $this->extras[$line->id] ?? [];
    }

    /** @return list<array<string, mixed>> */
    public function shippingTaxes(): array
    {
        return array_map(self::tax(...), $this->sums->taxes[Sums::SHIPPING] ?? []);
    }

    /**
     * The same without some lines, or with them for nothing.
     *
     * @param  callable(InvoiceItem): bool  $which
     */
    public function without(callable $which, bool $keepsFree = false): self
    {
        $lines = [];
        foreach ($this->lines as $line) {
            if (! $line->item instanceof InvoiceItem || ! $which($line->item)) {
                $lines[] = $line;
            } elseif ($keepsFree) {
                $free = new InvoiceItem($line->item->customer, $line->item->price, $line->item->quantity, 0, $line->item->account);
                $free->isInTrial = true;
                $free->description = $line->item->description;
                $free->taxRates = $line->item->taxRates;
                $free->discounts = $line->item->discounts;
                $lines[] = InvoiceLine::ofItem($free);
            }
        }

        return new self($lines, $this->discounts, $this->rates, $this->extras, automaticTax: $this->automaticTax);
    }

    /** The lines that are paid again and again come first in what a quote takes at once. Checked in Stripe test mode on 2026-12-30. */
    public function plansFirst(): self
    {
        $isFee = fn (InvoiceLine $line): bool => $line->item->price->recurring === null;
        $lines = $this->lines;
        usort($lines, fn (InvoiceLine $one, InvoiceLine $other): int => $isFee($one) <=> $isFee($other));

        return new self($lines, $this->discounts, $this->rates, $this->extras, automaticTax: $this->automaticTax);
    }

    /** @return list<Discount> Those of the lines, and then those of everything. */
    public function allDiscounts(): array
    {
        return [...array_merge(...array_map(fn (InvoiceItem $item): array => $item->discounts, $this->items())), ...$this->discounts];
    }

    /** The same for another quote, whose discounts are new ones. */
    public function copy(string $customer): self
    {
        $fresh = fn (Discount $discount): Discount => $discount->for($customer);
        $lines = array_map(function (InvoiceLine $line) use ($fresh): InvoiceLine {
            $item = clone $line->item;
            assert($item instanceof InvoiceItem);
            $item->discounts = array_map($fresh, $item->discounts);

            return InvoiceLine::ofItem($item, $line->id);
        }, $this->lines);

        return new self($lines, array_map($fresh, $this->discounts), $this->rates, $this->extras, $this->shipping, automaticTax: $this->automaticTax);
    }

    /** What is paid again and again. A discount for one invoice on a line is not part of it. Checked in Stripe test mode on 2026-12-30. */
    public function recurring(): self
    {
        $lines = [];
        foreach ($this->lines as $line) {
            if ($line->item instanceof InvoiceItem && $line->item->price->recurring !== null) {
                $item = clone $line->item;
                $item->discounts = $item->lastingDiscounts();
                $lines[] = InvoiceLine::ofItem($item, $line->id);
            }
        }

        return new self($lines, $this->discounts, $this->rates, $this->extras, automaticTax: $this->automaticTax);
    }

    /** The same with the amount that the customer chose for its only line. */
    public function costing(int $amount): self
    {
        $lines = array_map(function (InvoiceLine $line) use ($amount): InvoiceLine {
            $item = clone $line->item;
            assert($item instanceof InvoiceItem);
            $item->amount = $amount;

            return InvoiceLine::ofItem($item, $line->id);
        }, $this->lines);

        return new self($lines, $this->discounts, $this->rates, $this->extras, $this->shipping, automaticTax: $this->automaticTax, shippingRate: $this->shippingRate);
    }

    /** The same with another quantity of one line, or without that line when it is zero. */
    public function counting(string $shown, int $quantity): self
    {
        $lines = [];
        foreach ($this->lines as $line) {
            if (self::idOf($line) !== $shown) {
                $lines[] = $line;
            } elseif ($quantity > 0 && $line->item instanceof InvoiceItem) {
                $item = clone $line->item;
                $item->quantity = $quantity;
                $item->amount = $item->isInTrial ? 0 : $item->price->total($quantity);
                $lines[] = InvoiceLine::ofItem($item, $line->id);
            }
        }

        return new self($lines, $this->discounts, $this->rates, $this->extras, $this->shipping, automaticTax: $this->automaticTax, shippingRate: $this->shippingRate);
    }

    /** The same without any line. */
    public function emptied(): self
    {
        return new self([], $this->discounts, $this->rates, [], $this->shipping, automaticTax: $this->automaticTax, shippingRate: $this->shippingRate);
    }

    /** The same when nothing is sent any more. */
    public function unsent(): self
    {
        return new self($this->lines, $this->discounts, $this->rates, $this->extras, 0, $this->off, $this->automaticTax);
    }

    /** One line alone, or null when there is none with this ID. */
    public function only(string $shown): ?self
    {
        $lines = array_values(array_filter($this->lines, fn (InvoiceLine $line): bool => self::idOf($line) === $shown));

        return $lines === [] ? null : new self($lines, [], extras: array_intersect_key($this->extras, [$lines[0]->id => 1]));
    }

    /**
     * The same with what an update says about its only line.
     *
     * @param  array<array-key, mixed>  $given
     * @param  list<Record>|null  $rates  Null when the tax rates stay.
     */
    public function changed(?int $quantity, array $given, ?array $rates): self
    {
        $line = $this->lines[0];
        $extras = $this->extras[$line->id] ?? [];
        if (is_array($given['adjustable_quantity'] ?? null)) {
            $extras['adjustable_quantity'] = self::adjustment($given['adjustable_quantity']);
        }
        if (array_key_exists('metadata', $given)) {
            $extras['metadata'] = Metadata::merge(is_array($extras['metadata'] ?? null) ? $extras['metadata'] : [], is_array($given['metadata']) ? $given['metadata'] : '');
        }
        $item = clone $line->item;
        assert($item instanceof InvoiceItem);
        $item->taxRates = $rates ?? $item->taxRates;
        $same = new self([InvoiceLine::ofItem($item, $line->id)], [], extras: [$line->id => $extras]);

        return $quantity === null ? $same : $same->counting(self::idOf($line), $quantity);
    }

    /**
     * @param  array<array-key, mixed>  $given
     * @return array<array-key, mixed>|null
     */
    public static function adjustment(array $given): ?array
    {
        return ($given['enabled'] ?? false) === true ? $given + ['maximum' => 99, 'minimum' => 0] : null;
    }

    /** The same with the lines of another one. */
    public function including(self $more): self
    {
        return new self([...$this->lines, ...$more->lines], $this->discounts, $this->rates, $this->extras + $more->extras, $this->shipping, automaticTax: $this->automaticTax, shippingRate: $this->shippingRate);
    }

    /** The same in another currency, which every price has to have. */
    public function soldIn(string $currency): self
    {
        $lines = array_map(function (InvoiceLine $line) use ($currency): InvoiceLine {
            $item = clone $line->item;
            assert($item instanceof InvoiceItem);
            $item->price = $item->price->in($currency) ?? $item->price;
            $item->amount = $item->isInTrial ? 0 : $item->price->custom['preset'] ?? $item->price->total($item->quantity);

            return InvoiceLine::ofItem($item, $line->id);
        }, $this->lines);

        return new self($lines, $this->discounts, $this->rates, $this->extras, $this->shippingRate === null ? $this->shipping : ShippingRates::amount($this->shippingRate, $currency) ?? 0, automaticTax: $this->automaticTax, shippingRate: $this->shippingRate);
    }

    /** @return array<array-key, mixed>|null Between which quantities the customer can choose, or null when they cannot. */
    public function adjustable(string $shown): ?array
    {
        foreach ($this->lines as $line) {
            $rules = $this->extras[$line->id]['adjustable_quantity'] ?? null;
            if (self::idOf($line) === $shown && is_array($rules)) {
                return $rules;
            }
        }

        return null;
    }

    private static function idOf(InvoiceLine $line): string
    {
        return 'li_'.substr($line->id, 3);
    }

    /** @return list<SubscriptionItem> What is paid again and again. */
    public function plans(): array
    {
        return array_values(array_map(
            fn (InvoiceItem $item): SubscriptionItem => new SubscriptionItem($item->price, $item->quantity, [], taxRates: $item->taxRates),
            array_filter($this->items(), fn (InvoiceItem $item): bool => $item->price->recurring !== null),
        ));
    }

    /**
     * The same with other amounts for what is paid again and again.
     *
     * @param  list<int>  $amounts  In the order of plans().
     * @param  list<int>  $off  What the discount takes off each of them.
     */
    public function costingPlans(array $amounts, array $off): self
    {
        $lines = $offLines = [];
        foreach ($this->lines as $line) {
            if ($line->item instanceof InvoiceItem && $line->item->price->recurring !== null) {
                $item = clone $line->item;
                $item->amount = array_shift($amounts) ?? 0;
                $line = InvoiceLine::ofItem($item, $line->id);
                $offLines[$line->id] = array_shift($off) ?? 0;
            }
            $lines[] = $line;
        }

        return new self($lines, $this->discounts, $this->rates, $this->extras, $this->shipping, $offLines, $this->automaticTax, $this->shippingRate);
    }

    /**
     * What the customer can choose to pay, or null when the application has set the price.
     *
     * @return array{maximum: int|null, minimum: int|null, preset: int|null}|null
     */
    public function custom(): ?array
    {
        return $this->lines === [] ? null : $this->lines[0]->item->price->custom;
    }

    /** @return list<InvoiceItem> */
    public function items(): array
    {
        return array_values(array_filter(array_column($this->lines, 'item'), fn (object $item): bool => $item instanceof InvoiceItem));
    }

    public function currency(): string
    {
        return $this->lines === [] ? '' : $this->lines[0]->item->price->currency;
    }

    public function subtotal(): int
    {
        return $this->sums->subtotal; // After the discounts of the lines.
    }

    public function total(): int
    {
        return $this->sums->total + $this->shipping;
    }

    public function isRecurring(): bool
    {
        return array_filter($this->items(), fn (InvoiceItem $item): bool => $item->price->recurring !== null) !== [];
    }

    /** Whether it bills some prices more often than others. */
    public function hasOtherIntervals(): bool
    {
        $intervals = array_filter(array_map(fn (InvoiceItem $item): ?array => $item->price->recurring, $this->items()));

        return array_filter($intervals, fn (array $one): bool => $one !== reset($intervals)) !== [];
    }

    /** @return array<string, int> */
    public function details(): array
    {
        return ['amount_discount' => $this->discounted(), 'amount_shipping' => $this->shipping, 'amount_tax' => $this->sums->tax()];
    }

    /** @return array<string, mixed> */
    public function breakdown(): array
    {
        return [
            'discounts' => array_map(fn (array $one): array => ['amount' => $one['amount'], 'discount' => $one['discount']], $this->sums->totalDiscounts()),
            'taxes' => array_map(self::tax(...), $this->sums->totalTaxes()),
        ];
    }

    /**
     * The lines as Stripe shows them, which are kept so that a request can expand what is inside.
     *
     * @link https://docs.stripe.com/api/checkout/sessions/line_items
     *
     * @return list<Record>
     */
    public function show(Library $library): array
    {
        $shown = [];
        foreach ($this->lines as $line) {
            $id = self::idOf($line);
            $taxes = $this->sums->taxes[$line->id] ?? [];
            $shown[] = $library->add(new Record('item', $id, $line->item instanceof InvoiceItem ? $line->item->account : null, [
                'amount_discount' => $this->sums->off($line->id),
                'amount_subtotal' => $line->amount(),
                'amount_tax' => array_sum(array_column($taxes, 'amount')),
                'amount_total' => $line->amount() - $this->sums->off($line->id) + array_sum(array_column($taxes, 'amount')) - $this->sums->inside($line->id),
                'currency' => $line->item->price->currency,
                'description' => $line->item instanceof InvoiceItem ? $line->item->description : null,
                'discounts' => array_map(fn (array $one): array => ['amount' => $one['amount'], 'discount' => $one['discount']], $this->sums->discounts[$line->id] ?? []),
                'price' => $line->item->price,
                'quantity' => $line->item->quantity,
                'taxes' => array_map(self::tax(...), $taxes),
                ...$this->extras[$line->id] ?? [],
            ]));
        }

        return $shown;
    }

    /**
     * The list that an object shows when a request expands its lines.
     *
     * @return array<string, mixed>
     */
    public function list(Library $library, string $url): array
    {
        return ['object' => 'list', 'data' => $this->show($library), 'has_more' => false, 'url' => $url];
    }

    /** The endpoint for the lines of an object, which are in the order of the request. */
    public static function page(Record $of, RecordedRequest $request, ApiVersion $version, string $endpoint, string $field = 'line_items'): Response
    {
        Input::read($request, $version, $endpoint);
        $lines = $of->map($field)['data'] ?? [];
        $all = [];
        foreach (is_array($lines) ? $lines : [] as $line) {
            if ($line instanceof Record) {
                $all[$line->id] = $line;
            }
        }

        return Page::inOrder(
            $all,
            fn (Record $line): bool => true,
            fn (Record $line): array => $line->toArray($version),
            Parameters::ofPage($request),
            $request->path,
            fn (string $id, string $name): StripeError => StripeError::noSuch(400, 'item', $id, $name),
        );
    }

    private function discounted(): int
    {
        return array_sum(array_column($this->sums->totalDiscounts(), 'amount'));
    }

    /**
     * @param  array{rate: Record, amount: int, taxable: int, reason: string|null}  $tax
     * @return array<string, mixed>
     */
    private static function tax(array $tax): array
    {
        return ['amount' => $tax['amount'], 'rate' => $tax['rate'], 'taxability_reason' => $tax['reason'], 'taxable_amount' => $tax['taxable']];
    }
}
