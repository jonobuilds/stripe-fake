<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Subscription;

// Stripe announces a renewal some days before. The setting "Upcoming renewal events" of the account says how many, and it was seven days
// in Stripe test mode on 2026-12-29. https://docs.stripe.com/billing/subscriptions/webhooks

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** @param  array<string, mixed>  $extra */
function subscribeWithClock(array $extra = []): Subscription
{
    test()->clock = stripe()->testHelpers->testClocks->create(['frozen_time' => gmmktime(12, 0, 0, 3, 1, 2027)]);
    $customer = stripe()->customers->create(['email' => 'sam@shop.test', 'test_clock' => test()->clock->id])->id;
    stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => savedCard($customer)]]);

    return stripe()->subscriptions->create($extra + ['customer' => $customer, 'items' => [['price' => monthly()]]]);
}

function upcomingAfter(float $days): int
{
    stripe()->testHelpers->testClocks->advance(test()->clock->id, ['frozen_time' => test()->clock->frozen_time + (int) ($days * DAY)]);

    return array_count_values(eventTypes())['invoice.upcoming'] ?? 0;
}

it('announces a renewal seven days before with a test clock', function () {
    $subscription = subscribeWithClock();
    [$start, $end] = periodOf($subscription);
    stripe()->invoiceItems->create(['customer' => $subscription->customer, 'amount' => 250, 'currency' => 'gbp']);

    expect(upcomingAfter(23.9))->toBe(0)
        ->and(upcomingAfter(24.1))->toBe(1);

    $invoice = json_decode($this->fake->lastEvent('invoice.upcoming')->payload, true);
    expect($invoice['request'])->toBe(['id' => null, 'idempotency_key' => null])
        ->and($invoice = $invoice['data']['object'])->not->toHaveKey('id')
        ->and($invoice['billing_reason'])->toBe('upcoming')
        ->and($invoice['status'])->toBe('draft')
        ->and($invoice['total'])->toBe(1250)
        ->and($invoice['created'])->toBe($end)
        ->and($invoice['next_payment_attempt'])->toBe($end + HOUR)
        ->and([$invoice['period_start'], $invoice['period_end']])->toBe([$start, $end])
        ->and($invoice['webhooks_delivered_at'])->toBeNull()
        ->and($invoice['attempted'])->toBeFalse()
        ->and(upcomingAfter(30.9))->toBe(1)
        ->and(upcomingAfter(40))->toBe(1)
        ->and(upcomingAfter(55.1))->toBe(2)
        ->and(stripe()->invoices->all(['customer' => $subscription->customer])->data)->toHaveCount(2);
});

it('announces the renewal after a trial, and one that costs nothing', function (array $extra, float $before) {
    subscribeWithClock($extra + ['items' => [['price' => monthly(0)]]]);

    expect(upcomingAfter($before))->toBe(0)
        ->and(upcomingAfter($before + 0.2))->toBe(1);
})->with([
    'a trial of 14 days' => [['trial_period_days' => 14], 6.9],
    'a free plan' => [[], 23.9],
]);

it('announces the renewal after a trial of seven days as the trial begins, once', function () {
    subscribeWithClock(['trial_period_days' => 7]);

    expect(upcomingAfter(1))->toBe(1)
        ->and(upcomingAfter(6.9))->toBe(1);
});

it('announces that renewal also when a second passes before the test moves the clock', function () {
    subscribeWithClock(['trial_period_days' => 7]);
    time_sleep_until((float) (time() + 1));

    expect(upcomingAfter(1))->toBe(1);
});

it('ends a pause of the collection before it announces the renewal after it', function () {
    $subscription = subscribeWithClock();
    stripe()->subscriptions->update($subscription->id, ['pause_collection' => ['behavior' => 'void', 'resumes_at' => gmmktime(12, 0, 0, 3, 11, 2027)]]);
    $before = count($this->fake->events());
    upcomingAfter(27);

    expect(sentAfter($before))->toBe(['test_helpers.test_clock.advancing', 'customer.subscription.updated', 'invoice.upcoming', 'test_helpers.test_clock.ready']);
});

it('announces what a new phase bills when it begins with the period', function () {
    $subscription = subscribeWithClock();
    $schedule = stripe()->subscriptionSchedules->create(['from_subscription' => $subscription->id]);
    $phase = $schedule->phases[0];
    stripe()->subscriptionSchedules->update($schedule->id, ['phases' => [
        ['start_date' => $phase->start_date, 'end_date' => $phase->end_date, 'items' => [['price' => $phase->items[0]->price, 'quantity' => 1]]],
        ['items' => [['price' => monthly(2000), 'quantity' => 1]]],
    ]]);

    expect(upcomingAfter(30))->toBe(1)
        ->and(json_decode($this->fake->lastEvent('invoice.upcoming')->payload, true)['data']['object']['total'])->toBe(2000);
});

it('announces nothing when a new phase begins within the period', function () {
    $subscription = subscribeWithClock();
    $schedule = stripe()->subscriptionSchedules->create(['from_subscription' => $subscription->id]);
    $phase = $schedule->phases[0];
    stripe()->subscriptionSchedules->update($schedule->id, ['phases' => [
        ['start_date' => $phase->start_date, 'end_date' => $phase->end_date - 3 * DAY, 'items' => [['price' => $phase->items[0]->price, 'quantity' => 1]]],
        ['items' => [['price' => monthly(2000), 'quantity' => 1]]],
    ]]);

    expect(upcomingAfter(27))->toBe(0);
});

it('announces no renewal that does not come, or that Stripe says nothing about', function (array $extra) {
    subscribeWithClock($extra);

    expect(upcomingAfter(4))->toBe(0)
        ->and(upcomingAfter(13.9))->toBe(0);
})->with([
    'every week' => [fn () => ['items' => [['price' => weekly()]]]],
    'a trial of five days' => [fn () => ['trial_period_days' => 5]],
]);

it('announces nothing for a subscription that ends or whose invoices are sent', function (array $extra) {
    subscribeWithClock($extra);

    expect(upcomingAfter(30))->toBe(0);
})->with([
    'ends' => [['cancel_at_period_end' => true]],
    'sent' => [['collection_method' => 'send_invoice', 'days_until_due' => 3]],
]);

it('announces a renewal when the test asks for it', function () {
    $subscription = subscribe();

    $event = $this->fake->subscription($subscription->id)->willRenew();
    $sent = listenTo(fn () => $this->fake->subscription($subscription->id)->renews());

    expect($event->type)->toBe('invoice.upcoming')
        ->and(json_decode($event->payload)->data->object->amount_due)->toBe(1000)
        ->and($sent)->not->toContain('invoice.upcoming');
});

it('refuses to announce a renewal that Stripe does not announce', function (Closure $subscription, string $reason) {
    $id = $subscription()->id;

    expect(fn () => $this->fake->subscription($id)->willRenew())->toThrow(StripeFakeException::class, $reason);
})->with([
    'ends' => [fn () => subscribe(extra: ['cancel_at_period_end' => true]), 'set to end'],
    'sent' => [fn () => subscribe(extra: ['collection_method' => 'send_invoice', 'days_until_due' => 3]), 'send_invoice'],
    'never paid' => [fn () => subscribe(extra: ['payment_behavior' => 'default_incomplete']), 'first payment'],
]);
