<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use LogicException;

/**
 * Pauses a subscription, and brings it back. One that was paused at the end of its trial has no time left that was paid for.
 *
 * Invoices and events come from test clocks in Stripe test mode, checked on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/subscriptions/trials/free-trials#resume-a-paused-subscription
 */
final readonly class Pauses
{
    /** How long the customer has to pay. */
    private const TIME_TO_PAY = 23 * 60 * 60;

    public function __construct(private Vault $vault, private Catalogue $catalogue, private Periods $periods, private Billing $billing, private PaymentIntents $payments, private SetupIntents $setups, private Events $events, private PlanChanges $changes, private Discounts $discounts) {}

    /**
     * It pauses now. What was used until then, and what is given back, waits for the next invoice or makes one.
     *
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/billing/subscriptions/pause
     *
     * @param  bool  $isLater  Whether a schedule does it. Its invoice stays a draft for an hour.
     * @param  Subscription|null  $before  The subscription as it was, when something else changed too.
     * @param  (Closure(): void)|null  $tell  What a schedule tells before the subscription does.
     */
    public function pause(Subscription $subscription, PauseTerms $terms, bool $isLater = false, ?Subscription $before = null, ?Closure $tell = null): void
    {
        $before ??= clone $subscription;
        $customer = $this->customer($subscription);
        $items = $this->changes->creditsOfPause($subscription, $terms);
        $invoice = $terms->isInvoiced && $items !== [] ? Invoice::ofChange($subscription, $customer, 'subscription_update', PlanChanges::newestFirst($items)) : null;
        if ($invoice !== null && ! $isLater) {
            $invoice->finalize($customer->nextInvoiceNumber());
            $this->billing->applyBalance($invoice);
        } else {
            $invoice?->collectLater();
        }
        foreach ($items as $item) {
            $this->billing->addItem($item);
        }
        if ($invoice !== null) {
            $this->billing->addInvoice($invoice);
            $subscription->latestInvoice = $invoice;
            if (! $isLater) {
                $this->payAtOnce($subscription, $customer, $invoice);
            }
            $this->events->record('invoice.created', $invoice);
            if (! $isLater) {
                $this->events->record('invoice.finalized', $invoice);
            }
        }
        $subscription->stop();
        if ($tell !== null) {
            $tell();
        }
        $this->events->changed('customer.subscription.updated', $before, $subscription);
        $this->events->record('customer.subscription.paused', $subscription);
    }

    /** What was used can cost more than what is given back. Without a card, or with one that is declined, that invoice stays open. */
    private function payAtOnce(Subscription $subscription, Customer $customer, Invoice $invoice): void
    {
        if ($invoice->amountDue() === 0) {
            $invoice->pay();

            return;
        }
        $card = $this->card($subscription, $customer);
        $payment = $this->payments->forInvoice($invoice, $card, isOffSession: true);
        if ($card !== null) {
            $this->payments->collect($payment, $card, null);
        }
        if ($payment->status === 'succeeded') {
            $invoice->pay();
        }
    }

    /**
     * A pause that the application asked for is over.
     *
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/billing/subscriptions/pause#resume
     *
     * @param  bool  $isOnPayment  Whether it only goes on once the payment has succeeded. Otherwise the application tries to collect it.
     * @param  Parameters|null  $params  Of the request. Null when a schedule does it.
     * @param  (Closure(string): void)|null  $tell  What a schedule tells before the subscription does, given whether it goes on: succeeded, pending or requires_action.
     * @param  Subscription|null  $before  The subscription as it was, when something else changed too.
     */
    public function goOn(Subscription $subscription, PlanChange $how, bool $isOnPayment, ?Parameters $params, ApiVersion $version, ?Closure $tell = null, ?Subscription $before = null): void
    {
        $before ??= clone $subscription; // A resume that waits already gives way without a word about it.
        if ($subscription->pendingUpdate !== null) {
            $this->billing->dropPendingUpdate($subscription, isInTime: true);
        }
        $now = $subscription->now();
        [$next, $items, $whole] = $this->ahead($subscription, $how, $version);
        $restarts = $how->restarts ? $now : null;
        if ($whole === [] && ($items === [] || $how->proration !== 'always_invoice')) {
            $this->renewSetup($subscription, $isOnPayment);
            $next->pendingSetup = $subscription->pendingSetup;
            foreach ($items as $item) {
                $this->billing->addItem($item);
            }
            $subscription->restore($next);
            $this->tellThatItGoesOn($subscription, $before, $tell);

            return;
        }

        $customer = $this->customer($subscription);
        $lines = [...PlanChanges::newestFirst([...$this->billing->waitingFor($subscription), ...$items]), ...$whole];
        $invoice = Invoice::ofChange($subscription, $customer, 'subscription_cycle', $lines, $restarts ?? $next->periodStart);
        $due = $invoice->amountDue();
        $card = $this->card($subscription, $customer);
        if ($due > 0 && $isOnPayment && $card === null) {
            $payment = $this->payments->forInvoice($invoice, null, isOffSession: $params === null);
            $payment->invoice = null; // The invoice goes, and the payment stays behind.
            $invoice->letGo();
            if ($params !== null) {
                $payment->cancel('void_invoice');
                $this->events->payment($payment);
            }

            throw StripeError::noCardToResume();
        }
        if ($due === 0) {
            $this->renewSetup($subscription, $isOnPayment);
        }
        $invoice->finalize($customer->nextInvoiceNumber());
        $payment = $due === 0 ? null : $this->payments->forInvoice($invoice, $card, isOffSession: $params === null);
        if ($payment !== null && $card !== null && $isOnPayment) {
            if ($params === null) {
                $this->payments->collect($payment, $card, null);
            } else {
                $this->payments->charge($payment, false, null, $params, isByStripe: true);
                $this->events->payment($payment);
            }
        }
        $this->billing->applyBalance($invoice);
        foreach ($items as $item) {
            $this->billing->addItem($item);
        }
        $this->billing->addInvoice($invoice);
        $this->discounts->use($invoice);
        if ($payment === null || $payment->status === 'succeeded') {
            $invoice->pay();
            $this->tellOfInvoice($invoice);
            if ($params !== null) {
                $this->events->record('invoice.paid', $invoice);
                $this->events->record('invoice.payment_succeeded', $invoice);
            }
            $next->pendingSetup = $subscription->pendingSetup;
            $subscription->restore($next);
            $subscription->latestInvoice = $invoice;
            $subscription->wasBilledWith($invoice);
            $this->tellThatItGoesOn($subscription, $before, $tell);

            return;
        }

        $subscription->latestInvoice = $invoice;
        $subscription->resumption = $next;
        $subscription->resumesOnAttempt = ! $isOnPayment;
        $subscription->pendingUpdate = ['anchor' => $restarts, 'expires' => $isOnPayment ? (int) strtotime('+1 year', $now) : $now + self::TIME_TO_PAY, 'trialEnd' => null, 'with' => []];
        $isDeclined = $isOnPayment && $payment->status === 'requires_payment_method';
        if ($isOnPayment) {
            $invoice->isCollecting = $invoice->isAttempted = true;
        }
        if ($isDeclined) {
            $invoice->fail();
        } elseif ($payment->status === 'processing') {
            $invoice->await();
        } elseif ($isOnPayment) {
            $this->events->record('invoice.payment_failed', $invoice);
            $this->events->record('invoice.payment_action_required', $invoice);
        }
        $this->tellOfInvoice($invoice);
        if ($tell !== null) {
            $tell($isOnPayment ? 'pending' : 'requires_action');
        }
        $this->events->changed('customer.subscription.updated', $before, $subscription);
        if ($isDeclined) {
            $this->billing->planNextAttempt($invoice);
            $this->events->record('invoice.payment_failed', $invoice);
        }
    }

    /**
     * How a paused subscription goes on now. Nothing changes. Time that was paid for and not given back is not billed again.
     *
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @return array{Subscription, list<InvoiceItem>, list<InvoiceLine>} The subscription as it is then, what is billed for a part of a period, oldest first, and what is billed for a whole one.
     */
    public function ahead(Subscription $subscription, PlanChange $how, ApiVersion $version): array
    {
        $now = $subscription->now();
        $next = clone $subscription;
        $next->items = array_map(fn (SubscriptionItem $item): SubscriptionItem => $item->isMetered() ? $this->catalogue->withUsageFromNow($subscription, $item) : $item, $next->items);
        $next->resume($how->restarts ? $now : null);
        $isProrated = $how->proration !== 'none';
        if ($how->restarts && ! $isProrated) {
            $next->unbilledUntil = $next->periodEnd;
        }
        $items = $whole = [];
        foreach (array_reverse($next->items) as $item) {
            $billed = $item->billedEnd();
            if ($item->isMetered()) {
                continue;
            }
            if ($how->restarts && $billed <= $now && ($isProrated || ($subscription->unbilledUntil ?? 0) <= $now)) {
                $whole[] = $item->id;
            } elseif ($isProrated && max($how->from ?? $now, $billed) < ($end = $next->periodOf($item)['end'])) {
                foreach ($this->periods->parts($next, [$item->id => [max($how->from ?? $now, $billed), $end]], $version, isMore: true) as $line) {
                    if ($line->item instanceof InvoiceItem) {
                        $line->item->subscription = $subscription;
                        $items[] = $line->item;
                    }
                }
            }
        }

        if ($whole !== []) {
            $next->unbilledUntil = null;
        }

        return [$next, $items, array_values(array_filter($whole === [] ? [] : $this->catalogue->invoiceLines($next), fn (InvoiceLine $line): bool => in_array($line->item->id, $whole, true)))];
    }

    /** Stripe asks for a card again when the application is to collect the payment. */
    private function renewSetup(Subscription $subscription, bool $isOnPayment): void
    {
        if ($isOnPayment) {
            return;
        }
        if ($subscription->pendingSetup !== null && ! in_array($subscription->pendingSetup->status, ['succeeded', 'canceled'], true)) {
            $this->setups->giveUp($subscription->pendingSetup, 'abandoned');
        }
        [$subscription->pendingSetup] = $this->setups->forSubscription($subscription, null, false, Parameters::ofPage(RecordedRequest::fromStripePhp('POST', "/v1/subscriptions/{$subscription->id}/resume", [], [], 0)));
    }

    private function tellOfInvoice(Invoice $invoice): void
    {
        $this->events->record('invoice.created', $invoice);
        $this->events->record('invoice.finalized', $invoice);
    }

    /** @param  (Closure(string): void)|null  $tell */
    private function tellThatItGoesOn(Subscription $subscription, Subscription $before, ?Closure $tell): void
    {
        if ($tell !== null) {
            $tell('succeeded');
        }
        $this->events->changed('customer.subscription.updated', $before, $subscription);
        $this->events->record('customer.subscription.resumed', $subscription);
    }

    private function card(Subscription $subscription, Customer $customer): ?PaymentMethod
    {
        return $this->vault->payer($subscription->defaultPaymentMethod ?? $customer->defaultPaymentMethod);
    }

    private function customer(Subscription $subscription): Customer
    {
        return $this->vault->customer($subscription->customer, $subscription->account) ?? throw new LogicException('A subscription has lost its customer.');
    }

    public function resume(Subscription $subscription, PlanChange $how, bool $isOnPayment, Parameters $params, ApiVersion $version): void
    {
        if ($subscription->status !== 'paused') {
            throw StripeError::billingRule("Only a paused subscription can be resumed. This one is {$subscription->status}.");
        }
        if ($subscription->isPausedOnRequest || $isOnPayment) {
            $this->goOn($subscription, $how, $isOnPayment, $params, $version);

            return;
        }
        $before = clone $subscription;
        $now = $subscription->now();
        $next = clone $subscription;
        $next->resume($how->restarts ? $now : null);
        if ($how->from !== null && ($how->from < $next->periodStart || $how->from > $next->periodEnd)) {
            throw StripeError::billingRule('The proration date is outside the period in which the subscription goes on.');
        }
        $lines = match (true) {
            $how->restarts => $this->catalogue->invoiceLines($next),
            $how->proration === 'none' => [],
            default => $this->periods->parts($next, Periods::times($next, $this->prorationDate($next, $how)), $version),
        };
        foreach ($next->isClassic() ? $lines : array_reverse($lines) as $line) { // Checked in Stripe test mode on 2026-12-30.
            if ($line->item instanceof InvoiceItem) {
                $line->item->subscription = $subscription;
                $this->billing->addItem($line->item);
            }
        }
        if ($lines !== [] && ($how->restarts || $how->proration === 'always_invoice')) {
            $this->bill($subscription, $before, $lines, $how->restarts ? $now : null, $version);

            return;
        }

        $subscription->restore($next);
        $setup = $subscription->pendingSetup;
        if ($setup !== null) {
            if (! in_array($setup->status, ['succeeded', 'canceled'], true)) {
                $this->setups->giveUp($setup, 'abandoned');
            }
            [$subscription->pendingSetup] = $this->setups->forSubscription($subscription, null, false, $params);
        }
        $this->events->changed('customer.subscription.updated', $before, $subscription);
        $this->events->record('customer.subscription.resumed', $subscription);
    }

    /**
     * From when the rest of the period is billed. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/subscriptions/resume#resume_subscription-proration_date
     */
    private function prorationDate(Subscription $next, PlanChange $how): int
    {
        return $how->from ?? max($next->now(), $next->periodStart);
    }

    /**
     * It goes on when the customer has paid this invoice.
     *
     * @link https://docs.stripe.com/billing/subscriptions/pending-updates
     *
     * @param  list<InvoiceLine>  $lines
     */
    private function bill(Subscription $subscription, Subscription $before, array $lines, ?int $anchor, ApiVersion $version): void
    {
        $customer = $this->customer($subscription);
        $invoice = Invoice::ofChange($subscription, $customer, 'subscription_cycle', $lines, $anchor ?? $subscription->periodEnd);
        $subscription->pendingUpdate = ['anchor' => $anchor, 'expires' => $subscription->now() + self::TIME_TO_PAY, 'trialEnd' => null, 'with' => []];
        $invoice->finalize($customer->nextInvoiceNumber());
        $subscription->latestInvoice = $invoice;
        $this->billing->addInvoice($invoice);
        $this->billing->applyBalance($invoice);
        $this->events->record('invoice.created', $invoice);
        $this->events->record('invoice.finalized', $invoice);
        if ($subscription->isClassic() && $subscription->pendingSetup !== null) {
            $this->setups->giveUp($subscription->pendingSetup, 'abandoned');
        }
        $this->events->changed('customer.subscription.updated', $before, $subscription);
        if ($invoice->amountDue() === 0) {
            $draft = clone $invoice;
            $invoice->pay();
            $this->billing->settled($invoice, $draft);

            return;
        }
        $this->payments->forInvoice($invoice, $this->card($subscription, $customer), isOffSession: false);
    }
}
