<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
use Stripe\Subscription;

// What an incomplete subscription does was compared with Stripe test mode on 2026-12-29, in tests/Contract/UnpaidStories.php.
// An unpaid one needs a setting of the account, so that follows https://docs.stripe.com/billing/subscriptions/overview#subscription-statuses.

beforeEach(function () {
    $this->fake = StripeFake::install();
});

function neverPaid(): Subscription
{
    return subscribe(extra: ['payment_behavior' => 'default_incomplete']);
}

/** Stripe has stopped trying to collect its second invoice. */
function givenUpAsUnpaid(): Subscription
{
    $subscription = subscribe();
    changeCard($subscription, BROKEN);
    test()->fake->subscription($subscription->id)->renews();
    test()->fake->subscription($subscription->id)->stopsRetrying('unpaid');
    changeCard($subscription, 'pm_card_visa');

    return again($subscription);
}

/** @param  array<string, mixed>  $extra */
function changePrice(Subscription $subscription, int $amount, array $extra = []): Subscription
{
    return stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'price' => monthly($amount)]]] + $extra);
}

it('refuses what would bill a subscription that was never paid, and changes nothing', function (Closure $change) {
    $subscription = neverPaid();
    $before = count($this->fake->events());

    $error = thrownBy(fn () => $change($subscription));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getHttpStatus())->toBe(400)
        ->and($error->getStripeCode())->toBeNull()
        ->and($error->getError()->param ?? null)->toBeNull()
        ->and($error->getMessage())->toContain('first payment')
        ->and(again($subscription)->toArray())->toBe($subscription->toArray())
        ->and(array_diff(sentAfter($before), ['price.created', 'product.created', 'plan.created']))->toBe([]);
})->with([
    'another price' => [fn (Subscription $subscription) => changePrice($subscription, 2000, ['metadata' => ['a' => 'b']])],
    'at once' => [fn (Subscription $subscription) => changePrice($subscription, 2000, ['proration_behavior' => 'always_invoice'])],
    'only when it is paid' => [fn (Subscription $subscription) => changePrice($subscription, 2000, ['payment_behavior' => 'pending_if_incomplete'])],
    'a trial' => [fn (Subscription $subscription) => stripe()->subscriptions->update($subscription->id, ['trial_end' => time() + DAY])],
    'an end on a day' => [fn (Subscription $subscription) => stripe()->subscriptions->update($subscription->id, ['cancel_at' => time() + DAY])],
    'its item' => [fn (Subscription $subscription) => stripe()->subscriptionItems->update($subscription->items->data[0]->id, ['quantity' => 2])],
    'another item' => [fn (Subscription $subscription) => stripe()->subscriptionItems->create(['subscription' => $subscription->id, 'price' => monthly()])],
]);

it('takes another price without proration before the first payment, which stays the same', function () {
    $subscription = neverPaid();

    $changed = changePrice($subscription, 2000, ['proration_behavior' => 'none']);
    $this->fake->browser(paymentOf($subscription)->id)->pays();
    $paid = invoiceOf($changed)->amount_paid;
    $this->fake->subscription($subscription->id)->renews();

    expect($changed->status)->toBe('incomplete')
        ->and($changed->items->data[0]->price->unit_amount)->toBe(2000)
        ->and($changed->latest_invoice)->toBe($subscription->latest_invoice)
        ->and($paid)->toBe(1000)
        ->and(again($subscription)->status)->toBe('active')
        ->and(invoiceOf(again($subscription))->amount_paid)->toBe(2000);
});

it('says that a subscription that expired is not there to resume', function () {
    $subscription = neverPaid();
    $this->fake->subscription($subscription->id)->expires();

    $error = thrownBy(fn () => stripe()->subscriptions->resume($subscription->id));

    expect($error->getHttpStatus())->toBe(404)
        ->and($error->getStripeCode())->toBe('resource_missing');
})->skip(fn () => ! Version::has('Subscription', 'resume'), 'This release cannot resume a subscription.');

it('still says that a subscription was set to end when it expires or is cancelled before its first payment', function (Closure $end) {
    $subscription = neverPaid();
    stripe()->subscriptions->update($subscription->id, ['cancel_at_period_end' => true]);

    $end($subscription->id);

    expect(again($subscription)->status)->toBe('incomplete_expired')
        ->and(again($subscription)->cancel_at_period_end)->toBeTrue();
})->with([
    'expires' => [fn (string $id) => test()->fake->subscription($id)->expires()],
    'cancelled' => [fn (string $id) => stripe()->subscriptions->cancel($id)],
]);

it('calls a customer delinquent whose card is declined for the first invoice', function () {
    $subscription = subscribe(null, ['payment_behavior' => 'default_incomplete']);
    $broken = savedCard($subscription->customer, BROKEN);

    $error = thrownBy(fn () => stripe()->invoices->pay($subscription->latest_invoice, ['payment_method' => $broken]));

    expect($error->getStripeCode())->toBe('card_declined')
        ->and(again($subscription)->status)->toBe('incomplete')
        ->and(stripe()->customers->retrieve($subscription->customer)->delinquent)->toBeTrue();
});

it('lets the cost of a change wait for the next invoice of an unpaid subscription', function () {
    $subscription = givenUpAsUnpaid();

    $changed = changePrice($subscription, 3000);
    $waiting = array_sum(array_column(stripe()->invoiceItems->all(['customer' => $subscription->customer, 'pending' => true])->data, 'amount'));
    $this->fake->subscription($subscription->id)->renews();
    $invoice = invoiceOf(again($subscription));

    expect($changed->status)->toBe('unpaid')
        ->and($waiting)->toBeGreaterThan(1500)
        ->and($invoice->status)->toBe('draft')
        ->and($invoice->total)->toBe(3000 + $waiting)
        ->and(again($subscription)->status)->toBe('unpaid');
});

it('takes other changes of an unpaid subscription', function () {
    $subscription = givenUpAsUnpaid();

    $changed = changePrice($subscription, 3000, ['proration_behavior' => 'none', 'cancel_at_period_end' => true]);

    expect($changed->status)->toBe('unpaid')
        ->and($changed->items->data[0]->price->unit_amount)->toBe(3000)
        ->and(stripe()->invoiceItems->all(['customer' => $subscription->customer])->data)->toBe([])
        ->and($this->fake->subscription($subscription->id)->ends()->type)->toBe('customer.subscription.deleted')
        ->and(again($subscription)->status)->toBe('canceled');
});

it('names what Stripe does not document about an unpaid subscription', function () {
    $subscription = givenUpAsUnpaid();

    $error = thrownBy(fn () => changePrice($subscription, 3000, ['proration_behavior' => 'always_invoice', 'payment_behavior' => 'pending_if_incomplete']));
    StripeFake::finish();

    expect($error)->toBeInstanceOf(UnsupportedRequest::class)
        ->and($error->getMessage())->toContain('unpaid');
});

it('is active again when the draft that an unpaid subscription got is paid', function () {
    $subscription = givenUpAsUnpaid();
    $this->fake->subscription($subscription->id)->renews();
    $latest = again($subscription)->latest_invoice;

    stripe()->invoices->pay($subscription->latest_invoice);
    $older = again($subscription)->status;
    $paid = stripe()->invoices->pay($latest)->status;

    expect($older)->toBe('unpaid')
        ->and($paid)->toBe('paid')
        ->and(again($subscription)->status)->toBe('active');
});

// https://docs.stripe.com/billing/invoices/subscription#void-the-most-recent-invoice-of-a-subscription
it('stays unpaid when its latest invoice is voided and an older one is still open', function () {
    $subscription = givenUpAsUnpaid();
    $this->fake->subscription($subscription->id)->renews();
    $latest = again($subscription)->latest_invoice;
    stripe()->invoices->finalizeInvoice($latest);

    stripe()->invoices->voidInvoice($latest);
    $voided = again($subscription)->status;
    stripe()->invoices->pay($subscription->latest_invoice);

    expect($voided)->toBe('unpaid')
        ->and(again($subscription)->status)->toBe('active');
});

it('is active when the only invoice that an unpaid subscription owes is given up', function (string $how) {
    $subscription = givenUpAsUnpaid();

    stripe()->invoices->{$how}($subscription->latest_invoice);

    expect(again($subscription)->status)->toBe('active');
})->with(['voidInvoice', 'markUncollectible']);

it('leaves the last invoice of an unpaid subscription a draft', function () {
    $subscription = givenUpAsUnpaid();
    changePrice($subscription, 3000);
    stripe()->subscriptions->update($subscription->id, ['cancel_at_period_end' => true]);

    $this->fake->subscription($subscription->id)->ends();
    $invoice = invoiceOf(again($subscription));

    expect(again($subscription)->status)->toBe('canceled')
        ->and($invoice->status)->toBe('draft')
        ->and($invoice->total)->toBeGreaterThan(1500)
        ->and($invoice->amount_paid)->toBe(0);
});

it('is active when its latest invoice is voided and a paid one comes before the open one', function () {
    $subscription = givenUpAsUnpaid();
    $latest = [];
    foreach ([1, 2] as $_) {
        $this->fake->subscription($subscription->id)->renews();
        $latest[] = again($subscription)->latest_invoice;
    }
    stripe()->invoices->pay($latest[0]);
    stripe()->invoices->finalizeInvoice($latest[1]);

    stripe()->invoices->voidInvoice($latest[1]);

    expect(again($subscription)->status)->toBe('active');
});

it('changes the items of a paused subscription, and bills nothing', function () {
    $customer = stripe()->customers->create()->id;
    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]], 'trial_period_days' => 5, 'trial_settings' => ['end_behavior' => ['missing_payment_method' => 'pause']]]);
    $this->fake->subscription($subscription->id)->trialEnds();

    $status = again($subscription)->status;
    changePrice($subscription, 3000);
    $now = again($subscription);

    expect([$status, $now->status])->toBe(['paused', 'paused'])
        ->and($now->items->data[0]->price->unit_amount)->toBe(3000)
        ->and($now->latest_invoice)->toBe($subscription->latest_invoice);
});
