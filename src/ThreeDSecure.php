<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a charge and an attempt to save a card say about the customer's answer to their bank. Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/charges/object#charge_object-payment_method_details-card-three_d_secure
 */
final class ThreeDSecure
{
    /** The bank vouches for the customer. */
    public const VOUCHED = '05';

    /** Nobody asked, or the customer did not pass. */
    public const NOT_VOUCHED = '07';

    /** Somebody asked, and the bank of the customer does not take part. */
    public const ATTEMPTED = '06';

    /**
     * What the network says about a card that the bank does not know in 3D Secure. The liability moves all the same.
     *
     * @return array<string, string|null>
     */
    public static function attempted(): array
    {
        return [
            'authentication_flow' => null,
            'electronic_commerce_indicator' => self::ATTEMPTED,
            'result' => 'attempt_acknowledged',
            'result_reason' => null,
            'transaction_id' => Id::make('3ds'),
            'version' => '2.1.0',
        ];
    }

    /**
     * After the customer did what the bank wanted. Null when 3D Secure broke down.
     *
     * @return array<string, string|null>|null
     */
    public static function of(string $testCard): ?array
    {
        return match (true) {
            TestCards::failsToAuthenticate($testCard) => null,
            TestCards::isEnrolled($testCard) => self::details(isPassed: true),
            default => self::attempted(),
        };
    }

    /**
     * What a charge says although nobody asked the customer, for the few cards with which Stripe finds out by itself. Checked in Stripe test mode on 2027-01-01.
     *
     * @return array<string, string|null>|null
     */
    public static function unasked(string $testCard): ?array
    {
        return match (TestCards::securedAs($testCard)) {
            'frictionless' => ['authentication_flow' => 'frictionless'] + self::details(isPassed: true),
            'attempted' => self::attempted(),
            default => null,
        };
    }

    /**
     * What a charge says about an authentication that another provider made.
     *
     * @link https://docs.stripe.com/payments/payment-intents/three-d-secure-import
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    public static function brought(array $given): array
    {
        return [
            'authentication_flow' => null,
            'electronic_commerce_indicator' => $given['electronic_commerce_indicator'] ?? null,
            'result' => 'authenticated',
            'result_reason' => null,
            'transaction_id' => $given['transaction_id'] ?? null,
            'version' => $given['version'] ?? null,
        ];
    }

    /**
     * What the network of a card says about who is liable. Checked in Stripe test mode on 2026-12-30.
     *
     * When nobody asked the customer, Visa has 02 without the customer for accounts in the United States, Japan, Australia and Singapore, and 07 for those in Great Britain and France. Checked on 2026-12-31.
     *
     * @param  array<string, mixed>|null  $authentication
     */
    public static function indicator(string $brand, ?array $authentication, bool $isOffSession): ?string
    {
        $given = $authentication['electronic_commerce_indicator'] ?? null;

        return match (true) {
            $authentication === null => ['mastercard' => '00', 'visa' => $isOffSession ? '02' : self::NOT_VOUCHED][$brand] ?? null,
            $given === self::ATTEMPTED && in_array($brand, ['amex', 'discover'], true) => null,
            default => is_string($given) ? $given : null,
        };
    }

    /** @return array<string, string|null> */
    public static function details(bool $isPassed): array
    {
        return [
            'authentication_flow' => 'challenge',
            'electronic_commerce_indicator' => $isPassed ? self::VOUCHED : self::NOT_VOUCHED,
            'result' => $isPassed ? 'authenticated' : 'failed',
            'result_reason' => $isPassed ? null : 'canceled',
            'transaction_id' => Id::make('3ds'),
            'version' => '2.1.0',
        ];
    }
}
