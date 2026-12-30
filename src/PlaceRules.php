<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What Stripe needs to know about the address of a shop, by country.
 *
 * Checked in Stripe test mode on 2026-12-30. Stripe also looks up whether a postal code exists, and which state or province it belongs to. The
 * fake only refuses what cannot be a postal code of the country.
 *
 * @internal
 *
 * @link https://docs.stripe.com/terminal/fleet/locations-and-zones
 */
final readonly class PlaceRules
{
    private const WITH_STATE = ['AE', 'AU', 'BR', 'CA', 'ES', 'HK', 'IN', 'IT', 'MX', 'US'];

    private const WITHOUT_CITY = ['AE', 'BG', 'CY', 'GI', 'HK', 'HR', 'IE', 'MT', 'SG', 'SI'];

    private const WITHOUT_POSTAL_CODE = ['AE', 'GI', 'HK'];

    /** How many digits a postal code has at most, where it has no letters. */
    private const DIGITS = [
        'AT' => 4, 'AU' => 4, 'BE' => 4, 'BG' => 4, 'BR' => 8, 'CH' => 4, 'CY' => 4, 'CZ' => 5, 'DE' => 5, 'DK' => 4, 'EE' => 5, 'ES' => 5, 'FI' => 5, 'FR' => 5,
        'GR' => 5, 'HR' => 5, 'HU' => 4, 'IN' => 6, 'IT' => 5, 'LI' => 4, 'LT' => 5, 'LU' => 4, 'LV' => 4, 'MX' => 5, 'MY' => 5, 'NO' => 4, 'NZ' => 4, 'PL' => 5,
        'PT' => 7, 'RO' => 6, 'SE' => 5, 'SG' => 6, 'SI' => 4, 'SK' => 5, 'US' => 10,
    ];

    private const SHAPES = [
        'CA' => '/^[A-Z]\d[A-Z] ?\d[A-Z]\d$/i',
        'GB' => '/^[A-Z]{1,2}\d[A-Z\d]?( ?\d[A-Z]{2})?$/i',
        'IE' => '/^[A-Z]\d[\dW] ?[A-Z\d]{4}$/i',
        'NL' => '/^\d{4} ?[A-Z]{2}$/i',
    ];

    /** Their codes and names. Stripe takes both, in capitals or not. */
    private const STATES = [
        'AU' => 'ACT|NSW|NT|QLD|SA|TAS|VIC|WA|Australian Capital Territory|New South Wales|Northern Territory|Queensland|South Australia|Tasmania|Victoria|Western Australia',
        'CA' => 'AB|BC|MB|NB|NL|NS|NT|NU|ON|PE|QC|SK|YT|Alberta|British Columbia|Manitoba|New Brunswick|Newfoundland and Labrador|Nova Scotia|Northwest Territories|Nunavut|Ontario|Prince Edward Island|Quebec|Québec|Saskatchewan|Yukon',
        'US' => 'AL|AK|AZ|AR|CA|CO|CT|DE|DC|FL|GA|HI|ID|IL|IN|IA|KS|KY|LA|ME|MD|MA|MI|MN|MS|MO|MT|NE|NV|NH|NJ|NM|NY|NC|ND|OH|OK|OR|PA|RI|SC|SD|TN|TX|UT|VT|VA|WA|WV|WI|WY|AA|AE|AP|AS|FM|GU|MH|MP|PR|PW|VI'
            .'|Alabama|Alaska|Arizona|Arkansas|California|Colorado|Connecticut|Delaware|District of Columbia|Florida|Georgia|Hawaii|Idaho|Illinois|Indiana|Iowa|Kansas|Kentucky|Louisiana|Maine|Maryland|Massachusetts|Michigan'
            .'|Minnesota|Mississippi|Missouri|Montana|Nebraska|Nevada|New Hampshire|New Jersey|New Mexico|New York|North Carolina|North Dakota|Ohio|Oklahoma|Oregon|Pennsylvania|Rhode Island|South Carolina|South Dakota|Tennessee'
            .'|Texas|Utah|Vermont|Virginia|Washington|West Virginia|Wisconsin|Wyoming|American Samoa|Guam|Northern Mariana Islands|Puerto Rico|Virgin Islands|Marshall Islands|Micronesia|Palau',
    ];

    /** Whether it can be a country. The codes that ISO 3166 keeps for private use are not. */
    public static function isCountry(string $code): bool
    {
        return preg_match('/^(?!AA|Q[M-Z]|X[A-Z]|ZZ)[A-Z]{2}$/', $code) === 1;
    }

    /** @param  array<array-key, mixed>  $address */
    public static function ensure(array $address): void
    {
        $country = is_string($address['country'] ?? null) ? $address['country'] : '';
        if (preg_match('/^[A-Z]{2}$/', $country) !== 1 || $country === 'ZZ') {
            throw StripeError::refusedValue("The country '{$country}' is not one of the two-letter codes.", 'address[country]');
        }
        if ($country === 'JP') {
            throw StripeError::rule('The address of a location in JP goes in address_kana or address_kanji.');
        }
        $needed = array_filter(['line1', 'city', 'postal_code', 'state'], fn (string $name): bool => match ($name) {
            'city' => ! in_array($country, self::WITHOUT_CITY, true),
            'postal_code' => ! in_array($country, self::WITHOUT_POSTAL_CODE, true),
            'state' => in_array($country, self::WITH_STATE, true),
            default => true,
        });
        foreach ($needed as $name) {
            if (($address[$name] ?? '') === '') {
                throw StripeError::rule("A location in {$country} needs address[{$name}].", null, 'parameter_missing');
            }
        }
        $state = is_string($address['state'] ?? null) ? trim($address['state']) : '';
        if (isset(self::STATES[$country]) && ! in_array(mb_strtolower($state), explode('|', mb_strtolower(self::STATES[$country])), true)) {
            throw StripeError::refusedValue("'{$state}' is not a state or province of {$country}.", 'address[state]');
        }
        $code = is_string($address['postal_code'] ?? null) ? trim($address['postal_code']) : '';
        if ($code !== '' && ! self::canBePostalCode($country, $code)) {
            throw StripeError::rule("'{$code}' is not a postal code of {$country}.", 'address[postal_code]', 'postal_code_invalid');
        }
    }

    private static function canBePostalCode(string $country, string $code): bool
    {
        if (isset(self::DIGITS[$country])) {
            return preg_match('/^\d[\d -]*$/', $code) === 1 && strlen((string) preg_replace('/\D/', '', $code)) <= self::DIGITS[$country];
        }

        return ! isset(self::SHAPES[$country]) || preg_match(self::SHAPES[$country], $code) === 1;
    }
}
