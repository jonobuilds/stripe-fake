<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Billing\Meter;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** @return array{string, string} A subscription that is paid by use, and its item. Older API versions take usage records. */
function metered(array $recurring = [], array $price = []): array
{
    $id = stripe()->prices->create($price + ['currency' => 'gbp', 'unit_amount' => 10, 'recurring' => ['interval' => 'month', 'usage_type' => 'metered', ...$recurring], 'product_data' => ['name' => 'Calls']])->id;
    $subscription = stripe()->subscriptions->create(['customer' => member(), 'items' => [['price' => $id]]]);

    return [$subscription->id, $subscription->items->data[0]->id];
}

function meter(string $formula = 'sum'): Meter
{
    return stripe()->billing->meters->create(['display_name' => 'Calls', 'event_name' => 'calls', 'default_aggregation' => ['formula' => $formula]]);
}

function used(string $customer, int $value, array $more = []): void
{
    stripe()->billing->meterEvents->create(['event_name' => 'calls', 'payload' => ['stripe_customer_id' => $customer, 'value' => (string) $value], ...$more]);
}

// https://docs.stripe.com/billing/subscriptions/usage-based Checked in Stripe test mode on 2026-12-28.
describe('meters', function () {
    it('bills what a customer has used when the period ends', function () {
        [$id] = metered(['meter' => meter()->id]);
        $subscription = stripe()->subscriptions->retrieve($id);

        // The classic billing mode begins with a line of 0. Checked in Stripe test mode on 2026-12-28.
        expect($subscription->latest_invoice === null)->toBe(! Version::isBefore('2025-09-30.clover'));

        used($subscription->customer, 25);
        used($subscription->customer, 7);
        $this->fake->subscription($id)->renews();

        expect(stripe()->invoices->all(['subscription' => $id])->data[0]->total)->toBe(320)
            ->and(stripe()->invoices->all(['subscription' => $id])->data[0]->status)->toBe('paid');
    });

    it('counts by the formula of the meter', function (string $formula, int $total) {
        [$id] = metered(['meter' => meter($formula)->id]);
        $customer = stripe()->subscriptions->retrieve($id)->customer;
        used($customer, 25);
        used($customer, 7);
        $this->fake->subscription($id)->renews();

        expect(stripe()->invoices->all(['subscription' => $id])->data[0]->total)->toBe($total);
    })->with(['sum' => ['sum', 320], 'count' => ['count', 20]] + (Version::isBefore('2025-03-31.basil') ? [] : ['last' => ['last', 70]]));

    it('takes back what was sent by mistake', function () {
        $meter = meter();
        $customer = customer();
        used($customer, 25);
        used($customer, 7, ['identifier' => 'call_1']);
        $sum = fn (): float => stripe()->billing->meters->allEventSummaries($meter->id, ['customer' => $customer, 'start_time' => intdiv(time(), 60) * 60 - 60, 'end_time' => intdiv(time(), 60) * 60 + 60])->data[0]->aggregated_value;

        expect($sum())->toEqual(32);

        stripe()->billing->meterEventAdjustments->create(['event_name' => 'calls', 'type' => 'cancel', 'cancel' => ['identifier' => 'call_1']]);

        expect($sum())->toEqual(25);
    });

    // https://docs.stripe.com/api/billing/meter-event-summary/list#list_billing_meter_event_summary-value_grouping_window "If not specified, a single event summary would be returned for the specified time range."
    it('sums the whole time that is asked for, or each hour of it', function () {
        $id = meter()->id;
        $customer = customer();
        $start = intdiv(time(), HOUR) * HOUR - 5 * HOUR;
        used($customer, 25, ['timestamp' => $start + 60]);
        used($customer, 7, ['timestamp' => $start + 3 * HOUR]);
        $summaries = fn (array $more = []): array => array_map(
            fn ($one): array => [$one->start_time, $one->end_time, (int) $one->aggregated_value],
            stripe()->billing->meters->allEventSummaries($id, $more + ['customer' => $customer, 'start_time' => $start, 'end_time' => $start + 4 * HOUR])->data,
        );

        expect($summaries())->toBe([[$start, $start + 4 * HOUR, 32]])
            ->and($summaries(['value_grouping_window' => 'hour']))->toEqualCanonicalizing([[$start, $start + HOUR, 25], [$start + 3 * HOUR, $start + 4 * HOUR, 7]]);
    });

    it('refuses events that Stripe refuses', function (Closure $send) {
        meter();
        $customer = customer();
        used($customer, 1, ['identifier' => 'call_1']);

        expect(thrownBy(fn () => $send($customer))->getHttpStatus())->toBe(400);
    })->with([
        'unknown name' => [fn ($customer) => stripe()->billing->meterEvents->create(['event_name' => 'nope', 'payload' => ['stripe_customer_id' => $customer, 'value' => '1']])],
        'no value' => [fn ($customer) => stripe()->billing->meterEvents->create(['event_name' => 'calls', 'payload' => ['stripe_customer_id' => $customer]])],
        'no customer' => [fn () => stripe()->billing->meterEvents->create(['event_name' => 'calls', 'payload' => ['value' => '1']])],
        'sent twice' => [fn ($customer) => used($customer, 1, ['identifier' => 'call_1'])],
        'too old' => [fn ($customer) => used($customer, 1, ['timestamp' => time() - 40 * DAY])],
        'in the future' => [fn ($customer) => used($customer, 1, ['timestamp' => time() + DAY])],
        'the same name again' => [fn () => meter()],
    ]);

    it('takes nothing for a meter that is off', function () {
        $meter = meter();
        stripe()->billing->meters->deactivate($meter->id);

        expect(thrownBy(fn () => used(customer(), 1))->getHttpStatus())->toBe(400);

        stripe()->billing->meters->reactivate($meter->id);
        used($customer = customer(), 1);

        expect(eventTypes())->toContain('billing.meter.deactivated', 'billing.meter.reactivated');
    });

    it('needs a meter for a price that is paid by use', function () {
        expect(thrownBy(fn () => metered())->getHttpStatus())->toBe(400);
    })->skip(Version::isBefore('2025-03-31.basil'), 'It can have usage records instead.');
})->skip(! Version::has('Billing\Meter'), 'Meters are newer than this version.');

// https://docs.stripe.com/api/usage_records Checked in Stripe test mode on 2026-12-28.
describe('usage records', function () {
    it('bills the usage that was reported', function (array $recurring, int $total) {
        [$id, $item] = metered($recurring);
        stripe()->subscriptionItems->createUsageRecord($item, ['quantity' => 100]);
        stripe()->subscriptionItems->createUsageRecord($item, ['quantity' => 5, 'timestamp' => time() + 60]); // Clocks may differ a little.

        expect(stripe()->invoices->upcoming(['subscription' => $id])->total)->toBe($total);

        $this->fake->subscription($id)->renews();

        expect(stripe()->invoices->all(['subscription' => $id])->data[0]->total)->toBe($total);
    })->with(['sum' => [[], 1050], 'max' => [['aggregate_usage' => 'max'], 1000], 'last' => [['aggregate_usage' => 'last_during_period'], 50]]);

    it('replaces a record of the same moment', function () {
        [, $item] = metered();
        $time = time();
        stripe()->subscriptionItems->createUsageRecord($item, ['quantity' => 100, 'timestamp' => $time]);
        stripe()->subscriptionItems->createUsageRecord($item, ['quantity' => 5, 'timestamp' => $time, 'action' => 'set']);

        expect(stripe()->subscriptionItems->allUsageRecordSummaries($item)->data[0]->total_usage)->toBe(5);
    });

    it('refuses usage of the future, or of a price that is not metered', function () {
        [, $item] = metered();

        expect(thrownBy(fn () => stripe()->subscriptionItems->createUsageRecord($item, ['quantity' => 1, 'timestamp' => time() + DAY]))->getStripeParam())->toBe('timestamp')
            ->and(thrownBy(fn () => stripe()->subscriptionItems->createUsageRecord(subscribe()->items->data[0]->id, ['quantity' => 1]))->getHttpStatus())->toBe(400);
    });
})->skip(! Version::isBefore('2025-03-31.basil'), 'Newer versions have meters instead.');

// https://docs.stripe.com/billing/subscriptions/usage-based/billing-credits Checked in Stripe test mode on 2026-12-28.
describe('credits', function () {
    function credit(string $customer, int $amount = 1000, array $more = []): string
    {
        return stripe()->billing->creditGrants->create(['customer' => $customer, 'category' => 'paid', 'amount' => ['type' => 'monetary', 'monetary' => ['currency' => 'gbp', 'value' => $amount]], 'applicability_config' => ['scope' => ['price_type' => 'metered']], ...$more])->id;
    }

    function credits(string $customer): int
    {
        return stripe()->billing->creditBalanceSummary->retrieve(['customer' => $customer, 'filter' => ['type' => 'applicability_scope', 'applicability_scope' => ['price_type' => 'metered']]])->balances[0]->available_balance->monetary->value;
    }

    it('keeps credits until they end or are taken back', function () {
        $customer = customer();
        $first = credit($customer);
        $second = credit($customer, 500);
        credit($customer, 300, ['effective_at' => time() + DAY]);

        expect(credits($customer))->toBe(1500);

        stripe()->billing->creditGrants->expire($first);

        expect(credits($customer))->toBe(500);

        stripe()->billing->creditGrants->voidGrant($second);

        expect(credits($customer))->toBe(0)
            ->and(stripe()->billing->creditGrants->all(['customer' => $customer])->data)->toHaveCount(3)
            ->and(stripe()->billing->creditBalanceTransactions->all(['customer' => $customer])->data)->not->toBe([])
            ->and(thrownBy(fn () => credit($customer, 0))->getStripeParam())->toBe('amount[monetary][value]');
    });

    it('stops the test instead of ignoring credits on an invoice', function () {
        [$id] = metered(['meter' => meter()->id]);
        $customer = stripe()->subscriptions->retrieve($id)->customer;
        credit($customer);
        used($customer, 5);

        expect(fn () => $this->fake->subscription($id)->renews())->toThrow(StripeFakeException::class, 'credit');
        StripeFake::finish();
    });
})->skip(! Version::has('Billing\CreditGrant'), 'Credits are newer than this version.');
