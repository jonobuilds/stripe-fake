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
    /** The older API version leaves five minutes at the end of a period to the next one, and newer versions a second. */
    private const OLDER_MARGIN = 300;

    /** @var array<string, list<array{at: int, value: float, id: string|null}>> By the ID of the subscription item. */
    private array $used = [];

    public function __construct(private readonly Events $events, private readonly Credits $credits) {}

    public function add(SubscriptionItem $item, float $value, int $at, ?string $id = null): void
    {
        $this->used[$item->id][] = ['at' => $at, 'value' => $value, 'id' => $id];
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

    /** The line for what was used, before the current period of a subscription. Null when there was no period yet. */
    public function line(Subscription $subscription, SubscriptionItem $item, string $product): ?InvoiceLine
    {
        if ($this->isOlder() && ! $subscription->hasBegun) {
            return $this->describe($subscription, $item, $product, $subscription->periodStart, $subscription->periodEnd - self::OLDER_MARGIN, 0);
        }

        return $subscription->hasBegun ? $this->until($subscription, $item, $product, $subscription->previousStart(), $subscription->periodStart) : null;
    }

    /** The line for the current period of a subscription that ends now. */
    public function lastLine(Subscription $subscription, SubscriptionItem $item, string $product): InvoiceLine
    {
        return $this->until($subscription, $item, $product, $subscription->periodStart, $subscription->now(), isEnd: true);
    }

    private function until(Subscription $subscription, SubscriptionItem $item, string $product, int $from, int $to, bool $isEnd = false): InvoiceLine
    {
        $margin = $this->isOlder() ? self::OLDER_MARGIN : 1;
        // The first period of all has no margin before it in the older version.
        $start = $this->isOlder() && $from <= $subscription->startDate ? $from : $from - $margin;
        $end = $isEnd ? $to : $to - $margin;
        $isFree = $subscription->trialEnd !== null && $to <= $subscription->trialEnd;
        if (! $isFree && $this->total($item, $start, $end) > 0 && $this->credits->has($subscription->customer, $subscription->account)) {
            throw new StripeFakeException("Stripe would take the billing credits of {$subscription->customer} off this invoice, which the fake does not do yet. Test metered use and credits apart.");
        }

        return $this->describe($subscription, $item, $product, $start, $end, $isFree ? 0 : $this->total($item, $start, $isEnd ? $end + 1 : $end));
    }

    private function describe(Subscription $subscription, SubscriptionItem $item, string $product, int $start, int $end, int $quantity): InvoiceLine
    {
        return InvoiceLine::ofPeriod($subscription, $item->used($quantity), $product, ['start' => $start, 'end' => $end]);
    }

    /** What counts between two moments, the first one with it. */
    public function total(SubscriptionItem $item, int $from, int $to): int
    {
        $all = $this->used[$item->id] ?? [];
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

    public function isOlder(): bool
    {
        return $this->events->version() === ApiVersion::August2023;
    }
}
