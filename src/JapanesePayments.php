<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a business in Japan tells Stripe for payments in shops (Konbini) and with PayPay. Stripe takes it from accounts in other countries too.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/v2/core/accounts/create
 */
final class JapanesePayments
{
    private const KONBINI = 'configuration.merchant.konbini_payments';

    private const PAYPAY = 'configuration.merchant.paypay_payments';

    /**
     * Fails for what Stripe refuses.
     *
     * @param  array<array-key, mixed>  $given
     */
    public static function ensureValid(array $given): void
    {
        $support = Tree::map($given, self::KONBINI.'.support');
        CorePersons::ensureEmail($support['email'] ?? null, self::KONBINI.'.support.email');
        $phone = $support['phone'] ?? null;
        // Mobile phones have 070, 080 or 090 and no 0 after that. 0120 and 0800 are free to call.
        if (is_string($phone) && (preg_match('/^0\d{9,10}$/D', $phone) !== 1 || preg_match('/^0[789]0[1-9]/', $phone) === 1)) {
            throw StripeError::toldBelowV2('invalid_konbini_payments_support_phone_number', 'The phone number must be 10 or 11 digits only. It must be a Japanese landline or toll-free number, excluding mobile numbers.', ['param' => self::KONBINI.'.support.phone']);
        }
        foreach (['start_time', 'end_time'] as $name) {
            $time = Tree::get($support, "hours.{$name}");
            if (is_string($time) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $time) !== 1) {
                throw StripeError::belowV2(400, 'invalid_konbini_payments_support_hours', 'Invalid support hours. The support hours must be a time string between `00:00` and `23:59`.', ['param' => self::KONBINI.".support.hours.{$name}"]);
            }
        }
        foreach (Tree::words($given, self::PAYPAY.'.additional_files') as $place => $url) {
            if (preg_match('#^https://files\.stripe\.com/links/.#', $url) !== 1) {
                throw StripeError::toldBelowV2('url_invalid', 'Invalid URL. Must be a Stripe FileLink URL from https://files.stripe.com/links/.', ['param' => self::PAYPAY.".additional_files[{$place}]"]);
            }
        }
        $site = Tree::map($given, self::PAYPAY.'.site');
        if (($site['type'] ?? null) === 'in_development' && Tree::get($site, 'in_development.password') === null) {
            $path = self::PAYPAY.'.site';
            throw StripeError::invalidFields(["{$path}.in_development.password" => "{$path}.in_development.password is required when {$path}.type is 'in_development'."]);
        }
    }

    /**
     * What an account shows of it. The password of a site is never given back.
     *
     * @param  array<array-key, mixed>  $merchant
     * @return array<array-key, mixed>
     */
    public static function shown(array $merchant): array
    {
        $type = Tree::get($merchant, 'paypay_payments.site.type');
        if (! is_string($type)) {
            return $merchant;
        }
        $site = Tree::map($merchant, "paypay_payments.site.{$type}");
        if ($type === 'in_development') {
            $site = ['password_provided' => isset($site['password']), 'username' => $site['username'] ?? null];
        }

        return Tree::set($merchant, 'paypay_payments.site', ['type' => $type, $type => $site === [] ? (object) [] : $site]);
    }
}
