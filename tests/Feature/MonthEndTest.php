<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Contract\SubscriptionScenarios;
use JonoBuilds\StripeFake\Tests\Time;
use JonoBuilds\StripeFake\Tests\Version;

// Everything here was checked in Stripe test mode, with test clocks that stood on these days.

beforeEach(function () {
    $this->fake = StripeFake::install();
});

afterEach(function () {
    Time::$frozenAt = null;
});

function today(string $day): void
{
    Time::$frozenAt = (int) strtotime("{$day} 12:00:05 UTC");
}

function daysOf(array $times): array
{
    return array_map(fn (int $time): string => gmdate('j M', $time), $times);
}

// https://docs.stripe.com/api/subscriptions/create#create_subscription-billing_cycle_anchor_config
it('bills on the 31st from the next month that has one', function (string $day, string $first) {
    today($day);
    $subscription = subscribe(extra: ['billing_cycle_anchor_config' => ['day_of_month' => 31, 'hour' => 12, 'minute' => 0, 'second' => 0]]);

    expect(daysOf([$subscription->billing_cycle_anchor, periodOf($subscription)[1]]))->toBe([$first, $first])
        ->and(invoiceOf($subscription)->total)->toBe($subscription->items->data[0]->price->unit_amount);
})->with([['2027-02-28', '31 Mar'], ['2027-04-30', '31 May']])->skip(Version::isBefore('2023-10-16'));

it('never lets the first period last longer than a month', function () {
    today('2027-02-28');

    expect(thrownBy(fn () => subscribe(extra: ['billing_cycle_anchor' => strtotime('2027-03-31 12:00:00 UTC')]))->getStripeParam())->toBe('billing_cycle_anchor');
});

// https://docs.stripe.com/billing/subscriptions/billing-cycle
it('bills the days until a day at the end of a month', function (string $mode, string $day, int $dayOfMonth, string $anchor, string $end, int $total) {
    today($day);
    $price = SubscriptionScenarios::price(stripe(), ['unit_amount' => 100000]);
    $subscription = subscribe(extra: ['items' => [['price' => $price]], 'billing_mode' => ['type' => $mode], 'billing_cycle_anchor_config' => ['day_of_month' => $dayOfMonth]]);

    expect(daysOf([$subscription->billing_cycle_anchor, periodOf($subscription)[1]]))->toBe([$anchor, $end])
        ->and(invoiceOf($subscription)->total)->toBe($total);
})->with([
    ['classic', '2027-04-15', 31, '31 May', '30 Apr', 50000],
    ['classic', '2027-04-28', 31, '31 May', '31 May', 100000],
    ['classic', '2027-04-28', 30, '30 Apr', '30 Apr', 6250],
    ['classic', '2027-06-29', 30, '30 Jun', '30 Jun', 3226],
    ['classic', '2027-02-20', 29, '29 Mar', '28 Feb', 28571],
    ['classic', '2027-02-28', 29, '29 Mar', '29 Mar', 100000],
    ['classic', '2027-01-31', 31, '31 Jan', '28 Feb', 100000],
    ['flexible', '2027-04-15', 31, '31 May', '30 Apr', 50000],
    ['flexible', '2027-04-28', 31, '31 May', '30 Apr', 6667],
    ['flexible', '2027-04-28', 30, '30 Apr', '30 Apr', 6452],
    ['flexible', '2027-02-20', 29, '29 Mar', '28 Feb', 26667],
    ['flexible', '2027-04-30', 31, '31 May', '31 May', 100000],
])->skip(Version::isBefore('2025-08-27.basil'));

it('bills the days until a day at the end of a month for longer intervals', function (string $mode, array $recurring, string $day, array $config, string $anchor, string $end, int $total) {
    today($day);
    $price = SubscriptionScenarios::price(stripe(), ['unit_amount' => 100000, 'recurring' => $recurring]);
    $subscription = subscribe(extra: ['items' => [['price' => $price]], 'billing_mode' => ['type' => $mode], 'billing_cycle_anchor_config' => $config]);

    expect([gmdate('Y-m-d', $subscription->billing_cycle_anchor), gmdate('Y-m-d', periodOf($subscription)[1])])->toBe([$anchor, $end])
        ->and(invoiceOf($subscription)->total)->toBe($total);
})->with([
    ['classic', ['interval' => 'month', 'interval_count' => 3], '2027-04-15', ['day_of_month' => 31], '2027-07-31', '2027-04-30', 16484],
    ['flexible', ['interval' => 'month', 'interval_count' => 3], '2027-04-15', ['day_of_month' => 31], '2027-07-31', '2027-04-30', 16854],
    ['classic', ['interval' => 'month', 'interval_count' => 3], '2027-04-28', ['day_of_month' => 31], '2027-07-31', '2027-07-31', 100000],
    ['flexible', ['interval' => 'month', 'interval_count' => 3], '2027-04-28', ['day_of_month' => 31], '2027-07-31', '2027-04-30', 2247],
    ['classic', ['interval' => 'year'], '2027-01-15', ['day_of_month' => 29, 'month' => 2], '2028-02-29', '2027-02-28', 12055],
    ['classic', ['interval' => 'year'], '2027-01-28', ['day_of_month' => 29, 'month' => 2], '2028-02-29', '2027-02-28', 8470],
    ['flexible', ['interval' => 'year'], '2027-01-28', ['day_of_month' => 29, 'month' => 2], '2028-02-29', '2027-02-28', 8493],
    ['classic', ['interval' => 'year'], '2027-04-28', ['day_of_month' => 31], '2027-04-30', '2027-04-30', 543],
    ['flexible', ['interval' => 'year'], '2027-04-28', ['day_of_month' => 31], '2027-04-30', '2027-04-30', 548],
])->skip(Version::isBefore('2025-08-27.basil'));

it('goes on with the 31st after a shorter month', function () {
    today('2027-04-15');
    $subscription = subscribe(extra: ['billing_cycle_anchor_config' => ['day_of_month' => 31]]);
    $this->fake->subscription($subscription->id)->renews();

    expect(daysOf(periodOf(stripe()->subscriptions->retrieve($subscription->id))))->toBe(['30 Apr', '31 May']);
})->skip(Version::isBefore('2023-10-16'));
