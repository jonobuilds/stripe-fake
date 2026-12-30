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
     */
    private function __construct(
        public array $discounts,
        public array $taxes,
        public int $subtotal,
        public int $total,
        public array $credits,
    ) {}

    /**
     * @param  list<InvoiceLine>  $lines  As the invoice shows them.
     * @param  list<Discount>  $discounts  Of the whole invoice.
     * @param  list<Record>  $rates  For the lines without tax rates of their own.
     * @param  array<string, int>  $known  What the only discount takes off some lines, by line.
     * @param  AutomaticTax|null  $automatic  Which finds the taxes itself when it is on.
     * @param  array{rate: Record, amount: int}|null  $shipping  What sending it costs, which only automatic tax counts. It is not in the total.
     * @param  (Closure(InvoiceLine, int): list<array{grant: Record, amount: int, transaction: string|null}>)|null  $credit  The billing credits for a line, given what is left to pay of it.
     */
    public static function of(array $lines, array $discounts, array $rates, array $known = [], ?AutomaticTax $automatic = null, ?array $shipping = null, ?Closure $credit = null): self
    {
        $left = $off = $products = $ofItem = [];
        foreach ($lines as $line) {
            $left[$line->id] = $line->amount();
            $off[$line->id] = [];
            $products[$line->id] = $line->item->price->product;
            $ofItem[$line->item->id][] = $line;
        }
        // The lines of a tiered price share the discounts of their item. Checked in Stripe test mode on 2026-12-28.
        $groups = array_map(fn (array $own): array => [$own[0]->item->discounts, $own], array_values($ofItem));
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
        // After the discounts and before the taxes: https://docs.stripe.com/billing/subscriptions/usage-based/billing-credits#apply-credit-grants
        $credits = [];
        foreach ($lines as $line) {
            $credits[$line->id] = $credit === null ? [] : $credit($line, $left[$line->id]);
            $left[$line->id] -= array_sum(array_column($credits[$line->id], 'amount'));
        }

        $own = [];
        foreach ($lines as $line) {
            $own[$line->id] = $line->item->taxRates === [] ? $rates : $line->item->taxRates;
        }
        $taxes = $automatic === null ? self::taxes($own, $left) : self::automatic($automatic, $lines, $left, $shipping);
        $added = 0;
        foreach (array_merge(...array_values($taxes)) as $tax) {
            $added += $tax['rate']->is('inclusive') ? 0 : $tax['amount'];
        }

        return new self($off, $taxes, $subtotal, array_sum($left) + $added, array_filter($credits));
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
        $totals = [];
        foreach ($this->discounts as $ofLine) {
            foreach ($ofLine as $one) {
                $id = $one['discount']->id;
                $totals[$id] = ['discount' => $one['discount'], 'amount' => ($totals[$id]['amount'] ?? 0) + $one['amount']];
            }
        }

        return array_values($totals);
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

    /** $sum * $until / $all, rounded down. The product of two large sums is more than an integer holds. */
    private static function portion(int $sum, int $until, int $all): int
    {
        if ($sum === 0 || $until <= intdiv(PHP_INT_MAX, $sum)) {
            return intdiv($sum * $until, $all);
        }
        $whole = $rest = 0;
        foreach (str_split(decbin($sum)) as $bit) {
            $rest = 2 * $rest + ($bit === '1' ? $until : 0);
            $whole = 2 * $whole + intdiv($rest, $all);
            $rest %= $all;
        }

        return $whole;
    }

    /**
     * The taxes on one amount.
     *
     * @param  list<Record>  $rates
     * @param  string|null  $reason  Why automatic tax took one of these. Null when somebody else chose them.
     * @return list<array{rate: Record, amount: int, taxable: int, reason: string|null}>
     */
    public static function taxesOn(int $amount, array $rates, ?string $reason = null): array
    {
        return $reason === null || $rates === [] ? self::taxes(['one' => $rates], ['one' => $amount])['one'] : self::rounded(['one' => ['rate' => $rates[0], 'reason' => $reason, 'amount' => $amount]])['one'];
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
        foreach ($found as $id => [$tax, $amount]) {
            if ($tax !== null) {
                $taxed[$id] = $tax + ['amount' => $amount];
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
     * @param  array<string, array{rate: Record, reason: string, amount: int}>  $lines
     * @return array<string, list<array{rate: Record, amount: int, taxable: int, reason: string|null}>>
     */
    private static function rounded(array $lines): array
    {
        $groups = $taxes = [];
        foreach ($lines as $id => $line) {
            $taxes[$id] = [['rate' => $line['rate'], 'amount' => 0, 'taxable' => 0, 'reason' => $line['reason']]];
            if ($line['reason'] === 'standard_rated') {
                $groups[$line['rate']->id.($line['amount'] < 0 ? '-' : '+')][$id] = $line['amount'];
            }
        }
        foreach ($groups as $amounts) {
            $rate = $lines[array_key_first($amounts)]['rate'];
            $parts = self::parts($rate);
            $whole = self::PARTS + ($rate->is('inclusive') ? $parts : 0);
            $sum = abs(array_sum($amounts)) * $parts;
            $isDown = $sum % $whole !== 0 && 2 * ($sum % $whole) < $whole;
            $group = array_map(fn (int $amount): int => self::divided($amount * $parts, $whole, $isDown), $amounts);
            $difference = self::divided(array_sum($amounts) * $parts, $whole) - array_sum($group);
            uasort($group, fn (int $one, int $other): int => abs($other) <=> abs($one));
            $place = 0;
            foreach ($group as $id => $tax) {
                $taxes[$id] = [[
                    'rate' => $rate,
                    'amount' => $tax + ($place++ < abs($difference) ? $difference <=> 0 : 0),
                    'taxable' => $rate->is('inclusive') ? self::divided($amounts[$id] * self::PARTS, $whole) : $amounts[$id],
                    'reason' => 'standard_rated',
                ]];
            }
        }

        return $taxes;
    }

    /** The nearest whole number. A half goes away from zero, or towards it. */
    private static function divided(int $sum, int $by, bool $isHalfDown = false): int
    {
        return ($sum < 0 ? -1 : 1) * intdiv(2 * abs($sum) + $by - ($isHalfDown ? 1 : 0), 2 * $by);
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
        $exact = $rounded = $known = $net = [];
        $taxes = array_fill_keys(array_keys($rates), []);
        foreach ($rates as $line => $own) {
            $inside = array_sum(array_map(fn (Record $rate): float => $rate->is('inclusive') ? self::part($rate) : 0.0, $own));
            $net[$line] = $left[$line];
            foreach ($own as $rate) {
                $known[$rate->id] = $rate;
                $price = $left[$line] / (1 + $inside);
                $exact[$rate->id][$line] = $rate->is('inclusive') && $inside === self::part($rate) ? $left[$line] - $price : $price * self::part($rate);
                $rounded[$rate->id][$line] = Rounding::nearest($exact[$rate->id][$line]);
                $net[$line] -= $rate->is('inclusive') ? $rounded[$rate->id][$line] : 0;
            }
        }
        $adjusted = $net;
        foreach ($rounded as $id => $ofLines) {
            $difference = Rounding::nearest(array_sum($exact[$id])) - array_sum($ofLines);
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

    private static function part(Record $rate): float
    {
        $percentage = $rate->values['percentage'] ?? 0;

        return is_numeric($percentage) ? $percentage / 100 : 0.0;
    }
}
