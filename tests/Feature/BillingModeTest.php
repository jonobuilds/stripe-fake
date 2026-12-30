<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Contract\PlanStories;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
use Stripe\InvoiceItem;
use Stripe\Subscription;

// The billing mode belongs to a subscription, whatever the API version. Only a request that names none gets that of the version.
// The stories compare both modes with Stripe on several API versions. See tests/Contract/ModeStories.php.

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** @return array<string, mixed> */
function inMode(string $type): array
{
    return ['billing_mode' => ['type' => $type]];
}

/** Whether a request can name a billing mode. */
function hasNoModes(): bool
{
    return Version::isBefore('2025-06-30.basil');
}

/** @return list<int> What waits for the next invoice, the newest first. */
function waitingAmounts(Subscription $subscription): array
{
    return array_column(stripe()->invoiceItems->all(['customer' => $subscription->customer, 'pending' => true])->data, 'amount');
}

function changeOf(Subscription $subscription, array $item, array $extra = []): Subscription
{
    return stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id] + $item]] + $extra);
}

it('makes a subscription with the billing mode that is asked for', function (string $type, Closure $make) {
    expect($make($type)->billing_mode->type)->toBe($type);
})->with(['classic', 'flexible'])->with([
    'a subscription' => fn (string $type) => subscribe(extra: inMode($type)),
    'a schedule' => fn (string $type) => stripe()->subscriptionSchedules->create(['customer' => customer(), 'start_date' => 'now', 'phases' => [['items' => [['price' => monthly()]], 'end_date' => time() + 31 * DAY]]] + inMode($type)),
    'what a schedule starts' => fn (string $type) => stripe()->subscriptions->retrieve(stripe()->subscriptionSchedules->create(['customer' => customer(), 'start_date' => 'now', 'phases' => [['items' => [['price' => monthly()]], 'end_date' => time() + 31 * DAY]]] + inMode($type))->subscription),
    'a schedule of a subscription' => fn (string $type) => stripe()->subscriptionSchedules->create(['from_subscription' => subscribe(extra: inMode($type))->id]),
    'a quote' => fn (string $type) => stripe()->quotes->create(['customer' => customer(), 'line_items' => [['price' => monthly()]], 'subscription_data' => inMode($type)])->subscription_data,
    'what a quote starts' => function (string $type) {
        $quote = stripe()->quotes->create(['customer' => member(), 'line_items' => [['price' => monthly()]], 'subscription_data' => inMode($type)]);
        stripe()->quotes->finalizeQuote($quote->id);

        return stripe()->subscriptions->retrieve(stripe()->quotes->accept($quote->id)->subscription);
    },
    'what a quote starts later' => function (string $type) {
        $quote = stripe()->quotes->create(['customer' => member(), 'line_items' => [['price' => monthly()]], 'subscription_data' => ['effective_date' => time() + 5 * DAY] + inMode($type)]);
        stripe()->quotes->finalizeQuote($quote->id);

        return stripe()->subscriptionSchedules->retrieve(stripe()->quotes->accept($quote->id)->subscription_schedule);
    },
    'what Checkout starts' => function (string $type) {
        $session = stripe()->checkout->sessions->create(['mode' => 'subscription', 'success_url' => 'https://shop.test', 'line_items' => [['price' => monthly(), 'quantity' => 1]], 'subscription_data' => inMode($type)]);
        test()->fake->checkout($session->id)->completes();

        return stripe()->subscriptions->retrieve(stripe()->checkout->sessions->retrieve($session->id)->subscription);
    },
])->skip(hasNoModes(...), 'This API version has no billing modes.');

it('gives a subscription the billing mode of the API version when a request names none', function () {
    expect(subscribe()->billing_mode->type)->toBe(Version::isBefore('2025-09-30.clover') ? 'classic' : 'flexible');
})->skip(hasNoModes(...), 'This API version has no billing modes.');

// https://docs.stripe.com/billing/subscriptions/billing-mode/compare#reset-the-billing-cycle-anchor
it('bills a change from a free plan as the billing mode says', function (string $type, int $invoiced, int $waiting) {
    $subscription = subscribe(extra: ['items' => [['price' => monthly(0)]]] + inMode($type));

    $changed = changeOf($subscription, ['price' => monthly(2000)]);

    expect([invoiceOf($changed)->total, count(waitingAmounts($changed))])->toBe([$invoiced, $waiting]);
})->with([['classic', 2000, 0], ['flexible', 0, 1]])->skip(hasNoModes(...), 'This API version has no billing modes.');

// https://docs.stripe.com/billing/subscriptions/billing-mode/compare#mixed-intervals-on-the-same-subscription
it('mixes intervals with the flexible billing mode only', function () {
    $items = [['price' => monthly()], ['price' => stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 10000, 'recurring' => ['interval' => 'year'], 'product_data' => ['name' => 'Plan']])->id]];

    $refused = thrownBy(fn () => subscribe(extra: ['items' => $items] + inMode('classic')));
    $subscription = subscribe(extra: ['items' => $items] + inMode('flexible'));
    $first = invoiceOf($subscription)->total;
    test()->fake->subscription($subscription->id)->renews();
    $second = invoiceOf(stripe()->subscriptions->retrieve($subscription->id))->total;

    expect($refused)->toBeInstanceOf(InvalidRequestException::class)
        ->and([$first, $second])->toBe([11000, 1000]);
})->skip(hasNoModes(...), 'This API version has no billing modes.');

// https://docs.stripe.com/api/subscriptions/migrate
it('migrates a subscription to the flexible billing mode, and not back', function () {
    $subscription = subscribe(extra: inMode('classic'));
    changeOf($subscription, ['quantity' => 3]);
    $events = count($this->fake->events());

    $migrated = stripe()->subscriptions->migrate($subscription->id, inMode('flexible'));

    expect($migrated->billing_mode->type)->toBe('flexible')
        ->and($migrated->billing_mode->updated_at)->toBeInt()
        ->and(sentAfter($events))->toBe(['customer.subscription.updated'])
        ->and(thrownBy(fn () => stripe()->subscriptions->migrate($subscription->id, inMode('classic'))))->toBeInstanceOf(InvalidRequestException::class)
        ->and(stripe()->subscriptions->migrate($subscription->id, inMode('flexible'))->billing_mode->updated_at)->toBe($migrated->billing_mode->updated_at)
        ->and(sentAfter($events))->toHaveCount(1);
})->skip(hasNoModes(...), 'This API version has no billing modes.');

it('migrates the schedule of a subscription with it', function () {
    $subscription = subscribe(extra: inMode('classic'));
    $schedule = stripe()->subscriptionSchedules->create(['from_subscription' => $subscription->id]);

    stripe()->subscriptions->migrate($subscription->id, inMode('flexible'));

    expect(stripe()->subscriptionSchedules->retrieve($schedule->id)->billing_mode->type)->toBe('flexible');
})->skip(hasNoModes(...), 'This API version has no billing modes.');

// Checked in Stripe test mode with 2025-06-30.basil, 2025-10-29.clover and 2026-12-16.endive on 2026-12-29.
it('refuses what is no billing mode', function (mixed $mode, ?string $code, string $param) {
    $error = thrownBy(fn () => subscribe(extra: ['billing_mode' => $mode]));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)->and([$error->getStripeCode(), $error->getError()->param])->toBe([$code, $param]);
})->with([
    'a word' => ['classic', null, 'billing_mode'],
    'nothing' => ['', 'parameter_invalid_empty', 'billing_mode'],
    'an empty type' => [['type' => ''], 'parameter_invalid_empty', 'billing_mode[type]'],
    'another type' => [['type' => 'modern'], null, 'billing_mode[type]'],
    'another name' => [['foo' => 'bar'], 'parameter_unknown', 'billing_mode[foo]'],
    'no type' => [['flexible' => ['proration_discounts' => 'included']], 'parameter_missing', 'billing_mode[type]'],
    'settings of the other type' => [['type' => 'classic', 'flexible' => ['proration_discounts' => 'included']], null, 'billing_mode[flexible]'],
    'another setting' => [['type' => 'flexible', 'flexible' => ['proration_discounts' => 'hidden']], null, 'billing_mode[flexible][proration_discounts]'],
])->skip(hasNoModes(...), 'This API version has no billing modes.');

// https://docs.stripe.com/billing/subscriptions/billing-mode "If you set billing_mode when using from_subscription, Stripe returns an error."
it('refuses a billing mode for the schedule of a subscription', function () {
    $subscription = subscribe(extra: inMode('classic'));

    expect(thrownBy(fn () => stripe()->subscriptionSchedules->create(['from_subscription' => $subscription->id] + inMode('flexible'))))->toBeInstanceOf(InvalidRequestException::class)
        ->and(again($subscription)->schedule)->toBeNull();
})->skip(hasNoModes(...), 'This API version has no billing modes.');

it('migrates a subscription that has ended, and none that is not there', function () {
    $subscription = subscribe(extra: inMode('classic'));
    stripe()->subscriptions->cancel($subscription->id);

    $error = thrownBy(fn () => stripe()->subscriptions->migrate('sub_doesNotExist', inMode('flexible')));

    expect(stripe()->subscriptions->migrate($subscription->id, inMode('flexible'))->billing_mode->type)->toBe('flexible')
        ->and([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()->param])->toBe([404, 'resource_missing', 'subscription']);
})->skip(hasNoModes(...), 'This API version has no billing modes.');

it('previews a new subscription with a billing mode, but not one that exists', function () {
    $subscription = subscribe(extra: inMode('classic'));

    $new = PlanStories::preview(stripe(), ['customer' => customer()], ['items' => [['price' => monthly()]]] + inMode('classic'));

    expect($new->total)->toBe(1000)
        ->and(thrownBy(fn () => PlanStories::preview(stripe(), ['subscription' => $subscription->id], inMode('classic'))))->toBeInstanceOf(InvalidRequestException::class);
})->skip(hasNoModes(...), 'This API version has no billing modes.');

it('takes no quantity of a subscription itself with the flexible billing mode', function () {
    $subscription = subscribe(extra: inMode('flexible'));

    expect($subscription->quantity)->toBe(1)
        ->and(thrownBy(fn () => stripe()->subscriptions->update($subscription->id, ['quantity' => 2])))->toBeInstanceOf(InvalidRequestException::class)
        ->and(again($subscription)->quantity)->toBe(1);
})->skip(hasNoModes(...), 'This API version has no billing modes.');

// https://docs.stripe.com/billing/subscriptions/billing-mode/compare#bill-for-unbilled-usage-when-removing-usage-based-items
it('bills the usage of a price that is taken away with the flexible billing mode only', function (string $type, array $extra, array $waiting) {
    $meter = stripe()->billing->meters->create(['display_name' => 'Calls', 'event_name' => 'calls', 'default_aggregation' => ['formula' => 'sum']])->id;
    $metered = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 9, 'recurring' => ['interval' => 'month', 'usage_type' => 'metered', 'meter' => $meter], 'product_data' => ['name' => 'Calls']])->id;
    $subscription = subscribe(extra: ['items' => [['price' => monthly()], ['price' => $metered]]] + inMode($type));
    stripe()->billing->meterEvents->create(['event_name' => 'calls', 'payload' => ['stripe_customer_id' => $subscription->customer, 'value' => '10']]);

    stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[1]->id, 'deleted' => true]]] + $extra);

    expect(waitingAmounts($subscription))->toBe($waiting);
})->with([
    'classic' => ['classic', [], []],
    'flexible' => ['flexible', [], [90]],
    'flexible without prorations' => ['flexible', ['proration_behavior' => 'none'], []],
])->skip(hasNoModes(...), 'This API version has no billing modes.');

// Checked in Stripe test mode on 2026-12-29.
it('bills usage that is taken away by the tiers and packages of its price', function (array $price, int $unused, int $used) {
    $meter = stripe()->billing->meters->create(['display_name' => 'Calls', 'event_name' => 'calls', 'default_aggregation' => ['formula' => 'sum']])->id;
    $metered = fn (): string => stripe()->prices->create($price + ['currency' => 'gbp', 'recurring' => ['interval' => 'month', 'usage_type' => 'metered', 'meter' => $meter], 'product_data' => ['name' => 'Calls']])->id;
    $subscription = subscribe(extra: ['items' => [['price' => monthly()], ['price' => $metered()], ['price' => $metered()]]] + inMode('flexible'));
    [, $first, $second] = array_column($subscription->items->data, 'id');

    stripe()->subscriptionItems->delete($first);
    stripe()->billing->meterEvents->create(['event_name' => 'calls', 'payload' => ['stripe_customer_id' => $subscription->customer, 'value' => '13']]);
    stripe()->subscriptionItems->delete($second);

    expect(array_map(fn (InvoiceItem $item): array => [$item->amount, $item->quantity], stripe()->invoiceItems->all(['customer' => $subscription->customer, 'pending' => true])->data))->toBe([[$used, 13], [$unused, 0]]);
})->with([
    'graduated' => [['billing_scheme' => 'tiered', 'tiers_mode' => 'graduated', 'tiers' => [['up_to' => 5, 'unit_amount' => 500, 'flat_amount' => 1000], ['up_to' => 'inf', 'unit_amount' => 400, 'flat_amount' => 2000]]], 1000, 8700],
    'volume' => [['billing_scheme' => 'tiered', 'tiers_mode' => 'volume', 'tiers' => [['up_to' => 5, 'unit_amount' => 500], ['up_to' => 'inf', 'unit_amount' => 400, 'flat_amount' => 2000]]], 0, 7200],
    'packages' => [['unit_amount' => 700, 'transform_quantity' => ['divide_by' => 10, 'round' => 'up']], 0, 1400],
])->skip(hasNoModes(...), 'This API version has no billing modes.');

// https://docs.stripe.com/billing/subscriptions/billing-mode/compare
it('shows when the first trial began with the classic billing mode, and the last one with the flexible one', function (string $type, bool $isFirst) {
    $subscription = subscribe(extra: ['trial_period_days' => 5] + inMode($type));
    $this->fake->subscription($subscription->id)->trialEnds();
    $this->fake->subscription($subscription->id)->daysPass(5);

    $changed = stripe()->subscriptions->update($subscription->id, ['trial_end' => $subscription->trial_end + 10 * DAY]);

    expect($changed->status)->toBe('trialing')->and($changed->trial_start === $subscription->trial_start)->toBe($isFirst);
})->with([['classic', true], ['flexible', false]])->skip(hasNoModes(...), 'This API version has no billing modes.');

// https://docs.stripe.com/billing/subscriptions/billing-mode "itemized" Checked in Stripe test mode on 2026-12-30.
it('itemizes the discounts of prorations', function () {
    $coupon = stripe()->coupons->create(['percent_off' => 25, 'duration' => 'forever'])->id;
    $subscription = subscribe(extra: ['items' => [['price' => monthly(1000)]], 'discounts' => [['coupon' => $coupon]], 'billing_mode' => ['type' => 'flexible', 'flexible' => ['proration_discounts' => 'itemized']]]);
    $changed = stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'price' => monthly(3000)]], 'proration_behavior' => 'always_invoice']);
    $invoice = invoiceOf($changed);

    expect($changed->billing_mode->flexible->proration_discounts)->toBe('itemized')
        ->and(array_column($invoice->lines->data, 'amount'))->toBe([-1000, 3000])
        ->and(array_map(fn ($line): int => $line->discount_amounts[0]->amount, $invoice->lines->data))->toBe([-250, 750])
        ->and([$invoice->subtotal, $invoice->total])->toBe([2000, 1500]);
})->skip(fn () => Version::isBefore('2025-09-30.clover'), 'This API version has no such setting.');
