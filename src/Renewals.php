<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use LogicException;

/**
 * What Stripe does by itself when a period of a subscription is over.
 *
 * What follows from each step, and which events are sent, comes from test clocks in Stripe test mode, checked on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/subscriptions/overview
 */
final class Renewals
{
    /** The subscription whose card is declined for now, whatever the card is. */
    public ?string $declining = null;

    public function __construct(
        private readonly Vault $vault,
        private readonly Periods $periods,
        private readonly Billing $billing,
        private readonly PaymentIntents $payments,
        private readonly SetupIntents $setups,
        private readonly Events $events,
        private readonly Discounts $discounts,
        private readonly Catalogue $catalogue,
        public readonly EarlyInvoices $early,
        public readonly Waiting $waiting = new Waiting,
    ) {}

    /** The card that Stripe charges: that of the subscription, or else the default card of the customer. */
    public function card(Subscription $subscription): ?PaymentMethod
    {
        return $this->vault->payer(Payer::of($this->customer($subscription), $subscription)->id);
    }

    /** What the customer has to pay for the next period. */
    public function amount(Subscription $subscription): int
    {
        return $this->upcoming($subscription)->amountDue();
    }

    /** The invoice for the next period, as it would be now. */
    private function upcoming(Subscription $subscription): Invoice
    {
        $preview = $subscription->schedule === null ? null : $this->billing->lookAhead($subscription); // It can begin with a new phase.
        if ($preview !== null) {
            return $preview;
        }
        $next = clone $subscription;
        $next->startNextUnbilledPeriod();

        return Invoice::preview($next, $this->customer($subscription), 'upcoming', $this->lines($next), ['start' => $subscription->periodStart, 'end' => $subscription->periodEnd], isLater: true);
    }

    /**
     * Tells that a renewal comes. The invoice in this event has no ID, because it does not exist yet.
     *
     * @link https://docs.stripe.com/billing/subscriptions/webhooks
     *
     * @return WebhookEvent invoice.upcoming
     */
    public function announce(Subscription $subscription): WebhookEvent
    {
        return $this->events->record('invoice.upcoming', $this->upcoming($subscription));
    }

    /** @return list<InvoiceLine> The current period, and what waited for this invoice. */
    public function lines(Subscription $subscription): array
    {
        return Periods::withPartsFirst(PlanChanges::newestFirst($this->billing->waitingFor($subscription), $subscription->isClassic()), $this->periods->lines($subscription, $this->events->version()));
    }

    /**
     * The next period starts, and Stripe collects the money for it an hour later.
     *
     * @link https://docs.stripe.com/billing/invoices/subscription
     *
     * @param  PlannedOutcome|null  $chosen  What the test wants. The card decides when null.
     * @param  (Closure(): void)|null  $atItsStart  What changes with the new period.
     */
    public function renew(Subscription $subscription, ?PlannedOutcome $chosen = null, ?Closure $atItsStart = null): void
    {
        $this->pass($subscription, $subscription->periodEnd - 1);
        $customer = $this->customer($subscription);
        $this->discounts->expire($subscription, $customer, $subscription->periodEnd);
        $before = clone $subscription;
        $subscription->moveTo($subscription->periodEnd);
        if ($subscription->goal !== null) {
            $this->billing->dropPendingUpdate($subscription);
        }
        if ($atItsStart !== null) {
            $atItsStart();
        }
        $subscription->startNextPeriod();
        $known = array_column($this->billing->waitingFor($subscription), 'id');
        $lines = $this->lines($subscription);
        if ($lines === [] && $subscription->billingSchedules !== []) { // It was billed ahead. Checked in Stripe test mode on 2026-12-30.
            $this->events->changed('customer.subscription.updated', $before, $subscription);

            return;
        }
        $invoice = Invoice::ofPeriod($subscription, $customer, $lines);
        $subscription->latestInvoice = $invoice;
        $this->billing->add($subscription, $invoice);
        foreach ($invoice->lines() as $line) {
            if ($line->item instanceof InvoiceItem && ! in_array($line->item->id, $known, true)) {
                $this->billing->addItem($line->item);
            }
        }
        $paused = $subscription->pausedCollection['behavior'] ?? null;
        $isCollected = $subscription->status !== 'unpaid' && $paused !== 'keep_as_draft';
        if ($isCollected) {
            $invoice->collectLater();
        }
        $this->events->record('invoice.created', $invoice);
        $this->events->changed('customer.subscription.updated', $before, $subscription);
        $this->discounts->use($invoice);

        if ($this->waiting->isOn) {
            return; // Time goes on, and pass() comes to it.
        }
        // "invoices continue to generate", but nothing is collected: https://docs.stripe.com/billing/subscriptions/overview#unpaid-subscriptions
        if ($isCollected && $paused === null && ! $invoice->isSent()) {
            $this->collect($subscription, $invoice, $customer, $chosen);
        } elseif ($isCollected) {
            $this->finish($invoice, $customer);
        }
    }

    /**
     * What happens by itself while time passes: invoices become final, and a pause of the collection ends.
     *
     * @param  int  $time  Until when.
     */
    public function pass(Subscription $subscription, int $time): void
    {
        if ($subscription->goal !== null && ($subscription->pendingUpdate['expires'] ?? 0) <= $time) {
            $this->billing->dropPendingUpdate($subscription);
        }
        while (($next = $this->early->next($subscription)) !== null && $next <= $time) {
            $this->passDrafts($subscription, $next);
            $this->early->bill($subscription, $next);
        }
        $this->passDrafts($subscription, $time);
        $resumesAt = $subscription->pausedCollection['resumes_at'] ?? null;
        if ($resumesAt !== null && $resumesAt <= $time) {
            $before = clone $subscription;
            $subscription->moveTo($resumesAt);
            $subscription->pausedCollection = null;
            $this->events->changed('customer.subscription.updated', $before, $subscription);
        }
        $late = $this->nextOverdue($subscription);
        if ($late !== null && $late->dueDate <= $time) {
            $subscription->moveTo((int) $late->dueDate);
            $late->overdueSince = $late->dueDate;
            $this->billing->markDelinquent($late, true);
            $this->becomePastDue($subscription);
        }
        $subscription->moveTo($time);
        $this->early->billUsage($subscription);
    }

    /** The invoice that was sent and should be paid first, also when the subscription has a later one. Checked in Stripe test mode on 2026-12-31. */
    public function nextOverdue(Subscription $subscription): ?Invoice
    {
        $next = null;
        foreach ($subscription->status === 'active' ? $this->billing->invoices($subscription->account) : [] as $invoice) {
            if ($invoice->subscription === $subscription && ($invoice->reason !== 'manual' || $invoice === $subscription->latestInvoice) && $invoice->status === 'open' && $invoice->isSent()
                && $invoice->dueDate !== null && $invoice->overdueSince !== $invoice->dueDate && $invoice->dueDate < ($next->dueDate ?? PHP_INT_MAX)) {
                $next = $invoice;
            }
        }

        return $next;
    }

    /** The invoices whose hour is over become final. */
    private function passDrafts(Subscription $subscription, int $time): void
    {
        foreach ($this->billing->invoices($subscription->account) as $invoice) {
            if ($invoice->subscription === $subscription && $invoice->isDraft() && $invoice->isCollecting && $invoice->finalizesAt() !== null && $invoice->finalizesAt() <= $time) {
                $invoice->reachFinalizing();
                $subscription->moveTo((int) $invoice->nextAttemptAt);
                if ($invoice->isSent() || $subscription->pausedCollection !== null) {
                    $this->finish($invoice, $this->customer($subscription));
                } else {
                    $this->collect($subscription, $invoice, $this->customer($subscription), null);
                }
            }
        }
    }

    /**
     * An invoice becomes final without charging a card: Stripe sends it, or the collection is paused.
     *
     * @link https://docs.stripe.com/billing/collection-method
     * @link https://docs.stripe.com/billing/subscriptions/pause-payment
     */
    private function finish(Invoice $invoice, Customer $customer): void
    {
        $this->withTax($invoice, fn (Invoice $draft) => $this->finishAll($invoice, $draft, $customer));
    }

    private function finishAll(Invoice $invoice, Invoice $draft, Customer $customer): void
    {
        $subscription = $this->subscription($invoice);
        $invoice->finalize();
        $this->billing->applyBalance($invoice);
        if ($invoice->amountDue() === 0) {
            $invoice->pay();
            $this->events->record('invoice.finalized', $invoice);
            $this->billing->settled($invoice, $draft);

            return;
        }
        $this->giveUpSetup($subscription);
        $card = $this->card($subscription);
        $this->payments->forInvoice($invoice, $card !== null && PaymentTypes::isTaken($card->type(), $invoice->currency) ? $card : null, isOffSession: true);
        $this->events->record('invoice.finalized', $invoice);
        if ($invoice->isSent()) {
            $this->events->changed('invoice.updated', $draft, $invoice);
            $this->events->record('invoice.sent', $invoice);
            $this->payments->payFromCash($invoice);

            return;
        }
        if (($subscription->pausedCollection['behavior'] ?? null) === 'void') {
            $this->billing->voidInvoice($invoice, $draft);
        } else {
            $invoice->givenUpFor = 'subscription_paused';
            $this->billing->giveUp($invoice, $draft);
        }
    }

    /**
     * The last period of a subscription is over. What was used in it, and what waited for the next invoice, comes on a last one, which
     * Stripe collects an hour later.
     *
     * @link https://docs.stripe.com/billing/subscriptions/cancel#handle-invoice-items-when-canceling-subscriptions
     *
     * @param  bool  $isForCard  Whether its trial ended without a card. Then the invoice counts as one that you made, and the subscription does not name it. Checked in Stripe test mode on 2026-12-30.
     * @return WebhookEvent customer.subscription.deleted
     */
    public function end(Subscription $subscription, bool $isForCard = false): WebhookEvent
    {
        $this->pass($subscription, $subscription->periodEnd - 1);
        $customer = $this->customer($subscription);
        $wasTrial = $subscription->status === 'trialing';
        $wasPaused = $subscription->status === 'paused';
        // As for a renewal, see renew(). Checked in Stripe test mode on 2026-12-29 for each way to pause the collection.
        $isCollected = $subscription->status !== 'unpaid' && ($subscription->pausedCollection['behavior'] ?? null) !== 'keep_as_draft';
        $event = $this->billing->endWithPeriod($subscription);
        $waiting = $this->billing->waitingFor($subscription);
        foreach ($waiting as $item) {
            $item->isLast = true;
            $item->isLeftOver = ! $wasPaused; // Checked in Stripe test mode on 2026-12-30.
        }
        // What was used in a trial costs nothing, and Stripe makes no invoice for it. Checked in Stripe test mode on 2026-12-29.
        $usage = $wasTrial || $wasPaused ? [] : $this->catalogue->lastUsage($subscription, $subscription->periodEnd);
        $lines = [...PlanChanges::newestFirst($waiting, $subscription->isClassic()), ...$usage];
        if ($lines === []) {
            return $event;
        }
        $invoice = Invoice::ofChange($subscription, $customer, $isForCard ? 'manual' : 'subscription_cycle', $lines);
        $invoice->isApart = $isForCard;
        $subscription->latestInvoice = $isForCard ? $subscription->latestInvoice : $invoice;
        $this->billing->addInvoice($invoice);
        if ($isCollected) {
            $invoice->collectLater();
        }
        $this->events->record('invoice.created', $invoice);
        $this->discounts->use($invoice);
        if ($this->waiting->isOn || ! $isCollected) {
            return $event; // Time goes on, and pass() comes to it. Or it stays a draft.
        }
        $invoice->isSent() || $subscription->pausedCollection !== null ? $this->finish($invoice, $customer) : $this->collect($subscription, $invoice, $customer, null);

        return $event;
    }

    /** @link https://docs.stripe.com/billing/subscriptions/trials */
    public function endTrial(Subscription $subscription): void
    {
        $withoutCard = $this->card($subscription) === null ? $subscription->whenTrialEndsWithoutCard : null;
        $isSent = $subscription->collectionMethod === 'send_invoice';
        if ($subscription->endsWithPeriod() || ($withoutCard === 'cancel' && ! $isSent)) {
            $this->end($subscription, isForCard: ! $subscription->endsWithPeriod());
        } elseif ($withoutCard === 'pause' && ! $isSent) {
            $before = clone $subscription;
            $subscription->pause();
            $this->events->changed('customer.subscription.updated', $before, $subscription);
            $this->events->record('customer.subscription.paused', $subscription);
        } else {
            $this->renew($subscription);
        }
    }

    /** Stripe tries the open invoice again. */
    public function retry(Invoice $invoice, ?PlannedOutcome $chosen = null): void
    {
        $before = clone $invoice;
        $this->moveToNextAttempt($invoice);
        if ($this->charge($invoice, $before, $chosen)) {
            return;
        }
        $invoice->attemptCount++;
        $this->events->changed('invoice.updated', $before, $invoice);
        $this->billing->planNextAttempt($invoice);
        $this->events->record('invoice.payment_failed', $invoice);
    }

    /**
     * The last attempt fails too. The settings of the account say what becomes of the subscription.
     *
     * @link https://docs.stripe.com/billing/revenue-recovery/smart-retries
     *
     * @param  'canceled'|'past_due'|'unpaid'  $status
     * @param  PlannedOutcome|null  $chosen  The card decides when null, and may still pay.
     */
    public function giveUp(Invoice $invoice, string $status, ?PlannedOutcome $chosen = new PlannedOutcome(Outcome::Declines, 'generic_decline')): void
    {
        $subscription = $this->subscription($invoice);
        $before = clone $invoice;
        $this->moveToNextAttempt($invoice);
        if ($this->charge($invoice, $before, $chosen)) {
            return;
        }
        $invoice->attemptCount++;
        $invoice->nextAttemptAt = null;
        $this->events->changed('invoice.updated', $before, $invoice);
        $this->events->record('invoice.payment_failed', $invoice);
        $this->endUnpaid($subscription, $status);
    }

    /** @param  'canceled'|'past_due'|'unpaid'  $status */
    private function endUnpaid(Subscription $subscription, string $status): void
    {

        $before = clone $subscription;
        if ($status === 'canceled') {
            $this->billing->stopCollecting($subscription);
            $subscription->endUnpaid();
            $this->events->record('customer.subscription.deleted', $subscription);
            $this->billing->tellSchedule($subscription);
        } else {
            $subscription->status = $status;
            $this->events->changed('customer.subscription.updated', $before, $subscription);
        }
    }

    /**
     * Makes an invoice final. When nobody knows any more where the customer is, Stripe bills them without tax, and no longer looks it up for the
     * subscription. It tells about the subscription after it has told about the invoice. Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/tax/customer-locations#finalizing-invoices-with-finalization-failures
     *
     * @param  Closure(Invoice): void  $finalize  Given the invoice as it was.
     */
    private function withTax(Invoice $invoice, Closure $finalize): void
    {
        $draft = clone $invoice;
        $invoice->locate();
        $isLost = $invoice->automaticTax?->isLocated() === false;
        if ($isLost) {
            $invoice->automaticTax = null;
            $invoice->taxStoppedFor = 'finalization_requires_location_inputs';
        }
        try {
            ChargeLimits::ensureInvoice($invoice->amountDue(), $invoice->currency, ! $this->subscription($invoice)->isClassic());
        } catch (StripeError $error) {
            $this->leaveAsDraft($invoice, $error);

            return;
        }
        $finalize($draft);
        if ($isLost) {
            $subscription = $this->subscription($invoice);
            $before = clone $subscription;
            $subscription->automaticTax = null;
            $subscription->taxStoppedFor = 'requires_location_inputs';
            $this->events->changed('customer.subscription.updated', $before, $subscription);
            $this->billing->tellSchedule($subscription);
        }
    }

    /**
     * More than Stripe charges. The invoice stays a draft that says why, and nothing happens to it by itself any more. The subscription
     * names it. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/invoicing/integration/workflow-transitions#finalization-failure
     */
    private function leaveAsDraft(Invoice $invoice, StripeError $error): void
    {
        $subscription = $this->subscription($invoice);
        $subscription->moveTo($invoice->nextAttemptAt ?? $subscription->now());
        $draft = clone $invoice;
        $invoice->stopCollecting();
        $invoice->finalizationError = array_filter(array_intersect_key($error->error, ['code' => 1, 'message' => 1, 'param' => 1, 'type' => 1]));
        $this->events->changed('invoice.updated', $draft, $invoice);
        $this->events->record('invoice.finalization_failed', $invoice);
        $subscription->needsAttention = ['failed_invoice_finalization' => ['failed_at' => $subscription->now(), 'invoice' => $invoice->id], 'reason' => 'failed_invoice_finalization'];
        $this->events->record('customer.subscription.updated', $subscription, ['collection_details' => null]); // Also in the API versions that do not show it.
    }

    private function collect(Subscription $subscription, Invoice $invoice, Customer $customer, ?PlannedOutcome $chosen): void
    {
        $this->withTax($invoice, fn (Invoice $draft) => $this->collectAll($subscription, $invoice, $draft, $customer, $chosen));
    }

    private function collectAll(Subscription $subscription, Invoice $invoice, Invoice $draft, Customer $customer, ?PlannedOutcome $chosen): void
    {
        $invoice->finalize();
        $this->billing->applyBalance($invoice);
        if ($invoice->amountDue() === 0) {
            $invoice->pay();
            $this->events->record('invoice.finalized', $invoice);
            $this->billing->settled($invoice, $draft);

            return;
        }

        $this->giveUpSetup($subscription);
        $this->payments->forInvoice($invoice, null, isOffSession: true);
        $this->events->record('invoice.finalized', $invoice);
        if ($this->charge($invoice, $draft, $chosen)) {
            return;
        }
        if ($invoice->payment?->status === 'requires_confirmation' && $this->vault->card($invoice->payment->paymentMethod)?->source === null) { // Stripe does try a source again.
            $this->endWithoutMandate($subscription, $invoice, $draft);

            return;
        }
        $invoice->fail();
        if ($invoice->payment?->isLegacyDebit === true) {
            $invoice->stopCollecting();
        }
        $this->events->changed('invoice.updated', $draft, $invoice);
        if ($invoice->payment?->isLegacyDebit === true) {
            $this->endWithoutRetry($subscription, $invoice);

            return;
        }
        $this->billing->markDelinquent($invoice, true);
        $this->becomePastDue($subscription);
        $this->billing->planNextAttempt($invoice);
        $this->events->record('invoice.payment_failed', $invoice);
    }

    /** Stripe does not try a bank account again that it has as a source. What follows the last retry comes at once. Checked in Stripe test mode on 2026-12-30. */
    private function endWithoutRetry(Subscription $subscription, Invoice $invoice): void
    {
        $this->events->record('invoice.payment_failed', $invoice);
        $this->billing->markDelinquent($invoice, true);
        $this->endUnpaid($subscription, $this->billing->retries->afterLast ?? 'canceled');
    }

    /** The customer never agreed to as much as this, so Stripe does not try again. Checked in Stripe test mode on 2026-12-30 with a mandate of PayTo. */
    private function endWithoutMandate(Subscription $subscription, Invoice $invoice, Invoice $draft): void
    {
        $invoice->isAttempted = true;
        $invoice->stopCollecting();
        $this->events->changed('invoice.updated', $draft, $invoice);
        $this->billing->markDelinquent($invoice, true);
        $this->events->record('invoice.payment_failed', $invoice);
        if (! $subscription->hasEnded()) {
            $this->billing->stopCollecting($subscription);
            $subscription->endUnpaid();
            $this->events->record('customer.subscription.deleted', $subscription);
            $this->billing->tellSchedule($subscription);
        }
    }

    /**
     * Charges the card that the customer has now. After a hard decline Stripe counts its attempts, but asks the bank only once there is another
     * card. That follows the documentation: no test card of Stripe's can be saved and then be refused that way.
     *
     * @link https://docs.stripe.com/billing/revenue-recovery/smart-retries#non-retryable-decline-codes
     *
     * @param  Invoice  $before  The invoice as it was, to tell what changed.
     * @return bool Whether Stripe has nothing left to do: the invoice was paid, or it waits for the customer or for the money of a bank debit.
     */
    private function charge(Invoice $invoice, Invoice $before, ?PlannedOutcome $chosen): bool
    {
        $card = $this->card($this->subscription($invoice));
        // A bank account that does not take the currency counts as an attempt, which leaves no charge and no error. Checked in Stripe test mode on 2026-12-30.
        if ($card === null || $invoice->payment === null || ! PaymentTypes::isTaken($card->type(), $invoice->currency) || $invoice->payment->refusedForGood === $card->id) {
            return false;
        }
        if ($this->declining === $this->subscription($invoice)->id) {
            $chosen ??= new PlannedOutcome(Outcome::Declines, 'insufficient_funds');
        }
        $hasReachedBank = $this->payments->collect($invoice->payment, $card, $chosen);
        if ($invoice->payment->status === 'succeeded') {
            $invoice->attemptCount++;
            $invoice->pay();
            $this->billing->settled($invoice, $before);

            return true;
        }
        if ($invoice->payment->status === 'processing') {
            $invoice->attemptCount += $invoice->payment->processingSince === null ? 1 : 0;
            $invoice->await();
            $this->events->changed('invoice.updated', $before, $invoice);

            return true;
        }
        if ($invoice->payment->status === 'requires_action') {
            $invoice->attemptCount += $hasReachedBank ? 1 : 0; // When Stripe itself asks for authentication, the attempt does not count.
            $this->billing->waitForCustomer($invoice, $before);
            $this->becomePastDue($this->subscription($invoice));

            return true;
        }

        return false;
    }

    private function subscription(Invoice $invoice): Subscription
    {
        return $invoice->subscription ?? throw new LogicException('Only the invoices of a subscription renew it.');
    }

    /** The time of the next attempt has come. */
    private function moveToNextAttempt(Invoice $invoice): void
    {
        $subscription = $this->subscription($invoice);
        $subscription->moveTo($invoice->nextAttemptAt ?? $subscription->now());
    }

    private function becomePastDue(Subscription $subscription): void
    {
        if ($subscription->hasEnded()) {
            return;
        }
        $before = clone $subscription;
        $subscription->status = 'past_due';
        $this->events->changed('customer.subscription.updated', $before, $subscription);
    }

    /** A payment takes over from a setup that was left open. Only the classic billing mode gives that setup up. Checked in Stripe test mode on 2026-12-28. */
    private function giveUpSetup(Subscription $subscription): void
    {
        $setup = $subscription->pendingSetup;
        if ($setup !== null && $subscription->isClassic() && ! $subscription->hasEnded()) {
            $subscription->pendingSetup = null; // Without an event about the subscription.
            $this->setups->giveUp($setup, 'abandoned');
        }
    }

    private function customer(Subscription $subscription): Customer
    {
        return $this->vault->customer($subscription->customer, $subscription->account) ?? throw new LogicException('A subscription has lost its customer.');
    }
}
