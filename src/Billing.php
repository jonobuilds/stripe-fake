<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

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
    public const TIME_TO_START = 23 * 60 * 60;

    /** @var array<string, Subscription> */
    private array $subscriptions = [];

    /** @var array<string, Invoice> */
    private array $invoices = [];

    /** @var array<string, KeptPreview> By ID. */
    private array $previews = [];

    /** The latest one, whose subscription and items may not exist outside of it. */
    public ?Invoice $previewed = null;

    /** @var array<string, InvoiceItem> */
    private array $items = [];

    /** @var (Closure(Subscription): void)|null */
    private ?Closure $follower = null;

    /** @var (Closure(Subscription): Invoice)|null */
    private ?Closure $ahead = null;

    public function __construct(private readonly Vault $vault, private readonly Events $events, public readonly Retries $retries = new Retries) {}

    /** @param  Closure(Subscription): void  $follower  What a schedule does when its subscription has changed or ended. */
    public function onScheduled(Closure $follower): void
    {
        $this->follower = $follower;
    }

    public function tellSchedule(Subscription $subscription): void
    {
        if ($subscription->schedule !== null && $this->follower !== null) {
            ($this->follower)($subscription);
        }
    }

    /** @param  Closure(Subscription): Invoice  $ahead  What the next invoice of a subscription would be. */
    public function onLookingAhead(Closure $ahead): void
    {
        $this->ahead = $ahead;
    }

    public function lookAhead(Subscription $subscription): ?Invoice
    {
        return $this->ahead === null ? null : ($this->ahead)($subscription);
    }

    public function add(Subscription $subscription, ?Invoice $invoice): void
    {
        $this->subscriptions[$subscription->id] = $subscription;
        if ($invoice !== null) {
            $this->addInvoice($invoice);
            $subscription->wasBilledWith($invoice);
        }
    }

    public function addInvoice(Invoice $invoice): void
    {
        $this->invoices[$invoice->id] = $invoice;
    }

    public function addItem(InvoiceItem $item): void
    {
        $this->items[$item->id] = $item;
        $this->events->record('invoiceitem.created', $item);
    }

    public function removeItem(InvoiceItem $item): void
    {
        unset($this->items[$item->id]);
        // The event has the whole object, and only the answer to a request does not. Checked in Stripe test mode on 2026-12-28.
        $this->events->record('invoiceitem.deleted', $item);
        $item->invoice?->remove($item);
        $item->isDeleted = true;
    }

    /** A draft, whose items go with it. */
    public function removeInvoice(Invoice $invoice): void
    {
        $whole = clone $invoice;
        foreach ($this->items as $item) {
            if ($item->invoice === $invoice) {
                $this->removeItem($item);
            }
        }
        unset($this->invoices[$invoice->id]);
        $invoice->isDeleted = true;
        $whole->status = 'deleted'; // Checked in Stripe test mode on 2026-12-28.
        $this->events->record('invoice.deleted', $whole);
    }

    public function keepPreview(KeptPreview $preview): void
    {
        $this->previews[$preview->id] = $preview;
    }

    public function preview(string $id, ?string $account): ?KeptPreview
    {
        $preview = $this->previews[$id] ?? null;

        return $preview?->account === $account ? $preview : null;
    }

    public function removePreview(KeptPreview $preview): void
    {
        unset($this->previews[$preview->id]);
    }

    public function item(string $id, ?string $account): ?InvoiceItem
    {
        $item = $this->items[$id] ?? null;

        return $item?->account === $account ? $item : null;
    }

    /** @return array<string, InvoiceItem> By ID, oldest first. */
    public function items(?string $account): array
    {
        return array_filter($this->items, fn (InvoiceItem $item): bool => $item->account === $account);
    }

    /** @return list<InvoiceItem> What the next invoice of a subscription bills besides its period, oldest first. */
    public function waitingFor(Subscription $subscription): array
    {
        return array_values(array_filter($this->items, fn (InvoiceItem $item): bool => $item->invoice === null
            && $item->customer === $subscription->customer
            && $item->price->currency === $subscription->currency
            && ($item->subscription === null || $item->subscription->id === $subscription->id)));
    }

    /**
     * What the next invoice of a customer, or of one of their subscriptions, can take along.
     *
     * @return list<InvoiceItem>
     */
    public function waitingOf(Customer $customer, ?Subscription $subscription, string $currency): array
    {
        return array_values(array_filter($this->items($customer->account), fn (InvoiceItem $item): bool => $item->invoice === null
            && $item->customer === $customer->id
            && $item->price->currency === $currency
            && ($subscription === null || $item->subscription === null || $item->subscription === $subscription))); // Checked in Stripe test mode on 2026-12-28.
    }

    /** Which subscription an item belongs to. */
    public function subscriptionWith(string $item, ?string $account): ?Subscription
    {
        foreach ($this->subscriptions($account) as $subscription) {
            if (in_array($item, array_column($subscription->items, 'id'), true)) {
                return $subscription;
            }
        }

        return null;
    }

    /** The first thing that a customer is billed for decides which currency is theirs. */
    public function useCurrency(Customer $customer, string $currency): void
    {
        $before = clone $customer;
        $customer->currency ??= $currency;
        $this->events->changed('customer.updated', $before, $customer);
    }

    /**
     * What an invoice uses of the balance of the customer. An invoice that is too small to charge uses all of it, and leaves the sum for the next
     * one. The transactions come from Stripe test mode, checked on 2026-12-29.
     *
     * @link https://docs.stripe.com/billing/customer/balance
     * @link https://docs.stripe.com/api/customer_balance_transactions/object#customer_balance_transaction_object-type
     */
    public function applyBalance(Invoice $invoice, bool $endsDebt = false): void
    {
        $left = $invoice->carriedOver();
        $used = $invoice->balanceChange() - $left;
        if ($left === 0 || $invoice->reason === 'manual' || $invoice->subscription?->isClassic() !== false) {
            $this->moveBalance($invoice, ['applied_to_invoice' => $used, 'invoice_too_small' => $left], endsDebt: $endsDebt);

            return;
        }
        // With the flexible billing mode, an invoice that is made at once has a single transaction, and Stripe sends its event twice.
        if ($invoice->reason === 'subscription_cycle') {
            $this->moveBalance($invoice, ['invoice_too_small' => $left, 'applied_to_invoice' => $used]);
        } else {
            $this->moveBalance($invoice, ['invoice_too_small' => $left + $used], isToldTwice: ! $invoice->isPaidInCheckout);
        }
    }

    /** @link https://docs.stripe.com/invoicing/partial-payments#prevent-invoice-overpayment */
    public function overpay(Invoice $invoice, int $amount): WebhookEvent
    {
        $this->moveBalance($invoice, ['invoice_overpaid' => -$amount]);
        $before = clone $invoice;
        $invoice->overpaid += $amount;
        $this->events->changed('invoice.updated', $before, $invoice);

        return $this->events->record('invoice.overpaid', $invoice);
    }

    /** @param  array<'applied_to_invoice'|'invoice_overpaid'|'invoice_too_small'|'unapplied_from_invoice', int>  $amounts  By type. */
    private function moveBalance(Invoice $invoice, array $amounts, bool $isToldTwice = false, bool $endsDebt = false): void
    {
        $before = clone $invoice->customer;
        $invoice->customer->isDelinquent = $invoice->customer->isDelinquent && ! $endsDebt;
        foreach (array_filter($amounts) as $type => $amount) {
            $invoice->customer->addToBalance($amount, $invoice->currency, $type, $invoice);
        }
        $this->events->changed('customer.updated', $before, $invoice->customer);
        if ($isToldTwice) {
            $this->events->changed('customer.updated', $before, $invoice->customer);
        }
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

    public function invoiceAnywhere(string $id): ?Invoice
    {
        return $this->invoices[$id] ?? null;
    }

    /** @return array<string, Subscription> By ID, oldest first. */
    public function subscriptions(?string $account): array
    {
        return array_filter($this->subscriptions, fn (Subscription $subscription): bool => $subscription->account === $account);
    }

    /**
     * The subscription of the customer whose period ends first. Another invoice shows its period too. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/invoices/object#invoice_object-period_end
     */
    public function nextToRenew(Customer $customer): ?Subscription
    {
        $next = null;
        foreach ($this->subscriptions($customer->account) as $subscription) {
            if ($subscription->customer === $customer->id && ! $subscription->hasEnded() && ($next === null || $subscription->periodEnd < $next->periodEnd)) {
                $next = $subscription;
            }
        }

        return $next;
    }

    /** @return array<string, Invoice> By ID, oldest first. */
    public function invoices(?string $account): array
    {
        return array_filter($this->invoices, fn (Invoice $invoice): bool => $invoice->account === $account);
    }

    /** @return array<string, Subscription> Those of every account, oldest first. */
    public function allSubscriptions(): array
    {
        return $this->subscriptions;
    }

    /** @return array<string, Invoice> Those of every account, oldest first. */
    public function allInvoices(): array
    {
        return $this->invoices;
    }

    /** @return array<string, Record> By ID, oldest first. */
    public function invoicePayments(?string $account): array
    {
        $payments = [];
        foreach ($this->invoices($account) as $invoice) {
            foreach (array_reverse($invoice->paidWith()) as $payment) {
                $payments[$payment->id] = $payment;
            }
        }

        return $payments;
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
        } elseif ($payment->status === 'processing') {
            $invoice->await();
            $this->startWithDebit($invoice);
            if ($invoice->isWaitingInCheckout) { // Stripe tells of it in two steps then. Checked in Stripe test mode on 2026-12-29.
                $count = $invoice->attemptCount;
                $invoice->attemptCount = $before->attemptCount;
                $this->events->changed('invoice.updated', $before, $invoice);
                $before = clone $invoice;
                $invoice->attemptCount = $count;
            }
            $this->events->changed('invoice.updated', $before, $invoice);
        } elseif ($payment->status === 'requires_payment_method' && $invoice->isAwaited) {
            $this->debitFailed($invoice, $before);
        } elseif ($payment->status === 'requires_payment_method') {
            $invoice->fail();
            $this->events->record('invoice.payment_failed', $invoice);
            $this->events->changed('invoice.updated', $before, $invoice);
            $this->markDelinquent($invoice, true);
            $this->attemptFailed($invoice);
            if (! $invoice->isFirst() && $invoice->isCollecting && $invoice->nextAttemptAt === null) {
                $this->planNextAttempt($invoice); // The customer did not authenticate the payment, so Stripe goes on trying.
            }
        } elseif ($payment->status === 'requires_action') {
            $this->waitForCustomer($invoice, $before);
        }
    }

    /** A subscription does not wait for the money of a bank debit. Checked in Stripe test mode on 2026-12-29. */
    private function startWithDebit(Invoice $invoice): void
    {
        $subscription = $invoice->subscription;
        if ($subscription?->status !== 'incomplete' || $subscription->latestInvoice !== $invoice) {
            return;
        }
        $previous = clone $subscription;
        $subscription->status = 'active';
        $this->keepCard($subscription, $invoice->payment);
        $this->events->changed('customer.subscription.updated', $previous, $subscription);
    }

    /**
     * The money of a bank debit did not come, days after the invoice was due. Stripe tries again when it collects the invoice by itself.
     * Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/billing/subscriptions/bacs-debit
     */
    private function debitFailed(Invoice $invoice, Invoice $before): void
    {
        $invoice->fail();
        $invoice->attemptCount = $before->attemptCount; // It counted when the debit began.
        $subscription = $invoice->subscription;
        if ($subscription?->status === 'active') {
            $previous = clone $subscription;
            $subscription->status = 'past_due';
            $this->events->changed('customer.subscription.updated', $previous, $subscription);
        }
        $this->markDelinquent($invoice, true);
        if ($invoice->isCollecting) {
            $invoice->planNextAttempt($this->retries);
        }
        $this->events->changed('invoice.updated', $before, $invoice);
        $this->events->record('invoice.payment_failed', $invoice);
    }

    /** Nothing else can happen to an invoice while the money for it is on its way. Checked in Stripe test mode on 2026-12-29. */
    public static function ensureNotAwaited(Invoice $invoice, ?string $param = null): void
    {
        if ($invoice->isAwaited) {
            throw StripeError::billingRule("The invoice {$invoice->id} has a payment that is still processing. Wait until that has succeeded or failed.", $param);
        }
    }

    /** An invoice was paid, whoever tried. Only the latest one brings its subscription back. */
    public function settled(Invoice $invoice, Invoice $before): void
    {
        $this->events->changed('invoice.updated', $before, $invoice);
        if ($before->isDraft() && $invoice->reason === 'manual' && ! $invoice->isApart) { // Renewals tells of the other one.
            $this->events->record('invoice.finalized', $invoice);
        }
        $this->events->record('invoice.paid', $invoice);
        if ($invoice->isPaidElsewhere) {
            $this->cancelPayment($invoice);
        } else {
            $this->events->record('invoice.payment_succeeded', $invoice);
        }
        $this->bringBack($invoice);
    }

    /**
     * A payment that was made apart from the invoice pays all or a part of it, or will do so once it succeeds.
     *
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/invoicing/partial-payments
     */
    public function attach(Invoice $invoice, PaymentIntent|Record $payment): void
    {
        $before = clone $invoice;
        $attachment = InvoiceAttachment::of($payment, $payment instanceof Record ? $payment->number('_requested') : $payment->amount, $invoice->now());
        $invoice->attach($attachment);
        if ($payment instanceof PaymentIntent) {
            if ($payment->status === 'succeeded') {
                $this->paidApart($invoice, $attachment, $before);
            }

            return;
        }
        match ($payment->text('_state')) {
            'guaranteed' => $this->paidApart($invoice, $attachment, $before),
            'failed' => $this->failedApart($invoice, $before),
            'canceled' => $invoice->changeAttachment($attachment->canceled(null)),
            default => null,
        };
    }

    /** A payment that was attached to an invoice before it was finished has succeeded, or is over. Another try can still follow one that was declined. */
    public function attachedPaymentChanged(PaymentIntent $payment): void
    {
        foreach ($this->attachedTo($payment->id) as [$invoice, $attachment]) {
            if ($attachment->status === 'open' && $payment->status === 'succeeded') {
                $this->paidApart($invoice, $attachment, clone $invoice);
            } elseif ($attachment->status === 'open' && $payment->status === 'canceled') {
                $invoice->changeAttachment($attachment->canceled($payment->canceledAt));
            }
        }
    }

    /** An application reported more about a payment record. That its money is guaranteed since does not pay the invoice. Checked in Stripe test mode on 2026-12-30. */
    public function recordChanged(Record $record): void
    {
        foreach ($this->attachedTo($record->id) as [$invoice, $attachment]) {
            if ($attachment->status === 'open' && $record->text('_state') === 'failed' && $invoice->status === 'open') {
                $this->failedApart($invoice, clone $invoice);
            } elseif ($attachment->status === 'open' && $record->text('_state') === 'canceled') {
                $invoice->changeAttachment($attachment->canceled(null));
            }
        }
    }

    /** @return list<array{Invoice, InvoiceAttachment}> The invoices to which a payment or a payment record is attached. */
    public function attachedTo(string $payment): array
    {
        $all = [];
        foreach ($this->invoices as $invoice) {
            foreach ($invoice->attachments() as $attachment) {
                if ($attachment->payment->id === $payment) {
                    $all[] = [$invoice, $attachment];
                }
            }
        }

        return $all;
    }

    private function paidApart(Invoice $invoice, InvoiceAttachment $attachment, Invoice $before): void
    {
        $payment = $attachment->payment;
        $paidAt = $payment instanceof Record ? $payment->number('_at') : $payment->latestCharge->created ?? $invoice->now();
        if ($invoice->status !== 'open') { // Something else paid it since.
            $invoice->changeAttachment($attachment->paid(0, $paidAt));

            return;
        }
        $invoice->changeAttachment($attachment->paid(min($attachment->amount, $invoice->rest()), $paidAt));
        $rest = $invoice->leaveIfTooSmall(isPartPaid: true);
        if ($invoice->rest() > 0) {
            $invoice->askForRest();
            $this->events->changed('invoice.updated', $before, $invoice);

            return;
        }
        $invoice->pay(isApart: true);
        $this->settled($invoice, $before);
        $this->cancelPayment($invoice);
        $this->moveBalance($invoice, ['invoice_too_small' => $rest]);
    }

    private function failedApart(Invoice $invoice, Invoice $before): void
    {
        $invoice->isAttempted = true;
        $this->events->changed('invoice.updated', $before, $invoice);
        $this->events->record('invoice.payment_failed', $invoice);
    }

    /**
     * A credit note changes what is left to pay. When that is nothing, the invoice is paid. So it is when the rest is too small to charge,
     * which is carried over then. Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/invoicing/integration/programmatic-credit-notes
     */
    public function credit(Invoice $invoice, int $amount, Invoice $before, ?Record $note = null): void
    {
        $returned = $invoice->credit($amount);
        if ($returned > 0 && $note !== null) {
            $note->values['customer_balance_transaction'] ??= $this->creditCustomer($invoice, $returned, $note->id)->id;
        }
        $rest = $invoice->status === 'open' ? $invoice->leaveIfTooSmall() : 0;
        if ($invoice->status !== 'open' || $invoice->rest() > 0) {
            $this->events->changed('invoice.updated', $before, $invoice);

            return;
        }
        $invoice->pay();
        $this->settled($invoice, $before);
        $this->cancelPayment($invoice);
        $this->moveBalance($invoice, ['invoice_too_small' => $rest]);
    }

    public function creditCustomer(Invoice $invoice, int $amount, string $note): CustomerBalanceTransaction
    {
        $before = clone $invoice->customer;
        $transaction = $invoice->customer->addToBalance(-$amount, $invoice->currency, 'credit_note');
        $transaction->creditNote = $note;
        $this->events->changed('customer.updated', $before, $invoice->customer);

        return $transaction;
    }

    /** Nothing is owed for the latest invoice any more, so its subscription goes on. */
    private function bringBack(Invoice $invoice): void
    {
        $subscription = $invoice->subscription;
        if ($subscription === null) {
            $this->markDelinquent($invoice, false);

            return;
        }
        if ($subscription->resumption !== null && $subscription->latestInvoice === $invoice) {
            if ($invoice->status === 'void') {
                $this->dropResumption($subscription);
            } else {
                $previous = clone $subscription;
                $this->endPause($subscription, $invoice, 'active');
                if ($invoice->status === 'uncollectible') { // Stripe tells of the status twice then.
                    $once = clone $subscription;
                    [$once->status, $once->pausedAt, $once->isPausedOnRequest] = [$previous->status, $previous->pausedAt, $previous->isPausedOnRequest];
                    $this->events->changed('customer.subscription.updated', $once, $subscription);
                }
            }
            $this->markDelinquent($invoice, false);

            return;
        }
        if ($subscription->goal !== null && $invoice->status !== 'paid') {
            return; // It can still be paid. Checked in Stripe test mode on 2026-12-28.
        }
        $isLatest = $subscription->latestInvoice === $invoice || ($subscription->status === 'unpaid' && $this->since($invoice) === []) || $this->wasOnlyLate($subscription, $invoice);
        if ($isLatest && $subscription->pendingUpdate !== null) {
            $this->goOn($subscription, $invoice);
        } elseif ($isLatest && in_array($subscription->status, ['past_due', 'unpaid'], true) && $invoice->status === 'void' && $this->isStillUnpaid($invoice)) {
            return;
        } elseif ($isLatest && ! $subscription->hasEnded()) {
            $previous = clone $subscription;
            $subscription->status = in_array($subscription->status, ['incomplete', 'past_due', 'unpaid'], true) ? 'active' : $subscription->status;
            if ($invoice->status === 'paid') {
                $this->keepCard($subscription, $invoice->payment);
            }
            $this->events->changed('customer.subscription.updated', $previous, $subscription);
        }
        $this->markDelinquent($invoice, false);
    }

    /**
     * The invoice with which a paused subscription goes on is settled, or the application tried to collect it. Nothing is owed any more for one
     * that is uncollectible either. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/billing/subscriptions/pause#resume
     *
     * @param  'active'|'past_due'  $status
     */
    private function endPause(Subscription $subscription, Invoice $invoice, string $status): void
    {
        $previous = clone $subscription;
        $subscription->resume($subscription->pendingUpdate['anchor'] ?? null);
        $subscription->status = $status;
        $subscription->wasBilledWith($invoice);
        $this->events->changed('customer.subscription.updated', $previous, $subscription);
        $this->events->record('customer.subscription.resumed', $subscription);
        $this->events->record('customer.subscription.pending_update_applied', $subscription);
    }

    private function dropResumption(Subscription $subscription): void
    {
        $subscription->pendingUpdate = $subscription->resumption = null;
        $this->events->record('customer.subscription.pending_update_expired', $subscription);
    }

    /** The application tried to collect the invoice with which a paused subscription goes on, and that failed. */
    public function attemptFailed(Invoice $invoice): void
    {
        $subscription = $invoice->subscription;
        if ($subscription?->resumption !== null && $subscription->resumesOnAttempt && $subscription->latestInvoice === $invoice) {
            $this->endPause($subscription, $invoice, 'past_due');
        }
    }

    /** @return list<Invoice> Those that the same subscription got after this one, without the voided ones. */
    private function since(Invoice $invoice): array
    {
        $all = array_values(array_filter($this->invoices, fn (Invoice $one): bool => $one->subscription === $invoice->subscription));

        return array_values(array_filter(array_slice($all, (int) array_search($invoice, $all, true) + 1), fn (Invoice $one): bool => $one->status !== 'void'));
    }

    /** Whether an older invoice that was sent is paid, and the customer still has time for the latest one. Checked in Stripe test mode on 2026-12-31. */
    private function wasOnlyLate(Subscription $subscription, Invoice $paid): bool
    {
        $latest = $subscription->latestInvoice;

        return $subscription->status === 'past_due' && $paid->overdueSince !== null && $paid->status === 'paid'
            && $latest !== null && $latest->isSent() && ($latest->isDraft() || $latest->overdueSince === null);
    }

    /**
     * Whether an older invoice decides that a subscription stays unpaid when its latest one is voided. The first one from there back that
     * is paid or given up makes it active, and one that Stripe has stopped trying does not. No account with that setting was at hand.
     *
     * @link https://docs.stripe.com/billing/invoices/subscription#void-the-most-recent-invoice-of-a-subscription
     */
    private function isStillUnpaid(Invoice $voided): bool
    {
        foreach (array_reverse($this->invoices) as $invoice) {
            if ($invoice->subscription !== $voided->subscription) {
                continue;
            }
            if ($invoice->status === 'open' && $invoice->attemptCount > 0 && ($invoice->nextAttemptAt === null || $voided->subscription?->status === 'past_due')) {
                return true;
            }
            if (in_array($invoice->status, ['paid', 'uncollectible'], true)) {
                return false;
            }
        }

        return false;
    }

    /** What a paused subscription waited for is paid. The event about that still says trialing. Checked in Stripe test mode on 2026-12-28. */
    private function goOn(Subscription $subscription, Invoice $invoice): void
    {
        if ($invoice->status !== 'paid') {
            return;
        }
        $previous = clone $subscription;
        if ($subscription->goal !== null) {
            $subscription->reachGoal();
            $subscription->wasBilledWith($invoice);
            $this->events->record('customer.subscription.pending_update_applied', $subscription);
            $this->events->changed('customer.subscription.updated', $previous, $subscription);

            return;
        }
        $subscription->resume($subscription->pendingUpdate['anchor'] ?? null);
        $subscription->wasBilledWith($invoice);
        $resumed = clone $subscription;
        $resumed->status = 'trialing';
        $this->events->record('customer.subscription.resumed', $resumed);
        $this->events->record('customer.subscription.pending_update_applied', $subscription);
        $this->events->changed('customer.subscription.updated', $previous, $subscription);
    }

    /**
     * The customer did not pay in time, or the subscription was changed in another way, so it stays as it is.
     *
     * @link https://docs.stripe.com/billing/subscriptions/pending-updates
     */
    public function dropPendingUpdate(Subscription $subscription, bool $isInTime = false): void
    {
        if (! $isInTime) {
            $subscription->moveTo($subscription->pendingUpdate['expires'] ?? $subscription->now());
        }
        $subscription->pendingUpdate = $subscription->goal = $subscription->resumption = null;
        if ($subscription->latestInvoice !== null) {
            $this->void($subscription->latestInvoice);
        }
        $this->events->record('customer.subscription.pending_update_expired', $subscription);
    }

    /** @link https://docs.stripe.com/api/invoices/void */
    public function voidInvoice(Invoice $invoice, ?Invoice $before = null): void
    {
        $before ??= clone $invoice;
        $invoice->void();
        $invoice->customer->credits?->giveBack($invoice);
        $this->events->changed('invoice.updated', $before, $invoice);
        $this->events->record('invoice.voided', $invoice);
        $subscription = $invoice->subscription;
        if ($subscription?->status === 'incomplete' && $subscription->latestInvoice === $invoice) {
            $previous = clone $subscription;
            $subscription->expire();
            $this->events->changed('customer.subscription.updated', $previous, $subscription);
        } elseif ($subscription?->goal !== null && $subscription->latestInvoice === $invoice) {
            $subscription->pendingUpdate = $subscription->goal = null;
            $this->events->record('customer.subscription.pending_update_expired', $subscription);
        } else {
            $this->bringBack($invoice);
        }
        $this->cancelPayment($invoice);
        $this->moveBalance($invoice, ['unapplied_from_invoice' => -$invoice->balanceChange()]);
    }

    /** @link https://docs.stripe.com/api/invoices/mark_uncollectible */
    public function giveUp(Invoice $invoice, ?Invoice $before = null): void
    {
        $before ??= clone $invoice;
        $invoice->giveUp();
        $this->bringBack($invoice);
        $this->events->changed('invoice.updated', $before, $invoice);
        $this->events->record('invoice.marked_uncollectible', $invoice);
    }

    /** @link https://docs.stripe.com/billing/revenue-recovery/smart-retries */
    public function planNextAttempt(Invoice $invoice): void
    {
        $before = clone $invoice;
        $invoice->planNextAttempt($this->retries);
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
        if ($subscription->goal !== null) {
            $this->dropPendingUpdate($subscription, isInTime: true);
        }
        $subscription->reachPeriodEnd();
        $event = $this->events->record('customer.subscription.deleted', $subscription);
        $this->stopCollecting($subscription);
        $this->tellSchedule($subscription);

        return $event;
    }

    /**
     * Its invoices stay open, but Stripe does not try them again.
     *
     * @param  array<string, Invoice>|null  $invoices  All when null.
     */
    public function stopCollecting(Subscription $subscription, ?array $invoices = null): void
    {
        foreach ($invoices ?? $this->invoices as $invoice) {
            if ($invoice->subscription === $subscription && ! $invoice->isAwaited && ($invoice->status === 'open' || ($invoice->isDraft() && $invoice->isCollecting && ! $invoice->isSent()))) {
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

    /** @param  callable(): void|null  $beforeTheEnd  What is billed or credited at the end. */
    public function cancel(Subscription $subscription, ?callable $beforeTheEnd = null): void
    {
        if ($subscription->goal !== null) {
            $this->dropPendingUpdate($subscription, isInTime: true);
        }
        $before = clone $subscription;
        $wasIncomplete = $subscription->status === 'incomplete';
        $made = $this->invoices;
        $subscription->cancelNow();
        if (! $wasIncomplete) {
            if ($beforeTheEnd !== null) {
                $beforeTheEnd();
            }
            $this->events->record('customer.subscription.deleted', $subscription);
            $this->stopCollecting($subscription, $made); // Not what the end itself is billed with.
            $this->tellSchedule($subscription);

            return;
        }
        if ($subscription->latestInvoice !== null) {
            $this->void($subscription->latestInvoice);
        }
        $this->events->changed('customer.subscription.updated', $before, $subscription);
        $this->tellSchedule($subscription);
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
        if (($subscription->saveDefaultPaymentMethod === 'on_subscription' || $subscription->keepsCard) && $card?->customer === $subscription->customer) {
            $subscription->defaultPaymentMethod = $card->id;
        }
    }

    private function void(Invoice $invoice): void
    {
        $before = clone $invoice;
        $invoice->void();
        $invoice->customer->credits?->giveBack($invoice);
        $this->events->changed('invoice.updated', $before, $invoice);
        $this->events->record('invoice.voided', $invoice);
        $this->cancelPayment($invoice);
        $this->moveBalance($invoice, ['unapplied_from_invoice' => -$invoice->balanceChange()]);
    }

    private function cancelPayment(Invoice $invoice): void
    {
        if ($invoice->payment !== null) {
            $invoice->payment->cancel($invoice->isPaidApart() || $invoice->isCredited() ? 'duplicate' : 'void_invoice');
            $this->events->payment($invoice->payment);
        }
    }

    /** Only the invoices of a subscription say this about a customer, and one by acss_debit without its mandate or by a bank account that is a source. Checked in Stripe test mode on 2026-12-28 and 2026-12-30. */
    public function markDelinquent(Invoice $invoice, bool $isDelinquent): void
    {
        if (($invoice->subscription !== null && $invoice->reason !== 'manual') || $invoice->missedMandate || $invoice->hadLegacyDebit) {
            $before = clone $invoice->customer;
            $invoice->customer->isDelinquent = $isDelinquent;
            $this->events->changed('customer.updated', $before, $invoice->customer);
        }
    }
}
