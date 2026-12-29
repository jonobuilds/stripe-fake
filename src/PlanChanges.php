<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use LogicException;

/**
 * Changes the items and periods of a subscription, and bills or credits the difference.
 *
 * Amounts, invoices and events come from test clocks in Stripe test mode, checked on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/subscriptions/prorations
 */
final readonly class PlanChanges
{
    /** "Pending updates expire after 23 hours." */
    private const TIME_TO_PAY = 23 * 3600;

    public function __construct(private Vault $vault, private Catalogue $catalogue, private Periods $periods, private Billing $billing, private PaymentIntents $payments, private Discounts $discounts, private Events $events) {}

    /**
     * @param  Subscription  $before  As it was before the request changed anything.
     * @return bool Whether the response is lost.
     */
    public function apply(Subscription $subscription, Subscription $before, PlanChange $change, Parameters $params, ApiVersion $version): bool
    {
        $isLost = $this->applyChange($subscription, $before, $change, $params, $version);
        $this->billing->tellSchedule($subscription);

        return $isLost;
    }

    /**
     * Refuses a change that a subscription without a payment cannot have, before anything happens.
     *
     * An incomplete one takes what makes no invoice and no invoice item. For an unpaid one "invoices continue to generate", so what a change
     * costs waits for the next one, but Stripe does not say what becomes of an invoice for the change itself.
     *
     * @link https://docs.stripe.com/billing/subscriptions/overview#subscription-statuses
     *
     * @param  Subscription  $changed  A copy, with everything changed but its items.
     * @param  int  $oldEnd  When its period ended before that.
     */
    public function ensurePossible(Subscription $changed, int $oldEnd, PlanChange $change, Parameters $params, ApiVersion $version): void
    {
        $isChanged = $this->changesPrice($changed->items, $change->items) || $change->restarts;
        if ($changed->status === 'paused' && $isChanged) {
            throw $params->unsupported('changing the items of a subscription that is paused');
        }
        if (! in_array($changed->status, ['incomplete', 'unpaid'], true)) {
            return;
        }
        $moved = $this->moveEnd($changed, $oldEnd, $change->proration !== 'none', $version);
        [$prorations, $lines] = $this->prorate($changed, $change, $version);
        $items = [...$moved, ...$prorations];
        if ($changed->status === 'incomplete' && ($items !== [] || $lines !== [])) {
            throw StripeError::firstPaymentIsOpen();
        }
        if ($lines !== [] || ($change->proration === 'always_invoice' && $items !== [])) {
            throw $params->unsupported('an invoice for a change of a subscription that is unpaid');
        }
    }

    private function applyChange(Subscription $subscription, Subscription $before, PlanChange $change, Parameters $params, ApiVersion $version): bool
    {
        $isInTrial = $subscription->status === 'trialing';
        $isChanged = $this->changesPrice($subscription->items, $change->items);
        if ($subscription->goal !== null && $isChanged) {
            $this->billing->dropPendingUpdate($subscription, isInTime: true);
            $before->pendingUpdate = $before->goal = null;
        }
        if ($isInTrial) {
            return $this->applyInTrial($subscription, $before, $change, $isChanged, $params, $version);
        }

        $moved = $this->moveEnd($subscription, $before->periodEnd, $change->proration !== 'none', $version);
        [$prorations, $lines] = $this->prorate($subscription, $change, $version);
        $prorations = [...$moved, ...$prorations];
        if ($lines !== [] || ($change->proration === 'always_invoice' && $prorations !== [])) {
            $older = $subscription->isClassic() && $change->trialEnd === null ? [] : $this->billing->waitingFor($subscription);
            $lines = [...self::newestFirst($prorations), ...self::newestFirst($older), ...$lines];

            return $this->bill($subscription, $before, $change, $lines, $prorations, $params, $version);
        }
        foreach ($prorations as $item) {
            $this->billing->addItem($item);
        }
        $this->events->changed('customer.subscription.updated', $before, $subscription);

        return false;
    }

    /**
     * The current period ends earlier because the subscription does, or later again.
     *
     * @link https://docs.stripe.com/billing/subscriptions/cancel#cancel-at-specific-date
     *
     * @return list<InvoiceItem>
     */
    public function moveEnd(Subscription $subscription, int $oldEnd, bool $isProrated, ApiVersion $version): array
    {
        $end = $subscription->periodEnd;
        if ($end === $oldEnd || $subscription->isTrialPeriod()) {
            return [];
        }
        $isOlder = $subscription->isClassic();
        if ($end > $oldEnd) {
            return $isProrated ? $this->itemsOf($this->periods->parts($subscription, $oldEnd, $end, $version, isMore: true)) : [];
        }
        $credits = [];
        foreach ($isProrated ? $subscription->items : [] as $item) {
            $credits = [...$credits, ...$this->credits($subscription, $item, $end, [$oldEnd, $subscription->length()], $isOlder)];
        }
        $subscription->cutDebits($end);

        return $credits;
    }

    /**
     * @param  list<InvoiceLine>  $lines
     * @return list<InvoiceItem>
     */
    private function itemsOf(array $lines): array
    {
        return array_values(array_filter(array_column($lines, 'item'), fn (InvoiceItem|SubscriptionItem $item): bool => $item instanceof InvoiceItem));
    }

    /**
     * Changes the subscription, and says what that costs. A trial takes the place of a period that was billed, which Stripe credits and
     * invoices at once in both billing modes. Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/billing/subscriptions/trials
     *
     * @return array{list<InvoiceItem>, list<InvoiceLine>} The prorations, oldest first, and the lines for a full period when one starts now.
     */
    public function prorate(Subscription $subscription, PlanChange $change, ApiVersion $version): array
    {
        $isOlder = $subscription->isClassic();
        $old = $subscription->items;
        $isChanged = $this->changesPrice($old, $change->items);
        $hasNewInterval = $old[0]->price->recurring !== $change->items[0]->price->recurring;
        $starts = ($isOlder && ($change->restarts || $hasNewInterval || ($this->areFree($old) && $this->costs($change->items) > 0)))
            || ($change->restarts && $isChanged) || $change->trialEnd !== null;
        $now = $change->from ?? $subscription->now();
        $period = [$subscription->periodEnd, $subscription->length()];
        $subscription->items = $change->items;

        $credits = [];
        foreach ($old as $item) {
            $new = $this->named($item->id, $change->items);
            if ($starts || $new === null || ! $new->costsTheSameAs($item)) {
                $credits[$item->id] = $this->credits($subscription, $item, $now, $period, $isOlder);
            }
            if ($new === null && $item->isMetered() && ! $isOlder && $change->proration !== 'none') {
                $credits[$item->id] = [$this->catalogue->usageOfRemoved($subscription, $item)];
            }
        }
        if ($change->trialEnd !== null) {
            $subscription->beginTrial($change->trialEnd);
        } elseif ($starts) {
            $subscription->restart($subscription->now());
        }
        if ($starts) {
            return [$change->proration === 'none' ? [] : array_merge(...array_values($credits)), $this->catalogue->invoiceLines($subscription)];
        }

        $debits = [];
        if ($change->restarts) {
            // The flexible billing mode only bills the time that the longer period adds.
            $subscription->restart($subscription->now());
            $sums = $this->periods->discountsOf($subscription);
            foreach ($change->items as $item) {
                $debits[$item->id] = $this->debit($subscription, $item, $period[0], $isOlder, $sums[$item->id]);
            }
        } elseif ($hasNewInterval) {
            $subscription->useNewInterval();
        }
        $sums = $this->periods->discountsOf($subscription);
        foreach ($change->restarts ? [] : $change->items as $item) {
            $previous = $this->named($item->id, $old);
            if ($previous === null || ! $previous->costsTheSameAs($item)) {
                $debits[$item->id] = $this->debit($subscription, $item, $now, $isOlder, $sums[$item->id]);
            }
        }
        if ($change->proration === 'none') {
            return [[], []];
        }
        $prorations = [];
        foreach (array_keys($debits + $credits) as $id) {
            $prorations = [...$prorations, $debits[$id] ?? null, ...$credits[$id] ?? []];
        }
        $prorations = array_values(array_filter($prorations));
        foreach ($prorations as $proration) {
            if ($proration->credits === null && $proration->subscriptionItem !== null && ! $proration->price->isMetered()) {
                $product = $this->catalogue->nameOf($proration->price);
                $subscription->remember($proration->subscriptionItem->id, new Debit($proration->price, $proration->quantity, $product, $proration->period, $subscription->length(), $proration, off: $sums[$proration->subscriptionItem->id]), isMore: $change->restarts);
            }
        }

        return [$prorations, []];
    }

    /**
     * What is credited and billed when a subscription ends before its period.
     *
     * @link https://docs.stripe.com/api/subscriptions/cancel
     */
    public function end(Subscription $subscription, bool $isProrated, bool $isBilled, ApiVersion $version): void
    {
        foreach ($isProrated ? $this->creditsAtEnd($subscription) : [] as $credit) {
            $this->billing->addItem($credit);
        }
        $waiting = $isBilled ? $this->billing->waitingFor($subscription) : [];
        $used = $isBilled ? $this->catalogue->lastUsage($subscription, $subscription->now()) : [];
        if ($waiting === [] && $used === []) {
            return;
        }
        $invoice = Invoice::ofChange($subscription, $this->customer($subscription), 'subscription_cycle', [...self::newestFirst($waiting), ...$used]);
        $invoice->collectLater();
        $subscription->latestInvoice = $invoice;
        $this->billing->addInvoice($invoice);
        $this->events->record('invoice.created', $invoice);
    }

    /** @return list<InvoiceItem> What is given back when a subscription ends now, oldest first. A trial cost nothing. */
    public function creditsAtEnd(Subscription $subscription): array
    {
        $credits = [];
        foreach ($subscription->isTrialPeriod() ? [] : $subscription->items as $item) {
            $credits = [...$credits, ...$this->credits($subscription, $item, $subscription->now(), [$subscription->periodEnd, $subscription->length()], isOlder: $subscription->isClassic())];
        }
        foreach ($credits as $credit) {
            $credit->isLast = true;
        }

        return $credits;
    }

    /**
     * What is left of an item that ends now. The flexible billing mode gives back what was billed, and the classic one what the item costs.
     *
     * @param  array{int, int}  $period  When it ends, and how long a whole one is.
     * @return list<InvoiceItem> Oldest first.
     */
    private function credits(Subscription $subscription, SubscriptionItem $item, int $now, array $period, bool $isOlder): array
    {
        [$end, $length] = $period;
        $credits = [];
        foreach ($isOlder ? array_slice($item->debits, -1) : array_reverse($item->debits) as $debit) {
            [$price, $quantity] = $isOlder ? [$item->price, $item->quantity] : [$debit->price, $debit->quantity];
            [$from, $to, $whole] = $isOlder ? [$now, $end, $length] : [max($now, $debit->period['start']), $debit->period['end'], $debit->length];
            if ($price->total($quantity) === 0 || $to <= $from) {
                continue;
            }
            $product = $isOlder ? $this->catalogue->nameOf($price) : $debit->product;
            $credits[] = InvoiceItem::proration(
                $subscription, $item, $price, $quantity, $isOlder
                    ? -Periods::share(max(0, $price->total($quantity) - $debit->off), $to - $from, $whole)
                    : Periods::share(min($debit->off, $price->total($quantity)), $to - $from, $whole) - Periods::share($price->total($quantity), $to - $from, $whole),
                'Unused time on '.Periods::described($quantity, $product, $from), $from, $to, $debit,
            );
        }

        return $credits;
    }

    /**
     * What an item costs for the rest of the period. The classic billing mode leaves out what costs nothing, and both leave out
     * what is billed by usage. The flexible one also has nothing to bill when a new period starts at the moment at which the last one did.
     * Checked in Stripe test mode on 2026-12-29.
     *
     * @param  int  $off  What discounts take off it in a whole period.
     */
    private function debit(Subscription $subscription, SubscriptionItem $item, int $from, bool $isOlder, int $off): ?InvoiceItem
    {
        $amount = Periods::share($item->costs() - $off, $subscription->periodEnd - $from, $subscription->length());

        return $item->isMetered() || ($isOlder ? $item->costs() === 0 : $from === $subscription->periodEnd) ? null : InvoiceItem::proration(
            $subscription, $item, $item->price, $item->quantity, $amount,
            'Remaining time on '.Periods::described($item->quantity, $this->catalogue->nameOf($item->price), $from), $from, $subscription->periodEnd, null,
        );
    }

    /**
     * A trial costs nothing until it ends.
     *
     * @link https://docs.stripe.com/billing/subscriptions/trials
     */
    private function applyInTrial(Subscription $subscription, Subscription $before, PlanChange $change, bool $isChanged, Parameters $params, ApiVersion $version): bool
    {
        $subscription->items = $change->items;
        if ($change->endsTrial) {
            $subscription->restart($subscription->now());

            return $this->bill($subscription, $before, $change, $this->catalogue->invoiceLines($subscription), [], $params, $version, endsTrial: true);
        }
        $oldEnd = $subscription->periodEnd;
        if ($change->trialEnd !== null) {
            $subscription->moveTrialEnd($change->trialEnd);
        }
        // The flexible billing mode makes an invoice for the changed trial. Checked in Stripe test mode on 2026-12-28.
        if (! $subscription->isClassic() && ($isChanged || $change->trialEnd !== null)) {
            $start = $isChanged ? $subscription->now() : min($oldEnd, $subscription->periodEnd);

            return $this->bill($subscription, $before, $change, $this->catalogue->invoiceLines($subscription, ['start' => $start, 'end' => $subscription->periodEnd]), [], $params, $version);
        }
        $this->events->changed('customer.subscription.updated', $before, $subscription);

        return false;
    }

    /**
     * Makes an invoice for the change and collects the money at once.
     *
     * @link https://docs.stripe.com/api/subscriptions/update#update_subscription-payment_behavior
     *
     * @param  list<InvoiceLine>  $lines
     * @param  list<InvoiceItem>  $new
     */
    private function bill(Subscription $subscription, Subscription $before, PlanChange $change, array $lines, array $new, Parameters $params, ApiVersion $version, bool $endsTrial = false): bool
    {
        $customer = $this->customer($subscription);
        $invoice = Invoice::ofChange($subscription, $customer, 'subscription_update', $lines);
        if ($invoice->isSent() || $change->isLater) {
            $invoice->collectLater();
            $this->settle($subscription, $before, $invoice, $change, $new, $endsTrial);

            return false;
        }
        if (ChargeLimits::isTooLarge($invoice->amountDue())) {
            $isFlexible = ! $subscription->isClassic();
            $subscription->restore($before);
            ChargeLimits::ensureInvoice($invoice->amountDue(), $invoice->currency, $isFlexible);
        }
        $invoice->finalize($customer->nextInvoiceNumber());
        $undo = function () use ($subscription, $before, $invoice, $customer): void {
            $invoice->letGo();
            $customer->invoices--;
            $subscription->restore($before);
        };
        $isLost = false;
        $payment = null;
        if ($invoice->amountDue() === 0) {
            $invoice->pay();
        } else {
            $card = $this->vault->card($subscription->defaultPaymentMethod ?? $customer->defaultPaymentMethod);
            $payment = $this->payments->forInvoice($invoice, $card, $change->isOffSession);
            if ($card === null && $change->payment !== 'default_incomplete') {
                // Stripe test mode keeps this payment, but not its invoice. Checked on 2026-12-28.
                $payment->invoice = null;
                $payment->cancel('failed_invoice');
                $this->events->payment($payment);
                $undo();

                throw StripeError::noCardToCharge();
            }
            if ($card !== null && $change->payment !== 'default_incomplete') {
                $isLost = $this->payments->charge($payment, $change->isOffSession, null, $params, isByStripe: true);
                $this->events->payment($payment);
                if ($payment->status !== 'succeeded' && $change->payment === 'pending_if_incomplete') {
                    $this->wait($subscription, $before, $invoice, $change, $new, $params);

                    return $isLost;
                }
                if ($payment->status !== 'succeeded' && $change->payment === 'error_if_incomplete') {
                    $error = StripeError::firstPaymentFailed($payment, $card, $version);
                    $payment->invoice = null;
                    $payment->cancel('failed_invoice');
                    $this->events->payment($payment);
                    $undo();

                    throw $error;
                }
            }
        }
        $this->settle($subscription, $before, $invoice, $change, $new, $endsTrial);

        return $isLost;
    }

    /**
     * The subscription stays as it was until the customer has paid, for 23 hours.
     *
     * Checked in Stripe test mode on 2026-12-28.
     *
     * @link https://docs.stripe.com/billing/subscriptions/pending-updates
     *
     * @param  list<InvoiceItem>  $new
     */
    private function wait(Subscription $subscription, Subscription $before, Invoice $invoice, PlanChange $change, array $new, Parameters $params): void
    {
        $names = ['cancel_at_period_end', 'discounts', 'metadata', ...($change->endsTrial || $change->trialEnd !== null ? ['trial_end'] : [])];
        foreach ($names as $name) {
            if ($params->has($name)) {
                throw $params->unsupported("{$name} in an update that waits for its payment");
            }
        }
        $goal = clone $subscription;
        $goal->goal = $goal->pendingUpdate = null;
        $now = $subscription->now();
        $subscription->restore($before);
        $subscription->goal = $goal;
        $subscription->pendingUpdate = ['anchor' => $change->restarts ? $goal->periodStart : null, 'expires' => min($now + self::TIME_TO_PAY, $subscription->periodEnd), 'trialEnd' => $params->has('trial_end') ? $now : null];
        $subscription->latestInvoice = $invoice;
        $this->discounts->use($invoice);
        $needsCustomer = $invoice->payment?->status === 'requires_action';
        $invoice->isCollecting = $invoice->isAttempted = true;
        if ($needsCustomer) {
            $this->events->record('invoice.payment_failed', $invoice);
            $this->events->record('invoice.payment_action_required', $invoice);
        } else {
            $invoice->fail();
        }
        $this->billing->applyBalance($invoice);
        foreach ($new as $item) {
            $this->billing->addItem($item);
        }
        $this->billing->addInvoice($invoice);
        $this->events->record('invoice.created', $invoice);
        $this->events->record('invoice.finalized', $invoice);
        $this->events->changed('customer.subscription.updated', $before, $subscription);
        if (! $needsCustomer) {
            $this->billing->planNextAttempt($invoice);
            $this->events->record('invoice.payment_failed', $invoice);
        }
    }

    /**
     * What follows from how the payment ended, with its events in the order of Stripe test mode.
     *
     * @param  list<InvoiceItem>  $new
     */
    private function settle(Subscription $subscription, Subscription $before, Invoice $invoice, PlanChange $change, array $new, bool $endsTrial): void
    {
        $subscription->latestInvoice = $invoice;
        $subscription->wasBilledWith($invoice);
        $this->discounts->use($invoice);
        $status = $invoice->payment?->status;
        $needsCustomer = $change->payment !== 'default_incomplete' && $status === 'requires_action';
        $isDeclined = $change->payment !== 'default_incomplete' && $status === 'requires_payment_method';
        if ($status === 'succeeded') {
            $invoice->pay();
        }
        if ($invoice->status === 'paid' || $invoice->isDraft()) {
            $subscription->status = $subscription->status === 'past_due' && ! $invoice->isDraft() ? 'active' : $subscription->status;
        } else {
            $subscription->status = 'past_due';
        }
        if ($needsCustomer) {
            $invoice->isCollecting = $invoice->isAttempted = true;
            $this->events->record('invoice.payment_failed', $invoice);
            $this->events->record('invoice.payment_action_required', $invoice);
            $this->events->changed('customer.subscription.updated', $before, $subscription);
            $this->billing->markDelinquent($invoice, true);
        } elseif ($isDeclined) {
            $invoice->isCollecting = true;
            $invoice->fail();
        }

        $this->billing->applyBalance($invoice);
        foreach ($new as $item) {
            $this->billing->addItem($item);
        }
        if ($endsTrial) {
            $this->events->record('customer.subscription.trial_will_end', $subscription);
        }
        $this->billing->addInvoice($invoice);
        $this->events->record('invoice.created', $invoice);
        if (! $invoice->isDraft()) {
            $this->events->record('invoice.finalized', $invoice);
        }
        if ($invoice->status === 'paid') {
            $this->events->record('invoice.paid', $invoice);
            $this->events->record('invoice.payment_succeeded', $invoice);
        }
        $this->events->changed('customer.subscription.updated', $before, $subscription);
        if ($isDeclined) {
            $this->billing->planNextAttempt($invoice);
            $this->events->record('invoice.payment_failed', $invoice);
        }
    }

    /**
     * @param  list<InvoiceItem>  $items
     * @param  bool  $areCreditsFirst  Of those that were made at the same moment.
     * @return list<InvoiceLine>
     */
    public static function newestFirst(array $items, bool $areCreditsFirst = false): array
    {
        if ($areCreditsFirst) {
            usort($items, fn (InvoiceItem $one, InvoiceItem $other): int => [$one->created, $one->amount < 0] <=> [$other->created, $other->amount < 0]);
        }

        return array_map(InvoiceLine::ofItem(...), array_reverse($items));
    }

    private function customer(Subscription $subscription): Customer
    {
        return $this->vault->customer($subscription->customer, $subscription->account) ?? throw new LogicException('A subscription has lost its customer.');
    }

    /**
     * Whether the prices are free. None of a price that costs something is not: Stripe goes on with the same period when there is one again.
     *
     * Checked in Stripe test mode on 2026-12-29.
     *
     * @param  list<SubscriptionItem>  $items
     */
    private function areFree(array $items): bool
    {
        return array_filter($items, fn (SubscriptionItem $item): bool => $item->price->total(max(1, $item->quantity)) > 0) === [];
    }

    /** @param  list<SubscriptionItem>  $items */
    private function costs(array $items): int
    {
        return array_sum(array_map(fn (SubscriptionItem $item): int => $item->costs(), $items));
    }

    /** @param  list<SubscriptionItem>  $items */
    private function named(string $id, array $items): ?SubscriptionItem
    {
        foreach ($items as $item) {
            if ($item->id === $id) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @param  list<SubscriptionItem>  $old
     * @param  list<SubscriptionItem>  $new
     */
    private function changesPrice(array $old, array $new): bool
    {
        foreach ($new as $item) {
            $previous = $this->named($item->id, $old);
            if ($previous === null || ! $previous->costsTheSameAs($item)) {
                return true;
            }
        }

        return count($old) !== count($new);
    }
}
