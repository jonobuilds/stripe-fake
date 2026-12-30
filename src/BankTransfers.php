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
                fn (string $currency) => $this->reconcile($customer, $currency, $request),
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
     * Cash that comes in goes to the payment that waits for it, and so does cash that a canceled payment gives back (checked in Stripe test
     * mode on 2026-12-29). When several wait, Stripe follows a long list of rules, which the fake
     * does not have.
     */
    private function reconcile(string $customer, string $currency, RecordedRequest $request): void
    {
        if (! $this->cash->isAutomatic($customer, $request->account())) {
            return;
        }
        $waiting = array_values(array_filter(
            $this->payments->all($request->account()),
            fn (PaymentIntent $payment): bool => $payment->customer === $customer && $payment->currency === $currency && ($payment->waitsFor('display_bank_transfer_instructions') || PaymentIntents::waitsForCash($payment)),
        ));
        if (count($waiting) > 1) {
            throw Exceptions\UnsupportedRequest::detail($request->method, $request->path, 'cash of a customer while several payments wait for it (set cash_balance[settings][reconciliation_mode]=manual for the customer and choose the payment with applyCustomerBalance())');
        }
        foreach ($waiting as $payment) {
            if ($payment->invoice !== null && $payment->nextAction === null) {
                $this->payments->payFromCash($payment->invoice);

                continue;
            }
            $this->fund($payment, min($this->cash->available($payment), $payment->amount - $payment->amountFunded), isByStripe: true); // Its events name this request too. Checked in Stripe test mode on 2026-12-28.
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
