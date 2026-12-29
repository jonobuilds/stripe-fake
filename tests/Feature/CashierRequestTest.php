<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Contract\PlanStories;
use JonoBuilds\StripeFake\Tests\Time;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
use Stripe\Subscription;

// What Laravel Cashier 16 sends, without Cashier itself.

beforeEach(function () {
    Time::$frozenAt = time(); // The shares of a month are counted in seconds.
    $this->fake = StripeFake::install();
});

afterEach(function () {
    Time::$frozenAt = null;
});

/** Cashier 16 asks for the classic billing mode where the API version has a choice. */
function subscribeWithCashier(array $extra = []): Subscription
{
    return subscribe(extra: $extra + (Version::isBefore('2025-06-30.basil') ? [] : ['billing_mode' => ['type' => 'classic']]));
}

// Stripe takes and shows this quantity, although its specification does not have it. Checked in Stripe test mode on 2026-12-29.
it('changes the quantity of a subscription itself', function () {
    $subscription = subscribeWithCashier();
    expect($subscription->quantity)->toBe(1);

    $changed = stripe()->subscriptions->update($subscription->id, ['quantity' => 3, 'proration_behavior' => 'create_prorations', 'payment_behavior' => 'default_incomplete', 'expand' => ['latest_invoice']]);

    expect([$changed->quantity, $changed->items->data[0]->quantity, count(stripe()->invoiceItems->all(['customer' => $subscription->customer, 'pending' => true])->data)])->toBe([3, 3, 2]);
});

it('shows no quantity for a subscription with several items, and takes none', function () {
    $subscription = subscribeWithCashier(['items' => [['price' => monthly()], ['price' => monthly(500), 'quantity' => 2]]]);

    $error = thrownBy(fn () => stripe()->subscriptions->update($subscription->id, ['quantity' => 3]));

    expect($subscription->quantity)->toBeNull()
        ->and($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getError()->param ?? null)->toBeNull();
});

it('refuses a quantity that is none, or that comes with items', function (array $params, ?string $code, ?string $param) {
    $subscription = subscribeWithCashier();
    $items = isset($params['items']) ? ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 2]]] : [];

    $error = thrownBy(fn () => stripe()->subscriptions->update($subscription->id, $items + $params));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and([$error->getStripeCode(), $error->getError()->param ?? null])->toBe([$code, $param])
        ->and(again($subscription)->quantity)->toBe(1);
})->with([
    'negative' => [['quantity' => -1], null, 'quantity'],
    'a word' => [['quantity' => 'many'], 'parameter_invalid_integer', 'quantity'],
    'with items' => [['quantity' => 2, 'items' => []], null, null],
]);

/** @return array{Subscription, float} A subscription for 10.00 a month of which ten days have gone by, and the share of the month that is left. */
function tenDaysIn(array $extra = []): array
{
    $subscription = subscribeWithCashier($extra);
    test()->fake->subscription($subscription->id)->daysPass(10);
    [$start, $end] = periodOf($subscription);

    return [$subscription, ($end - $start - 10 * DAY) / ($end - $start)];
}

/** @return list<int>|string|null What the lines of a preview cost, or the code of the error. */
function linesOfEnd(Subscription $subscription, array $change): array|string|null
{
    try {
        return array_column(PlanStories::preview(stripe(), ['subscription' => $subscription->id], $change)->lines->data, 'amount');
    } catch (InvalidRequestException $e) {
        return $e->getStripeCode();
    }
}

// https://docs.stripe.com/api/invoices/create_preview#create_create_preview-subscription_details-cancel_at_period_end
it('previews what a subscription costs when it ends or goes on', function (array $change, Closure $lines) {
    [$subscription, $left] = tenDaysIn();
    $part = fn (float $share): int => (int) round(1000 * $share);

    expect(linesOfEnd($subscription, array_map(fn (mixed $value): mixed => $value instanceof Closure ? $value($subscription) : $value, $change)))->toBe($lines($part, $left, periodOf($subscription)[1] - periodOf($subscription)[0]))
        ->and(again($subscription)->cancel_at_period_end)->toBeFalse()
        ->and(again($subscription)->status)->toBe('active');
})->with([
    'with its period' => [['cancel_at_period_end' => true], fn () => 'invoice_upcoming_none'],
    'not at all' => [['cancel_at_period_end' => false], fn () => [1000]],
    'on a day' => [['cancel_at' => fn (Subscription $of): int => periodOf($of)[1] - 5 * DAY], fn (Closure $part, float $left, int $length): array => [-$part(5 * DAY / $length)]],
    'on a day without prorations' => [['cancel_at' => fn (Subscription $of): int => periodOf($of)[1] - 5 * DAY, 'proration_behavior' => 'none'], fn () => 'invoice_upcoming_none'],
    'now' => [['cancel_now' => true], fn (Closure $part, float $left): array => [-$part($left)]],
    'now without prorations' => [['cancel_now' => true, 'proration_behavior' => 'none'], fn () => 'invoice_upcoming_none'],
    'not now' => [['cancel_now' => false], fn () => [1000]],
]);

it('previews a change of the plan together with its end', function () {
    [$subscription, $left] = tenDaysIn();
    $items = ['items' => [['id' => $subscription->items->data[0]->id, 'price' => monthly(2000)]]];
    $prorations = [-(int) round(1000 * $left), (int) round(2000 * $left)];

    $goesOn = linesOfEnd($subscription, ['cancel_at_period_end' => false] + $items);
    $ends = linesOfEnd($subscription, ['cancel_at_period_end' => true] + $items);
    sort($goesOn);
    sort($ends);

    expect($goesOn)->toBe([...$prorations, 2000])->and($ends)->toBe($prorations);
});

// Checked in Stripe test mode with 2025-06-30.basil and 2026-12-16.endive in both billing modes on 2026-12-29.
it('previews the usage of the last period', function (string $type) {
    $metered = usagePrice();
    $subscription = subscribe(extra: ['items' => [['price' => monthly()], ['price' => $metered]], 'billing_mode' => ['type' => $type]]);
    $event = stripe()->billing->meters->all()->data[0]->event_name;
    stripe()->billing->meterEvents->create(['event_name' => $event, 'payload' => ['stripe_customer_id' => $subscription->customer, 'value' => '10']]);

    expect(linesOfEnd($subscription, ['cancel_now' => true]))->toBe([-1000, 50])
        ->and(linesOfEnd($subscription, ['cancel_now' => true, 'proration_behavior' => 'none']))->toBe([50])
        ->and(linesOfEnd($subscription, ['cancel_at_period_end' => true]))->toBe([50]);
})->with(['classic', 'flexible'])->skip(fn (): bool => Version::isBefore('2025-06-30.basil'), 'This API version has no billing modes.');

it('refuses a preview that ends a subscription in two ways, too late or with other items', function (array $change, string $param) {
    [$subscription] = tenDaysIn();

    $change = array_map(fn (mixed $value): mixed => $value instanceof Closure ? $value() : $value, $change);
    $error = thrownBy(fn () => PlanStories::preview(stripe(), ['subscription' => $subscription->id], $change));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getError()->param)->toBe(Version::isBefore('2025-03-31.basil') ? "subscription_{$param}" : "subscription_details[{$param}]");
})->with([
    'two ways' => [['cancel_at' => 2_000_000_000, 'cancel_at_period_end' => true], 'cancel_at'],
    'too late' => [['cancel_at' => 1_600_000_000], 'cancel_at'],
    'other items' => [['cancel_now' => true, 'items' => fn (): array => [['price' => monthly()]]], 'cancel_now'],
]);

// https://docs.stripe.com/billing/subscriptions/trials Cashier's extendTrial() does this.
it('starts a trial in a period that was paid', function (array $extra, bool $isCredited) {
    [$subscription, $left] = tenDaysIn();
    $end = periodOf($subscription)[0] + 15 * DAY;
    $events = count($this->fake->events());

    $changed = stripe()->subscriptions->update($subscription->id, ['trial_end' => $end] + $extra);
    $invoice = invoiceOf($changed);
    $credit = $isCredited ? (int) round(1000 * $left) : 0;

    expect([$changed->status, $changed->trial_start, $changed->trial_end, $changed->billing_cycle_anchor, periodOf($changed)])
        ->toBe(['trialing', $end - 5 * DAY, $end, $end, [$end - 5 * DAY, $end]])
        ->and([$invoice->billing_reason, $invoice->status, $invoice->total])->toBe(['subscription_update', 'paid', -$credit])
        ->and(stripe()->customers->retrieve($subscription->customer)->balance)->toBe(-$credit)
        ->and(sentAfter($events))->toContain('customer.subscription.updated')->not->toContain('customer.subscription.trial_will_end');

    $this->fake->subscription($subscription->id)->trialEnds();
    $renewed = again($subscription);

    expect([$renewed->status, invoiceOf($renewed)->amount_paid, invoiceOf($renewed)->billing_reason])->toBe(['active', 1000 - $credit, 'subscription_cycle']);
})->with([
    'with a credit' => [[], true],
    'invoiced at once' => [['proration_behavior' => 'always_invoice'], true],
    'without a credit' => [['proration_behavior' => 'none'], false],
]);

it('ends a trial that started in a paid period', function () {
    [$subscription, $left] = tenDaysIn();
    stripe()->subscriptions->update($subscription->id, ['trial_end' => periodOf($subscription)[0] + 15 * DAY]);

    $ended = stripe()->subscriptions->update($subscription->id, ['trial_end' => 'now']);

    expect([$ended->status, invoiceOf($ended)->amount_paid])->toBe(['active', 1000 - (int) round(1000 * $left)]);
});

// Cashier sends trial_end=now with every change outside a trial.
it('waits for the payment of a change that also ends no trial', function () {
    $subscription = subscribeWithCashier();
    changeCard($subscription, 'pm_card_chargeCustomerFail');

    $changed = stripe()->subscriptions->update($subscription->id, [
        'items' => [['id' => $subscription->items->data[0]->id, 'price' => monthly(5000)]],
        'payment_behavior' => 'pending_if_incomplete', 'proration_behavior' => 'always_invoice', 'trial_end' => 'now',
    ]);

    expect($changed->status)->toBe('active')
        ->and($changed->pending_update->trial_end)->toBeInt()
        ->and($changed->items->data[0]->price->unit_amount)->toBe(1000);
});

it('refuses a quantity of its own in a change that waits for its payment', function () {
    $subscription = subscribeWithCashier();

    $error = thrownBy(fn () => stripe()->subscriptions->update($subscription->id, ['quantity' => 2, 'payment_behavior' => 'pending_if_incomplete']));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)->and($error->getError()->param)->toBe('payment_behavior');
});

it('goes on with the same period after a quantity of none', function () {
    $subscription = subscribeWithCashier();
    stripe()->subscriptions->update($subscription->id, ['quantity' => 0, 'proration_behavior' => 'none']);
    $this->fake->subscription($subscription->id)->daysPass(10);

    $changed = stripe()->subscriptions->update($subscription->id, ['quantity' => 3]);

    expect($changed->billing_cycle_anchor)->toBe($subscription->billing_cycle_anchor)->and($changed->latest_invoice)->toBe($subscription->latest_invoice);
});

it('takes a metered price away with its usage', function () {
    $metered = usagePrice();
    $subscription = subscribeWithCashier(['items' => [['price' => monthly()], ['price' => $metered], ['price' => usagePrice(7)]]]);
    [$fixed, $first, $second] = array_column($subscription->items->data, 'id');

    $refused = array_map(fn (array $item): Throwable => thrownBy(fn () => stripe()->subscriptions->update($subscription->id, ['items' => [$item + ['clear_usage' => true]]])), [['id' => $fixed, 'deleted' => true], ['id' => $first]]);
    $changed = stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $first, 'deleted' => true, 'clear_usage' => true]]]);
    stripe()->subscriptionItems->delete($second, ['clear_usage' => true]);

    expect($refused)->each->toBeInstanceOf(InvalidRequestException::class)
        ->and(array_column($changed->items->data, 'id'))->toBe([$fixed, $second])
        ->and(array_column(again($subscription)->items->data, 'id'))->toBe([$fixed])
        ->and(stripe()->invoiceItems->all(['customer' => $subscription->customer, 'pending' => true])->data)->toBe([]);
});

// Cashier reads its previews again by their ID. Checked in Stripe test mode on 2026-12-29.
it('reads a preview again, as it was', function () {
    $subscription = subscribeWithCashier();
    $preview = stripe()->invoices->createPreview(['subscription' => $subscription->id]);
    $new = stripe()->invoices->createPreview(['customer' => $subscription->customer, 'subscription_details' => ['items' => [['price' => monthly(700)]]]]);
    stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 4]], 'metadata' => ['size' => 'large']]);
    stripe()->customers->update($subscription->customer, ['name' => 'Alex']);
    stripe()->subscriptions->cancel($subscription->id);

    expect($preview->id)->toStartWith('upcoming_in_')
        ->and([$preview->auto_advance, $preview->lines->data[0]->invoice, $preview->lines->url])->toBe([true, $preview->id, "/v1/invoices/{$preview->id}/lines"])
        ->and(stripe()->invoices->retrieve($preview->id, ['expand' => ['discounts', ...(Version::isBefore('2025-03-31.basil') ? [] : ['payments']), 'lines.data.discounts']])->toArray())->toEqual($preview->toArray() + (Version::isBefore('2025-03-31.basil') ? [] : ['payments' => ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/invoices/payments']]))
        ->and(stripe()->invoices->allLines($preview->id)->toArray()['data'])->toEqual($preview->lines->toArray()['data'])
        ->and(stripe()->invoices->retrieve($new->id)->total)->toBe(700)
        ->and(array_column(stripe()->invoices->all(['customer' => $subscription->customer])->data, 'id'))->not->toContain($preview->id);
})->skip(fn () => ! Version::has('Invoice', 'createPreview'), 'There is no such endpoint in this version.');

it('does nothing with a preview but read and delete it', function () {
    $invoices = stripe()->invoices;
    $id = $invoices->createPreview(['subscription' => subscribeWithCashier()->id])->id;
    $calls = [
        'id' => [fn () => $invoices->update($id, ['description' => 'x']), fn () => $invoices->finalizeInvoice($id), fn () => $invoices->pay($id), fn () => $invoices->pay('upcoming_in_unknown')],
        'invoice' => [fn () => $invoices->sendInvoice($id)],
        '' => [fn () => $invoices->voidInvoice($id), fn () => $invoices->markUncollectible($id)],
    ];
    foreach ($calls as $param => $all) {
        foreach ($all as $call) {
            $error = thrownBy($call);
            expect($error)->toBeInstanceOf(InvalidRequestException::class)->and([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()->param ?? ''])->toBe([400, null, $param]);
        }
    }

    expect($invoices->delete($id)->toArray())->toBe(['id' => $id, 'object' => 'invoice', 'deleted' => true])
        ->and(thrownBy(fn () => $invoices->retrieve($id))->getHttpStatus())->toBe(404)
        ->and(thrownBy(fn () => $invoices->delete($id))->getHttpStatus())->toBe(404);
})->skip(fn () => ! Version::has('Invoice', 'createPreview'), 'There is no such endpoint in this version.');

/** A price that a meter bills, or reported usage before there were meters for it. */
function usagePrice(int $amount = 5): string
{
    $hasMeter = ! Version::isBefore('2025-03-31.basil');
    $id = $hasMeter ? stripe()->billing->meters->create(['display_name' => 'Calls', 'event_name' => 'calls_'.bin2hex(random_bytes(3)), 'default_aggregation' => ['formula' => 'sum']])->id : null;

    return stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => $amount, 'recurring' => ['interval' => 'month', 'usage_type' => 'metered'] + ($id === null ? [] : ['meter' => $id]), 'product_data' => ['name' => 'Calls']])->id;
}
