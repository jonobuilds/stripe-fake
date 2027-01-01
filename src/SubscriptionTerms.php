<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * When a subscription is billed, how its invoices are collected and when it ends, as a request says it.
 *
 * The errors come from Stripe test mode, checked on 2026-12-28. Most of them have no code.
 *
 * @internal
 */
final readonly class SubscriptionTerms
{
    /** @link https://docs.stripe.com/billing/subscriptions/pause-payment */
    private const WHILE_PAUSED = ['keep_as_draft', 'mark_uncollectible', 'void'];

    public const LEAST_THRESHOLD = 50;

    public const CONFIG = ['day_of_month' => [1, 31], 'hour' => [0, 23], 'minute' => [0, 59], 'month' => [1, 12], 'second' => [0, 59]];

    /** As Stripe counts them here. */
    public const DAYS = ['day' => 1, 'month' => 30, 'week' => 7, 'year' => 360];

    public function __construct(private PlanReader $reader, private Accounts $accounts) {}

    /**
     * When a new subscription began, and when it is billed.
     *
     * @link https://docs.stripe.com/billing/subscriptions/billing-cycle
     * @link https://docs.stripe.com/billing/subscriptions/backdating
     */
    public function begin(Subscription $subscription, Parameters $params): void
    {
        $start = $this->reader->count($params, 'backdate_start_date');
        $anchor = $this->reader->count($params, 'billing_cycle_anchor');
        if ($start !== null && $start > $subscription->created) {
            throw StripeError::refusedValue('backdate_start_date cannot be in the future.', 'backdate_start_date');
        }
        if ($params->has('billing_cycle_anchor_config')) {
            if ($anchor !== null) {
                throw StripeError::refusedValue('A subscription takes billing_cycle_anchor or billing_cycle_anchor_config, not both.');
            }
            $subscription->anchorConfig = $this->anchorConfig($params->nested('billing_cycle_anchor_config', array_keys(self::CONFIG)));
            $anchor = $this->nextTime($subscription);
        }
        if ($anchor === null && $start === null) {
            return;
        }
        if ($subscription->trialEnd !== null && $anchor !== null && $anchor < $subscription->trialEnd) { // Checked in Stripe test mode on 2026-12-30.
            throw StripeError::refusedValue('trial_end cannot be after the billing cycle anchor.', 'trial_end');
        }
        // A day of the month can be some days later, after a shorter month. Checked with a test clock on 2027-02-28.
        if ($anchor !== null && $subscription->anchorConfig === null && ($anchor < $subscription->created || $anchor > Subscription::shortestOf($subscription->items)->price->periodEnd($subscription->created))) {
            throw StripeError::refusedValue('billing_cycle_anchor has to be in the first period of the subscription.', 'billing_cycle_anchor');
        }
        $subscription->beginOn($start, $anchor);
    }

    /** @return array<string, int|null> */
    private function anchorConfig(Parameters $given): array
    {
        if (! $given->has('day_of_month')) {
            throw StripeError::missingParameter($given->name('day_of_month'));
        }
        $config = [];
        foreach (self::CONFIG as $name => [$least, $most]) {
            $config[$name] = $this->reader->count($given, $name);
            if ($config[$name] !== null && ($config[$name] < $least || $config[$name] > $most)) {
                throw StripeError::refusedValue("{$given->name($name)} takes {$least} to {$most}.", $given->name($name));
            }
        }

        return $config;
    }

    /**
     * The next time that the calendar shows this day. What the request leaves out comes from now. A month without the day has a bill on its last
     * one, but Stripe shows the first bill that is on the day itself. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/subscriptions/create#create_subscription-billing_cycle_anchor_config
     */
    private function nextTime(Subscription $subscription): int
    {
        $config = $subscription->anchorConfig ?? [];
        $shortest = Subscription::shortestOf($subscription->items)->price;
        // Checked in Stripe test mode on 2026-12-30.
        if (array_filter($subscription->items, fn (SubscriptionItem $item): bool => in_array($item->price->recurring['interval'] ?? '', ['month', 'year'], true)) === []) {
            throw StripeError::billingRule('billing_cycle_anchor_config needs a price per month or per year.');
        }
        $day = (int) ($config['day_of_month'] ?? 1);
        [$year, $month, $hour, $minute, $second] = array_map(intval(...), explode(' ', gmdate('Y n G i s', $subscription->created)));
        $time = (int) gmmktime($config['hour'] ?? $hour, $config['minute'] ?? $minute, $config['second'] ?? $second, $config['month'] ?? $month, 1, $year);
        for ($number = 0; ; $number++) {
            $first = Price::monthsAfter($time, $number * (isset($config['month']) ? 12 : 1));
            if ($first + (min($day, (int) gmdate('t', $first)) - 1) * 24 * 60 * 60 >= $subscription->created) {
                break;
            }
        }
        if (isset($config['month']) && $first + (min($day, (int) gmdate('t', $first)) - 1) * 24 * 60 * 60 > $shortest->periodEnd($subscription->created)) {
            throw StripeError::billingRule('The month and day of billing_cycle_anchor_config have to be in the first period of the subscription.');
        }
        $step = match ($shortest->recurring['interval'] ?? '') {
            'year' => $shortest->recurring['interval_count'] * 12,
            'month' => $shortest->recurring['interval_count'],
            default => 1,
        };
        for ($number = 0; $number < 48; $number++) { // After 48 of them, the calendar has come round to a leap year.
            $later = Price::monthsAfter($first, $number * $step);
            if ((int) gmdate('t', $later) >= $day) {
                return $later + ($day - 1) * 24 * 60 * 60;
            }
        }

        return $first + ((int) gmdate('t', $first) - 1) * 24 * 60 * 60;
    }

    /**
     * @link https://docs.stripe.com/billing/subscriptions/cancel#cancel-at-specific-date
     *
     * @param  string  $prefix  What the names begin with in a preview.
     */
    public function end(Subscription $subscription, Parameters $params, ApiVersion $version, string $prefix = ''): void
    {
        [$at, $withPeriod] = ["{$prefix}cancel_at", "{$prefix}cancel_at_period_end"];
        $param = $params->name($at) === 'cancel_at' ? null : $params->name($at); // Only a preview names it.
        if ($params->isEmpty($withPeriod)) {
            throw StripeError::refusedValue('cancel_at_period_end takes true or false.', $params->name($withPeriod));
        }
        $endsWithPeriod = $params->has($withPeriod) ? $params->boolean($withPeriod) : null;
        $ends = $subscription->periodEnds();
        if ($subscription->isClassic() && in_array($params->string($at), ['min_period_end', 'max_period_end'], true)) { // Checked in Stripe test mode on 2026-12-30.
            throw StripeError::billingRule("cancel_at={$params->string($at)} needs the flexible billing mode.");
        }
        if ($params->string($at) === 'max_billed_until' && ($subscription->isClassic() || $version->isBefore(ApiVersion::May2026))) { // Stripe says otherwise. Checked in Stripe test mode on 2026-12-30.
            throw StripeError::billingRule('cancel_at=max_billed_until needs the flexible billing mode and the API version 2026-05-27.dahlia or later.');
        }
        $time = match (true) {
            $params->isEmpty($at) => null,
            $params->string($at) === 'min_period_end' => min($ends),
            $params->string($at) === 'max_period_end' => max($ends),
            $params->string($at) === 'max_billed_until' => max($subscription->ends()),
            default => $this->reader->count($params, $at),
        };
        if ($time !== null && $endsWithPeriod !== null) {
            throw StripeError::refusedValue('A subscription takes cancel_at or cancel_at_period_end, not both.', $param);
        }
        if ($time !== null && $time <= $subscription->now()) {
            throw StripeError::refusedValue('cancel_at has to be in the future.', $param);
        }
        if ($time !== null) {
            $subscription->cancelOn($time);
        } elseif ($endsWithPeriod === true) {
            $subscription->cancelAtPeriodEnd();
        } elseif ($endsWithPeriod === false || $params->isEmpty($at)) {
            $subscription->keep();
        }
    }

    /** When a subscription ends that has just begun, also in a preview. */
    public function endNew(Subscription $subscription, Parameters $params, ApiVersion $version, string $prefix = ''): void
    {
        $this->end($subscription, $params, $version, $prefix);
        if ($subscription->isClassic() && $subscription->cancelAt === $subscription->periodEnd) {
            $subscription->endInFirstPeriod();
        }
    }

    /** @link https://docs.stripe.com/connect/subscriptions */
    public function share(Subscription $subscription, Parameters $params): void
    {
        $before = $subscription->shared->onBehalfOf;
        $subscription->shared = SharedRevenue::read($params->given('application_fee_percent', 'on_behalf_of', 'transfer_data'), $this->accounts, $subscription->account, $subscription->shared);
        if ($subscription->shared->onBehalfOf !== $before) { // Its invoices come from that account. Checked in Stripe test mode on 2026-12-30.
            $subscription->issuer = $subscription->shared->issuer();
        }
    }

    /**
     * What makes an invoice before the period is over. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/subscriptions/create#create_subscription-billing_thresholds
     * @link https://docs.stripe.com/api/subscriptions/create#create_subscription-pending_invoice_item_interval
     */
    public function early(Subscription $subscription, Parameters $params): void
    {
        if ($params->isEmpty('billing_thresholds')) {
            $subscription->billingThresholds = null;
        } elseif ($params->has('billing_thresholds')) {
            $given = $params->nested('billing_thresholds', ['amount_gte', 'reset_billing_cycle_anchor']);
            $least = $this->reader->count($given, 'amount_gte');
            if ($least !== null && $least < self::LEAST_THRESHOLD) {
                throw StripeError::refusedValue('A threshold is at least '.self::LEAST_THRESHOLD.'.', $given->name('amount_gte'));
            }
            $subscription->billingThresholds = [
                'amount_gte' => $least ?? $subscription->billingThresholds['amount_gte'] ?? null,
                'reset_billing_cycle_anchor' => $given->has('reset_billing_cycle_anchor') ? $given->boolean('reset_billing_cycle_anchor') : $subscription->billingThresholds['reset_billing_cycle_anchor'] ?? false,
            ];
        }
        if ($params->isEmpty('pending_invoice_item_interval')) {
            $subscription->billItemsEvery(null);
        } elseif ($params->has('pending_invoice_item_interval')) {
            $given = $params->nested('pending_invoice_item_interval', ['interval', 'interval_count']);
            $given->required('interval');
            $interval = (string) $given->choice('interval', ['day', 'month', 'week', 'year']);
            $count = $this->reader->count($given, 'interval_count') ?? 1;
            $days = $count * self::DAYS[$interval];
            if ($count < 1) {
                throw StripeError::outOfRange($given->name('interval_count'), 1, 365);
            }
            self::ensureOften($days, $subscription->items, $given->name('interval_count'), null);
            $subscription->billItemsEvery(['interval' => $interval, 'interval_count' => $count]);
        }
    }

    /**
     * @param  int  $days  Between two invoices for what waits.
     * @param  non-empty-list<SubscriptionItem>  $items
     */
    public static function ensureOften(int $days, array $items, string $count, ?string $param): void
    {
        if ($days > 365) {
            throw StripeError::refusedValue('What waits is billed at least once a year.', $count);
        }
        if ($days >= Subscription::shortestOf($items)->price->days()) {
            throw StripeError::billingRule('When set, the `pending_invoice_item_interval` must be more frequent than the natural subscription interval.', $param);
        }
    }

    /** @link https://docs.stripe.com/billing/collection-method */
    public function collection(Subscription $subscription, Parameters $params): void
    {
        $subscription->collectionMethod = match ($params->oneOf('collection_method', ['charge_automatically', 'send_invoice'])) {
            'send_invoice' => 'send_invoice',
            'charge_automatically' => 'charge_automatically',
            default => $subscription->collectionMethod,
        };
        $days = $this->reader->count($params, 'days_until_due');
        if ($subscription->collectionMethod === 'charge_automatically') {
            $subscription->daysUntilDue = $days === null ? null : throw StripeError::refusedValue('Only a subscription with collection_method=send_invoice takes days_until_due.');
        } else {
            $subscription->daysUntilDue = $days ?? $subscription->daysUntilDue ?? throw StripeError::refusedValue('A subscription with collection_method=send_invoice needs days_until_due.');
        }
    }

    /** @link https://docs.stripe.com/billing/subscriptions/pause-payment */
    public function pause(Subscription $subscription, Parameters $params): void
    {
        if (! $params->has('pause_collection')) {
            return;
        }
        if ($params->isEmpty('pause_collection')) {
            $subscription->pausedCollection = null;

            return;
        }
        $given = $params->nested('pause_collection', ['behavior', 'resumes_at']);
        $behaviour = $given->string('behavior') ?? throw StripeError::missingParameter($given->name('behavior'));
        $resumesAt = $given->isEmpty('resumes_at') ? null : $this->reader->count($given, 'resumes_at');
        $subscription->pausedCollection = match (true) {
            ! in_array($behaviour, self::WHILE_PAUSED, true) => throw StripeError::refusedValue('behavior takes '.implode(', ', self::WHILE_PAUSED).'.', $given->name('behavior')),
            $resumesAt !== null && $resumesAt <= $subscription->now() => null, // It goes on at once. Checked in Stripe test mode on 2026-12-28.
            default => ['behavior' => $behaviour, 'resumes_at' => $resumesAt],
        };
    }
}
