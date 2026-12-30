<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\Library;

/**
 * What Stripe shows to a page, which has a publishable key only. It is less than a server gets, and some errors say something else.
 *
 * Compared with Stripe.js "endive" in test mode on 2026-12-30.
 *
 * @internal
 */
final class ForBrowser
{
    /** @link https://docs.stripe.com/api/payment_intents/object The fields marked as retrievable with a publishable key. */
    private const PAYMENT = [
        'id', 'object', 'allowed_payment_method_types', 'amount', 'amount_details', 'automatic_payment_methods', 'canceled_at', 'cancellation_reason', 'capture_method', 'client_secret',
        'confirmation_method', 'created', 'currency', 'description', 'last_payment_error', 'livemode', 'next_action', 'payment_method', 'payment_method_configuration_details',
        'payment_method_types', 'processing', 'receipt_email', 'setup_future_usage', 'shipping', 'source', 'status',
    ];

    private const SETUP = [
        'id', 'object', 'allowed_payment_method_types', 'automatic_payment_methods', 'cancellation_reason', 'client_secret', 'created', 'description', 'last_setup_error', 'livemode',
        'next_action', 'payment_method', 'payment_method_configuration_details', 'payment_method_types', 'status', 'usage',
    ];

    /**
     * @param  array<string, mixed>  $payment
     * @param  mixed  $refused  The payment method of the last attempt, as a page sees it.
     * @return array<string, mixed>
     */
    public static function payment(array $payment, mixed $refused = null): array
    {
        return self::intent($payment, self::PAYMENT, 'last_payment_error', $refused) + ['source' => null];
    }

    /**
     * @param  array<string, mixed>  $setup
     * @param  mixed  $refused  The payment method of the last attempt, as a page sees it.
     * @return array<string, mixed>
     */
    public static function setup(array $setup, mixed $refused = null): array
    {
        return self::intent($setup, self::SETUP, 'last_setup_error', $refused);
    }

    /**
     * @param  array<string, mixed>  $intent
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private static function intent(array $intent, array $fields, string $problem, mixed $refused): array
    {
        $shown = array_intersect_key($intent, array_flip($fields));
        if (array_key_exists('allowed_payment_method_types', $shown)) {
            $shown['excluded_payment_method_types'] = $intent['excluded_payment_method_types'] ?? null;
        }
        $error = $shown[$problem] ?? null;
        if (is_array($error)) {
            $refused ??= $error['payment_method'] ?? null;
            $shown[$problem] = self::explained(array_diff_key($error, ['payment_method' => 1])); // A page sees less of it.
            if (is_array($refused)) {
                $shown[$problem] += ['payment_method' => self::method(Library::named($refused)) + ['shared_payment_granted_token' => null]] + ($problem === 'last_payment_error' ? ['payment_method_type' => $refused['type'] ?? null] : []);
            }
        }

        return $shown;
    }

    /**
     * An error, in the words for a customer.
     *
     * @param  array<array-key, mixed>  $error
     * @return array<array-key, mixed>
     */
    public static function error(array $error): array
    {
        if (is_array($error['payment_method'] ?? null)) {
            $error['payment_method'] = self::method(Library::named($error['payment_method'])) + ['shared_payment_granted_token' => null];
        }
        if (is_array($error['payment_intent'] ?? null)) {
            $error['payment_intent'] = self::payment(Library::named($error['payment_intent']), $error['payment_method'] ?? null);
        }
        if (is_array($error['setup_intent'] ?? null)) {
            $error['setup_intent'] = self::setup(Library::named($error['setup_intent']), $error['payment_method'] ?? null);
        }
        $code = $error['code'] ?? null;
        $lacksMethod = $code === 'payment_intent_unexpected_state' && is_array($error['payment_intent'] ?? null) && ($error['payment_intent']['status'] ?? null) === 'requires_payment_method';
        $message = match (true) {
            ($error['decline_code'] ?? null) === 'insufficient_funds' => 'Your card has insufficient funds. Try a different card.',
            ($error['message'] ?? null) === 'Your card was declined.' => 'Your card has been declined.',
            $code === 'payment_intent_authentication_failure', $code === 'setup_intent_authentication_failure' => 'We are unable to authenticate your payment method. Please choose a different payment method and try again.',
            $code === 'payment_intent_unexpected_state', $code === 'setup_intent_unexpected_state' => 'A processing error occurred.',
            default => null,
        };
        if ($message !== null) {
            $error['message'] = $message;
        }

        return self::explained($error) + ($code === 'card_declined' || $lacksMethod ? ['shouldRetry' => false] : []);
    }

    /**
     * @param  array<array-key, mixed>  $error
     * @return array<array-key, mixed>
     */
    private static function explained(array $error): array
    {
        return $error + (is_string($error['code'] ?? null) ? ['doc_url' => 'https://stripe.com/docs/error-codes/'.str_replace('_', '-', $error['code'])] : []);
    }

    /**
     * A payment method, also one inside a token. Its checks come with the first payment.
     *
     * @param  array<string, mixed>  $method
     * @return array<string, mixed>
     */
    public static function method(array $method): array
    {
        unset($method['metadata']);
        if (is_array($method['card'] ?? null)) {
            unset($method['card']['fingerprint']);
            if (is_array($method['card']['checks'] ?? null)) {
                $method['card']['checks'] = array_map(fn (): null => null, $method['card']['checks']);
            }
        }

        return $method;
    }
}
