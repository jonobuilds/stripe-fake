<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use LogicException;

/**
 * Brings a subscription back that was paused at the end of its trial.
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

    public function __construct(private Vault $vault, private Catalogue $catalogue, private Periods $periods, private Billing $billing, private PaymentIntents $payments, private SetupIntents $setups, private Events $events) {}

    public function resume(Subscription $subscription, PlanChange $how, Parameters $params, ApiVersion $version): void
    {
        if ($subscription->status !== 'paused') {
            throw StripeError::billingRule("Only a paused subscription can be resumed. This one is {$subscription->status}.");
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
        $customer = $this->vault->customer($subscription->customer, $subscription->account) ?? throw new LogicException('A subscription has lost its customer.');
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
        $card = $this->vault->card($subscription->defaultPaymentMethod ?? $customer->defaultPaymentMethod);
        $this->payments->forInvoice($invoice, $card, isOffSession: false);
    }
}
