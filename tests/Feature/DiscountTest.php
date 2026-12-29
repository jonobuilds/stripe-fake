<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Invoice;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** @param  array<string, mixed>  $params */
function coupon(array $params): string
{
    return stripe()->coupons->create($params + ['duration' => 'forever'])->id;
}

/** How each API version gives a subscription a coupon or a promotion code. */
function reduced(string $id, string $kind = 'coupon'): array
{
    return Version::isBefore('2025-03-31.basil') ? [$kind => $id] : ['discounts' => [[$kind => $id]]];
}

/** @return list<int> What the first discount takes off each line. */
function takenOff(Invoice $invoice, int $discount = 0): array
{
    return array_map(fn ($line) => $line->discount_amounts[$discount]->amount, $invoice->lines->data);
}

// https://docs.stripe.com/billing/subscriptions/coupons#coupon-duration
it('takes a coupon off as many invoices as it lasts', function (array $coupon, array $totals) {
    $subscription = subscribe(extra: reduced(coupon($coupon)));
    $paid = [invoiceOf($subscription)->total];
    foreach (range(1, 3) as $month) {
        $this->fake->subscription($subscription->id)->renews();
        $paid[] = invoiceOf(stripe()->subscriptions->retrieve($subscription->id))->total;
    }

    expect($paid)->toBe($totals);
})->with([
    'once' => [['percent_off' => 25, 'duration' => 'once'], [750, 1000, 1000, 1000]],
    'two months' => [['percent_off' => 25, 'duration' => 'repeating', 'duration_in_months' => 2], [750, 750, 1000, 1000]],
    'for ever' => [['amount_off' => 100, 'currency' => 'gbp'], [900, 900, 900, 900]],
    'more than it costs' => [['amount_off' => 5000, 'currency' => 'gbp', 'duration' => 'once'], [0, 1000, 1000, 1000]],
]);

it('says who uses a coupon and how often it was used', function () {
    $coupon = coupon(['percent_off' => 25]);
    $code = stripe()->promotionCodes->create((Version::isBefore('2025-09-30.clover') ? ['coupon' => $coupon] : ['promotion' => ['type' => 'coupon', 'coupon' => $coupon]]) + ['code' => 'SPRING']);
    $subscription = subscribe(extra: reduced($code->id, 'promotion_code'));

    expect(stripe()->coupons->retrieve($coupon)->times_redeemed)->toBe(1)
        ->and(stripe()->promotionCodes->retrieve($code->id)->times_redeemed)->toBe(1);
    $discount = stripe()->subscriptions->retrieve($subscription->id, ['expand' => [Version::isBefore('2025-03-31.basil') ? 'discount' : 'discounts']]);
    $discount = Version::isBefore('2025-03-31.basil') ? $discount->discount : $discount->discounts[0];
    expect([$discount->customer, $discount->subscription, $discount->promotion_code])->toBe([$subscription->customer, $subscription->id, $code->id])
        ->and(contentOf('customer.discount.created')->id)->toBe($discount->id);

    $gone = stripe()->subscriptions->deleteDiscount($subscription->id);

    expect($gone->deleted)->toBeTrue()
        ->and(contentOf('customer.discount.deleted')->id)->toBe($discount->id)
        ->and(json_decode($this->fake->lastEvent('customer.subscription.updated')->payload, true)['data']['previous_attributes'])->toBe([])
        ->and(thrownBy(fn () => stripe()->subscriptions->deleteDiscount($subscription->id))->getHttpStatus())->toBe(404);
});

// Read from invoices in Stripe test mode on 2026-12-28. What rounding leaves goes to the lines that come later.
it('shares a discount over the lines', function (array $amounts, array $coupon, array $shares) {
    expect(takenOff(invoiced($amounts, ['discounts' => [['coupon' => coupon($coupon)]]])))->toBe($shares);
})->with([
    'an amount' => [[333, 333, 333], ['amount_off' => 100, 'currency' => 'gbp'], [33, 33, 34]],
    'a percentage' => [[167, 333, 500, 777], ['percent_off' => 33.3], [258, 167, 111, 56]],
    'small amounts' => [[5, 5, 5, 5, 5], ['percent_off' => 10], [0, 1, 0, 1, 1]],
    'not a credit' => [[167, 333, -100, 777], ['amount_off' => 100, 'currency' => 'gbp'], [60, 0, 26, 14]],
]);

it('takes one discount after the other', function () {
    $invoice = invoiced([167, 333, 777], ['discounts' => [['coupon' => coupon(['amount_off' => 100, 'currency' => 'gbp'])], ['coupon' => coupon(['percent_off' => 12.5])]]]);

    expect(takenOff($invoice))->toBe([60, 26, 14])
        ->and(takenOff($invoice, 1))->toBe([89, 38, 20])
        ->and([$invoice->subtotal, $invoice->total])->toBe([1277, 1030])
        ->and(array_map(fn ($one) => $one->amount, $invoice->total_discount_amounts))->toBe([100, 147]);
});

it('gives a discount to one item, or to the products of the coupon', function () {
    $item = invoiced([1000], ofItems: ['discounts' => [['coupon' => coupon(['percent_off' => 40])]]]);
    expect([$item->subtotal, $item->total, count($item->discounts), count($item->lines->data[0]->discounts)])->toBe([600, 600, 0, 1]);

    $mug = stripe()->products->create(['name' => 'Mug'])->id;
    $prices = array_map(fn (string $product) => stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 500, 'recurring' => ['interval' => 'month'], 'product' => $product])->id, [$mug, stripe()->products->create(['name' => 'Tea'])->id]);
    $subscription = stripe()->subscriptions->create(['customer' => $customer = customer(), 'default_payment_method' => savedCard($customer), 'items' => [['price' => $prices[0]], ['price' => $prices[1]]]] + reduced(coupon(['percent_off' => 50, 'applies_to' => ['products' => [$mug]]])));

    expect(takenOff(invoiceOf($subscription)))->toBe([250, 0]);
});

// https://docs.stripe.com/billing/subscriptions/prorations. Checked in Stripe test mode on 2026-12-28.
it('gives back what was paid after the discount when the plan changes', function (string $duration, array $lines) {
    $subscription = subscribe(extra: reduced(coupon(['percent_off' => 25, 'duration' => $duration])));
    $dearer = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 2000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Pro']])->id;
    $changed = stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'price' => $dearer]], 'proration_behavior' => 'always_invoice']);

    expect(array_map(fn ($line) => $line->amount, invoiceOf($changed)->lines->data))->toBe($lines);
})->with(['still there' => ['forever', [-750, 1500]], 'used up' => ['once', [-750, 2000]]]);

it('keeps a coupon for one invoice until the trial is over', function () {
    $subscription = subscribe(extra: ['trial_period_days' => 14] + reduced(coupon(['percent_off' => 50, 'duration' => 'once'])));
    expect(invoiceOf($subscription)->total)->toBe(0);

    $this->fake->subscription($subscription->id)->trialEnds();
    expect(invoiceOf(stripe()->subscriptions->retrieve($subscription->id))->total)->toBe(500);
});

it('needs no payment when a coupon takes everything off', function () {
    $subscription = subscribe(null, reduced(coupon(['percent_off' => 100])));

    expect($subscription->status)->toBe('active')
        ->and($subscription->pending_setup_intent)->not->toBeNull()
        ->and(invoiceOf($subscription)->amount_paid)->toBe(0);
});

it('refuses a coupon that cannot be used, and changes nothing', function (Closure $use, string $param) {
    $subscription = subscribe();
    $error = thrownBy(fn () => stripe()->subscriptions->update($subscription->id, $use() + ['description' => 'New']));

    expect([$error->getHttpStatus(), $error->getError()->param])->toBe([400, $param])
        ->and(stripe()->subscriptions->retrieve($subscription->id)->description)->toBeNull();
})->with([
    'unknown' => [fn () => reduced('nope'), Version::isBefore('2025-03-31.basil') ? 'coupon' : 'discounts[0][coupon]'],
    'used up' => [function () {
        subscribe(extra: reduced($coupon = coupon(['percent_off' => 10, 'max_redemptions' => 1])));

        return reduced($coupon);
    }, 'discounts'],
    'in another currency' => [fn () => reduced(coupon(['amount_off' => 10, 'currency' => 'usd'])), 'coupon'],
]);

<<<<<<< HEAD
// https://docs.stripe.com/api/customers/create#create_customer-coupon in the API reference of 2025-02-24.acacia and before
it('uses a coupon as soon as a new customer has it', function () {
    $coupon = coupon(['percent_off' => 25]);
    $customer = null;
    $events = listenTo(function () use ($coupon, &$customer) {
        $customer = stripe()->customers->create(['coupon' => $coupon]);
    });

    expect($events)->toContain('customer.created', 'customer.discount.created')
        ->and(contentOf('customer.discount.created')->id)->toBe($customer->discount->id)
        ->and(stripe()->coupons->retrieve($coupon)->times_redeemed)->toBe(1);
})->skip(! Version::isBefore('2025-03-31.basil'), 'Newer API versions give a customer no coupon.');

it('takes the coupon of a subscription away with an empty one', function () {
    $subscription = subscribe(extra: ['coupon' => coupon(['percent_off' => 25])]);
    expect($subscription->discount->coupon->percent_off)->toEqual(25);

    $events = listenTo(fn () => stripe()->subscriptions->update($subscription->id, ['coupon' => '']));

    expect(again($subscription)->discount)->toBeNull()
        ->and($events)->toContain('customer.discount.deleted');
})->skip(! Version::isBefore('2025-03-31.basil'), 'Newer API versions take a list of discounts.');

// "When a subscription uses a coupon with duration=once, the coupon is considered used after the invoice finalizes and is removed from the subscription's discounts"
// https://docs.stripe.com/billing/subscriptions/coupons#coupon-duration
it('uses up a coupon for one invoice when an invoice of your own is final', function () {
    $name = Version::isBefore('2025-03-31.basil') ? 'discount' : 'discounts';
    $subscription = subscribe();
    stripe()->subscriptions->update($subscription->id, reduced(coupon(['percent_off' => 50, 'duration' => 'once'])));
    $invoice = stripe()->invoices->create(['customer' => $subscription->customer, 'subscription' => $subscription->id])->id;
    stripe()->invoiceItems->create(['customer' => $subscription->customer, 'invoice' => $invoice, 'currency' => 'gbp', 'amount' => 1000]);
    expect(again($subscription)->toArray()[$name])->not->toBeEmpty();

    $events = listenTo(fn () => expect(stripe()->invoices->finalizeInvoice($invoice)->total)->toBe(500));

    expect(again($subscription)->toArray()[$name])->toBeEmpty()
        ->and($events)->toContain('customer.discount.deleted');
});

// The end of a discount says when it was taken away, or when its months are over. Checked in Stripe test mode on 2026-12-28.
it('says when a discount has ended', function () {
    $taken = subscribe(extra: reduced(coupon(['percent_off' => 25])));
    $this->fake->subscription($taken->id)->daysPass(3);
    stripe()->subscriptions->deleteDiscount($taken->id);
    expect(contentOf('customer.discount.deleted')->end)->toBeGreaterThanOrEqual(periodOf($taken)[0] + 3 * DAY);

    $over = subscribe(extra: reduced(coupon(['percent_off' => 25, 'duration' => 'repeating', 'duration_in_months' => 1])));
    $end = contentOf('customer.discount.created')->end;
    $this->fake->subscription($over->id)->renews();
    expect(contentOf('customer.discount.deleted')->end)->toBe($end)->not->toBeNull();
=======
// Checked in Stripe test mode on 2026-12-29.
it('names the one discount of an invoice, and none of several', function () {
    $invoice = fn (int $coupons) => stripe()->invoices->create(['customer' => customer(), 'discounts' => array_map(fn () => ['coupon' => coupon(['percent_off' => 10])], range(1, $coupons))]);

    expect($invoice(1)->discount->coupon->percent_off)->toBe(10.0)
        ->and($invoice(2)->discount)->toBeNull();
})->skip(fn () => ! Version::isBefore('2025-03-31.basil'), 'Newer API versions only have the list of discounts.');

// Checked in Stripe test mode on 2026-12-28: the answers have 10.0, not 10.
it('gives percentages with a decimal point, as Stripe does', function () {
    $rate = stripe()->taxRates->create(['display_name' => 'VAT', 'percentage' => 20, 'inclusive' => false]);
    $coupon = stripe()->coupons->create(['percent_off' => 10, 'duration' => 'forever']);

    expect($rate->percentage)->toBe(20.0)
        ->and($coupon->percent_off)->toBe(10.0)
        ->and($rate->getLastResponse()->body)->toContain('20.0');
>>>>>>> next-gaps
});
