<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * The day on which a subscription from Checkout is billed, and what the customer pays until then.
 *
 * The amounts and the errors were checked in Stripe test mode on 2026-12-29.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/checkout/billing-cycle
 */
final readonly class CheckoutDates
{
    private const PATH = '/v1/checkout/sessions';

    private const DAY = 24 * 60 * 60;

    /** In days. The first counts for trial_end only: trial_period_days can be 1. */
    private const TRIAL = [2, 730];

    public function __construct(private SubscriptionTerms $terms, private Periods $periods, private Accounts $accounts) {}

    /** @param  array<string, mixed>  $data  The subscription_data of the session. */
    public static function areGiven(array $data): bool
    {
        return isset($data['billing_cycle_anchor']) || isset($data['billing_cycle_anchor_config']);
    }

    /**
     * Whether the customer pays nothing until that day.
     *
     * @param  array<string, mixed>  $data
     */
    public static function areFree(array $data): bool
    {
        return self::areGiven($data) && ($data['proration_behavior'] ?? null) === 'none';
    }

    /**
     * What Stripe refuses before it looks at the prices.
     *
     * @param  array<string, mixed>  $data
     */
    public function ensureFit(array $data, ?Customer $customer): void
    {
        if (isset($data['proration_behavior']) && ! self::areGiven($data)) {
            throw StripeError::refusedValue('proration_behavior needs billing_cycle_anchor or billing_cycle_anchor_config.', 'subscription_data[proration_behavior]');
        }
        $names = array_values(array_filter(['billing_cycle_anchor', 'billing_cycle_anchor_config', 'trial_end', 'trial_period_days'], fn (string $name): bool => isset($data[$name])));
        if (self::areGiven($data) && count($names) > 1) {
            throw StripeError::refusedValue("Checkout takes {$names[0]} or {$names[1]}, not both.", "subscription_data[{$names[0]}]");
        }
        foreach (SubscriptionTerms::CONFIG as $name => [$least, $most]) {
            $given = is_array($data['billing_cycle_anchor_config'] ?? null) ? $data['billing_cycle_anchor_config'][$name] ?? null : null;
            if (is_int($given) && ($given < $least || $given > $most)) {
                throw StripeError::outOfRange("subscription_data[billing_cycle_anchor_config][{$name}]", $least, $most);
            }
        }
        $this->ensureTrialFits($data, $customer);
        $issuer = self::issuer($data);
        if ($issuer['type'] === 'account') {
            $param = 'subscription_data[invoice_settings][issuer][account]';
            $this->accounts->ensureExists($issuer['account'] ?? throw StripeError::refusedValue('An issuer with type=account needs the account.', $param), 'account', $param);
        }
    }

    /**
     * A trial that Checkout can offer. With a test clock its time counts, and the error names no parameter.
     *
     * Checked in Stripe test mode on 2026-12-30, on 2023-08-16, 2025-02-24.acacia and 2026-12-16.endive.
     *
     * @link https://docs.stripe.com/payments/checkout/free-trials
     *
     * @param  array<string, mixed>  $data
     */
    private function ensureTrialFits(array $data, ?Customer $customer): void
    {
        [$least, $most] = self::TRIAL;
        $days = $data['trial_period_days'] ?? null;
        $end = $data['trial_end'] ?? null;
        if ($days !== null && $end !== null) {
            throw StripeError::refusedValue('Checkout takes trial_end or trial_period_days, not both.', 'subscription_data[trial_end]');
        }
        if (is_int($days) && ($days < 1 || $days > $most)) {
            throw StripeError::refusedValue("A trial in Checkout has 1 to {$most} days.", 'subscription_data[trial_period_days]');
        }
        if (! is_int($end)) {
            return;
        }
        $now = $customer?->now() ?? Clock::now();
        if ($end < $now + $least * self::DAY) {
            throw StripeError::refusedValue("trial_end has to be at least {$least} days in the future in Checkout.", $customer?->clock === null ? 'subscription_data[trial_end]' : null);
        }
        if ($end > $now + $most * self::DAY) {
            throw StripeError::refusedValue("A trial can have at most {$most} days.", 'subscription_data[trial_end]');
        }
    }

    /**
     * What is on the page when only a part of a period is paid. Stripe counts it to the second, and again when the customer pays.
     *
     * @param  array<string, mixed>  $data
     * @param  int  $now  For the customer, who can have a test clock.
     */
    public function shorten(Basket $basket, array $data, int $now, ?string $account, BillingMode $mode, ApiVersion $version): Basket
    {
        $plans = $basket->plans();
        if (! self::areGiven($data) || $plans === []) {
            return $basket;
        }
        if (self::areFree($data)) {
            $none = array_map(fn (): int => 0, $plans);

            return count($plans) === count($basket->items())
                ? $basket->costingPlans($none, $none)
                : throw StripeError::refusedValue('proration_behavior=none does not work with a price that is paid once.');
        }
        $whole = $this->costs($plans, [], $data, $now, $account, $mode, $version);
        $left = $this->costs($plans, $basket->discounts, $data, $now, $account, $mode, $version);

        // The discount is a share of what it takes off the whole period.
        return $basket->costingPlans($whole, array_map(fn (int $cost, int $left): int => $cost - $left, $whole, $left));
    }

    /**
     * What the customer pays for each plan until the billing date.
     *
     * @param  non-empty-list<SubscriptionItem>  $plans
     * @param  list<Discount>  $discounts
     * @param  array<string, mixed>  $data
     * @return non-empty-list<int>
     */
    private function costs(array $plans, array $discounts, array $data, int $now, ?string $account, BillingMode $mode, ApiVersion $version): array
    {
        $subscription = new Subscription('', $plans[0]->price->currency, $plans, $now, null, $account, $mode);
        $this->terms->begin($subscription, self::parameters($data));
        $subscription->isFromPage = ! $version->isBefore(ApiVersion::March2025);
        $subscription->discounts = $discounts;
        $lines = $this->periods->firstLines($subscription, true, $version);

        return array_map(fn (SubscriptionItem $plan): int => array_sum(array_map(
            fn (InvoiceLine $line): int => $line->item === $plan || ($line->item instanceof InvoiceItem && $line->item->subscriptionItem === $plan) ? $line->amount() : 0,
            $lines,
        )), $plans);
    }

    /** @param  array<string, mixed>  $data */
    public function ensurePossible(Basket $basket, array $data, int $now): void
    {
        $anchor = $data['billing_cycle_anchor'] ?? null;
        $plans = $basket->plans();
        if (! is_int($anchor) || $plans === []) {
            return;
        }
        if ($anchor < $now) {
            throw StripeError::refusedValue('billing_cycle_anchor cannot be before the session is made.');
        }
        if ($anchor > $plans[0]->price->periodEnd($now)) {
            throw StripeError::refusedValue('billing_cycle_anchor cannot be after the day on which the first period would end.');
        }
    }

    /** @param  array<string, mixed>  $data */
    public function begin(Subscription $subscription, array $data, ApiVersion $version): void
    {
        $subscription->issuer = self::issuer($data);
        $subscription->isFromPage = ! $version->isBefore(ApiVersion::March2025);
        if (! self::areGiven($data)) {
            return;
        }
        if (is_int($data['billing_cycle_anchor'] ?? null) && $data['billing_cycle_anchor'] < $subscription->created) {
            throw new StripeFakeException('The billing_cycle_anchor of the Checkout Session is over, and stripe-fake does not support completing it after that. Create the session with a later one.');
        }
        $this->terms->begin($subscription, self::parameters($data));
        $subscription->anchorConfig = null; // Stripe does not show it on a subscription from Checkout.
    }

    /** @param  array<string, mixed>  $data */
    private static function parameters(array $data): Parameters
    {
        return Parameters::inside(RecordedRequest::fromStripePhp('POST', self::PATH, [], ['subscription_data' => $data], 0), 'subscription_data');
    }

    /**
     * @param  list<Discount>  $discounts
     * @param  array<string, mixed>  $data
     */
    public static function ensureFitsDiscounts(array $discounts, array $data): void
    {
        foreach (self::areGiven($data) && ! self::areFree($data) ? $discounts : [] as $discount) {
            if (is_int($discount->coupon->values['amount_off'] ?? null)) {
                throw StripeError::refusedValue('A coupon with amount_off does not work with a billing cycle anchor, unless proration_behavior is none.');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{type: string, account?: string}
     */
    public static function issuer(array $data): array
    {
        $settings = is_array($data['invoice_settings'] ?? null) ? $data['invoice_settings'] : [];
        foreach (array_keys(array_diff_key($settings, ['issuer' => 1])) as $name) {
            throw UnsupportedRequest::detail('POST', self::PATH, "the subscription_data[invoice_settings][{$name}] parameter");
        }
        if (! is_array($settings['issuer'] ?? null)) {
            return ConnectTerms::issuer(is_string($data['on_behalf_of'] ?? null) ? $data['on_behalf_of'] : null);
        }
        $issuer = $settings['issuer'];

        return ['type' => ($issuer['type'] ?? null) === 'account' ? 'account' : 'self'] + (is_string($issuer['account'] ?? null) ? ['account' => $issuer['account']] : []);
    }
}
