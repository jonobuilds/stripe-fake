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

    private const CONFIG = ['day_of_month' => [1, 31], 'hour' => [0, 23], 'minute' => [0, 59], 'month' => [1, 12], 'second' => [0, 59]];

    public function __construct(private PlanReader $reader, private Accounts $accounts) {}

    /**
     * When a new subscription began, and when it is billed.
     *
     * @link https://docs.stripe.com/billing/subscriptions/billing-cycle
     * @link https://docs.stripe.com/billing/subscriptions/backdating
     */
    public function begin(Subscription $subscription, Parameters $params, ApiVersion $version): void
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
            $anchor = $this->nextTime($subscription, $params);
        }
        if ($anchor === null && $start === null) {
            return;
        }
        if ($subscription->trialEnd !== null) {
            throw $params->unsupported(($anchor === null ? 'backdate_start_date' : 'a billing cycle anchor').' together with a trial');
        }
        // A day of the month can be some days later, after a shorter month. Checked with a test clock on 2027-02-28.
        if ($anchor !== null && $subscription->anchorConfig === null && ($anchor < $subscription->created || $anchor > $subscription->periodEnd)) {
            throw StripeError::refusedValue('billing_cycle_anchor has to be in the first period of the subscription.', 'billing_cycle_anchor');
        }
        $subscription->beginOn($start, $anchor, $version->billsClassically());
    }

    /**
     * The fake only has the billing mode that a subscription gets when a request does not name any.
     *
     * @link https://docs.stripe.com/billing/subscriptions/billing-mode
     */
    public function ensureUsualMode(Parameters $params, ApiVersion $version): void
    {
        $type = $params->has('billing_mode') ? $params->nested('billing_mode', ['type'])->required('type') : null;
        if ($type !== null && $type !== $version->billingMode()['type']) {
            throw $params->unsupported("billing_mode[type]={$type}");
        }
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
     * The next time that the calendar shows this day. What the request leaves out comes from now.
     *
     * @link https://docs.stripe.com/api/subscriptions/create#create_subscription-billing_cycle_anchor_config
     */
    private function nextTime(Subscription $subscription, Parameters $params): int
    {
        $config = $subscription->anchorConfig ?? [];
        $interval = $subscription->items[0]->price->recurring['interval'] ?? '';
        if (! in_array($interval, ['month', 'year'], true) || (isset($config['month']) && $interval !== 'year')) {
            throw $params->unsupported("billing_cycle_anchor_config with these settings for a price per {$interval}");
        }
        [$year, $month, $hour, $minute, $second] = array_map(intval(...), explode(' ', gmdate('Y n G i s', $subscription->created)));
        $time = (int) gmmktime($config['hour'] ?? $hour, $config['minute'] ?? $minute, $config['second'] ?? $second, $config['month'] ?? $month, 1, $year);
        for ($number = 0; ; $number++) {
            $first = Price::monthsAfter($time, $number * (isset($config['month']) ? 12 : 1));
            $next = $first + (min((int) ($config['day_of_month'] ?? 1), (int) gmdate('t', $first)) - 1) * 24 * 60 * 60;
            if ($next >= $subscription->created) {
                return $next;
            }
        }
    }

    /** @link https://docs.stripe.com/billing/subscriptions/cancel#cancel-at-specific-date */
    public function end(Subscription $subscription, Parameters $params): void
    {
        if ($params->isEmpty('cancel_at_period_end')) {
            throw StripeError::refusedValue('cancel_at_period_end takes true or false.', 'cancel_at_period_end');
        }
        $endsWithPeriod = $params->has('cancel_at_period_end') ? $params->boolean('cancel_at_period_end') : null;
        if (in_array($params->string('cancel_at'), ['min_period_end', 'max_period_end'], true)) {
            throw $params->unsupported("cancel_at={$params->string('cancel_at')}");
        }
        $time = $params->isEmpty('cancel_at') ? null : $this->reader->count($params, 'cancel_at');
        if ($time !== null && $endsWithPeriod !== null) {
            throw StripeError::refusedValue('A subscription takes cancel_at or cancel_at_period_end, not both.');
        }
        if ($time !== null && $time <= $subscription->now()) {
            throw StripeError::refusedValue('cancel_at has to be in the future.');
        }
        if ($time !== null) {
            $subscription->cancelOn($time);
        } elseif ($endsWithPeriod === true) {
            $subscription->cancelAtPeriodEnd();
        } elseif ($endsWithPeriod === false || $params->isEmpty('cancel_at')) {
            $subscription->keep();
        }
    }

    /** @link https://docs.stripe.com/connect/subscriptions */
    public function share(Subscription $subscription, Parameters $params): void
    {
        $subscription->shared = SharedRevenue::read($params->given('application_fee_percent', 'on_behalf_of', 'transfer_data'), $this->accounts, $subscription->account, $subscription->shared);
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
