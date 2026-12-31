<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * What Stripe tells you about an invoice at a time that the settings of your account choose.
 *
 * @link https://docs.stripe.com/invoicing/automations
 */
final readonly class InvoiceTimes
{
    /** @internal */
    public function __construct(private Billing $billing, private Events $events, private Invoice $invoice) {}

    /** The day on which it has to be paid is near. Stripe sends invoice.will_be_due. */
    public function willBeDue(): WebhookEvent
    {
        $this->ensureDue();

        return $this->events->record('invoice.will_be_due', $this->invoice);
    }

    /** The day on which it had to be paid is over. Stripe sends invoice.overdue. */
    public function becomesOverdue(): WebhookEvent
    {
        $this->ensureDue();

        return $this->events->record('invoice.overdue', $this->invoice);
    }

    /**
     * The customer paid more than it costs, for example because two payments arrived at once. The rest goes to the balance of the customer. Stripe sends invoice.overpaid.
     *
     * @param  int  $amount  How much too much, in the smallest unit of the currency.
     *
     * @link https://docs.stripe.com/invoicing/overpayments
     */
    public function isOverpaid(int $amount): WebhookEvent
    {
        if ($amount < 1) {
            throw new StripeFakeException('An invoice is overpaid by at least 1.');
        }
        if ($this->invoice->status !== 'paid') {
            throw new StripeFakeException("The invoice {$this->invoice->id} is {$this->invoice->status}. Pay it first, and then call isOverpaid with the amount that is too much.");
        }

        return $this->billing->overpay($this->invoice, $amount);
    }

    private function ensureDue(): void
    {
        if ($this->invoice->status !== 'open' || $this->invoice->dueDate === null) {
            throw new StripeFakeException("The invoice {$this->invoice->id} is {$this->invoice->status}".($this->invoice->dueDate === null ? ' and has no due date' : '').'. Stripe only tells this about an open invoice with collection_method=send_invoice.');
        }
    }
}
