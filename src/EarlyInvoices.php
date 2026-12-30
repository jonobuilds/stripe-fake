<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use LogicException;

/**
 * The invoices that Stripe makes for a subscription before its period is over: every few days for what waits, or once enough was used.
 *
 * Checked with test clocks in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/subscriptions/object#subscription_object-pending_invoice_item_interval
 * @link https://docs.stripe.com/billing/subscriptions/usage-based/thresholds
 */
final readonly class EarlyInvoices
{
    public function __construct(private Vault $vault, private Catalogue $catalogue, private Billing $billing, private PlanChanges $changes, private Discounts $discounts, private Events $events) {}

    /** When the next one is due. Null without one. */
    public function next(Subscription $subscription): ?int
    {
        if (! in_array($subscription->status, ['active', 'past_due', 'trialing'], true)) {
            return null;
        }
        $times = array_filter([$subscription->nextItemInvoice(), $this->isReached($subscription) ? $subscription->now() : null], is_int(...));

        return $times === [] ? null : min($times);
    }

    /** Makes the one that is due at that time. */
    public function bill(Subscription $subscription, int $time): void
    {
        $subscription->moveTo($time);
        if ($subscription->nextItemInvoice() !== null && $subscription->nextItemInvoice() <= $time) {
            $this->billWaiting($subscription);
        } else {
            $this->billUsage($subscription);
        }
    }

    private function billWaiting(Subscription $subscription): void
    {
        $before = clone $subscription;
        $from = $subscription->passItemInvoice();
        $waiting = $this->billing->waitingFor($subscription);
        $lines = PlanChanges::newestFirst($waiting);
        if ($lines !== []) {
            $this->add($subscription, 'automatic_pending_invoice_item_invoice', $lines, $from);
        }
        $this->events->changed('customer.subscription.updated', $before, $subscription);
    }

    /** With the setting for it, a new period begins too. That bills the other items for the time by which it is longer. */
    private function billUsage(Subscription $subscription): void
    {
        $before = clone $subscription;
        $reasons = $this->reasons($subscription);
        $start = $subscription->periodStart;
        $least = $subscription->billingThresholds['amount_gte'] ?? null;
        $isOver = $least !== null && $this->used($subscription) >= $least;
        if ($subscription->billingThresholds['reset_billing_cycle_anchor'] ?? false) {
            $change = new PlanChange($subscription->items, 'always_invoice', restarts: true);
            [$items, $lines] = $this->changes->prorate($subscription, $subscription->ends(), $change, $this->events->version());
            $lines = [...PlanChanges::newestFirst($items), ...$lines];
            $start = $subscription->periodStart;
        } else {
            $lines = $this->catalogue->lastUsage($subscription, $subscription->now());
            $subscription->usageIsBilled();
        }
        $subscription->items = array_map(fn (SubscriptionItem $item): SubscriptionItem => $item->price->meter === null ? $item : $this->catalogue->withUsageFromNow($subscription, $item), $subscription->items); // What was used in this second is billed already.
        $invoice = $this->add($subscription, 'subscription_threshold', $lines, $start);
        $invoice->thresholdReason = [
            'amount_gte' => $isOver ? $least : null,
            'item_reasons' => array_map(fn (SubscriptionItem $item): array => [
                'line_item_ids' => array_column(array_filter($lines, fn (InvoiceLine $line): bool => $line->item->id === $item->id), 'id'),
                'usage_gte' => $item->usageThreshold,
            ], $reasons),
        ];
        $this->events->changed('customer.subscription.updated', $before, $subscription);
    }

    /** @param  list<InvoiceLine>  $lines */
    private function add(Subscription $subscription, string $reason, array $lines, int $start): Invoice
    {
        $customer = $this->vault->customer($subscription->customer, $subscription->account) ?? throw new LogicException('A subscription has lost its customer.');
        $invoice = Invoice::ofChange($subscription, $customer, $reason, $lines, $start);
        if (($subscription->pausedCollection['behavior'] ?? null) !== 'keep_as_draft') {
            $invoice->collectLater();
        }
        $subscription->latestInvoice = $invoice;
        $this->billing->addInvoice($invoice);
        foreach ($lines as $line) {
            if ($line->item instanceof InvoiceItem && $this->billing->item($line->item->id, $subscription->account) === null) {
                $this->billing->addItem($line->item);
            }
        }
        $this->events->record('invoice.created', $invoice);
        $this->discounts->use($invoice);

        return $invoice;
    }

    private function isReached(Subscription $subscription): bool
    {
        $least = $subscription->billingThresholds['amount_gte'] ?? null;
        if ($subscription->status === 'trialing') { // What is used in a trial costs nothing.
            return false;
        }

        return $this->reasons($subscription) !== [] || ($least !== null && $this->used($subscription) >= $least);
    }

    /** @return list<SubscriptionItem> Those of which enough was used. */
    private function reasons(Subscription $subscription): array
    {
        return array_values(array_filter($subscription->items, fn (SubscriptionItem $item): bool => $item->usageThreshold !== null
            && $item->isMetered()
            && $this->catalogue->usedSoFar($subscription, $item) >= $item->usageThreshold));
    }

    /** What the usage of the current period costs until now. Other prices are billed already, so they do not count. */
    private function used(Subscription $subscription): int
    {
        return array_sum(array_map(fn (InvoiceLine $line): int => $line->amount(), $this->catalogue->lastUsage($subscription, $subscription->now())));
    }
}
