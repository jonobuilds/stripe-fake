<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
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
it('refuses prices with different intervals with the classic billing mode only', function () {
    $items = [['price' => monthly()], ['price' => weekly()]];

    expect(thrownBy(fn () => subscribe(extra: ['items' => $items] + inMode('classic'))))->toBeInstanceOf(InvalidRequestException::class)
        ->and(fn () => subscribe(extra: ['items' => $items] + inMode('flexible')))->toThrow(UnsupportedRequest::class, 'different intervals');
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
        ->and(thrownBy(fn () => stripe()->subscriptions->migrate($subscription->id, inMode('classic'))))->toBeInstanceOf(InvalidRequestException::class);
})->skip(hasNoModes(...), 'This API version has no billing modes.');

it('migrates the schedule of a subscription with it', function () {
    $subscription = subscribe(extra: inMode('classic'));
    $schedule = stripe()->subscriptionSchedules->create(['from_subscription' => $subscription->id]);

    stripe()->subscriptions->migrate($subscription->id, inMode('flexible'));

    expect(stripe()->subscriptionSchedules->retrieve($schedule->id)->billing_mode->type)->toBe('flexible');
})->skip(hasNoModes(...), 'This API version has no billing modes.');

it('refuses what is no billing mode', function (mixed $mode, ?string $code, string $param) {
    $error = thrownBy(fn () => subscribe(extra: ['billing_mode' => $mode]));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)->and([$error->getStripeCode(), $error->getError()->param])->toBe([$code, $param]);
})->with([
    'another type' => [['type' => 'modern'], null, 'billing_mode[type]'],
])->skip(hasNoModes(...), 'This API version has no billing modes.');

// https://docs.stripe.com/billing/subscriptions/billing-mode "If you set billing_mode when using from_subscription, Stripe returns an error."
it('refuses a billing mode for the schedule of a subscription', function () {
    $subscription = subscribe(extra: inMode('classic'));

    expect(thrownBy(fn () => stripe()->subscriptionSchedules->create(['from_subscription' => $subscription->id] + inMode('flexible'))))->toBeInstanceOf(InvalidRequestException::class)
        ->and(again($subscription)->schedule)->toBeNull();
})->skip(hasNoModes(...), 'This API version has no billing modes.');
