<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What Stripe refuses about the shops and the configurations of readers. Checked in Stripe test mode on 2027-01-01.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/terminal/locations
 * @link https://docs.stripe.com/api/terminal/configuration
 */
final readonly class TerminalRules
{
    private const FEWEST_TIPS = 3;

    /** A word in kana has some, and one in kanji has some, or hiragana. */
    private const SCRIPTS = ['kana' => '/[\p{Hiragana}\p{Katakana}]/u', 'kanji' => '/[\p{Han}\p{Hiragana}]/u'];

    /** @param  array<string, mixed>  $given */
    public static function ensureNames(array $given, bool $isInJapan): void
    {
        foreach (self::SCRIPTS as $script => $letters) {
            $name = "display_name_{$script}";
            if (array_key_exists($name, $given) && ! $isInJapan) {
                throw StripeError::rule('You cannot specify `display_name_kana` or `display_name_kanji` for a Location without a Japanese address.');
            }
            self::ensureScript($given[$name] ?? null, $name, $script);
            $address = is_array($given["address_{$script}"] ?? null) ? $given["address_{$script}"] : [];
            if (array_key_exists('country', $address) && $address['country'] !== 'JP') {
                $country = is_string($address['country']) ? $address['country'] : '';
                throw StripeError::refusedValue("'{$country}' is not a valid country for a Japanese address ('JP' required).", "address_{$script}[country]");
            }
            foreach ($script === 'kana' ? ['city', 'state', 'town'] : ['city', 'state'] as $part) {
                self::ensureScript($address[$part] ?? null, "address_{$script}[{$part}]", $script);
            }
        }
    }

    /** @param  array<string, mixed>  $given */
    public static function ensureAnAddress(array $given): void
    {
        $isInJapan = isset($given['address_kana']) || isset($given['address_kanji']);
        if ($isInJapan && isset($given['address'])) {
            throw StripeError::rule('You cannot specify address when passing address_kana or address_kanji.');
        }
        if (! $isInJapan && ! isset($given['address'])) {
            throw StripeError::rule('You must specify at least one of `address`, `address_kana`, or `address_kanji`.', null, 'parameter_missing');
        }
        if (! $isInJapan && ! isset($given['display_name'])) {
            throw StripeError::rule('You must specify `display_name` when providing `address`.', null, 'parameter_missing');
        }
        self::ensureNames($given, $isInJapan);
        if ($isInJapan) {
            self::ensureAName($given);
        }
    }

    /** @param  array<string, mixed>  $given */
    public static function ensureAName(array $given): void
    {
        if (! isset($given['display_name']) && ! isset($given['display_name_kana']) && ! isset($given['display_name_kanji'])) {
            throw StripeError::rule('You must specify at least one of `display_name`, `display_name_kana`, or `display_name_kanji`.', null, 'parameter_missing');
        }
    }

    public static function otherCountry(string $param): StripeError
    {
        return StripeError::refusedValue("A Location's country can't be changed after creation. Create a new Location for a different country.", $param);
    }

    /** @param  array<string, mixed>  $given */
    public static function ensureConfiguration(array $given): void
    {
        $passcode = is_array($given['reader_security'] ?? null) ? $given['reader_security']['admin_menu_passcode'] ?? null : null;
        if (is_string($passcode) && preg_match('/^\d{5}$/', $passcode) !== 1) {
            throw StripeError::rule('Invalid passcode provided. Admin menu passcodes must be 5 digits.', 'reader_security[admin_menu_passcode]');
        }
        foreach (is_array($given['tipping'] ?? null) ? $given['tipping'] : [] as $currency => $tips) {
            $tips = is_array($tips) ? $tips : [];
            foreach (['fixed_amounts', 'percentages'] as $name) {
                if (is_array($tips[$name] ?? null) && count($tips[$name]) < self::FEWEST_TIPS) {
                    throw StripeError::refusedValue("Array tipping[{$currency}][{$name}] must contain at least ".self::FEWEST_TIPS.' elements.', "tipping[{$currency}][{$name}]");
                }
            }
            if (isset($tips['smart_tip_threshold']) && ! isset($tips['fixed_amounts'], $tips['percentages'])) {
                throw StripeError::rule('If `smart_tip_threshold` is set for a currency, `fixed_amounts` and `percentages` must also be set.', "tipping[{$currency}]");
            }
        }
        $network = is_array($given['wifi'] ?? null) ? $given['wifi'] : null;
        if ($network !== null) {
            self::ensureNetwork($network);
        }
    }

    /** @param  array<array-key, mixed>  $network */
    private static function ensureNetwork(array $network): void
    {
        $type = is_string($network['type'] ?? null) ? $network['type'] : '';
        foreach (['enterprise_eap_peap', 'enterprise_eap_tls', 'personal_psk'] as $name) {
            if ($name !== $type && isset($network[$name])) {
                throw StripeError::rule("The provided `wifi[{$name}]` data does not correspond to the passed `type`, `{$type}`.", "wifi[{$name}]");
            }
        }
        if (! is_array($network[$type] ?? null)) {
            throw StripeError::rule('Provide the WiFi configuration hash that matches the name of the WiFi type.', 'wifi[type]');
        }
        $password = $network[$type]['password'] ?? null;
        if ($type === 'personal_psk' && is_string($password) && (strlen($password) < 8 || strlen($password) > 63)) {
            throw StripeError::refusedValue('WPA WiFi password must have a minimum of 8 characters and a maximum of 63 characters.', 'wifi[personal_psk][password]');
        }
    }

    private static function ensureScript(mixed $value, string $param, string $script): void
    {
        if (is_string($value) && $value !== '' && preg_match(self::SCRIPTS[$script], $value) !== 1) {
            throw StripeError::refusedValue('Invalid string: must provide a '.ucfirst($script).' variation.', $param);
        }
    }
}
