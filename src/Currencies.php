<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The currencies that Stripe names when a request has another one. Checked in Stripe test mode on 2027-01-01.
 *
 * @internal
 *
 * @link https://docs.stripe.com/currencies
 */
final readonly class Currencies
{
    /** In Stripe's order. The last eight only come up in some places. */
    private const NAMES = 'usd aed afn all amd ang aoa ars aud awg azn bam bbd bdt bgn bhd bif bmd bnd bob brl bsd bwp byn bzd cad cdf chf clp cny cop crc cve czk djf dkk dop'
        .' dzd egp etb eur fjd fkp gbp gel gip gmd gnf gtq gyd hkd hnl hrk htg huf idr ils inr isk jmd jod jpy kes kgs khr kmf krw kwd kyd kzt lak lbp lkr lrd'
        .' lsl mad mdl mga mkd mmk mnt mop mur mvr mwk mxn myr mzn nad ngn nio nok npr nzd omr pab pen pgk php pkr pln pyg qar ron rsd rub rwf sar sbd scr sek'
        .' sgd shp sle sos srd std szl thb tjs tnd top try ttd twd tzs uah ugx uyu uzs vnd vuv wst xaf xcd xcg xof xpf yer zar zmw usdc btn ghs eek lvl svc vef'
        .' ltl sll mro';

    public static function isKnown(string $value): bool
    {
        return in_array(strtolower($value), explode(' ', self::NAMES), true);
    }

    /** @param  string|null  $only  The one currency that the place takes. */
    public static function ensure(string $value, string $param, ?string $only = null): void
    {
        $known = $only === null ? explode(' ', self::NAMES) : [$only];
        if (! in_array(strtolower($value), $known, true)) {
            throw StripeError::rule("Invalid currency: {$value}. Stripe currently supports these currencies: ".implode(', ', $known), $param);
        }
    }
}
