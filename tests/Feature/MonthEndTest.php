<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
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
