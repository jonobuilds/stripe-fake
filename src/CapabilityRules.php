<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Which capabilities a connected account can ask for. Checked in Stripe test mode on 2027-01-01, with an account in every country that an American
 * platform can make accounts in.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/account-capabilities
 */
final class CapabilityRules
{
    private const GUIDE = 'https://stripe.com/docs/connect/account-capabilities';

    private const OVER = ['giropay_payments', 'sofort_payments'];

    /** @var array<string, string>|null */
    private static ?array $countries = null;

    /** @param  string  $param  What the request asks with. */
    public static function ensureInCountry(string $name, string $country, string $param): void
    {
        if (in_array($name, self::OVER, true)) {
            throw StripeError::refusedValue("The {$name} capability is deprecated.", $param);
        }
        if ($name === 'legacy_payments') {
            throw StripeError::refusedValue('The legacy_payments capability has been deprecated. Please request one or more of the following capabilities instead: transfers. You can also visit '.self::GUIDE.' to learn more.', $param);
        }
        $countries = self::countries()[$name] ?? null;
        if ($countries !== null && ! in_array($country, explode(' ', $countries), true)) {
            throw StripeError::refusedValue("The {$name} capability is not requestable for accounts in {$country}.", $param);
        }
    }

    public static function takesCards(string $country): bool
    {
        return in_array($country, explode(' ', self::countries()['card_payments'] ?? $country), true);
    }

    /** @return array<string, string> */
    private static function countries(): array
    {
        /** @var array<string, string> $read */
        $read = self::$countries ?? require __DIR__.'/capability-countries.php';
        self::$countries = $read;

        return $read;
    }

    /**
     * @param  list<string>  $wanted  What the request asks for.
     * @param  list<string>  $all  What the account has asked for after the request.
     */
    public static function ensureTogether(Record $account, array $wanted, array $all, ?string $business): void
    {
        if (in_array('fpx_payments', $wanted, true) && $business === null) {
            throw StripeError::refusedValue('The fpx_payments capability requires `business_type` to be provided.', 'requested_capabilities');
        }
        if (in_array('blik_recurring_payments', $wanted, true) && ! in_array('blik_payments', $all, true)) {
            throw StripeError::rule('requested_capabilities cannot include the `blik_recurring_payments` capability without also including `blik_payments` capability.');
        }
        $controller = $account->map('controller');
        $dashboard = Tree::get($controller, 'stripe_dashboard.type');
        if (in_array('card_issuing', $wanted, true) && in_array($dashboard, ['express', 'full'], true)) {
            $named = $dashboard === 'full' ? 'standard' : 'express';
            $collects = Tree::get($controller, 'requirement_collection') === 'application' ? 'platform' : 'stripe';
            $loses = Tree::get($controller, 'losses.payments') === 'application' ? 'platform' : 'stripe';
            throw StripeError::refusedValue("card_issuing capability can only be requested for connected accounts that don't use a Stripe-hosted dashboard (requested {$named}dashboard), and where your platform is responsible for requirements collection (requested {$collects}) and loss liability (requested {$loses}).", 'requested_capabilities');
        }
    }

    /** What is left after a request takes some away. */
    public static function ensureEnough(bool $hasTransfers, bool $hasCards): void
    {
        if ($hasTransfers) {
            return;
        }
        throw $hasCards ? self::cardsNeedTransfers() : StripeError::rule('Cannot unrequest transfers, as at least one of the following capabilities must be requested: transfers. Note that one way to replace a capability is to first request a second one and then unrequest the first. Please visit '.self::GUIDE.' to learn more.');
    }

    public static function cardsNeedTransfers(): StripeError
    {
        return StripeError::rule('Accounts do not currently support `card_payments` without `transfers`. Please visit '.self::GUIDE.'#card-payments for more details.');
    }

    public static function transfersNeeded(?string $param): StripeError
    {
        return StripeError::rule('You must request one or more of the following capabilities: transfers. Please visit '.self::GUIDE.' to learn more.', $param);
    }
}
