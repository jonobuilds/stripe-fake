<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * The customer proves that a bank account is theirs with the money that Stripe sent to it.
 *
 * Checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/ach-direct-debit/accept-a-payment#test-microdeposits
 */
final readonly class Microdeposits implements Endpoints
{
    private const PAYMENT = 'POST /v1/payment_intents/{id}/verify_microdeposits';

    private const SETUP = 'POST /v1/setup_intents/{id}/verify_microdeposits';

    private const RIGHT = ['32,45', 'SM11AA'];

    private const TOO_OFTEN = ['10,11', 'SM33CC'];

    private const TOO_LATE = ['40,41', 'SM44DD'];

    /** @link https://docs.stripe.com/payments/ach-direct-debit/accept-a-payment#microdeposit-verification-failure */
    private const ATTEMPTS = 10;

    /** @link https://docs.stripe.com/payments/acss-debit/accept-a-payment?payment-ui=direct-api#web-verify-with-microdeposits "three failed verification attempts" */
    private const ATTEMPTS_IN_CANADA = 3;

    public function __construct(private PaymentIntents $payments, private SetupIntents $setups, private Vault $vault, private Checkout $checkout) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            self::PAYMENT => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->verify(
                $request, $version, self::PAYMENT, $this->payments->named($id, $request->account()) ?? throw StripeError::noSuchPaymentIntent($id),
            ),
            self::SETUP => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->verify(
                $request, $version, self::SETUP, $this->setups->named($id, $request->account()) ?? throw StripeError::noSuchSetupIntent($id),
            ),
        ];
    }

    /**
     * @link https://docs.stripe.com/api/payment_intents/verify_microdeposits
     * @link https://docs.stripe.com/api/setup_intents/verify_microdeposits
     */
    private function verify(RecordedRequest $request, ApiVersion $version, string $endpoint, PaymentIntent|SetupIntent $intent): Response
    {
        try {
            $proof = $this->proof(Input::read($request, $version, $endpoint), $request);
        } catch (StripeError $error) {
            throw $error->about($intent, $version);
        }
        if ($intent->status !== 'requires_action' || ($intent->nextAction['type'] ?? null) !== 'verify_with_microdeposits') {
            $message = "The microdeposits cannot be verified because the status is {$intent->status}.";

            throw $intent instanceof PaymentIntent ? StripeError::unexpectedState($intent, $version, $message) : StripeError::rule($message, code: 'intent_invalid_state')->about($intent, $version);
        }
        $isInCanada = $this->isInCanada($intent);
        if ($proof === null) {
            throw StripeError::missingParameter($isInCanada ? 'amounts' : 'descriptor_code')->about($intent, $version);
        }
        if ($isInCanada && isset($request->params['descriptor_code'])) {
            throw Exceptions\UnsupportedRequest::detail($request->method, $request->path, 'the descriptor_code of an account in Canada, whose microdeposits have amounts only,');
        }
        if (in_array($proof, self::RIGHT, true)) {
            $this->accept($intent);
        } elseif (in_array($proof, self::TOO_LATE, true) && ! $isInCanada) {
            $this->fail($intent, $intent instanceof PaymentIntent ? 'payment_intent_payment_attempt_expired' : 'setup_intent_setup_attempt_expired', 'Nobody confirmed the microdeposits in time.');
        } else {
            $this->refuse($intent, $version, isLast: in_array($proof, self::TOO_OFTEN, true));
        }

        return new Response(200, $intent->toArray($version));
    }

    /**
     * The amounts in either order, or the code.
     *
     * @param  array<string, mixed>  $given
     */
    private function proof(array $given, RecordedRequest $request): ?string
    {
        if (isset($given['client_secret'])) {
            throw Exceptions\UnsupportedRequest::detail($request->method, $request->path, 'the client_secret parameter, which a browser sends,');
        }
        $amounts = $given['amounts'] ?? null;
        $code = $given['descriptor_code'] ?? null;
        if ($amounts !== null && $code !== null) {
            throw StripeError::rule('Send either the amounts or the descriptor_code.', code: 'parameters_exclusive');
        }
        if (! is_array($amounts)) {
            return is_string($code) ? $code : null;
        }
        if (count($amounts) !== 2) {
            throw StripeError::rule('There are two microdeposits, so the amounts are two numbers.', 'amounts', 'payment_method_microdeposit_verification_amounts_invalid');
        }
        sort($amounts);

        return implode(',', array_filter($amounts, is_int(...)));
    }

    private function accept(PaymentIntent|SetupIntent $intent): void
    {
        $account = $this->vault->card($intent->paymentMethod);
        if ($account !== null) {
            $account->isVerified = true;
        }
        if ($intent instanceof PaymentIntent) {
            $account === null ? $this->payments->process($intent) : $this->payments->debit($intent, $account); // An account can still have a limit.
            $this->payments->announce($intent);
            if ($intent->status === 'requires_payment_method') {
                $this->checkout->paymentEnded($intent);
            }
        } else {
            $this->setups->succeed($intent);
            $this->setups->announce($intent);
        }
    }

    private function refuse(PaymentIntent|SetupIntent $intent, ApiVersion $version, bool $isLast): never
    {
        $isInCanada = $this->isInCanada($intent);
        $left = ($isInCanada ? self::ATTEMPTS_IN_CANADA : self::ATTEMPTS) - ++$intent->wrongMicrodeposits;
        if (! $isLast && $left > 0) {
            throw StripeError::rule("This is not what Stripe sent to the bank account. There are {$left} attempts left.", code: 'payment_method_microdeposit_verification_'.($isInCanada ? 'amounts' : 'descriptor_code').'_mismatch')->about($intent, $version);
        }
        $code = 'payment_method_microdeposit_verification_attempts_exceeded';
        $message = 'You have exceeded the number of allowed verification attempts.';
        $this->fail($intent, $code, $message);

        throw StripeError::rule($message, code: $code)->about($intent, $version);
    }

    private function isInCanada(PaymentIntent|SetupIntent $intent): bool
    {
        return $this->vault->card($intent->paymentMethod)?->type() === PaymentTypes::ACSS;
    }

    private function fail(PaymentIntent|SetupIntent $intent, string $code, string $message): void
    {
        $account = $this->vault->card($intent->paymentMethod);
        $this->vault->wasDeclined($intent->paymentMethod);
        $isExpiredPayment = $code === 'payment_intent_payment_attempt_expired'; // The only one without a decline_code.
        $error = ['type' => 'card_error', 'code' => $code, 'message' => $message, ...($isExpiredPayment ? [] : ['decline_code' => 'generic_decline'])];
        if ($intent instanceof SetupIntent) {
            $intent->fail($error, $account);
            $this->setups->announce($intent);
        } elseif ($account !== null) {
            $intent->decline($error + ['payment_method_type' => $account->type()], $account);
            $this->payments->announce($intent);
            $this->checkout->paymentEnded($intent);
        }
    }
}
