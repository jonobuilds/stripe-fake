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
     * An incomplete one takes what makes no invoice and no invoice item. An unpaid one "continues to generate invoices each billing period,
     * which remain in draft status", so an invoice for a change stays a draft too.
     *
     * @link https://docs.stripe.com/billing/subscriptions/overview#subscription-statuses
     *
     * @param  Subscription  $changed  A copy, with everything changed but its items.
     * @param  int  $oldEnd  When its period ended before that.
     */
    public function ensurePossible(Subscription $changed, int $oldEnd, PlanChange $change, Parameters $params, ApiVersion $version): void
    {
        $this->ensureSameUsageType($changed, $change);
        if ($changed->status === 'paused') {
            $this->ensureFitsPause($change, $params);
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
        $isBilled = $lines !== [] || ($change->proration === 'always_invoice' && $items !== []);
        if ($isBilled && in_array($change->payment, ['error_if_incomplete', 'pending_if_incomplete'], true)) {
            throw $params->unsupported("payment_behavior={$change->payment} for a subscription that is unpaid, whose invoices nobody pays at once,");
        }
    }

    /**
     * Its items can change, which costs nothing until it goes on. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/billing/subscriptions/trials/free-trials#resume-a-paused-subscription
     */
    private function ensureFitsPause(PlanChange $change, Parameters $params): void
    {
        foreach (['cancel_at_period_end', 'proration_behavior', 'trial_end'] as $name) {
            if ($params->has($name)) {
                throw StripeError::billingRule("A paused subscription does not take {$name}. Resume it first.");
            }
        }
        if ($change->restarts) {
            throw StripeError::billingRule('The billing_cycle_anchor of a paused subscription cannot be now. Resume it first.');
        }
    }

    /**
     * With the flexible billing mode, an item is billed by usage or it is not. A preview does not mind. Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/api/subscriptions/update#update_subscription-items-price
     */
    private function ensureSameUsageType(Subscription $subscription, PlanChange $change): void
    {
        foreach ($subscription->isClassic() ? [] : $change->items as $item) {
            $previous = $this->named($item->id, $subscription->items);
            if ($previous !== null && $previous->isMetered() !== $item->isMetered()) {
                throw StripeError::billingRule("The item {$item->id} cannot change between a price that is billed by usage and one that is not. Take it away and add another one.");
            }
        }
    }

    private function applyChange(Subscription $subscription, Subscription $before, PlanChange $change, Parameters $params, ApiVersion $version): bool
    {
        $isInTrial = $subscription->status === 'trialing';
        $isChanged = $this->changesPrice($subscription->items, $change->items);
        if ($subscription->goal !== null && ($isChanged || $change->trialEnd !== null)) { // Also for a trial. Checked in Stripe test mode on 2026-12-29.
            $this->billing->dropPendingUpdate($subscription, isInTime: true);
            $before->pendingUpdate = $before->goal = null;
        }
        if ($subscription->status === 'paused') {
            $subscription->items = $change->items;
            foreach (self::feesNow($subscription, $change) as $fee) {
                $this->discounts->replace([], $fee->discounts, $subscription->now());
                $this->billing->addItem($fee);
            }
            $this->events->changed('customer.subscription.updated', $before, $subscription);

            return false;
        }
        if ($isInTrial) {
            return $this->applyInTrial($subscription, $before, $change, $isChanged, $params, $version);
        }

        $moved = $this->moveEnd($subscription, $before->periodEnd, $change->proration !== 'none', $version);
        [$prorations, $lines] = $this->prorate($subscription, $change, $version);
        $prorations = [...$moved, ...$prorations];
        $fees = self::feesNow($subscription, $change);
        if ($this->isBilledNow($subscription, $change, $prorations, $lines)) {
            $lines = [...$this->withWaiting($subscription, [...$fees, ...$prorations], $change, startsPeriod: $lines !== []), ...$lines];

            return $this->bill($subscription, $before, $change, $lines, [...$fees, ...$prorations], $params, $version);
        }
        foreach ($subscription->isClassic() ? [...$prorations, ...$fees] : [...$fees, ...$prorations] as $item) { // The invoice shows the newest first.
            $this->discounts->replace([], $item->discounts, $subscription->now());
            $this->billing->addItem($item);
        }
        $this->events->changed('customer.subscription.updated', $before, $subscription);

        return false;
    }

    /**
     * Whether a change makes an invoice at once. The flexible billing mode does not make one for the fees of a phase alone. Checked in Stripe
     * test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/billing/subscriptions/prorations
     *
     * @param  list<InvoiceItem>  $prorations
     * @param  list<InvoiceLine>  $lines  For a full period or a trial.
     */
    public function isBilledNow(Subscription $subscription, PlanChange $change, array $prorations, array $lines): bool
    {
        return $lines !== [] || ($change->proration === 'always_invoice' && ($prorations !== [] || ($change->fees !== [] && $subscription->isClassic())));
    }

    /**
     * The fees of a phase that has just begun, for the period that the subscription is in. The classic billing mode gives them a whole
     * period during a trial. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/subscription_schedules/create#create_subscription_schedule-phases-add_invoice_items
     *
     * @return list<InvoiceItem>
     */
    public static function feesNow(Subscription $subscription, PlanChange $change): array
    {
        foreach ($change->fees as $fee) {
            $fee->subscription = $subscription;
            $fee->period = $subscription->isClassic() && $subscription->status === 'trialing'
                ? ['start' => $subscription->now(), 'end' => $change->items[0]->price->periodEnd($subscription->now())]
                : ['start' => $subscription->periodStart, 'end' => $subscription->periodEnd];
        }

        return $change->fees;
    }

    /**
     * What an invoice for a change bills besides a full period, with what waited for the next invoice. The classic billing mode takes that
     * along only when a period or a trial starts, and the flexible one unless the update waits for its payment.
     *
     * Checked in Stripe test mode on 2026-12-29, on 2023-10-16, 2025-08-27.basil and 2026-12-16.endive.
     *
     * @link https://docs.stripe.com/billing/subscriptions/billing-cycle#changing
     *
     * @param  list<InvoiceItem>  $new  Oldest first.
     * @return list<InvoiceLine>
     */
    public function withWaiting(Subscription $subscription, array $new, PlanChange $change, bool $startsPeriod): array
    {
        $isLeftOut = $subscription->isClassic() ? ! $startsPeriod : $change->payment === 'pending_if_incomplete';

        return $this->together($subscription, $new, $isLeftOut ? [] : $this->billing->waitingFor($subscription));
    }

    /**
     * The newest come first. Of those that were made at one moment, the classic billing mode begins with what waited already.
     *
     * @param  list<InvoiceItem>  $new  Oldest first, as the others.
     * @param  list<InvoiceItem>  $waiting
     * @return list<InvoiceLine>
     */
    public function together(Subscription $subscription, array $new, array $waiting): array
    {
        $isFirst = fn (InvoiceItem $item): bool => $subscription->isClassic() && $item->created >= $subscription->now();
        $first = array_values(array_filter($waiting, $isFirst));
        $rest = array_values(array_filter($waiting, fn (InvoiceItem $item): bool => ! $isFirst($item)));

        return [...self::newestFirst($first), ...self::newestFirst($new), ...self::newestFirst($rest)];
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
        // The change was read before the end of the period moved, which changes what was billed.
        $subscription->items = array_map(fn (SubscriptionItem $item): SubscriptionItem => $item->withDebits($this->named($item->id, $old)->debits ?? []), $change->items);

        $credits = [];
        foreach ($old as $item) {
            $new = $this->named($item->id, $change->items);
            if ($starts || $new === null || ! $new->costsTheSameAs($item)) {
                $credits[$item->id] = $this->credits($subscription, $item, $now, $period, $isOlder);
            }
            if ($new?->price !== $item->price && $item->isMetered() && ! $isOlder && $change->proration !== 'none') {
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
                $subscription->remember($proration->subscriptionItem->id, new Debit($proration->price, $proration->quantity, $product, $proration->period, $subscription->length(), $proration, discounts: $sums[$proration->subscriptionItem->id]), isMore: $change->restarts);
            }
        }

        return [$prorations, []];
    }

    /**
     * What is credited and billed when a subscription ends before its period. A credit that waits belongs to the customer from then on, and so
     * does everything else that waited. Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/api/subscriptions/cancel
     */
    public function end(Subscription $subscription, bool $isProrated, bool $isBilled, ApiVersion $version): void
    {
        $credits = $isProrated ? $this->creditsAtEnd($subscription) : [];
        foreach ($credits === [] || $isBilled ? [] : [...$credits, ...$this->billing->waitingFor($subscription)] as $item) {
            $item->isLast = true;
        }
        foreach ($credits as $credit) {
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

        return $credits;
    }

    /**
     * What is billed and given back when a subscription pauses now, oldest first. What is given back is not billed any more.
     *
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/billing/subscriptions/pause
     *
     * @return list<InvoiceItem>
     */
    public function creditsOfPause(Subscription $subscription, PauseTerms $terms): array
    {
        $from = match ($terms->unusedFrom) {
            'item_current_period_start' => $subscription->periodStart,
            'none' => null,
            default => $subscription->now(),
        };
        $items = [];
        foreach ($subscription->items as $item) {
            $items = [...$items, ...match (true) {
                $item->isMetered() => $terms->billsUsage ? [$this->catalogue->usageOfRemoved($subscription, $item)] : [],
                $from !== null => $this->credits($subscription, $item, $from, [$subscription->periodEnd, $subscription->length()], isOlder: false),
                default => [],
            }];
        }
        if ($from !== null) {
            $subscription->cutDebits($from);
        }

        return $items;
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
            // The flexible billing mode gives back a share of the rounded amounts that it billed. Checked in Stripe test mode on 2026-12-30.
            [$from, $to, $whole] = $isOlder ? [$now, $end, $length] : [max($now, $debit->period['start']), $debit->period['end'], $debit->span()];
            if ($price->total($quantity) === 0 || $to <= $from) {
                continue;
            }
            $product = $isOlder ? $this->catalogue->nameOf($price) : $debit->product;
            $credits[] = InvoiceItem::proration(
                $subscription, $item, $price, $quantity, $isOlder
                    ? -Periods::share(max(0, $price->total($quantity) - $debit->off()), $to - $from, $whole)
                    : -Periods::share(Periods::share($price->total($quantity), $debit->span(), $debit->length), $to - $from, $whole),
                'Unused time on '.Periods::described($quantity, $product, $from), $from, $to, $debit,
                $isOlder ? [] : Periods::shares(Periods::shares($debit->discounts, $debit->span(), $debit->length), $to - $from, $whole, -1),
            );
        }

        return $credits;
    }

    /**
     * What an item costs for the rest of the period. The classic billing mode leaves out what costs nothing, and both leave out
     * what is billed by usage. The flexible one also has nothing to bill when a new period starts at the moment at which the last one did.
     * Checked in Stripe test mode on 2026-12-29.
     *
     * @param  list<array{discount: Discount, amount: int}>  $off  What discounts take off it in a whole period.
     */
    private function debit(Subscription $subscription, SubscriptionItem $item, int $from, bool $isOlder, array $off): ?InvoiceItem
    {
        [$left, $length] = [$subscription->periodEnd - $from, $subscription->length()];
        $amount = Periods::share($item->costs(), $left, $length);
        // The flexible billing mode rounds the share of each discount, and the classic one takes them off the rounded amount. Checked in Stripe test mode on 2026-12-30.
        $whole = $amount;
        foreach ($isOlder && $item->costs() !== 0 ? $off : [] as $one) {
            $amount -= $one['amount'] === 0 ? 0 : $one['discount']->ofPart($amount, $one['amount'], $whole, $item->costs());
        }

        return $item->isMetered() || ($isOlder ? $item->costs() === 0 : $from === $subscription->periodEnd) ? null : InvoiceItem::proration(
            $subscription, $item, $item->price, $item->quantity, $amount,
            'Remaining time on '.Periods::described($item->quantity, $this->catalogue->nameOf($item->price), $from), $from, $subscription->periodEnd, null, $isOlder ? [] : Periods::shares($off, $left, $length),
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

            $lines = [...$this->withWaiting($subscription, [], $change, startsPeriod: true), ...$this->catalogue->invoiceLines($subscription)];

            return $this->bill($subscription, $before, $change, $lines, [], $params, $version, endsTrial: true);
        }
        $oldEnd = $before->periodEnd;
        if ($change->trialEnd !== null && $oldEnd <= $subscription->now()) { // The next phase of a schedule goes on with the trial. Checked in Stripe test mode on 2026-12-30.
            $subscription->prolongTrial($change->trialEnd);
            $fees = self::feesNow($subscription, $change);

            return $this->bill($subscription, $before, $change, [...$this->withWaiting($subscription, $fees, $change, startsPeriod: true), ...$this->catalogue->invoiceLines($subscription)], $fees, $params, $version);
        }
        if ($change->trialEnd !== null) {
            $subscription->moveTrialEnd($change->trialEnd);
        }
        // The flexible billing mode makes an invoice for the changed trial, also when it goes on because the subscription ends later.
        // Checked in Stripe test mode on 2026-12-29. A schedule that makes it shorter makes none. Checked in Stripe test mode on 2026-12-30.
        $isShorter = $change->isLater && $subscription->periodEnd < $oldEnd;
        if (! $subscription->isClassic() && ($isChanged || ($change->trialEnd !== null && ! $isShorter) || $subscription->periodEnd > $oldEnd)) {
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
        if ($invoice->automaticTax?->isLocated() === false) { // Checked in Stripe test mode on 2026-12-29.
            $invoice->letGo();
            $subscription->restore($before);

            throw StripeError::unknownTaxLocation();
        }
        if ($invoice->isSent() || $change->isLater || $subscription->status === 'unpaid') {
            if ($subscription->status !== 'unpaid') {
                $invoice->collectLater();
            }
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
            $card = $this->vault->payer($subscription->defaultPaymentMethod ?? $customer->defaultPaymentMethod);
            if ($card !== null && PaymentTypes::isDebit($card->type()) && $change->payment === 'pending_if_incomplete') {
                $undo();

                throw StripeError::billingRule("payment_behavior=pending_if_incomplete does not work with a payment method of type {$card->type()}."); // Checked in Stripe test mode on 2026-12-29.
            }
            $payment = $this->payments->forInvoice($invoice, $card, $change->isOffSession);
            if ($card === null && $change->payment !== 'default_incomplete') {
                // Stripe test mode keeps this payment, but not its invoice. Checked on 2026-12-28.
                $payment->invoice = null;
                $payment->cancel('failed_invoice');
                $this->events->payment($payment);
                $undo();

                throw $this->vault->card($subscription->defaultPaymentMethod ?? $customer->defaultPaymentMethod) === null ? StripeError::noCardToCharge() : StripeError::notConfirmedForBilling();
            }
            if ($card !== null && $change->payment !== 'default_incomplete') {
                $isLost = $this->payments->charge($payment, $change->isOffSession, null, $params, isByStripe: true);
                $this->events->payment($payment);
                if ($payment->status !== 'succeeded' && $change->payment === 'pending_if_incomplete') {
                    $this->wait($subscription, $before, $invoice, $change, $new, $params);

                    return $isLost;
                }
                if (! in_array($payment->status, ['processing', 'succeeded'], true) && $change->payment === 'error_if_incomplete') {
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
        } elseif ($status !== 'processing' || $change->payment !== 'error_if_incomplete') { // Checked in Stripe test mode on 2026-12-29.
            $subscription->status = 'past_due';
        }
        if ($status === 'processing') {
            $invoice->isCollecting = true;
            $invoice->await();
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
            $this->discounts->replace([], $item->discounts, $subscription->now());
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
     * Whether the prices are free. None of a price that costs something is not, and neither is one that is billed by usage: Stripe goes on with
     * the same period when there is something to pay again.
     *
     * Checked in Stripe test mode on 2026-12-29.
     *
     * @param  list<SubscriptionItem>  $items
     */
    private function areFree(array $items): bool
    {
        return array_filter($items, fn (SubscriptionItem $item): bool => $item->isMetered() || $item->price->total(max(1, $item->quantity)) > 0) === [];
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
