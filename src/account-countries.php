<?php

/**
 * The countries that an account can be in, by the currency that Stripe gives it there. Checked in Stripe test mode on 2026-12-30 with an account that
 * takes payments, for every country of the platform's list. An American platform cannot make accounts in Brazil, India and Moldova. The first two are
 * here for platforms that can.
 *
 * @return array<string, string> The currency of each country.
 */

declare(strict_types=1);

return array_merge(...array_map(
    fn (string $currency, string $countries): array => array_fill_keys(explode(' ', $countries), $currency),
    array_keys($currencies = [
        'aed' => 'AE',
        'ars' => 'AR',
        'aud' => 'AU',
        'brl' => 'BR',
        'cad' => 'CA',
        'chf' => 'CH LI',
        'crc' => 'CR',
        'czk' => 'CZ',
        'dkk' => 'DK',
        'dop' => 'DO',
        'eur' => 'AT BE BG CY DE EE ES FI FR GR HR IE IT LT LU LV MT NL PT SI SK',
        'gbp' => 'GB GI',
        'gtq' => 'GT',
        'hkd' => 'HK',
        'huf' => 'HU',
        'inr' => 'IN',
        'jpy' => 'JP',
        'krw' => 'KR',
        'mxn' => 'MX',
        'myr' => 'MY',
        'nok' => 'NO',
        'nzd' => 'NZ',
        'pen' => 'PE',
        'php' => 'PH',
        'pln' => 'PL',
        'ron' => 'RO',
        'rsd' => 'RS',
        'sek' => 'SE',
        'sgd' => 'SG',
        'thb' => 'TH',
        'ttd' => 'TT',
        'usd' => 'US',
        'usdc' => 'AD AG AI AM AO AZ BA BB BH BJ BM BN BO BS BT BW BZ CL CM CO CV DJ DM EC FJ FM GA GG GM GN GQ GW GY HN IM JM JO KE KG KI KM KN KY KZ LC LK LR LS MC ME MG MH MN MR MS MU MV MW NA NR OM PA PG PW PY QA SA SB SC SL SM SR ST SV SZ TC TG TJ TL TM TO TR TV TZ UG UZ VA VC VG VN VU WS ZM',
        'xof' => 'CI SN',
    ]),
    array_values($currencies),
));
