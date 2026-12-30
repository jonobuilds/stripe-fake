<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\InvalidRequestException;
use Stripe\Subscription;
use Stripe\SubscriptionSchedule;

/*
 * Pausing a subscription on request, at once or with a schedule. The stories in tests/Contract/PausingStories.php compare the
 * answers with Stripe. Here time also passes without a test clock.
 *
 * https://docs.stripe.com/billing/subscriptions/pause
 */

beforeEach(function () {
    onlySince('2026-10-28.endive');
    $this->fake = StripeFake::install();
});

/** @param  array<string, mixed>|null  $resume */
function pausing(Subscription $subscription, int $at, ?array $resume = null, array $settings = []): SubscriptionSchedule
{
    return stripe()->subscriptionSchedules->create(['from_subscription' => $subscription->id, 'pause_schedules' => [
        ['pause' => ['pause_at' => ['type' => 'timestamp', 'timestamp' => $at]] + $settings] + ($resume === null ? [] : ['resume' => $resume]),
    ]]);
}

/** @return array<string, mixed> */
function afterAMonth(): array
{
    return ['resume_at' => ['type' => 'duration', 'duration' => ['interval' => 'month', 'interval_count' => 1]]];
}

/** @return array{string, string|null} */
function pauseOf(SubscriptionSchedule $schedule): array
{
    $entry = stripe()->subscriptionSchedules->retrieve($schedule->id)->pause_schedules[0];

    return [$entry->pause->status->type, $entry->resume?->status->type];
}

it('pauses at the end of the period and goes on a month later', function () {
    $subscription = subscribe();
    $schedule = pausing($subscription, $subscription->items->data[0]->current_period_end, afterAMonth());

    $this->fake->subscriptionSchedule($schedule->id)->pauses();
    $paused = again($subscription);
    expect([$paused->status, $paused->status_details->paused->subscription->type, pauseOf($schedule)])->toBe(['paused', 'pause_requested', ['succeeded', 'scheduled']])
        ->and(stripe()->invoices->all(['subscription' => $subscription->id])->data)->toHaveCount(1);

    $this->fake->subscriptionSchedule($schedule->id)->resumes();
    expect([again($subscription)->status, pauseOf($schedule)])->toBe(['active', ['succeeded', 'succeeded']])
        ->and(again($subscription)->billing_cycle_anchor)->toBe($schedule->pause_schedules[0]->resume->resume_at)
        ->and(invoiceOf(again($subscription))->amount_paid)->toBe(1000);
});

it('pauses and goes on while time passes', function () {
    $subscription = subscribe();
    $schedule = pausing($subscription, $subscription->items->data[0]->current_period_end, afterAMonth());

    $this->fake->timePasses('32 days');
    expect(again($subscription)->status)->toBe('paused');

    $this->fake->timePasses('32 days');
    expect([again($subscription)->status, pauseOf($schedule)[1]])->toBe(['active', 'succeeded']);
});

it('stays paused until the customer has another card', function () {
    $subscription = subscribe();
    $schedule = pausing($subscription, $subscription->items->data[0]->current_period_end, afterAMonth());
    $this->fake->subscriptionSchedule($schedule->id)->pauses();
    changeCard($subscription, 'pm_card_chargeCustomerFail');

    $this->fake->subscriptionSchedule($schedule->id)->resumes();
    expect([again($subscription)->status, pauseOf($schedule)[1]])->toBe(['paused', 'pending']);

    changeCard($subscription, 'pm_card_visa');
    stripe()->invoices->pay(again($subscription)->latest_invoice);
    expect(again($subscription)->status)->toBe('active');
});

it('bills what was used until the pause', function (string $through, array $amounts) {
    $meter = meter();
    $customer = member();
    $price = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 10, 'recurring' => ['interval' => 'month', 'usage_type' => 'metered', 'meter' => $meter->id], 'product_data' => ['name' => 'Calls']]);
    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price->id]]]);
    used($customer, 7);

    stripe()->subscriptions->pause($subscription->id, ['bill_for' => ['outstanding_usage_through' => ['type' => $through]]]);

    expect(array_column(stripe()->invoiceItems->all(['customer' => $customer])->data, 'amount'))->toBe($amounts);
})->with(['the usage counts' => ['now', [70]], 'the usage is lost' => ['none', []]]);

it('previews the invoice with which a paused subscription goes on', function () {
    $subscription = subscribe();
    $schedule = pausing($subscription, $subscription->items->data[0]->current_period_end, afterAMonth());
    $preview = fn () => stripe()->invoices->createPreview(['schedule' => $schedule->id]);
    $resumesAt = $schedule->pause_schedules[0]->resume->resume_at;

    expect([$preview()->total, $preview()->period_end])->toBe([1000, $resumesAt]);
    $this->fake->subscriptionSchedule($schedule->id)->pauses();
    expect([$preview()->total, $preview()->period_end])->toBe([1000, $resumesAt]);
});

it('refuses to pause or resume a subscription that has a schedule', function () {
    $subscription = subscribe();
    pausing($subscription, $subscription->items->data[0]->current_period_end);

    expect(fn () => stripe()->subscriptions->pause($subscription->id))->toThrow(InvalidRequestException::class, 'pause_schedules');
});

it('pauses only what can be paused', function (array $terms) {
    $subscription = subscribe(extra: $terms);

    expect(fn () => stripe()->subscriptions->pause($subscription->id))->toThrow(InvalidRequestException::class);
})->with([
    'a trial' => [['trial_period_days' => 7]],
    'an invoice by email' => [['collection_method' => 'send_invoice', 'days_until_due' => 7]],
    'the classic billing mode' => [['billing_mode' => ['type' => 'classic']]],
]);

it('says when no pause is next', function () {
    $subscription = subscribe();
    $schedule = pausing($subscription, $subscription->items->data[0]->current_period_end);
    $times = $this->fake->subscriptionSchedule($schedule->id);

    expect(fn () => $times->resumes())->toThrow(StripeFakeException::class);
    $times->pauses();
    expect(fn () => $times->pauses())->toThrow(StripeFakeException::class)
        ->and(fn () => $times->resumes())->toThrow(StripeFakeException::class);
});
