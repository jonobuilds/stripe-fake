<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Time;
use JonoBuilds\StripeFake\Tests\Version;

/* Nothing here was compared with Stripe as a whole. Each step is the one of a test clock or of a helper, which were. */

beforeEach(function () {
    Time::$frozenAt = strtotime('2026-01-15 12:00 UTC');
    $this->fake = StripeFake::install();
});

afterEach(function () {
    Time::$frozenAt = null;
    Time::$skipped = 0.0;
});

/** When the first event of a type was sent. */
function sentAt(string $type): string
{
    foreach (test()->fake->events() as $event) {
        if ($event->type === $type) {
            return gmdate('Y-m-d H:i', $event->decoded()->created);
        }
    }

    return 'never';
}

/** @return array<string, int> */
function counted(): array
{
    return array_count_values(eventTypes());
}

function statusOf(string $subscription): string
{
    return stripe()->subscriptions->retrieve($subscription)->status;
}

it('changes nothing until a test asks for it', function () {
    $id = subscribe()->id;
    Time::$frozenAt += 90 * DAY;

    expect(stripe()->invoices->all(['subscription' => $id])->data)->toHaveCount(1)
        ->and(statusOf($id))->toBe('active');
});

it('renews every subscription that is due, each on its day', function () {
    $monthly = subscribe()->id;
    $this->fake->timePasses('10 days');
    $later = subscribe();
    $this->fake->timePasses('2 months');

    expect($later->created)->toBe(strtotime('2026-01-25 12:00 UTC'))
        ->and(stripe()->invoices->all(['subscription' => $monthly])->data)->toHaveCount(3)
        ->and(stripe()->invoices->all(['subscription' => $later->id])->data)->toHaveCount(3)
        ->and($this->fake)->toHaveCaptured(5000, 'gbp') // The last invoice is a draft for another hour.
        ->and(counted()['invoice.upcoming'])->toBeGreaterThanOrEqual(4)
        ->and(sentAt('invoice.upcoming'))->toBe('2026-02-08 12:00')
        ->and(periodOf(stripe()->subscriptions->retrieve($monthly)))->toBe([strtotime('2026-03-15 12:00 UTC'), strtotime('2026-04-15 12:00 UTC')])
        ->and(stripe()->customers->create()->created)->toBe(strtotime('2026-03-25 12:00 UTC'));
});

// https://docs.stripe.com/billing/subscriptions/webhooks The number of days is a setting of the account.
it('announces a renewal as many days before it as the account says', function () {
    $this->fake->announcesRenewals(daysBefore: 3);
    subscribe();
    $this->fake->timePasses('1 month');

    expect(sentAt('invoice.upcoming'))->toBe('2026-02-12 12:00')
        ->and(fn () => $this->fake->announcesRenewals(0))->toThrow(StripeFakeException::class, 'at least a day')
        ->and(fn () => $this->fake->announcesRenewals(7))->toThrow(StripeFakeException::class, 'before the test creates a subscription');
});

it('leaves the invoice of a renewal a draft for an hour', function () {
    $id = subscribe()->id;
    $this->fake->timePasses('1 month');
    $invoice = stripe()->invoices->all(['subscription' => $id])->data[0];
    $this->fake->timePasses('1 hour');

    expect($invoice->status)->toBe('draft')->and(stripe()->invoices->retrieve($invoice->id)->status)->toBe('paid');
});

it('announces the end of a trial, and ends it', function () {
    $id = subscribe(extra: ['trial_period_days' => 14])->id;
    $this->fake->timePasses('12 days');

    expect(statusOf($id))->toBe('trialing')->and(sentAt('customer.subscription.trial_will_end'))->toBe('2026-01-26 12:00');

    $this->fake->timePasses('3 days');

    expect(statusOf($id))->toBe('active')->and($this->fake)->toHaveCaptured(1000, 'gbp');
});

it('tries a failed renewal again, and then does what the account says', function (?string $setting, string $status) {
    $subscription = subscribe();
    stripe()->customers->update($subscription->customer, ['invoice_settings' => ['default_payment_method' => savedCard($subscription->customer, BROKEN)]]);
    if ($setting !== null) {
        $this->fake->afterLastRetry($setting);
    }
    $this->fake->timePasses('32 days');
    expect(statusOf($subscription->id))->toBe('past_due');

    $this->fake->timePasses('15 days');

    expect(statusOf($subscription->id))->toBe($status)->and(counted()['invoice.payment_failed'])->toBe(9);
})->with([[null, 'canceled'], ['unpaid', 'unpaid'], ['past_due', 'past_due']]);

it('retries as often as the account says', function (Closure $says, array $days) {
    $subscription = subscribe();
    stripe()->customers->update($subscription->customer, ['invoice_settings' => ['default_payment_method' => savedCard($subscription->customer, BROKEN)]]);
    $says($this->fake);
    $this->fake->timePasses('60 days');
    $failed = array_map(fn ($event): int => $event->created, array_reverse(stripe()->events->all(['type' => 'invoice.payment_failed', 'limit' => 100])->data));

    expect(statusOf($subscription->id))->toBe('canceled')->and(array_map(fn (int $time): float => ($time - $failed[0]) / DAY, $failed))->toEqual([0, ...$days]);
})->with([
    'four times in a week' => [fn (StripeFake $fake) => $fake->retriesPayments(4, withinDays: 7), [1.75, 3.5, 5.25, 7]],
    'on days of its own' => [fn (StripeFake $fake) => $fake->retriesPaymentsAfter(3, 5, 7), [3, 8, 15]],
]);

it('refuses a retry schedule that Stripe does not have', function (Closure $says) {
    expect(fn () => $says($this->fake))->toThrow(StripeFakeException::class, 'retr');
    StripeFake::finish();
})->with([
    'too often' => [fn (StripeFake $fake) => $fake->retriesPayments(9, withinDays: 14)],
    'too many of its own' => [fn (StripeFake $fake) => $fake->retriesPaymentsAfter(1, 1, 1, 1)],
    'none' => [fn (StripeFake $fake) => $fake->retriesPaymentsAfter()],
]);

// Checked with a test clock on 2026-12-30.
it('retries the invoices of several periods, each on its own days', function () {
    $customer = member();
    $id = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => weekly()]]])->id;
    stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => savedCard($customer, BROKEN)]]);
    $this->fake->timePasses('22 days');
    $attempts = fn (): array => array_map(fn ($invoice): int => $invoice->attempt_count, stripe()->invoices->all(['subscription' => $id])->data);
    expect(statusOf($id))->toBe('canceled')->and($attempts())->toBe([1, 4, 9, 1]);
});

it('charges a new card at the next retry, also at the last one', function (int $days) {
    $subscription = subscribe();
    $good = savedCard($subscription->customer);
    stripe()->customers->update($subscription->customer, ['invoice_settings' => ['default_payment_method' => savedCard($subscription->customer, BROKEN)]]);
    $this->fake->timePasses("{$days} days");
    stripe()->customers->update($subscription->customer, ['invoice_settings' => ['default_payment_method' => $good]]);
    $this->fake->timePasses('3 days');

    expect(statusOf($subscription->id))->toBe('active')->and($this->fake)->toHaveCapturedTimes(2);
})->with(['the first' => 32, 'the last' => 43]);

it('lets a test clock know what comes after the last retry', function () {
    $this->fake->afterLastRetry('unpaid');
    $start = Time::$frozenAt;
    $clock = stripe()->testHelpers->testClocks->create(['frozen_time' => $start])->id;
    $customer = stripe()->customers->create(['test_clock' => $clock])->id;
    stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => savedCard($customer)]]);
    $id = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]]])->id;
    stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => savedCard($customer, BROKEN)]]);

    // The time of the fake does not move them.
    $this->fake->timePasses('45 days');
    expect(statusOf($id))->toBe('active')->and($this->fake)->toHaveCapturedTimes(1);

    stripe()->testHelpers->testClocks->advance($clock, ['frozen_time' => $start + 47 * DAY]);
    expect(statusOf($id))->toBe('unpaid');
});

it('ends what was to end, and expires what was never paid', function () {
    $ending = subscribe(extra: ['cancel_at_period_end' => true])->id;
    $open = subscribe(extra: ['payment_behavior' => 'default_incomplete'])->id;
    $this->fake->timePasses('1 day');
    expect(statusOf($open))->toBe('incomplete_expired')->and(statusOf($ending))->toBe('active');

    $this->fake->timePasses('1 month');
    expect(statusOf($ending))->toBe('canceled')->and($this->fake)->toHaveCapturedOnce();
});

it('ends a pause, and notices an invoice that was not paid in time', function () {
    $paused = subscribe(extra: [])->id;
    stripe()->subscriptions->update($paused, ['pause_collection' => ['behavior' => 'void', 'resumes_at' => Time::$frozenAt + 5 * DAY]]);
    $sent = subscribe(extra: ['collection_method' => 'send_invoice', 'days_until_due' => 7])->id;
    $this->fake->timePasses('6 days');
    expect(stripe()->subscriptions->retrieve($paused)->pause_collection)->toBeNull()->and(statusOf($sent))->toBe('active');

    $this->fake->timePasses('2 days');
    expect(statusOf($sent))->toBe('past_due');
});

it('starts a schedule and moves it through its phases', function () {
    $schedule = stripe()->subscriptionSchedules->create(['customer' => member(), 'start_date' => Time::$frozenAt + 5 * DAY, 'end_behavior' => 'cancel', 'phases' => [
        ['items' => [['price' => monthly(1000)]], 'end_date' => strtotime('2026-02-20 12:00 UTC')],
        ['items' => [['price' => monthly(3000)]], 'end_date' => strtotime('2026-03-20 12:00 UTC')],
    ]])->id;
    $this->fake->timePasses('3 months');

    expect(stripe()->subscriptionSchedules->retrieve($schedule)->status)->toBe('completed')->and($this->fake)->toHaveCaptured(4000, 'gbp');
});

it('goes on from where a test has moved a subscription', function () {
    $id = subscribe()->id;
    $this->fake->subscription($id)->renews();
    $this->fake->timePasses('27 days');
    expect($this->fake)->toHaveCapturedTimes(2);

    $this->fake->timePasses('2 days');
    expect($this->fake)->toHaveCapturedTimes(3);
});

it('lets a page, a hold, a quote and a token expire', function () {
    $session = stripe()->checkout->sessions->create(['mode' => 'payment', 'success_url' => 'https://shop.test', 'line_items' => [['price' => stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 500, 'product_data' => ['name' => 'Mug']])->id, 'quantity' => 1]]])->id;
    $hold = authorised();
    $quote = stripe()->quotes->create(['customer' => customer(), 'line_items' => [['price' => monthly(), 'quantity' => 1]]])->id;

    $this->fake->timePasses('23 hours');
    expect(stripe()->checkout->sessions->retrieve($session)->status)->toBe('open');
    $this->fake->timePasses('1 hour');
    expect(stripe()->checkout->sessions->retrieve($session)->status)->toBe('expired')->and(stripe()->paymentIntents->retrieve($hold)->status)->toBe('requires_capture');
    $this->fake->timePasses('6 days');
    expect(stripe()->paymentIntents->retrieve($hold)->status)->toBe('canceled')->and(sentAt('charge.expired'))->toBe('2026-01-22 12:00');
    $this->fake->timePasses('1 month');
    expect(stripe()->quotes->retrieve($quote)->status)->toBe('canceled');
});

it('has the bank answer debits, payouts and disputes', function () {
    $debit = fn (string $account): string => stripe()->paymentIntents->create(['amount' => 5000, 'currency' => 'usd', 'confirm' => true, 'payment_method' => $account] + methodTypes('us_bank_account'))->id;
    $pays = $debit('pm_usBankAccount_success');
    $fails = $debit('pm_usBankAccount_insufficientFunds');
    $card = paid();
    $dispute = $this->fake->disputePayment($card)->id;
    $this->fake->timePasses('4 days');
    expect(stripe()->paymentIntents->retrieve($pays)->status)->toBe('processing');

    $this->fake->timePasses('1 day');
    expect(stripe()->paymentIntents->retrieve($pays)->status)->toBe('succeeded')
        ->and(stripe()->paymentIntents->retrieve($fails)->last_payment_error->code)->toBe('insufficient_funds');

    $this->fake->timePasses('9 days');
    expect(array_sum(array_column(stripe()->balance->retrieve()->pending, 'amount')))->toBe(0)->and(eventTypes())->toContain('balance.available');
    $payout = stripe()->payouts->create(['amount' => 1000, 'currency' => 'usd'])->id;

    $this->fake->timePasses('1 month');
    expect(stripe()->payouts->retrieve($payout)->status)->toBe('paid')->and(stripe()->disputes->retrieve($dispute)->status)->toBe('lost');
});

it('collects an invoice that advances by itself', function (string $card, string $status, int $attempts) {
    $customer = member($card);
    $invoice = stripe()->invoices->create(['customer' => $customer, 'auto_advance' => true])->id;
    stripe()->invoiceItems->create(['customer' => $customer, 'invoice' => $invoice, 'amount' => 700, 'currency' => 'gbp']);
    $this->fake->timePasses('30 minutes');
    expect(stripe()->invoices->retrieve($invoice)->status)->toBe('draft');

    $this->fake->timePasses('1 month');

    expect(stripe()->invoices->retrieve($invoice)->status)->toBe($status)->and(stripe()->invoices->retrieve($invoice)->attempt_count)->toBe($attempts)
        ->and(stripe()->invoices->retrieve($invoice)->next_payment_attempt)->toBeNull();
})->with(['a good card' => ['pm_card_visa', 'paid', 1], 'a bad one' => [BROKEN, 'open', 9]]);

it('leaves an invoice alone that does not advance', function () {
    $customer = member();
    $invoice = stripe()->invoices->create(['customer' => $customer, 'auto_advance' => false])->id;
    $this->fake->timePasses('1 month');

    expect(stripe()->invoices->retrieve($invoice)->status)->toBe('draft');
});

it('signs webhooks with the real time, so that an application takes them', function () {
    subscribe();
    $this->fake->timePasses('31 days');

    expect($this->fake->lastEvent('invoice.upcoming')->signedWith('whsec_test')->signature)->toStartWith('t='.Time::$frozenAt.',');
});

it('runs faster than the real time', function () {
    $id = subscribe()->id;
    $this->fake->timeRuns(DAY);
    Time::$skipped += 20;
    expect($this->fake)->toHaveCapturedOnce();

    Time::$skipped += 12;
    expect($this->fake)->toHaveCapturedTimes(2)->and(counted()['invoice.upcoming'])->toBe(1);

    $this->fake->timePasses('1 month'); // It can also jump.
    expect($this->fake)->toHaveCapturedTimes(3);

    $this->fake->timeStops();
    Time::$skipped += 100;
    expect(stripe()->invoices->all(['subscription' => $id])->data)->toHaveCount(3);
});

it('stops when something cannot happen, and says so once', function () {
    $this->fake->chargesTax(20);
    stripe()->customers->update($customer = member(), ['address' => ['country' => 'GB']]);
    $price = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 1000, 'tax_behavior' => 'exclusive', 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Plan']])->id;
    stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'automatic_tax' => ['enabled' => true]]);
    stripe()->invoiceItems->create(['customer' => $customer, 'amount' => 700, 'currency' => 'gbp']);
    $this->fake->timeRuns(DAY);
    Time::$skipped += 32;

    expect(fn () => stripe()->customers->all())->toThrow(StripeFakeException::class, 'has no tax_behavior')
        ->and(stripe()->customers->all()->data)->toHaveCount(1)
        ->and(StripeFake::finish())->toHaveCount(1);
});

it('refuses what is no time, no speed and no setting', function (Closure $wrong) {
    expect(fn () => $wrong($this->fake))->toThrow(StripeFakeException::class);
})->with([
    'no number' => [fn (StripeFake $fake) => $fake->timePasses('a month')],
    'going back' => [fn (StripeFake $fake) => $fake->timePasses('-1 day')],
    'standing still' => [fn (StripeFake $fake) => $fake->timeRuns(0)],
    'going back fast' => [fn (StripeFake $fake) => $fake->timeRuns(-1)],
    'another status' => [fn (StripeFake $fake) => $fake->afterLastRetry('paused')],
]);

it('uses the real time again after a test', function () {
    $this->fake->timePasses('1 year');
    StripeFake::finish();
    $this->fake = StripeFake::install();

    expect(stripe()->customers->create()->created)->toBe(Time::$frozenAt);
});

it('starts on the day of the test', function () {
    $this->fake->timeStartsAt('2027-01-31 09:00 UTC');
    $id = subscribe()->id;
    $this->fake->timePasses('1 month');

    expect(periodOf(stripe()->subscriptions->retrieve($id))[0])->toBe(strtotime('2027-02-28 09:00 UTC'))
        ->and(fn () => $this->fake->timeStartsAt('2027-01-31'))->toThrow(StripeFakeException::class, 'before')
        ->and(fn () => $this->fake->timeStartsAt('whenever'))->toThrow(StripeFakeException::class);
});

it('takes a date, and refuses what is none', function () {
    expect(fn () => $this->fake->timeStartsAt('whenever'))->toThrow(StripeFakeException::class, '2027-01-31 09:00');
    $this->fake->timeStartsAt(new DateTimeImmutable('2020-02-29 UTC'));

    expect(stripe()->customers->create()->created)->toBe(strtotime('2020-02-29 UTC'));
});

it('follows the clock of the application', function () {
    $now = new DateTime('2025-01-31 09:00 UTC');
    $this->fake->timeFollows(fn () => $now);
    $id = subscribe()->id;
    $now->modify('2025-03-01 09:00 UTC');

    expect(stripe()->invoices->all(['subscription' => $id])->data)->toHaveCount(2)
        ->and(sentAt('customer.subscription.updated'))->toBe('2025-02-28 09:00')
        ->and(stripe()->customers->create()->created)->toBe($now->getTimestamp())
        ->and(fn () => $this->fake->timePasses('1 day'))->toThrow(StripeFakeException::class, 'clock of your application');

    $now->modify('-10 days');
    expect(stripe()->customers->create()->created)->toBe(strtotime('2025-03-01 09:00 UTC'));

    $this->fake->timeStops();
    $now->modify('2026-01-01');
    $this->fake->timePasses('1 day');
    expect(stripe()->customers->create()->created)->toBe(strtotime('2025-03-02 09:00 UTC'));
});

// Checked in Stripe test mode on 2026-12-30, with the minutes that it takes there.
it('pays out by itself on the days of the schedule', function () {
    $this->fake->paysOutAutomatically();
    paid(); // On a Thursday.
    $this->fake->timePasses('12 days');
    $payout = stripe()->payouts->all()->data[0];

    expect([$payout->amount, $payout->automatic, $payout->status, $payout->reconciliation_status, $payout->description])->toBe([10000, true, 'paid', 'completed', 'STRIPE PAYOUT'])
        ->and(sentAt('payout.created'))->toBe('2026-01-22 00:30')
        ->and(sentAt('payout.reconciliation_completed'))->toBe('2026-01-22 00:30')
        ->and(sentAt('payout.paid'))->toBe('2026-01-22 00:36')
        ->and(stripe()->balanceTransactions->all(['payout' => $payout->id])->data)->toHaveCount(2)
        ->and(stripe()->balance->retrieve()->available[0]->amount)->toBe(0);
});

it('keeps the money for issued cards out of an automatic payout', function () {
    $this->fake->paysOutAutomatically();
    $topUp = stripe()->request('post', '/v1/topups', ['destination_balance' => 'issuing', 'amount' => 7000, 'currency' => 'gbp'], []);
    $this->fake->topUp($topUp->id)->succeeds();
    paid();
    $this->fake->timePasses('12 days');

    $payout = stripe()->payouts->all()->data[0];
    expect($payout->amount)->toBe(10000)
        ->and(stripe()->balanceTransactions->all(['payout' => $payout->id])->data)->toHaveCount(2)
        ->and(stripe()->balance->retrieve()->issuing->available[0]->amount)->toBe(7000);
});

it('gives a payout its trace ID a while later', function () {
    onlySince('2024-11-20.acacia');
    $this->fake->paysOutAutomatically();
    paid();
    $this->fake->timePasses('12 days');

    expect(array_keys((array) $this->fake->lastEvent('payout.updated')->decoded()->data->previous_attributes))->toBe(['trace_id']);
});

it('leaves the balance alone without that', function () {
    paid();
    $this->fake->timePasses('1 month');

    expect(stripe()->payouts->all()->data)->toBe([])->and(stripe()->balance->retrieve()->available[0]->amount)->toBe(10000);
});

// https://docs.stripe.com/connect/manage-payout-schedule
it('follows the payout schedule of a connected account', function (array $schedule, string $day) {
    $account = $this->fake->connectAccount(country: 'GB')->id;
    stripe()->accounts->update($account, ['settings' => ['payouts' => ['schedule' => $schedule]]]);
    $this->fake->paysOutAutomatically($account);
    stripe()->paymentIntents->create(confirmed(), ['stripe_account' => $account]);
    $this->fake->timePasses('3 months');

    expect(sentAt('payout.created'))->toBe($day);
})->with([
    'every week' => [['interval' => 'weekly', 'weekly_anchor' => 'friday'], '2026-01-23 00:30'],
    'every month' => [['interval' => 'monthly', 'monthly_anchor' => 31], '2026-01-31 00:30'],
    'by hand' => [['interval' => 'manual'], 'never'],
]);

// https://docs.stripe.com/payouts/minimum-balances-for-automatic-payouts
it('keeps the balance that the account wants to keep', function () {
    stripe()->balanceSettings->update(['payments' => ['payouts' => ['minimum_balance_by_currency' => ['gbp' => 4000], 'schedule' => ['interval' => 'weekly', 'weekly_payout_days' => ['tuesday']]]]]);
    $this->fake->paysOutAutomatically();
    paid();
    $this->fake->timePasses('3 weeks');

    expect(sentAt('payout.created'))->toBe('2026-01-27 00:30')->and(stripe()->payouts->all()->data[0]->amount)->toBe(6000);
})->skip(fn () => Version::isBefore('2025-09-30.clover'), 'The balance settings came with 2025-09-30.clover.');
