<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Contract\PlanStories;
use JonoBuilds\StripeFake\Tests\Time;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
use Stripe\Subscription;

// Changes that meet something else: an end, a trial, a schedule, usage, or what waits for the next invoice.
// Checked in Stripe test mode on 2026-12-29. The stories compare the whole answers, see tests/Contract/ChangeStories.php.

beforeEach(function () {
    Time::$frozenAt = gmmktime(12, 0, 0, 12, 29, 2026);
    $this->fake = StripeFake::install();
});

afterEach(function () {
    Time::$frozenAt = null;
});

/** The billing mode in a request, or a skipped test when the API version has only the classic one. */
function forMode(string $type): array
{
    if (Version::isBefore('2025-06-30.basil')) {
        return $type === 'classic' ? [] : test()->markTestSkipped('This API version has no billing modes.');
    }

    return ['billing_mode' => ['type' => $type]];
}

/** A plan of 10.00 a month, ten days in. */
function tenDaysAgo(string $type, array $extra = []): Subscription
{
    $subscription = subscribe(extra: $extra + forMode($type));
    test()->fake->subscription($subscription->id)->daysPass(10);

    return $subscription;
}

function amountsOf(iterable $lines): array
{
    return array_map(fn ($line): int => $line->amount, [...$lines]);
}

function previewedAmounts(Subscription $subscription, array $change = []): array
{
    return amountsOf(PlanStories::preview(stripe(), ['subscription' => $subscription->id], $change)->lines->data);
}

function updated(Subscription $subscription, array $params): Subscription
{
    return stripe()->subscriptions->update($subscription->id, $params);
}

/** Another price for the first item. */
function toPrice(Subscription $subscription, string $price): array
{
    return ['items' => [['id' => $subscription->items->data[0]->id, 'price' => $price]]];
}

function anchoredNow(): array
{
    return ['billing_cycle_anchor' => Version::isBefore('2026-09-30.endive') ? 'now' : ['type' => 'now']];
}

function addFee(Subscription $subscription, int $amount = 300): void
{
    stripe()->invoiceItems->create(['customer' => $subscription->customer, 'subscription' => $subscription->id, 'amount' => $amount, 'currency' => 'gbp']);
}

/** @return list<int> */
function stillWaiting(Subscription $subscription): array
{
    return amountsOf(stripe()->invoiceItems->all(['customer' => $subscription->customer, 'pending' => true])->data);
}

it('credits the time after the end of a plan once', function (string $type) {
    $subscription = tenDaysAgo($type);
    $day = $subscription->created;
    updated($subscription, ['cancel_at' => $day + 15 * DAY]);

    expect(stillWaiting($subscription))->toBe([-516])
        ->and(array_sum(previewedAmounts($subscription, ['cancel_now' => true])))->toBe(-677);

    updated($subscription, toPrice($subscription, monthly(3000)));

    expect(stillWaiting($subscription))->toEqualCanonicalizing([-516, -161, 484]);
})->with(['classic', 'flexible']);

it('credits the time before the end of a plan when a trial starts or the plan ends', function (string $type) {
    [$tried, $ended] = [tenDaysAgo($type), tenDaysAgo($type)];
    foreach ([$tried, $ended] as $subscription) {
        updated($subscription, ['cancel_at' => $subscription->created + 15 * DAY]);
    }

    expect(amountsOf(invoiceOf(updated($tried, ['trial_end' => $tried->created + 12 * DAY]))->lines->data))->toEqualCanonicalizing([-516, -161, 0]);

    stripe()->subscriptions->cancel($ended->id, ['prorate' => true]);

    expect(stillWaiting($ended))->toEqualCanonicalizing([-516, -161])
        ->and(again($ended)->cancel_at)->toBeNull();
})->with(['classic', 'flexible']);

it('credits everything when a plan goes on that would have ended', function (string $type) {
    $subscription = tenDaysAgo($type);
    updated($subscription, ['cancel_at' => $subscription->created + 15 * DAY]);
    updated($subscription, ['cancel_at' => '']);

    expect(array_sum(stillWaiting($subscription)))->toBe(0)
        ->and(array_sum(previewedAmounts($subscription, ['cancel_now' => true])))->toBe(-677);
})->with(['classic', 'flexible']);

// https://docs.stripe.com/billing/subscriptions/billing-cycle#changing
it('bills what waits with a new period, the older first in the classic billing mode', function (Closure $change, array $extra, array $amounts) {
    $subscription = tenDaysAgo('classic', $extra);
    addFee($subscription);
    $params = $change($subscription);

    expect(previewedAmounts($subscription, $params))->toBe($amounts)
        ->and(amountsOf(invoiceOf(updated($subscription, $params))->lines->data))->toBe($amounts)
        ->and(stillWaiting($subscription))->toBe([]);
})->with([
    'a new anchor' => [fn () => anchoredNow(), [], [300, -677, 1000]],
    'another interval' => [fn ($subscription) => toPrice($subscription, stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 9000, 'recurring' => ['interval' => 'year'], 'product_data' => ['name' => 'Plan']])->id), [], [300, -677, 9000]],
    'a trial' => [fn ($subscription) => ['trial_end' => $subscription->created + 15 * DAY], [], [300, -677, 0]],
    'the end of a trial' => [fn () => ['trial_end' => 'now'], ['trial_period_days' => 20], [300, 1000]],
]);

it('previews a trial with what waits in the flexible billing mode', function () {
    $subscription = tenDaysAgo('flexible');
    addFee($subscription);

    expect(previewedAmounts($subscription, ['trial_end' => $subscription->created + 15 * DAY]))->toBe([-677, 300, 0]);
});

it('leaves waiting what an update that waits for its payment does not bill', function (string $type, array $billed, array $waiting) {
    $subscription = tenDaysAgo($type);
    addFee($subscription);

    $changed = updated($subscription, toPrice($subscription, monthly(3000)) + ['payment_behavior' => 'pending_if_incomplete', 'proration_behavior' => 'always_invoice']);

    expect(amountsOf(invoiceOf($changed)->lines->data))->toEqualCanonicalizing($billed)
        ->and(stillWaiting($subscription))->toBe($waiting);
})->with(['classic' => ['classic', [2032, -677], [300]], 'flexible' => ['flexible', [2032, -677], [300]]]);

it('gives up an upgrade that waits when a trial starts', function (string $type) {
    $subscription = tenDaysAgo($type);
    changeCard($subscription, BROKEN);
    $waits = updated($subscription, toPrice($subscription, monthly(3000)) + ['payment_behavior' => 'pending_if_incomplete', 'proration_behavior' => 'always_invoice']);
    expect($waits->pending_update)->not->toBeNull();
    changeCard($subscription, 'pm_card_visa');

    $tried = updated($subscription, ['trial_end' => $subscription->created + 15 * DAY]);

    expect(stripe()->invoices->retrieve($waits->latest_invoice)->status)->toBe('void')
        ->and([$tried->status, $tried->pending_update, $tried->items->data[0]->price->unit_amount])->toBe(['trialing', null, 1000])
        ->and($tried->trial_start)->toBe($subscription->created + 10 * DAY);
})->with(['classic', 'flexible']);

// https://docs.stripe.com/billing/subscriptions/billing-mode/compare
it('ends a trial with its subscription in the classic billing mode', function () {
    $subscription = subscribe(extra: ['trial_period_days' => 20] + forMode('classic'));
    $day = fn (int $number): int => $subscription->created + $number * DAY;

    $ending = updated($subscription, ['cancel_at' => $day(10)]);
    expect([$ending->trial_end, $ending->billing_cycle_anchor, periodOf($ending)[1]])->toBe([$day(10), $day(10), $day(10)]);

    $goesOn = updated($subscription, ['cancel_at' => '']);
    expect([$goesOn->trial_end, $goesOn->billing_cycle_anchor, $goesOn->cancel_at])->toBe([$day(10), $day(20), null]);

    $this->fake->subscription($subscription->id)->trialEnds();
    expect(periodOf(again($subscription)))->toBe([$day(10), $day(20)])
        ->and(invoiceOf(again($subscription))->total)->toBe(323);

    $this->fake->subscription($subscription->id)->renews();
    expect(invoiceOf(again($subscription))->total)->toBe(1000);
});

it('leaves the trial as it is in the flexible billing mode, and when a new subscription ends before it', function (string $type, Closure $make) {
    $subscription = $make(['trial_period_days' => 20] + forMode($type));

    expect([$subscription->trial_end, $subscription->cancel_at])->toBe([$subscription->created + 20 * DAY, $subscription->created + 10 * DAY]);
})->with([
    'flexible' => ['flexible', fn (array $extra) => updated(subscribe(extra: $extra), ['cancel_at' => Time::$frozenAt + 10 * DAY])],
    'new' => ['classic', fn (array $extra) => subscribe(extra: $extra + ['cancel_at' => Time::$frozenAt + 10 * DAY])],
]);

it('splits the phase of a schedule when a trial starts, moves or ends', function (string $type) {
    $subscription = tenDaysAgo($type);
    $schedule = stripe()->subscriptionSchedules->create(['from_subscription' => $subscription->id])->id;
    $day = fn (int $number): int => $subscription->created + $number * DAY;
    $phases = fn (): array => array_map(fn ($phase): array => [$phase->start_date, $phase->end_date, $phase->trial_end], stripe()->subscriptionSchedules->retrieve($schedule)->phases);

    $late = thrownBy(fn () => updated($subscription, ['trial_end' => $day(40)]));
    expect($late)->toBeInstanceOf(InvalidRequestException::class)
        ->and([$late->getError()->param, $late->getHttpStatus()])->toBe(['subscription', 400]);

    updated($subscription, ['trial_end' => $day(15)]);
    expect($phases())->toBe([[$day(0), $day(10), null], [$day(10), $day(31), $day(15)]]);

    $this->fake->subscription($subscription->id)->daysPass(2);
    updated($subscription, ['trial_end' => $day(18)]);
    expect($phases())->toBe([[$day(10), $day(12), $day(12)], [$day(12), $day(31), $day(18)]]);

    $this->fake->subscription($subscription->id)->daysPass(1);
    updated($subscription, ['trial_end' => 'now']);
    expect($phases())->toBe([[$day(12), $day(13), $day(13)], [$day(13), $day(31), null]]);
})->with(['classic', 'flexible']);

it('schedules the period after a trial too', function () {
    $subscription = subscribe(extra: ['trial_period_days' => 20]);
    $phases = stripe()->subscriptionSchedules->create(['from_subscription' => $subscription->id])->phases;

    expect(array_map(fn ($phase): array => [$phase->end_date, $phase->trial_end], $phases))
        ->toBe([[$subscription->trial_end, $subscription->trial_end], [strtotime('+1 month', $subscription->trial_end), null]]);
});

/** A plan by usage of which 10 were used at 9p each, and a price of 20p. */
function meteredPlan(string $type, array $recurring): array
{
    [$old, $new] = array_map(fn (int $amount): string => stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => $amount, 'recurring' => ['interval' => 'month', 'usage_type' => 'metered'] + $recurring, 'product_data' => ['name' => 'Calls']])->id, [9, 20]);

    return [subscribe(extra: ['items' => [['price' => $old]]] + forMode($type)), $new];
}

function useCalls(Subscription $subscription, int $calls): void
{
    stripe()->billing->meterEvents->create(['event_name' => 'calls', 'payload' => ['stripe_customer_id' => $subscription->customer, 'value' => (string) $calls]]);
}

function callMeter(): array
{
    return ['meter' => stripe()->billing->meters->create(['display_name' => 'Calls', 'event_name' => 'calls', 'default_aggregation' => ['formula' => 'sum']])->id];
}

it('bills what a meter counted before another price as the billing mode says', function (string $type, string $prorations, array $waiting) {
    [$subscription, $price] = meteredPlan($type, callMeter());
    useCalls($subscription, 10);
    $change = toPrice($subscription, $price) + ['proration_behavior' => $prorations];

    expect(array_sum(previewedAmounts($subscription, $change)))->toBe(array_sum($waiting));
    updated($subscription, $change);
    expect(stillWaiting($subscription))->toBe($waiting)
        ->and(array_sum(previewedAmounts($subscription)))->toBe(array_sum($waiting));

    useCalls($subscription, 3);
    $this->fake->subscription($subscription->id)->renews();
    expect(invoiceOf(again($subscription))->total)->toBe(array_sum($waiting) + 60);
})->with([
    'classic' => ['classic', 'create_prorations', []],
    'flexible' => ['flexible', 'create_prorations', [90]],
    'flexible without prorations' => ['flexible', 'none', []],
])->skip(fn () => ! Version::has('Billing\Meter'), 'This release has no meters.');

it('changes between a price by usage and another one in the classic billing mode only', function (string $type, bool $isRefused) {
    [$subscription] = meteredPlan($type, callMeter());
    $licensed = subscribe(extra: forMode($type));
    $calls = [
        fn () => updated($subscription, toPrice($subscription, monthly(700))),
        fn () => updated($licensed, toPrice($licensed, $subscription->items->data[0]->price->id)),
        fn () => stripe()->subscriptionItems->update($licensed->items->data[0]->id, ['price' => $subscription->items->data[0]->price->id]),
    ];

    if ($isRefused) {
        foreach ($calls as $call) {
            expect(thrownBy($call))->toBeInstanceOf(InvalidRequestException::class);
        }
        expect(previewedAmounts($subscription, toPrice($subscription, monthly(700))))->toBe([0, 700, 700]);
    } else {
        expect(array_map(fn (Closure $call): string => $call()->object, $calls))->toBe(['subscription', 'subscription', 'subscription_item'])
            ->and(stillWaiting($subscription))->toBe([700])
            ->and(stillWaiting($licensed))->toBe([-1000]);
    }
})->with(['classic' => ['classic', false], 'flexible' => ['flexible', true]])->skip(fn () => ! Version::has('Billing\Meter'), 'This release has no meters.');

it('bills usage records by the last price, and takes their item away only with clear_usage', function () {
    [$subscription, $price] = meteredPlan('classic', []);
    $item = $subscription->items->data[0]->id;
    stripe()->subscriptionItems->create(['subscription' => $subscription->id, 'price' => monthly()]);
    stripe()->subscriptionItems->createUsageRecord($item, ['quantity' => 10, 'timestamp' => Time::$frozenAt]);
    updated($subscription, toPrice($subscription, $price));

    expect(array_sum(previewedAmounts($subscription)))->toBe(2200); // With the first month of the other item.
    foreach ([
        fn () => updated($subscription, ['items' => [['id' => $item, 'deleted' => true]]]),
        fn () => stripe()->subscriptionItems->delete($item),
        fn () => updated($subscription, toPrice($subscription, monthly())),
    ] as $call) {
        $error = thrownBy($call);
        expect($error)->toBeInstanceOf(InvalidRequestException::class)
            ->and([$error->getError()->code ?? null, $error->getError()->param ?? null, $error->getHttpStatus()])->toBe([null, null, 400]);
    }
    expect(stripe()->subscriptionItems->delete($item, ['clear_usage' => true])->deleted)->toBeTrue();
})->skip(fn () => ! Version::isBefore('2025-03-31.basil'), 'This API version has no usage records.');

it('schedules a price by usage without a quantity', function () {
    [$subscription] = meteredPlan('classic', Version::isBefore('2025-03-31.basil') ? [] : callMeter());
    $schedule = fn (array $more) => stripe()->subscriptionSchedules->create(['customer' => $subscription->customer, 'start_date' => 'now', 'phases' => [['items' => [['price' => $subscription->items->data[0]->price->id] + $more], 'end_date' => Time::$frozenAt + 31 * DAY]]]);

    expect($made = $schedule([]))->status->toBe('active')
        ->and($made->phases[0]->items[0]->toArray())->not->toHaveKey('quantity')
        ->and(stripe()->subscriptionSchedules->update($made->id, ['metadata' => ['a' => 'b']])->status)->toBe('active')
        ->and(stripe()->subscriptionSchedules->create(['from_subscription' => $subscription->id])->phases[0]->items[0]->toArray())->not->toHaveKey('quantity')
        ->and(thrownBy(fn () => $schedule(['quantity' => 1])))->toBeInstanceOf(InvalidRequestException::class);
});

it('takes a billing mode in a preview from 2025-06-30.basil on', function () {
    $preview = fn () => stripe()->invoices->createPreview(['customer' => member(), 'subscription_details' => ['items' => [['price' => monthly()]], 'billing_mode' => ['type' => 'flexible']]]);

    if (Version::isBefore('2025-06-30.basil')) {
        expect(thrownBy($preview)->getError()->toArray())->toMatchArray(['code' => 'parameter_unknown', 'param' => 'subscription_details[billing_mode]']);
    } else {
        expect($preview()->total)->toBe(1000);
    }
})->skip(fn () => ! Version::has('Invoice', 'createPreview'), 'This release has no such endpoint.');

it('says what a preview does not do', function (string $named, Closure $change) {
    $subscription = subscribe();
    $details = $change($subscription);
    $isNew = isset($details['items']);

    saysUnsupported($named, fn () => PlanStories::preview(stripe(), [$isNew ? 'customer' : 'subscription' => $isNew ? $subscription->customer : $subscription->id], $details));
})->with([
    'a new one that ends now' => ['the end of a new subscription', fn () => ['items' => [['price' => monthly()]], 'cancel_now' => true]],
    'a new one that ends with its period' => ['the end of a new subscription', fn () => ['items' => [['price' => monthly()]], 'cancel_at_period_end' => true]],
    'a new one that ends on a day' => ['the end of a new subscription', fn () => ['items' => [['price' => monthly()]], 'cancel_at' => Time::$frozenAt + 5 * DAY]],
    'an end now with an anchor' => ['with billing_cycle_anchor', fn () => ['cancel_now' => true] + anchoredNow()],
    'an end now and on a day' => ['with cancel_at', fn () => ['cancel_now' => true, 'cancel_at' => Time::$frozenAt + 5 * DAY]],
    'an end now and with the period' => ['with cancel_at_period_end', fn () => ['cancel_now' => true, 'cancel_at_period_end' => true]],
    'an end now with a date' => ['with proration_date', fn () => ['cancel_now' => true, 'proration_date' => Time::$frozenAt]],
    'an end now with a trial' => ['with trial_end', fn () => ['cancel_now' => true, 'trial_end' => Time::$frozenAt + 5 * DAY]],
]);

it('starts a trial only in a subscription that is active and has no price by usage', function (string $named, Closure $make) {
    $subscription = $make();

    saysUnsupported($named, fn () => updated($subscription, ['trial_end' => Time::$frozenAt + 40 * DAY]));
})->with([
    'past due' => ['past_due', function () {
        $subscription = subscribe();
        changeCard($subscription, BROKEN);

        return updated($subscription, toPrice($subscription, monthly(3000)) + ['proration_behavior' => 'always_invoice']);
    }],
    'by usage' => ['metered prices', fn () => meteredPlan('classic', Version::isBefore('2025-03-31.basil') ? [] : callMeter())[0]],
]);

it('reads a preview only on the API version that made it', function () {
    $preview = stripe()->invoices->createPreview(['subscription' => subscribe()->id]);
    $other = Version::isBefore('2026-12-16.endive') ? '2026-12-16.endive' : '2026-11-18.endive';

    saysUnsupported('another API version', fn () => stripe()->invoices->retrieve($preview->id, [], ['stripe_version' => $other]));
})->skip(fn () => Version::isBefore('2025-03-31.basil'), 'This API version does not keep a preview.');

it('names the discounts that a proration counts already in the flexible billing mode only', function (string $type, bool $isNamed) {
    $coupon = stripe()->coupons->create(['percent_off' => 50, 'duration' => 'forever'])->id;
    $subscription = tenDaysAgo($type, ['discounts' => [['coupon' => $coupon]]]);
    updated($subscription, toPrice($subscription, monthly(3000)));
    $credit = array_values(array_filter(stripe()->invoiceItems->all(['customer' => $subscription->customer, 'pending' => true])->data, fn ($item): bool => $item->amount < 0))[0];

    expect(array_column($credit->proration_details->toArray()['discount_amounts'], 'discount'))->toBe($isNamed ? again($subscription)->discounts : []);
})->with(['classic' => ['classic', false], 'flexible' => ['flexible', true]])->skip(fn () => Version::isBefore('2025-09-30.clover'), 'This API version does not explain a proration.');

it('unlinks what waits when a subscription ends with a credit that waits too', function (array $params, int $linked) {
    $subscription = tenDaysAgo('classic');
    addFee($subscription);
    stripe()->subscriptions->cancel($subscription->id, $params);
    $items = stripe()->invoiceItems->all(['customer' => $subscription->customer])->data;

    expect(count(array_filter($items, fn ($item): bool => ($item->subscription ?? $item->parent->subscription_details->subscription ?? null) !== null)))->toBe($linked);
})->with([
    'a credit that waits' => [['prorate' => true], 0],
    'a credit that is billed' => [['prorate' => true, 'invoice_now' => true], 2],
    'no credit' => [[], 1],
]);
