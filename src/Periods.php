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

    /** @return list<InvoiceLine> The current period of each item for which one begins. One that is cut short is an invoice item, which is not kept yet, and comes first. */
    public function lines(Subscription $subscription, ApiVersion $version): array
    {
        [$parts, $whole] = $this->starting($subscription);

        $rests = [];
        foreach ($whole as $place => $item) {
            if ($item->since !== null && $item->since === $subscription->periodStart && $subscription->isPartial()) { // It pays a share from the end of its trial offer to the billing date. Checked in Stripe test mode on 2026-12-30.
                $rests[] = InvoiceLine::ahead($subscription, $item, $this->catalogue->nameOf($item->price), $subscription->periodOf($item))[0];
                unset($whole[$place]);
            }
        }
        $whole = array_values($whole);
        if ($subscription->billingSchedules !== []) {
            return [...$this->parts($subscription, $parts, $version, isMore: true), ...$rests, ...array_merge(...array_map(fn (SubscriptionItem $item): array => $this->ahead($subscription, $item), $whole))];
        }

        return [...$this->parts($subscription, $parts, $version, isMore: $subscription->isRestarted), ...$rests, ...($whole === [] ? [] : $this->catalogue->invoiceLines($subscription, items: $whole))];
    }

    /**
     * The current period of an item, and all until its billing schedule ends.
     *
     * @link https://docs.stripe.com/billing/subscriptions/prebilling
     *
     * @return list<InvoiceLine>
     */
    private function ahead(Subscription $subscription, SubscriptionItem $item): array
    {
        $lines = $this->catalogue->invoiceLines($subscription, items: [$item]);
        [$end, $until] = [$subscription->periodOf($item)['end'], $subscription->billedUntil($item)];
        foreach ($until > $end ? $subscription->partsOf($end, $until, $item->price) : [] as $part) {
            $lines = [...$lines, ...InvoiceLine::ahead($subscription, $item, $this->catalogue->nameOf($item->price), $part)];
        }

        return $lines;
    }

    /**
     * A part of a period is an invoice item too, and the newest one, so it comes before what waited. Checked in Stripe test mode on 2026-12-30.
     *
     * @param  list<InvoiceLine>  $waiting
     * @param  list<InvoiceLine>  $period
     * @return list<InvoiceLine>
     */
    public static function withPartsFirst(array $waiting, array $period): array
    {
        $isPart = fn (InvoiceLine $line): bool => $line->item instanceof InvoiceItem;

        return [...array_values(array_filter($period, $isPart)), ...$waiting, ...array_values(array_filter($period, fn (InvoiceLine $line): bool => ! $isPart($line)))];
    }

    /** @return array{array<string, array{int, int}>, list<SubscriptionItem>} The items that begin now: the times of those that are cut short, and those that have a whole period or are billed by usage. */
    private function starting(Subscription $subscription): array
    {
        [$parts, $whole] = [[], []];
        foreach ($subscription->startingItems() as $item) {
            ['start' => $start, 'end' => $end, 'length' => $length] = $subscription->periodOf($item);
            // Another item can have begun a new period for all, and a billing schedule bills ahead. Checked in Stripe test mode on 2026-12-30.
            if (($subscription->isRestarted || $subscription->billingSchedules !== []) && ! $item->isMetered() && $item->billedEnd() > $start) {
                $parts += $item->billedEnd() < $end ? [$item->id => [$item->billedEnd(), $end]] : [];
            } elseif ($item->isMetered() || $subscription->isTrialPeriod() || $end - $start >= $length || $item->since === $start) {
                $whole[] = $item;
            } else {
                $parts[$item->id] = [$start, $end];
            }
        }

        return [$parts, $whole];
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
        if ($subscription->isTrialPeriod()) {
            return $this->lines($subscription, $version);
        }
        if ($subscription->isClassic() && $isBackdated && ! $subscription->isPartial()) {
            return [
                ...($isProrated ? $this->parts($subscription, self::times($subscription, $subscription->startDate, $subscription->created), $version) : []),
                ...$this->catalogue->invoiceLines($subscription),
            ];
        }
        if (! $isBackdated && (! $subscription->isClassic() || ! $subscription->isPartial())) {
            $whole = array_values(array_filter($this->starting($subscription)[1], fn (SubscriptionItem $item): bool => ! $item->isMetered()));

            return $isProrated || ! $subscription->isPartial() ? $this->lines($subscription, $version) : ($whole === [] ? [] : $this->catalogue->invoiceLines($subscription, items: $whole));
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

        return $isProrated ? [...$this->parts($subscription, self::times($subscription, $subscription->startDate), $version), ...$this->usage($subscription)] : [];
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
     * @param  array<string, array{int, int}>  $times  When it starts and ends, by the ID of the item. The others are left out.
     * @param  bool  $isMore  Whether the time before it was billed already.
     * @return list<InvoiceLine>
     */
    public function parts(Subscription $subscription, array $times, ApiVersion $version, bool $isMore = false): array
    {
        $off = $times === [] ? [] : $this->discountsOf($subscription);
        $lines = [];
        foreach ($subscription->items as $item) {
            if ($item->isMetered() || ! isset($times[$item->id])) {
                continue;
            }
            [$start, $end] = $times[$item->id];
            $parts = $subscription->partsOf($start, $end, $item->price);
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
     * From a time until the period of each item ends.
     *
     * @return array<string, array{int, int}>
     */
    public static function times(Subscription $subscription, int $start, ?int $end = null): array
    {
        return array_map(fn (int $itsEnd): array => [$start, $end ?? $itsEnd], $subscription->ends());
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
        $lines = $this->catalogue->invoiceLines($subscription, items: $subscription->items);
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
