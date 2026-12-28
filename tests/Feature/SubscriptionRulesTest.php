<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\InvalidRequestException;
use Stripe\Subscription;
use Stripe\Webhook;

/*
 * Periods, amounts, changes, mistakes and lists.
 *
 * Stripe's documentation leaves much of this open. The answers come from Stripe test mode, checked on 2026-12-28.
 */

const WAIT = ['payment_behavior' => 'default_incomplete'];

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** @param  array<string, mixed>  $extra */
function plan(array $extra = []): string
{
    return stripe()->prices->create($extra + ['currency' => 'gbp', 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Plan']] + (isset($extra['unit_amount_decimal']) ? [] : ['unit_amount' => 1000]))->id;
}

/** @return array{int, int} */
function periodOf(Subscription $subscription): array
{
    $from = onStripePhp12() ? $subscription : $subscription->items->data[0];

    return [$from->current_period_start, $from->current_period_end];
}

it('counts the first period in the interval of the price', function (array $recurring, string $length) {
    $subscription = subscribe(extra: ['items' => [['price' => plan(['recurring' => $recurring])]]]);
    [$start, $end] = periodOf($subscription);

    // The last days of a month are the subject of another test.
    $expected = (new DateTimeImmutable("@{$start}"))->modify($length);
    expect($start)->toBe($subscription->start_date)
        ->and($recurring['interval'] === 'day' || $recurring['interval'] === 'week' || (int) gmdate('j', $start) < 29 ? $end : $expected->getTimestamp())->toBe($expected->getTimestamp());
})->with([
    'ten days' => [['interval' => 'day', 'interval_count' => 10], '+10 days'],
    'two weeks' => [['interval' => 'week', 'interval_count' => 2], '+14 days'],
    'quarter' => [['interval' => 'month', 'interval_count' => 3], '+3 months'],
    'year' => [['interval' => 'year'], '+1 year'],
]);

it('adds up several prices, and rounds each line', function (array $prices, int $total, array $lines) {
    $items = array_map(fn (array $item) => ['price' => plan([is_int($item[0]) ? 'unit_amount' : 'unit_amount_decimal' => $item[0]]), 'quantity' => $item[1]], $prices);

    $subscription = subscribe(extra: ['items' => $items]);
    $invoice = invoiceOf($subscription);

    expect($invoice->total)->toBe($total)
        ->and(array_map(fn ($line) => $line->amount, $invoice->lines->data))->toEqualCanonicalizing($lines)
        ->and($this->fake)->toHaveCaptured($total, 'gbp');
})->with([
    'quantity' => [[[1000, 3]], 3000, [3000]],
    'two prices' => [[[1000, 2], [500, 1]], 2500, [2000, 500]],
    'half a penny rounds up' => [[['10.5', 3], ['60.4', 1]], 92, [32, 60]],
    'one costs nothing' => [[[1000, 1], [0, 1]], 1000, [1000, 0]],
]);

it('starts at once when there is nothing to pay', function (array $item) {
    $subscription = subscribe(null, ['items' => [['price' => plan(['unit_amount' => $item['amount']]), 'quantity' => $item['quantity']]]]);

    expect($subscription->status)->toBe('active')
        ->and([invoiceOf($subscription)->status, invoiceOf($subscription)->total])->toBe(['paid', 0])
        ->and($this->fake->timesCaptured())->toBe(0);
})->with(['free price' => [['amount' => 0, 'quantity' => 1]], 'quantity of none' => [['amount' => 1000, 'quantity' => 0]]]);

it('starts without a trial when the trial has no length', function (array $trial) {
    $subscription = subscribe(extra: $trial);

    expect([$subscription->status, $subscription->trial_end])->toBe(['active', null]);
})->with(['no days' => [['trial_period_days' => 0]], 'ends now' => [['trial_end' => 'now']]]);

it('ends a subscription that was set to end with its period', function (array $extra) {
    $id = subscribe(extra: $extra + ['cancel_at_period_end' => true])->id;
    $end = stripe()->subscriptions->retrieve($id)->cancel_at;
    $before = count($this->fake->events());

    $signed = $this->fake->subscription($id)->ends()->signedWith('whsec_test');

    $ended = stripe()->subscriptions->retrieve($id);
    expect([$ended->status, $ended->ended_at, $ended->cancel_at, $ended->cancel_at_period_end])->toBe(['canceled', $end, $end, true])
        ->and(sentAfter($before))->toBe(['customer.subscription.deleted'])
        ->and(Webhook::constructEvent($signed->payload, $signed->signature, 'whsec_test')->data->object->status)->toBe('canceled');
})->with(['paid period' => [[]], 'trial' => [['trial_period_days' => 14]]]);

it('announces the end of a trial', function () {
    $id = subscribe(extra: ['trial_period_days' => 14])->id;

    $event = $this->fake->subscription($id)->trialWillEnd();

    expect($event->type)->toBe('customer.subscription.trial_will_end')
        ->and(json_decode($event->payload, true)['data']['object']['status'])->toBe('trialing')
        ->and(stripe()->subscriptions->retrieve($id)->status)->toBe('trialing');
});

it('says why time cannot do that to a subscription', function (Closure $call, string $reason) {
    expect(thrownBy(fn () => $call($this->fake)))->toBeInstanceOf(StripeFakeException::class)
        ->and(thrownBy(fn () => $call($this->fake))->getMessage())->toContain($reason);
})->with([
    'renewal' => [fn (StripeFake $fake) => $fake->subscription(subscribe()->id)->ends(), 'does not support renewals yet'],
    'unpaid' => [fn (StripeFake $fake) => $fake->subscription(subscribe(null, WAIT + ['cancel_at_period_end' => true])->id)->ends(), 'still open'],
    'no trial' => [fn (StripeFake $fake) => $fake->subscription(subscribe()->id)->trialWillEnd(), 'not in a trial'],
    'unknown' => [fn (StripeFake $fake) => $fake->subscription('sub_nope')->ends(), 'There is no subscription'],
    'ended' => [fn (StripeFake $fake) => $fake->subscription(stripe()->subscriptions->cancel(subscribe()->id)->id)->ends(), 'has ended already'],
]);

it('changes the details of a subscription', function () {
    $id = subscribe(extra: ['metadata' => ['a' => 'b'], 'description' => 'Plan'])->id;
    $before = count($this->fake->events());

    $changed = stripe()->subscriptions->update($id, ['metadata' => ['c' => 'd'], 'description' => '', 'payment_settings' => ['save_default_payment_method' => 'on_subscription'], 'trial_settings' => ['end_behavior' => ['missing_payment_method' => 'cancel']]]);

    expect($changed->metadata->toArray())->toBe(['a' => 'b', 'c' => 'd'])
        ->and([$changed->description, $changed->payment_settings->save_default_payment_method, $changed->trial_settings->end_behavior->missing_payment_method])->toBe([null, 'on_subscription', 'cancel'])
        ->and(sentAfter($before))->toBe(['customer.subscription.updated']);
});

it('renews the time of the cancellation as Stripe does', function (array $change, bool $renews) {
    $subscription = subscribe();
    $asked = stripe()->subscriptions->update($subscription->id, ['cancel_at_period_end' => true])->canceled_at;
    sleep(1);

    $changed = stripe()->subscriptions->update($subscription->id, $change);

    expect($changed->canceled_at > $asked)->toBe($renews)
        ->and(stripe()->subscriptions->cancel($subscription->id)->canceled_at)->toBe($changed->canceled_at);
})->with([
    'asked again' => [['cancel_at_period_end' => true], true],
    'another change' => fn () => [['metadata' => ['a' => 'b']], onStripePhp12()],
    'no change' => fn () => [[], onStripePhp12()],
]);

it('changes nothing when part of a change is refused', function () {
    $subscription = subscribe();

    expect(thrownBy(fn () => stripe()->subscriptions->update($subscription->id, ['description' => 'New', 'cancel_at_period_end' => true, 'cancellation_details' => ['feedback' => 'x']])))->toBeInstanceOf(InvalidRequestException::class)
        ->and(stripe()->subscriptions->retrieve($subscription->id)->toArray())->toBe($subscription->toArray());
});

it('keeps the reasons for leaving while the subscription is set to end', function () {
    $id = subscribe()->id;
    expect(thrownBy(fn () => stripe()->subscriptions->update($id, ['cancellation_details' => '']))->getStripeCode())->toBe('parameter_invalid_empty');
    $change = fn (array $params) => stripe()->subscriptions->update($id, $params)->cancellation_details->toArray();
    // Newer versions have one more field.
    $rest = onStripePhp12() ? [] : ['feedback_option' => null];

    expect(thrownBy(fn () => $change(['cancellation_details' => ['comment' => 'x']])))->toBeInstanceOf(InvalidRequestException::class)
        ->and($change(['cancel_at_period_end' => true, 'cancellation_details' => ['comment' => 'x', 'feedback' => 'unused']]))->toBe(['comment' => 'x', 'feedback' => 'unused', 'reason' => 'cancellation_requested'] + $rest)
        ->and($change(['cancellation_details' => ['feedback' => '']]))->toBe(['comment' => 'x', 'feedback' => null, 'reason' => 'cancellation_requested'] + $rest)
        ->and($change(['cancel_at_period_end' => false]))->toBe(['comment' => null, 'feedback' => null, 'reason' => null] + $rest);
});

it('keeps the metadata of the subscription on the first invoice', function () {
    $subscription = subscribe(extra: ['metadata' => ['plan' => 'gold']]);

    expect(invoiceOf($subscription)->lines->data[0]->metadata->toArray())->toBe(['plan' => 'gold']);
});

it('refuses what Stripe refuses', function (Closure $extra, ?string $code, ?string $param, int $status = 400) {
    $params = $extra() + ['customer' => member(), 'items' => [['price' => monthly()]]];
    $error = thrownBy(fn () => stripe()->subscriptions->create($params));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()->param])->toBe([$status, $code, $param])
        ->and(stripe()->subscriptions->all(['status' => 'all'])->data)->toBe([])
        ->and($this->fake->timesCaptured())->toBe(0);
})->with([
    'unknown customer' => [fn () => ['customer' => 'cus_nope'], 'resource_missing', 'customer', 404],
    'unknown price' => [fn () => ['items' => [['price' => monthly()], ['price' => 'price_nope']]], 'resource_missing', 'items[1][price]'],
    'price for one payment' => [fn () => ['items' => [['price' => stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 1, 'product_data' => ['name' => 'Mug']])->id]]], null, 'items[0][price]'],
    'archived price' => [function () {
        // The first price of a product is its default, which cannot be archived.
        $price = stripe()->prices->create(['product' => stripe()->prices->retrieve(monthly())->product, 'currency' => 'gbp', 'unit_amount' => 1, 'recurring' => ['interval' => 'month']])->id;
        stripe()->prices->update($price, ['active' => false]);

        return ['items' => [['price' => $price]]];
    }, null, 'items[0][price]'],
    'archived product' => [function () {
        stripe()->products->update(stripe()->prices->retrieve($price = monthly())->product, ['active' => false]);

        return ['items' => [['price' => $price]]];
    }, null, null],
    'another currency' => [fn () => ['currency' => 'usd'], null, 'items[0][price]'],
    'price twice' => [fn () => ['items' => [['price' => $price = monthly()], ['price' => $price]]], null, 'plan'],
    'long trial' => [fn () => ['trial_period_days' => 731], null, 'trial_period_days'],
    'trial in the past' => [fn () => ['trial_end' => time() - 60], null, 'trial_end'],
    'trial twice' => [fn () => ['trial_end' => time() + 86400, 'trial_period_days' => 1], null, null],
    'wrong behaviour' => [fn () => ['payment_behavior' => 'pending_if_incomplete'], null, 'payment_behavior'],
    'long description' => [fn () => ['description' => str_repeat('x', 501)], null, 'description'],
    'wrong setting' => [fn () => ['payment_settings' => ['save_default_payment_method' => 'x']], null, 'payment_settings[save_default_payment_method]'],
    'unknown parameter' => [fn () => ['colour' => 'red'], 'parameter_unknown', 'colour'],
]);

it('keeps the currency of a customer while they have a subscription', function () {
    $customer = member();
    $first = subscribe(extra: ['customer' => $customer]);
    $dollars = fn () => subscribe(extra: ['customer' => $customer, 'items' => [['price' => monthly(currency: 'usd')]]]);

    expect(stripe()->customers->retrieve($customer)->currency)->toBe('gbp')
        ->and(thrownBy($dollars))->toBeInstanceOf(InvalidRequestException::class);
    stripe()->subscriptions->cancel($first->id);
    expect($dollars()->currency)->toBe('usd');
});

it('lists subscriptions by status, customer and price', function () {
    $customer = member();
    $active = subscribe(extra: ['customer' => $customer]);
    $trial = subscribe(extra: ['customer' => $customer, 'trial_period_days' => 14]);
    $canceled = stripe()->subscriptions->cancel(subscribe(extra: ['customer' => $customer])->id);
    $expired = stripe()->subscriptions->cancel(subscribe(extra: ['customer' => $customer] + WAIT)->id);
    $other = subscribe();
    $ids = fn (array $params) => array_map(fn (Subscription $subscription) => $subscription->id, stripe()->subscriptions->all($params)->data);

    expect($ids([]))->toBe([$other->id, $trial->id, $active->id])
        ->and($ids(['customer' => $customer]))->toBe([$trial->id, $active->id])
        ->and($ids(['customer' => $customer, 'status' => 'all']))->toBe([$expired->id, $canceled->id, $trial->id, $active->id])
        ->and($ids(['customer' => $customer, 'status' => 'ended']))->toBe([$expired->id, $canceled->id])
        ->and($ids(['status' => 'trialing']))->toBe([$trial->id])
        ->and($ids(['price' => $active->items->data[0]->price->id]))->toBe([$active->id])
        ->and($ids(['limit' => 1, 'starting_after' => $other->id]))->toBe([$trial->id]);
});

it('lists invoices by status, customer and subscription', function () {
    $paid = subscribe();
    $open = subscribe(null, WAIT);
    $ids = fn (array $params) => array_map(fn ($invoice) => $invoice->id, stripe()->invoices->all($params)->data);

    expect($ids([]))->toBe([$open->latest_invoice, $paid->latest_invoice])
        ->and($ids(['status' => 'open']))->toBe([$open->latest_invoice])
        ->and($ids(['customer' => $paid->customer]))->toBe([$paid->latest_invoice])
        ->and($ids(['subscription' => $open->id]))->toBe([$open->latest_invoice]);
});

it('refuses lists and objects that it does not know', function (Closure $call, int $status, ?string $code, ?string $param) {
    $error = thrownBy($call);

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()->param])->toBe([$status, $code, $param]);
})->with([
    'subscription' => [fn () => stripe()->subscriptions->retrieve('sub_nope'), 404, 'resource_missing', 'id'],
    'invoice' => [fn () => stripe()->invoices->retrieve('in_nope'), 404, 'resource_missing', 'invoice'],
    'status of a subscription' => [fn () => stripe()->subscriptions->all(['status' => 'paid']), 400, null, 'status'],
    'status of an invoice' => [fn () => stripe()->invoices->all(['status' => 'active']), 400, null, 'status'],
    'price' => [fn () => stripe()->subscriptions->all(['price' => 'price_nope']), 400, 'resource_missing', 'price'],
]);

it('keeps the subscriptions of connected accounts apart', function () {
    $on = ['stripe_account' => 'acct_1'];
    $customer = stripe()->customers->create([], $on)->id;
    $card = stripe()->paymentMethods->attach('pm_card_visa', ['customer' => $customer], $on)->id;
    $price = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 1000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Plan']], $on)->id;

    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'default_payment_method' => $card], $on);

    expect($subscription->status)->toBe('active')
        ->and(stripe()->invoices->retrieve($subscription->latest_invoice, [], $on)->status)->toBe('paid')
        ->and($this->fake->lastEvent('customer.subscription.created')->account)->toBe('acct_1')
        ->and(stripe()->subscriptions->all()->data)->toBe([])
        ->and(thrownBy(fn () => stripe()->subscriptions->retrieve($subscription->id)))->toBeInstanceOf(InvalidRequestException::class)
        ->and(thrownBy(fn () => stripe()->invoices->retrieve($subscription->latest_invoice)))->toBeInstanceOf(InvalidRequestException::class);
});

it('names what it does not support instead of guessing', function (Closure $call, string $named) {
    $error = thrownBy($call);

    expect($error)->toBeInstanceOf(UnsupportedRequest::class)->and($error->getMessage())->toContain($named);
    StripeFake::finish();
})->with([
    'coupon' => [fn () => subscribe(extra: onStripePhp12() ? ['coupon' => 'x'] : ['discounts' => [['coupon' => 'x']]]), onStripePhp12() ? 'coupon' : 'discounts'],
    'change of plan' => [fn () => stripe()->subscriptions->update(subscribe()->id, ['items' => [['price' => monthly()]]]), 'items'],
    'prorated cancellation' => [fn () => stripe()->subscriptions->cancel(subscribe()->id, ['prorate' => true]), 'prorate'],
    'other ways to pay' => [fn () => subscribe(extra: ['payment_settings' => ['payment_method_types' => ['card', 'link']]]), 'payment_method_types'],
    'one-off invoice' => [fn () => stripe()->invoices->create(['customer' => customer()]), '/v1/invoices'],
    'plan of a subscription' => [fn () => stripe()->subscriptions->retrieve(subscribe()->id, ['expand' => ['items.data.plan']]), 'items.data.plan'],
    'paying an invoice' => [fn () => stripe()->invoices->pay(subscribe(null, WAIT)->latest_invoice), '/pay'],
]);
