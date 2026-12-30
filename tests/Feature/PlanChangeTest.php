<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Invoice;
use Stripe\Subscription;

/*
 * Changing the plan or quantity of a subscription, and what Stripe charges or credits for it. Amounts, lines and events
 * come from test clocks in Stripe test mode, checked on 2026-12-28.
 *
 * https://docs.stripe.com/billing/subscriptions/prorations
 */

const NOW = ['proration_behavior' => 'always_invoice'];
const PAID_AT_ONCE = ['payment_intent.created', 'charge.succeeded', 'payment_intent.succeeded', 'invoiceitem.created', 'invoiceitem.created', 'invoice.created', 'invoice.finalized', 'invoice.paid', 'invoice.payment_succeeded', 'customer.subscription.updated'];

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** A subscription that costs 7.00 a week, so that a day is 1.00. */
function weekPlan(?string $card = 'pm_card_visa', array $extra = []): Subscription
{
    return subscribe($card, $extra + ['items' => [['price' => weekly(700)]]]);
}

/** Changes its only item, three days into the week, so that four of the seven days are left. */
function changeItem(Subscription $subscription, array $item, array $extra = []): Subscription
{
    return stripe()->subscriptions->update($subscription->id, $extra + [
        'items' => [['id' => $subscription->items->data[0]->id] + $item],
        'proration_date' => periodOf($subscription)[0] + 3 * DAY,
    ]);
}

/** @return list<array{int, string}> */
function linesOf(Invoice $invoice): array
{
    return array_map(fn ($line): array => [$line->amount, $line->description], $invoice->lines->data);
}

/** @return list<int> What waits for the next invoice, newest first. */
function waiting(Subscription $subscription): array
{
    return array_map(fn ($item): int => $item->amount, stripe()->invoiceItems->all(['customer' => $subscription->customer, 'pending' => true])->data);
}

it('puts the difference on the next invoice', function () {
    $subscription = weekPlan();
    $changed = null;
    $events = listenTo(function () use ($subscription, &$changed) {
        $changed = changeItem($subscription, ['price' => weekly(1400)]);
    });

    expect($changed->items->data[0]->price->unit_amount)->toBe(1400)
        ->and($changed->items->data[0]->id)->toBe($subscription->items->data[0]->id)
        ->and($changed->latest_invoice)->toBe($subscription->latest_invoice)
        ->and(periodOf($changed))->toBe(periodOf($subscription))
        ->and(waiting($changed))->toBe([-400, 800])
        ->and(array_slice($events, -3))->toBe(['invoiceitem.created', 'invoiceitem.created', 'customer.subscription.updated']);

    $this->fake->subscription($subscription->id)->renews();
    $invoice = invoiceOf(again($subscription));

    expect(array_column(linesOf($invoice), 0))->toBe([-400, 800, 1400])
        ->and($invoice->total)->toBe(1800)
        ->and($invoice->billing_reason)->toBe('subscription_cycle')
        ->and(paymentOf(again($subscription))->amount)->toBe(1800)
        ->and(waiting($subscription))->toBe([]);
});

it('takes the difference at once', function () {
    $subscription = weekPlan();
    $price = weekly(1400);
    $events = listenTo(fn () => changeItem($subscription, ['price' => $price], NOW));
    $invoice = invoiceOf(again($subscription));

    expect($invoice->status)->toBe('paid')
        ->and($invoice->billing_reason)->toBe('subscription_update')
        ->and($invoice->total)->toBe(400)
        ->and($invoice->lines->data[0]->amount)->toBe(-400)
        ->and($invoice->lines->data[1]->amount)->toBe(800)
        ->and($invoice->lines->data[0]->discountable)->toBeFalse()
        ->and($invoice->lines->data[0]->period->start)->toBe(periodOf($subscription)[0] + 3 * DAY)
        ->and($invoice->lines->data[0]->period->end)->toBe(periodOf($subscription)[1])
        ->and(paymentOf(again($subscription))->amount)->toBe(400)
        ->and(paymentOf(again($subscription))->description)->toBe('Subscription update')
        ->and($events)->toBe(PAID_AT_ONCE);
});

it('says which line a credit is for', function () {
    $subscription = weekPlan();
    changeItem($subscription, ['price' => weekly(1400)], NOW);
    [$credit, $debit] = invoiceOf(again($subscription))->lines->data;
    $of = fn ($line) => Version::isBefore('2025-03-31.basil') ? $line->proration_details : $line->parent->subscription_item_details->proration_details;

    expect($of($credit)->credited_items->invoice)->toBe($subscription->latest_invoice)
        ->and($of($credit)->credited_items->invoice_line_items)->toBe([invoiceOf($subscription)->lines->data[0]->id])
        ->and($of($debit)->credited_items)->toBeNull();
});

it('changes the plan without proration', function () {
    $subscription = weekPlan();
    $changed = null;
    $events = listenTo(function () use ($subscription, &$changed) {
        $changed = stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 3]], 'proration_behavior' => 'none']);
    });

    expect($changed->items->data[0]->quantity)->toBe(3)
        ->and(waiting($changed))->toBe([])
        ->and($events)->toBe(['customer.subscription.updated']);
    $this->fake->subscription($subscription->id)->renews();
    expect(invoiceOf(again($subscription))->total)->toBe(2100);
});

it('sets the quantity back to one with a new price', function () {
    $subscription = weekPlan(extra: ['items' => [['price' => weekly(700), 'quantity' => 3]]]);

    expect(changeItem($subscription, ['price' => weekly(100)])->items->data[0]->quantity)->toBe(1)
        ->and(waiting($subscription))->toBe([-1200, 57]);
});

it('keeps the credit of a downgrade on the balance of the customer', function () {
    $subscription = weekPlan();
    changeItem($subscription, ['price' => weekly(350)], NOW);
    $invoice = invoiceOf(again($subscription));

    expect([$invoice->status, $invoice->total, $invoice->amount_due, $invoice->starting_balance, $invoice->ending_balance])->toBe(['paid', -200, 0, 0, -200])
        ->and($invoice->attempt_count)->toBe(0)
        ->and(stripe()->customers->retrieve($subscription->customer)->balance)->toBe(-200);

    $this->fake->subscription($subscription->id)->renews();
    $next = invoiceOf(again($subscription));

    expect([$next->total, $next->amount_due, $next->amount_paid, $next->starting_balance, $next->ending_balance])->toBe([350, 150, 150, -200, 0])
        ->and(paymentOf(again($subscription))->amount)->toBe(150)
        ->and(stripe()->customers->retrieve($subscription->customer)->balance)->toBe(0);
});

it('leaves everything as it was when the same plan is sent again', function () {
    $subscription = weekPlan();

    expect(listenTo(fn () => changeItem($subscription, ['quantity' => 1], NOW)))->toBe([])
        ->and(again($subscription)->latest_invoice)->toBe($subscription->latest_invoice);
});

it('credits what was billed on newer API versions, and the current plan on the older one', function () {
    $subscription = weekPlan();
    stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'price' => weekly(1400)]], 'proration_behavior' => 'none']);
    changeItem($subscription, ['price' => weekly(700)], NOW);

    expect(array_column(linesOf(invoiceOf(again($subscription))), 0))->toBe(Version::isBefore('2025-09-30.clover') ? [-800, 400] : [-400, 400]);
});

it('bills earlier changes too on newer API versions, and leaves them waiting on the older one', function () {
    $subscription = weekPlan();
    changeItem($subscription, ['price' => weekly(1400)]);
    changeItem($subscription, ['price' => weekly(2100)], NOW);

    expect(array_column(linesOf(invoiceOf(again($subscription))), 0))->toBe(Version::isBefore('2025-09-30.clover') ? [-800, 1200] : [-800, 1200, -400, 800])
        ->and(waiting($subscription))->toBe(Version::isBefore('2025-09-30.clover') ? [-400, 800] : []);
});

it('starts a new period on the older API version when the interval changes', function () {
    $subscription = weekPlan();
    $yearly = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 36500, 'recurring' => ['interval' => 'year'], 'product_data' => ['name' => 'Yearly']])->id;
    $changed = stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'price' => $yearly]]]);

    if (Version::isBefore('2025-09-30.clover')) {
        expect($changed->latest_invoice)->not->toBe($subscription->latest_invoice)
            ->and(array_column(linesOf(invoiceOf($changed)), 0))->toBe([-700, 36500])
            ->and(paymentOf($changed)->amount)->toBe(35800);
    } else {
        expect($changed->latest_invoice)->toBe($subscription->latest_invoice)
            ->and(waiting($changed))->toBe([-700, 36500]);
    }
    expect(periodOf($changed)[1] - periodOf($changed)[0])->toBeGreaterThanOrEqual(365 * DAY);
});

it('leaves the subscription past due when the difference is declined', function () {
    $subscription = weekPlan();
    changeCard($subscription, BROKEN);
    $changed = changeItem($subscription, ['price' => weekly(1400)], NOW);

    expect($changed->status)->toBe('past_due')
        ->and($changed->items->data[0]->price->unit_amount)->toBe(1400)
        ->and(progress(invoiceOf($changed)))->toBe(['open', true, 1, true, true])
        ->and(paymentOf($changed)->last_payment_error->code)->toBe('card_declined');
});

it('changes nothing when the difference is declined and the application asked for that', function () {
    $subscription = weekPlan();
    changeCard($subscription, BROKEN);
    $error = null;
    $events = listenTo(function () use ($subscription, &$error) {
        $error = thrownBy(fn () => stripe()->subscriptions->update($subscription->id, NOW + ['payment_behavior' => 'error_if_incomplete', 'items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 2]]]));
    });

    expect($error)->toBeInstanceOf(CardException::class)
        ->and($error->getDeclineCode())->toBe('generic_decline')
        ->and(again($subscription)->toArray())->toBe(again($subscription)->toArray())
        ->and(again($subscription)->items->data[0]->quantity)->toBe(1)
        ->and(again($subscription)->status)->toBe('active')
        ->and(again($subscription)->latest_invoice)->toBe($subscription->latest_invoice)
        ->and(waiting($subscription))->toBe([])
        ->and($events)->toBe(['payment_intent.created', 'charge.failed', 'payment_intent.payment_failed', 'payment_intent.canceled']);
});

it('waits for the customer to authenticate the difference', function () {
    $subscription = weekPlan();
    changeCard($subscription, 'pm_card_authenticationRequired');
    $changed = changeItem($subscription, ['price' => weekly(1400)], NOW);

    expect($changed->status)->toBe('past_due')
        ->and(paymentOf($changed)->status)->toBe('requires_action');

    $this->fake->browser(paymentOf($changed)->id)->completesAuthentication();

    expect(again($subscription)->status)->toBe('active')
        ->and(invoiceOf(again($subscription))->status)->toBe('paid');
});

it('leaves the difference to the browser with default_incomplete', function () {
    $changed = changeItem(weekPlan(), ['price' => weekly(1400)], NOW + ['payment_behavior' => 'default_incomplete']);

    expect($changed->status)->toBe('past_due')
        ->and(progress(invoiceOf($changed)))->toBe(['open', false, 0, false, false])
        ->and(paymentOf($changed)->status)->toBe('requires_confirmation');
});

it('refuses to take the difference without a card', function () {
    $subscription = weekPlan();
    stripe()->paymentMethods->detach(stripe()->customers->retrieve($subscription->customer)->invoice_settings->default_payment_method);

    expect(thrownBy(fn () => changeItem($subscription, ['quantity' => 2], NOW))->getError()->code)->toBe('resource_missing')
        ->and(again($subscription)->items->data[0]->quantity)->toBe(1);
});

it('adds and removes items', function () {
    $subscription = weekPlan();
    $added = stripe()->subscriptions->update($subscription->id, ['items' => [['price' => weekly(100), 'quantity' => 2, 'metadata' => ['a' => 'b']]]]);
    $removed = stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'deleted' => true]]]);

    expect($added->items->data)->toHaveCount(2)
        ->and($added->items->data[1]->metadata->toArray())->toBe(['a' => 'b'])
        ->and($removed->items->data)->toHaveCount(1)
        ->and($removed->items->data[0]->quantity)->toBe(2)
        ->and(waiting($subscription))->toBe([-700, 200]);
});

it('refuses items that Stripe refuses', function (callable $items, ?string $param, int $status = 400) {
    $subscription = weekPlan();
    $error = thrownBy(fn () => stripe()->subscriptions->update($subscription->id, ['items' => $items($subscription->items->data[0]->id, $subscription->items->data[0]->price->id)]));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getHttpStatus())->toBe($status)
        ->and($error->getError()->param)->toBe($param)
        ->and(again($subscription)->toArray())->toEqual($subscription->toArray());
})->with([
    'the last one removed' => [fn ($id) => [['id' => $id, 'deleted' => true]], null],
    'an unknown item' => [fn () => [['id' => 'si_unknown', 'quantity' => 2]], null],
    'the same price again' => [fn ($id, $price) => [['price' => $price]], 'plan'],
    'an unknown price' => [fn ($id) => [['id' => $id, 'price' => 'price_unknown']], 'items[0][price]'],
    'another currency' => [fn ($id) => [['id' => $id, 'price' => monthly(currency: 'usd')]], 'items[0][price]'],
    'no price' => [fn () => [['quantity' => 2]], null],
    'a negative quantity' => [fn ($id) => [['id' => $id, 'quantity' => -1]], 'items[0][quantity]'],
]);

it('refuses a time outside the period', function (int $days) {
    $subscription = weekPlan();
    $error = thrownBy(fn () => stripe()->subscriptions->update($subscription->id, [
        'items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 2]],
        'proration_date' => periodOf($subscription)[0] + $days * DAY,
    ]));

    expect($error->getError()->param)->toBe('proration_date');
})->with([-1, 8]);

it('keeps the trial when the plan changes', function () {
    $subscription = weekPlan(extra: ['trial_period_days' => 14]);
    $changed = stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'price' => weekly(1400)]]]);

    expect($changed->status)->toBe('trialing')
        ->and($changed->trial_end)->toBe($subscription->trial_end)
        ->and(waiting($changed))->toBe([])
        ->and($changed->latest_invoice === $subscription->latest_invoice)->toBe(Version::isBefore('2025-09-30.clover'))
        ->and(invoiceOf($changed)->total)->toBe(0);
});

it('ends a trial at once', function () {
    $subscription = weekPlan(extra: ['trial_period_days' => 14]);
    $changed = stripe()->subscriptions->update($subscription->id, ['trial_end' => 'now']);

    expect($changed->status)->toBe('active')
        ->and(invoiceOf($changed)->total)->toBe(700)
        ->and(invoiceOf($changed)->billing_reason)->toBe('subscription_update')
        ->and(periodOf($changed)[1] - periodOf($changed)[0])->toBe(7 * DAY)
        ->and($changed->trial_end)->toBe(periodOf($changed)[0]);
});

it('gives a longer trial', function () {
    $subscription = weekPlan(extra: ['trial_period_days' => 14]);
    $end = $subscription->trial_end + 5 * DAY;
    $changed = stripe()->subscriptions->update($subscription->id, ['trial_end' => $end]);

    expect([$changed->status, $changed->trial_end, $changed->billing_cycle_anchor, periodOf($changed)[1]])->toBe(['trialing', $end, $end, $end]);
    $this->fake->subscription($subscription->id)->trialEnds();
    expect(periodOf(again($subscription)))->toBe([$end, $end + 7 * DAY]);
});

it('credits the unused time of a cancelled subscription', function () {
    $subscription = weekPlan();
    stripe()->subscriptions->cancel($subscription->id, ['prorate' => true]);

    expect(waiting($subscription))->toBe([-700]);
});

it('makes a last invoice for a cancelled subscription', function () {
    $subscription = weekPlan();
    $canceled = stripe()->subscriptions->cancel($subscription->id, ['prorate' => true, 'invoice_now' => true]);
    $invoice = invoiceOf($canceled);

    expect([$canceled->status, $invoice->status, $invoice->total, $invoice->billing_reason])->toBe(['canceled', 'draft', -700, 'subscription_cycle']);
});

it('changes items through their own endpoints', function () {
    $subscription = weekPlan();
    $item = stripe()->subscriptionItems->create(['subscription' => $subscription->id, 'price' => weekly(100), 'quantity' => 2]);
    $updated = stripe()->subscriptionItems->update($item->id, ['quantity' => 3, 'metadata' => ['a' => 'b']]);
    $deleted = stripe()->subscriptionItems->delete($subscription->items->data[0]->id);

    expect([$item->object, $item->quantity, $item->subscription])->toBe(['subscription_item', 2, $subscription->id])
        ->and($updated->quantity)->toBe(3)
        ->and(stripe()->subscriptionItems->retrieve($item->id)->metadata->toArray())->toBe(['a' => 'b'])
        ->and([$deleted->id, $deleted->isDeleted()])->toBe([$subscription->items->data[0]->id, true])
        ->and(array_column(stripe()->subscriptionItems->all(['subscription' => $subscription->id])->data, 'id'))->toBe([$item->id])
        ->and(waiting($subscription))->toBe([-700, -200, 300, 200]);
});

it('names what is wrong with a request about an item', function (callable $call, int $status, ?string $param) {
    $error = thrownBy(fn () => $call(weekPlan()));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and([$error->getHttpStatus(), $error->getError()->param])->toBe([$status, $param]);
})->with([
    'unknown' => [fn () => stripe()->subscriptionItems->retrieve('si_unknown'), 404, null],
    'the last one' => [fn ($subscription) => stripe()->subscriptionItems->delete($subscription->items->data[0]->id), 400, null],
    'a list of nothing' => [fn () => stripe()->subscriptionItems->all([]), 400, 'subscription'],
    'no subscription' => [fn () => stripe()->subscriptionItems->create(['price' => weekly()]), 400, 'subscription'],
    'no price' => [fn ($subscription) => stripe()->subscriptionItems->create(['subscription' => $subscription->id]), 400, null],
]);

const UNTIL_PAID = NOW + ['payment_behavior' => 'pending_if_incomplete'];

/** A subscription to two of something, whose payment failed. It waits for that. */
function upgradeThatWaits(string $card = BROKEN): Subscription
{
    $subscription = weekPlan();
    changeCard($subscription, $card);

    return stripe()->subscriptions->update($subscription->id, UNTIL_PAID + ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 2]]]);
}

// https://docs.stripe.com/billing/subscriptions/pending-updates Checked in Stripe test mode on 2026-12-28.
it('keeps the old plan until an upgrade is paid', function (string $card) {
    $waits = upgradeThatWaits($card);

    expect($waits->status)->toBe('active')
        ->and($waits->items->data[0]->quantity)->toBe(1)
        ->and($waits->pending_update->subscription_items[0]->quantity)->toBe(2)
        ->and($waits->pending_update->expires_at)->toBeGreaterThan(time() + 22 * HOUR);

    changeCard($waits, 'pm_card_visa');
    stripe()->invoices->pay($waits->latest_invoice);
    $paid = stripe()->subscriptions->retrieve($waits->id);

    expect($paid->items->data[0]->quantity)->toBe(2)
        ->and($paid->pending_update)->toBeNull()
        ->and(eventTypes())->toContain('customer.subscription.pending_update_applied');
})->with([BROKEN, 'pm_card_authenticationRequired']);

// Checked in Stripe test mode on 2026-12-28.
it('gives up an upgrade that is not paid', function (Closure $giveUp, int $quantity) {
    $waits = upgradeThatWaits();
    $giveUp($waits, $this->fake);
    $now = stripe()->subscriptions->retrieve($waits->id);

    expect($now->pending_update)->toBeNull()
        ->and($now->items->data[0]->quantity)->toBe($quantity)
        ->and(stripe()->invoices->retrieve($waits->latest_invoice)->status)->toBe('void')
        ->and(eventTypes())->toContain('customer.subscription.pending_update_expired');
})->with([
    'after 23 hours' => [fn ($waits, $fake) => $fake->subscription($waits->id)->expires(), 1],
    'when its invoice is voided' => [fn ($waits) => stripe()->invoices->voidInvoice($waits->latest_invoice), 1],
    'when the subscription is cancelled' => [fn ($waits) => stripe()->subscriptions->cancel($waits->id), 1],
    'when another change comes' => [fn ($waits) => stripe()->subscriptions->update($waits->id, ['proration_behavior' => 'none', 'items' => [['id' => $waits->items->data[0]->id, 'quantity' => 3]]]), 3],
]);

// Checked in Stripe test mode on 2026-12-28.
it('refuses what an upgrade cannot wait with', function (array $more) {
    $subscription = weekPlan();

    expect(thrownBy(fn () => stripe()->subscriptions->update($subscription->id, UNTIL_PAID + $more))->getStripeParam())->toBe('payment_behavior');
})->with([[['description' => 'Pro']], [['default_payment_method' => '']]]);

// Checked in Stripe test mode on 2026-12-30.
it('lets metadata wait for the payment too', function () {
    $subscription = weekPlan();
    changeCard($subscription, BROKEN);

    $changed = stripe()->subscriptions->update($subscription->id, UNTIL_PAID + ['metadata' => ['a' => 'b'], 'items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 2]]]);
    expect([$changed->metadata->toArray(), $changed->pending_update->toArray()['metadata'] ?? null])->toBe([[], Version::isBefore('2026-06-24.dahlia') ? null : ['a' => 'b']]);

    changeCard($subscription, 'pm_card_visa');
    stripe()->invoices->pay($changed->latest_invoice);
    expect(again($subscription)->metadata->toArray())->toBe(['a' => 'b']);
});

// https://docs.stripe.com/billing/subscriptions/prorations#credit-prorations and https://docs.stripe.com/billing/subscriptions/pending-updates
it('gives back what an upgrade cost that had to wait for its payment', function (int $off, array $amounts) {
    $coupon = $off === 0 ? null : stripe()->coupons->create(['percent_off' => $off, 'duration' => 'forever'])->id;
    $subscription = weekPlan(extra: $coupon === null ? [] : (Version::isBefore('2025-03-31.basil') ? ['coupon' => $coupon] : ['discounts' => [['coupon' => $coupon]]]));
    changeCard($subscription, BROKEN);
    $waits = stripe()->subscriptions->update($subscription->id, UNTIL_PAID + ['billing_cycle_anchor' => Version::isBefore('2026-09-30.endive') ? 'now' : ['type' => 'now'], 'items' => [['id' => $subscription->items->data[0]->id, 'price' => weekly(1400)]]]);
    changeCard($waits, 'pm_card_visa');
    stripe()->invoices->pay($waits->latest_invoice);

    changeItem(again($subscription), ['price' => weekly(700)]);

    // Four of the seven days are left. "Stripe uses the subscription's discounted price, not the original price."
    expect(waiting($subscription))->toEqualCanonicalizing($amounts);
})->with(['in full' => [0, [-800, 400]], 'with a coupon' => [50, [-400, 200]]]);

// https://docs.stripe.com/api/events/types#event_types-customer.subscription.trial_will_end "immediately when a trial is ended early (for example, with trial_end=now)"
it('says that a trial ends when it ends at once', function (array $change, bool $ends) {
    $subscription = weekPlan(extra: ['trial_period_days' => 14]);
    $change = $change === [] ? ['trial_end' => $subscription->trial_end + DAY] : $change;

    expect(in_array('customer.subscription.trial_will_end', listenTo(fn () => stripe()->subscriptions->update($subscription->id, $change)), true))->toBe($ends);
})->with(['now' => [['trial_end' => 'now'], true], 'later' => [[], false]]);
