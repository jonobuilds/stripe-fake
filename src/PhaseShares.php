<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a schedule says about platform fees, transfers and thresholds, in its settings and in each phase. A phase that does not say takes it from the settings.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/subscription_schedules/create#create_subscription_schedule-default_settings
 */
final readonly class PhaseShares
{
    public const NAMES = ['application_fee_percent', 'billing_thresholds', 'on_behalf_of', 'transfer_data'];

    public function __construct(private Accounts $accounts) {}

    /**
     * Those that a request has, as Stripe shows them.
     *
     * @param  array<array-key, mixed>  $given
     * @param  string  $param  What they are in, such as default_settings.
     * @return array<string, mixed>
     */
    public function read(array $given, string $param): array
    {
        $values = [];
        $this->accounts->ensureIssuer(Tree::map($given, 'invoice_settings.issuer'), "{$param}[invoice_settings][issuer]");
        foreach (self::NAMES as $name) {
            if (array_key_exists($name, $given)) {
                $values[$name] = $given[$name] === null || $given[$name] === '' || $given[$name] === [] ? null : match ($name) {
                    'application_fee_percent' => SharedRevenue::percent($given[$name], "{$param}[{$name}]"),
                    'billing_thresholds' => self::thresholds($given[$name], "{$param}[{$name}]"),
                    'on_behalf_of' => $this->account($given[$name], 'on_behalf_of', "{$param}[{$name}]"),
                    'transfer_data' => $this->transfer($given[$name], "{$param}[{$name}]"),
                };
            }
        }

        return $values;
    }

    /** @return array{usage_gte: int}|null */
    public static function ofItem(mixed $given, string $param): ?array
    {
        $least = is_array($given) ? $given['usage_gte'] ?? null : null;
        if ($least === null) {
            return null;
        }

        return is_int($least) && $least > 0 ? ['usage_gte' => $least] : throw StripeError::outOfRange("{$param}[usage_gte]", 1, PHP_INT_MAX);
    }

    /**
     * Stripe looks at the settings and every phase at once.
     *
     * @param  array<string, mixed>  $values  Those of the schedule.
     */
    public static function ensureFit(array $values, ?string $account): void
    {
        $settings = is_array($values['default_settings'] ?? null) ? $values['default_settings'] : [];
        $places = ['default_settings' => $settings];
        foreach (is_array($values['phases'] ?? null) ? $values['phases'] : [] as $number => $phase) {
            $places["phases[{$number}]"] = is_array($phase) ? $phase : [];
        }
        foreach ($places as $place) { // Checked in Stripe test mode on 2027-01-01.
            if (Tree::get($place, 'invoice_settings.days_until_due') !== null && ($place['collection_method'] ?? $settings['collection_method'] ?? null) !== 'send_invoice') {
                throw StripeError::billingRule("You can only specify 'days_until_due' if invoice collection method is 'send_invoice'.");
            }
        }
        $hasFee = false;
        foreach ($places as $param => $place) {
            $fee = $place['application_fee_percent'] ?? null;
            $hasFee = $hasFee || $fee !== null;
            if ($fee !== null && $account === null && ! isset($place['transfer_data']) && ! isset($settings['transfer_data'])) {
                $param .= $param === 'default_settings' ? '[application_fee_percent]' : '.application_fee_percent';
                throw StripeError::rule('application_fee_percent needs a connected account: send transfer_data[destination], or make the request for the account with Stripe-Account.', $param);
            }
        }
        foreach ($places as $param => $place) {
            $transfer = $place['transfer_data'] ?? null;
            if ($hasFee && is_array($transfer) && isset($transfer['amount_percent'])) {
                throw StripeError::rule("The schedule has an application_fee_percent, so it takes no {$param}[transfer_data][amount_percent].");
            }
        }
    }

    /**
     * What a phase says about its subscription, as an endpoint for subscriptions takes it.
     *
     * @param  array<string, mixed>  $phase
     * @param  array<array-key, mixed>  $settings
     * @return array<string, mixed>
     */
    public static function terms(array $phase, array $settings): array
    {
        $terms = [];
        foreach (self::NAMES as $name) {
            $value = $phase[$name] ?? $settings[$name] ?? null;
            $terms[$name] = is_array($value) ? array_filter($value, fn (mixed $one): bool => $one !== null) : $value;
        }
        $thresholds = $terms['billing_thresholds'];
        if (is_array($thresholds)) {
            $terms['billing_thresholds'] = ['reset_billing_cycle_anchor' => ($thresholds['reset_billing_cycle_anchor'] ?? false) === true ? 'true' : 'false'] + $thresholds;
        }

        return $terms;
    }

    /**
     * Those of a phase that differ from the subscription. An empty text takes one away.
     *
     * @param  array<string, mixed>  $terms
     * @return array<string, mixed>
     */
    public static function changes(array $terms, Subscription $subscription): array
    {
        $current = self::terms(self::of($subscription), []);
        $changes = [];
        foreach (self::NAMES as $name) {
            if ($terms[$name] !== $current[$name]) {
                $changes[$name] = $terms[$name] ?? '';
            }
        }
        if (is_array($changes['transfer_data'] ?? null)) {
            $changes['transfer_data'] += $subscription->shared->amountPercent === null ? [] : ['amount_percent' => ''];
        }

        return $changes;
    }

    /** @return array<string, mixed> Those of a subscription. */
    public static function of(Subscription $subscription): array
    {
        return [
            'application_fee_percent' => $subscription->shared->feePercent,
            'billing_thresholds' => $subscription->billingThresholds,
            'on_behalf_of' => $subscription->shared->onBehalfOf,
            'transfer_data' => $subscription->shared->transferData(),
        ];
    }

    /** @return array{amount_gte: int|null, reset_billing_cycle_anchor: bool} */
    private static function thresholds(mixed $given, string $param): array
    {
        $given = is_array($given) ? $given : [];
        $least = $given['amount_gte'] ?? null;
        if (is_int($least) && $least < SubscriptionTerms::LEAST_THRESHOLD) {
            throw StripeError::refusedValue('A threshold is at least '.SubscriptionTerms::LEAST_THRESHOLD.'.', "{$param}[amount_gte]");
        }

        return ['amount_gte' => is_int($least) ? $least : null, 'reset_billing_cycle_anchor' => ($given['reset_billing_cycle_anchor'] ?? false) === true];
    }

    /** @return array{amount_percent: int|float|null, destination: string} */
    private function transfer(mixed $given, string $param): array
    {
        $given = is_array($given) ? $given : [];
        $destination = $given['destination'] ?? throw StripeError::missingParameter("{$param}[destination]");

        return [
            'amount_percent' => SharedRevenue::percent($given['amount_percent'] ?? null, "{$param}[amount_percent]"),
            'destination' => $this->account($destination, 'destination', "{$param}[destination]"),
        ];
    }

    private function account(mixed $id, string $kind, string $param): string
    {
        $id = is_string($id) ? $id : '';
        $this->accounts->ensureExists($id, $kind, $param);

        return $id;
    }
}
