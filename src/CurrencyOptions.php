<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The amounts that prices, coupons and shipping rates have in other currencies, which all follow the same rules.
 *
 * The rules were checked in Stripe test mode on 2026-12-29.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/currencies/localize-prices/manual-currency-prices
 */
final class CurrencyOptions
{
    /**
     * @param  string  $key  The currency that a request names.
     * @param  string  $own  The one that the amount is in already.
     */
    public static function ensureKey(string $key, string $own, string $param, ?Parameters $params = null): void
    {
        if (strtolower($key) !== $key) {
            throw StripeError::refusedValue("Currencies have small letters in currency_options: '{$key}'.", 'currency_options');
        }
        if (preg_match('/^[a-z]{3}$/', $key) !== 1) {
            throw $params?->unsupported("the currency '{$key}' (Stripe documents three-letter codes)") ?? StripeError::refusedValue("There is no currency '{$key}'.", 'currency_options');
        }
        if ($key === $own) {
            throw StripeError::refusedValue("It is in {$own} already, so currency_options cannot have that too.", $param);
        }
    }

    public static function cannotChange(string $param): StripeError
    {
        return StripeError::refusedValue('An amount in currency_options cannot change. An update can only add currencies.', $param);
    }

    /**
     * The options of a coupon, a promotion code or a shipping rate, together with those that it has.
     *
     * @param  array<array-key, mixed>  $given  What holds the currency_options in the request.
     * @param  array<string, array<array-key, mixed>>  $known  By currency, with its own.
     * @param  string  $param  What the request calls them.
     * @param  string  $needs  What every currency has to say.
     * @return array<string, array<array-key, mixed>>
     */
    public static function added(array $given, string $own, array $known, string $param, string $needs): array
    {
        $new = is_array($given['currency_options'] ?? null) ? Library::named($given['currency_options']) : [];
        foreach ($new as $currency => $option) {
            self::ensureKey((string) $currency, $own, "{$param}[{$currency}]");
            if (isset($known[$currency])) {
                throw self::cannotChange("{$param}[{$currency}]");
            }
            $option = is_array($option) ? $option : [];
            if (! isset($option[$needs])) {
                throw StripeError::missingParameter("{$param}[{$currency}][{$needs}]");
            }
            if (is_int($option[$needs]) && $option[$needs] < 0) {
                throw StripeError::refusedValue('Invalid non-negative integer', "{$param}[{$currency}][{$needs}]");
            }
            $known[$currency] = $option + ($needs === 'amount' ? ['tax_behavior' => 'unspecified'] : []);
        }
        ksort($known);

        return $known;
    }
}
