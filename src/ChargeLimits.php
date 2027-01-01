<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The smallest and the largest amount that Stripe charges.
 *
 * At Stripe the smallest one depends on the currency in which your account is paid out. Unless settlesIn() names it, the fake acts as if
 * that is the currency of the charge, which is the figure that Stripe documents. Without a figure there is no smallest amount.
 *
 * The messages, codes and params come from Stripe test mode, checked on 2026-12-29.
 *
 * @internal
 *
 * @link https://docs.stripe.com/currencies#minimum-and-maximum-charge-amounts
 */
final class ChargeLimits
{
    /** By currency, in its smallest unit. */
    private const SMALLEST = [
        'aed' => 200, 'ars' => 50, 'aud' => 50, 'brl' => 50, 'cad' => 50, 'chf' => 50, 'cop' => 50, 'czk' => 1500, 'dkk' => 250, 'eur' => 50,
        'gbp' => 30, 'hkd' => 400, 'huf' => 17500, 'idr' => 50, 'ils' => 50, 'inr' => 50, 'jpy' => 50, 'krw' => 50, 'mxn' => 1000, 'myr' => 200,
        'nok' => 300, 'nzd' => 50, 'php' => 50, 'pln' => 200, 'ron' => 200, 'rub' => 50, 'sek' => 300, 'sgd' => 50, 'thb' => 1000, 'usd' => 50,
        'zar' => 50,
    ];

    /** "12 digits for most card payments, for a maximum of 999,999,999,999 in minor units" */
    private const LARGEST = 999_999_999_999;

    /** How Stripe writes an amount in its errors, before the code of the currency. Checked in Stripe test mode on 2026-12-29. */
    private const WRITTEN = [
        'aed' => 'د.إ#', 'afn' => '# ؋', 'all' => '# L', 'amd' => '# դր.', 'ang' => 'ƒ#', 'aoa' => '# Kz', 'ars' => '$#', 'aud' => '$#', 'awg' => '# ƒ', 'azn' => '₼#', 'bam' => 'КМ#',
        'bbd' => '# $', 'bdt' => '৳#', 'bgn' => '# лв', 'bif' => '# Fr', 'bmd' => '$#', 'bnd' => '$#', 'bob' => 'Bs.#', 'brl' => 'R$ #', 'bsd' => '$#', 'bwp' => 'P#', 'byn' => '# Br',
        'bzd' => '$#', 'cad' => '$#', 'cdf' => '# Fr', 'chf' => 'CHF #', 'clp' => '$#', 'cny' => '¥#', 'cop' => '$#', 'crc' => '₡#', 'cve' => '# $', 'czk' => 'Kč#', 'djf' => '# Fdj',
        'dkk' => '# kr', 'dop' => '$#', 'dzd' => '# د.ج', 'egp' => 'ج.م#', 'etb' => '# Br', 'eur' => '€#', 'fjd' => '# $', 'fkp' => '# £', 'gbp' => '£#', 'gel' => '# ლ', 'gip' => '£#',
        'gmd' => '# D', 'gnf' => '# Fr', 'gtq' => 'Q#', 'gyd' => '# $', 'hkd' => '$#', 'hnl' => 'L#', 'hrk' => 'kn#', 'htg' => '# G', 'huf' => '# Ft', 'idr' => 'Rp#', 'ils' => '₪#',
        'inr' => '₹#', 'isk' => 'kr#', 'jmd' => '$#', 'jpy' => '¥#', 'kes' => 'KSh#', 'kgs' => '# som', 'khr' => '# ៛', 'kmf' => '# Fr', 'krw' => '₩#', 'kyd' => '$#', 'kzt' => '# 〒',
        'lak' => '# ₭', 'lbp' => 'ل.ل#', 'lkr' => '# ₨', 'lrd' => '# $', 'lsl' => '# L', 'mad' => '# د.م.', 'mdl' => '# L', 'mga' => 'Ar#', 'mkd' => '# ден', 'mmk' => '# K', 'mnt' => '# ₮',
        'mop' => '# P', 'mur' => '₨#', 'mvr' => '#', 'mwk' => '# MK', 'mxn' => '$#', 'myr' => 'RM#', 'mzn' => 'MTn#', 'nad' => '# $', 'ngn' => '# ₦', 'nio' => '# C$', 'nok' => 'kr#',
        'npr' => '₨#', 'nzd' => '$#', 'pab' => '# B/.', 'pen' => 'S/.#', 'pgk' => '# K', 'php' => '₱#', 'pkr' => '₨#', 'pln' => '# zł', 'pyg' => '₲#', 'qar' => '# ر.ق', 'ron' => 'Lei#',
        'rsd' => 'РСД#', 'rub' => '# р.', 'rwf' => '# FRw', 'sar' => 'ر.س#', 'sbd' => '# $', 'scr' => '# ₨', 'sek' => '# kr', 'sgd' => '$#', 'shp' => '# £', 'sle' => 'Le#', 'sos' => '# Sh',
        'srd' => '# $', 'std' => '# Db', 'szl' => 'L#', 'thb' => '฿#', 'tjs' => '# ЅМ', 'top' => 'T$#', 'try' => '# TL', 'ttd' => '# $', 'twd' => '$#', 'tzs' => 'Sh#', 'uah' => '# ₴',
        'ugx' => '# USh', 'usd' => '$#', 'uyu' => '$#', 'uzs' => '# лв', 'vnd' => '₫#', 'vuv' => 'Vt#', 'wst' => '# T', 'xaf' => '# Fr', 'xcd' => '$#', 'xcg' => '# Cg', 'xof' => '# Fr',
        'xpf' => '# Fr', 'yer' => '# ﷼', 'zar' => 'R#', 'zmw' => '# ZK',
    ];

    /** The other currencies that Stripe takes. */
    private const WITHOUT_SIGN = ['bhd', 'btn', 'eek', 'ghs', 'jod', 'kwd', 'ltl', 'lvl', 'mro', 'omr', 'sll', 'svc', 'tnd', 'usdc', 'vef'];

    /** Those without a smaller unit. */
    private const WHOLE = ['bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga', 'pyg', 'rwf', 'vnd', 'vuv', 'xaf', 'xof', 'xpf'];

    /** Those with a thousand of the smaller unit. */
    private const THOUSANDS = ['bhd', 'jod', 'kwd', 'omr', 'tnd'];

    /** Those that lost their smaller unit, which Stripe still counts in hundredths. Checked in Stripe test mode on 2026-12-31. */
    private const ROUND = ['isk', 'ugx'];

    /** How many decimals an amount in this currency can have, or null when Stripe does not take the currency. */
    public static function decimals(string $currency): ?int
    {
        return match (true) {
            ! isset(self::WRITTEN[$currency]) && ! in_array($currency, self::WITHOUT_SIGN, true) => null,
            in_array($currency, self::WHOLE, true) => 0,
            default => in_array($currency, self::THOUSANDS, true) ? 3 : 2,
        };
    }

    public static function allowsOvercapture(): bool
    {
        return AccountSettings::current()->overcapture !== null;
    }

    /** The most that can be captured of a hold. */
    public static function withOvercapture(int $amount): int
    {
        return (int) floor($amount * (100 + (AccountSettings::current()->overcapture ?? 0)) / 100);
    }

    private static function smallest(string $currency): int
    {
        return AccountSettings::current()->takesSmallAmounts ? 1 : self::SMALLEST[$currency] ?? 1;
    }

    /** An amount of nothing is too small as well, but Stripe has other errors for it. */
    public static function isTooSmall(int $amount, string $currency): bool
    {
        $rate = AccountSettings::current()->settlement->rate($currency);

        return $rate === null ? $amount < self::smallest($currency) : AccountSettings::current()->settlement->convert($amount, $currency) < self::smallest(AccountSettings::current()->settlement->currency());
    }

    /** Refuses what Stripe does not charge. */
    public static function ensure(int $amount, string $currency, ?string $param = null): void
    {
        if (in_array($currency, self::ROUND, true) && $amount % 100 !== 0) {
            throw StripeError::refusedValue('Invalid amount. Currency '.strtoupper($currency).' has become effectively zero-decimal and charged amounts must be evenly divisible by 100. See https://stripe.com/docs/currencies#zero-decimal for more information.');
        }
        if (self::isTooSmall($amount, $currency) && AccountSettings::current()->settlement->rate($currency) !== null) { // Checked in Stripe test mode on 2026-12-30.
            $into = AccountSettings::current()->settlement->currency();

            throw StripeError::outsideLimits('amount_too_small', 'Amount must convert to at least '.self::spoken(self::smallest($into), $into).'. '.self::written($amount, $currency).' converts to approximately '.self::written(AccountSettings::current()->settlement->convert($amount, $currency), $into).'.');
        }
        if (self::isTooSmall($amount, $currency)) {
            throw StripeError::outsideLimits('amount_too_small', 'Amount must be at least '.self::money(self::smallest($currency), $currency), $param);
        }
        self::ensureNotTooLarge($amount, $currency);
    }

    public static function isTooLarge(int $amount): bool
    {
        return $amount > self::LARGEST;
    }

    /**
     * For an invoice that becomes final, which can be too small to charge. In every API version Stripe has another error for more than its
     * own round figure, except for a subscription with the flexible billing mode that is charged at once.
     * Checked in Stripe test mode on 2026-12-29.
     */
    public static function ensureInvoice(int $amount, string $currency, bool $isFlexible = false): void
    {
        if ($amount > self::LARGEST + 1 && ! $isFlexible) {
            throw StripeError::outsideLimits('amount_too_large', 'An invoice with more than '.(self::LARGEST + 1).' to pay cannot be finalized.');
        }
        self::ensureNotTooLarge($amount, $currency);
    }

    private static function ensureNotTooLarge(int $amount, string $currency): void
    {
        if ($amount > self::LARGEST) {
            throw StripeError::outsideLimits('amount_too_large', 'Amount must be no more than '.self::money(self::LARGEST, $currency), 'amount');
        }
    }

    /**
     * The total of a page in Checkout, which can also be nothing.
     *
     * @param  bool  $isPlan  Whether a subscription follows, whose invoice can be too small to charge.
     */
    public static function ensureTotal(int $amount, string $currency, bool $isPlan = false): void
    {
        if (! $isPlan && $amount > 0 && self::isTooSmall($amount, $currency)) {
            throw StripeError::outsideLimits('amount_too_small', "The Checkout Session's total amount due must add up to at least ".self::money(self::smallest($currency), $currency));
        }
        if ($amount > self::LARGEST) {
            throw StripeError::refusedValue('No valid payment method types for this Checkout Session, because none can take so much.');
        }
    }

    /** That of a payment link, whose error about too little also names a Checkout Session. */
    public static function ensureLink(int $amount, string $currency): void
    {
        if ($amount > self::LARGEST) {
            throw StripeError::outsideLimits('amount_too_large', "The payment link's total amount due must be no more than ".self::money(self::LARGEST, $currency).'.');
        }
        self::ensureTotal($amount, $currency);
    }

    /** Such as "£0.30 GBP". Only the franc has its code in front of the amount. */
    private static function money(int $amount, string $currency): string
    {
        return self::written($amount, $currency).($currency === 'chf' ? '' : ' '.strtoupper($currency));
    }

    /** How Stripe names a small amount in a sentence, which was only seen for pounds. */
    private static function spoken(int $amount, string $currency): string
    {
        return match (true) {
            $currency === 'gbp' => "{$amount} pence",
            in_array($currency, ['aud', 'cad', 'eur', 'hkd', 'nzd', 'sgd', 'usd'], true) => "{$amount} cents",
            default => self::money($amount, $currency),
        };
    }

    /** Such as "£0.30", or "0.30" for a currency without a sign. */
    public static function written(int $amount, string $currency): string
    {
        $places = self::places($currency);

        return ($amount < 0 ? '-' : '').str_replace('#', number_format(abs($amount) / 10 ** $places, $places), self::WRITTEN[$currency] ?? '#');
    }

    /** The same for what one unit costs, which can be less than the smallest coin. Checked in Stripe test mode on 2027-01-01, with "$0.005". */
    public static function writtenExactly(string $amount, string $currency): string
    {
        $places = self::places($currency);
        $sign = self::WRITTEN[$currency] ?? '#';
        $value = (float) $amount / 10 ** $places;
        [$whole, $rest] = [...explode('.', number_format($value, max($places, 14 - strlen((string) (int) $value)))), ''];
        $rest = str_pad(rtrim($rest, '0'), $places, '0');

        return str_replace('#', $whole.($rest === '' ? '' : ".{$rest}"), $sign === '#' ? '# '.strtoupper($currency) : $sign);
    }

    /** How many digits come after the point. */
    public static function places(string $currency): int
    {
        return in_array($currency, self::WHOLE, true) ? 0 : 2;
    }

    /** @return list<string> */
    public static function currencies(): array
    {
        $all = [...array_keys(self::WRITTEN), ...self::WITHOUT_SIGN];
        sort($all);

        return $all;
    }

    /** Checked in Stripe test mode on 2026-12-30. */
    public static function isCurrency(string $code): bool
    {
        return self::hasSign($code) || in_array($code, self::WITHOUT_SIGN, true);
    }

    public static function hasSign(string $currency): bool
    {
        return isset(self::WRITTEN[$currency]);
    }
}
