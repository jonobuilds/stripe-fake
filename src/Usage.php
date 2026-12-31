<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * How much customers have used of what is billed by usage. Stripe bills that after the period in which it was used.
 *
 * Checked in Stripe test mode on 2026-12-28, except for usage that is not a whole number.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/subscriptions/usage-based
 */
final class Usage
{
    /** Usage records leave five minutes at the end of a period to the next one. Checked in Stripe test mode on 2026-12-28. */
    private const MARGIN_OF_RECORDS = 300;

    /** @var array<string, list<array{at: int, value: float, id: string|null, number: int, received: int}>> By the ID of the subscription item. */
    private array $used = [];

    private int $reports = 0;

    public function __construct(private readonly Events $events, private readonly Delays $delays) {}

    public function add(SubscriptionItem $item, float $value, int $at, ?string $id = null): void
    {
        $this->used[$item->id][] = ['at' => $at, 'value' => $value, 'id' => $id, 'number' => ++$this->reports, 'received' => Clock::now()];
    }

    /**
     * From now on, a meter counts for the new price of an item. Stripe begins with the minute of the change, so that what was used in that
     * minute counts for the new price too. Here only what is reported after the change does. Checked in Stripe test mode on 2026-12-29.
     */
    public function startAgain(SubscriptionItem $item, int $now): SubscriptionItem
    {
        return $item->countedFrom($this->reports, intdiv($now, 60) * 60);
    }

    /** What was used at one moment is this much, whatever was reported before. */
    public function set(SubscriptionItem $item, float $value, int $at): void
    {
        $this->used[$item->id] = array_values(array_filter($this->used[$item->id] ?? [], fn (array $one): bool => $one['at'] !== $at));
        $this->add($item, $value, $at);
    }

    public function at(SubscriptionItem $item, int $at): float
    {
        return array_sum(array_column(array_filter($this->used[$item->id] ?? [], fn (array $one): bool => $one['at'] === $at), 'value'));
    }

    /** Takes one report back. */
    public function forget(string $id): void
    {
        foreach ($this->used as $item => $all) {
            $this->used[$item] = array_values(array_filter($all, fn (array $one): bool => $one['id'] !== $id));
        }
    }

    public function clear(string $item): void
    {
        unset($this->used[$item]);
    }

    /** @return list<InvoiceLine> What was used before the current period of a subscription. None when there was no period yet. */
    public function lines(Subscription $subscription, SubscriptionItem $item, string $product): array
    {
        if ($subscription->isClassic() && ! $subscription->hasBegun) {
            return [InvoiceLine::ofNothing($subscription, $item->used(0), $product, ['start' => self::firstStart($subscription, $item), 'end' => self::edge($item, $subscription->periodEnd)])];
        }

        return $subscription->hasBegun ? $this->until($subscription, $item, $product, $subscription->previousStartOf($item), $subscription->periodStart) : [];
    }

    /** How much was used in the current period until now, without what is billed already. */
    public function soFar(Subscription $subscription, SubscriptionItem $item): int
    {
        return $this->total($item, self::edge($item, $subscription->usageFrom($item, $subscription->periodOf($item)['start'])), $subscription->now() + 1);
    }

    /** @return list<InvoiceLine> What was used in the current period of a subscription that ends then. */
    public function lastLines(Subscription $subscription, SubscriptionItem $item, string $product, int $end): array
    {
        return $this->until($subscription, $item, $product, $subscription->periodOf($item)['start'], $end, isEnd: true);
    }

    /**
     * What was used of an item that the flexible billing mode takes away, or that gets another price. Without any use it is there too, with what the first tier costs once.
     *
     * Checked in Stripe test mode on 2026-12-29, on 2025-06-30.basil, also with tiers and packages.
     *
     * @link https://docs.stripe.com/billing/subscriptions/billing-mode/compare "An invoice item is generated for unbilled usage"
     */
    public function ofRemoved(Subscription $subscription, SubscriptionItem $item, string $product): InvoiceItem
    {
        $lines = $this->lastLines($subscription, $item, $product, $subscription->now());
        ['start' => $start, 'end' => $end] = $lines[0]->period();
        $used = $this->total($item, $start, $end + 1);
        $description = ($used > 0 ? "{$used} × " : '').$product.' from '.gmdate('d M Y', $start).' until '.gmdate('d M Y', $end);

        return InvoiceItem::proration($subscription, $item, $item->price, $used, array_sum(array_map(fn (InvoiceLine $line): int => $line->amount(), $lines)), $description, $start, $end, null);
    }

    /** @return list<InvoiceLine> */
    private function until(Subscription $subscription, SubscriptionItem $item, string $product, int $from, int $to, bool $isEnd = false): array
    {
        $from = $subscription->usageFrom($item, $from);
        // With the classic billing mode, the first period of all has no edge.
        $start = $subscription->isClassic() && $from <= $subscription->created ? self::firstStart($subscription, $item) : self::edge($item, $from);
        $end = $isEnd ? ($item->price->meter === null ? $to : self::edge($item, $to + 59)) : self::edge($item, $to);
        $isFree = $subscription->isFree($from, $to);
        $period = ['start' => $start, 'end' => $end];

        // Even a tiered price costs nothing in a trial. Checked with test clocks on 2026-12-28.
        $used = $this->total($item, $start, $isEnd ? $end + 1 : $end);
        if (! $isFree && $item->price->isTooMuch($used)) {
            throw new StripeFakeException("The usage of {$used} costs more than Stripe counts on one invoice. What Stripe does then is not documented, so stripe-fake does not support it.");
        }

        return $isFree
            ? [InvoiceLine::ofNothing($subscription, $item->used($used), $product, $period, isTrial: true)]
            : InvoiceLine::ofPeriod($subscription, $item->used($used), $product, $period);
    }

    /**
     * With the classic billing mode, usage records count from when the subscription was made, and a meter from when it began.
     *
     * Checked in Stripe test mode on 2026-12-29, on 2023-10-16, 2025-02-24.acacia and 2025-08-27.basil.
     *
     * @link https://docs.stripe.com/billing/subscriptions/backdating
     */
    private static function firstStart(Subscription $subscription, SubscriptionItem $item): int
    {
        return $item->price->meter === null ? $subscription->created : $subscription->startDate;
    }

    /** What counts between two moments, the first one with it. */
    public function total(SubscriptionItem $item, int $from, int $to): int
    {
        $since = $item->price->meter === null ? null : $item->countsFrom;
        $all = array_filter($this->used[$item->id] ?? [], fn (array $one): bool => $since === null || ($one['number'] > $since['number'] && $one['at'] >= $since['time']));
        if ($this->delays->isLookingAhead()) {
            // "Stripe processes meter events asynchronously, so aggregated usage [...] on upcoming invoices might not immediately reflect recently received" ones.
            $all = array_filter($all, fn (array $one): bool => $one['id'] === null || $one['received'] <= $this->delays->until());
        }
        usort($all, fn (array $one, array $other): int => $one['at'] <=> $other['at']);
        $before = array_column(array_filter($all, fn (array $one): bool => $one['at'] < $to), 'value');
        $values = array_column(array_filter($all, fn (array $one): bool => $one['at'] >= $from && $one['at'] < $to), 'value');

        return Rounding::nearest(match ($item->price->counts) {
            'count' => count($values),
            'last', 'last_during_period' => $values === [] ? 0 : $values[count($values) - 1],
            'last_ever' => $before === [] ? 0 : $before[count($before) - 1],
            'max' => $values === [] ? 0 : max($values),
            default => array_sum($values),
        });
    }

    /** @link https://docs.stripe.com/changelog/basil/2025-03-31/deprecate-legacy-usage-based-billing */
    public function hasRecords(): bool
    {
        return $this->events->version()->isBefore(ApiVersion::March2025);
    }

    /**
     * Where the usage of one period stops and that of the next one starts. A meter counts whole minutes.
     *
     * Checked with test clocks on 2026-12-28, on 2023-10-16, 2025-08-27.basil and 2025-09-30.clover.
     *
     * @link https://docs.stripe.com/api/billing/meter-event-summary/list
     */
    private static function edge(SubscriptionItem $item, int $at): int
    {
        return $item->price->meter === null ? $at - self::MARGIN_OF_RECORDS : intdiv($at, 60) * 60;
    }
}
