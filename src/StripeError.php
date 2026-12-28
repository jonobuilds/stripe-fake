<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Exception;

/**
 * An error that Stripe itself would answer with. stripe-php turns it into its own exception.
 *
 * The messages are the fake's own wording. Stripe's documentation does not publish most of them.
 *
 * @internal
 */
final class StripeError extends Exception
{
    /**
     * @param  array<string, mixed>  $error
     * @param  array<string, string>  $headers
     */
    private function __construct(
        public readonly int $status,
        public readonly array $error,
        public readonly ErrorStorage $storage = ErrorStorage::NotSaved,
        private readonly array $headers = [],
    ) {
        parent::__construct(is_string($error['message'] ?? null) ? $error['message'] : '');
    }

    public function toResponse(): Response
    {
        return new Response($this->status, ['error' => $this->error], headers: $this->headers);
    }

    /**
     * The code and the header are documented. The type is not, and it cannot be checked without flooding Stripe.
     *
     * @link https://docs.stripe.com/rate-limits#rate-limited-responses
     * @link https://docs.stripe.com/error-codes#rate-limit
     */
    public static function rateLimited(): self
    {
        return new self(429, [
            'type' => 'invalid_request_error',
            'code' => 'rate_limit',
            'message' => 'Too many requests hit the API too quickly.',
        ], headers: ['Stripe-Rate-Limited-Reason' => 'global-rate']);
    }

    /** @link https://docs.stripe.com/error-codes#parameter-missing */
    public static function missingParameter(string $name): self
    {
        return self::invalidRequest(400, 'parameter_missing', "Missing required param: {$name}.", $name);
    }

    /** @link https://docs.stripe.com/error-codes#parameter-unknown */
    public static function unknownParameter(string $name): self
    {
        return self::invalidRequest(400, 'parameter_unknown', "Received unknown parameter: {$name}.", $name);
    }

    /**
     * The changelog promises the code payment_method_types_no_longer_supported, but Stripe test mode sends
     * neither a code nor a param. Checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/changelog/endive/2026-09-30/removes-the-payment-method-types-parameter-from-payment-intents-and-setup-intents
     */
    public static function paymentMethodTypesRemoved(): self
    {
        return self::invalidRequest(400, null, 'This API version no longer accepts payment_method_types.');
    }

    /** @link https://docs.stripe.com/error-codes#parameter-invalid-integer */
    public static function notAnInteger(string $name): self
    {
        return self::invalidRequest(400, 'parameter_invalid_integer', "Invalid integer for {$name}. Amounts are positive integers in the smallest currency unit.", $name);
    }

    /**
     * @link https://docs.stripe.com/error-codes#resource-missing
     * @link https://docs.stripe.com/api/errors 404: the requested resource doesn't exist.
     */
    public static function noSuchPaymentIntent(string $id): self
    {
        return self::invalidRequest(404, 'resource_missing', "No such payment_intent: '{$id}'.", 'intent')->stored(ErrorStorage::Undocumented);
    }

    /** @link https://docs.stripe.com/error-codes#resource-missing */
    public static function noSuchPaymentMethod(string $id, bool $isInPath = false, string $param = 'payment_method'): self
    {
        return self::invalidRequest($isInPath ? 404 : 400, 'resource_missing', "No such PaymentMethod: '{$id}'. The fake knows Stripe's test cards, such as pm_card_visa.", $param)
            ->stored($isInPath ? ErrorStorage::Undocumented : ErrorStorage::NotSaved);
    }

    /** Named by starting_after or ending_before. @link https://docs.stripe.com/error-codes#resource-missing */
    public static function noSuchCardInList(string $id, string $param): self
    {
        return self::invalidRequest(400, 'resource_missing', "No such PaymentMethod: '{$id}'.", $param);
    }

    /**
     * Stripe test mode answers 400 for a deleted customer and 404 for an unknown one, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/error-codes#resource-missing
     */
    public static function noSuchCustomer(string $id, int $status = 404, string $param = 'id'): self
    {
        return self::invalidRequest($status, 'resource_missing', "No such customer: '{$id}'.", $param)->stored(ErrorStorage::Undocumented);
    }

    /** @link https://docs.stripe.com/error-codes#resource-missing */
    public static function noSuchSetupIntent(string $id): self
    {
        return self::invalidRequest(404, 'resource_missing', "No such setupintent: '{$id}'.", 'intent')->stored(ErrorStorage::Undocumented);
    }

    /**
     * "Payment methods attached to other Customers cannot be used with this PaymentIntent." The error is not
     * documented. Stripe test mode sends no code, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/api/payment_intents/create#create_payment_intent-customer
     */
    public static function cardOfAnotherCustomer(string $id, ?string $param = null): self
    {
        return self::invalidRequest(400, null, "The payment method {$id} belongs to another customer.", $param)->stored(ErrorStorage::Undocumented);
    }

    /** Stripe test mode names the param "source", checked on 2026-12-28. */
    public static function missingCardOwner(string $id): self
    {
        return self::invalidRequest(400, 'parameter_missing', "The payment method {$id} belongs to a customer. Send that customer as well.", 'source')
            ->stored(ErrorStorage::Undocumented);
    }

    /**
     * Stripe test mode sends neither a code nor a param, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/payments/save-and-reuse
     */
    public static function cardUsedBefore(string $id): self
    {
        return self::invalidRequest(400, null, "The payment method {$id} was used before without being attached to a customer, so it cannot be used again.")
            ->stored(ErrorStorage::Undocumented);
    }

    /**
     * "once detached, a PaymentMethod can no longer be used for payments or re-attached to a Customer"
     * Stripe test mode sends no code, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/api/payment_methods/detach
     */
    public static function detachedCard(string $id): self
    {
        return self::invalidRequest(400, null, self::detachedCardError($id)['message'])->stored(ErrorStorage::Undocumented);
    }

    /** The card was detached, or its customer deleted, after the SetupIntent was created, which stays as it was. Checked in Stripe test mode on 2026-12-28. */
    public static function detachedCardInSetup(SetupIntent $setup, ApiVersion $version): self
    {
        return self::detachedCard((string) $setup->paymentMethod)->about($setup, $version);
    }

    /** The payment stays as it was, unlike after detaching the card, and a new card does not help. Checked in Stripe test mode on 2026-12-28. */
    public static function customerWasDeleted(PaymentIntent $payment, ApiVersion $version): self
    {
        return self::invalidRequest(400, null, "The customer {$payment->customer} was deleted, so this payment cannot be confirmed.")
            ->about($payment, $version)->stored(ErrorStorage::Undocumented);
    }

    /**
     * Stripe test mode sends no code, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/api/customers/update#update_customer-invoice_settings-default_payment_method
     */
    public static function defaultCardNotAttached(string $id): self
    {
        return self::invalidRequest(400, null, "The payment method {$id} is not attached to this customer, so it cannot be the default.", 'payment_method')
            ->stored(ErrorStorage::Undocumented);
    }

    /** The card was detached after the payment was created. Checked in Stripe test mode on 2026-12-28. */
    public static function detachedBeforePayment(PaymentIntent $payment, ApiVersion $version): self
    {
        return (new self(400, $payment->lastPaymentError ?? []))->about($payment, $version)->stored(ErrorStorage::Undocumented);
    }

    /** @return array{type: string, code: string, message: string} */
    public static function detachedCardError(string $id): array
    {
        return [
            'type' => 'invalid_request_error',
            'code' => 'payment_method_unexpected_state',
            'message' => "The payment method {$id} was detached from its customer, or the customer was deleted, so it cannot be used again.",
        ];
    }

    /**
     * Stripe test mode sends no code, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/api/payment_methods/detach
     */
    public static function notAttached(string $id): self
    {
        return self::invalidRequest(400, null, "The payment method {$id} is not attached to a customer, so it cannot be detached.")->stored(ErrorStorage::Undocumented);
    }

    /**
     * "You can't attach cards that simulate issuer declines to a Customer object."
     * Stripe test mode sends an empty param, checked on 2026-12-28 with generic_decline.
     *
     * @link https://docs.stripe.com/testing
     */
    public static function cannotAttach(string $declineCode): self
    {
        return new self(402, CardDecline::error($declineCode) + ['param' => ''], ErrorStorage::Undocumented);
    }

    /** Stripe test mode names no param here, checked on 2026-12-28. */
    public static function missingCustomerToAttach(): self
    {
        return self::invalidRequest(400, 'parameter_missing', 'A card can only be attached to a customer. Send customer.');
    }

    /** Stripe test mode sends neither a code nor a param, checked on 2026-12-28. */
    public static function futureUsageOffSession(): self
    {
        return self::invalidRequest(400, null, 'setup_future_usage cannot be used together with off_session=true.');
    }

    /** @link https://docs.stripe.com/error-codes#email-invalid */
    public static function invalidEmail(string $email, string $param): self
    {
        return self::invalidRequest(400, 'email_invalid', "Invalid email address: {$email}.", $param);
    }

    /**
     * Stripe reports these as card errors. Checked in Stripe test mode on 2026-12-28.
     *
     * @link https://docs.stripe.com/error-codes#invalid-expiry-month
     *
     * @param  'month'|'year'  $part
     */
    public static function invalidExpiry(string $part): self
    {
        return new self(402, [
            'type' => 'card_error',
            'code' => "invalid_expiry_{$part}",
            'message' => "Your card's expiration {$part} is invalid.",
            'param' => "exp_{$part}",
        ], ErrorStorage::Undocumented);
    }

    /** Stripe test mode sends neither a code nor a param, checked on 2026-12-28. */
    public static function customerOfNewCard(): self
    {
        return self::invalidRequest(400, null, 'A card cannot be attached to a customer while it is created. Create it first and attach it then.');
    }

    /**
     * Stripe test mode sends neither a code nor a param, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/api/payment_methods/update "The payment method must be attached to a customer to be updated."
     */
    public static function cardNotSaved(string $id): self
    {
        return self::invalidRequest(400, null, "The payment method {$id} has to be attached to a customer before it can be updated.")->stored(ErrorStorage::Undocumented);
    }

    /** The card exists, but this customer does not have it. Stripe test mode sends no code, checked on 2026-12-28. */
    public static function notACardOf(string $customer, string $id): self
    {
        return self::invalidRequest(404, null, "The customer {$customer} has no payment method {$id}.", 'customer');
    }

    /** Stripe test mode sends neither a code nor a param, checked on 2026-12-28. */
    public static function setupCustomerIsSet(): self
    {
        return self::invalidRequest(400, null, 'The customer of a SetupIntent cannot change once it is set.')->stored(ErrorStorage::Undocumented);
    }

    /** @link https://docs.stripe.com/error-codes#setup-intent-unexpected-state */
    public static function unexpectedSetupState(SetupIntent $setup, ApiVersion $version, string $message): self
    {
        return self::invalidRequest(400, 'setup_intent_unexpected_state', $message)->about($setup, $version)->stored(ErrorStorage::Saved);
    }

    /** @link https://docs.stripe.com/api/setup_intents/create#create_setup_intent-return_url Only with confirm=true. */
    public static function setupReturnUrlWithoutConfirm(): self
    {
        return self::invalidRequest(400, 'setup_intent_invalid_parameter', 'return_url can only be used on create together with confirm=true.');
    }

    /** @link https://docs.stripe.com/api/setup_intents/object#setup_intent_object-last_setup_error */
    public static function setupDeclined(SetupIntent $setup, ApiVersion $version): self
    {
        return (new self(402, $setup->lastSetupError ?? []))->about($setup, $version)->stored(ErrorStorage::Saved);
    }

    /** @link https://docs.stripe.com/error-codes#payment-intent-unexpected-state */
    public static function unexpectedState(PaymentIntent $payment, ApiVersion $version, string $message, ?string $param = null): self
    {
        return self::invalidRequest(400, 'payment_intent_unexpected_state', $message, $param)
            ->about($payment, $version)->stored(ErrorStorage::Saved);
    }

    /**
     * A second capture is impossible without multicapture. The code comes from Stripe test mode, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/payments/place-a-hold-on-a-payment-method
     */
    public static function alreadyCaptured(PaymentIntent $payment, ApiVersion $version): self
    {
        return self::unexpectedState($payment, $version, 'This PaymentIntent has already been captured.');
    }

    /**
     * The limit is documented. The code comes from Stripe test mode, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/api/payment_intents/capture#capture_payment_intent-amount_to_capture
     */
    public static function captureTooLarge(int $amount, PaymentIntent $payment, ApiVersion $version): self
    {
        return self::invalidRequest(400, 'amount_too_large', "The amount to capture ({$amount}) is greater than the amount that can be captured ({$payment->amountCapturable}).")
            ->about($payment, $version)->stored(ErrorStorage::Saved);
    }

    /** The codes and params differ by kind of mistake in Stripe test mode, checked on 2026-12-28. */
    public static function badCaptureAmount(string $given, PaymentIntent $payment, ApiVersion $version): self
    {
        $error = match (true) {
            $given === '0' => self::notAnInteger('amount'),
            preg_match('/^-[0-9]+$/', $given) === 1 => self::invalidRequest(400, null, 'The amount to capture must be positive.', 'amount_to_capture'),
            default => self::notAnInteger('amount_to_capture'),
        };

        return $error->about($payment, $version);
    }

    /**
     * The documentation offers two codes for an expired authorisation: this one and capture_charge_authorization_expired.
     *
     * @link https://docs.stripe.com/error-codes#charge-expired-for-capture
     */
    public static function authorisationExpired(PaymentIntent $payment, ApiVersion $version): self
    {
        return self::unconfirmed('charge_expired_for_capture', 'This payment cannot be captured because its authorisation has expired.')
            ->about($payment, $version)->stored(ErrorStorage::Saved);
    }

    /**
     * Stripe test mode sends no code with this, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/changelog/2023-08-16/automatic-payment-methods
     */
    public static function missingReturnUrl(): self
    {
        return self::invalidRequest(400, null, 'A return_url is required, because automatic payment methods may redirect the customer. '
            .'Send return_url, or create the PaymentIntent with automatic_payment_methods[allow_redirects]=never.');
    }

    /**
     * The rule is documented. The codes come from Stripe test mode, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/api/payment_intents/create
     */
    public static function onlyWhenConfirming(string $name): self
    {
        return self::invalidRequest(400, $name === 'return_url' ? 'payment_intent_invalid_parameter' : null, "{$name} can only be used on create together with confirm=true.");
    }

    /**
     * @link https://docs.stripe.com/api/errors 402: the parameters were valid but the request failed.
     * @link https://docs.stripe.com/declines/codes
     */
    public static function cardDeclined(PaymentIntent $payment, ApiVersion $version): self
    {
        return (new self(402, $payment->lastPaymentError ?? []))->about($payment, $version)->stored(ErrorStorage::Saved);
    }

    /**
     * The codes for a refund that Stripe refuses, such as charge_already_refunded.
     *
     * @link https://docs.stripe.com/error-codes#charge-already-refunded
     */
    public static function refundRefused(string $code): self
    {
        return self::invalidRequest(400, $code, match ($code) {
            'charge_already_refunded' => 'This payment has already been refunded.',
            default => 'This payment cannot be refunded because it is disputed.',
        })->stored(ErrorStorage::Undocumented);
    }

    /**
     * An error is documented, but not which. Stripe test mode sends no code, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/api/refunds/create
     */
    public static function refundTooLarge(int $amount, int $left): self
    {
        return self::invalidRequest(400, null, "The refund ({$amount}) is greater than the amount left to refund ({$left}).", 'amount')
            ->stored(ErrorStorage::Saved);
    }

    /**
     * Without a captured charge there is nothing to refund. Stripe test mode sends no code, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/refunds
     */
    public static function nothingToRefund(PaymentIntent $payment): self
    {
        return self::invalidRequest(400, null, "This payment cannot be refunded because no money was taken. Its status is {$payment->status}.")
            ->stored(ErrorStorage::Saved);
    }

    /**
     * "You must specify a Charge or a PaymentIntent." Stripe test mode sends no code, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/api/refunds/create
     */
    public static function missingRefundTarget(): self
    {
        return self::invalidRequest(400, null, 'A refund needs a payment_intent or a charge.');
    }

    /** Stripe test mode answers this, checked on 2026-12-28. */
    public static function twoRefundTargets(): self
    {
        return self::invalidRequest(400, null, 'A refund takes a payment_intent or a charge, not both.', 'charge');
    }

    /**
     * Only refunds that wait for the customer can be canceled, and a card refund never does.
     * Stripe test mode sends no code, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/api/refunds/cancel
     */
    public static function refundNotCancelable(Refund $refund): self
    {
        return self::invalidRequest(400, null, "This refund cannot be canceled because its status is {$refund->status}. Card refunds can only be canceled in the Dashboard.")
            ->stored(ErrorStorage::Undocumented);
    }

    /**
     * Stripe test mode names the param "id" here, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/error-codes#resource-missing
     */
    public static function noSuchRefundTarget(string $kind, string $id): self
    {
        return self::invalidRequest(404, 'resource_missing', "No such {$kind}: '{$id}'.", 'id')->stored(ErrorStorage::Undocumented);
    }

    /** @link https://docs.stripe.com/error-codes#resource-missing */
    public static function noSuchRefund(string $id): self
    {
        return self::invalidRequest(404, 'resource_missing', "No such refund: '{$id}'.", 'refund')->stored(ErrorStorage::Undocumented);
    }

    /** @link https://docs.stripe.com/api/idempotent_requests Parameters must match the original request. */
    public static function reusedIdempotencyKey(): self
    {
        return new self(400, [
            'type' => 'idempotency_error',
            'message' => 'Keys for idempotent requests can only be used for the same endpoint and with the same parameters.',
        ]);
    }

    /**
     * The code and param come from Stripe test mode, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/error-codes#parameter-invalid-empty
     */
    public static function emptyParameter(string $name): self
    {
        return self::invalidRequest(400, 'parameter_invalid_empty', "{$name} cannot be empty.", $name);
    }

    /**
     * Stripe test mode sends neither a code nor a param, checked on 2026-12-28. Whether it saves the error under an
     * idempotency key is only known for a name directly on the object, where it does not.
     *
     * @link https://docs.stripe.com/expand
     */
    public static function notExpandable(string $name, bool $isInList = false): self
    {
        $error = self::invalidRequest(400, null, "This property cannot be expanded ({$name}).".($isInList ? " In a list the name starts with data, as in data.{$name}." : ''));

        return str_contains($name, '.') ? $error->stored(ErrorStorage::Undocumented) : $error;
    }

    /** @link https://docs.stripe.com/error-codes#property-expansion-max-depth */
    public static function expandsTooDeep(string $name): self
    {
        return self::invalidRequest(400, 'property_expansion_max_depth', "You cannot expand more than 4 levels of a property. Property: {$name}.")->stored(ErrorStorage::Undocumented);
    }

    /** A value that Stripe test mode refuses without a code, checked on 2026-12-28. The message says why. */
    public static function refusedValue(string $message, ?string $param = null): self
    {
        return self::invalidRequest(400, null, $message, $param);
    }

    /**
     * Stripe test mode names the param "id" for a product and "price" for a price, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/error-codes#resource-missing
     */
    public static function noSuchProduct(string $id, ?string $param = null): self
    {
        return self::missing('product', $id, $param, 'id');
    }

    /** @link https://docs.stripe.com/error-codes#resource-missing */
    public static function noSuchPrice(string $id, ?string $param = null): self
    {
        return self::missing('price', $id, $param, 'price');
    }

    /** @link https://docs.stripe.com/error-codes#resource-already-exists */
    public static function productExists(): self
    {
        return self::invalidRequest(400, 'resource_already_exists', 'Product already exists.', 'id')->stored(ErrorStorage::Undocumented);
    }

    /**
     * A rule about products and prices that already exist. Stripe test mode sends no code, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/api/products/delete
     * @link https://docs.stripe.com/api/prices/update
     */
    public static function catalogueRule(string $message, ?string $param = null): self
    {
        return self::invalidRequest(400, null, $message, $param)->stored(ErrorStorage::Undocumented);
    }

    /** @link https://docs.stripe.com/error-codes#resource-missing */
    public static function noSuchSubscription(string $id, ?string $param = null): self
    {
        return self::missing('subscription', $id, $param, 'id');
    }

    /** @link https://docs.stripe.com/error-codes#resource-missing */
    public static function noSuchInvoice(string $id, ?string $param = null): self
    {
        return self::missing('invoice', $id, $param, 'invoice');
    }

    /** Stripe test mode names no param here, checked on 2026-12-28. */
    public static function missingSubscriber(): self
    {
        return self::invalidRequest(400, 'parameter_missing', 'A subscription needs a customer.');
    }

    /** Stripe test mode uses this code for it, checked on 2026-12-28. */
    public static function noCardToCharge(): self
    {
        return self::invalidRequest(400, 'resource_missing', 'This customer has no default payment method. Attach a card and send it as default_payment_method, or use payment_behavior=default_incomplete.')
            ->stored(ErrorStorage::Undocumented);
    }

    /** A rule about a subscription and what exists around it. Stripe test mode sends no code, checked on 2026-12-28. */
    public static function billingRule(string $message, ?string $param = null): self
    {
        return self::invalidRequest(400, null, $message, $param)->stored(ErrorStorage::Undocumented);
    }

    /** The code comes from Stripe test mode, checked on 2026-12-28. */
    public static function subscriptionHasEnded(): self
    {
        return self::invalidRequest(400, 'invalid_canceled_subscription_fields', 'Only the cancellation_details and metadata of a subscription that has ended can change.')
            ->stored(ErrorStorage::Undocumented);
    }

    /** Stripe test mode sends neither a code nor a param, checked on 2026-12-28. */
    public static function paymentOfInvoice(string $message): self
    {
        return self::invalidRequest(400, null, $message)->stored(ErrorStorage::Undocumented);
    }

    /**
     * With error_if_incomplete Stripe keeps nothing, so the error does not carry the payment. Checked in Stripe test mode on 2026-12-28.
     *
     * @link https://docs.stripe.com/api/subscriptions/create#create_subscription-payment_behavior
     */
    public static function firstPaymentFailed(PaymentIntent $payment, PaymentMethod $card, ApiVersion $version): self
    {
        return new self(402, $payment->status === 'requires_action' ? [
            'type' => 'card_error',
            'code' => 'subscription_payment_intent_requires_action',
            'message' => 'The first payment of this subscription needs authentication, and with payment_behavior=error_if_incomplete nothing is kept for that.',
        ] : [...$payment->lastPaymentError ?? [], 'payment_method' => $card->toArray($version)], ErrorStorage::Saved);
    }

    /** Named by a parameter it is a 400, and in the path a 404. */
    private static function missing(string $kind, string $id, ?string $param, string $paramInPath): self
    {
        return self::invalidRequest($param === null ? 404 : 400, 'resource_missing', "No such {$kind}: '{$id}'.", $param ?? $paramInPath)->stored(ErrorStorage::Undocumented);
    }

    /** Stripe documents that the request fails, but not exactly how. The message says so wherever it appears. */
    private static function unconfirmed(?string $code, string $message): self
    {
        return self::invalidRequest(400, $code, $message.' [stripe-fake: the exact error is unconfirmed]');
    }

    /** @link https://docs.stripe.com/api/errors#errors-payment_intent Errors about an intent carry the object. */
    public function about(PaymentIntent|SetupIntent $intent, ApiVersion $version): self
    {
        return new self($this->status, [...$this->error, $intent instanceof SetupIntent ? 'setup_intent' : 'payment_intent' => $intent->toArray($version)], $this->storage);
    }

    private function stored(ErrorStorage $storage): self
    {
        return new self($this->status, $this->error, $storage);
    }

    private static function invalidRequest(int $status, ?string $code, string $message, ?string $param = null): self
    {
        return new self($status, array_filter([
            'type' => 'invalid_request_error',
            'code' => $code,
            'message' => $message,
            'param' => $param,
        ], fn (?string $value): bool => $value !== null));
    }
}
