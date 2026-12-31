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
    /** @param  array<string, mixed>  $given  What the request said. */
    public static function ensureNew(array $given): void
    {
        if (isset($given['type'], $given['controller'])) {
            throw StripeError::rule('An account takes type or controller, not both.');
        }
        $country = is_string($given['country'] ?? null) ? $given['country'] : 'US';
        if (Accounts::currencyOf($country) === null) {
            throw Countries::has($country) ? StripeError::unsupportedCountry($country) : StripeError::refusedCountry($country, 'country');
        }
        $dashboard = $given['type'] ?? null;
        $isFull = $dashboard === 'standard' || ($dashboard === null && in_array(Tree::get($given, 'controller.stripe_dashboard.type'), [null, 'full'], true));
        $isBare = $dashboard === 'custom' || Tree::get($given, 'controller.stripe_dashboard.type') === 'none';
        $wanted = array_keys(array_filter(Tree::map($given, 'capabilities'), fn (mixed $one): bool => is_array($one) && ($one['requested'] ?? null) === true));
        if ($wanted === [] && $isBare) {
            throw StripeError::rule('An account without a dashboard has to ask for card_payments or transfers.', 'requested_capabilities');
        }
        if (in_array('transfers', $wanted, true) && ! in_array('card_payments', $wanted, true)) {
            if ($isFull) {
                throw StripeError::rule('An account with the full Stripe Dashboard cannot ask for transfers without card_payments.', 'requested_capabilities');
            }
            if ($country !== 'US' && Tree::get($given, 'tos_acceptance.service_agreement') !== 'recipient') {
                throw StripeError::rule("An account in {$country} asks for card_payments together with transfers, or accepts the recipient service agreement.", 'requested_capabilities');
            }
        }
        if (in_array('card_payments', $wanted, true) && ! in_array('transfers', $wanted, true)) {
            throw StripeError::rule('An account cannot ask for card_payments without transfers.');
        }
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
                throw StripeError::rule('Send the business_type together with individual or company, because the account has none yet.', $of);
            }
            if ($of === 'individual' && $business !== 'individual') {
                throw StripeError::rule('Only an account with the business_type individual takes individual.', $of);
            }
        }
        foreach (array_keys(Tree::map($given, 'capabilities')) as $name) {
            if (! array_key_exists($name, Specification::inside('account', 'capabilities', $version))) {
                throw StripeError::unknownParameter("capabilities[{$name}]");
            }
        }
    }
}
