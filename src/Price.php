<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use LogicException;

/** @internal */
final class Price
{
    /** Stripe takes "at most 12 decimal places". Two halves of them keep every product below what an integer holds. */
    private const HALF_OF_DECIMALS = 6;

    /**
     * The largest sum that Stripe counts, for one price and for all items of a subscription together. It charges less, but a trial, a coupon
     * or the wait for the next invoice can come first. Checked in Stripe test mode on 2026-12-30.
     */
    private const LARGEST_SUM = 99_999_999_999_999;

    public readonly string $id;

    public readonly int $created;

    public bool $isActive = true;

    public ?string $nickname = null;

    public ?string $lookupKey = null;

    /** Only a plan has one. */
    public ?int $trialDays = null;

    /** Made for the phase of a schedule. It is not active, and the subscription still gets it. Checked in Stripe test mode on 2027-01-01. */
    public bool $isOfSchedule = false;

    /** How usage adds up: sum, count, max, or one of the last values. */
    public string $counts = 'sum';

    /** @var array<array-key, mixed> */
    public array $metadata = [];

    /** @var array<string, self> What it costs in other currencies, by currency. They have the same ID. */
    public array $options = [];

    /** The price that this is another currency of. */
    private ?self $of = null;

    /**
     * @param  string|null  $amount  In the smallest unit of the currency, with decimals when it has a fraction of one. Null when the tiers say it.
     * @param  array{interval: string, interval_count: int}|null  $recurring  Null for a one-time price.
     * @param  'graduated'|'volume'|null  $tiersMode
     * @param  list<Tier>  $tiers
     * @param  array{divide_by: int, round: string}|null  $transform  How a quantity becomes a number of packages.
     * @param  array{maximum: int|null, minimum: int|null, preset: int|null}|null  $custom  What the customer can choose to pay.
     */
    public function __construct(
        public string $product,
        public readonly string $currency,
        public readonly ?string $amount,
        public readonly ?array $recurring,
        public string $taxBehaviour,
        public readonly ?string $account,
        ?string $id = null,
        public readonly string $usageType = 'licensed',
        public readonly ?string $meter = null,
        public readonly ?string $aggregateUsage = null,
        public readonly ?string $tiersMode = null,
        public readonly array $tiers = [],
        public readonly ?array $transform = null,
        public readonly ?array $custom = null,
        ?int $created = null,
    ) {
        $this->id = $id ?? Id::make('price');
        $this->created = $created ?? Clock::now();
    }

    /**
     * The same price in another currency, or null when it has no option for that.
     *
     * @link https://docs.stripe.com/api/prices/object#price_object-currency_options
     */
    public function in(string $currency): ?self
    {
        $price = $this->of ?? $this;

        return $price->currency === $currency ? $price : $price->options[$currency] ?? null;
    }

    /**
     * Adds a currency, or changes it.
     *
     * @param  list<Tier>  $tiers
     * @param  array{maximum: int|null, minimum: int|null, preset: int|null}|null  $custom
     */
    public function setOption(string $currency, ?string $amount, string $taxBehaviour, array $tiers, ?array $custom): void
    {
        $option = new self($this->product, $currency, $amount, $this->recurring, $taxBehaviour, $this->account, $this->id, $this->usageType, $this->meter, $this->aggregateUsage, $this->tiersMode, $tiers, $this->transform, $custom);
        $option->of = $this;
        $option->counts = $this->counts;
        $this->options[$currency] = $option;
    }

    /**
     * Every currency that it has, with its own.
     *
     * @return array<string, array<string, mixed>>
     */
    public function showOptions(): array
    {
        $all = [$this->currency => $this] + $this->options;
        ksort($all);

        return array_map(fn (self $option): array => [
            'custom_unit_amount' => $option->custom,
            'tax_behavior' => $option->taxBehaviour,
            'unit_amount' => self::whole($option->amount),
            'unit_amount_decimal' => $option->amount,
        ], $all);
    }

    /** @return non-empty-list<string> The currencies that it is sold in, with its own first. */
    public function currencies(): array
    {
        $price = $this->of ?? $this;

        return [$price->currency, ...array_keys($price->options)];
    }

    /** Billed by usage, after the period in which it was used. */
    public function isMetered(): bool
    {
        return $this->usageType === 'metered';
    }

    /** @return 'one_time'|'recurring' */
    public function type(): string
    {
        return $this->recurring === null ? 'one_time' : 'recurring';
    }

    /** About how long its interval is, to compare it with another one. */
    public function days(): int
    {
        return ($this->recurring['interval_count'] ?? 1) * match ($this->recurring['interval'] ?? 'month') {
            'day' => 1,
            'week' => 7,
            'year' => 360,
            default => 30,
        };
    }

    /**
     * Whether a price can be in a subscription whose shortest interval is that of another one. Days fit in a longer interval only one by one.
     *
     * @link https://docs.stripe.com/billing/subscriptions/mixed-interval#interval-alignment
     */
    public function isMultipleOf(self $shortest): bool
    {
        $isInDays = fn (self $price): bool => in_array($price->recurring['interval'] ?? null, ['day', 'week'], true);

        return $shortest->days() === 1 || ($isInDays($this) === $isInDays($shortest) && $this->days() % $shortest->days() === 0);
    }

    /**
     * When a number of periods since a start are over. A month without the same day ends on its last one, and the next
     * month has the day again, which is why every period counts from the first. Checked in Stripe test mode with test
     * clocks on 2026-12-28.
     *
     * @link https://docs.stripe.com/billing/subscriptions/billing-cycle
     */
    public function periodEnd(int $start, int $periods = 1, ?int $anchor = null): int
    {
        ['interval' => $interval, 'interval_count' => $count] = $this->recurring ?? throw new LogicException('A one-time price has no period.');

        return self::after($start, $interval, $count * $periods, $anchor);
    }

    /**
     * @param  string  $interval  day, week, month or year
     * @param  int|null  $anchor  An earlier start, whose day of the month counts when this start is some months after it.
     */
    public static function after(int $start, string $interval, int $count, ?int $anchor = null): int
    {
        if ($interval === 'day' || $interval === 'week') {
            return $start + $count * ($interval === 'day' ? 1 : 7) * 24 * 60 * 60;
        }

        $months = $count * ($interval === 'year' ? 12 : 1);
        if ($anchor !== null) {
            $since = 12 * ((int) gmdate('Y', $start) - (int) gmdate('Y', $anchor)) + (int) gmdate('n', $start) - (int) gmdate('n', $anchor);
            if (self::monthsAfter($anchor, $since) === $start) {
                return self::monthsAfter($anchor, $since + $months);
            }
        }

        return self::monthsAfter($start, $months);
    }

    /** The same day and time, or the last day of a shorter month. */
    public static function monthsAfter(int $start, int $number): int
    {
        [$year, $month, $day, $hour, $minute, $second] = array_map(intval(...), explode(' ', gmdate('Y n j G i s', $start)));
        $months = $year * 12 + $month - 1 + $number;
        [$year, $month] = [intdiv($months, 12), $months % 12 + 1];
        $lastDay = (int) gmdate('t', (int) gmmktime(0, 0, 0, $month, 1, $year));

        return (int) gmmktime($hour, $minute, $second, $month, min($day, $lastDay), $year);
    }

    /** @return 'per_unit'|'tiered' */
    public function scheme(): string
    {
        return $this->tiers === [] ? 'per_unit' : 'tiered';
    }

    /** What a number of these cost. What is billed by usage costs nothing before it is used, and an invoice asks for its parts then. */
    public function total(int $quantity): int
    {
        $sum = $this->isMetered() ? 0 : array_sum(array_column($this->parts($quantity), 'amount'));
        self::ensureCounted($sum, $this->currency);

        return $sum;
    }

    /**
     * The lines that an invoice has for a quantity, each rounded for itself. Even a quantity of zero pays what the first tier costs once.
     *
     * Checked in Stripe test mode on 2026-12-28, on 2023-08-16, 2025-02-24.acacia, 2025-08-27.basil and 2026-12-16.endive.
     *
     * @link https://docs.stripe.com/subscriptions/pricing-models/tiered-pricing
     *
     * @return non-empty-list<PricePart>
     */
    public function parts(int $quantity): array
    {
        $parts = [];
        foreach ($this->used($quantity) as $number => $units) {
            $tier = $this->tiers[$number];
            $parts[] = new PricePart($units, $tier->unit ?? '0', $this->times($tier->unit ?? '0', $units), $number + 1);
            if ($tier->flat !== null) {
                $parts[] = new PricePart(0, null, $tier->flat, $number + 1);
            }
        }

        return $parts === [] ? [new PricePart($quantity, $this->unit(), $this->times($this->unit(), $this->packages($quantity)))] : $parts;
    }

    /** What a line of an invoice says about the price, such as "at $20.00 / month". */
    public function written(PricePart $part): string
    {
        ['interval' => $interval, 'interval_count' => $count] = $this->recurring ?? throw new LogicException('A one-time price has no period.');

        return ($part->tier === null ? 'at ' : "Tier {$part->tier} at ").ChargeLimits::writtenExactly($part->unit ?? (string) $part->amount, $this->currency)
            .($this->transform === null ? '' : " per {$this->transform['divide_by']} units").' / '.($count === 1 ? $interval : "every {$count} {$interval}s");
    }

    /** What one unit costs, which is that of the first tier before anything is used. */
    public function unit(): string
    {
        return $this->amount ?? $this->tiers[0]->unit ?? '0';
    }

    /** Whether it costs more than Stripe counts. */
    public function isTooMuch(int $quantity): bool
    {
        $sum = (float) $this->amount * $this->packages($quantity);
        foreach ($this->used($quantity) as $number => $units) {
            $sum += (float) $this->tiers[$number]->unit * $units + (float) $this->tiers[$number]->flat;
        }

        return $sum > self::LARGEST_SUM;
    }

    /**
     * How many units each tier has. With "volume", the tier of the whole quantity has them all.
     *
     * @link https://docs.stripe.com/api/prices/object#price_object-tiers_mode
     *
     * @return array<int, int> By the place of the tier. Empty without tiers.
     */
    private function used(int $quantity): array
    {
        $used = [];
        $before = 0;
        foreach ($this->tiers as $number => $tier) {
            $isLast = $tier->upTo === null || $quantity <= $tier->upTo;
            if ($this->tiersMode === 'graduated' || $isLast) {
                $used[$number] = ($isLast ? $quantity : $tier->upTo) - ($this->tiersMode === 'graduated' ? $before : 0);
            }
            if ($isLast) {
                break;
            }
            $before = $tier->upTo;
        }

        return $used;
    }

    /** @link https://docs.stripe.com/api/prices/object#price_object-transform_quantity */
    private function packages(int $quantity): int
    {
        return $this->transform === null
            ? $quantity
            : intdiv($quantity, $this->transform['divide_by']) + ($this->transform['round'] === 'up' && $quantity % $this->transform['divide_by'] > 0 ? 1 : 0);
    }

    /**
     * A fraction of the smallest unit is rounded, and half of one goes up. Checked in Stripe test mode on 2026-12-28.
     *
     * @link https://docs.stripe.com/api/prices/create#create_price-unit_amount_decimal
     */
    private function times(string $amount, int $quantity): int
    {
        self::ensureCounted((float) $amount * $quantity, $this->currency);
        [$whole, $fraction] = explode('.', $amount) + [1 => ''];
        [$high, $low] = array_map(intval(...), str_split(str_pad($fraction, 2 * self::HALF_OF_DECIMALS, '0'), self::HALF_OF_DECIMALS));
        $one = 10 ** self::HALF_OF_DECIMALS;
        // The quantity in parts too, as if both were written in digits of a million, and multiplied by hand.
        [$many, $some, $few] = [intdiv($quantity, $one * $one), intdiv($quantity, $one) % $one, $quantity % $one];
        $next = $low * $some + $high * $few + intdiv($low * $few, $one);
        $sum = $low * $many + $high * $some + intdiv($next, $one);

        return (int) $whole * $quantity + $sum + $high * $many * $one + ($next % $one >= intdiv($one, 2) ? 1 : 0);
    }

    /**
     * Refuses a sum that Stripe does not count. It says so without a param. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/error-codes#amount-too-large
     */
    public static function ensureCounted(float|int $sum, string $currency): void
    {
        if ($sum > self::LARGEST_SUM) {
            throw StripeError::outsideLimits('amount_too_large', 'Amount must be no more than '.ChargeLimits::written(self::LARGEST_SUM, $currency));
        }
    }

    /** An amount as a whole number. Null when it has a fraction of the smallest unit. */
    public static function whole(?string $amount): ?int
    {
        return $amount === null || str_contains($amount, '.') ? null : (int) $amount;
    }

    /**
     * @link https://docs.stripe.com/api/prices/object
     *
     * @return array<string, mixed>
     */
    public function toArray(ApiVersion $version): array
    {
        if ($this->of !== null) {
            return $this->of->toArray($version); // Also where it is sold in another currency. Checked in Stripe test mode on 2026-12-29.
        }

        return Specification::only('price', [
            'id' => $this->id,
            'object' => 'price',
            'active' => $this->isActive,
            'billing_scheme' => $this->scheme(),
            'created' => $this->created,
            'currency' => $this->currency,
            'custom_unit_amount' => $this->custom,
            'livemode' => false,
            'lookup_key' => $this->lookupKey,
            'metadata' => (object) $this->metadata,
            'nickname' => $this->nickname,
            'product' => $this->product,
            'recurring' => $this->recurring === null ? null : [...$this->recurring, 'usage_type' => $this->usageType, 'aggregate_usage' => $this->aggregateUsage, 'meter' => $this->meter],
            'tax_behavior' => $this->taxBehaviour,
            'tiers_mode' => $this->tiersMode,
            'transform_quantity' => $this->transform,
            'type' => $this->type(),
            'unit_amount' => self::whole($this->amount),
            'unit_amount_decimal' => $this->amount,
        ], $version);
    }
}
