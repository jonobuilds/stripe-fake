<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a value has to look like in a request about a connected account or one of its persons. Checked in Stripe test mode on 2027-01-01.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/accounts/create
 */
final class AccountValueRules
{
    /** The fields of an individual and a company are checked as those of a person. */
    private const OF_SOMEONE = '/^(individual|company)\[([a-z_0-9]+)\]/';

    private const PLACES = '/^((registered_|administrative_|physical_)?address|principal_place_of_business|business_profile\[support_address\])\[country\]$/';

    private const MOMENTS = '/^((\w+\[)?\w*tos_acceptances?\]?(\[account\])?|(directorship|ownership|representative)_declaration|settings\[\w+\]\[tos_acceptance\])\[(date|ip)\]$/';

    private const KANA = '/^[\p{Katakana}\p{Hiragana}ー・ 　.\x{FF61}-\x{FF9F}\x{2010}-\x{2015}-]+$/u';

    private const RANGES = [
        '/^(dob|registration_date)\[day\]$/' => [1, 31],
        '/^(dob|registration_date)\[month\]$/' => [1, 12],
        '/^business_profile\[(estimated_worker_count|monthly_estimated_revenue\]\[amount)\]$/' => [0, PHP_INT_MAX],
        '/^settings\[payouts\]\[schedule\]\[(monthly_anchor|monthly_payout_days\]\[\d+)\]$/' => [1, 31],
        '/^settings\[payouts\]\[schedule\]\[delay_days\]$/' => [PHP_INT_MIN, 31],
    ];

    public static function ensure(string $full, string $value): void
    {
        $name = (string) preg_replace(self::OF_SOMEONE, '$2', $full);
        if (preg_match('/^-?\d{1,18}$/', $value) === 1) {
            self::ensureNumber($name, $full, (int) $value);
        }
        if (preg_match(self::PLACES, $name) === 1 || ($name === 'nationality' && strlen($value) !== 2)) {
            OtherValueRules::ensureCountry($value, $full);
        }
        if (in_array($name, ['email', 'business_profile[support_email]'], true) && ! RequestLimits::isEmail($value)) {
            throw StripeError::invalidEmail($value, $full);
        }
        if (preg_match(self::MOMENTS, $name, $moment) === 1 && end($moment) === 'ip' && filter_var($value, FILTER_VALIDATE_IP) === false) {
            throw StripeError::rule('Invalid IP address.', $full);
        }
        if (preg_match('/^address_(kana|kanji)\[(\w+)\]$/', $name, $part) === 1) {
            self::ensureJapanese($part[1], $part[2], $value, $full);
        }
        if (in_array($name, ['default_currency', 'business_profile[annual_revenue][currency]', 'business_profile[monthly_estimated_revenue][currency]'], true)) {
            Currencies::ensure($value, $full);
        }
        if (preg_match('/^((first|last)_name_kana|name_kana|settings\[(payments|card_payments)\]\[statement_descriptor\w*_kana\])$/', $name) === 1 && preg_match(self::KANA, $value) !== 1) {
            throw StripeError::refusedValue('This field may contain only katakana, spaces, dashes and dots.', $full, 'invalid_characters');
        }
        self::ensureSomeone($name, $full, $value);
        self::ensureBusiness($name, $value);
    }

    /** An empty text, where Stripe says something else about it than that it is empty, or takes it. */
    public static function ensureNotEmpty(string $full, string $path): void
    {
        if ($full === 'external_account') {
            throw StripeError::refusedValue('Invalid external_account object: must be a dictionary or a non-empty string. See API docs at https://stripe.com/docs', $full);
        }
        if (str_starts_with($full, 'groups[')) {
            throw StripeError::rule('The payments_pricing account group cannot be unset without specifying the new pricing behavior. Use the dashboard to unset the payments_pricing group and configure custom pricing.');
        }
        if ($full === 'settings[sepa_debit_payments][creditor_id]') {
            throw StripeError::refusedValue('SEPA creditor id provided is invalid.', $full);
        }
        $name = (string) preg_replace(self::OF_SOMEONE, '$2', $full);
        if (preg_match('/^address_(kana|kanji)\[country\]$/', $name, $part) === 1) {
            self::ensureJapanese($part[1], 'country', '', $full);
        }
        if (($name === 'email' && $name === $full && ! str_contains($path, '/persons')) || $name === 'business_profile[support_email]') {
            throw StripeError::invalidEmail('', $full);
        }
        if (preg_match(self::MOMENTS, $name, $moment) === 1 && end($moment) === 'ip') {
            throw StripeError::rule('Invalid IP address.', $full);
        }
        if (in_array($name, ['default_currency', 'business_profile[annual_revenue][currency]', 'business_profile[monthly_estimated_revenue][currency]'], true)) {
            Currencies::ensure('', $full);
        }
        if (in_array($name, ['id_number', 'nationality', 'person_token', 'us_cfpb_data[self_identified_gender]', 'us_cfpb_data[ethnicity_details][ethnicity_other]', 'us_cfpb_data[race_details][race_other]', 'account_token', 'business_profile[annual_revenue][fiscal_year_end]', 'business_profile[mcc]', 'business_profile[support_phone]', 'settings[branding][icon]'], true)) {
            throw StripeError::emptyParameter($full);
        }
    }

    /** What a new person can have empty, though the specification does not say so. */
    public static function canBeEmpty(string $name): bool
    {
        return preg_match('/^(address\[(city|line1|line2|state)\]|address_(kana|kanji)\[(?!country)\w+\]|email|(first|last)_name_(kana|kanji)|full_name_aliases\[\d+\]|gender|verification\[document\]\[back\])$/', $name) === 1;
    }

    private static function ensureNumber(string $name, string $full, int $value): void
    {
        foreach (self::RANGES as $names => $range) {
            if (preg_match($names, $name) === 1) {
                StripeError::ensureWithin($value, $range, $full);
            }
        }
        if (preg_match(self::MOMENTS, $name, $moment) === 1 && end($moment) === 'date' && $value < 1) {
            throw StripeError::refusedValue('Invalid timestamp: must be an integer', $full);
        }
        if ($name === 'business_profile[annual_revenue][amount]' && ($value < 0 || $value >= 100_000_000_000_000)) {
            throw StripeError::refusedValue('`annual_revenue.amount` must be a non-negative integer and less than 100000000000000.', $full);
        }
        $least = ['dob[year]' => 1_900, 'registration_date[year]' => 1_000][$name] ?? null;
        if ($least !== null && $value < $least) {
            throw StripeError::refusedValue('This value must be greater than or equal to '.number_format($least)." (it currently is '{$value}').", $full);
        }
        if ($least !== null && $value > (int) gmdate('Y', Clock::now())) {
            throw $name === 'dob[year]'
                ? StripeError::refusedValue('Date of birth must be in the past', $full)
                : StripeError::refusedValue('Registration date must be in the past', str_replace('[year]', '[registration_date]', $full));
        }
    }

    private static function ensureJapanese(string $script, string $part, string $value, string $param): void
    {
        if ($part === 'country' && $value !== 'JP') {
            throw StripeError::refusedValue("'{$value}' is not a valid country for a Japanese address ('JP' required).", $param);
        }
        if ($part === 'postal_code' && preg_match('/^\d{3}-?\d{4}$/', $value) !== 1) {
            throw StripeError::refusedValue('Invalid postal_code for Japan.', $param, 'postal_code_invalid');
        }
        if (in_array($part, $script === 'kana' ? ['city', 'state', 'town'] : ['city', 'state'], true)) {
            TerminalRules::ensureScript($value, $param, $script);
        }
    }

    private static function ensureSomeone(string $name, string $full, string $value): void
    {
        if ($name === 'gender' && ! in_array($value, ['female', 'male'], true)) {
            $called = $name === $full ? 'gender' : 'legal_entity[gender]';
            throw StripeError::refusedValue("International regulations require that {$called} is specified as either 'female' or 'male'.", $full);
        }
        if ($name === 'ssn_last_4' && preg_match('/^\d{4}$/', $value) !== 1) {
            throw StripeError::refusedValue('Invalid SSN last 4. SSN last 4 must be exactly four digits', $full);
        }
        if ($name === 'relationship[percent_ownership]' && is_numeric($value) && (float) $value < 0) {
            throw StripeError::refusedValue('Invalid non-negative decimal', $full);
        }
        if ($name === 'relationship[percent_ownership]' && is_numeric($value) && (float) $value > 100) {
            $shown = str_contains($value, '.') ? $value : "{$value}.0";
            throw StripeError::refusedValue("This value must be less than or equal to 100 (it currently is '{$shown}').", $full, 'parameter_invalid_integer');
        }
        if (preg_match('/^verification\[(additional_)?document\]\[(back|front)\]$/', $name) === 1 && preg_match('/^file_/', $value) !== 1) {
            throw StripeError::refusedValue('The file must be entered as a file upload ID.', $full);
        }
    }

    private static function ensureBusiness(string $name, string $value): void
    {
        if (preg_match('/^settings\[branding\]\[((primary|secondary)_color)\]$/', $name, $color) === 1 && preg_match('/^#[0-9a-f]{6}$/i', $value) !== 1) {
            throw StripeError::refusedValue("Invalid hex color: {$value}; must have structure like \\#ffffff", "business_profile[{$color[1]}]");
        }
        if ($name === 'business_profile[url]' && preg_match('#^https?://#i', $value) === 1 && preg_match('/[^\x00-\x7F]/', $value) === 1) {
            throw StripeError::refusedValue('Invalid URL: Non-ASCII characters in URLs must be percent-encoded in order for the URL to be valid.', $name, 'url_invalid');
        }
        if ($name === 'business_profile[url]' && ! self::isAddress($value)) {
            throw StripeError::refusedValue('Not a valid URL', $name, 'url_invalid');
        }
        if ($name === 'business_profile[specified_commercial_transactions_act_url]' && preg_match('#^https?://#i', $value) !== 1) {
            throw StripeError::refusedValue('Invalid URL: An explicit scheme (such as https) must be provided.', $name, 'url_invalid');
        }
        if ($name === 'business_profile[annual_revenue][fiscal_year_end]' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            throw StripeError::refusedValue("Invalid date string {$value}. Format required is YYYY-MM-DD", $name);
        }
        if (str_starts_with($name, 'groups[')) {
            throw StripeError::rule("No such account_group: {$value}", code: 'resource_missing');
        }
        if ($name === 'tos_acceptance[service_agreement]' && ! in_array($value, ['full', 'recipient'], true)) {
            throw StripeError::refusedValue("`{$value}` is not a valid type of service_agreement. You can specify `full` or `recipient`. For more information, see https://stripe.com/docs/connect/service-agreement-types.", $name);
        }
        if ($name === 'settings[sepa_debit_payments][creditor_id]' && preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{3}[A-Z0-9]{1,28}$/', $value) !== 1) {
            throw StripeError::refusedValue('SEPA creditor id provided is invalid.', $name);
        }
        $isShort = $name === 'settings[card_payments][statement_descriptor_prefix]';
        if ($isShort || $name === 'settings[payments][statement_descriptor]') {
            self::ensureDescriptor($value, $name, ...($isShort ? [2, 10, ' prefix'] : [5, 22, '']));
        }
    }

    /** @link https://docs.stripe.com/get-started/account/statement-descriptors#requirements */
    private static function ensureDescriptor(string $value, string $param, int $least, int $most, string $called): void
    {
        $length = mb_strlen($value);
        $problem = match (true) {
            $length > $most => "{$called} must be at most {$most} characters. {$value} is {$length} characters long.",
            $length < $least => " must be at least {$least} characters. {$value} is {$length} characters long.",
            preg_match('/[<>]/', $value) === 1 => ' cannot include < or >.',
            preg_match('/[*"\'\\\\]/', $value, $sign) === 1 => " cannot include {$sign[0]}.",
            preg_match('/[a-z]/i', $value) !== 1 => ' must contain at least one Latin character.',
            default => null,
        };
        if ($problem !== null) {
            throw StripeError::refusedValue("The statement descriptor{$problem}", $param);
        }
    }

    /** An address on the web that others can open. Stripe does not take example.com either, which the fake does because tests are full of it. */
    private static function isAddress(string $value): bool
    {
        $host = preg_match('#^https?://\S+$#i', $value) === 1 ? parse_url($value, PHP_URL_HOST) : null;

        return is_string($host) && preg_match('/^([a-z\d_-]+\.)+[a-z][a-z\d-]+$/i', $host) === 1 && preg_match('/^(www\.)?stripe\.com$/i', $host) !== 1;
    }
}
