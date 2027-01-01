<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Until when a subscription is billed ahead, for some of its prices or for all.
 *
 * The errors come from Stripe test mode, checked on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/subscriptions/create#create_subscription-billing_schedules
 */
final readonly class BillingSchedules
{
    public function __construct(private Catalogue $catalogue, private PlanReader $reader) {}

    /**
     * What a request says takes the place of what was there.
     *
     * @return list<array{applies_to: list<array{price: string, type: string}>|null, bill_until: array{computed_timestamp: int, duration: array{interval: string, interval_count: int}|null, timestamp: int|null, type: string}, key: string}>
     */
    public function read(Subscription $subscription, Parameters $params): array
    {
        if (! $params->has('billing_schedules')) {
            return $subscription->billingSchedules;
        }
        if ($params->isEmpty('billing_schedules')) {
            return [];
        }
        if ($subscription->isClassic()) {
            throw StripeError::billingRule('Billing schedules need the flexible billing mode.');
        }
        $schedules = $keys = $prices = [];
        foreach ($params->each('billing_schedules', ['applies_to', 'bill_until', 'key']) as $given) {
            $until = $this->end($subscription, $given);
            if ($until['computed_timestamp'] < min($subscription->periodEnds())) {
                throw StripeError::billingRule('A billing schedule cannot end before the current period does.');
            }
            $applies = $this->appliesTo($subscription, $given);
            $key = $given->notEmpty('key') ?? Id::make('billing_schedule');
            array_push($prices, ...($applies === null ? [''] : array_column($applies, 'price')));
            $keys[] = $key;
            $schedules[] = ['applies_to' => $applies, 'bill_until' => $until, 'key' => $key];
        }
        if (count(array_unique($keys)) < count($keys)) {
            throw StripeError::billingRule('Two billing schedules have the same key.');
        }
        if (count(array_unique($prices)) < count($prices)) {
            throw StripeError::billingRule('Two billing schedules are for the same price.');
        }

        return $schedules;
    }

    /**
     * None goes on after the subscription, once that is set to end. Checked in Stripe test mode on 2026-12-30.
     *
     * @return list<array{applies_to: list<array{price: string, type: string}>|null, bill_until: array{computed_timestamp: int, duration: array{interval: string, interval_count: int}|null, timestamp: int|null, type: string}, key: string}>
     */
    public static function until(Subscription $subscription): array
    {
        $end = $subscription->cancelsAtPeriodEnd ? $subscription->periodEnd : $subscription->cancelAt;

        return array_map(fn (array $schedule): array => $end !== null && $schedule['bill_until']['computed_timestamp'] > $end
            ? ['bill_until' => ['computed_timestamp' => $end, 'duration' => null, 'timestamp' => $end, 'type' => 'timestamp']] + $schedule
            : $schedule, $subscription->billingSchedules);
    }

    /** @return array{computed_timestamp: int, duration: array{interval: string, interval_count: int}|null, timestamp: int|null, type: string} */
    private function end(Subscription $subscription, Parameters $given): array
    {
        if (! $given->has('bill_until')) {
            throw StripeError::missingParameter($given->name('bill_until'));
        }
        $until = $given->nested('bill_until', ['duration', 'timestamp', 'type']);
        $until->required('type');
        if ($until->choice('type', ['duration', 'timestamp']) === 'timestamp') {
            $time = $this->reader->count($until, 'timestamp') ?? throw StripeError::billingRule('type=timestamp needs a timestamp.');

            return ['computed_timestamp' => $time, 'duration' => null, 'timestamp' => $time, 'type' => 'timestamp'];
        }
        if (! $until->has('duration')) {
            throw StripeError::billingRule('You must set `bill_until[duration]` when specifying `bill_until[type]=duration`.');
        }
        $duration = $until->nested('duration', ['interval', 'interval_count']);
        $duration->required('interval');
        $interval = (string) $duration->choice('interval', ['day', 'month', 'week', 'year']);
        $count = $this->reader->count($duration, 'interval_count') ?? 1;

        return ['computed_timestamp' => Price::after($subscription->now(), $interval, $count), 'duration' => ['interval' => $interval, 'interval_count' => $count], 'timestamp' => null, 'type' => 'duration'];
    }

    /** @return list<array{price: string, type: string}>|null */
    private function appliesTo(Subscription $subscription, Parameters $given): ?array
    {
        $prices = [];
        foreach ($given->has('applies_to') ? $given->each('applies_to', ['price', 'type']) : [] as $one) {
            $id = $one->required('price');
            $this->catalogue->price($id, $subscription->account) ?? throw StripeError::noSuchPrice($id, $one->name('price'));
            $prices[] = ['price' => $id, 'type' => 'price'];
        }

        return $prices === [] ? null : $prices;
    }
}
