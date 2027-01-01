<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What Stripe says about single values that its specification does not: how large a number can be, which moments have to be over and how an
 * ID from elsewhere looks. They hold whatever else the request is about, so a value for another type of payment method is checked too.
 *
 * Checked in Stripe test mode on 2027-01-01.
 *
 * @internal
 */
final class ValueRules
{
    /** The least and the most, by the name of a parameter. */
    private const RANGES = [
        'payment_method_options[boleto][expires_after_days]' => [0, 60],
        'payment_method_options[card][three_d_secure][network_options][cartes_bancaires][cb_score]' => [0, 99],
        'payment_method_options[konbini][expires_after_days]' => [1, 60],
        'payment_method_options[oxxo][expires_after_days]' => [1, 7],
        'payment_method_options[payto][mandate_options][amount]' => [1, PHP_INT_MAX],
        'payment_method_options[pix][expires_after_seconds]' => [60, 1_209_600],
    ];

    /** The moments that cannot be still to come. */
    private const OVER = '/^(mandate_data\[customer_acceptance\]\[accepted_at\]|payment_details\[lodging_data\]\[\d+\]\[host\]\[registered_at\])$/';

    private const LODGING_COUNTRY = '/^payment_details\[lodging_data\]\[\d+\]\[host\]\[country_of_domicile\]$/';

    private const SUFFIX_KANA = 'payment_method_options[card][statement_descriptor_suffix_kana]';

    private const THREE_D_SECURE = 'payment_method_options[card][three_d_secure]';

    private const ON_INTENTS = '#^/v1/((payment|setup)_intents(/|$)|checkout/sessions$)#';

    /** @param  array<array-key, mixed>  $beside  The values in the same place. */
    public static function ensure(string $name, string $value, array $beside, string $path): void
    {
        if (preg_match(self::ON_INTENTS, $path) !== 1) {
            OtherValueRules::ensure($name, $value, $path);

            return;
        }
        if ($name === 'payment_method_options[pix][expires_after_seconds]' && preg_match('/^\d+$/', $value) === 1 && (int) $value < 60) { // Checked in Stripe test mode on 2027-01-01.
            throw StripeError::refusedValue("This value must be greater than or equal to 60 (it currently is '{$value}').", $name);
        }
        if (isset(self::RANGES[$name]) && preg_match('/^-?\d{1,18}$/', $value) === 1) {
            StripeError::ensureWithin((int) $value, self::RANGES[$name], $name);
        }
        if (preg_match(self::OVER, $name) === 1 && preg_match('/^\d{1,18}$/', $value) === 1 && (int) $value > Clock::now()) {
            throw StripeError::refusedValue('Invalid timestamp: must be an integer Unix timestamp in the past.', $name);
        }
        if (preg_match(self::LODGING_COUNTRY, $name) === 1 && ! Countries::has(strtoupper($value))) {
            throw StripeError::refusedValue("Country '{$value}' is unknown. Try using a 2-character alphanumeric country code instead, such as 'US', 'EG', or 'GB'. A full list of country codes is available at https://stripe.com/docs/api/country_codes", $name);
        }
        if ($name === self::SUFFIX_KANA && preg_match('/^[\p{Katakana}\p{Hiragana}ー・ 　.\x{FF61}-\x{FF9F}\x{2010}-\x{2015}-]+$/u', $value) !== 1) {
            throw StripeError::refusedValue('This field may contain only katakana, spaces, dashes and dots.', $name, 'invalid_characters');
        }
        if (str_starts_with($name, 'payment_method_options[pix][mandate_options]')) {
            self::ensurePix($name, $value);
        }
        if (preg_match('/^payment_method_options\[payto\]\[mandate_options\]\[(start|end)_date\]$/', $name) === 1 && ! self::isDate($value)) {
            throw StripeError::refusedValue('Invalid date string parameter. The format required is YYYY-MM-DD', $name, ! str_contains($path, 'payment_intents') ? 'setup_intent_invalid_parameter' : 'payment_intent_invalid_parameter');
        }
        if (str_starts_with($name, self::THREE_D_SECURE)) {
            self::ensureThreeDSecure($name, $value, $beside);
        }
    }

    private static function ensurePix(string $name, string $value): void
    {
        if (str_ends_with($name, '[currency]') && $value !== 'brl') {
            throw StripeError::refusedValue("Invalid currency: {$value}. Stripe currently supports these currencies: brl", $name);
        }
        if (str_ends_with($name, '_date]') && ! self::isDate($value)) {
            throw StripeError::refusedValue("This value must match the regex pattern. (/\\A\\d{4}-\\d{2}-\\d{2}\\z/ does not match for the value {$value}).", $name);
        }
    }

    /**
     * @link https://docs.stripe.com/payments/payment-intents/three-d-secure-import
     *
     * @param  array<array-key, mixed>  $beside
     */
    private static function ensureThreeDSecure(string $name, string $value, array $beside): void
    {
        $version = $beside['version'] ?? null;
        if (! is_string($version) || ! isset($beside['cryptogram'], $beside['transaction_id'])) {
            return; // Something is missing, which Stripe says first.
        }
        if ($name === self::THREE_D_SECURE.'[cryptogram]' && ! self::isBase64($value)) {
            throw StripeError::refusedValue('The 3D Secure cryptogram must be a 28-character base64-encoded value.', $name);
        }
        if ($name !== self::THREE_D_SECURE.'[transaction_id]') {
            return;
        }
        if (str_starts_with($version, '1.') && ! self::isBase64($value)) {
            throw StripeError::refusedValue('For 3D Secure 1, the transaction ID must be a 28-character base64-encoded value, if provided.', $name);
        }
        if (str_starts_with($version, '2.') && preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $value) !== 1) {
            throw StripeError::refusedValue('For 3D Secure 2, the transaction ID must be an RFC 4122 UUID with lowercase letters.', $name);
        }
    }

    private static function isBase64(string $value): bool
    {
        return preg_match('#^[A-Za-z0-9+/]{26,28}={0,2}$#', $value) === 1 && strlen($value) === 28;
    }

    private static function isDate(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;
    }
}
