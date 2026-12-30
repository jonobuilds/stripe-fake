<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a customer pays in at home.
 *
 * @internal
 */
final class LocalCurrency
{
    private const COUNTRIES = [
        'eur' => 'AD AT AX BE BG BL CY DE EE ES FI FR GF GP GR HR IE IT LT LU LV MC ME MF MQ MT NL PM PT RE SI SK SM TF VA XK YT', 'usd' => 'AS EC GU MH MP PR PW SV TC TL UM US VG VI',
        'aud' => 'AU CC CX KI NF NR TV', 'chf' => 'CH LI', 'dkk' => 'DK FO GL', 'gbp' => 'GB GG IM JE', 'ils' => 'IL PS', 'mad' => 'EH MA', 'nok' => 'NO SJ', 'nzd' => 'CK NU NZ PN TK', 'xcd' => 'AG AI DM GD KN LC MS VC',
        'xaf' => 'CF CG CM GA GQ TD', 'xof' => 'BF BJ CI GW ML NE SN TG', 'xpf' => 'NC PF WF', 'zar' => 'ZA', 'ang' => 'CW SX', 'aed' => 'AE', 'all' => 'AL', 'amd' => 'AM', 'ars' => 'AR', 'azn' => 'AZ', 'bam' => 'BA', 'bdt' => 'BD',
        'bhd' => 'BH', 'bob' => 'BO', 'brl' => 'BR', 'cad' => 'CA', 'clp' => 'CL', 'cny' => 'CN', 'cop' => 'CO', 'crc' => 'CR', 'czk' => 'CZ', 'dop' => 'DO', 'dzd' => 'DZ', 'egp' => 'EG', 'gel' => 'GE', 'gtq' => 'GT', 'hkd' => 'HK',
        'hnl' => 'HN', 'huf' => 'HU', 'idr' => 'ID', 'inr' => 'IN', 'isk' => 'IS', 'jmd' => 'JM', 'jod' => 'JO', 'jpy' => 'JP', 'kes' => 'KE', 'khr' => 'KH', 'krw' => 'KR', 'kwd' => 'KW', 'kzt' => 'KZ', 'lkr' => 'LK', 'mdl' => 'MD',
        'mkd' => 'MK', 'mop' => 'MO', 'mur' => 'MU', 'mxn' => 'MX', 'myr' => 'MY', 'ngn' => 'NG', 'nio' => 'NI', 'npr' => 'NP', 'omr' => 'OM', 'pen' => 'PE', 'php' => 'PH', 'pkr' => 'PK', 'pln' => 'PL', 'pyg' => 'PY', 'qar' => 'QA',
        'ron' => 'RO', 'rsd' => 'RS', 'sar' => 'SA', 'sek' => 'SE', 'sgd' => 'SG', 'thb' => 'TH', 'tnd' => 'TN', 'try' => 'TR', 'ttd' => 'TT', 'twd' => 'TW', 'tzs' => 'TZ', 'uah' => 'UA', 'ugx' => 'UG', 'uyu' => 'UY', 'uzs' => 'UZ', 'vnd' => 'VN',
    ];

    public static function of(string $country): ?string
    {
        foreach (self::COUNTRIES as $currency => $countries) {
            if (in_array(strtoupper($country), explode(' ', $countries), true)) {
                return $currency;
            }
        }

        return null;
    }

    /**
     * Where a customer is who has an address such as test+location_FR@example.com, which Stripe takes to try this out.
     *
     * @link https://docs.stripe.com/payments/currencies/localize-prices/manual-currency-prices
     */
    public static function byEmail(?string $email): ?string
    {
        return preg_match('/\+location_([A-Z]{2})@/', $email ?? '', $found) === 1 ? self::of($found[1]) : null;
    }
}
