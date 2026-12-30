<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Clock;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Event;
use Stripe\Exception\CardException;
use Stripe\Invoice;
use Stripe\Subscription;

/*
 * What a subscription does after its first invoice. Every expected status, count and event comes from test clocks in
 * Stripe test mode, checked on 2026-12-28.
 *
 * https://docs.stripe.com/billing/subscriptions/overview
 */

const RENEWED = ['invoice.created', 'customer.subscription.updated', 'payment_intent.created', 'invoice.finalized'];

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** A subscription whose renewal was declined. */
function pastDue(array $extra = []): Subscription
{
    $subscription = subscribe(extra: $extra);
    changeCard($subscription, BROKEN);
    test()->fake->subscription($subscription->id)->renews();

    return again($subscription);
}

function isDelinquent(Subscription $subscription): bool
{
    return stripe()->customers->retrieve($subscription->customer)->delinquent;
}

it('renews a subscription and takes the payment', function () {
    $subscription = subscribe();
    [$start, $end] = periodOf($subscription);
    $first = $subscription->latest_invoice;

    $events = listenTo(fn () => $this->fake->subscription($subscription->id)->renews());
    $renewed = again($subscription);
    $invoice = invoiceOf($renewed);
    $payment = paymentOf($renewed);

    expect($renewed->status)->toBe('active')
        ->and(periodOf($renewed)[0])->toBe($end)
        ->and(periodOf($renewed)[1])->toBeGreaterThan($end + 27 * DAY)
        ->and($renewed->billing_cycle_anchor)->toBe($start)
        ->and($renewed->latest_invoice)->not->toBe($first)
        ->and($invoice->billing_reason)->toBe('subscription_cycle')
        ->and(progress($invoice))->toBe(['paid', true, 1, false, false])
        ->and([$invoice->period_start, $invoice->period_end, $invoice->created])->toBe([$start, $end, $end])
        ->and([$invoice->status_transitions->finalized_at, $invoice->effective_at, $invoice->status_transitions->paid_at])->toBe([$end + HOUR, $end + HOUR, $end + HOUR])
        ->and([$invoice->lines->data[0]->period->start, $invoice->lines->data[0]->period->end])->toBe(periodOf($renewed))
        ->and([$payment->status, $payment->amount, $payment->description, $payment->setup_future_usage])->toBe(['succeeded', 1000, 'Subscription update', null])
        ->and($events)->toBe([...RENEWED, 'charge.succeeded', 'payment_intent.succeeded', 'invoice.updated', 'invoice.paid', 'invoice.payment_succeeded'])
        ->and($this->fake)->toHaveCapturedTimes(2)->toHaveCaptured(2000, 'gbp');
});

it('leaves the invoices of earlier periods as they were', function () {
    $subscription = subscribe(extra: ['trial_period_days' => 14]);
    $before = invoiceOf($subscription)->toArray();

    $this->fake->subscription($subscription->id)->trialEnds();
    $this->fake->subscription($subscription->id)->renews();

    expect(stripe()->invoices->retrieve($before['id'])->toArray())->toBe($before)
        ->and(stripe()->invoices->all(['subscription' => $subscription->id])->data)->toHaveCount(3);
});

it('announces the invoice before it is finalised', function () {
    $subscription = subscribe();
    [, $end] = periodOf($subscription);

    $this->fake->subscription($subscription->id)->renews();
    $draft = contentOf('invoice.created');
    $open = contentOf('invoice.finalized');

    expect(progress($draft))->toBe(['draft', false, 0, true, true])
        ->and([$draft->next_payment_attempt, $draft->number, $draft->hosted_invoice_url, $draft->effective_at, $draft->status_transitions->finalized_at])->toBe([$end + HOUR, null, null, null, null])
        ->and([$open->status, $open->number === null, $open->next_payment_attempt])->toBe(['open', false, null]);
});

it('is past due when the renewal is declined', function () {
    $subscription = subscribe();
    changeCard($subscription, BROKEN);

    $events = listenTo(fn () => $this->fake->subscription($subscription->id)->renews());
    $invoice = invoiceOf($late = again($subscription));
    $payment = paymentOf($late);

    expect($late->status)->toBe('past_due')
        ->and(progress($invoice))->toBe(['open', true, 1, true, true])
        ->and($invoice->next_payment_attempt)->toBeGreaterThan($invoice->status_transitions->finalized_at)
        ->and([$payment->status, $payment->last_payment_error->code])->toBe(['requires_payment_method', 'card_declined'])
        ->and(isDelinquent($late))->toBeTrue()
        ->and($events)->toBe([
            ...RENEWED, 'charge.failed', 'payment_intent.payment_failed', 'invoice.updated', 'customer.updated', 'customer.subscription.updated',
            'invoice.updated', 'invoice.payment_failed',
        ])
        ->and($this->fake)->toHaveCapturedOnce();
});

it('lets the test decline a renewal, whatever the card', function () {
    $subscription = subscribe();

    $this->fake->subscription($subscription->id)->failsToRenew('insufficient_funds');

    expect(again($subscription)->status)->toBe('past_due')
        ->and(paymentOf(again($subscription))->last_payment_error->decline_code)->toBe('insufficient_funds');
});

it('leaves the outcome that a test planned to the application', function () {
    $subscription = subscribe();
    $this->fake->nextConfirmation()->declines('lost_card');

    $this->fake->subscription($subscription->id)->renews();

    expect(again($subscription)->status)->toBe('active')
        ->and(fn () => stripe()->paymentIntents->create(confirmed()))->toThrow(CardException::class);
});

it('waits for the customer when the renewal needs authentication', function (Closure $renew) {
    $subscription = subscribe();

    $events = listenTo(fn () => $renew($this->fake, $subscription));
    $invoice = invoiceOf($late = again($subscription));

    expect($late->status)->toBe('past_due')
        ->and(progress($invoice))->toBe(['open', true, 0, true, false])
        ->and(paymentOf($late)->status)->toBe('requires_action')
        ->and(isDelinquent($late))->toBeTrue()
        ->and(array_slice($events, -9))->toContain('payment_intent.payment_failed', 'payment_intent.requires_action', 'invoice.payment_failed', 'invoice.payment_action_required');

    $this->fake->browser(paymentOf($late)->id)->completesAuthentication();

    expect(again($subscription)->status)->toBe('active')
        ->and(progress(invoiceOf($late)))->toBe(['paid', true, 1, false, false])
        ->and(isDelinquent($late))->toBeFalse();
})->with([
    'chosen by the test' => fn (StripeFake $fake, Subscription $subscription) => $fake->subscription($subscription->id)->renewalRequiresAction(),
    'asked by the card' => function (StripeFake $fake, Subscription $subscription) {
        changeCard($subscription, 'pm_card_authenticationRequired');
        $fake->subscription($subscription->id)->renews();
    },
]);

it('fails to renew without a card', function () {
    $subscription = subscribe();
    stripe()->paymentMethods->detach(stripe()->customers->retrieve($subscription->customer)->invoice_settings->default_payment_method);

    $events = listenTo(fn () => $this->fake->subscription($subscription->id)->renews());
    $late = again($subscription);

    expect($late->status)->toBe('past_due')
        ->and(progress(invoiceOf($late)))->toBe(['open', true, 1, true, true])
        ->and(paymentOf($late)->last_payment_error)->toBeNull()
        ->and($events)->not->toContain('payment_intent.payment_failed')
        ->and($events)->toContain('invoice.payment_failed');
});

it('is active again once the customer pays', function () {
    $subscription = pastDue();

    $events = listenTo(fn () => stripe()->paymentIntents->confirm(paymentOf($subscription)->id, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test']));

    expect(again($subscription)->status)->toBe('active')
        ->and(progress(invoiceOf($subscription)))->toBe(['paid', true, 1, false, false])
        ->and(isDelinquent($subscription))->toBeFalse()
        ->and($events)->toBe(['charge.succeeded', 'payment_intent.succeeded', 'invoice.updated', 'invoice.paid', 'invoice.payment_succeeded', 'customer.subscription.updated', 'customer.updated']);
});

it('lets the customer use another card while the first one waits for authentication', function () {
    $subscription = subscribe();
    $this->fake->subscription($subscription->id)->renewalRequiresAction();

    stripe()->paymentIntents->confirm(paymentOf(again($subscription))->id, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test']);

    expect(again($subscription)->status)->toBe('active');
});

it('tries again with the card that the customer has now', function () {
    $subscription = pastDue();
    $next = invoiceOf($subscription)->next_payment_attempt;
    changeCard($subscription, 'pm_card_visa');

    $events = listenTo(fn () => $this->fake->subscription($subscription->id)->retries());

    expect(again($subscription)->status)->toBe('active')
        ->and(progress($invoice = invoiceOf($subscription)))->toBe(['paid', true, 2, false, false])
        ->and($invoice->status_transitions->paid_at)->toBe($next)
        ->and($events)->toBe(['charge.succeeded', 'payment_intent.succeeded', 'invoice.updated', 'invoice.paid', 'invoice.payment_succeeded', 'customer.subscription.updated', 'customer.updated']);
});

it('waits for the customer when a retry needs authentication', function (string $card, int $attempts) {
    $subscription = pastDue();
    changeCard($subscription, $card);

    $events = listenTo(fn () => $this->fake->subscription($subscription->id)->retries());

    expect(again($subscription)->status)->toBe('past_due')
        ->and(progress(invoiceOf($subscription)))->toBe(['open', true, $attempts, true, false])
        ->and(paymentOf($subscription)->status)->toBe('requires_action')
        ->and($events)->toBe([...($attempts === 2 ? ['charge.failed'] : []), 'payment_intent.payment_failed', 'payment_intent.requires_action', 'invoice.payment_failed', 'invoice.payment_action_required', 'invoice.updated']);
})->with([
    'asked by Stripe' => ['pm_card_authenticationRequired', 1],
    'asked by the bank' => ['pm_card_authenticationRequiredOnSetup', 2],
]);

it('stays past due while the retries fail', function (Closure $retry, array $events) {
    $subscription = pastDue();
    $next = invoiceOf($subscription)->next_payment_attempt;

    $sent = listenTo(fn () => $retry($this->fake->subscription($subscription->id), $subscription));

    expect(again($subscription)->status)->toBe('past_due')
        ->and(progress($invoice = invoiceOf($subscription)))->toBe(['open', true, 2, true, true])
        ->and($invoice->next_payment_attempt)->toBeGreaterThan($next)
        ->and($sent)->toBe($events);
})->with([
    'by the card' => [fn ($times) => $times->retries(), ['charge.failed', 'payment_intent.payment_failed', 'invoice.updated', 'invoice.updated', 'invoice.payment_failed']],
    'by the test' => [fn ($times) => $times->retryFails('lost_card'), ['charge.failed', 'payment_intent.payment_failed', 'invoice.updated', 'invoice.updated', 'invoice.payment_failed']],
]);

// https://docs.stripe.com/billing/revenue-recovery/smart-retries#non-retryable-decline-codes Not compared: no test card can be saved and then be refused this way.
it('does not charge again after a hard decline until there is another card', function (string $declineCode) {
    $subscription = subscribe();
    $times = $this->fake->subscription($subscription->id);
    $times->failsToRenew($declineCode);

    $sent = listenTo(fn () => $times->retries());

    expect($sent)->toBe(['invoice.updated', 'invoice.updated', 'invoice.payment_failed'])
        ->and(progress(invoiceOf(again($subscription))))->toBe(['open', true, 2, true, true]);

    changeCard($subscription, 'pm_card_mastercard');
    $times->retries();

    expect(again($subscription)->status)->toBe('active')->and(progress(invoiceOf(again($subscription))))->toBe(['paid', true, 3, false, false]);
})->with(['lost_card', 'authentication_required', 'transaction_not_allowed']);

it('charges again after a decline that may pass', function () {
    $subscription = subscribe();
    $times = $this->fake->subscription($subscription->id);
    $times->failsToRenew('insufficient_funds');
    $times->retries();

    expect(again($subscription)->status)->toBe('active');
});

it('ends as the settings of the account say when Stripe stops trying', function (string $status, array $events) {
    $subscription = pastDue();

    $sent = listenTo(fn () => $this->fake->subscription($subscription->id)->stopsRetrying($status));
    $given = again($subscription);

    expect($given->status)->toBe($status)
        ->and(progress(invoiceOf($given)))->toBe(['open', true, 2, false, false])
        ->and($given->cancellation_details->reason)->toBe($status === 'canceled' ? 'payment_failed' : null)
        ->and($given->ended_at === null)->toBe($status !== 'canceled')
        ->and(isDelinquent($given))->toBeTrue()
        ->and($sent)->toBe(['charge.failed', 'payment_intent.payment_failed', 'invoice.updated', 'invoice.payment_failed', 'invoice.updated', ...$events]);
})->with([
    ['canceled', ['customer.subscription.deleted']],
    ['unpaid', ['customer.subscription.updated']],
    ['past_due', []],
]);

it('goes on making invoices for an unpaid subscription, without collecting them', function () {
    $subscription = pastDue();
    $this->fake->subscription($subscription->id)->stopsRetrying('unpaid');

    $events = listenTo(fn () => $this->fake->subscription($subscription->id)->renews());
    $renewed = again($subscription);

    expect($renewed->status)->toBe('unpaid')
        ->and($renewed->latest_invoice)->not->toBe($subscription->latest_invoice)
        ->and(progress(invoiceOf($renewed)))->toBe(['draft', false, 0, false, false])
        ->and($events)->toBe(['invoice.created', 'customer.subscription.updated']);
});

it('is active again when an unpaid subscription is paid', function () {
    $subscription = pastDue();
    $this->fake->subscription($subscription->id)->stopsRetrying('unpaid');

    $this->fake->browser(paymentOf($subscription)->id)->pays();

    expect(again($subscription)->status)->toBe('active');
});

it('goes by the latest invoice when several are open', function () {
    $subscription = pastDue(['items' => [['price' => weekly()]]]);
    $older = paymentOf($subscription)->id;
    $events = listenTo(fn () => $this->fake->subscription($subscription->id)->renews());

    expect(again($subscription)->status)->toBe('past_due')
        ->and($events)->toBe([...RENEWED, 'charge.failed', 'payment_intent.payment_failed', 'invoice.updated', 'invoice.updated', 'invoice.payment_failed']);

    $this->fake->browser($older)->pays();
    expect(again($subscription)->status)->toBe('past_due')->and(isDelinquent($subscription))->toBeFalse();

    $this->fake->browser(paymentOf(again($subscription))->id)->pays();
    expect(again($subscription)->status)->toBe('active');
});

// https://docs.stripe.com/billing/subscriptions/overview "The subscription continues to generate invoices each billing period, which remain in draft status."
it('keeps an invoice for a change of an unpaid subscription as a draft', function (string $behavior) {
    $subscription = pastDue();
    $this->fake->subscription($subscription->id)->stopsRetrying('unpaid');
    $this->fake->subscription($subscription->id)->daysPass(4);
    changeCard($subscription, 'pm_card_visa');
    $item = $subscription->items->data[0]->id;
    $price = monthly(9000);
    $events = listenTo(fn () => stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $item, 'price' => $price]], 'proration_behavior' => 'always_invoice', 'payment_behavior' => $behavior]));
    $now = again($subscription);

    expect([$now->status, invoiceOf($now)->status, invoiceOf($now)->auto_advance])->toBe(['unpaid', 'draft', false])
        ->and($now->latest_invoice)->not->toBe($subscription->latest_invoice)
        ->and($now->items->data[0]->price->id)->toBe($price)
        ->and($events)->toContain('invoice.created')->not->toContain('invoice.finalized', 'charge.succeeded');
})->with(['allow_incomplete', 'default_incomplete']);

it('stops when nobody can say how the payment of an unpaid subscription ends', function () {
    $subscription = pastDue();
    $this->fake->subscription($subscription->id)->stopsRetrying('unpaid');
    $change = ['items' => [['id' => $subscription->items->data[0]->id, 'price' => monthly(9000)]], 'proration_behavior' => 'always_invoice', 'payment_behavior' => 'error_if_incomplete'];
    $error = thrownBy(fn () => stripe()->subscriptions->update($subscription->id, $change));

    expect($error)->toBeInstanceOf(UnsupportedRequest::class)->and(again($subscription)->latest_invoice)->toBe($subscription->latest_invoice);
    StripeFake::finish();
});

it('does not start again when the invoice of a cancelled subscription is paid', function () {
    $subscription = pastDue();
    $events = listenTo(fn () => stripe()->subscriptions->cancel($subscription->id));

    expect($events)->toBe(['customer.subscription.deleted', 'invoice.updated'])
        ->and(progress(invoiceOf($subscription)))->toBe(['open', true, 1, false, false]);

    $events = listenTo(fn () => $this->fake->browser(paymentOf($subscription)->id)->pays());

    expect(again($subscription)->status)->toBe('canceled')
        ->and(isDelinquent($subscription))->toBeFalse()
        ->and($events)->toBe(['charge.succeeded', 'payment_intent.succeeded', 'invoice.updated', 'invoice.paid', 'invoice.payment_succeeded', 'customer.updated']);
});

it('stops collecting when a past due subscription reaches its end', function () {
    $subscription = pastDue();
    stripe()->subscriptions->update($subscription->id, ['cancel_at_period_end' => true]);

    $events = listenTo(fn () => $this->fake->subscription($subscription->id)->ends());

    expect(again($subscription)->status)->toBe('canceled')
        ->and(progress(invoiceOf($subscription)))->toBe(['open', true, 1, false, false])
        ->and($events)->toBe(['customer.subscription.deleted', 'invoice.updated']);
});

it('keeps the card that paid only when the customer has it', function () {
    $subscription = subscribe(extra: ['payment_settings' => ['save_default_payment_method' => 'on_subscription']]);
    $first = $subscription->default_payment_method;
    $this->fake->subscription($subscription->id)->failsToRenew();

    stripe()->paymentIntents->confirm(paymentOf(again($subscription))->id, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test']);

    expect(again($subscription)->default_payment_method)->toBe($first);
});

it('charges for the first period when a trial ends', function () {
    $subscription = subscribe(extra: ['trial_period_days' => 14]);
    $end = $subscription->trial_end;

    $events = listenTo(fn () => $this->fake->subscription($subscription->id)->trialEnds());
    $started = again($subscription);

    expect($started->status)->toBe('active')
        ->and(periodOf($started)[0])->toBe($end)
        ->and([$started->trial_end, $started->billing_cycle_anchor])->toBe([$end, $end])
        ->and(progress($invoice = invoiceOf($started)))->toBe(['paid', true, 1, false, false])
        ->and([$invoice->billing_reason, $invoice->amount_paid, $invoice->period_start, $invoice->period_end])->toBe(['subscription_cycle', 1000, $subscription->created, $end])
        ->and($invoice->lines->data[0]->amount)->toBe(1000)
        ->and($events)->toBe([...RENEWED, 'charge.succeeded', 'payment_intent.succeeded', 'invoice.updated', 'invoice.paid', 'invoice.payment_succeeded']);
});

it('is past due when the first payment after a trial fails', function (Closure $end) {
    $subscription = subscribe(extra: ['trial_period_days' => 14]);

    $end($this->fake->subscription($subscription->id));

    expect(again($subscription)->status)->toBe('past_due');
})->with([
    'declined' => fn ($times) => $times->failsToRenew(),
    'authentication' => fn ($times) => $times->renewalRequiresAction(),
]);

it('does what the subscription says when a trial ends without a card', function (string $setting, string $status, array $events) {
    $subscription = subscribe(null, ['trial_period_days' => 14, 'trial_settings' => ['end_behavior' => ['missing_payment_method' => $setting]]]);

    $sent = listenTo(fn () => $this->fake->subscription($subscription->id)->trialEnds());
    $after = again($subscription);

    expect($after->status)->toBe($status)
        ->and($sent)->toBe($events)
        ->and($after->ended_at)->toBe($status === 'canceled' ? $subscription->trial_end : null)
        ->and($after->canceled_at)->toBe($after->ended_at)
        ->and($after->latest_invoice === $subscription->latest_invoice)->toBe($status !== 'past_due');
})->with([
    ['cancel', 'canceled', ['customer.subscription.deleted']],
    ['pause', 'paused', ['customer.subscription.updated', 'customer.subscription.paused']],
    ['create_invoice', 'past_due', [
        'invoice.created', 'customer.subscription.updated', ...(Version::isBefore('2025-09-30.clover') ? ['setup_intent.canceled'] : []), 'payment_intent.created', 'invoice.finalized', 'invoice.updated',
        'customer.updated', 'customer.subscription.updated', 'invoice.updated', 'invoice.payment_failed',
    ]],
]);

it('gives up a setup that was left open once a payment is due', function () {
    $subscription = subscribe(extra: ['trial_period_days' => 14, 'payment_behavior' => 'default_incomplete']);

    $this->fake->subscription($subscription->id)->trialEnds();

    // Only the older version of the API does so.
    expect(stripe()->setupIntents->retrieve($subscription->pending_setup_intent)->status)->toBe(Version::isBefore('2025-09-30.clover') ? 'canceled' : 'requires_confirmation')
        ->and(again($subscription)->pending_setup_intent)->toBe(Version::isBefore('2025-09-30.clover') ? null : $subscription->pending_setup_intent)
        ->and(again($subscription)->status)->toBe('active');
});

it('leaves such a setup alone while the renewals are free', function () {
    $subscription = subscribe(extra: ['items' => [['price' => weekly(0)]], 'payment_behavior' => 'default_incomplete']);

    $this->fake->subscription($subscription->id)->renews();

    expect(stripe()->setupIntents->retrieve($subscription->pending_setup_intent)->status)->toBe('requires_confirmation')
        ->and(again($subscription)->pending_setup_intent)->toBe($subscription->pending_setup_intent);
});

it('ends a trial that was set to end', function () {
    $subscription = subscribe(extra: ['trial_period_days' => 14, 'cancel_at_period_end' => true]);

    expect(listenTo(fn () => $this->fake->subscription($subscription->id)->trialEnds()))->toBe(['customer.subscription.deleted'])
        ->and(again($subscription)->status)->toBe('canceled');
});

it('expires a first payment that is never made', function (Closure $start) {
    $subscription = $start();

    $events = listenTo(fn () => $this->fake->subscription($subscription->id)->expires());
    $expired = again($subscription);
    $over = $subscription->created + 23 * HOUR;

    expect($expired->status)->toBe('incomplete_expired')
        ->and([$expired->ended_at, $expired->canceled_at, $expired->cancellation_details->reason])->toBe([$over, $over, null])
        ->and([invoiceOf($expired)->status, invoiceOf($expired)->status_transitions->voided_at])->toBe(['void', $over])
        ->and([paymentOf($expired)->status, paymentOf($expired)->cancellation_reason])->toBe(['canceled', 'void_invoice'])
        ->and($events)->toBe(['invoice.updated', 'invoice.voided', 'payment_intent.canceled', 'customer.subscription.updated']);
})->with([
    'left to the customer' => fn () => subscribe(null, ['payment_behavior' => 'default_incomplete']),
    'declined' => fn () => subscribe(BROKEN),
    'waiting for authentication' => fn () => subscribe('pm_card_authenticationRequired'),
]);

it('renews a free subscription without a payment', function () {
    $subscription = subscribe(extra: ['items' => [['price' => monthly(0)]]]);

    $events = listenTo(fn () => $this->fake->subscription($subscription->id)->renews());

    expect(again($subscription)->status)->toBe('active')
        ->and(progress(invoiceOf(again($subscription))))->toBe(['paid', true, 0, false, false])
        ->and($events)->toBe(['invoice.created', 'customer.subscription.updated', 'invoice.finalized', 'invoice.updated', 'invoice.paid', 'invoice.payment_succeeded']);
});

it('puts later changes after the renewal', function () {
    $subscription = pastDue();
    [$start] = periodOf($subscription);

    stripe()->subscriptions->cancel($subscription->id);

    expect(again($subscription)->ended_at)->toBeGreaterThanOrEqual($start + HOUR);
});

it('keeps the renewals of connected accounts apart', function () {
    $account = ['stripe_account' => 'acct_1'];
    $customer = stripe()->customers->create([], $account)->id;
    $card = stripe()->paymentMethods->attach('pm_card_visa', ['customer' => $customer], $account)->id;
    $price = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 1000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Plan']], $account)->id;
    $id = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'default_payment_method' => $card], $account)->id;

    $this->fake->subscription($id)->renews();

    expect($this->fake)->toHaveCapturedTimes(2, 'acct_1')->toHaveCapturedTimes(0)
        ->and($this->fake->lastEvent('invoice.paid')->account)->toBe('acct_1');
});

it('counts the months from the end of the trial', function () {
    $end = gmmktime(12, 0, 0, 1, 31, (int) gmdate('Y') + 1);
    $subscription = subscribe(extra: ['trial_end' => $end]);

    $this->fake->subscription($subscription->id)->trialEnds();
    $february = periodOf(again($subscription));
    $this->fake->subscription($subscription->id)->renews();
    $march = periodOf(again($subscription));

    expect($february[0])->toBe($end)
        ->and(gmdate('n-j', $february[1]))->toBe('2-'.gmdate('t', gmmktime(0, 0, 0, 2, 1, (int) gmdate('Y') + 1)))
        ->and($march[0])->toBe($february[1])
        ->and(gmdate('n-j', $march[1]))->toBe('3-31');
});

it('tries again after the customer failed to authenticate, unless the subscription has ended', function (bool $isCancelled) {
    $subscription = subscribe();
    $this->fake->subscription($subscription->id)->renewalRequiresAction();
    if ($isCancelled) {
        stripe()->subscriptions->cancel($subscription->id);
    }

    $this->fake->browser(paymentOf(again($subscription))->id)->failsAuthentication();

    expect(invoiceOf(again($subscription))->next_payment_attempt === null)->toBe($isCancelled);
})->with(['running' => false, 'cancelled' => true]);

it('does not try the first payment again by itself', function () {
    $subscription = subscribe('pm_card_authenticationRequired');

    $this->fake->browser(paymentOf($subscription)->id)->failsAuthentication();

    expect(progress(invoiceOf($subscription)))->toBe(['open', true, 1, true, false]);
});

it('goes on collecting for the other subscriptions of a customer', function () {
    $cancelled = pastDue();
    changeCard($cancelled, 'pm_card_visa');
    $other = subscribe(extra: ['customer' => $cancelled->customer]);
    changeCard($cancelled, BROKEN);
    $this->fake->subscription($other->id)->renews();

    stripe()->subscriptions->cancel($cancelled->id);

    expect(invoiceOf(again($cancelled))->auto_advance)->toBeFalse()
        ->and(progress(invoiceOf(again($other))))->toBe(['open', true, 1, true, true]);
});

it('never goes back in time when the retries last longer than the period', function () {
    $subscription = pastDue(['items' => [['price' => weekly()]]]);
    foreach (range(1, 5) as $retry) {
        $lastAttempt = invoiceOf(again($subscription))->next_payment_attempt;
        $this->fake->subscription($subscription->id)->retries();
    }
    changeCard($subscription, 'pm_card_visa');

    $this->fake->subscription($subscription->id)->renews();

    expect(invoiceOf(again($subscription))->status_transitions->paid_at)->toBeGreaterThanOrEqual($lastAttempt);
});

it('says why a subscription cannot do that', function (Closure $call, string $reason) {
    expect(fn () => $call($this->fake))->toThrow(StripeFakeException::class, $reason);
})->with([
    'renew one that is set to end' => [fn (StripeFake $fake) => $fake->subscription(subscribe(extra: ['cancel_at_period_end' => true])->id)->renews(), 'Use ends()'],
    'renew a trial' => [fn (StripeFake $fake) => $fake->subscription(subscribe(extra: ['trial_period_days' => 14])->id)->renews(), 'Use trialEnds()'],
    'renew before the first payment' => [fn (StripeFake $fake) => $fake->subscription(subscribe(BROKEN)->id)->renews(), 'Use expires()'],
    'renew one that has ended' => [fn (StripeFake $fake) => $fake->subscription(stripe()->subscriptions->cancel(subscribe()->id)->id)->renews(), 'has ended already'],
    'renew one that is paused' => [function (StripeFake $fake) {
        $id = subscribe(null, ['trial_period_days' => 14, 'trial_settings' => ['end_behavior' => ['missing_payment_method' => 'pause']]])->id;
        $fake->subscription($id)->trialEnds();
        $fake->subscription($id)->renews();
    }, 'is paused'],
    'end one that is not set to end' => [fn (StripeFake $fake) => $fake->subscription(subscribe()->id)->ends(), 'Use renews()'],
    'end one before the first payment' => [fn (StripeFake $fake) => $fake->subscription(subscribe(BROKEN, ['cancel_at_period_end' => true])->id)->ends(), 'Use expires()'],
    'end a trial that there is not' => [fn (StripeFake $fake) => $fake->subscription(subscribe()->id)->trialEnds(), 'not in a trial'],
    'expire one that was paid' => [fn (StripeFake $fake) => $fake->subscription(subscribe()->id)->expires(), 'Its status is active'],
    'retry when nothing is due' => [fn (StripeFake $fake) => $fake->subscription(subscribe()->id)->retries(), 'nothing to try again'],
    'retry while the customer has to authenticate' => [function (StripeFake $fake) {
        $id = subscribe()->id;
        $fake->subscription($id)->renewalRequiresAction();
        $fake->subscription($id)->retries();
    }, 'waits for the customer'],
    'retry after Stripe has stopped' => [function (StripeFake $fake) {
        $id = pastDue()->id;
        $fake->subscription($id)->stopsRetrying('past_due');
        $fake->subscription($id)->retries();
    }, 'nothing to try again'],
    'stop with another status' => [fn (StripeFake $fake) => $fake->subscription(pastDue()->id)->stopsRetrying('paused'), "'canceled', 'unpaid' or 'past_due'"],
    'decline what is free' => [fn (StripeFake $fake) => $fake->subscription(subscribe(extra: ['items' => [['price' => monthly(0)]]])->id)->failsToRenew(), 'costs nothing'],
    'decline without a card' => [fn (StripeFake $fake) => $fake->subscription(subscribe(null, ['trial_period_days' => 14])->id)->failsToRenew(), 'no card'],
    'decline an unpaid one' => [function (StripeFake $fake) {
        $id = pastDue()->id;
        $fake->subscription($id)->stopsRetrying('unpaid');
        $fake->subscription($id)->failsToRenew();
    }, 'is unpaid'],
    'decline with an unknown code' => [fn (StripeFake $fake) => $fake->subscription(subscribe()->id)->failsToRenew('nope'), 'nope'],
]);

// https://docs.stripe.com/billing/subscriptions/coupons#coupon-duration "considered used after the invoice finalizes and is removed from the subscription's discounts"
it('uses up a coupon for one invoice that came after the first one', function () {
    $subscription = subscribe();
    $coupon = stripe()->coupons->create(['percent_off' => 25, 'duration' => 'once'])->id;
    stripe()->subscriptions->update($subscription->id, Version::isBefore('2025-03-31.basil') ? ['coupon' => $coupon] : ['discounts' => [['coupon' => $coupon]]]);
    $totals = [];
    foreach ([1, 2] as $month) {
        $events[$month] = listenTo(fn () => $this->fake->subscription($subscription->id)->renews());
        $totals[] = invoiceOf(again($subscription))->total;
    }

    expect($totals)->toBe([750, 1000])
        ->and($events[1])->toContain('customer.discount.deleted')
        ->and($events[2])->not->toContain('customer.discount.deleted');
});

// https://docs.stripe.com/billing/revenue-recovery/smart-retries "After the final payment attempt, Stripe makes no further payment attempts."
it('plans no other attempt once the last one has failed', function () {
    $subscription = pastDue();
    expect(contentOf('invoice.updated')->next_payment_attempt)->not->toBeNull();
    $this->fake->subscription($subscription->id)->stopsRetrying('unpaid');

    expect(contentOf('invoice.payment_failed')->next_payment_attempt)->toBeNull();
});

// https://docs.stripe.com/api/invoices/object#invoice_object-status_transitions-paid_at
it('can be paid only after the day on which it ended', function () {
    $subscription = pastDue();
    stripe()->subscriptions->update($subscription->id, ['cancel_at_period_end' => true]);
    $this->fake->subscription($subscription->id)->ends();
    $ended = again($subscription);
    changeCard($ended, 'pm_card_visa');

    expect(stripe()->invoices->pay($ended->latest_invoice)->status_transitions->paid_at)->toBeGreaterThanOrEqual($ended->ended_at);
});

/** What a charge says about the use of a saved card, or null when it says nothing. */
function credentialUsage(string $customer): ?string
{
    return stripe()->charges->all(['customer' => $customer, 'limit' => 1])->data[0]->payment_method_details->card->toArray()['stored_credential_usage'] ?? null;
}

// Checked in Stripe test mode on 2026-12-29.
it('says how Stripe used the saved card without the customer', function () {
    $subscription = subscribe();
    $customer = $subscription->customer;
    $has = ! Version::isBefore('2026-10-28.endive');
    expect(credentialUsage($customer))->toBeNull(); // The customer was there.

    $this->fake->subscription($subscription->id)->renews();
    expect(credentialUsage($customer))->toBe($has ? 'recurring' : null);

    stripe()->invoiceItems->create(['customer' => $customer, 'amount' => 1000, 'currency' => 'gbp']);
    $bill = fn () => stripe()->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include'])->id;
    stripe()->invoices->pay($bill());
    expect(credentialUsage($customer))->toBe($has ? 'unscheduled' : null);

    stripe()->invoiceItems->create(['customer' => $customer, 'amount' => 1000, 'currency' => 'gbp']);
    stripe()->invoices->pay($bill(), ['off_session' => false]);
    expect(credentialUsage($customer))->toBeNull();

    stripe()->paymentIntents->create([
        'amount' => 1000, 'currency' => 'gbp', 'customer' => $customer, 'confirm' => true, 'off_session' => true,
        'payment_method' => stripe()->customers->retrieve($customer)->invoice_settings->default_payment_method ?? stripe()->subscriptions->retrieve($subscription->id)->default_payment_method,
    ]);
    expect(credentialUsage($customer))->toBeNull(); // Only for invoices.
});

/** @return list<string> The days on which the events since then were sent, each once. */
function sentOn(callable $call): array
{
    $before = count(test()->fake->events());
    $call();

    return array_values(array_unique(array_map(fn ($event): string => gmdate('Y-m-d', $event->decoded()->created), array_slice(test()->fake->events(), $before))));
}

it('dates the events with the day on which they happen', function () {
    $subscription = subscribe();
    $renewal = gmdate('Y-m-d', periodOf($subscription)[1]);

    expect(sentOn(fn () => $this->fake->subscription($subscription->id)->failsToRenew())[0])->toBe($renewal);

    $invoice = invoiceOf(again($subscription));
    $failed = json_decode($this->fake->lastEvent('invoice.payment_failed')->payload, true);
    expect($failed['created'])->toBeGreaterThanOrEqual($invoice->created)
        ->and($failed['created'])->toBeLessThanOrEqual($invoice->created + 2 * HOUR);

    $this->fake->subscription($subscription->id)->retries();
    expect(json_decode($this->fake->lastEvent('invoice.paid')->payload, true)['created'])->toBeGreaterThan($failed['created']);
});

it('dates the events of what the application does afterwards in the same time', function () {
    $subscription = subscribe();
    $end = periodOf($subscription)[1];
    $this->fake->subscription($subscription->id)->renews();

    stripe()->subscriptions->update($subscription->id, ['metadata' => ['tier' => 'two']]);
    stripe()->customers->create();

    expect(json_decode($this->fake->lastEvent('customer.subscription.updated')->payload, true)['created'])->toBeGreaterThanOrEqual($end)
        ->and(json_decode($this->fake->lastEvent('customer.created')->payload, true)['created'])->toBeLessThan($end);
});

it('sends the events of a test clock in real time, as Stripe does', function () {
    $clock = stripe()->testHelpers->testClocks->create(['frozen_time' => time()]);
    $customer = stripe()->customers->create(['test_clock' => $clock->id])->id;
    stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => savedCard($customer)]]);
    stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]]]);

    stripe()->testHelpers->testClocks->advance($clock->id, ['frozen_time' => time() + 32 * DAY]);

    expect(json_decode($this->fake->lastEvent('invoice.paid')->payload, true)['created'])->toBeLessThan(time() + DAY);
});

it('happens at one moment, even when the real clock ticks meanwhile', function () {
    [$before, $after] = Clock::atOnce(function (): array {
        $before = Clock::now();
        usleep(1_050_000);

        return [$before, Clock::now()];
    });

    expect($after)->toBe($before)->and(Clock::now())->toBeGreaterThan($before);
});
