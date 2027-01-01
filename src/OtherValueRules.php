<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a value has to look like in a request about Terminal, Issuing or Treasury: numbers within limits, countries, and email and IP addresses.
 * Checked in Stripe test mode on 2027-01-01.
 *
 * @internal
 */
final class OtherValueRules
{
    /** The least and the most, by the path and the name of a parameter. */
    private const RANGES = [
        '#^/v1/terminal/configurations#' => [
            '/^reboot_window\[(start|end)_hour\]$/' => [0, 23],
            '/^tipping\[\w+\]\[smart_tip_threshold\]$/' => [1, 99_999_999],
        ],
        '#^/v1/(test_helpers/)?terminal/readers/#' => [
            '/^(amount_tip|(process|collect)_config\[tipping\]\[amount_eligible\]|cart\[(tax|total)\]|cart\[line_items\]\[\d+\]\[amount\])$/' => [PHP_INT_MIN, 99_999_999],
            '/^cart\[line_items\]\[\d+\]\[quantity\]$/' => [1, 9_999],
            '/^(amount_tip|(process|collect)_config\[tipping\]\[amount_eligible\])$/' => [0, 99_999_999],
            '/^amount$/' => [1, 99_999_999],
        ],
        '#^/v1/treasury/outbound_transfers$#' => ['/^amount$/' => [1, 9_999_999_999]],
        '#^/v1/treasury/(inbound_transfers|outbound_payments)$#' => ['/^amount$/' => [PHP_INT_MIN, 9_999_999_999]], // It says something else about 0.
        '#^/v1/test_helpers/treasury/received_(credits|debits)$#' => ['/^amount$/' => [1, 9_999_999_999]],
        '#^/v1/issuing/cardholders#' => ['/^individual\[dob\]\[day\]$/' => [1, 31], '/^individual\[dob\]\[month\]$/' => [1, 12]],
        '#^/v1/issuing/disputes#' => ['/^amount$/' => [1, 99_999_999]],
        '#^/v1/test_helpers/issuing/transactions/create_force_capture$#' => ['/^amount$/' => [1, 99_999_999]],
        '#^/v1/test_helpers/issuing/#' => [
            '/^(capture|final|increment|refund|reverse)_amount$/' => [1, PHP_INT_MAX],
            '/^purchase_details\[(lodging\]\[nights|receipt\]\[\d+\]\[(total|unit_cost))\]$/' => [1, PHP_INT_MAX],
            '/\[odometer\]$/' => [0, PHP_INT_MAX],
        ],
        '#^/v1/issuing/cards#' => ['/^lifecycle_controls\[cancel_after\]\[payment_count\]$/' => [1, 100]],
    ];

    private const ACCOUNTS = '#^/v1/accounts(/[^/]+(/persons(/[^/]+)?)?)?$#';

    private const EMAILS = '#^/v1/treasury/.+ destination_payment_method_data\[billing_details\]\[email\]$#';

    private const COUNTRIES = '#^/v1/(treasury/.+ destination_payment_method_data\[billing_details\]\[address\]|issuing/cards \Kshipping\[address\])\[country\]$#';

    private const ADDRESSES = '#^/v1/(treasury/.+ end_user_details\[ip_address\]|issuing/cardholders.* individual\[card_issuing\]\[user_terms_acceptance\]\[ip\])$#';

    /** The moments that Stripe does not take before 1970. */
    private const MOMENTS = '/^(individual\[card_issuing\]\[user_terms_acceptance\]\[date|purchase_details\[\w+\]\[\w+_at|evidence\[\w+\]\[\w+_at)\]$/';

    /** What an update of a card or a cardholder cannot unset, though the specification takes an empty text. */
    private const FIXED = '/^((billing|shipping)\[.+|personalization_design|pin\[encrypted_number\])$/';

    /** An empty text, where Stripe says something else about it than that it is empty. */
    public static function ensureNotEmpty(string $name, string $path): void
    {
        if (preg_match(self::ACCOUNTS, $path) === 1) {
            AccountValueRules::ensureNotEmpty($name, $path);
        }
        if (preg_match('#^/v1/issuing/(cards|cardholders)(/[^/]+)?$#', $path, $place) !== 1) {
            return;
        }
        $isUpdate = isset($place[2]);
        if (in_array($name, ['individual[first_name]', 'individual[last_name]'], true)) {
            self::ensureHolder($name, '');
        }
        if ($name === 'individual[card_issuing][user_terms_acceptance][ip]') {
            throw StripeError::rule('Invalid IP address.', $name);
        }
        if (in_array($name, ['currency', 'spending_controls[spending_limits_currency]'], true)) {
            Currencies::ensure('', $name, 'usd');
        }
        if (! $isUpdate && in_array($name, ['phone_number', 'shipping[phone_number]'], true)) {
            PhoneNumbers::read('', $name);
        }
        if (! $isUpdate && $name === 'email') {
            throw StripeError::invalidEmail('', $name);
        }
        if ($isUpdate && preg_match(self::FIXED, $name) === 1) {
            throw StripeError::emptyParameter($name);
        }
    }

    public static function ensure(string $name, string $value, string $path): void
    {
        if (preg_match(self::ACCOUNTS, $path) === 1) {
            AccountValueRules::ensure($name, $value);
        }
        if (preg_match('#^/v1/(test_helpers/)?(terminal|issuing|treasury)/#', $path) !== 1) {
            return;
        }
        if (preg_match('/^-?\d{1,18}$/', $value) === 1) {
            foreach (self::RANGES as $paths => $ranges) {
                foreach (preg_match($paths, $path) === 1 ? $ranges : [] as $names => $range) {
                    if (preg_match($names, $name) === 1) {
                        StripeError::ensureWithin((int) $value, $range, $name);
                    }
                }
            }
        }
        if (preg_match('#^/v1/(test_helpers/)?issuing/#', $path) === 1) {
            self::ensureIssuing($name, $value, $path);
        }
        $place = "{$path} {$name}";
        if ($name === 'cart[currency]') {
            Currencies::ensure($value, $name);
        }
        if (preg_match(self::EMAILS, $place) === 1 && ! RequestLimits::isEmail($value)) {
            throw StripeError::invalidEmail($value, $name);
        }
        if (preg_match(self::COUNTRIES, $place) === 1) {
            self::ensureCountry($value, $name);
        }
        if (preg_match(self::ADDRESSES, $place) === 1 && filter_var($value, FILTER_VALIDATE_IP) === false) {
            throw StripeError::rule('Invalid IP address.', $name);
        }
    }

    private static function ensureIssuing(string $name, string $value, string $path): void
    {
        if (preg_match(self::MOMENTS, $name) === 1 && preg_match('/^-?\d{1,18}$/', $value) === 1 && (int) $value < 1) {
            throw StripeError::refusedValue('Invalid timestamp: must be an integer', $name);
        }
        if (str_contains($path, '/cardholders')) {
            self::ensureHolder($name, $value);
        }
        if ($name === 'spending_controls[spending_limits_currency]') {
            Currencies::ensure($value, $name, 'usd');
        }
        if (in_array($name, ['currency', 'merchant_currency'], true)) {
            Currencies::ensure($value, $name, str_ends_with($path, '/cards') && ! Currencies::isKnown($value) ? 'usd' : null);
        }
        if ($name === 'shipping[phone_number]') {
            PhoneNumbers::read($value, $name);
        }
        if ($name === 'merchant_data[country]' && ! Countries::has(strtoupper($value))) {
            throw StripeError::rule("Invalid country provided for address: '{$value}'. Please provide a 2-letter country code.");
        }
    }

    /** The names and the birthday of someone with a card. */
    private static function ensureHolder(string $name, string $value): void
    {
        if (preg_match('/^individual\[(first|last)_name\]$/', $name, $part) === 1 && preg_match('/\p{L}/u', $value) !== 1) {
            throw StripeError::rule("The '{$part[1]}_name' field must contain at least one letter.", $name);
        }
        if ($name !== 'individual[dob][year]' || preg_match('/^-?\d{1,18}$/', $value) !== 1) {
            return;
        }
        if ((int) $value < 1900) {
            throw StripeError::refusedValue("This value must be greater than or equal to 1,900 (it currently is '{$value}').", $name);
        }
        if ((int) $value > (int) gmdate('Y', Clock::now())) {
            throw StripeError::refusedValue('Date of birth must be in the past', $name);
        }
    }

    public static function ensureCountry(string $value, string $name): void
    {
        if (! Countries::has(strtoupper($value))) {
            throw StripeError::refusedValue("Country '{$value}' is unknown. Try using a 2-character alphanumeric country code instead, such as 'US', 'EG', or 'GB'. A full list of country codes is available at https://stripe.com/docs/api/country_codes", $name);
        }
    }
}
