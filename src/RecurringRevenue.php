<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What each change of a subscription did to the monthly recurring revenue, for Sigma.
 *
 * Checked in Stripe test mode on 2026-12-30: how a price counts for a month, that a new price ends the item and starts it again, that a new quantity
 * changes it, and which events a trial has.
 *
 * @internal
 *
 * @link https://docs.stripe.com/stripe-data/query-billing-data#subscription-item-change-events
 * @link https://docs.stripe.com/billing/subscriptions/analytics#monthly-recurring-revenue-mrr
 */
final class RecurringRevenue
{
    /** How many months each interval has: a year has 365.25 days. */
    private const MONTHS = ['day' => 12 / 365.25, 'week' => 84 / 365.25, 'month' => 1, 'year' => 12];

    /** @var list<array<string, int|string|null>> */
    private array $changes = [];

    /** @var array<string, array<string, array{price: string, product: string, revenue: int, quantity: int, isTrial: bool}>> The items by subscription. */
    private array $items = [];

    /** @var array<string, array{revenue: int, hasPaid: bool}> By customer. */
    private array $customers = [];

    public function follow(Subscription $subscription): void
    {
        $before = $this->items[$subscription->id] ?? [];
        $after = $this->items[$subscription->id] = self::counted($subscription);
        $found = [];
        foreach ($before + $after as $id => $_) {
            foreach (self::between($before[$id] ?? null, $after[$id] ?? null) as [$type, $of, $revenue, $quantity]) {
                $found[] = ['event_type' => $type, 'mrr_change' => $revenue, 'quantity_change' => $quantity, 'price_id' => $of['price'], 'product_id' => $of['product'], 'subscription_item_id' => $id];
            }
        }
        if ($found === []) {
            return;
        }
        $what = $this->ofCustomer($subscription->customer, array_sum(array_column($found, 'mrr_change')));
        $now = $subscription->clock === null ? $subscription->now() : Clock::now();
        foreach ($found as $change) {
            $this->changes[] = $change + [
                'account' => $subscription->account, 'currency' => $subscription->currency, 'customer_change_event_type' => $what, 'customer_id' => $subscription->customer, 'event_timestamp' => $now, 'local_event_timestamp' => $now,
                'subscription_id' => $subscription->id,
            ];
        }
    }

    /** @return array<string, Record> */
    public function all(?string $account): array
    {
        $all = [];
        foreach ($this->changes as $number => $change) {
            if ($change['account'] === $account) {
                $all["change_{$number}"] = new Record('subscription_item_change', "change_{$number}", $account, $change);
            }
        }

        return $all;
    }

    /** @return array<string, array{price: string, product: string, revenue: int, quantity: int, isTrial: bool}> By item, for a subscription that somebody pays or tries. */
    private static function counted(Subscription $subscription): array
    {
        $items = [];
        // "When a subscriber's subscription is canceled or marked as `unpaid`, then the subscription is considered churn."
        foreach (in_array($subscription->status, ['active', 'past_due', 'trialing'], true) ? $subscription->items : [] as $item) {
            $isMetered = $item->isMetered();
            $items[$item->id] = [
                'price' => $item->price->id, 'product' => $item->price->product, 'revenue' => $isMetered ? 0 : self::revenue($subscription, $item), 'quantity' => $isMetered ? 1 : $item->quantity,
                'isTrial' => $subscription->status === 'trialing',
            ];
        }

        return $items;
    }

    /** What an item brings in a month, after "permanent recurring discounts". */
    private static function revenue(Subscription $subscription, SubscriptionItem $item): int
    {
        $left = (float) $item->costs();
        foreach ([[$item->discounts, [$item]], [$subscription->discounts, $subscription->items]] as [$discounts, $of]) {
            foreach ($discounts as $discount) {
                if ($discount->coupon->text('duration') !== 'forever' || ! $discount->appliesTo($item->price->product)) {
                    continue;
                }
                $percent = $discount->coupon->values['percent_off'] ?? null;
                $whole = array_sum(array_map(fn (SubscriptionItem $one): int => $one->isMetered() || ! $discount->appliesTo($one->price->product) ? 0 : $one->costs(), $of));
                $left -= is_numeric($percent) ? $left * $percent / 100 : ($whole === 0 ? 0 : (Discount::amountOff($discount->coupon, $subscription->currency) ?? 0) * $item->costs() / $whole);
            }
        }
        $recurring = $item->price->recurring;

        return (int) floor(round(max(0.0, $left) / (self::MONTHS[$recurring['interval'] ?? 'month'] ?? 1) / ($recurring['interval_count'] ?? 1), 6));
    }

    /**
     * @param  array{price: string, product: string, revenue: int, quantity: int, isTrial: bool}|null  $before
     * @param  array{price: string, product: string, revenue: int, quantity: int, isTrial: bool}|null  $after
     * @return list<array{string, array{price: string, product: string, revenue: int, quantity: int, isTrial: bool}, int, int}>
     */
    private static function between(?array $before, ?array $after): array
    {
        $changes = [];
        $wasTrial = $before['isTrial'] ?? false;
        $isTrial = $after['isTrial'] ?? false;
        if ($before !== null && $wasTrial && ! $isTrial) {
            $changes[] = ['TRIAL_END', $before, 0, 0];
            if ($after !== null) {
                $changes[] = ['CONVERT_TRIAL', $after, 0, 0];
            }
        }
        $isSame = $before !== null && $after !== null && ! $wasTrial && ! $isTrial && $before['price'] === $after['price'];
        if ($isSame) {
            [$revenue, $quantity] = [$after['revenue'] - $before['revenue'], $after['quantity'] - $before['quantity']];

            return $revenue === 0 && $quantity === 0 ? [] : [[match (true) {
                $revenue > 0 => 'ACTIVE_UPGRADE',
                $revenue < 0 => 'ACTIVE_DOWNGRADE',
                default => $quantity > 0 ? 'ACTIVE_QUANTITY_INCREASE' : 'ACTIVE_QUANTITY_DECREASE',
            }, $after, $revenue, $quantity]];
        }
        if ($before !== null && ! $wasTrial) {
            $changes[] = ['ACTIVE_END', $before, -$before['revenue'], -$before['quantity']];
        }
        if ($after !== null && ! $isTrial) {
            $changes[] = ['ACTIVE_START', $after, $after['revenue'], $after['quantity']];
        } elseif ($after !== null && ! $wasTrial) {
            $changes[] = ['TRIAL_START', $after, 0, 0];
        }

        return $changes;
    }

    private function ofCustomer(string $customer, int $change): string
    {
        ['revenue' => $before, 'hasPaid' => $hasPaid] = $this->customers[$customer] ?? ['revenue' => 0, 'hasPaid' => false];
        $after = $before + $change;
        $this->customers[$customer] = ['revenue' => $after, 'hasPaid' => $hasPaid || $after > 0];

        return match (true) {
            $change === 0 => 'NONE',
            $before === 0 => $hasPaid ? 'REACTIVATE' : 'ACTIVE_START',
            $after === 0 => 'ACTIVE_END',
            default => $change > 0 ? 'ACTIVE_UPGRADE' : 'ACTIVE_DOWNGRADE',
        };
    }
}
