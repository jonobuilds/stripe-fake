<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;

/*
 * When a subscription is billed, when it ends, and invoices that the customer pays themselves. Checked with test clocks in
 * Stripe test mode on 2026-12-28.
 *
 * https://docs.stripe.com/billing/subscriptions/billing-cycle
 * https://docs.stripe.com/billing/subscriptions/backdating
 * https://docs.stripe.com/billing/subscriptions/cancel#cancel-at-specific-date
 * https://docs.stripe.com/billing/collection-method
 */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** A plan of 7.00 a week, so that a day is 1.00. */
function atSeven(array $extra, ?string $card = 'pm_card_visa'): array
{
    return $extra + ['customer' => member($card), 'items' => [['price' => weekly(700)]]];
}

it('bills the days before the chosen billing date', function (array $extra, int $paid) {
    $anchor = time() + 3 * DAY;
    $subscription = stripe()->subscriptions->create(atSeven(['billing_cycle_anchor' => $anchor] + $extra));

    expect($subscription->billing_cycle_anchor)->toBe($anchor)
        ->and(periodOf($subscription)[1])->toBe($anchor)
        ->and($paid === 0 ? 0 : invoiceOf($subscription)->amount_paid)->toBe($paid);

    $this->fake->subscription($subscription->id)->renews();

    expect(invoiceOf(again($subscription))->amount_paid)->toBe(700)
        ->and(periodOf(again($subscription)))->toBe([$anchor, $anchor + 7 * DAY]);
})->with([
    'in part' => [[], 300],
    'for nothing' => [['proration_behavior' => 'none'], 0],
]);

it('counts a coupon for one invoice once when the first bill is for some days', function () {
    $coupon = stripe()->coupons->create(['percent_off' => 50, 'duration' => 'once'])->id;
    $subscription = stripe()->subscriptions->create(atSeven(['billing_cycle_anchor' => time() + 3 * DAY] + (Version::isBefore('2025-03-31.basil') ? ['coupon' => $coupon] : ['discounts' => [['coupon' => $coupon]]])));

    $this->fake->subscription($subscription->id)->renews();

    expect(invoiceOf($subscription)->amount_paid)->toBe(150)
        ->and(invoiceOf(again($subscription))->amount_paid)->toBe(700);
});

it('puts a fee after the days before the chosen billing date', function () {
    $fee = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 500, 'product_data' => ['name' => 'Setup']])->id;
    $subscription = stripe()->subscriptions->create(atSeven(['billing_cycle_anchor' => time() + 3 * DAY, 'add_invoice_items' => [['price' => $fee]]]));

    expect(array_column(invoiceOf($subscription)->lines->data, 'amount'))->toBe([300, 500]);
});

it('keeps a fee for the first bill when nothing is billed before it', function () {
    $fee = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 500, 'product_data' => ['name' => 'Setup']])->id;
    $subscription = stripe()->subscriptions->create(atSeven(['billing_cycle_anchor' => time() + 5 * DAY, 'proration_behavior' => 'none', 'add_invoice_items' => [['price' => $fee]]]));
    expect(stripe()->invoiceItems->all(['customer' => $subscription->customer, 'pending' => true])->data[0]->amount)->toBe(500);

    $this->fake->subscription($subscription->id)->renews();

    expect(invoiceOf(again($subscription))->total)->toBe(1200);
});

it('bills on a day of the month', function () {
    $subscription = subscribe('pm_card_visa', ['billing_cycle_anchor_config' => ['day_of_month' => 1]]);

    expect(gmdate('j', $subscription->billing_cycle_anchor))->toBe('1')
        ->and($subscription->billing_cycle_anchor_config->day_of_month)->toBe(1);
})->skip(Version::isBefore('2023-10-16'), 'Not in this API version.');

it('bills the days since a start in the past', function () {
    $start = time() - 3 * DAY;
    $subscription = stripe()->subscriptions->create(atSeven(['backdate_start_date' => $start]));

    expect($subscription->start_date)->toBe($start)
        // The older API version bills the first days by themselves, and then a whole period from now.
        ->and(invoiceOf($subscription)->amount_paid)->toBe(Version::isBefore('2025-09-30.clover') ? 1000 : 700)
        ->and(periodOf($subscription)[0])->toBe(Version::isBefore('2025-09-30.clover') ? $subscription->created : $start);
});

it('refuses a billing date that does not fit', function (array $extra, ?string $param) {
    $error = thrownBy(fn () => stripe()->subscriptions->create(atSeven($extra)));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getStripeParam())->toBe($param);
})->with([
    'in the past' => [['billing_cycle_anchor' => time() - DAY], 'billing_cycle_anchor'],
    'after the first period' => [['billing_cycle_anchor' => time() + 9 * DAY], 'billing_cycle_anchor'],
    'a start in the future' => [['backdate_start_date' => time() + DAY], 'backdate_start_date'],
    'an end in the past' => [['cancel_at' => time() - DAY], null],
]);

// Checked in Stripe test mode on 2026-12-30.
it('bills a part of a period between a trial and a billing date', function () {
    $day = time() + 5 * DAY;
    $subscription = stripe()->subscriptions->create(atSeven(['billing_cycle_anchor' => $day, 'trial_period_days' => 3]));
    $trialEnd = $subscription->start_date + 3 * DAY; // Not from time(), because a second can pass in between.
    expect([$subscription->status, $subscription->billing_cycle_anchor, periodOf($subscription)[1]])->toBe(['trialing', $day, $trialEnd]);

    $this->fake->subscription($subscription->id)->trialEnds();

    expect(periodOf(again($subscription)))->toBe([$trialEnd, $day])
        ->and(thrownBy(fn () => stripe()->subscriptions->create(atSeven(['billing_cycle_anchor' => $day, 'trial_period_days' => 6])))->getStripeParam())->toBe('trial_end');
});

it('ends on the chosen day', function () {
    $subscription = stripe()->subscriptions->create(atSeven([]));
    $end = periodOf($subscription)[1] + 3 * DAY;
    $changed = stripe()->subscriptions->update($subscription->id, ['cancel_at' => $end, 'proration_behavior' => 'none']);
    expect([$changed->cancel_at, $changed->cancel_at_period_end, $changed->cancellation_details->reason])->toBe([$end, false, 'cancellation_requested']);

    $this->fake->subscription($subscription->id)->renews();
    $events = listenTo(fn () => $this->fake->subscription($subscription->id)->ends());

    $ended = again($subscription);
    expect($events)->toContain('customer.subscription.deleted')
        ->and([$ended->status, $ended->ended_at])->toBe(['canceled', $end]);
});

it('goes on when the day on which it ends is taken back', function () {
    $subscription = stripe()->subscriptions->create(atSeven(['cancel_at' => time() + 30 * DAY]));

    $changed = stripe()->subscriptions->update($subscription->id, ['cancel_at' => '']);

    expect([$changed->cancel_at, $changed->canceled_at])->toBe([null, null]);
});

it('sends invoices that the customer pays themselves', function () {
    $subscription = stripe()->subscriptions->create(atSeven(['collection_method' => 'send_invoice', 'days_until_due' => 14], null));
    $invoice = invoiceOf($subscription);
    expect([$subscription->status, $subscription->days_until_due])->toBe(['active', 14])
        ->and([$invoice->status, $invoice->collection_method])->toBe(['draft', 'send_invoice']);

    $sent = null;
    $events = listenTo(function () use ($invoice, &$sent) {
        $sent = stripe()->invoices->sendInvoice($invoice->id);
    });
    expect($sent->status)->toBe('open')->and($events)->toContain('invoice.sent');

    stripe()->invoices->pay($invoice->id, ['paid_out_of_band' => true]);
    $this->fake->subscription($subscription->id)->renews();

    expect(invoiceOf(again($subscription))->id)->not->toBe($invoice->id)
        ->and(invoiceOf(again($subscription))->amount_due)->toBe(700)
        ->and(again($subscription)->status)->toBe('active');
});

it('is past due when a sent invoice is not paid in time', function () {
    $subscription = stripe()->subscriptions->create(atSeven(['collection_method' => 'send_invoice', 'days_until_due' => 3], null));

    $this->fake->subscription($subscription->id)->daysPass(4);
    expect(again($subscription)->status)->toBe('past_due');

    stripe()->invoices->pay($subscription->latest_invoice, ['paid_out_of_band' => true]);
    expect(again($subscription)->status)->toBe('active');
});

it('takes days_until_due only for invoices that are sent', function (array $extra) {
    $error = thrownBy(fn () => stripe()->subscriptions->create(atSeven($extra)));

    expect($error)->toBeInstanceOf(InvalidRequestException::class);
})->with([
    'sent without days' => [['collection_method' => 'send_invoice']],
    'days without sending' => [['days_until_due' => 5]],
]);
