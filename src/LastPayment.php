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
    public function __construct(private PaymentIntents $payments, private Events $events) {}

    /**
     * The money arrives, and counts as captured from now on.
     *
     * @return WebhookEvent payment_intent.succeeded
     */
    public function settles(): WebhookEvent
    {
        $payment = $this->processing();
        $this->payments->take($payment);
        $this->events->charge($payment);

        return $this->events->record('payment_intent.succeeded', $payment);
    }

    /**
     * No money arrives, and the payment needs a new payment method.
     *
     * @link https://docs.stripe.com/error-codes#payment-intent-payment-attempt-failed
     *
     * @return WebhookEvent payment_intent.payment_failed
     */
    public function failsToSettle(): WebhookEvent
    {
        $payment = $this->processing();
        $payment->fail([
            'type' => 'invalid_request_error',
            'code' => 'payment_intent_payment_attempt_failed',
            'message' => 'The payment attempt failed.',
        ]);

        return $this->events->record('payment_intent.payment_failed', $payment);
    }

    private function processing(): PaymentIntent
    {
        $payment = $this->payments->lastAttempted ?? throw new StripeFakeException('No payment has been attempted in this test.');

        return $payment->status === 'processing'
            ? $payment
            : throw new StripeFakeException("The last payment, {$payment->id}, is not processing. Its status is {$payment->status}.");
    }
}
