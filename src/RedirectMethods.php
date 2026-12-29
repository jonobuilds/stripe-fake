<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use stdClass;

/**
 * The ways to pay for which the customer goes to another page and comes back: what they take, what Stripe shows about them, and how they
 * fail there.
 *
 * Checked in Stripe test mode on 2026-12-29, with the page on which Stripe lets you approve or refuse a test payment. Klarna and Pay by
 * Bank have pages of their own there, so how a payment with one of those two ends follows the documentation only.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/payment-methods/payment-method-support
 */
final class RedirectMethods
{
    /** The currencies of each, or null for any. Which of them your account can use also depends on your country. */
    private const CURRENCIES = [
        'amazon_pay' => null, // https://docs.stripe.com/payments/amazon-pay
        'bancontact' => ['eur'],
        'eps' => ['eur'],
        'ideal' => ['eur'],
        'klarna' => ['aud', 'cad', 'chf', 'czk', 'dkk', 'eur', 'gbp', 'nok', 'nzd', 'pln', 'ron', 'sek', 'usd'], // https://docs.stripe.com/payments/klarna
        'p24' => ['eur', 'pln'],
        'pay_by_bank' => ['eur', 'gbp'],
        'paypal' => ['aud', 'cad', 'chf', 'czk', 'dkk', 'eur', 'gbp', 'hkd', 'nok', 'nzd', 'pln', 'sek', 'sgd', 'usd'], // https://docs.stripe.com/payments/paypal
        'revolut_pay' => ['dkk', 'eur', 'gbp', 'huf', 'pln', 'ron'], // https://docs.stripe.com/payments/revolut-pay
        'twint' => ['chf'],
    ];

    /** Those that can hold the money until you capture it. */
    private const CAN_WAIT = ['amazon_pay', 'klarna', 'paypal', 'revolut_pay'];

    /** What the error says when the customer does not approve the payment. */
    private const REFUSALS = [
        'bancontact' => 'payment_method_provider_decline',
        'eps' => 'payment_method_provider_decline',
        'p24' => 'payment_intent_authentication_failure',
        'paypal' => 'payment_intent_authentication_failure',
        'twint' => 'payment_method_provider_decline',
    ];

    private const MESSAGES = [
        'payment_intent_authentication_failure' => 'The payment method failed authentication.',
        'payment_method_customer_decline' => 'The customer did not approve the payment.',
        'payment_method_provider_decline' => 'The provider of the payment method declined the payment.',
    ];

    /** Those that then leave no charge. */
    private const WITHOUT_CHARGE = ['ideal', 'p24'];

    /** @return list<string> */
    public static function types(): array
    {
        return array_keys(self::CURRENCIES);
    }

    public static function isKnown(string $type): bool
    {
        return array_key_exists($type, self::CURRENCIES);
    }

    /** @return list<string>|null Null for any. */
    public static function currencies(string $type): ?array
    {
        return self::CURRENCIES[$type];
    }

    public static function canWait(string $type): bool
    {
        return in_array($type, self::CAN_WAIT, true);
    }

    /** @return array<string, string> */
    public static function refusal(string $type): array
    {
        $code = self::REFUSALS[$type] ?? 'payment_method_customer_decline';

        return [
            'type' => self::leavesCharge($type) ? 'card_error' : 'invalid_request_error',
            'code' => $code,
            ...(self::leavesCharge($type) ? ['decline_code' => 'generic_decline'] : []),
            'message' => self::MESSAGES[$code],
            'payment_method_type' => $type,
        ];
    }

    public static function leavesCharge(string $type): bool
    {
        return ! in_array($type, self::WITHOUT_CHARGE, true);
    }

    /** @return array<string, mixed> As a payment shows it. */
    public static function options(string $type): array
    {
        return match ($type) {
            'amazon_pay' => ['express_checkout_element_session_id' => null],
            'bancontact' => ['preferred_language' => 'en'],
            'klarna' => ['preferred_locale' => null],
            'paypal' => ['preferred_locale' => null, 'reference' => null],
            default => [],
        };
    }

    /**
     * What the payment method says about itself. Only PayPal says more once it has paid.
     *
     * @return array<string, mixed>|stdClass
     */
    public static function method(PaymentMethod $method): array|stdClass
    {
        return match ($method->type()) {
            'eps', 'p24' => ['bank' => null],
            'ideal' => ['bank' => null, 'bic' => null],
            'paypal' => $method->isApproved
                ? ['country' => 'FR', 'payer_email' => $method->billingDetails->email(), 'payer_id' => 'STRIPEFAKE123']
                : ['country' => null, 'payer_email' => null, 'payer_id' => null],
            default => new stdClass,
        };
    }

    /**
     * What the charge says about it, with the names and banks of Stripe's test page.
     *
     * @param  bool  $isPaid  Whether the customer approved it.
     * @param  bool  $isTaken  Whether the money was taken, and is not only on hold.
     * @return array<string, mixed>|stdClass
     */
    public static function charge(PaymentMethod $method, string $transaction, bool $isPaid, bool $isTaken): array|stdClass
    {
        return match ($method->type()) {
            'amazon_pay', 'revolut_pay' => ['funding' => ['type' => null], 'transaction_id' => $transaction],
            'bancontact' => [
                ...($isPaid ? ['bank_code' => 'VAPE', 'bank_name' => 'VAN DE PUT & CO', 'bic' => 'VAPEBE22'] : ['bank_code' => null, 'bank_name' => null, 'bic' => null]),
                'generated_sepa_debit' => null,
                'generated_sepa_debit_mandate' => null,
                'iban_last4' => $isPaid ? '7061' : null,
                'preferred_language' => 'en',
                'verified_name' => $isPaid ? 'Jenny Rosen' : null,
            ],
            'eps' => ['bank' => null, 'verified_name' => $isPaid ? 'Jenny Rosen' : null],
            'ideal' => ['bank' => 'rabobank', 'bic' => 'RABONL2U', 'generated_sepa_debit' => null, 'generated_sepa_debit_mandate' => null, 'iban_last4' => '5264', 'transaction_id' => "test_{$transaction}", 'verified_name' => 'John Smith'],
            'klarna' => ['payer_details' => null, 'payment_method_category' => null, 'preferred_locale' => null], // Which of its offers the customer chose is not known here.
            'p24' => ['bank' => 'ing', 'reference' => 'P24-000-000-000', 'verified_name' => 'Jenny Rosen'],
            'paypal' => [
                'country' => $isPaid ? 'FR' : null,
                'payer_email' => $isPaid ? $method->billingDetails->email() : null,
                'payer_id' => $isPaid ? 'STRIPEFAKE123' : null,
                'payer_name' => $isPaid ? 'Name Surname' : null,
                'seller_protection' => $isPaid ? ['dispute_categories' => ['product_not_received', 'fraudulent'], 'status' => 'eligible'] : null,
                'transaction_id' => $isTaken ? $transaction : null,
            ],
            default => new stdClass,
        };
    }
}
