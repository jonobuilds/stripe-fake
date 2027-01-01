<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Time;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
use Stripe\Invoice;
use Stripe\Subscription;
use Stripe\SubscriptionSchedule;
use Stripe\Util\ApiVersion;

/*
 * Subscription schedules, which take a subscription through phases. Checked with test clocks in Stripe test mode on 2026-12-28.
 *
 * https://docs.stripe.com/billing/subscriptions/subscription-schedules
 */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

afterEach(function () {
    Time::$frozenAt = null;
    Time::$isTicking = false;
});

/** @param  list<array<string, mixed>>  $phases */
function scheduled(array $phases, array $extra = [], ?string $card = 'pm_card_visa'): SubscriptionSchedule
{
    return stripe()->subscriptionSchedules->create($extra + ['customer' => member($card), 'start_date' => 'now', 'phases' => $phases]);
}

/** A phase of one period. */
function phase(string $price, array $extra = []): array
{
    return $extra + ['items' => [['price' => $price]]] + (Version::isBefore('2025-07-30.basil') ? ['iterations' => 1] : ['duration' => ['interval' => 'month', 'interval_count' => 1]]);
}

function seen(SubscriptionSchedule $schedule): SubscriptionSchedule
{
    return stripe()->subscriptionSchedules->retrieve($schedule->id);
}

function under(SubscriptionSchedule $schedule): Subscription
{
    return stripe()->subscriptions->retrieve($schedule->subscription);
}

function oneMonthAfter(int $start): int
{
    $month = gmmktime(0, 0, 0, (int) gmdate('n', $start) + 1, 1, (int) gmdate('Y', $start));

    return $month + (min((int) gmdate('j', $start), (int) gmdate('t', $month)) - 1) * DAY + $start % DAY;
}

it('goes from one price to the next, and then lets the subscription go', function () {
    $schedule = scheduled([phase(monthly(1000)), phase(monthly(3000), ['metadata' => ['tier' => 'two']])]);
    expect([$schedule->status, $schedule->end_behavior])->toBe(['active', 'release'])
        ->and(under($schedule)->schedule)->toBe($schedule->id)
        ->and(invoiceOf(under($schedule))->status)->toBe('draft');

    $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();

    $subscription = under($schedule);
    expect(invoiceOf($subscription)->amount_paid)->toBe(3000)
        ->and($subscription->metadata->toArray())->toBe(['tier' => 'two'])
        ->and(seen($schedule)->current_phase->start_date)->toBe($schedule->phases[1]->start_date);

    $events = listenTo(fn () => $this->fake->subscriptionSchedule($schedule->id)->phaseEnds());

    $after = seen($schedule);
    expect([$after->status, $after->subscription, $after->released_subscription])->toBe(['released', null, $subscription->id])
        ->and(again($subscription)->schedule)->toBeNull()
        ->and(again($subscription)->status)->toBe('active')
        ->and(invoiceOf(again($subscription))->amount_paid)->toBe(3000)
        ->and($events)->toContain('subscription_schedule.expiring')->toContain('subscription_schedule.released');
});

it('cancels the subscription after the last phase', function () {
    $schedule = scheduled([phase(monthly())], ['end_behavior' => 'cancel']);
    $subscription = under($schedule);
    expect($subscription->cancel_at)->toBe($schedule->phases[0]->end_date);

    $events = listenTo(fn () => $this->fake->subscriptionSchedule($schedule->id)->phaseEnds());

    expect(seen($schedule)->status)->toBe('completed')
        ->and(again($subscription)->status)->toBe('canceled')
        ->and($events)->toContain('customer.subscription.deleted')->toContain('subscription_schedule.completed');
});

it('starts on a later day', function () {
    $start = time() + 5 * DAY;
    $schedule = scheduled([phase(monthly())], ['start_date' => $start]);
    expect([$schedule->status, $schedule->subscription])->toBe(['not_started', null]);

    $this->fake->subscriptionSchedule($schedule->id)->starts();

    $subscription = under(seen($schedule));
    expect($subscription->start_date)->toBe($start)
        ->and(invoiceOf($subscription)->status)->toBe('paid');
});

it('pays the first invoice of a phase, also when a second passes meanwhile', function () {
    $schedule = scheduled([phase(monthly(1000)), phase(monthly(3000))], ['start_date' => time() + 5 * DAY]);
    Time::$frozenAt = time();
    Time::$isTicking = true;

    $this->fake->subscriptionSchedule($schedule->id)->starts();
    $first = invoiceOf(under(seen($schedule)));
    $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();

    expect($first->status)->toBe('paid')->and(invoiceOf(under(seen($schedule)))->amount_paid)->toBe(3000);
});

// Compared with Stripe test mode on 2026-12-29, in tests/Contract/ScheduleStories.php.
it('gives a trial in a later phase, and bills after it', function (int $ofTrial, int $ofPhase) {
    $price = monthly(1000);
    $end = oneMonthAfter($start = time()) + $ofPhase * DAY;
    $schedule = scheduled([['end_date' => oneMonthAfter($start)] + ['items' => [['price' => $price]]], ['items' => [['price' => $price]], 'end_date' => $end, 'trial_end' => oneMonthAfter($start) + $ofTrial * DAY], phase($price)]);

    $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();

    $subscription = under($schedule);
    expect([$subscription->status, $subscription->trial_end])->toBe(['trialing', oneMonthAfter($start) + $ofTrial * DAY])
        ->and(invoiceOf($subscription)->total)->toBe(0)
        ->and(seen($schedule)->phases[1]->trial_end)->toBe($subscription->trial_end);

    $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();

    expect(under($schedule)->status)->toBe('active')
        ->and(stripe()->invoices->all(['subscription' => $schedule->subscription])->data)->not->toBeEmpty()
        ->and(array_sum(array_column(stripe()->invoices->all(['subscription' => $schedule->subscription])->data, 'total')))->toBeGreaterThan(1000);
})->with(['the whole phase' => [7, 7], 'a part of it' => [10, 40]]);

it('ends the trial within a phase with a test clock', function () {
    $clock = stripe()->testHelpers->testClocks->create(['frozen_time' => $start = time()])->id;
    $customer = stripe()->customers->create(['email' => 'lee@shop.test', 'test_clock' => $clock])->id;
    stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => savedCard($customer)]]);
    $schedule = scheduled([['items' => [['price' => monthly()]], 'end_date' => $start + 40 * DAY, 'trial_end' => $start + 10 * DAY]], ['customer' => $customer]);
    $status = function (int $days) use ($clock, $start, $schedule): string {
        stripe()->testHelpers->testClocks->advance($clock, ['frozen_time' => $start + $days * DAY + 7200]);

        return under($schedule)->status;
    };

    expect($status(9))->toBe('trialing')
        ->and($status(10))->toBe('active')
        ->and(invoiceOf(under($schedule))->amount_paid)->toBe(1000);
});

it('begins the next phase as soon as the one before it is over', function () {
    $clock = stripe()->testHelpers->testClocks->create(['frozen_time' => $start = time()])->id;
    $customer = stripe()->customers->create(['test_clock' => $clock])->id;
    stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => savedCard($customer)]]);
    $price = monthly(3000);
    $schedule = scheduled([['items' => [['price' => monthly()]], 'end_date' => $start + 10 * DAY], phase($price)], ['customer' => $customer]);
    $priceAt = function (int $time) use ($clock, $schedule): string {
        stripe()->testHelpers->testClocks->advance($clock, ['frozen_time' => $time]);

        return under($schedule)->items->data[0]->price->id;
    };

    expect($priceAt($start + 10 * DAY - 1))->not->toBe($price)
        ->and($priceAt($start + 10 * DAY + 1))->toBe($price)
        ->and(seen($schedule)->current_phase->start_date)->toBe($start + 10 * DAY);
});

it('refuses a trial outside its phase, and an end that Stripe does not take', function (Closure $create) {
    $error = thrownBy($create);

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getHttpStatus())->toBe(400)
        ->and($error->getStripeCode())->toBeNull()
        ->and($error->getError()->param ?? null)->toBeNull();
})->with([
    'a trial after its phase' => [fn () => scheduled([['items' => [['price' => monthly()]], 'end_date' => time() + 7 * DAY, 'trial_end' => time() + 9 * DAY]])],
    'a trial before its phase' => [fn () => scheduled([['items' => [['price' => $price = monthly()]], 'end_date' => time() + 7 * DAY], ['items' => [['price' => $price]], 'end_date' => time() + 14 * DAY, 'trial_end' => time() + 5 * DAY]])],
    'end_behavior none' => [fn () => scheduled([phase(monthly())], ['end_behavior' => 'none'])],
    'end_behavior renew' => [fn () => scheduled([phase(monthly())], ['end_behavior' => 'renew'])],
]);

it('goes on with another trial, a fee and another price', function () {
    $once = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 500, 'product_data' => ['name' => 'Setup']])->id;
    $schedule = scheduled([
        ['items' => [['price' => monthly(1000)]], 'end_date' => $first = time() + 7 * DAY, 'trial' => true],
        ['items' => [['price' => monthly(3000)]], 'end_date' => $second = time() + 20 * DAY, 'trial' => true, 'add_invoice_items' => [['price' => $once]]],
        ['items' => [['price' => monthly(3000)]], 'end_date' => time() + 90 * DAY],
    ]);
    $start = $schedule->phases[0]->start_date;

    $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();
    $subscription = under($schedule);

    expect([$subscription->status, $subscription->trial_start, $subscription->trial_end])->toBe(['trialing', $start, $second])
        ->and(periodOf($subscription))->toBe([$first, $second])
        ->and(stripe()->invoices->retrieve($subscription->latest_invoice)->total)->toBe(500);

    $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();

    expect(under($schedule)->status)->toBe('active')->and(stripe()->invoices->retrieve(under($schedule)->latest_invoice)->total)->toBe(3000);
});

it('bills the fee of a phase that begins within a period with the next period', function () {
    $once = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 500, 'product_data' => ['name' => 'Setup']])->id;
    $schedule = scheduled([
        ['items' => [['price' => $price = monthly(1000)]], 'end_date' => time() + 7 * DAY],
        ['items' => [['price' => $price]], 'end_date' => time() + 45 * DAY, 'add_invoice_items' => [['price' => $once]]],
    ]);

    $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();
    expect(stripe()->invoiceItems->all(['customer' => $schedule->customer, 'pending' => true])->data[0]->amount)->toBe(500);
    $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();

    expect(stripe()->invoices->retrieve(under($schedule)->latest_invoice)->total)->toBe(1500);
});

it('begins and ends a trial in the phase that runs', function () {
    $schedule = scheduled([['items' => [['price' => $price = monthly()]], 'end_date' => $end = time() + 60 * DAY]]);
    $change = fn (array $trial) => stripe()->subscriptionSchedules->update($schedule->id, ['phases' => [$trial + ['items' => [['price' => $price]], 'start_date' => $schedule->phases[0]->start_date, 'end_date' => $end]]]);

    $change(['trial' => true]);
    expect(under($schedule)->status)->toBe('trialing')->and(under($schedule)->trial_end)->toBe($end);
    $change([]);

    expect(under($schedule)->status)->toBe('active')->and(under($schedule)->trial_end)->toBeLessThan($end);
});

it('announces the first invoice of a new phase', function () {
    $customer = stripe()->customers->create(['test_clock' => stripe()->testHelpers->testClocks->create(['frozen_time' => $now = strtotime('2027-03-01 12:00 UTC')])->id, 'payment_method' => 'pm_card_visa', 'invoice_settings' => ['default_payment_method' => 'pm_card_visa']]);
    stripe()->subscriptionSchedules->create(['customer' => $customer->id, 'start_date' => 'now', 'phases' => [phase(monthly(1000)), phase(monthly(3000))]]);

    stripe()->testHelpers->testClocks->advance($customer->test_clock, ['frozen_time' => $now + 26 * DAY]);

    expect(json_decode($this->fake->lastEvent('invoice.upcoming')->payload, true)['data']['object']['total'])->toBe(3000);
});

it('starts with a trial, and adds a fee to the second phase', function () {
    $fee = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 500, 'product_data' => ['name' => 'Setup']])->id;
    $price = monthly();
    $schedule = scheduled([
        ['items' => [['price' => $price]], 'end_date' => time() + 7 * DAY, 'trial' => true],
        phase($price, ['add_invoice_items' => [['price' => $fee]]]),
    ]);
    expect(under($schedule)->status)->toBe('trialing');

    $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();

    expect(under($schedule)->status)->toBe('active')
        ->and(invoiceOf(under($schedule))->amount_paid)->toBe(1500);
});

it('prorates a phase that begins within a period', function (array $extra, bool $isProrated) {
    $schedule = scheduled([['items' => [['price' => monthly(1000)]], 'end_date' => time() + 10 * DAY], phase(monthly(4000), $extra)]);

    $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();

    expect(under($schedule)->items->data[0]->price->unit_amount)->toBe(4000)
        ->and(stripe()->invoiceItems->all(['customer' => $schedule->customer, 'pending' => true])->data)->toHaveCount($isProrated ? 2 : 0);
})->with(['by itself' => [[], true], 'not at all' => [['proration_behavior' => 'none'], false]]);

it('takes over a subscription', function () {
    $subscription = subscribe();
    $schedule = stripe()->subscriptionSchedules->create(['from_subscription' => $subscription->id]);
    [$start, $end] = periodOf($subscription);

    expect([$schedule->phases[0]->start_date, $schedule->phases[0]->end_date])->toBe([$start, $end])
        ->and(again($subscription)->schedule)->toBe($schedule->id)
        ->and(thrownBy(fn () => stripe()->subscriptionSchedules->create(['from_subscription' => $subscription->id])))->toBeInstanceOf(InvalidRequestException::class);

    $dearer = monthly(3000);
    stripe()->subscriptionSchedules->update($schedule->id, ['phases' => [
        ['items' => [['price' => $subscription->items->data[0]->price->id]], 'start_date' => $start, 'end_date' => $end],
        phase($dearer),
    ]]);
    $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();

    expect(invoiceOf(again($subscription))->amount_paid)->toBe(3000);
});

it('changes the phase that runs', function () {
    $schedule = scheduled([phase(monthly(1000))]);
    $phase = $schedule->phases[0];

    stripe()->subscriptionSchedules->update($schedule->id, ['proration_behavior' => 'none', 'phases' => [
        ['items' => [['price' => monthly(1000), 'quantity' => 4]], 'start_date' => $phase->start_date, 'end_date' => $phase->end_date],
    ]]);

    expect(under($schedule)->items->data[0]->quantity)->toBe(4);
});

it('writes a change of the subscription into the schedule', function () {
    $schedule = scheduled([phase(monthly(1000)), phase(monthly(3000))]);
    $this->fake->subscription($schedule->subscription)->daysPass(5);

    stripe()->subscriptions->update($schedule->subscription, ['items' => [['id' => under($schedule)->items->data[0]->id, 'quantity' => 2]]]);

    $phases = seen($schedule)->phases;
    expect($phases)->toHaveCount(3)
        ->and([$phases[0]->items[0]->quantity, $phases[1]->items[0]->quantity])->toBe([1, 2])
        ->and(seen($schedule)->current_phase->start_date)->toBe($phases[1]->start_date);
});

it('cancels and releases a schedule', function () {
    $canceled = scheduled([phase(monthly())]);
    $subscription = under($canceled);
    stripe()->subscriptionSchedules->cancel($canceled->id, ['invoice_now' => false, 'prorate' => false]);
    expect([seen($canceled)->status, again($subscription)->status])->toBe(['canceled', 'canceled']);

    $released = scheduled([phase(monthly())], ['end_behavior' => 'cancel']);
    $subscription = under($released);
    stripe()->subscriptionSchedules->release($released->id, ['preserve_cancel_date' => false]);
    expect([seen($released)->status, again($subscription)->status, again($subscription)->cancel_at])->toBe(['released', 'active', null])
        ->and(thrownBy(fn () => stripe()->subscriptionSchedules->cancel($released->id)))->toBeInstanceOf(InvalidRequestException::class);
});

it('is cancelled together with its subscription', function () {
    $schedule = scheduled([phase(monthly())]);

    stripe()->subscriptions->cancel($schedule->subscription);

    expect(seen($schedule)->status)->toBe('canceled');
});

it('lists schedules by their state', function () {
    $later = scheduled([phase(monthly())], ['start_date' => time() + DAY]);
    $released = scheduled([phase(monthly())]);
    stripe()->subscriptionSchedules->release($released->id);

    expect(array_column(stripe()->subscriptionSchedules->all(['scheduled' => true])->data, 'id'))->toBe([$later->id])
        ->and(array_column(stripe()->subscriptionSchedules->all(['released_at' => ['gte' => time() - 60]])->data, 'id'))->toBe([$released->id]);
});

it('names what is wrong with a schedule', function (callable $params, ?string $param) {
    $error = thrownBy(fn () => stripe()->subscriptionSchedules->create($params()));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getStripeParam())->toBe($param);
})->with([
    'no phases' => [fn () => ['customer' => customer(), 'start_date' => 'now'], null],
    'no items' => [fn () => ['customer' => customer(), 'start_date' => 'now', 'phases' => [['proration_behavior' => 'none']]], 'phases[0][items]'],
    'an unknown price' => [fn () => ['customer' => customer(), 'start_date' => 'now', 'phases' => [phase('price_unknown')]], 'phases[0][items][0][price]'],
    'an unknown subscription' => [fn () => ['from_subscription' => 'sub_unknown'], 'from_subscription'],
]);

it('sends a test to the schedule when a phase ends first', function (callable $step) {
    $schedule = scheduled([phase(monthly())]);

    expect(thrownBy(fn () => $step($this->fake->subscription($schedule->subscription))))
        ->toBeInstanceOf(StripeFakeException::class)
        ->getMessage()->toContain("subscriptionSchedule('{$schedule->id}')->phaseEnds()");
})->with([
    'renewing' => [fn ($times) => $times->renews()],
    'a renewal that fails' => [fn ($times) => $times->failsToRenew()],
]);

it('says why a schedule cannot do that', function () {
    $schedule = scheduled([phase(monthly())]);
    $later = scheduled([phase(monthly())], ['start_date' => time() + DAY]);

    expect(thrownBy(fn () => $this->fake->subscriptionSchedule($schedule->id)->starts())->getMessage())->toContain('is active')
        ->and(thrownBy(fn () => $this->fake->subscriptionSchedule($later->id)->phaseEnds())->getMessage())->toContain('Use starts() first')
        ->and(thrownBy(fn () => $this->fake->subscriptionSchedule('sub_sched_unknown')->starts())->getMessage())->toContain('no subscription schedule');
});

// Checked with a test clock that stood on 2027-01-31.
it('keeps the day of the month through a short month in a schedule', function () {
    Time::$frozenAt = (int) strtotime('2027-01-31 12:00:00 UTC');
    $schedule = scheduled([phase(monthly(1000)), phase(monthly(3000))]);

    expect(array_map(fn ($phase): string => gmdate('j M', $phase->end_date), $schedule->phases))->toBe(['28 Feb', '31 Mar']);

    $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();
    $events = listenTo(fn () => $this->fake->subscriptionSchedule($schedule->id)->phaseEnds());

    expect($events)->toContain('subscription_schedule.expiring')->toContain('subscription_schedule.released')
        ->and(seen($schedule)->status)->toBe('released');
});

/** @return array{string, SubscriptionSchedule} A second card, and a schedule whose second phase is paid with it. */
function withCardFor(array $first): array
{
    $customer = member();
    $card = savedCard($customer, 'pm_card_mastercard');

    return [$card, scheduled([$first, phase(monthly(3000), ['default_payment_method' => $card])], ['customer' => $customer])];
}

// https://docs.stripe.com/api/subscription_schedules/create#create_subscription_schedule-phases-default_payment_method
it('pays for a phase with the card of that phase', function (Closure $first) {
    [$card, $schedule] = withCardFor($first());
    expect(under($schedule)->default_payment_method)->toBeNull();

    $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();
    expect(under($schedule)->default_payment_method)->toBe($card);

    $this->fake->subscription($schedule->subscription)->daysPass(1);
    stripe()->subscriptions->update($schedule->subscription, ['items' => [['id' => under($schedule)->items->data[0]->id, 'quantity' => 2]], 'proration_behavior' => 'always_invoice']);
    expect(paymentOf(under($schedule))->payment_method)->toBe($card);
})->with(['with a period' => [fn () => phase(monthly(1000))], 'within a period' => [fn () => ['items' => [['price' => monthly(1000)]], 'end_date' => time() + 10 * DAY]]]);

it('keeps the card that every phase names', function () {
    $customer = member();
    $card = ['default_payment_method' => savedCard($customer, 'pm_card_mastercard')];
    $schedule = scheduled([phase(monthly(1000), $card), phase(monthly(3000), $card)], ['customer' => $customer]);

    $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();

    expect(under($schedule)->default_payment_method)->toBe($card['default_payment_method'])
        ->and(paymentOf(under($schedule))->payment_method)->toBe($card['default_payment_method']);
});

// https://docs.stripe.com/api/discounts/object#discount_object-subscription
it('says which subscription the coupon of a phase is for', function () {
    $coupon = stripe()->coupons->create(['percent_off' => 50])->id;
    $schedule = scheduled([phase(monthly(1000)), phase(monthly(3000), Version::isBefore('2025-03-31.basil') ? ['coupon' => $coupon] : ['discounts' => [['coupon' => $coupon]]])]);

    $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();

    expect(contentOf('customer.discount.created')->subscription)->toBe($schedule->subscription)
        ->and(invoiceOf(under($schedule))->total)->toBe(1500);
});

// https://docs.stripe.com/api/events/types#event_types-subscription_schedule.expiring "Occurs 7 days before a subscription schedule will expire."
it('announces the end of a schedule a week before', function (Closure $phase, bool $isAnnounced) {
    $schedule = scheduled([$phase()]);
    $events = listenTo(fn () => $this->fake->subscriptionSchedule($schedule->id)->phaseEnds());

    expect(in_array('subscription_schedule.expiring', $events, true))->toBe($isAnnounced)
        ->and($events)->toContain('subscription_schedule.released');
})->with([
    'after a week' => [fn () => ['items' => [['price' => weekly()]]] + (Version::isBefore('2025-07-30.basil') ? ['iterations' => 1] : ['duration' => ['interval' => 'week', 'interval_count' => 1]]), true], // A second later is no longer a week before.
    'not after a day' => [fn () => ['items' => [['price' => stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 100, 'recurring' => ['interval' => 'day'], 'product_data' => ['name' => 'Day']])->id]], 'end_date' => time() + DAY], false],
    'not within a period' => [fn () => ['items' => [['price' => monthly()]], 'end_date' => time() + 10 * DAY], false], // Checked with a test clock in Stripe test mode on 2026-12-28.
]);

// https://docs.stripe.com/api/subscription_schedules/create#create_subscription_schedule-from_subscription
it('takes over only a subscription that goes on and has no schedule', function (Closure $id, string $why) {
    $id = $id();
    $error = thrownBy(fn () => stripe()->subscriptionSchedules->create(['from_subscription' => $id]));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getMessage())->toContain($why)
        ->and(stripe()->subscriptionSchedules->all(['scheduled' => false])->data)->toHaveCount($why === 'has ended' ? 0 : 1);
})->with([
    'one with a schedule' => [fn () => scheduled([phase(monthly())])->subscription, 'already has a schedule'],
    'one that has ended' => [fn () => stripe()->subscriptions->cancel(subscribe()->id)->id, 'has ended'],
]);

// Checked in Stripe test mode on 2026-12-29.
it('counts the end that a released subscription keeps from that moment on', function () {
    Time::$frozenAt = (int) strtotime('2027-01-10 12:00:00 UTC');
    $schedule = scheduled([phase(monthly())], ['end_behavior' => 'cancel']);
    Time::$frozenAt += DAY;
    $released = stripe()->subscriptionSchedules->release($schedule->id);
    $subscription = stripe()->subscriptions->retrieve($released->released_subscription);

    expect($subscription->canceled_at)->toBe(Time::$frozenAt)
        ->and($subscription->cancel_at)->toBe($schedule->phases[0]->end_date);
});

it('shows the automatic tax of a phase that comes from a subscription', function () {
    $subscription = subscribe();
    $schedule = stripe()->subscriptionSchedules->create(['from_subscription' => $subscription->id]);

    expect($schedule->phases[0]->automatic_tax->enabled)->toBeFalse();
});

/** The next invoice, as the endpoint of the installed version tells it. */
function nextInvoice(array $params): Invoice
{
    return Version::has('Invoice', 'createPreview') ? stripe()->invoices->createPreview($params) : stripe()->invoices->upcoming($params);
}

it('previews the change that a schedule makes, and then bills just that', function (array $more, int $total) {
    $next = phase(monthly(3000), $more);
    if (isset($more['fee'])) {
        unset($next['fee']);
        $next['add_invoice_items'] = [['price' => stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => $more['fee'], 'product_data' => ['name' => 'Setup']])->id]];
    }
    $schedule = scheduled([phase(monthly(1000)), $next]);
    $events = count($this->fake->events());

    $bySchedule = nextInvoice(['schedule' => $schedule->id]);
    $bySubscription = nextInvoice(['subscription' => $schedule->subscription]);

    expect([$bySchedule->total, $bySubscription->total])->toBe([$total, $total])
        ->and($bySchedule->billing_reason)->toBe('upcoming')
        ->and($this->fake->events())->toHaveCount($events)
        ->and(under($schedule)->items->data[0]->price->unit_amount)->toBe(1000);

    $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();

    expect(invoiceOf(under($schedule))->total)->toBe($total);
})->with([
    'another price' => [[], 3000],
    'with a fee' => [['fee' => 500], 3500],
]);

it('previews the first invoice of a schedule that starts later', function () {
    $schedule = scheduled([phase(monthly(1200))], ['start_date' => time() + 5 * DAY]);

    expect(nextInvoice(['schedule' => $schedule->id])->total)->toBe(1200)
        ->and(seen($schedule)->status)->toBe('not_started');
});

it('says when a schedule has no next invoice, or is not the only thing asked for', function () {
    $schedule = scheduled([phase(monthly())], ['end_behavior' => 'cancel']);
    $refused = fn (array $params): array => [($error = thrownBy(fn () => nextInvoice($params)))::class, $error->getError()->code, $error->getError()->param];

    expect($refused(['schedule' => $schedule->id])[1])->toBe('invoice_upcoming_none')
        ->and($refused(['schedule' => 'sub_sched_unknown']))->toBe([InvalidRequestException::class, 'resource_missing', 'schedule'])
        ->and($refused(['schedule' => $schedule->id, 'subscription' => $schedule->subscription])[2])->toBe('schedule')
        ->and($refused(['schedule' => $schedule->id, 'currency' => 'gbp'])[2])->toBe('currency');
});

it('keeps a trial that an update gives to the next phase', function () {
    $schedule = scheduled([phase(monthly(1000)), phase(monthly(3000))]);
    [$first, $second] = $schedule->phases;
    $trialEnd = $second->start_date + 5 * DAY;

    stripe()->subscriptionSchedules->update($schedule->id, ['phases' => [
        ['items' => [['price' => $first->items[0]->price]], 'start_date' => $first->start_date, 'end_date' => $first->end_date],
        ['items' => [['price' => $second->items[0]->price]], 'end_date' => $second->end_date, 'trial_end' => $trialEnd],
    ]]);
    $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();

    expect(under($schedule)->status)->toBe('trialing')
        ->and(under($schedule)->trial_end)->toBe($trialEnd);
});

it('dates the events of a phase with its start', function () {
    $schedule = scheduled([phase(monthly(1000)), phase(monthly(3000))]);

    $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();

    expect(json_decode($this->fake->lastEvent('customer.subscription.updated')->payload, true)['created'])->toBeGreaterThanOrEqual($schedule->phases[1]->start_date);
});

it('gives the items of a phase their discounts, tax rates and metadata', function () {
    $coupon = stripe()->coupons->create(['percent_off' => 25, 'duration' => 'forever'])->id;
    $rate = stripe()->taxRates->create(['display_name' => 'VAT', 'percentage' => 20, 'inclusive' => false])->id;
    $price = monthly(1000);
    $schedule = scheduled([
        phase($price),
        phase($price, ['items' => [['price' => $price, 'discounts' => [['coupon' => $coupon]], 'tax_rates' => [$rate], 'metadata' => ['tier' => 'two']]]]),
        phase($price),
    ]);
    $bills = [];
    foreach ([0, 1, 2] as $phase) {
        if ($phase > 0) {
            $this->fake->subscriptionSchedule($schedule->id)->phaseEnds();
        }
        $item = under($schedule)->items->data[0];
        $bills[] = [under($schedule)->latest_invoice, count($item->discounts), count($item->tax_rates), $item->metadata->toArray()];
    }
    $totals = array_map(fn (array $bill): array => [stripe()->invoices->retrieve($bill[0])->total, ...array_slice($bill, 1)], $bills);

    expect($totals)->toBe([[1000, 0, 0, []], [900, 1, 1, ['tier' => 'two']], [1000, 0, 0, ['tier' => 'two']]]); // The metadata stays.
})->skip(fn () => Version::isBefore('2023-10-16'), 'Items take no discounts there.');

it('takes an empty value for what a new schedule leaves out', function (string $name) {
    $schedule = stripe()->subscriptionSchedules->create([
        'customer' => member(), 'start_date' => 'now', 'default_settings' => [$name => ''], 'phases' => [['items' => [['price' => monthly()]]]],
    ]);

    expect($schedule->default_settings->{$name})->toBeNull();
})->with(['on_behalf_of', 'transfer_data', 'default_payment_method']); // Checked in Stripe test mode on 2027-01-01.

/** A new schedule that differs from the usual one. */
function scheduledWith(array $extra): SubscriptionSchedule
{
    return stripe()->subscriptionSchedules->create(array_replace_recursive(['customer' => member(), 'start_date' => 'now', 'phases' => [['items' => [['price' => monthly()]]]]], $extra));
}

it('takes prices that are made for a phase', function () {
    $price = fn (int $amount): array => ['price_data' => ['currency' => 'gbp', 'unit_amount' => $amount, 'product' => stripe()->products->create(['name' => 'Gold'])->id, 'recurring' => ['interval' => 'month']]];
    $schedule = stripe()->subscriptionSchedules->create(['customer' => member(), 'start_date' => 'now', 'phases' => [
        ['items' => [$price(500)]] + (ApiVersion::CURRENT < '2025-09-30' ? ['iterations' => 1] : ['duration' => ['interval' => 'month']]),
        ['items' => [$price(900)]],
    ]]);
    $amount = fn (): ?int => stripe()->subscriptions->retrieve($schedule->subscription)->items->data[0]->price->unit_amount;
    expect($amount())->toBe(500);

    $this->fake->timePasses('32 days');
    expect($amount())->toBe(900);
}); // Checked in Stripe test mode on 2027-01-01, for the first phase.

it('refuses settings for invoices that do not fit', function (array $settings, ?string $code, ?string $param) {
    isset($settings['issuer']) && onlySince('2023-10-16');

    expect(refusal(fn () => scheduledWith(['default_settings' => ['invoice_settings' => $settings]])))->toBe([400, $code, $param === null ? null : "default_settings[invoice_settings]{$param}"])
        ->and(refusal(fn () => scheduledWith(['phases' => [['invoice_settings' => $settings]]])))->toBe([400, $code, $param === null ? null : "phases[0][invoice_settings]{$param}"]);
})->with([ // Checked in Stripe test mode on 2027-01-01.
    'days without an invoice that is sent' => [['days_until_due' => 5], null, null],
    'no account' => [['issuer' => ['type' => 'account']], null, '[issuer][account]'],
    'an unknown account' => [['issuer' => ['type' => 'account', 'account' => 'acct_unknown']], 'resource_missing', '[issuer][account]'],
]);
