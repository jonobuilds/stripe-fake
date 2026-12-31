<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * What the lines of an invoice come to with their discounts and taxes.
 *
 * Which line gets a unit that is left over after rounding was read from invoices in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/subscriptions/coupons
 * @link https://docs.stripe.com/billing/taxes/tax-rates
 */
final readonly class Sums
{
    /** Where the taxes on the shipping are among those of the lines. */
    public const SHIPPING = 'shipping';

    /** A percentage has at most four decimal places, so this many parts of a whole count it exactly. */
    private const PARTS = 1_000_000;

    /**
     * @param  array<string, list<array{discount: Discount, amount: int}>>  $discounts  By line.
     * @param  array<string, list<array{rate: Record, amount: int, taxable: int, reason: string|null}>>  $taxes  By line.
     * @param  array<string, list<array{grant: Record, amount: int, transaction: string|null}>>  $credits  The billing credits, by line.
     * @param  list<array{discount: Discount, amount: int}>  $totalDiscounts  Also with what a line does not show.
     * @param  int  $itemized  What prorations itemize and the subtotal still has.
     */
    private function __construct(
        public array $discounts,
        public array $taxes,
        public int $subtotal,
        public int $total,
        public array $credits,
        private array $totalDiscounts,
        public int $itemized,
    ) {}

    /**
     * @param  list<InvoiceLine>  $lines  As the invoice shows them.
     * @param  list<Discount>  $discounts  Of the whole invoice.
     * @param  list<Record>  $rates  For the lines without tax rates of their own.
     * @param  array<string, int>  $known  What the only discount takes off some lines, by line.
     * @param  AutomaticTax|null  $automatic  Which finds the taxes itself when it is on.
     * @param  array{rate: Record, amount: int}|null  $shipping  What sending it costs, which only automatic tax counts. It is not in the total.
     * @param  bool  $isPreview  Whether it is a preview for a subscription with the flexible billing mode.
     * @param  (Closure(InvoiceLine, int): list<array{grant: Record, amount: int, transaction: string|null}>)|null  $credit  The billing credits for a line, given what is left to pay of it.
     */
    public static function of(array $lines, array $discounts, array $rates, array $known = [], ?AutomaticTax $automatic = null, ?array $shipping = null, ?Closure $credit = null, bool $isPreview = false): self
    {
        $left = $off = $products = $ofItem = [];
        foreach ($lines as $line) {
            $left[$line->id] = $line->net();
            $off[$line->id] = [];
            $products[$line->id] = $line->item->price->product;
            $ofItem[$line->own === null ? $line->item->id : $line->id][] = $line;
        }
        // The lines of a tiered price share the discounts of their item. Checked in Stripe test mode on 2026-12-28.
        $groups = array_map(fn (array $own): array => [$own[0]->discounts(), $own], array_values($ofItem));
        $subtotal = 0;
        foreach ([...$groups, [$discounts, $lines]] as $place => [$taken, $from]) {
            $subtotal = $place === count($groups) ? array_sum($left) : 0; // After the discounts of the items.
            foreach ($taken as $discount) {
                $shares = [];
                foreach ($from as $line) {
                    $shares[$line->id] = ! isset($known[$line->id]) && $line->isDiscountable() && $discount->appliesTo($products[$line->id]) ? max(0, $left[$line->id]) : 0;
                }
                foreach (self::shared($discount->of(array_sum($shares), $from[0]->item->price->currency ?? ''), $shares) as $id => $amount) {
                    $amount = $known[$id] ?? $amount;
                    $off[$id][] = ['discount' => $discount, 'amount' => $amount];
                    $left[$id] -= $amount;
                }
            }
        }
        $totals = self::totals($lines, $off, $discounts, $isPreview);
        $itemized = 0;
        // What prorations itemize comes off after the subtotal, unless it belongs to an item. A preview leaves out a discount that is used up. Checked in Stripe test mode on 2026-12-30.
        $later = array_column($isPreview ? $discounts : array_filter(array_column($totals, 'discount'), fn (Discount $one): bool => $one->subscriptionItem === null), 'id');
        foreach ($lines as $line) {
            foreach ($line->item instanceof InvoiceItem ? $line->item->itemized : [] as $one) {
                $itemized += in_array($one['discount']->id, $later, true) ? $one['amount'] : 0;
            }
            if ($line->item instanceof InvoiceItem && $line->item->listsDiscounts) {
                $off[$line->id] = self::listed($line->item, $off[$line->id]);
            }
        }
        // After the discounts and before the taxes: https://docs.stripe.com/billing/subscriptions/usage-based/billing-credits#apply-credit-grants
        $credits = [];
        foreach ($lines as $line) {
            $credits[$line->id] = $credit === null ? [] : $credit($line, $left[$line->id]);
            $left[$line->id] -= array_sum(array_column($credits[$line->id], 'amount'));
        }

        $own = [];
        foreach ($lines as $line) {
            $own[$line->id] = $line->taxRates() === [] ? $rates : $line->taxRates();
        }
        $taxes = $automatic === null ? self::taxes($own, $left) : self::automatic($automatic, $lines, $left, $shipping);
        foreach ($lines as $line) {
            $taxes[$line->id] = $line->countedTaxes() !== [] ? $line->countedTaxes() : $taxes[$line->id];
        }
        $added = 0;
        foreach (array_merge(...array_values($taxes)) as $tax) {
            $added += $tax['rate']->is('inclusive') ? 0 : $tax['amount'];
        }

        return new self($off, $taxes, $subtotal + $itemized, array_sum($left) + $added, array_filter($credits), $totals, $itemized);
    }

    /** What the discounts take off a line. */
    public function off(string $line): int
    {
        return array_sum(array_column($this->discounts[$line] ?? [], 'amount'));
    }

    /** The tax that is part of the price of a line, or of all of them. */
    public function inside(?string $line = null): int
    {
        $inside = 0;
        foreach ($line === null ? array_merge(...array_values(array_diff_key($this->taxes, [self::SHIPPING => 1]))) : $this->taxes[$line] ?? [] as $tax) {
            $inside += $tax['rate']->is('inclusive') ? $tax['amount'] : 0;
        }

        return $inside;
    }

    public function tax(): int
    {
        return array_sum(array_column(array_merge(...array_values($this->taxes)), 'amount'));
    }

    /** @return list<array{discount: Discount, amount: int}> */
    public function totalDiscounts(): array
    {
        return $this->totalDiscounts;
    }

    /**
     * What each discount takes off some lines together.
     *
     * @param  list<InvoiceLine>  $lines
     * @return list<array{discount: Discount, amount: int}>
     */
    public function discountsOf(array $lines): array
    {
        return self::added(array_merge(...array_map(fn (InvoiceLine $line): array => $this->discounts[$line->id] ?? [], $lines)));
    }

    /**
     * What each discount takes off everything, in the order of the lines. What is used up comes last, and in a preview those of items come first.
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @param  list<InvoiceLine>  $lines
     * @param  array<string, list<array{discount: Discount, amount: int}>>  $off  By line.
     * @param  list<Discount>  $discounts  Of the whole invoice.
     * @return list<array{discount: Discount, amount: int}>
     */
    private static function totals(array $lines, array $off, array $discounts, bool $isPreview): array
    {
        $ofInvoice = array_column($discounts, 'id');
        $first = $then = $last = $isTaken = [];
        foreach ($lines as $line) {
            $itemized = $line->item instanceof InvoiceItem ? $line->item->itemized : [];
            // The place of a discount that a line only names counts too.
            $named = $line->item instanceof InvoiceItem && $line->item->listsDiscounts ? self::listed($line->item, []) : [];
            foreach ($itemized === [] ? $named : [] as $one) {
                $then[] = $one;
            }
            foreach ([...$itemized, ...$off[$line->id]] as $place => $one) {
                $isTaken[$one['discount']->id] = true;
                $isShared = in_array($one['discount']->id, $ofInvoice, true);
                if ($place < count($itemized) && ! $isShared && $one['discount']->subscriptionItem === null) {
                    $last[] = $one;
                } elseif ($isPreview && ! $isShared) {
                    $first[] = $one;
                } else {
                    $then[] = $one;
                }
            }
        }

        return array_values(array_filter(self::added([...$first, ...$then, ...$last]), fn (array $one): bool => isset($isTaken[$one['discount']->id])));
    }

    /**
     * @param  list<array{discount: Discount, amount: int}>  $all
     * @return list<array{discount: Discount, amount: int}> Each discount once.
     */
    private static function added(array $all): array
    {
        $totals = [];
        foreach ($all as $one) {
            $id = $one['discount']->id;
            $totals[$id] = ['discount' => $one['discount'], 'amount' => ($totals[$id]['amount'] ?? 0) + $one['amount']];
        }

        return array_values($totals);
    }

    /**
     * The line of a proration shows the discounts that its amount counts, as nothing when it does not itemize them.
     *
     * @param  list<array{discount: Discount, amount: int}>  $off  What the discounts of the invoice take off it.
     * @return list<array{discount: Discount, amount: int}>
     */
    private static function listed(InvoiceItem $item, array $off): array
    {
        if ($item->itemized !== []) {
            return $item->itemized;
        }
        $own = array_filter($item->subscriptionItem->discounts ?? [], fn (Discount $discount): bool => in_array($discount->id, $item->countedDiscounts(), true));

        return [...array_map(fn (Discount $discount): array => ['discount' => $discount, 'amount' => 0], array_values($own)), ...$off];
    }

    /** @return list<array{rate: Record, amount: int, taxable: int, reason: string|null}> */
    public function totalTaxes(): array
    {
        $totals = [];
        foreach ($this->taxes as $ofLine) {
            foreach ($ofLine as $one) {
                $id = $one['rate']->id;
                $totals[$id] = [
                    'rate' => $one['rate'],
                    'amount' => ($totals[$id]['amount'] ?? 0) + $one['amount'],
                    'taxable' => ($totals[$id]['taxable'] ?? 0) + $one['taxable'],
                    'reason' => $one['reason'],
                ];
            }
        }

        return array_values($totals);
    }

    /**
     * Shares a sum in proportion. What rounding leaves goes to the lines after it.
     *
     * @param  array<string, int>  $shares
     * @return array<string, int>
     */
    private static function shared(int $sum, array $shares): array
    {
        $all = array_sum($shares);
        $until = $given = 0;
        $parts = [];
        foreach ($shares as $id => $share) {
            $until += $share;
            $next = $all === 0 ? 0 : self::portion($sum, $until, $all);
            $parts[$id] = $share === 0 ? 0 : $next - $given;
            $given = $next;
        }

        return $parts;
    }

    /** $sum * $until / $all, rounded down. */
    private static function portion(int $sum, int $until, int $all): int
    {
        return self::shareOf($sum, $until, $all)[0];
    }

    /**
     * $sum * $until / $all, and what is left. The product of two large sums is more than an integer holds.
     *
     * @return array{int, int}
     */
    private static function shareOf(int $sum, int $until, int $all): array
    {
        if ($sum === 0 || $until <= intdiv(PHP_INT_MAX, $sum)) {
            return [intdiv($sum * $until, $all), $sum * $until % $all];
        }
        $whole = $rest = 0;
        foreach (str_split(decbin($sum)) as $bit) {
            $rest = 2 * $rest + ($bit === '1' ? $until : 0);
            $whole = 2 * $whole + intdiv($rest, $all);
            $rest %= $all;
        }

        return [$whole, $rest];
    }

    /**
     * The taxes on one amount.
     *
     * @param  list<Record>  $rates
     * @param  list<string>|null  $reasons  Why automatic tax took each of these. Null when somebody else chose them.
     * @return list<array{rate: Record, amount: int, taxable: int, reason: string|null}>
     */
    public static function taxesOn(int $amount, array $rates, ?array $reasons = null): array
    {
        return $reasons === null || $rates === [] ? self::taxes(['one' => $rates], ['one' => $amount])['one'] : self::rounded(['one' => [
            'taxes' => array_map(fn (Record $rate, ?string $reason): array => ['rate' => $rate, 'reason' => $reason ?? $reasons[0] ?? 'standard_rated'], $rates, array_slice($reasons, 0, count($rates))),
            'amount' => $amount,
        ]])['one'];
    }

    /**
     * @param  list<InvoiceLine>  $lines
     * @param  array<string, int>  $left  What is to pay for each line, after its discounts.
     * @param  array{rate: Record, amount: int}|null  $shipping
     * @return array<string, list<array{rate: Record, amount: int, taxable: int, reason: string|null}>>
     */
    private static function automatic(AutomaticTax $automatic, array $lines, array $left, ?array $shipping): array
    {
        $found = [];
        foreach ($lines as $line) {
            $found[$line->id] = [$automatic->on($line->item->price), $left[$line->id]];
        }
        if ($shipping !== null) {
            $found[self::SHIPPING] = [$automatic->onShipping($shipping['rate'], $lines === [] ? '' : $lines[0]->item->price->currency), $shipping['amount']];
        }
        $taxed = [];
        foreach ($found as $id => [$taxes, $amount]) {
            if ($taxes !== null) {
                $taxed[$id] = ['taxes' => $taxes, 'amount' => $amount];
            }
        }

        return self::rounded($taxed) + array_fill_keys(array_keys($found), []);
    }

    /**
     * How Stripe Tax rounds. The tax on what is paid and that on what is given back are each rounded as a whole. A half on a line goes down
     * when that whole is rounded down, and up otherwise. When the lines then come to more or less than the whole, those with the most tax
     * give or take one unit each. Of lines with the same tax, Stripe does not say which ones do.
     *
     * Read from invoices with several lines in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/tax/calculating#rounding
     *
     * @param  array<string, array{taxes: non-empty-list<array{rate: Record, reason: string}>, amount: int}>  $lines
     * @return array<string, non-empty-list<array{rate: Record, amount: int, taxable: int, reason: string|null}>>
     */
    public static function rounded(array $lines): array
    {
        $groups = $taxes = [];
        foreach ($lines as $id => ['taxes' => $own, 'amount' => $amount]) {
            $taxes[$id] = array_map(fn (array $tax): array => ['rate' => $tax['rate'], 'amount' => 0, 'taxable' => 0, 'reason' => $tax['reason']], $own);
            $due = array_filter($own, fn (array $tax): bool => in_array($tax['reason'], Tax::TAXED, true));
            $whole = self::PARTS + array_sum(array_map(fn (array $tax): int => $tax['rate']->is('inclusive') ? self::parts($tax['rate']) : 0, $due));
            foreach ($due as $number => $tax) {
                $key = $tax['rate']->id.($amount < 0 ? '-' : '+').$whole;
                $groups[$key] ??= ['rate' => $tax['rate'], 'whole' => $whole, 'amounts' => [], 'numbers' => []];
                $groups[$key]['amounts'][$id] = $amount;
                $groups[$key]['numbers'][$id] = $number;
            }
        }
        foreach ($groups as ['rate' => $rate, 'whole' => $whole, 'amounts' => $amounts, 'numbers' => $numbers]) {
            $parts = self::parts($rate);
            $rest = self::shareOf(abs(array_sum($amounts)), $parts, $whole)[1];
            $isDown = $rest !== 0 && 2 * $rest < $whole;
            $group = array_map(fn (int $amount): int => self::divided($amount, $parts, $whole, $isDown), $amounts);
            $difference = self::divided(array_sum($amounts), $parts, $whole) - array_sum($group);
            uasort($group, fn (int $one, int $other): int => abs($other) <=> abs($one));
            $place = 0;
            foreach ($group as $id => $tax) {
                $taxes[$id][$numbers[$id]] = [
                    'rate' => $rate,
                    'amount' => $tax + ($place++ < abs($difference) ? $difference <=> 0 : 0),
                    'taxable' => $rate->is('inclusive') ? self::divided($amounts[$id], self::PARTS, $whole) : $amounts[$id],
                    'reason' => $taxes[$id][$numbers[$id]]['reason'],
                ];
            }
        }

        return $taxes;
    }

    /** $sum * $parts / $by as the nearest whole number. A half goes away from zero, or towards it. */
    private static function divided(int $sum, int $parts, int $by, bool $isHalfDown = false): int
    {
        [$whole, $rest] = self::shareOf(abs($sum), $parts, $by);

        return ($sum < 0 ? -1 : 1) * ($whole + (2 * $rest > $by || (2 * $rest === $by && ! $isHalfDown) ? 1 : 0));
    }

    private static function parts(Record $rate): int
    {
        return Rounding::nearest(self::part($rate) * self::PARTS);
    }

    /**
     * A tax is rounded for every line and for the invoice. When these differ, one line takes the difference: the one with the
     * most tax when it goes down, and the one with the least when it goes up.
     *
     * @param  array<string, list<Record>>  $rates  Of each line.
     * @param  array<string, int>  $left  What is to pay for each line, after its discounts.
     * @return array<string, list<array{rate: Record, amount: int, taxable: int, reason: string|null}>>
     */
    private static function taxes(array $rates, array $left): array
    {
        $exact = $rounded = $known = $net = $wholes = [];
        $taxes = array_fill_keys(array_keys($rates), []);
        foreach ($rates as $line => $own) {
            $inside = array_sum(array_map(fn (Record $rate): float => $rate->is('inclusive') ? self::part($rate) : 0.0, $own));
            $net[$line] = $left[$line];
            $wholes[$line] = self::PARTS + array_sum(array_map(fn (Record $rate): int => $rate->is('inclusive') ? self::parts($rate) : 0, $own));
            foreach ($own as $rate) {
                $known[$rate->id] = $rate;
                $price = $left[$line] / (1 + $inside);
                $exact[$rate->id][$line] = $rate->is('inclusive') && $inside === self::part($rate) ? $left[$line] - $price : $price * self::part($rate);
                $rounded[$rate->id][$line] = self::divided($left[$line], self::parts($rate), $wholes[$line]);
                $net[$line] -= $rate->is('inclusive') ? $rounded[$rate->id][$line] : 0;
            }
        }
        $adjusted = $net;
        foreach ($rounded as $id => $ofLines) {
            $sum = self::sumOf(array_intersect_key($left, $ofLines), $wholes, $known[$id]) ?? Rounding::nearest(round(array_sum($exact[$id]), 6));
            $difference = $sum - array_sum($ofLines);
            if ($difference !== 0) {
                $line = array_keys($ofLines, $difference > 0 ? min($ofLines) : max($ofLines), true)[0];
                $rounded[$id][$line] += $difference;
                $adjusted[$line] -= $known[$id]->is('inclusive') ? $difference : 0;
            }
        }
        foreach ($rounded as $id => $ofLines) {
            foreach ($ofLines as $line => $amount) {
                $taxes[$line][] = ['rate' => $known[$id], 'amount' => $amount, 'taxable' => $known[$id]->is('inclusive') ? $adjusted[$line] : $net[$line], 'reason' => null];
            }
        }

        return $taxes;
    }

    /**
     * The tax of the invoice, without the small errors of fractions. Half a cent goes up, unless a line has a fraction without an end, such as
     * 166.66: Stripe cuts those, so their sum stays a little below the half. Checked in Stripe test mode on 2026-12-28 and 2026-12-31.
     *
     * @param  array<string, int>  $left  What is to pay for each line.
     * @param  array<string, int>  $wholes  What a price is with the taxes in it, in parts of the price without them.
     * @return int|null Null when the lines have different taxes inside.
     */
    private static function sumOf(array $left, array $wholes, Record $rate): ?int
    {
        $bases = array_unique(array_intersect_key($wholes, $left));
        if (count($bases) !== 1) {
            return null;
        }
        $whole = min($bases);
        $parts = self::parts($rate);
        $isCut = array_filter($left, fn (int $amount): bool => abs($amount) * $parts % $whole * self::PARTS % $whole !== 0) !== [];

        return self::divided(array_sum($left), $parts, $whole, isHalfDown: $isCut);
    }

    private static function part(Record $rate): float
    {
        $percentage = $rate->values['percentage'] ?? 0;

        return is_numeric($percentage) ? $percentage / 100 : 0.0;
    }
}
