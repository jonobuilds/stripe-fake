<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** @return array{string, string} The ID of a clock and of a customer with a card who follows it. */
function onClock(int $start, ?string $card = 'pm_card_visa'): array
{
    $clock = stripe()->testHelpers->testClocks->create(['frozen_time' => $start])->id;
    $customer = stripe()->customers->create(['test_clock' => $clock])->id;
    if ($card !== null) {
        stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => savedCard($customer, $card)]]);
    }

    return [$clock, $customer];
}

function advance(string $clock, int $time): void
{
    stripe()->testHelpers->testClocks->advance($clock, ['frozen_time' => $time]);
}

// https://docs.stripe.com/billing/testing/test-clocks Checked in Stripe test mode on 2026-12-28.
it('renews subscriptions when a test clock moves on', function () {
    $start = strtotime('2026-01-15 12:00 UTC');
    [$clock, $customer] = onClock($start);
    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]]]);

    expect(periodOf($subscription))->toBe([$start, strtotime('2026-02-15 12:00 UTC')])
        ->and($subscription->test_clock)->toBe($clock);

    advance($clock, strtotime('2026-02-15 12:30 UTC'));
    $invoice = stripe()->invoices->all(['subscription' => $subscription->id])->data[0];

    expect($invoice->billing_reason)->toBe('subscription_cycle')
        ->and($invoice->status)->toBe('draft'); // For an hour it can still change.

    advance($clock, strtotime('2026-02-15 14:00 UTC'));

    expect(stripe()->invoices->retrieve($invoice->id)->status)->toBe('paid')
        ->and(stripe()->testHelpers->testClocks->retrieve($clock)->status)->toBe('ready')
        ->and(eventTypes())->toContain('test_helpers.test_clock.advancing', 'test_helpers.test_clock.ready');
});

it('ends trials, and says so three days before', function () {
    $start = strtotime('2026-01-15 12:00 UTC');
    [$clock, $customer] = onClock($start);
    $id = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]], 'trial_period_days' => 10])->id;

    advance($clock, $start + 6 * DAY);
    expect(eventTypes())->not->toContain('customer.subscription.trial_will_end');

    advance($clock, $start + 8 * DAY);
    expect(array_count_values(eventTypes())['customer.subscription.trial_will_end'])->toBe(1)
        ->and(stripe()->subscriptions->retrieve($id)->status)->toBe('trialing');

    advance($clock, $start + 11 * DAY);
    expect(stripe()->subscriptions->retrieve($id)->status)->toBe('active');
});

it('tries a card again, and stops where the settings of an account decide', function () {
    $start = strtotime('2026-01-15 12:00 UTC');
    [$clock, $customer] = onClock($start);
    $id = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]]])->id;
    stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => savedCard($customer, BROKEN)]]);
    advance($clock, strtotime('2026-02-15 14:00 UTC'));

    expect(stripe()->subscriptions->retrieve($id)->status)->toBe('past_due')
        ->and(fn () => advance($clock, strtotime('2026-03-14 UTC')))->toThrow(StripeFakeException::class, 'stopsRetrying')
        ->and(implode(StripeFake::finish()))->toContain('stopsRetrying'); // The application may have caught it.
});

it('ends what was to end with the period', function () {
    $start = strtotime('2026-01-15 12:00 UTC');
    [$clock, $customer] = onClock($start);
    $id = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]], 'cancel_at_period_end' => true])->id;
    advance($clock, strtotime('2026-02-16 UTC'));

    expect(stripe()->subscriptions->retrieve($id)->status)->toBe('canceled')
        ->and(stripe()->invoices->all(['subscription' => $id])->data)->toHaveCount(1);
});

it('expires a subscription that was never paid', function () {
    $start = time();
    [$clock, $customer] = onClock($start, BROKEN);
    $id = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]], 'payment_behavior' => 'default_incomplete'])->id;
    advance($clock, $start + DAY);

    expect(stripe()->subscriptions->retrieve($id)->status)->toBe('incomplete_expired');
});

it('starts a schedule when its time comes', function () {
    $start = strtotime('2026-01-15 12:00 UTC');
    [$clock, $customer] = onClock($start);
    $schedule = stripe()->subscriptionSchedules->create(['customer' => $customer, 'start_date' => $start + 5 * DAY, 'phases' => [['items' => [['price' => monthly()]]]]]);

    expect($schedule->status)->toBe('not_started');

    advance($clock, $start + 6 * DAY);

    expect(stripe()->subscriptionSchedules->retrieve($schedule->id)->status)->toBe('active');
});

// Checked in Stripe test mode on 2026-12-28.
it('refuses to go back, or too far', function (int $days) {
    $start = strtotime('2026-01-15 12:00 UTC');
    [$clock, $customer] = onClock($start);
    stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]]]);

    expect(thrownBy(fn () => advance($clock, $start + $days * DAY))->getHttpStatus())->toBe(400);
})->with(['back' => [-1], 'more than two periods' => [90]]);

it('deletes a clock with its customers', function () {
    [$clock, $customer] = onClock(time());
    stripe()->testHelpers->testClocks->delete($clock);

    expect(stripe()->customers->retrieve($customer)->deleted)->toBeTrue()
        ->and(stripe()->testHelpers->testClocks->all()->data)->toBe([]);
});

// https://docs.stripe.com/api/subscriptions/object#subscription_object-status "If the first invoice is not paid within 23 hours, the subscription transitions to incomplete_expired."
it('gives the customer 23 hours for the first payment', function () {
    $start = strtotime('2026-01-15 12:00 UTC');
    [$clock, $customer] = onClock($start, BROKEN);
    $id = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]], 'payment_behavior' => 'default_incomplete'])->id;

    advance($clock, $start + 23 * HOUR - 60);
    expect(stripe()->subscriptions->retrieve($id)->status)->toBe('incomplete');

    advance($clock, $start + 23 * HOUR + 60);
    $expired = stripe()->subscriptions->retrieve($id);
    expect([$expired->status, $expired->ended_at])->toBe(['incomplete_expired', $start + 23 * HOUR])
        ->and(stripe()->invoices->retrieve($expired->latest_invoice)->status)->toBe('void');
});

// https://docs.stripe.com/billing/subscriptions/subscription-schedules
it('goes through every phase of a schedule in turn', function () {
    $start = strtotime('2026-01-15 12:00 UTC');
    [$clock, $customer] = onClock($start);
    $schedule = stripe()->subscriptionSchedules->create(['customer' => $customer, 'start_date' => 'now', 'phases' => array_map(
        fn (int $amount, string $end): array => ['items' => [['price' => monthly($amount)]], 'end_date' => strtotime("{$end} 12:00 UTC")],
        [1000, 2000, 3000],
        ['2026-02-15', '2026-04-15', '2026-05-15'],
    )])->id;
    $seen = [];
    foreach (['2026-02-20', '2026-03-20', '2026-04-20', '2026-05-20'] as $day) {
        advance($clock, strtotime($day.' UTC'));
        $now = stripe()->subscriptionSchedules->retrieve($schedule);
        $seen[] = [$now->status, stripe()->subscriptions->retrieve($now->subscription ?? $now->released_subscription)->items->data[0]->price->unit_amount];
    }

    expect($seen)->toBe([['active', 2000], ['active', 2000], ['active', 3000], ['released', 3000]]);
});

// https://docs.stripe.com/api/invoiceitems/object#invoiceitem_object-test_clock
it('names the clock of an invoice item', function () {
    [$clock, $customer] = onClock(strtotime('2026-01-15 12:00 UTC'));
    $item = fn (string $of): ?string => stripe()->invoiceItems->create(['customer' => $of, 'amount' => 500, 'currency' => 'gbp'])->test_clock;

    expect([$item($customer), $item(customer())])->toBe([$clock, null]);
});
