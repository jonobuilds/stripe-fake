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

    /**
     * The payment goes through, including any authentication. With manual capture the money is only held.
     *
     * @param  string|null  $method  How the customer pays: the name of a test card, or a type such as klarna, paypal or link. When null,
     *                               with what the payment has already, or else with a Visa card.
     */
    public function pays(?string $method = null): void
    {
        $payment = $this->startPaying($method);
        $this->ensureNoDebit($payment, 'pays');
        $card = $this->payments->methodOf($payment);
        if ($card?->type() === PaymentTypes::CARD && TestCards::refusal($card->testCard, takesMoney: true) !== null) {
            throw new StripeFakeException("Banks or Stripe always decline a payment with {$card->testCard}. Use declines() for that, or pay with another card, such as pays('pm_card_visa').");
        }
        $this->payments->succeed($payment);
        $this->payments->announce($payment);
    }

    /** @link https://docs.stripe.com/declines/codes */
    public function declines(string $declineCode = 'generic_decline'): void
    {
        CardDecline::ensureSupported($declineCode);

        $payment = $this->startPaying(null);
        $type = $this->typeOf($payment);
        if ($type !== PaymentTypes::CARD) {
            throw new StripeFakeException("The payment {$this->id} is by {$type}, which has no decline codes. Use leaves() and then failsAuthentication().");
        }
        $this->payments->decline($payment, $declineCode);
        $this->payments->announce($payment);
    }

    /**
     * The bank asks for authentication and the customer closes the page. The payment stays at requires_action.
     *
     * @param  string|null  $method  As for pays().
     */
    public function leaves(?string $method = null): void
    {
        if ($this->payment()->status !== 'requires_action') {
            $payment = $this->startPaying($method);
            $this->ensureNoDebit($payment, 'leaves');
            $type = $this->typeOf($payment);
            $payment->requireAction(null, RedirectMethods::isKnown($type) ? NextAction::leave($type, $payment->id, null, $payment->types->wantedFor($type)) : null);
            $this->payments->announce($payment);
        }
    }

    /**
     * The customer pays by a method such as a bank debit, which takes days. See StripeFake::lastPayment().
     *
     * @param  string|null  $account  The name of a test account, such as pm_bacsDebit_success. When null, one that fits a payment which
     *                                takes a single kind of bank debit, or else a card.
     */
    public function staysProcessing(?string $account = null): void
    {
        $payment = $this->payment();
        $type = $payment->types->of($this->payments->methodOf($payment));
        $payment = $this->startPaying($account ?? ($payment->paymentMethod === null ? TestBankAccounts::SUCCESS[$type] ?? null : null));
        $method = $this->payments->methodOf($payment);
        if ($method?->isUnverified() === true) {
            throw new StripeFakeException("The account {$method->testCard} waits for microdeposits first. Confirm the payment through stripe-php, or use pm_usBankAccount_success.");
        }
        $type = $this->typeOf($payment);
        if (RedirectMethods::isKnown($type)) {
            throw new StripeFakeException("stripe-fake does not support staysProcessing() with {$type}. Use pays() or leaves().");
        }
        if ($payment->captureFor($type) === 'manual') {
            throw new StripeFakeException('stripe-fake does not support staysProcessing() with manual capture.');
        }
        if ($payment->invoice !== null && ! PaymentTypes::isDebit($type)) {
            throw new StripeFakeException('stripe-fake does not support staysProcessing() with the payment of a subscription by card. Name a test account, such as pm_bacsDebit_success.');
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
        $payment->isAuthenticated = true;
        if ($payment->confirmationMethod === 'manual') {
            $payment->nextAction = null;
            $payment->status = 'requires_confirmation';
        } else {
            $this->payments->authenticated($payment);
        }
        $this->payments->announce($payment);
    }

    /**
     * @link https://docs.stripe.com/payments/3d-secure/authentication-flow
     * @link https://docs.stripe.com/error-codes#payment-intent-authentication-failure Klarna, PayPal and the like can have another code.
     */
    public function failsAuthentication(): void
    {
        $payment = $this->waitingForAuthentication();
        if (RedirectMethods::isKnown($this->typeOf($payment))) {
            $this->payments->refuse($payment);
        } else {
            $payment->fail([
                'type' => 'invalid_request_error',
                'code' => 'payment_intent_authentication_failure',
                'message' => 'The provided PaymentMethod has failed authentication. You can provide payment_method_data or a new PaymentMethod to attempt to fulfill this PaymentIntent again.',
            ], $this->payments->methodOf($payment));
        }
        $this->payments->announce($payment);
    }

    private function typeOf(PaymentIntent $payment): string
    {
        return $this->payments->methodOf($payment)?->type() ?? PaymentTypes::CARD;
    }

    private function ensureNoDebit(PaymentIntent $payment, string $call): void
    {
        $type = $this->typeOf($payment);
        if (PaymentTypes::isDebit($type)) {
            throw new StripeFakeException("The payment {$this->id} is by {$type}, whose money takes days. Use staysProcessing() instead of {$call}(), and then lastPayment()->settles() or lastPayment()->failsToSettle().");
        }
    }

    private function startPaying(?string $method): PaymentIntent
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
        if ($payment->sharedToken !== null) {
            throw new StripeFakeException("The payment {$this->id} was tried with a shared payment token, so only a server can confirm it, with the same token.");
        }
        $payment->mandate = null;
        $payment->acceptance = Mandate::accepted(Clock::now());
        $type = $payment->types->of($this->payments->methodOf($payment));
        if ($method === null && $payment->paymentMethod === null && RedirectMethods::isKnown($type)) {
            $method = $type; // The only way to pay, or the first one.
        }
        if ($method !== null && ! TestCards::isKnown($method) && ! TestBankAccounts::isNamed($method) && ! RedirectMethods::isKnown($method)) {
            throw new StripeFakeException("'{$method}' is no way to pay that browser() knows. Use the name of a test card or a test account, or one of: ".implode(', ', RedirectMethods::types()).'.');
        }
        if ($type === PaymentTypes::CASH) {
            throw new StripeFakeException("The payment {$this->id} is by {$type}. Confirm it through stripe-php, and use testHelpers->customers->fundCashBalance().");
        }
        $chosen = $method ?? $type;
        if ($payment->usageFor($chosen) !== null && RedirectMethods::isKnown($chosen) && ! in_array($payment->usageFor($chosen), RedirectMethods::usages($chosen), true)) {
            throw new StripeFakeException("The payment {$this->id} saves the payment method for {$payment->usageFor($chosen)}, and ".(RedirectMethods::isUnknown($chosen, $payment->usageFor($chosen)) ? "stripe-fake does not support that for {$chosen}." : "Stripe cannot do that for {$chosen}."));
        }
        if (RedirectMethods::isRefused($chosen)) {
            throw new StripeFakeException("Stripe has discontinued {$chosen}, so the customer cannot pay with it any more.");
        }
        if (($payment->automaticPaymentMethods['allow_redirects'] ?? null) === 'never' && RedirectMethods::isKnown($chosen) && $chosen !== RedirectMethods::LINK && RedirectMethods::needsReturnUrl($chosen)) {
            throw new StripeFakeException("The customer cannot pay {$this->id} with {$chosen}, which sends them to another page, because the payment has automatic_payment_methods[allow_redirects]=never.");
        }
        $limit = RedirectMethods::outsideLimits($chosen, $payment->amount, $payment->currency);
        if ($limit !== null) {
            throw new StripeFakeException("The customer cannot pay {$this->id} with {$chosen}. {$limit->getMessage()}");
        }
        try {
            $this->payments->useMethod($payment, $method);
        } catch (StripeError $error) {
            throw new StripeFakeException("The customer cannot pay {$this->id} with {$method}. {$error->getMessage()}", previous: $error);
        }

        return $payment;
    }

    private function waitingForAuthentication(): PaymentIntent
    {
        $payment = $this->payment();
        $type = $this->typeOf($payment);
        if ($payment->status === 'requires_action' && $type !== PaymentTypes::CARD && ! RedirectMethods::isKnown($type)) {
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
