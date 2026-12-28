<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Price;

// A test cannot choose the day on which it subscribes, so this asks the price itself. Checked with test clocks in Stripe test mode on 2026-12-28.
it('ends a period on the last day of a month that is too short', function (string $start, string $interval, int $count, string $end) {
    $price = new Price('prod_1', 'gbp', '1000', ['interval' => $interval, 'interval_count' => $count], 'unspecified', null);

    expect(gmdate('Y-m-d H:i:s', $price->periodEnd((int) strtotime("{$start} UTC"))))->toBe($end);
})->with([
    ['2027-01-31 10:20:30', 'month', 1, '2027-02-28 10:20:30'],
    ['2028-01-31 10:20:30', 'month', 1, '2028-02-29 10:20:30'],
    ['2027-11-30 00:00:00', 'month', 3, '2028-02-29 00:00:00'],
    ['2027-12-15 23:59:59', 'month', 1, '2028-01-15 23:59:59'],
    ['2028-02-29 12:00:00', 'year', 1, '2029-02-28 12:00:00'],
    ['2027-03-27 12:00:00', 'week', 1, '2027-04-03 12:00:00'],
]);

it('goes back to the day on which the subscription started once a month has it again', function (string $start, string $interval, int $count, array $ends) {
    $price = new Price('prod_1', 'gbp', '1000', ['interval' => $interval, 'interval_count' => $count], 'unspecified', null);

    expect(array_map(fn (int $periods): string => gmdate('Y-m-d', $price->periodEnd((int) strtotime("{$start} UTC"), $periods)), [1, 2, 3]))->toBe($ends);
})->with([
    ['2027-01-31 10:00:00', 'month', 1, ['2027-02-28', '2027-03-31', '2027-04-30']],
    ['2027-08-31 10:00:00', 'month', 3, ['2027-11-30', '2028-02-29', '2028-05-31']],
    ['2028-02-29 10:00:00', 'year', 1, ['2029-02-28', '2030-02-28', '2031-02-28']],
    ['2027-03-27 10:00:00', 'week', 2, ['2027-04-10', '2027-04-24', '2027-05-08']],
]);
