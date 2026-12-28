<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The subscriptions and invoices that exist, and what happens to them when a payment, a card or a customer changes.
 *
 * What follows from each change, and which events are sent, comes from Stripe test mode, checked on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/subscriptions/overview
 */
final class Billing
{
    /** "the customer has about 23 hours to make a successful payment" */
    private const TIME_TO_START = 23 * 60 * 60;

    /** @var array<string, Subscription> */
    private array $subscriptions = [];

    /** @var array<string, Invoice> */
    private array $invoices = [];

    public function __construct(private readonly Vault $vault, private readonly Events $events) {}

    public function add(Subscription $subscription, Invoice $invoice): void
    {
        $this->subscriptions[$subscription->id] = $subscription;
        $this->invoices[$invoice->id] = $invoice;
    }

    /** Each account sees only its own subscriptions. */
    public function subscription(string $id, ?string $account): ?Subscription
    {
        $subscription = $this->subscriptions[$id] ?? null;

        return $subscription?->account === $account ? $subscription : null;
    }

    public function invoice(string $id, ?string $account): ?Invoice
    {
        $invoice = $this->invoices[$id] ?? null;

        return $invoice?->account === $account ? $invoice : null;
    }

    /** The subscription that a test means, whichever account it belongs to. */
    public function onAnyAccount(string $id): ?Subscription
    {
        return $this->subscriptions[$id] ?? null;
    }

    /** @return array<string, Subscription> By ID, oldest first. */
    public function subscriptions(?string $account): array
    {
        return array_filter($this->subscriptions, fn (Subscription $subscription): bool => $subscription->account === $account);
    }

    /** @return array<string, Invoice> By ID, oldest first. */
    public function invoices(?string $account): array
    {
        return array_filter($this->invoices, fn (Invoice $invoice): bool => $invoice->account === $account);
    }

    /** @return array<string, Subscription> Those of a customer that have not ended. */
    public function running(string $customer): array
    {
        return array_filter($this->subscriptions, fn (Subscription $subscription): bool => $subscription->customer === $customer && ! $subscription->hasEnded());
    }

    /** The customer, or the application for them, tried to pay an invoice that was left open. */
    public function paymentChanged(PaymentIntent $payment): void
    {
        $invoice = $payment->invoice;
        if ($invoice === null) {
            return;
        }
        $before = clone $invoice;
        if ($payment->status === 'succeeded') {
            $invoice->pay();
            $this->settled($invoice, $before);
        } elseif ($payment->status === 'requires_payment_method') {
            $invoice->fail();
            $this->events->record('invoice.payment_failed', $invoice);
            $this->events->changed('invoice.updated', $before, $invoice);
            $this->markDelinquent($invoice, true);
            if (! $invoice->isFirst && $invoice->isCollecting && $invoice->nextAttemptAt === null) {
                $this->planNextAttempt($invoice); // The customer did not authenticate the payment, so Stripe goes on trying.
            }
        } elseif ($payment->status === 'requires_action') {
            $this->waitForCustomer($invoice, $before);
        }
    }

    /** An invoice was paid, whoever tried. Only the latest one brings its subscription back. */
    public function settled(Invoice $invoice, Invoice $before): void
    {
        $this->events->changed('invoice.updated', $before, $invoice);
        $this->events->record('invoice.paid', $invoice);
        $this->events->record('invoice.payment_succeeded', $invoice);
        $subscription = $invoice->subscription;
        if ($subscription->latestInvoice === $invoice && ! $subscription->hasEnded()) {
            $previous = clone $subscription;
            $subscription->status = 'active';
            $this->keepCard($subscription, $invoice->payment);
            $this->events->changed('customer.subscription.updated', $previous, $subscription);
        }
        $this->markDelinquent($invoice, false);
    }

    /** @link https://docs.stripe.com/billing/revenue-recovery/smart-retries */
    public function planNextAttempt(Invoice $invoice): void
    {
        $before = clone $invoice;
        $invoice->planNextAttempt();
        $this->events->changed('invoice.updated', $before, $invoice);
    }

    /** The bank wants the customer to authenticate the payment of an invoice. Until they do, Stripe does not try again. */
    public function waitForCustomer(Invoice $invoice, Invoice $before): void
    {
        $invoice->isAttempted = true;
        $invoice->nextAttemptAt = null;
        $this->events->record('invoice.payment_failed', $invoice);
        $this->events->record('invoice.payment_action_required', $invoice);
        $this->events->changed('invoice.updated', $before, $invoice);
        $this->markDelinquent($invoice, true);
    }

    /** The first payment was not made in time. */
    public function expire(Subscription $subscription): void
    {
        $before = clone $subscription;
        $subscription->moveTo($subscription->created + self::TIME_TO_START);
        $subscription->expire();
        if ($subscription->latestInvoice !== null) {
            $this->void($subscription->latestInvoice);
        }
        $this->events->changed('customer.subscription.updated', $before, $subscription);
    }

    /** The period that was the last one of a subscription is over. */
    public function endWithPeriod(Subscription $subscription): WebhookEvent
    {
        $subscription->reachPeriodEnd();
        $event = $this->events->record('customer.subscription.deleted', $subscription);
        $this->stopCollecting($subscription);

        return $event;
    }

    /** Its invoices stay open, but Stripe does not try them again. */
    public function stopCollecting(Subscription $subscription): void
    {
        foreach ($this->invoices as $invoice) {
            if ($invoice->subscription === $subscription && $invoice->status === 'open') {
                $before = clone $invoice;
                $invoice->stopCollecting();
                $this->events->afterwards(fn () => $this->events->changed('invoice.updated', $before, $invoice));
            }
        }
    }

    /** The card that a subscription waited for is saved. This also happens when the subscription has ended since. */
    public function setupChanged(SetupIntent $setup): void
    {
        $subscription = $setup->subscription;
        if ($setup->status === 'succeeded' && $subscription?->pendingSetup === $setup) {
            $before = clone $subscription;
            $subscription->pendingSetup = null;
            $subscription->defaultPaymentMethod = $setup->paymentMethod;
            $this->events->afterwards(fn () => $this->events->changed('customer.subscription.updated', $before, $subscription));
        }
    }

    public function cancel(Subscription $subscription): void
    {
        $before = clone $subscription;
        $wasIncomplete = $subscription->status === 'incomplete';
        $subscription->cancelNow();
        if (! $wasIncomplete) {
            $this->events->record('customer.subscription.deleted', $subscription);
            $this->stopCollecting($subscription);

            return;
        }
        if ($subscription->latestInvoice !== null) {
            $this->void($subscription->latestInvoice);
        }
        $this->events->changed('customer.subscription.updated', $before, $subscription);
    }

    /** @link https://docs.stripe.com/api/customers/delete "Also immediately cancels any active subscriptions on the customer." */
    public function customerDeleted(Customer $customer): void
    {
        foreach ($this->running($customer->id) as $subscription) {
            $this->cancel($subscription);
            // The event about one that was never paid still says incomplete_expired. Checked in Stripe test mode on 2026-12-28.
            $subscription->status = 'canceled';
        }
    }

    public function cardDetached(PaymentMethod $card): void
    {
        foreach ($this->subscriptions as $subscription) {
            if ($subscription->defaultPaymentMethod === $card->id && ! $subscription->hasEnded()) {
                $before = clone $subscription;
                $subscription->defaultPaymentMethod = null;
                $this->events->afterwards(fn () => $this->events->changed('customer.subscription.updated', $before, $subscription));
            }
        }
    }

    /**
     * A card that was used only once is not kept. Checked in Stripe test mode on 2026-12-28.
     *
     * @link https://docs.stripe.com/api/subscriptions/object#subscription_object-payment_settings-save_default_payment_method
     */
    public function keepCard(Subscription $subscription, ?PaymentIntent $payment): void
    {
        $card = $this->vault->card($payment?->paymentMethod);
        if ($subscription->saveDefaultPaymentMethod === 'on_subscription' && $card?->customer === $subscription->customer) {
            $subscription->defaultPaymentMethod = $card->id;
        }
    }

    private function void(Invoice $invoice): void
    {
        $before = clone $invoice;
        $invoice->void();
        $this->events->changed('invoice.updated', $before, $invoice);
        $this->events->record('invoice.voided', $invoice);
        if ($invoice->payment !== null) {
            $invoice->payment->cancel('void_invoice');
            $this->events->payment($invoice->payment);
        }
    }

    public function markDelinquent(Invoice $invoice, bool $isDelinquent): void
    {
        $customer = $this->vault->customer($invoice->subscription->customer, $invoice->account);
        if ($customer !== null) {
            $before = clone $customer;
            $customer->isDelinquent = $isDelinquent;
            $this->events->changed('customer.updated', $before, $customer);
        }
    }
}
