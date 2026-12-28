<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use LogicException;

/** @internal */
final class Price
{
    /** @link https://docs.stripe.com/api/prices/create "at most 12 decimal places" */
    private const DECIMALS = 12;

    public readonly string $id;

    public readonly int $created;

    public bool $isActive = true;

    public ?string $nickname = null;

    public ?string $lookupKey = null;

    /** Only a plan has one. */
    public ?int $trialDays = null;

    /** How usage adds up: sum, count, max, or one of the last values. */
    public string $counts = 'sum';

    /** @var array<array-key, mixed> */
    public array $metadata = [];

    /**
     * @param  string  $amount  In the smallest unit of the currency, with decimals when it has a fraction of one.
     * @param  array{interval: string, interval_count: int}|null  $recurring  Null for a one-time price.
     */
    public function __construct(
        public readonly string $product,
        public readonly string $currency,
        public readonly string $amount,
        public readonly ?array $recurring,
        public string $taxBehaviour,
        public readonly ?string $account,
        ?string $id = null,
        public readonly string $usageType = 'licensed',
        public readonly ?string $meter = null,
        public readonly ?string $aggregateUsage = null,
    ) {
        $this->id = $id ?? Id::make('price');
        $this->created = time();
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

    /** What a number of these cost. A fraction of the smallest unit is rounded, and half of one goes up. Checked in Stripe test mode on 2026-12-28. */
    public function total(int $quantity): int
    {
        [$whole, $fraction] = explode('.', $this->amount) + [1 => ''];
        $one = 10 ** self::DECIMALS;

        return (int) $whole * $quantity + intdiv((int) str_pad($fraction, self::DECIMALS, '0') * $quantity + intdiv($one, 2), $one);
    }

    /**
     * @link https://docs.stripe.com/api/prices/object
     *
     * @return array<string, mixed>
     */
    public function toArray(ApiVersion $version): array
    {
        return [
            'id' => $this->id,
            'object' => 'price',
            'active' => $this->isActive,
            'billing_scheme' => 'per_unit',
            'created' => $this->created,
            'currency' => $this->currency,
            'custom_unit_amount' => null,
            'livemode' => false,
            'lookup_key' => $this->lookupKey,
            'metadata' => (object) $this->metadata,
            'nickname' => $this->nickname,
            'product' => $this->product,
            'recurring' => $this->recurring === null ? null : [...$this->recurring, 'usage_type' => $this->usageType, ...($version === ApiVersion::August2023 ? ['aggregate_usage' => $this->aggregateUsage] : ['meter' => $this->meter])],
            'tax_behavior' => $this->taxBehaviour,
            'tiers_mode' => null,
            'transform_quantity' => null,
            'type' => $this->type(),
            // Null when the amount has a fraction of the smallest unit.
            'unit_amount' => str_contains($this->amount, '.') ? null : (int) $this->amount,
            'unit_amount_decimal' => $this->amount,
        ];
    }
}
