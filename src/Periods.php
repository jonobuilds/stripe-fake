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
     * @return list<InvoiceLine>
     */
    public function parts(Subscription $subscription, int $start, int $end, ApiVersion $version, bool $isMore = false): array
    {
        $off = $this->discountsOf($subscription);
        $lines = [];
        foreach ($subscription->items as $item) {
            if ($item->isMetered()) {
                continue;
            }
            $parts = $subscription->partsOf($start, $end);
            if ($subscription->isClassic()) {
                $amount = array_sum(array_map(fn (array $part): int => $subscription->isFromPage
                    ? self::share($item->costs(), $part['end'] - $part['start'], $part['length']) - self::share($off[$item->id], $part['end'] - $part['start'], $part['length'])
                    : self::share($item->costs() - $off[$item->id], $part['end'] - $part['start'], $part['length']), $parts));
                $lines[] = $this->part($subscription, $item, $amount, $start, $end, $subscription->length(), $off[$item->id], $isMore);

                continue;
            }
            foreach ($parts as $part) {
                $time = $part['end'] - $part['start'];
                $amount = self::share($item->costs(), $time, $part['length']) - self::share($off[$item->id], $time, $part['length']);
                $lines[] = $this->part($subscription, $item, $amount, $part['start'], $part['end'], $part['length'], $off[$item->id], $isMore);
            }
        }

        return $lines;
    }

    private function part(Subscription $subscription, SubscriptionItem $item, int $amount, int $start, int $end, int $length, int $off, bool $isMore): InvoiceLine
    {
        $product = $this->catalogue->nameOf($item->price);
        $description = 'Time on '.self::described($item->quantity, $product, $start);
        $part = InvoiceItem::proration($subscription, $item, $item->price, $item->quantity, $amount, $description, $start, $end, null);
        $subscription->remember($item->id, new Debit($item->price, $item->quantity, $product, ['start' => $start, 'end' => $end], $length, $part, off: $off), $isMore);

        return InvoiceLine::ofItem($part);
    }

    /** @return array<string, int> What the discounts take off each item in a whole period. */
    public function discountsOf(Subscription $subscription): array
    {
        $lines = $this->catalogue->invoiceLines($subscription);
        $sums = Sums::of($lines, $subscription->discounts, []);
        $off = [];
        foreach ($lines as $line) {
            $off[$line->item->id] = ($off[$line->item->id] ?? 0) + $sums->off($line->id);
        }

        return $off;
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
