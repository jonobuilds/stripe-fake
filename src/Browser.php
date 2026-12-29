<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * What a customer does with Stripe.js. It happens at once and makes no request from your application,
 * which learns the result when it looks the payment up.
 *
 * @link https://docs.stripe.com/payments/payment-intents/verifying-status
 */
final readonly class Browser
{
    /** @internal */
    public function __construct(private PaymentIntents $payments, private string $id) {}

    /** The payment goes through, including any authentication. With manual capture the money is only held. */
    public function pays(): void
    {
        $payment = $this->startPaying();
        $this->payments->succeed($payment);
        $this->payments->announce($payment);
    }

    /** @link https://docs.stripe.com/declines/codes */
    public function declines(string $declineCode = 'generic_decline'): void
    {
        CardDecline::ensureSupported($declineCode);

        $payment = $this->startPaying();
        $this->payments->decline($payment, $declineCode);
        $this->payments->announce($payment);
    }

    /** The bank asks for authentication and the customer closes the page. The payment stays at requires_action. */
    public function leaves(): void
    {
        if ($this->payment()->status !== 'requires_action') {
            $payment = $this->startPaying();
            $payment->requireAction(null);
            $this->payments->announce($payment);
        }
    }

    /** The customer pays by a method such as a bank debit, which takes days. See StripeFake::lastPayment(). */
    public function staysProcessing(): void
    {
        $payment = $this->startPaying();
        if ($payment->captureMethod === 'manual') {
            throw new StripeFakeException('stripe-fake does not support staysProcessing() with manual capture.');
        }
        if ($payment->invoice !== null) {
            throw new StripeFakeException('stripe-fake does not support staysProcessing() with the payment of a subscription.');
        }
        $this->payments->process($payment);
        $this->payments->announce($payment);
    }

    /**
     * @link https://docs.stripe.com/api/payment_intents/confirm With confirmation_method=manual the payment goes
     * back to requires_confirmation, and your server has to confirm it again.
     */
    public function completesAuthentication(): void
    {
        $payment = $this->waitingForAuthentication();
        if ($payment->confirmationMethod === 'manual') {
            $payment->isAuthenticated = true;
            $payment->nextAction = null;
            $payment->status = 'requires_confirmation';
        } else {
            $this->payments->succeed($payment);
        }
        $this->payments->announce($payment);
    }

    /**
     * @link https://docs.stripe.com/payments/3d-secure/authentication-flow
     * @link https://docs.stripe.com/error-codes#payment-intent-authentication-failure
     */
    public function failsAuthentication(): void
    {
        $payment = $this->waitingForAuthentication();
        $payment->fail([
            'type' => 'invalid_request_error',
            'code' => 'payment_intent_authentication_failure',
            'message' => 'The payment method failed authentication.',
        ]);
        $this->payments->announce($payment);
    }

    private function startPaying(): PaymentIntent
    {
        $payment = $this->payment();
        if ($payment->status === 'requires_action') {
            throw new StripeFakeException("The payment {$this->id} is waiting for authentication. Use completesAuthentication() or failsAuthentication().");
        }
        if (! in_array($payment->status, ['requires_payment_method', 'requires_confirmation'], true)) {
            throw new StripeFakeException("A customer cannot pay {$this->id} because its status is {$payment->status}.");
        }
        if ($payment->confirmationMethod === 'manual') {
            throw new StripeFakeException("A customer cannot pay {$this->id} in the browser because its confirmation_method is manual, so only a server can confirm it.");
        }
        $type = $payment->types->of($this->payments->methodOf($payment));
        if ($type !== PaymentTypes::CARD) {
            throw new StripeFakeException("The payment {$this->id} is by {$type}, and browser() pays by card only. Confirm it through stripe-php, with a test account such as pm_usBankAccount_success.");
        }
        $this->payments->useCard($payment);

        return $payment;
    }

    private function waitingForAuthentication(): PaymentIntent
    {
        $payment = $this->payment();
        $type = $this->payments->methodOf($payment)?->type() ?? PaymentTypes::CARD;
        if ($payment->status === 'requires_action' && $type !== PaymentTypes::CARD) {
            throw new StripeFakeException("The payment {$this->id} is by {$type}, so it waits for money or microdeposits and not for authentication.");
        }

        return $payment->status === 'requires_action'
            ? $payment
            : throw new StripeFakeException("The payment {$this->id} is not waiting for authentication. Its status is {$payment->status}.");
    }

    private function payment(): PaymentIntent
    {
        return $this->payments->onAnyAccount($this->id)
            ?? throw new StripeFakeException("There is no payment '{$this->id}' in this test. Create it through stripe-php first.");
    }
}
