<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
use Stripe\Invoice;
use Stripe\Subscription;

/*
 * Pausing the collection of invoices, and bringing back a subscription that was paused at the end of its trial. Checked
 * with test clocks in Stripe test mode on 2026-12-28.
 *
 * https://docs.stripe.com/billing/subscriptions/pause-payment
 * https://docs.stripe.com/billing/subscriptions/trials/free-trials#resume-a-paused-subscription
 */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** A subscription whose trial ended without a card. */
function pausedAfterTrial(): Subscription
{
    $subscription = subscribe(null, ['trial_period_days' => 7, 'trial_settings' => ['end_behavior' => ['missing_payment_method' => 'pause']]]);
    test()->fake->subscription($subscription->id)->trialEnds();

    return again($subscription);
}

it('makes invoices that nobody pays while the collection is paused', function (string $behaviour, string $status) {
    $subscription = subscribe();
    stripe()->subscriptions->update($subscription->id, ['pause_collection' => ['behavior' => $behaviour]]);
    $this->fake->subscription($subscription->id)->renews();

    $subscription = again($subscription);
    expect($subscription->status)->toBe('active')
        ->and($subscription->pause_collection->behavior)->toBe($behaviour)
        ->and(invoiceOf($subscription)->status)->toBe($status)
        ->and(invoiceOf($subscription)->amount_paid)->toBe(0)
        ->and($this->fake)->toHaveCapturedTimes(1);

    stripe()->subscriptions->update($subscription->id, ['pause_collection' => '']);
    $this->fake->subscription($subscription->id)->renews();

    expect(again($subscription)->pause_collection)->toBeNull()
        ->and(invoiceOf(again($subscription))->status)->toBe('paid');
})->with([['void', 'void'], ['keep_as_draft', 'draft'], ['mark_uncollectible', 'uncollectible']]);

it('collects again from the day on which the pause ends', function () {
    $subscription = subscribe();
    stripe()->subscriptions->update($subscription->id, ['pause_collection' => ['behavior' => 'void', 'resumes_at' => periodOf($subscription)[1] + 5 * DAY]]);
    $this->fake->subscription($subscription->id)->renews();
    expect(invoiceOf(again($subscription))->status)->toBe('void');

    $this->fake->subscription($subscription->id)->daysPass(6);

    expect(again($subscription)->pause_collection)->toBeNull();
});

it('names what is wrong with a pause', function (array $pause, string $param) {
    $error = thrownBy(fn () => stripe()->subscriptions->update(subscribe()->id, ['pause_collection' => $pause]));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getStripeParam())->toBe($param);
})->with([
    'no behaviour' => [['resumes_at' => time() + 40 * DAY], 'pause_collection[behavior]'],
    'an unknown behaviour' => [['behavior' => 'maybe'], 'pause_collection[behavior]'],
]);

it('goes on when the customer pays the invoice of a resumed subscription', function () {
    $subscription = pausedAfterTrial();
    expect($subscription->status)->toBe('paused');
    changeCard($subscription, 'pm_card_visa');

    $resumed = null;
    $events = listenTo(function () use ($subscription, &$resumed) {
        $resumed = stripe()->subscriptions->resume($subscription->id);
    });
    $invoice = invoiceOf($resumed);
    expect($resumed->status)->toBe('paused')
        ->and([$invoice->status, $invoice->amount_due])->toBe(['open', 1000])
        ->and($events)->toContain('invoice.finalized')->not->toContain('customer.subscription.resumed');

    $events = listenTo(fn () => stripe()->invoices->pay($invoice->id));

    expect(again($subscription)->status)->toBe('active')
        ->and($events)->toContain('customer.subscription.resumed');
});

it('keeps the billing days of a resumed subscription', function () {
    $subscription = pausedAfterTrial();
    changeCard($subscription, 'pm_card_visa');
    $anchor = Version::isBefore('2026-09-30.endive') ? 'unchanged' : ['type' => 'unchanged'];

    $resumed = stripe()->subscriptions->resume($subscription->id, ['billing_cycle_anchor' => $anchor, 'proration_behavior' => 'none']);

    expect($resumed->status)->toBe('active')
        ->and($resumed->billing_cycle_anchor)->toBe($subscription->billing_cycle_anchor);
});

it('stays paused when nobody pays for a day', function () {
    $subscription = pausedAfterTrial();
    $invoice = stripe()->subscriptions->resume($subscription->id)->latest_invoice;

    $this->fake->subscription($subscription->id)->expires();

    expect(again($subscription)->status)->toBe('paused')
        ->and(stripe()->invoices->retrieve($invoice)->status)->toBe(Invoice::STATUS_VOID);
});

it('resumes only what is paused', function () {
    $error = thrownBy(fn () => stripe()->subscriptions->resume(subscribe()->id));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getHttpStatus())->toBe(400);
});

it('changes the items of a paused subscription, which costs nothing yet', function () {
    $subscription = pausedAfterTrial();
    $change = fn (array $extra) => stripe()->subscriptions->update($subscription->id, $extra + ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 3]]]);

    $changed = $change([]);
    expect([$changed->status, $changed->items->data[0]->quantity, $changed->latest_invoice])->toBe(['paused', 3, $subscription->latest_invoice])
        ->and(thrownBy(fn () => $change(['proration_behavior' => 'none'])))->toBeInstanceOf(InvalidRequestException::class);

    changeCard($subscription, 'pm_card_visa');
    expect(invoiceOf(stripe()->subscriptions->resume($subscription->id))->total)->toBe(3000);
});
