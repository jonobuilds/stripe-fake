<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Ends a payment that is processing, as happens days later with a bank debit.
 *
 * @link https://docs.stripe.com/payments/payment-intents/verifying-status
 */
final readonly class LastPayment
{
    /** @internal */
    public function __construct(private PaymentIntents $payments, private Events $events, private Checkout $checkout, private ?string $id = null) {}

    /**
     * The money arrives, and counts as captured from now on.
     *
     * @return WebhookEvent payment_intent.succeeded
     */
    public function settles(): WebhookEvent
    {
        $payment = $this->processing();
        $account = $this->payments->cardOf($payment);
        if (TestBankAccounts::isKnown($account) && ! TestBankAccounts::pays($account)) {
            throw new StripeFakeException("Stripe never gets money from {$account}. Use failsToSettle(), or another test account.");
        }
        $payment->processingSince === null ? $this->payments->take($payment) : $this->payments->succeed($payment);
        $this->payments->announce($payment);
        $this->checkout->paymentEnded($payment);

        return $this->events->last('payment_intent.succeeded');
    }

    /**
     * No money arrives, and the payment needs a new payment method. The error is that of the test account. An account that would pay
     * has too little money.
     *
     * @link https://docs.stripe.com/error-codes#payment-intent-payment-attempt-failed
     *
     * @return WebhookEvent payment_intent.payment_failed
     */
    public function failsToSettle(): WebhookEvent
    {
        $payment = $this->processing();
        $this->payments->failToSettle($payment);
        $this->payments->announce($payment);
        $this->checkout->paymentEnded($payment);

        return $this->events->last('payment_intent.payment_failed');
    }

    private function processing(): PaymentIntent
    {
        $payment = $this->id === null
            ? $this->payments->lastAttempted ?? throw new StripeFakeException('No payment has been attempted in this test.')
            : $this->payments->onAnyAccount($this->id) ?? throw new StripeFakeException("There is no payment '{$this->id}' in this test.");

        if (TestBankAccounts::isEndless($this->payments->cardOf($payment))) {
            throw new StripeFakeException("A payment from {$this->payments->cardOf($payment)} stays processing until it is canceled. Use another test account.");
        }

        return $payment->status === 'processing'
            ? $payment
            : throw new StripeFakeException("The payment {$payment->id} is not processing. Its status is {$payment->status}.");
    }
}
