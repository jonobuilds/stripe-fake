<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Invoice;

// https://docs.stripe.com/api/invoices/create_preview Checked in Stripe test mode on 2026-12-30.

beforeEach(function () {
    if (Version::isBefore('2024-04-10')) {
        $this->markTestSkipped('This API version has no such preview.');
    }
    $this->fake = StripeFake::install();
});

/** @param  array<string, mixed>  $params */
function previewOf(array $params): Invoice
{
    return stripe()->invoices->createPreview($params);
}

/** @return array{string, string|null} What Stripe says, and the param. */
function refusedPreview(array $params): array
{
    $error = thrownBy(fn () => previewOf($params));

    return [$error->getMessage(), $error->getError()->param];
}

it('previews what a subscription costs every time', function () {
    $subscription = subscribe(extra: ['items' => [['price' => monthly(2000)]]]);
    stripe()->invoiceItems->create(['customer' => $subscription->customer, 'amount' => 700, 'currency' => 'gbp']);
    $of = ['subscription' => $subscription->id];
    $dearer = ['subscription_details' => ['items' => [['id' => $subscription->items->data[0]->id, 'price' => monthly(5000)]]]];

    expect(previewOf($of + ['preview_mode' => 'next'])->total)->toBe(2700)
        ->and(previewOf($of + ['preview_mode' => 'recurring'])->total)->toBe(2000)
        ->and(previewOf($of + $dearer + ['preview_mode' => 'recurring'])->total)->toBe(5000)
        ->and(refusedPreview($of + ['preview_mode' => 'sometimes'])[1])->toBe('preview_mode')
        ->and(refusedPreview($of + ['preview_mode' => 'recurring', 'subscription_details' => ['cancel_now' => true]])[0])->toContain('no prorations');
});

// Checked in Stripe test mode on 2026-12-30.
it('previews what recurs with another interval', function () {
    $subscription = subscribe(extra: ['items' => [['price' => monthly(2000)]]]);
    $start = $subscription->start_date;
    $yearly = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 20000, 'recurring' => ['interval' => 'year'], 'product_data' => ['name' => 'Pro']])->id;
    $preview = previewOf(['subscription' => $subscription->id, 'preview_mode' => 'recurring', 'subscription_details' => ['items' => [['id' => $subscription->items->data[0]->id, 'price' => $yearly]]]]);
    $year = strtotime('+1 year', $preview->period_start); // In older versions it counts from now, which can be a second after the subscription began.

    expect([$preview->total, $preview->period_end, $preview->lines->data[0]->period->start])->toBe([20000, $year, $year])
        ->and($preview->period_start)->toBeGreaterThanOrEqual($start)->toBeLessThanOrEqual(time());
});

it('previews a schedule that does not exist', function () {
    $phase = ['items' => [['price' => monthly(5000), 'quantity' => 2]]];
    $schedule = fn (array $phase): array => ['customer' => customer(), 'schedule_details' => ['phases' => [$phase]]];

    $tomorrow = time() + 86400;

    expect(previewOf($schedule($phase + ['start_date' => 'now']))->total)->toBe(10000)
        ->and(previewOf($schedule($phase + ['start_date' => $tomorrow]))->period_start)->toBe($tomorrow)
        ->and(refusedPreview($schedule(['items' => [['price' => 'price_unknown']], 'start_date' => 'now']))[1])->toBe('schedule_details[phases][0][items][0][price]')
        ->and(stripe()->subscriptionSchedules->all()->data)->toBe([]);
});

it('previews other phases of a schedule, and changes nothing', function () {
    $subscription = subscribe(extra: ['items' => [['price' => monthly(2000)]]]);
    $schedule = stripe()->subscriptionSchedules->create(['from_subscription' => $subscription->id]);
    $begun = ['start_date' => $schedule->phases[0]->start_date, 'end_date' => $schedule->phases[0]->end_date];
    $with = fn (array $details): Invoice => previewOf(['schedule' => $schedule->id, 'schedule_details' => $details]);
    $phases = [$begun + ['items' => [['price' => $schedule->phases[0]->items[0]->price]]], ['items' => [['price' => monthly(5000)]]]];

    expect($with(['phases' => $phases])->total)->toBe(5000)
        ->and($with(['phases' => [$begun + ['items' => [['price' => monthly(3000)]]]], 'proration_behavior' => 'always_invoice'])->total)->toBe(1000)
        ->and(stripe()->subscriptionSchedules->retrieve($schedule->id)->phases)->toHaveCount(1)
        ->and(again($subscription)->items->data[0]->price->unit_amount)->toBe(2000);
});
