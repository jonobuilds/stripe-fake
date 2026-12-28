<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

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
final readonly class Renewals
{
    public function __construct(
        private Vault $vault,
        private Catalogue $catalogue,
        private Billing $billing,
        private PaymentIntents $payments,
        private SetupIntents $setups,
        private Events $events,
    ) {}

    /** The card that Stripe charges: that of the subscription, or else the default card of the customer. */
    public function card(Subscription $subscription): ?PaymentMethod
    {
        return $this->vault->card($subscription->defaultPaymentMethod ?? $this->customer($subscription)->defaultPaymentMethod);
    }

    /** What the next period costs. */
    public function amount(Subscription $subscription): int
    {
        return array_sum(array_map(fn (SubscriptionItem $item): int => $item->price->total($item->quantity), $subscription->items));
    }

    /**
     * The next period starts, and Stripe collects the money for it an hour later.
     *
     * @link https://docs.stripe.com/billing/invoices/subscription
     *
     * @param  PlannedOutcome|null  $chosen  What the test wants. The card decides when null.
     */
    public function renew(Subscription $subscription, ?PlannedOutcome $chosen = null): void
    {
        $customer = $this->customer($subscription);
        $before = clone $subscription;
        $subscription->startNextPeriod();
        $invoice = new Invoice($subscription, $customer, $this->catalogue->invoiceLines($subscription));
        $subscription->latestInvoice = $invoice;
        $this->billing->add($subscription, $invoice);
        if ($subscription->status !== 'unpaid') {
            $invoice->collectLater();
        }
        $this->events->record('invoice.created', $invoice);
        $this->events->changed('customer.subscription.updated', $before, $subscription);

        // "invoices continue to generate", but nothing is collected: https://docs.stripe.com/billing/subscriptions/overview#unpaid-subscriptions
        if ($subscription->status !== 'unpaid') {
            $this->collect($subscription, $invoice, $customer, $chosen);
        }
    }

    /** @link https://docs.stripe.com/billing/subscriptions/trials */
    public function endTrial(Subscription $subscription): void
    {
        $withoutCard = $this->card($subscription) === null ? $subscription->whenTrialEndsWithoutCard : null;
        if ($subscription->cancelsAtPeriodEnd || $withoutCard === 'cancel') {
            $this->billing->endWithPeriod($subscription);
        } elseif ($withoutCard === 'pause') {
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
     */
    public function giveUp(Invoice $invoice, string $status): void
    {
        $subscription = $invoice->subscription;
        $before = clone $invoice;
        $this->moveToNextAttempt($invoice);
        $this->charge($invoice, $before, new PlannedOutcome(Outcome::Declines, 'generic_decline'));
        $invoice->attemptCount++;
        $invoice->nextAttemptAt = null;
        $this->events->changed('invoice.updated', $before, $invoice);
        $this->events->record('invoice.payment_failed', $invoice);
        $this->billing->stopCollecting($subscription);

        $before = clone $subscription;
        if ($status === 'canceled') {
            $subscription->endUnpaid();
            $this->events->record('customer.subscription.deleted', $subscription);
        } else {
            $subscription->status = $status;
            $this->events->changed('customer.subscription.updated', $before, $subscription);
        }
    }

    private function collect(Subscription $subscription, Invoice $invoice, Customer $customer, ?PlannedOutcome $chosen): void
    {
        $draft = clone $invoice;
        $invoice->finalize($customer->nextInvoiceNumber());
        if ($invoice->amount === 0) {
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
        $invoice->fail();
        $this->events->changed('invoice.updated', $draft, $invoice);
        $this->billing->markDelinquent($invoice, true);
        $this->becomePastDue($subscription);
        $this->billing->planNextAttempt($invoice);
        $this->events->record('invoice.payment_failed', $invoice);
    }

    /**
     * Charges the card that the customer has now.
     *
     * @param  Invoice  $before  The invoice as it was, to tell what changed.
     * @return bool Whether Stripe has nothing left to do: the invoice was paid, or it waits for the customer.
     */
    private function charge(Invoice $invoice, Invoice $before, ?PlannedOutcome $chosen): bool
    {
        $card = $this->card($invoice->subscription);
        if ($card === null || $invoice->payment === null) {
            return false;
        }
        $hasReachedBank = $this->payments->collect($invoice->payment, $card, $chosen);
        if ($invoice->payment->status === 'succeeded') {
            $invoice->attemptCount++;
            $invoice->pay();
            $this->billing->settled($invoice, $before);

            return true;
        }
        if ($invoice->payment->status === 'requires_action') {
            $invoice->attemptCount += $hasReachedBank ? 1 : 0; // When Stripe itself asks for authentication, the attempt does not count.
            $this->billing->waitForCustomer($invoice, $before);
            $this->becomePastDue($invoice->subscription);

            return true;
        }

        return false;
    }

    /** The time of the next attempt has come. */
    private function moveToNextAttempt(Invoice $invoice): void
    {
        $invoice->subscription->moveTo($invoice->nextAttemptAt ?? $invoice->subscription->now());
    }

    private function becomePastDue(Subscription $subscription): void
    {
        $before = clone $subscription;
        $subscription->status = 'past_due';
        $this->events->changed('customer.subscription.updated', $before, $subscription);
    }

    /** A payment takes over from a setup that was left open. Only the older API version gives that setup up. Checked in Stripe test mode on 2026-12-28. */
    private function giveUpSetup(Subscription $subscription): void
    {
        $setup = $subscription->pendingSetup;
        if ($setup !== null && $this->events->version() === ApiVersion::August2023) {
            $subscription->pendingSetup = null; // Without an event about the subscription.
            $this->setups->giveUp($setup);
        }
    }

    private function customer(Subscription $subscription): Customer
    {
        return $this->vault->customer($subscription->customer, $subscription->account) ?? throw new LogicException('A subscription has lost its customer.');
    }
}
