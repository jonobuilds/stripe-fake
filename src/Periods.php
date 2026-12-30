<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What the periods of a subscription cost, and what a part of one does.
 *
 * Amounts come from test clocks in Stripe test mode, checked on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/subscriptions/prorations
 */
final readonly class Periods
{
    public function __construct(private Catalogue $catalogue) {}

    /** @return list<InvoiceLine> The current period. One that is cut short is an invoice item, which is not kept yet. */
    public function lines(Subscription $subscription, ApiVersion $version): array
    {
        return $subscription->isPartial()
            ? [...$this->parts($subscription, $subscription->periodStart, $subscription->periodEnd, $version), ...$this->usage($subscription)]
            : $this->catalogue->invoiceLines($subscription);
    }

    /**
     * What a subscription costs when it starts. That is nothing yet when it is billed on another day without prorations.
     *
     * @link https://docs.stripe.com/billing/subscriptions/billing-cycle
     *
     * @return list<InvoiceLine>
     */
    public function firstLines(Subscription $subscription, bool $isProrated, ApiVersion $version): array
    {
        $isBackdated = $subscription->startDate < $subscription->created;
        if ($subscription->isClassic() && $isBackdated && ! $subscription->isPartial()) {
            return [
                ...($isProrated ? $this->parts($subscription, $subscription->startDate, $subscription->created, $version) : []),
                ...$this->catalogue->invoiceLines($subscription),
            ];
        }
        if (! $isBackdated && ! $subscription->isPartial()) {
            return $this->catalogue->invoiceLines($subscription);
        }

        if (! $isProrated && $subscription->isClassic() && $subscription->cancelAt === $subscription->periodEnd) {
            return $this->catalogue->invoiceLines($subscription);
        }
        if (! $isProrated && $subscription->isClassic()) { // A change gives back what nobody billed. Checked in Stripe test mode on 2026-12-30.
            $off = $this->discountsOf($subscription);
            foreach ($subscription->items as $item) {
                if (! $item->isMetered()) {
                    $subscription->remember($item->id, new Debit($item->price, $item->quantity, $this->catalogue->nameOf($item->price), ['start' => $subscription->startDate, 'end' => $subscription->periodEnd], $subscription->length(), null, discounts: $off[$item->id]));
                }
            }
        }

        return $isProrated ? [...$this->parts($subscription, $subscription->startDate, $subscription->periodEnd, $version), ...$this->usage($subscription)] : [];
    }

    /**
     * What is billed by usage, which has no share of a period. It comes after the shares of the other items.
     *
     * Checked in Stripe test mode on 2026-12-29, on 2023-10-16 and 2025-08-27.basil.
     *
     * @return list<InvoiceLine>
     */
    private function usage(Subscription $subscription): array
    {
        return array_merge(...array_map(
            fn (SubscriptionItem $item): array => $item->isMetered() ? $this->catalogue->usageLines($subscription, $item) : [],
            $subscription->items,
        ));
    }

    /**
     * Each item that is not billed by usage, for a time that is not one full period. The flexible billing mode bills every period in it apart.
     *
     * @param  bool  $isMore  Whether the time before it was billed already.
     * @param  string|null  $only  The ID of a single item.
     * @return list<InvoiceLine>
     */
    public function parts(Subscription $subscription, int $start, int $end, ApiVersion $version, bool $isMore = false, ?string $only = null): array
    {
        $off = $this->discountsOf($subscription);
        $lines = [];
        foreach ($subscription->items as $item) {
            if ($item->isMetered() || ($only !== null && $item->id !== $only)) {
                continue;
            }
            $parts = $subscription->partsOf($start, $end);
            if ($subscription->isClassic()) {
                $amount = array_sum(array_map(fn (array $part): int => $subscription->isFromPage
                    ? self::share($item->costs(), $part['end'] - $part['start'], $part['length']) - self::share(self::off($off[$item->id]), $part['end'] - $part['start'], $part['length'])
                    : self::share($item->costs() - self::off($off[$item->id]), $part['end'] - $part['start'], $part['length']), $parts));
                $lines[] = $this->part($subscription, $item, $amount, [], $start, $end, $subscription->length(), $off[$item->id], $isMore);

                continue;
            }
            foreach ($parts as $part) {
                $time = $part['end'] - $part['start'];
                $lines[] = $this->part($subscription, $item, self::share($item->costs(), $time, $part['length']), self::shares($off[$item->id], $time, $part['length']), $part['start'], $part['end'], $part['length'], $off[$item->id], $isMore);
            }
        }

        return $lines;
    }

    /**
     * @param  list<array{discount: Discount, amount: int}>  $discounts  What they take off the amount.
     * @param  list<array{discount: Discount, amount: int}>  $off  What they take off a whole period.
     */
    private function part(Subscription $subscription, SubscriptionItem $item, int $amount, array $discounts, int $start, int $end, int $length, array $off, bool $isMore): InvoiceLine
    {
        $product = $this->catalogue->nameOf($item->price);
        $description = 'Time on '.self::described($item->quantity, $product, $start);
        $part = InvoiceItem::proration($subscription, $item, $item->price, $item->quantity, $amount, $description, $start, $end, null, $discounts);
        $subscription->remember($item->id, new Debit($item->price, $item->quantity, $product, ['start' => $start, 'end' => $end], $length, $part, discounts: $off), $isMore);

        return InvoiceLine::ofItem($part);
    }

    /** @param  list<array{discount: Discount, amount: int}>  $discounts */
    public static function off(array $discounts): int
    {
        return array_sum(array_column($discounts, 'amount'));
    }

    /**
     * The same discounts for a part of the time. The flexible billing mode rounds each of them. Checked in Stripe test mode on 2026-12-30.
     *
     * @param  list<array{discount: Discount, amount: int}>  $discounts
     * @return list<array{discount: Discount, amount: int}>
     */
    public static function shares(array $discounts, int $part, int $whole, int $sign = 1): array
    {
        return array_map(fn (array $one): array => ['amount' => $sign * self::share($one['amount'], $part, $whole)] + $one, $discounts);
    }

    /** @return array<string, list<array{discount: Discount, amount: int}>> What each discount takes off each item in a whole period. */
    public function discountsOf(Subscription $subscription): array
    {
        $lines = $this->catalogue->invoiceLines($subscription);
        $sums = Sums::of($lines, $subscription->discounts, []);
        $ofItem = [];
        foreach ($lines as $line) {
            $ofItem[$line->item->id][] = $line;
        }

        return array_map($sums->discountsOf(...), $ofItem);
    }

    /** Rounded to the nearest unit of the currency. */
    public static function share(int $amount, int $part, int $whole): int
    {
        return $whole <= 0 ? 0 : Rounding::nearest($amount * $part / $whole);
    }

    public static function described(int $quantity, string $product, int $from): string
    {
        return ($quantity > 1 ? "{$quantity} × " : '')."{$product} after ".gmdate('d M Y', $from);
    }
}
