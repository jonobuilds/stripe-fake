<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Subscription;

// Compared with Stripe test mode on 2026-12-29, in tests/Contract/EndingStories.php.

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/**
 * One that costs 1000 a month, and 10 for every unit that is used.
 *
 * @param  array<string, mixed>  $extra
 */
function withUsage(int $units, array $extra = []): Subscription
{
    $recurring = ['interval' => 'month', 'usage_type' => 'metered'];
    if (! Version::isBefore('2025-03-31.basil')) {
        $recurring['meter'] = stripe()->billing->meters->create(['display_name' => 'Texts', 'event_name' => 'texts', 'default_aggregation' => ['formula' => 'sum']])->id;
    }
    $price = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 10, 'recurring' => $recurring, 'product_data' => ['name' => 'Texts']])->id;
    $subscription = stripe()->subscriptions->create($extra + ['customer' => member(), 'items' => [['price' => monthly()], ['price' => $price]]]);
    isset($recurring['meter'])
        ? stripe()->billing->meterEvents->create(['event_name' => 'texts', 'payload' => ['stripe_customer_id' => (string) $subscription->customer, 'value' => (string) $units]])
        : stripe()->subscriptionItems->createUsageRecord($subscription->items->data[1]->id, ['quantity' => $units, 'timestamp' => time()]);

    return $subscription;
}

it('bills what was used when a subscription ends', function (array $end) {
    $subscription = withUsage(7);
    stripe()->subscriptions->update($subscription->id, $end);
    $before = count($this->fake->events());

    $this->fake->subscription($subscription->id)->ends();

    $ended = again($subscription);
    $invoice = stripe()->invoices->retrieve($ended->latest_invoice);
    $sent = sentAfter($before);
    expect($ended->status)->toBe('canceled')
        ->and($invoice->billing_reason)->toBe('subscription_cycle')
        ->and($invoice->total)->toBe(70)
        ->and($invoice->status)->toBe('paid')
        ->and(stripe()->invoices->all(['subscription' => $subscription->id])->data)->toHaveCount(2)
        ->and(array_search('customer.subscription.deleted', $sent, true))->toBeLessThan(array_search('invoice.created', $sent, true));
})->with([
    'with its period' => [['cancel_at_period_end' => true]],
    'on a day' => [fn () => ['cancel_at' => time() + 6 * DAY, 'proration_behavior' => 'none']],
]);

it('bills the prorations that waited when a subscription ends', function () {
    $subscription = subscribe();
    stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 3]]]);
    stripe()->subscriptions->update($subscription->id, ['cancel_at_period_end' => true]);

    $this->fake->subscription($subscription->id)->ends();

    expect(stripe()->invoices->retrieve(again($subscription)->latest_invoice)->total)->toBe(2000)
        ->and(stripe()->invoiceItems->all(['customer' => $subscription->customer, 'pending' => true])->data)->toBe([]);
});

it('makes no last invoice when there is nothing to bill', function () {
    $plain = subscribe(extra: ['cancel_at_period_end' => true]);
    $this->fake->subscription($plain->id)->ends();
    $trial = withUsage(7, ['trial_period_days' => 6, 'cancel_at_period_end' => true]); // What is used in a trial costs nothing.
    $this->fake->subscription($trial->id)->ends();

    expect(again($plain)->status)->toBe('canceled')
        ->and(again($plain)->latest_invoice)->toBe($plain->latest_invoice)
        ->and(again($trial)->status)->toBe('canceled')
        ->and(again($trial)->latest_invoice)->toBe($trial->latest_invoice);
});

it('leaves the last invoice open when its card is declined, and the subscription canceled', function () {
    $subscription = withUsage(70, ['cancel_at_period_end' => true]);
    changeCard($subscription, BROKEN);

    $this->fake->subscription($subscription->id)->ends();

    $ended = again($subscription);
    expect($ended->status)->toBe('canceled')
        ->and(stripe()->invoices->retrieve($ended->latest_invoice)->status)->toBe('open');
});

it('makes the last invoice as a draft, and collects it an hour later with a test clock', function () {
    $start = time();
    $clock = stripe()->testHelpers->testClocks->create(['frozen_time' => $start])->id;
    $customer = stripe()->customers->create(['email' => 'kim@shop.test', 'test_clock' => $clock])->id;
    stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => savedCard($customer)]]);
    $subscription = withUsage(7, ['customer' => $customer, 'cancel_at_period_end' => true]);
    $end = periodOf($subscription)[1];
    $status = function (int $time) use ($clock, $subscription): string {
        stripe()->testHelpers->testClocks->advance($clock, ['frozen_time' => $time]);

        return stripe()->invoices->retrieve(again($subscription)->latest_invoice)->status;
    };

    expect($status($end + 60))->toBe('draft')
        ->and(again($subscription)->status)->toBe('canceled')
        ->and($status($end + HOUR + 60))->toBe('paid');
});

it('collects nothing for the last invoice of a paused subscription', function (string $behavior, string $status, bool $hasClock) {
    $start = time();
    $clock = $hasClock ? stripe()->testHelpers->testClocks->create(['frozen_time' => $start])->id : null;
    $customer = stripe()->customers->create(['email' => 'kim@shop.test'] + ($clock === null ? [] : ['test_clock' => $clock]))->id;
    stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => savedCard($customer)]]);
    $subscription = withUsage(70, ['customer' => $customer, 'cancel_at_period_end' => true]);
    stripe()->subscriptions->update($subscription->id, ['pause_collection' => ['behavior' => $behavior]]);

    $clock === null
        ? $this->fake->subscription($subscription->id)->ends()
        : stripe()->testHelpers->testClocks->advance($clock, ['frozen_time' => periodOf($subscription)[1] + 2 * HOUR]);

    $invoice = stripe()->invoices->retrieve(again($subscription)->latest_invoice);
    expect(again($subscription)->status)->toBe('canceled')
        ->and($invoice->total)->toBe(700)
        ->and($invoice->status)->toBe($status)
        ->and($invoice->amount_paid)->toBe(0);
})->with([['void', 'void'], ['keep_as_draft', 'draft'], ['mark_uncollectible', 'uncollectible']])->with(['at once' => false, 'with a test clock' => true]);

it('bills what waits when a trial ends without a card', function () {
    $customer = stripe()->customers->create()->id;
    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]], 'trial_period_days' => 5, 'trial_settings' => ['end_behavior' => ['missing_payment_method' => 'cancel']]]);
    stripe()->invoiceItems->create(['customer' => $customer, 'amount' => 250, 'currency' => 'gbp']);

    $this->fake->subscription($subscription->id)->trialEnds();
    $last = stripe()->invoices->all(['customer' => $customer])->data[0];

    expect([$last->billing_reason, $last->total, $last->status])->toBe(['manual', 250, 'open'])
        ->and(again($subscription)->status)->toBe('canceled')
        ->and(again($subscription)->latest_invoice)->toBe($subscription->latest_invoice);
});

it('uses up a coupon with the last invoice', function () {
    $coupon = stripe()->coupons->create(['percent_off' => 50, 'duration' => 'once'])->id;
    $subscription = withUsage(70);
    stripe()->subscriptions->update($subscription->id, (Version::isBefore('2023-10-16') ? ['coupon' => $coupon] : ['discounts' => [['coupon' => $coupon]]]) + ['cancel_at_period_end' => true]);

    $this->fake->subscription($subscription->id)->ends();

    expect(stripe()->invoices->retrieve(again($subscription)->latest_invoice)->total)->toBe(350)
        ->and(sentAfter(0))->toContain('customer.discount.deleted');
});
