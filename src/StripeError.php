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

    /** The same error for a parameter within another one. */
    public function inside(string $name): self
    {
        $param = $this->error['param'] ?? null;

        return is_string($param) ? new self($this->status, ['param' => $name.preg_replace('/^[^\[]+/', '[$0]', $param)] + $this->error, $this->storage, $this->headers) : $this;
    }

    public function toResponse(): Response
    {
        if (isset($this->error['oauth'])) {
            return new Response($this->status, array_filter(['error' => $this->error['oauth'], 'error_description' => $this->error['message'] ?? null], fn (mixed $value): bool => $value !== null));
        }

        return new Response($this->status, ['error' => $this->error], headers: $this->headers);
    }

    /**
     * The endpoints that connect accounts have errors of their own. stripe-php makes an exception of its own from each.
     *
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/connect/oauth-reference#post-token-errors
     */
    public static function oauth(int $status, string $code, ?string $description = null): self
    {
        return new self($status, ['oauth' => $code] + ($description === null ? [] : ['message' => $description]));
    }

    /** @link https://docs.stripe.com/error-codes#api-key-expired */
    public static function invalidKey(string $masked): self
    {
        return new self(401, ['type' => 'invalid_request_error', 'message' => "Invalid API Key provided: {$masked}"]);
    }

    /** Checked in Stripe test mode on 2026-12-31. */
    public static function secretKeyRequired(): self
    {
        return self::invalidRequest(403, 'secret_key_required', 'This API call cannot be made with a publishable API key. Please use a secret API key. You can find a list of your API keys at https://dashboard.stripe.com/account/apikeys.');
    }

    public static function expiredKey(string $redacted): self
    {
        return self::invalidRequest(401, 'api_key_expired', "Expired API Key provided: {$redacted}.");
    }

    /**
     * With the address of the request in the Dashboard, and below /v1 with that of its code in the documentation. An answer that is repeated
     * for the same idempotency key keeps the first one.
     *
     * Checked in Stripe test mode on 2026-12-30 and 2027-01-01.
     */
    public function loggedAs(string $request, string $account, bool $isBelowV2): self
    {
        $logs = "https://dashboard.stripe.com/{$account}/test/".($isBelowV2 ? 'logs/' : 'workbench/logs?object=');

        return new self($this->status, ($isBelowV2 ? $this->error : self::explained($this->error)) + ['request_log_url' => $logs.$request], $this->storage, $this->headers);
    }

    /**
     * With the page about its code in Stripe's documentation, which an error has wherever it is shown.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $error
     * @return array<TKey|string, mixed>
     */
    public static function explained(array $error): array
    {
        return $error + (is_string($error['code'] ?? null) ? ['doc_url' => 'https://stripe.com/docs/error-codes/'.str_replace('_', '-', $error['code'])] : []);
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

    /**
     * Something went wrong at Stripe. It asks not to repeat the request, because the same key would get the same answer.
     *
     * @link https://docs.stripe.com/error-low-level#server-errors
     */
    public static function ofStripe(int $status, bool $isBelowV2): self
    {
        $message = 'An unknown error occurred. stripe-fake planned this.';

        return new self($status, $isBelowV2 ? ['code' => 'api_error', 'message' => $message] : ['type' => 'api_error', 'message' => $message], ErrorStorage::Saved, ['Stripe-Should-Retry' => 'false']);
    }

    /**
     * Every error below /v2. It has no type, and a few have no code.
     *
     * @param  array<string, mixed>  $more
     */
    public static function belowV2(int $status, ?string $code, string $message, array $more = []): self
    {
        return new self($status, ($code === null ? [] : ['code' => $code]) + ['message' => $message] + $more);
    }

    /** An account whose losses Stripe bears, or that does no business with you. Checked in Stripe test mode on 2026-12-30. */
    public static function rejectionNotPermitted(): self
    {
        return self::belowV2(400, 'account_rejection_not_permitted', 'This account is not eligible for rejection. Review the account eligibility requirements before retrying.', [
            'doc_url' => 'https://docs.stripe.com/error-codes/account-rejection-not-permitted',
        ]);
    }

    /** Below /v2. Checked in Stripe test mode on 2026-12-29. */
    public static function notFound(string $kind, string $id): self
    {
        return self::belowV2(404, 'not_found', "No such {$kind}: '{$id}'");
    }

    /** An unknown person or token of an account below /v2. Checked in Stripe test mode on 2026-12-29. */
    public static function unknownIdBelowV2(): self
    {
        return self::belowV2(404, 'invalid_object_id', 'Invalid request (check your object IDs): For assistance, contact support at https://support.stripe.com/contact/.', [
            'type' => 'invalid_request_error', 'user_message' => 'An error has occurred.',
        ]);
    }

    /** An unknown account below /v2, or a closed one that a request wants to change. Checked in Stripe test mode on 2026-12-29. */
    public static function forbiddenBelowV2(string $account): self
    {
        $secret = substr($account, strlen('acct_'));
        $shown = strlen($secret) > 6 ? 'acct_'.substr($secret, 0, 2).str_repeat('*', strlen($secret) - 6).substr($secret, -4) : $account;

        return self::belowV2(403, 'forbidden', "Permission denied. API Key does not have permission to access account {$shown}. To make an authorized request, make sure that the API Key making the request has the correct permissions for the resource in the API call. In some cases, you may also need to supply an Account ID in the Stripe-Context header.");
    }

    /**
     * An error below /v2 whose message is one for your customer too. Checked in Stripe test mode on 2026-12-29.
     *
     * @param  array<string, mixed>  $more
     */
    public static function toldBelowV2(string $code, string $message, array $more = []): self
    {
        return self::belowV2(400, $code, $message, ['user_message' => $message] + $more);
    }

    /**
     * An error that Stripe documents by its code, with the status 400. What it says is not documented, so the message is the description of the code.
     *
     * @param  array<string, mixed>  $more
     */
    public static function documentedBelowV2(string $code, string $message, array $more = []): self
    {
        return self::belowV2(400, $code, $message, $more);
    }

    /** An ID that is no object of the account. Checked in Stripe test mode on 2026-12-29 for a payout method. */
    public static function resourceNotFound(): self
    {
        return self::belowV2(404, 'not_found', 'Resource not found');
    }

    /** What only an account that you pay can have. Checked in Stripe test mode on 2026-12-29. */
    public static function onlyForConnectedAccounts(): self
    {
        return self::belowV2(403, 'forbidden', 'You cannot use this method on your own account: you may only use it on connected accounts.');
    }

    /** Below /v2. It has no code. Checked in Stripe test mode on 2026-12-29. */
    public static function representativeNeeded(): self
    {
        return new self(400, ['message' => 'Error: Cannot delete the unverified individual.']);
    }

    /** An account below /v2 that only is a customer, on /v1. Checked in Stripe test mode on 2026-12-29. */
    public static function crossBorder(string $country): self
    {
        $message = "Connected accounts in {$country} cannot be created by platforms in US. Please contact us via https://support.stripe.com/contact if you need further assistance.";

        return self::belowV2(400, 'cross_border_connected_account_creation_not_allowed', $message, ['doc_url' => 'https://support.stripe.com/contact', 'user_message' => $message]);
    }

    public static function refusedCountry(string $country, string $param): self
    {
        return self::rule("Country '{$country}' is unknown. Try using a 2-character alphanumeric country code instead, such as 'US', 'EG', or 'GB'. A full list of country codes is available at https://stripe.com/docs/api/country_codes", $param);
    }

    /** Checked in Stripe test mode on 2026-12-30. */
    public static function unsupportedCountry(string $country): self
    {
        return self::invalidRequest(400, 'country_unsupported', "{$country} is not currently supported by Stripe.", 'country');
    }

    public static function onlyClosedBelowV2(): self
    {
        return self::invalidRequest(400, null, 'This Merchant is linked to a v2 Account with additional Configurations, and must be closed by the v2/core/accounts/:id/close endpoint.');
    }

    public static function missingConfiguration(): self
    {
        return self::invalidRequest(400, 'v2_account_missing_configuration', 'This V2 account must have either a merchant configuration and/or a recipient configuration with the stripe_balance.stripe_transfers capability requested to use this endpoint.');
    }

    /** Below /v2. Checked in Stripe test mode on 2026-12-29. */
    public static function reusedKeyBelowV2(string $key): self
    {
        return self::belowV2(409, 'idempotency_error', "Idempotency keys can only be reused with the same parameters they were first used with. Try using a different key than {$key} if you want to execute a new request.");
    }

    /**
     * What is wrong with the parameters of an endpoint below /v2. Checked in Stripe test mode on 2026-12-29.
     *
     * @param  non-empty-array<string, string>  $problems  By field.
     */
    public static function invalidFields(array $problems): self
    {
        $each = array_map(fn (string $field, string $why): string => "'{$field}: {$why}'", array_keys($problems), $problems);

        return self::belowV2(400, 'invalid_fields', 'Some fields in the request were invalid: '.implode('; ', $each), [
            'invalid_fields' => array_map(fn (string $field, string $why): array => ['field' => $field, 'message' => $why], array_keys($problems), $problems),
        ]);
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

    /** Stripe test mode sends no code for these, checked on 2026-12-28 and 2027-01-01. */
    public static function notANumber(string $name, string $value): self
    {
        return self::invalidRequest(400, null, "Invalid decimal: {$value}", $name);
    }

    public static function notABoolean(string $name, string $value): self
    {
        return self::invalidRequest(400, null, "Invalid boolean: {$value}", $name);
    }

    /** @param  list<string>  $allowed */
    public static function notOneOf(string $name, array $allowed): self
    {
        $last = array_pop($allowed);

        return self::invalidRequest(400, null, "Invalid {$name}: must be one of ".($allowed === [] ? '' : implode(', ', $allowed).(count($allowed) > 1 ? ', or ' : ' or ')).$last, $name);
    }

    public static function notMetadata(string $name): self
    {
        return self::invalidRequest(400, null, 'Invalid value for `metadata`. Metadata must be a single object containing key-value pairs.  See the metadata documentation for more details: https://docs.stripe.com/api/metadata', $name);
    }

    /** @link https://docs.stripe.com/error-codes#charge-already-captured */
    public static function chargeAlreadyCaptured(string $id): self
    {
        return self::invalidRequest(400, 'charge_already_captured', "Charge {$id} has already been captured.");
    }

    public static function notAnObject(string $name, bool $isList = false): self
    {
        return self::invalidRequest(400, null, $isList ? 'Invalid array' : 'Invalid object', $name);
    }

    /** Checked in Stripe test mode on 2026-12-28. */
    public static function noDiscount(string $of): self
    {
        return self::invalidRequest(404, null, "{$of} has no discount.")->stored(ErrorStorage::Undocumented);
    }

    /**
     * An ID that belongs to nothing. Which status and param Stripe gives depends on the endpoint.
     *
     * @link https://docs.stripe.com/error-codes#resource-missing
     */
    public static function noSuch(int $status, string $kind, string $id, ?string $param): self
    {
        return self::invalidRequest($status, 'resource_missing', "No such {$kind}: '{$id}'", $param)->stored(ErrorStorage::Undocumented);
    }

    /** Checked in Stripe test mode on 2026-12-30. */
    public static function noSuchCapability(string $name): self
    {
        return self::invalidRequest(404, null, "There is no capability '{$name}'.", 'capability')->stored(ErrorStorage::Undocumented);
    }

    /** Checked in Stripe test mode on 2026-12-30. */
    public static function noSuchApp(): self
    {
        return self::invalidRequest(404, 'resource_missing', 'An app was not found matching that id.', null)->stored(ErrorStorage::Undocumented);
    }

    /** Checked in Stripe test mode on 2026-12-30. */
    public static function noSuchInstall(string $id): self
    {
        return self::invalidRequest(404, 'resource_missing', "No such install: {$id}", null)->stored(ErrorStorage::Undocumented);
    }

    /** Stripe gives no code here. Checked in Stripe test mode on 2026-12-30. */
    public static function unknownCountry(string $code): self
    {
        return self::invalidRequest(404, null, "'{$code}' is not the code of a country.", 'country');
    }

    /** Checked in Stripe test mode on 2026-12-28. */
    public static function quoteIsOver(string $id, string $status): self
    {
        return self::invalidRequest(400, "quote_cancellation_already_{$status}", "The quote {$id} is {$status} already.", null);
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
    public static function notAnInteger(string $name, ?string $value = null): self
    {
        return self::invalidRequest(400, 'parameter_invalid_integer', $value === null ? "Invalid integer for {$name}. Amounts are positive integers in the smallest currency unit." : "Invalid integer: {$value}", $name);
    }

    /**
     * @link https://docs.stripe.com/error-codes#resource-missing
     * @link https://docs.stripe.com/api/errors 404: the requested resource doesn't exist.
     */
    public static function noSuchPaymentIntent(string $id): self
    {
        return self::invalidRequest(404, 'resource_missing', "No such payment_intent: '{$id}'", 'intent')->stored(ErrorStorage::Undocumented);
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
        return self::invalidRequest(400, 'resource_missing', "No such PaymentMethod: '{$id}'", $param);
    }

    /**
     * Stripe test mode answers 400 for a deleted customer and 404 for an unknown one, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/error-codes#resource-missing
     */
    public static function noSuchCustomer(string $id, int $status = 404, string $param = 'id'): self
    {
        return self::invalidRequest($status, 'resource_missing', "No such customer: '{$id}'", $param)->stored(ErrorStorage::Undocumented);
    }

    /** The ID of an account below /v2 where the ID of a customer belongs. Checked in Stripe test mode on 2026-12-30, like the next two. */
    public static function accountIsCustomer(string $param): self
    {
        return self::invalidRequest(400, null, 'The customer supplied is not valid. Accounts configured as a Customer should be provided in the customer_account field.', $param);
    }

    public static function customerNamedTwice(string $param): self
    {
        return self::invalidRequest(400, null, 'You may only specify one of these parameters: customer, customer_account.', $param);
    }

    public static function accountIsNoCustomer(string $param): self
    {
        return self::invalidRequest(400, 'v2_account_missing_configuration', 'This v2 account must be configured as a customer.', $param);
    }

    /** @link https://docs.stripe.com/error-codes#resource-missing */
    public static function noSuchSetupIntent(string $id): self
    {
        return self::invalidRequest(404, 'resource_missing', "No such setupintent: '{$id}'", 'intent')->stored(ErrorStorage::Undocumented);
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

    /**
     * A payment for a connected account that cannot take any, because Stripe still needs information. It has no code. Checked in Stripe test mode on
     * 2026-12-29.
     *
     * @link https://docs.stripe.com/connect/account-capabilities
     *
     * @return array{type: string, message: string}
     */
    public static function chargesDisabledError(): array
    {
        return ['type' => 'invalid_request_error', 'message' => 'Your account cannot currently make charges. To find out why charge creation is currently disabled, look for requirements which restrict the card_payments feature.'];
    }

    /**
     * A payment on behalf of an account that only gets transfers. Checked in Stripe test mode on 2026-12-31.
     *
     * @return array{type: string, message: string}
     */
    public static function onlyTransfersError(): array
    {
        return ['type' => 'invalid_request_error', 'message' => 'You cannot create a charge with the `on_behalf_of` parameter set to a connected account with `transfers` but without the `card_payments` capability enabled.'];
    }

    /**
     * Checked in Stripe test mode on 2026-12-29.
     *
     * @param  array{type: string, message: string}|null  $error
     */
    public static function chargesDisabled(PaymentIntent|SetupIntent $intent, ApiVersion $version, ?array $error = null): self
    {
        return (new self(400, $error ?? self::chargesDisabledError()))->about($intent, $version);
    }

    /** Checked in Stripe test mode on 2026-12-29, for a transfer and for transfer_data. */
    public static function transfersDisabled(): self
    {
        return self::invalidRequest(400, 'insufficient_capabilities_for_transfer', 'Your destination account needs to have at least one of the following capabilities enabled: transfers, crypto_transfers, or legacy_payments. Or, if you use the /v2/core/accounts API, your destination account needs to have the configurations.recipient.capabilities.stripe_balance.stripe_transfers capability enabled.');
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
        return (new self(400, $payment->lastError($version) ?? []))->about($payment, $version)->stored(ErrorStorage::Undocumented);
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

    /** Checked in Stripe test mode on 2026-12-30. */
    public static function missingPaymentMethod(): self
    {
        return self::invalidRequest(400, 'payment_intent_unexpected_state', 'A payment with confirm=true needs a payment method. Send payment_method, or a confirmation token.');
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

    /** @link https://docs.stripe.com/india-recurring-payments */
    public static function needsIndianMandate(): self
    {
        return self::invalidRequest(400, null, 'A card from India can only be charged with off_session when the payment names a mandate. See https://docs.stripe.com/india-recurring-payments.');
    }

    /** @link https://docs.stripe.com/error-codes#payment-intent-mandate-invalid */
    public static function mandateIsNotActive(): self
    {
        return self::invalidRequest(400, 'payment_intent_mandate_invalid', 'A payment can only use an active mandate, and the bank has not confirmed this one.');
    }

    /** @link https://docs.stripe.com/error-codes#email-invalid */
    public static function invalidEmail(string $email, string $param): self
    {
        return self::invalidRequest(400, 'email_invalid', "Invalid email address: {$email}", $param);
    }

    /** Identity takes http too, and Financial Connections only https. Checked in Stripe test mode on 2026-12-30. */
    public static function ensureReturnUrl(mixed $url, bool $needsHttps): void
    {
        if (! is_string($url)) {
            return;
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $isValid = in_array($scheme, $needsHttps ? ['https'] : ['http', 'https'], true) && filter_var($url, FILTER_VALIDATE_URL) !== false;
        if (! $isValid) {
            throw self::rule('The return_url has to be a full address that begins with '.($needsHttps ? 'https' : 'http or https').'.', 'return_url', 'url_invalid');
        }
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

    /** @link https://docs.stripe.com/testing#invalid-data */
    public static function invalidCard(string $code, string $param): self
    {
        return new self(402, [
            'type' => 'card_error',
            'code' => $code,
            'message' => $code === 'incorrect_number' ? 'Your card number is incorrect.' : "Your card's security code is invalid.",
            'param' => $param,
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
        return (new self(402, $setup->lastError($version) ?? []))->about($setup, $version)->stored(ErrorStorage::Saved);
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
    public static function captureTooLarge(int $amount, int $most, PaymentIntent $payment, ApiVersion $version): self
    {
        return self::invalidRequest(400, 'amount_too_large', "The amount to capture ({$amount}) is greater than the amount that can be captured ({$most}).")
            ->about($payment, $version)->stored(ErrorStorage::Saved);
    }

    /**
     * The code, the message and whether there is a param come from Stripe test mode, checked on 2026-12-29. The same idempotency key gives
     * the error again.
     *
     * @link https://docs.stripe.com/error-codes#amount-too-small
     * @link https://docs.stripe.com/error-codes#amount-too-large
     *
     * @param  'amount_too_large'|'amount_too_small'  $code
     */
    public static function outsideLimits(string $code, string $message, ?string $param = null): self
    {
        return self::invalidRequest(400, $code, $message, $param)->stored(ErrorStorage::Saved);
    }

    /** For a day or a time in Checkout. Checked in Stripe test mode on 2026-12-29. */
    public static function outOfRange(string $name, int $least, int $most): self
    {
        return self::invalidRequest(400, 'parameter_invalid_integer', "{$name} takes {$least} to {$most}.", $name);
    }

    /**
     * For a number with a least and a most. Checked in Stripe test mode on 2027-01-01.
     *
     * @param  array{int, int}  $range
     */
    public static function ensureWithin(int $value, array $range, string $name): void
    {
        [$least, $most] = $range;
        if ($value < 0 && $least === 0) {
            throw self::refusedValue('Invalid non-negative integer', $name);
        }
        if ($value < $least) {
            throw self::refusedValue("This value must be greater than or equal to {$least}.", $name, 'parameter_invalid_integer');
        }
        if ($value > $most) {
            throw self::refusedValue('This value must be less than or equal to '.number_format($most)." (it currently is '{$value}').", $name, 'parameter_invalid_integer');
        }
    }

    /** What Stripe says about a payment of 0. Checked in Stripe test mode on 2026-12-29. */
    public static function nothingToPay(): self
    {
        return self::invalidRequest(400, 'parameter_invalid_integer', 'The amount must be greater than or equal to the minimum charge amount allowed for your account and the currency set (https://docs.stripe.com/currencies#minimum-and-maximum-charge-amounts).  If you want to save a Payment Method for future use without an immediate payment, use a Setup Intent instead: https://docs.stripe.com/payments/setup-intents', 'amount');
    }

    /** The message comes from Stripe test mode, checked on 2026-12-29. */
    public static function onlyOneCapture(PaymentIntent $payment, ApiVersion $version): self
    {
        return self::invalidRequest(400, null, "The PaymentIntent doesn't support multi-capture. When capturing this PaymentIntent, you can't pass the `final_capture` parameter.")->about($payment, $version);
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

    /** A payment without the customer, or one that saves a payment method, before the customer agreed to it. Checked in Stripe test mode on 2026-12-30. */
    public static function missingMandate(string $type, ?string $code = null): self
    {
        return self::invalidRequest(400, $code, "A payment method of type {$type} can only be used without the customer after they agreed to a mandate. Send mandate_data when you save it.");
    }

    /** This type cannot be saved, or not in this way. Checked in Stripe test mode on 2026-12-30. */
    public static function cannotSave(string $type, string $usage, ?string $code, ?string $param = null): self
    {
        return self::invalidRequest(400, $code, "A payment method of type {$type} cannot be saved for {$usage}.", $param);
    }

    /** What saving Klarna needs. Checked in Stripe test mode on 2026-12-30. */
    public static function missingKlarnaCurrency(): self
    {
        return self::invalidRequest(400, null, 'Saving Klarna needs payment_method_options[klarna][currency], with a currency that Klarna takes.', 'payment_method_options[klarna][currency]');
    }

    /** The bank account behind iDEAL and Bancontact is saved with the name of its owner. Checked in Stripe test mode on 2026-12-30. */
    public static function missingOwner(string $type): self
    {
        return self::invalidRequest(400, 'parameter_missing', "Saving a payment method of type {$type} needs its billing_details[name] and billing_details[email].");
    }

    /** Only when a request says that it has no Stripe.js. Checked in Stripe test mode on 2027-01-01. */
    public static function neitherPageNorSdk(string $type): self
    {
        return self::refusedValue("A PaymentIntent using type `{$type}` must be confirmed with either `return_url` set to the desired URL or `use_stripe_sdk` set to true (if using Stripe.js or the mobile SDKs). Please try confirming again in one of these two ways.", code: 'parameter_missing');
    }

    /**
     * Stripe test mode sends no code with this, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/changelog/2023-08-16/automatic-payment-methods
     */
    public static function missingReturnUrl(): self
    {
        return self::invalidRequest(400, null, 'A return_url is required, because the payment methods may redirect the customer. '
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
        return (new self(402, [...$payment->lastPaymentError ?? [], ...$payment->refused($version)]))->about($payment, $version)->stored(ErrorStorage::Saved);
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

    /** The bank sent the money of an earlier refund back. Checked in Stripe test mode on 2026-12-30. */
    public static function refundFailedBefore(string $charge): self
    {
        return self::rule("An earlier refund of the charge {$charge} failed, so it cannot be refunded any more. Pay the customer in another way.");
    }

    /** Refunds of a bank debit whose money is not there yet. Checked in Stripe test mode on 2026-12-30. */
    public static function refundsPending(): self
    {
        return self::rule('Everything that is left of this payment is covered by a refund that is pending.', code: 'payment_method_provider_decline');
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
        return self::invalidRequest(400, null, 'One of the following params should be provided for this request: payment_intent or charge.');
    }

    /** Stripe test mode answers this, checked on 2026-12-28. */
    public static function twoRefundTargets(): self
    {
        return self::invalidRequest(400, null, 'You may only specify one of these parameters: charge, payment_intent.', 'charge');
    }

    /**
     * Only refunds that wait for the customer can be canceled, and a card refund never does.
     * Stripe test mode sends no code, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/api/refunds/cancel
     */
    public static function refundNotCancelable(string $status): self
    {
        return self::invalidRequest(400, null, "This refund cannot be canceled because its status is {$status}. Card refunds can only be canceled in the Dashboard.")
            ->stored(ErrorStorage::Undocumented);
    }

    /**
     * Stripe test mode names the param "id" here, checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/error-codes#resource-missing
     */
    public static function noSuchRefundTarget(string $kind, string $id): self
    {
        return self::invalidRequest(404, 'resource_missing', "No such {$kind}: '{$id}'", 'id')->stored(ErrorStorage::Undocumented);
    }

    /** @link https://docs.stripe.com/error-codes#resource-missing */
    public static function noSuchRefund(string $id): self
    {
        return self::invalidRequest(404, 'resource_missing', "No such refund: '{$id}'", 'refund')->stored(ErrorStorage::Undocumented);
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
        return self::invalidRequest(400, 'parameter_invalid_empty', "You passed an empty string for '{$name}'. We assume empty values are an attempt to unset a parameter; however '{$name}' cannot be unset. You should remove '{$name}' from your request or supply a non-empty value.", $name);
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

    /** Checked in Stripe test mode on 2026-12-31. */
    public static function notExpandableInList(string $name): self
    {
        return self::invalidRequest(400, null, "A list of invoices cannot expand {$name}. Expand it on a single invoice.");
    }

    /** @link https://docs.stripe.com/error-codes#property-expansion-max-depth */
    public static function expandsTooDeep(string $name): self
    {
        return self::invalidRequest(400, 'property_expansion_max_depth', "You cannot expand more than 4 levels of a property. Property: {$name}.")->stored(ErrorStorage::Undocumented);
    }

    /** A value that Stripe test mode refuses without a code, checked on 2026-12-28. The message says why. */
    public static function refusedValue(string $message, ?string $param = null, ?string $code = null): self
    {
        return self::invalidRequest(400, $code, $message, $param);
    }

    /**
     * A type of payment method that is switched off in the Dashboard. Checked in Stripe test mode on 2026-12-30, like the three below.
     *
     * @link https://docs.stripe.com/error-codes#payment-intent-invalid-parameter
     */
    public static function typeSwitchedOff(string $type, string $kind): self
    {
        return self::invalidRequest(400, "{$kind}_intent_invalid_parameter", "The payment method type {$type} is not switched on in your Stripe account.", 'payment_method_types');
    }

    public static function unknownType(string $type, string $kind, string $param): self
    {
        return self::invalidRequest(400, "{$kind}_intent_invalid_parameter", "The payment method type {$type} is not one that a {$kind} takes.", $param);
    }

    public static function allTypesSwitchedOff(?string $param = null): self
    {
        return self::invalidRequest(400, null, 'None of the types in allowed_payment_method_types is switched on in your Stripe account.', $param);
    }

    public static function typeNotAllowed(string $type, string $kind): self
    {
        return self::invalidRequest(400, $kind === 'setup' ? 'setup_intent_invalid_parameter' : null, "The payment method is of type {$type}, which is not switched on in your Stripe account.");
    }

    public static function typeNotBilled(string $type, string $param): self
    {
        return self::invalidRequest(400, null, "The payment method type {$type} is not switched on in your Stripe account.", $param);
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
    /** @link https://docs.stripe.com/identity/access-verification-results Checked in Stripe test mode on 2026-12-29. */
    public static function restrictedKeyNeeded(): self
    {
        return self::invalidRequest(403, null, 'Only a restricted API key with the right permissions can see sensitive verification results. See https://docs.stripe.com/identity/access-verification-results.')->stored(ErrorStorage::Undocumented);
    }

    /** What an API key sees of an account that is not connected to it. Checked in Stripe test mode on 2026-12-28. */
    public static function noAccessTo(string $account): self
    {
        return (new self(403, ['type' => 'api_error', 'code' => 'account_invalid', 'message' => "Your API key has no access to the account '{$account}', or it does not exist."]))->stored(ErrorStorage::Undocumented);
    }

    /**
     * New money is only available some days later. Checked in Stripe test mode on 2026-12-28.
     *
     * @link https://docs.stripe.com/error-codes#balance-insufficient
     */
    public static function tooLittleBalance(): self
    {
        return self::rule('The available balance is too low for this. In a test, fundsBecomeAvailable() makes the money of earlier payments available.', code: 'balance_insufficient');
    }

    public static function noCardToCharge(): self
    {
        return self::invalidRequest(400, 'resource_missing', 'This customer has no default payment method. Attach a card and send it as default_payment_method, or use payment_behavior=default_incomplete.')
            ->stored(ErrorStorage::Undocumented);
    }

    /** Checked in Stripe test mode on 2026-12-30. */
    public static function noCardToResume(): self
    {
        return self::invalidRequest(400, 'resource_missing', 'This customer has no default payment method, so the subscription cannot go on. Attach a card and make it the default.')
            ->stored(ErrorStorage::Undocumented);
    }

    /** Checked in Stripe test mode on 2026-12-30. */
    public static function notConfirmedForBilling(): self
    {
        return self::invalidRequest(400, 'billing_invalid_mandate', 'Stripe charges this acss_debit account for subscriptions only after a payment of a subscription was confirmed with its mandate. Use payment_behavior=default_incomplete, and confirm the first payment.')
            ->stored(ErrorStorage::Undocumented);
    }

    /** Neither a code nor a param. Checked in Stripe test mode on 2026-12-28. */
    public static function directChargesEnded(string $instead): self
    {
        return self::refusedValue("Stripe no longer makes charges from card tokens. {$instead}")->stored(ErrorStorage::Saved);
    }

    /** Neither a code nor a param. Checked in Stripe test mode on 2026-12-30, in six accounts. */
    public static function cardTokensEnded(): self
    {
        return self::refusedValue('Stripe no longer saves cards from card tokens. Attach a payment method instead: https://docs.stripe.com/payments/payment-methods/transitioning. If your Stripe account is an older one that still does, call acceptsCardTokens() in the test.')->stored(ErrorStorage::Saved);
    }

    /**
     * Bank accounts that are sources can be saved, but not debited. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://support.stripe.com/topics/deprecation-of-legacy-ach-direct-debits
     *
     * @return array{type: string, message: string}
     */
    public static function legacyDebitError(): array
    {
        return ['type' => 'invalid_request_error', 'message' => 'Stripe no longer debits a bank account that is a source. Use a payment method of type us_bank_account instead.'];
    }

    public static function legacyDebitsEnded(): self
    {
        return new self(400, self::legacyDebitError(), ErrorStorage::Undocumented);
    }

    /** Checked in Stripe test mode on 2026-12-30, like the ones below. */
    public static function sourceNotTaken(): self
    {
        return self::invalidRequest(400, 'payment_intent_incompatible_payment_method', 'A bank account that is a source cannot pay this PaymentIntent. Use a payment method of type us_bank_account instead.')->stored(ErrorStorage::Undocumented);
    }

    public static function unverifiedBankAccount(): self
    {
        return self::invalidRequest(404, 'resource_missing', 'A bank account that is not verified is no payment method yet.', 'payment_method')->stored(ErrorStorage::Undocumented);
    }

    /** @link https://docs.stripe.com/error-codes#bank-account-unverified */
    public static function bankAccountUnverified(): self
    {
        return self::invalidRequest(402, 'bank_account_unverified', 'This bank account is not verified, so nothing can be charged to it.')->stored(ErrorStorage::Undocumented);
    }

    public static function sourceNotReady(): self
    {
        return self::refusedValue('This bank account is not verified, so nothing can be charged to it.')->stored(ErrorStorage::Undocumented);
    }

    public static function sourceExists(): self
    {
        return self::invalidRequest(400, 'bank_account_exists', 'The customer has this bank account already.')->stored(ErrorStorage::Undocumented);
    }

    public static function wrongMicrodeposits(): self
    {
        return self::invalidRequest(402, 'bank_account_verification_failed', "These are not the amounts that were sent to the bank account. In test mode they are 32 and 45, and after three wrong attempts it can't be verified any more.")->stored(ErrorStorage::Undocumented);
    }

    /** Also when the customer has a default payment method. Checked in Stripe test mode on 2026-12-28. */
    public static function noCardToChargeDirectly(): self
    {
        return (new self(402, ['type' => 'card_error', 'code' => 'missing', 'message' => 'This customer has no card that a charge could use.', 'param' => 'card']))->stored(ErrorStorage::Undocumented);
    }

    /** The code is not resource_missing here. Checked in Stripe test mode on 2026-12-28. */
    public static function noSuchSource(string $id): self
    {
        return self::invalidRequest(404, 'missing', "This customer has no source '{$id}'.", 'source')->stored(ErrorStorage::Undocumented);
    }

    /**
     * The bank does not hold more. The payment keeps what it had.
     *
     * @link https://docs.stripe.com/payments/incremental-authorization#increment-authorization
     */
    public static function increaseDeclined(PaymentIntent $payment, ApiVersion $version): self
    {
        return (new self(402, CardDecline::error('generic_decline') + ['charge' => $payment->latestCharge?->id]))->about($payment, $version)->stored(ErrorStorage::Saved);
    }

    /** A rule about a subscription and what exists around it. Stripe test mode sends no code, checked on 2026-12-28. */
    public static function billingRule(string $message, ?string $param = null): self
    {
        return self::invalidRequest(400, null, $message, $param)->stored(ErrorStorage::Undocumented);
    }

    /**
     * Before the first payment, a subscription only takes changes that cost nothing. Stripe test mode names neither a code nor a param,
     * checked on 2026-12-29.
     *
     * @link https://docs.stripe.com/billing/subscriptions/overview#subscription-statuses
     */
    public static function firstPaymentIsOpen(): self
    {
        return self::billingRule('The first payment of this subscription is still open, so no change can make an invoice or an invoice item for it. Change the items with proration_behavior=none, or wait until it is paid.');
    }

    /** The code comes from Stripe test mode, checked on 2026-12-28. */
    public static function chargeDisputed(string $charge): self
    {
        return self::rule("The charge {$charge} is disputed, so it cannot be refunded.", code: 'charge_disputed');
    }

    /** What only Stripe can know when it carries a request out, so the idempotency key keeps the answer. */
    /**
     * The code comes from Stripe test mode, checked on 2026-12-29.
     *
     * @link https://docs.stripe.com/error-codes#customer-tax-location-invalid
     */
    public static function unknownTaxLocation(): self
    {
        return self::rule('Automatic tax needs to know where the customer is. Give the customer an address with a country, and with a postal code in the United States.', code: 'customer_tax_location_invalid');
    }

    /** Without a code or a param. Checked in Stripe test mode on 2026-12-28. */
    public static function gone(string $message): self
    {
        return self::invalidRequest(404, null, $message, null)->stored(ErrorStorage::Undocumented);
    }

    /** The specification lists this path, and Stripe does not know it. Checked in Stripe test mode on 2026-12-31, like the two below. */
    public static function unknownUrl(string $method, string $path): self
    {
        return self::invalidRequest(404, null, "Stripe does not know this URL ({$method}: {$path}).")->stored(ErrorStorage::Undocumented);
    }

    public static function morePermissionsNeeded(): self
    {
        return self::invalidRequest(403, 'more_permissions_required', 'The API key does not have the permissions that this endpoint needs.')->stored(ErrorStorage::Undocumented);
    }

    public static function noSubscriptionOf(string $customer, string $id, int $status): self
    {
        return self::invalidRequest($status, 'resource_missing', "The customer {$customer} has no subscription {$id}.", 'subscription')->stored(ErrorStorage::Undocumented);
    }

    public static function rule(string $message, ?string $param = null, ?string $code = null): self
    {
        return self::invalidRequest(400, $code, $message, $param)->stored(ErrorStorage::Undocumented);
    }

    /**
     * @link https://docs.stripe.com/financial-connections/tokenized-account-numbers#ach-direct-debit-payments
     *
     * @return array{type: string, code: string, message: string, param: string}
     */
    public static function unusableBankAccountError(): array
    {
        return ['type' => 'invalid_request_error', 'code' => 'bank_account_unusable', 'message' => 'The bank took back the number of this bank account, so it cannot pay. Ask the customer to connect the account again.', 'param' => 'payment_method'];
    }

    public static function unusableBankAccount(): self
    {
        return new self(400, self::unusableBankAccountError());
    }

    /** The code comes from Stripe test mode, checked on 2026-12-28. */
    public static function subscriptionHasEnded(): self
    {
        return self::invalidRequest(400, 'invalid_canceled_subscription_fields', 'Only the cancellation_details and metadata of a subscription that has ended can change.')
            ->stored(ErrorStorage::Undocumented);
    }

    /** Stripe test mode names neither a code nor a param, checked on 2026-12-28. */
    public static function noSuchSubscriptionItem(string $id): self
    {
        return self::invalidRequest(404, null, "No such subscription item: '{$id}'")->stored(ErrorStorage::Undocumented);
    }

    /** @link https://docs.stripe.com/error-codes#resource-missing */
    public static function noSuchInvoiceItem(string $id): self
    {
        return self::missing('invoice item', $id, null, 'id');
    }

    /** Stripe test mode uses its own name for these, and this param. Checked on 2026-12-28. */
    public static function noSuchBalanceTransaction(string $id): self
    {
        return self::missing('customer balance transaction', $id, null, 'transaction');
    }

    /** Stripe test mode names no param here, checked on 2026-12-28. */
    public static function missingInvoiceCustomer(): self
    {
        return self::invalidRequest(400, 'parameter_missing', 'An invoice, and an item of one, needs a customer.');
    }

    /** Even for an ID that no preview has. Checked in Stripe test mode on 2026-12-29. */
    public static function previewIsFixed(?string $param): self
    {
        return self::invalidRequest(400, null, 'This invoice is a preview, so nothing can be done with it but read it.', $param)->stored(ErrorStorage::Undocumented);
    }

    /** @link https://docs.stripe.com/error-codes#invoice-upcoming-none */
    public static function nothingUpcoming(): self
    {
        return self::invalidRequest(404, 'invoice_upcoming_none', 'This customer has no subscription that goes on and no invoice items that wait, so there is no upcoming invoice.');
    }

    /** @link https://docs.stripe.com/error-codes#invoice-not-editable */
    public static function invoiceNotEditable(): self
    {
        return self::invalidRequest(400, 'invoice_not_editable', 'This invoice is final, so nothing can be added to it.', 'invoice')->stored(ErrorStorage::Undocumented);
    }

    /** What Stripe test mode answers when an invoice cannot be charged, checked on 2026-12-28. */
    public static function noCardForInvoice(): self
    {
        return new self(402, [
            'type' => 'invalid_request_error',
            'code' => 'missing',
            'message' => 'Neither the invoice nor its customer has a default payment method. Set one, or send one as payment_method.',
            'param' => 'card',
        ], ErrorStorage::Saved);
    }

    /** @link https://docs.stripe.com/billing/subscriptions/overview#requires-action */
    public static function invoiceNeedsAuthentication(): self
    {
        return new self(402, [
            'type' => 'card_error',
            'code' => 'invoice_payment_intent_requires_action',
            'message' => 'The customer has to authenticate the payment of this invoice. Use the client secret of its payment in the browser.',
        ], ErrorStorage::Saved);
    }

    /** An invoice error carries the card too. Checked in Stripe test mode on 2026-12-28. */
    public static function invoiceDeclined(PaymentIntent $payment, PaymentMethod $card, ApiVersion $version): self
    {
        if ($payment->isLegacyDebit) {
            return self::legacyDebitsEnded()->with($payment->refused($version))->about($payment, $version);
        }

        return (new self(402, [...$payment->lastPaymentError ?? [], ...($payment->isBySource ? $payment->refused($version) : ['payment_method' => $card->toArray($version)])]))->about($payment, $version)->stored(ErrorStorage::Saved);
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
        if ($payment->status === 'requires_confirmation') { // With a type such as revolut_pay. Checked in Stripe test mode on 2026-12-30.
            return self::missingReturnUrl();
        }
        if ($payment->isLegacyDebit) {
            return self::legacyDebitsEnded()->with($payment->refused($version));
        }

        return new self(402, $payment->status === 'requires_action' ? [
            'type' => 'card_error',
            'code' => 'subscription_payment_intent_requires_action',
            'message' => 'The first payment of this subscription needs authentication, and with payment_behavior=error_if_incomplete nothing is kept for that.',
        ] : [...$payment->lastPaymentError ?? [], ...($payment->isBySource ? $payment->refused($version) : ['payment_method' => $card->toArray($version)])], ErrorStorage::Saved);
    }

    /** Named by a parameter it is a 400, and in the path a 404. */
    private static function missing(string $kind, string $id, ?string $param, string $paramInPath): self
    {
        return self::invalidRequest($param === null ? 404 : 400, 'resource_missing', "No such {$kind}: '{$id}'", $param ?? $paramInPath)->stored(ErrorStorage::Undocumented);
    }

    /** Stripe documents that the request fails, but not exactly how. The message says so wherever it appears. */
    private static function unconfirmed(?string $code, string $message): self
    {
        return self::invalidRequest(400, $code, $message.' [stripe-fake: the exact error is unconfirmed]');
    }

    /**
     * A customer typed the number of a card that is not for tests.
     *
     * @link https://docs.stripe.com/declines/codes "test_mode_live_card"
     */
    public static function notATestCard(): self
    {
        return new self(402, [
            'type' => 'card_error',
            'code' => 'card_declined',
            'decline_code' => 'test_mode_live_card',
            'message' => 'This is not a test card that stripe-fake knows. Use a number from docs.stripe.com/testing, such as 4242 4242 4242 4242.',
        ]);
    }

    /** @link https://docs.stripe.com/api/errors#errors-payment_intent Errors about an intent carry the object. */
    public function about(PaymentIntent|SetupIntent $intent, ApiVersion $version): self
    {
        return new self($this->status, [...$this->error, $intent instanceof SetupIntent ? 'setup_intent' : 'payment_intent' => $intent->toArray($version)], $this->storage);
    }

    /** @param  array<string, mixed>  $more */
    public function with(array $more): self
    {
        return new self($this->status, $this->error + $more, $this->storage, $this->headers);
    }

    private function stored(ErrorStorage $storage): self
    {
        return new self($this->status, $this->error, $storage);
    }

    /** Stripe calls this an api_error, although the request is wrong. Checked in Stripe test mode on 2026-12-30. */
    public static function usedCredits(string $grant): self
    {
        return (new self(400, ['type' => 'api_error', 'code' => 'credit_grant_applied_void', 'message' => "The credit grant {$grant} was used for an invoice, so it cannot be voided. Expire what is left of it."]))->stored(ErrorStorage::Undocumented);
    }

    /** Whether the parameter that it names fits a pattern. */
    public function isAbout(string $pattern): bool
    {
        return is_string($this->error['param'] ?? null) && preg_match($pattern, $this->error['param']) === 1;
    }

    /** The same without the name of a parameter, which some endpoints leave out. */
    public function withoutParam(): self
    {
        return new self($this->status, array_diff_key($this->error, ['param' => 1]), $this->storage, $this->headers);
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
