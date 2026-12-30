<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * Payments that use the cash of a customer.
 *
 * Checked in Stripe test mode on 2026-12-28 with British pounds.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/customer-balance/reconciliation
 */
final readonly class BankTransfers implements Endpoints
{
    private const APPLY = 'POST /v1/payment_intents/{id}/apply_customer_balance';

    /** The answer shows no more than what a browser may see. */
    private const SHOWN = [
        'id', 'object', 'allowed_payment_method_types', 'amount', 'amount_details', 'automatic_payment_methods', 'canceled_at', 'cancellation_reason',
        'capture_method', 'client_secret', 'confirmation_method', 'created', 'currency', 'description', 'excluded_payment_method_types',
        'last_payment_error', 'livemode', 'next_action', 'payment_method', 'payment_method_configuration_details', 'payment_method_types',
        'processing', 'receipt_email', 'setup_future_usage', 'shipping', 'status',
    ];

    public function __construct(private CashBalances $cash, private PaymentIntents $payments, private Events $events) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            self::APPLY => $this->apply(...),
            'POST /v1/payment_intents/{id}/cancel' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->payments->cancel(
                $request,
                $id,
                $version,
                fn (PaymentIntent $canceled) => $this->reconcile((string) $canceled->customer, $canceled->currency, $request),
            ),
            CashBalances::FUND => fn (RecordedRequest $request, ApiVersion $version, string $customer): Response => $this->cash->fund(
                $request,
                $version,
                $customer,
                fn (string $currency, ?string $reference, int $amount) => $this->reconcile($customer, $currency, $request, $reference, $amount),
            ),
        ];
    }

    /** @link https://docs.stripe.com/api/payment_intents/apply_customer_balance */
    private function apply(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $payment = $this->payments->named($id, $request->account()) ?? throw StripeError::noSuchPaymentIntent($id);
        $given = Input::read($request, $version, self::APPLY);
        $amount = $given['amount'] ?? null;
        if ($amount !== null && (! is_int($amount) || $amount < 1)) {
            throw StripeError::notAnInteger('amount');
        }
        if ($this->payments->methodOf($payment)?->type() !== PaymentTypes::CASH) {
            throw StripeError::refusedValue('Only a payment with the payment method customer_balance can use the cash of a customer.');
        }
        if (! $payment->waitsFor('display_bank_transfer_instructions')) {
            throw StripeError::rule("This PaymentIntent cannot use the cash of a customer because its status is {$payment->status}.", code: 'payment_intent_unexpected_state');
        }
        if ($amount !== null && ! isset($given['currency'])) {
            throw StripeError::refusedValue('The currency is missing, which has to come with an amount.');
        }
        if (($given['currency'] ?? $payment->currency) !== $payment->currency) {
            throw StripeError::refusedValue("The payment is in {$payment->currency}.");
        }
        $remaining = $payment->amount - $payment->amountFunded;
        $amount ??= $remaining;
        if ($amount > $remaining) {
            throw StripeError::refusedValue("The amount is more than the {$remaining} that the payment still needs.");
        }
        if ($amount > $this->cash->available($payment)) {
            throw StripeError::refusedValue("The amount is more than the {$this->cash->available($payment)} that the customer has with Stripe.");
        }
        $this->fund($payment, $amount);

        return new Response(200, array_intersect_key($payment->toArray($version), array_flip(self::SHOWN)));
    }

    /**
     * Cash that comes in goes to what waits for it, and so does cash that a canceled payment gives back (checked in Stripe test mode on
     * 2026-12-29). First to the invoice or payment that the reference of the transfer names, then to a group that needs exactly what there is,
     * then to invoices that it covers, and then to payments, also in part. Checked in Stripe test mode on 2026-12-30, except in yen.
     *
     * @param  string|null  $reference  What the customer wrote on the transfer.
     * @param  int  $transferred  How much they sent.
     */
    private function reconcile(string $customer, string $currency, RecordedRequest $request, ?string $reference = null, int $transferred = 0): void
    {
        if (! $this->cash->isAutomatic($customer, $request->account())) {
            return;
        }
        $waiting = fn (): array => $this->waiting($customer, $currency, $request->account());
        foreach ($reference === null || $currency === 'jpy' ? [] : $waiting() as $payment) {
            $needed = $payment->amount - $payment->amountFunded;
            $most = min($transferred, $this->cash->available($payment));
            if (self::isInvoice($payment) ? $payment->invoice?->number === $reference && $needed <= $most : $this->cash->reference($payment) === $reference) {
                $this->give($payment, min($needed, $most));

                break;
            }
        }
        $group = ($left = $waiting()) === [] ? [] : self::exactly($this->cash->available($left[0]), $left);
        $group = array_filter($this->payments->all($request->account()), fn (PaymentIntent $payment): bool => in_array($payment, $group, true)); // Oldest first.
        foreach ($group === [] ? $left : $group as $payment) {
            $available = $this->cash->available($payment);
            $needed = $payment->amount - $payment->amountFunded;
            if ($available > 0 && (! self::isInvoice($payment) || $needed <= $available)) {
                $this->give($payment, min($needed, $available));
            }
        }
    }

    /**
     * What waits for cash, in the order in which Stripe pays it: invoices by their due date, and then payments from the oldest on. In yen, the
     * time when they were finalised or confirmed counts.
     *
     * @return list<PaymentIntent>
     */
    private function waiting(string $customer, string $currency, ?string $account): array
    {
        $isLate = fn (?Invoice $invoice): bool => $invoice?->dueDate !== null && $invoice->dueDate < $this->cash->now($customer, $account) - 365 * 86400;
        $waiting = array_values(array_filter(
            $this->payments->all($account),
            fn (PaymentIntent $payment): bool => $payment->customer === $customer && $payment->currency === $currency
                && ($payment->waitsFor('display_bank_transfer_instructions') || (PaymentIntents::waitsForCash($payment) && ! $isLate($payment->invoice))),
        ));
        $age = fn (PaymentIntent $payment): array => self::isInvoice($payment)
            ? [0, $currency === 'jpy' ? $payment->created : $payment->invoice->dueDate ?? PHP_INT_MAX]
            : [1, $currency === 'jpy' ? $payment->waitsSince ?? $payment->created : $payment->created];
        usort($waiting, fn (PaymentIntent $one, PaymentIntent $other): int => $age($one) <=> $age($other));

        return $waiting;
    }

    /** An invoice that the customer has not chosen a way to pay for yet. It is only paid whole. */
    private static function isInvoice(PaymentIntent $payment): bool
    {
        return $payment->invoice !== null && $payment->nextAction === null;
    }

    /**
     * "We search for a group of between one and five invoices and PaymentIntents awaiting the exact amount": the smallest, then the one with the
     * most invoices, then the one with the oldest payments.
     *
     * @link https://docs.stripe.com/payments/customer-balance/reconciliation#automatic-cash-reconciliation
     *
     * @param  list<PaymentIntent>  $waiting
     * @return list<PaymentIntent>
     */
    private static function exactly(int $amount, array $waiting): array
    {
        for ($size = 1; $size <= min(5, count($waiting)); $size++) {
            $best = [];
            $mostInvoices = -1;
            foreach (self::groups($amount, $waiting, $size) as $group) {
                $invoices = count(array_filter($group, self::isInvoice(...)));
                if ($invoices > $mostInvoices) {
                    [$best, $mostInvoices] = [$group, $invoices];
                }
            }
            if ($best !== []) {
                return $best;
            }
        }

        return [];
    }

    /**
     * @param  list<PaymentIntent>  $waiting
     * @return iterable<list<PaymentIntent>> Those that need the amount together, with the oldest first.
     */
    private static function groups(int $amount, array $waiting, int $size, int $from = 0): iterable
    {
        for ($place = $from; $place < count($waiting); $place++) {
            $left = $amount - $waiting[$place]->amount + $waiting[$place]->amountFunded;
            if ($size === 1) {
                if ($left === 0) {
                    yield [$waiting[$place]];
                }
            } elseif ($left > 0) {
                foreach (self::groups($left, $waiting, $size - 1, $place + 1) as $others) {
                    yield [$waiting[$place], ...$others];
                }
            }
        }
    }

    private function give(PaymentIntent $payment, int $amount): void
    {
        if ($payment->invoice !== null && self::isInvoice($payment)) {
            $this->payments->payFromCash($payment->invoice);
        } else {
            $this->fund($payment, $amount, isByStripe: true); // Its events name this request too. Checked in Stripe test mode on 2026-12-28.
        }
    }

    /** Stripe sends no payment_intent.requires_action when it uses the money by itself. */
    private function fund(PaymentIntent $payment, int $amount, bool $isByStripe = false): void
    {
        $this->payments->useCash($payment, $amount);
        if ($payment->status === 'requires_action') {
            $this->events->record('payment_intent.partially_funded', $payment);
        }
        if ($payment->status !== 'requires_action' || ! $isByStripe) {
            $this->payments->announce($payment);
        }
    }
}
