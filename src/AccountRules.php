<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Which connected accounts Stripe does not make. Checked in Stripe test mode on 2026-12-30, from a platform in the United States.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/account-capabilities
 */
final class AccountRules
{
    /** Countries with a currency but without accounts that take payments. */
    private const NOT_YET = 'AD AI BB BM BZ CM CV DJ DM FJ FM GG GN GQ GW HN IM KG KI KM KN KY LR LS ME MH MR MS MV MW NR PG PW SB SC SL SR ST SZ TC TG TJ TL TM TO TV UG VA VC VG VU WS ZM';

    /** @param  array<string, mixed>  $given  What the request said. */
    public static function ensureNew(array $given): void
    {
        if (isset($given['type'], $given['controller'])) {
            throw StripeError::rule('You may not provide the `type` parameter and `controller` parameters simultaneously. They are mutually exclusive.');
        }
        $country = is_string($given['country'] ?? null) ? $given['country'] : 'US';
        if (Accounts::currencyOf($country) === null) {
            throw Countries::has($country) ? StripeError::unsupportedCountry($country) : StripeError::refusedCountry($country, 'country');
        }
        self::ensureCountry($given, $country);
        $dashboard = $given['type'] ?? null;
        $isFull = $dashboard === 'standard' || ($dashboard === null && in_array(Tree::get($given, 'controller.stripe_dashboard.type'), [null, 'full'], true));
        $isBare = $dashboard === 'custom' || Tree::get($given, 'controller.stripe_dashboard.type') === 'none';
        $wanted = array_keys(array_filter(Tree::map($given, 'capabilities'), fn (mixed $one): bool => is_array($one) && ($one['requested'] ?? null) === true));
        if ($wanted === [] && $isBare) {
            throw CapabilityRules::transfersNeeded('requested_capabilities');
        }
        $hasCards = in_array('card_payments', $wanted, true);
        if (! $hasCards && in_array('transfers', $wanted, true)) {
            if ($isFull) {
                throw StripeError::rule('You cannot request the `transfers` capability without the `card_payments` capability for accounts when `controller[stripe_dashboard][type]=full`, which includes Standard accounts.', 'requested_capabilities');
            }
            if ($country !== 'US' && Tree::get($given, 'tos_acceptance.service_agreement') !== 'recipient') {
                throw StripeError::rule("When requesting the `transfers` capability for accounts in {$country}, you must either specify the `recipient` service agreement, or request the `card_payments` capability along with `transfers`. To specify the `recipient` service agreement, see https://stripe.com/docs/connect/service-agreement-types#choosing-type-with-api. For more information on cross-border transfers, see https://stripe.com/docs/connect/account-capabilities#transfers-cross-border.", 'requested_capabilities');
            }
        }
        if ($wanted !== [] && ! in_array('transfers', $wanted, true)) {
            throw $hasCards ? CapabilityRules::cardsNeedTransfers() : CapabilityRules::transfersNeeded(null);
        }
    }

    /**
     * Where a business takes payments itself, and where it can only be paid by a platform in another country. Checked in Stripe test mode on 2027-01-01.
     *
     * @param  array<string, mixed>  $given
     *
     * @link https://docs.stripe.com/connect/cross-border-payouts
     */
    private static function ensureCountry(array $given, string $country): void
    {
        if (Tree::get($given, 'tos_acceptance.service_agreement') === 'recipient' || CapabilityRules::takesCards($country)) {
            return;
        }
        if (in_array($country, explode(' ', self::NOT_YET), true)) {
            throw StripeError::unsupportedCountry($country);
        }
        throw Tree::get($given, 'capabilities.card_payments.requested') === true
            ? StripeError::refusedValue("You cannot request the `card_payments` capability for accounts in {$country}. For a list of countries that support `card_payments`, see https://stripe.com/global. To create an account in {$country}, see https://stripe.com/docs/connect/cross-border-payouts.", 'requested_capabilities')
            : StripeError::rule("The full service agreement is not supported for accounts in {$country}. To learn more, see https://stripe.com/docs/connect/cross-border-payouts.");
    }

    /** @param  array<string, mixed>  $given */
    public static function ensureFits(Record $account, array $given, ApiVersion $version): void
    {
        $business = $given['business_type'] ?? $account->text('business_type');
        $country = (string) $account->text('country');
        if (is_string($given['business_type'] ?? null) && ! AccountRequirements::knows($country, $given['business_type'])) {
            throw StripeError::rule("An account in {$country} cannot have the business_type {$given['business_type']}.", 'business_type');
        }
        foreach (array_keys(array_intersect_key($given, ['individual' => 1, 'company' => 1])) as $of) {
            if ($business === null) {
                throw StripeError::rule('The `business_type` must be provided when sending either of `individual` or `company` parameters.', $of);
            }
            if ($of === 'individual' && $business !== 'individual') {
                throw StripeError::rule("You can only provide `individual` parameters for accounts with `business_type` of 'individual'.", $of);
            }
            self::ensureJapanese(Tree::map($given, $of));
        }
        self::ensureAgreed($account, $given);
        if (isset(Tree::map($given, 'business_profile')['monthly_estimated_revenue']) && ! in_array($country, ['BR', 'IN'], true)) {
            throw StripeError::refusedValue("business_profile[monthly_estimated_revenue] is not supported for accounts in the country {$country}.", 'business_profile[monthly_estimated_revenue]');
        }
        $currency = $given['default_currency'] ?? null;
        if ($country === 'US' && is_string($currency) && strtolower($currency) !== 'usd') {
            throw StripeError::refusedValue("Stripe currently doesn't support currency ".strtolower($currency)." with country {$country}.", 'currency');
        }
        PayoutSchedule::ensure(Tree::map($given, 'settings.payouts.schedule'), $country);
        foreach (array_keys(Tree::map($given, 'capabilities')) as $name) {
            if (! array_key_exists($name, Specification::inside('account', 'capabilities', $version))) {
                throw StripeError::unknownParameter("capabilities[{$name}]");
            }
            if (Tree::get($given, "capabilities.{$name}.requested") === true) {
                CapabilityRules::ensureInCountry((string) $name, $country, 'requested_capabilities');
            }
        }
    }

    /**
     * An address in Japan needs its postal code.
     *
     * @param  array<array-key, mixed>  $someone
     */
    public static function ensureJapanese(array $someone): void
    {
        foreach (['address_kana', 'address_kanji'] as $name) {
            if (is_array($someone[$name] ?? null) && ! isset($someone[$name]['postal_code'])) {
                throw StripeError::rule('You must provide a postal_code when submitting an address for Japan.');
            }
        }
    }

    /**
     * Who agrees to the terms of Stripe says when, and from which IP address.
     *
     * @param  array<string, mixed>  $given
     */
    private static function ensureAgreed(Record $account, array $given): void
    {
        foreach (['tos_acceptance', 'settings.card_issuing.tos_acceptance', 'settings.treasury.tos_acceptance'] as $path) {
            $agreed = Tree::map($given, $path);
            $param = preg_replace('/\.(\w+)/', '[$1]', $path);
            foreach (array_intersect_key($agreed, ['date' => 1, 'ip' => 1, 'user_agent' => 1]) === [] ? [] : ['date', 'ip'] as $name) {
                if (! isset($agreed[$name]) && Tree::get($account->values, "{$path}.{$name}") === null) {
                    throw StripeError::missingParameter("{$param}[{$name}]");
                }
            }
        }
    }
}
