<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
use Stripe\Quote;

/*
 * Quotes, which become an invoice or a subscription when the customer accepts them. Checked in Stripe test mode on 2026-12-28.
 *
 * https://docs.stripe.com/quotes/overview
 */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

function quoted(array $extra = [], ?string $card = 'pm_card_visa'): Quote
{
    return stripe()->quotes->create($extra + ['customer' => member($card), 'line_items' => [['price' => monthly(), 'quantity' => 2]]]);
}

function accepted(Quote $quote): Quote
{
    stripe()->quotes->finalizeQuote($quote->id);

    return stripe()->quotes->accept($quote->id);
}

function forOnePayment(int $amount): string
{
    return stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => $amount, 'product_data' => ['name' => 'Setup']])->id;
}

it('starts a subscription when the customer accepts', function () {
    $quote = null;
    $events = listenTo(function () use (&$quote) {
        $quote = quoted();
        expect([$quote->status, $quote->amount_total, $quote->number])->toBe(['draft', 2000, null]);
        $quote = accepted($quote);
    });
    $subscription = stripe()->subscriptions->retrieve($quote->subscription);

    expect($quote->status)->toBe('accepted')
        ->and([$subscription->status, $subscription->items->data[0]->quantity])->toBe(['active', 2])
        ->and(invoiceOf($subscription)->status)->toBe('draft')
        ->and($events)->toContain('quote.created')->toContain('quote.finalized')->toContain('quote.accepted')->toContain('customer.subscription.created');
});

it('takes the first payment an hour later', function (string $card, string $status, string $invoice) {
    $subscription = accepted(quoted([], $card))->subscription;
    expect($this->fake)->not->toHaveCaptured(2000, 'gbp');

    $this->fake->subscription($subscription)->daysPass(1);

    expect(stripe()->subscriptions->retrieve($subscription)->status)->toBe($status)
        ->and(invoiceOf(stripe()->subscriptions->retrieve($subscription))->status)->toBe($invoice);
})->with([
    'paid' => ['pm_card_visa', 'active', 'paid'],
    'declined' => ['pm_card_chargeCustomerFail', 'past_due', 'open'],
]);

it('makes an invoice for what is paid once', function () {
    $quote = accepted(quoted(['line_items' => [['price' => forOnePayment(1500)]], 'collection_method' => 'send_invoice', 'invoice_settings' => ['days_until_due' => 10]]));
    $invoice = stripe()->invoices->retrieve($quote->invoice);

    expect($quote->subscription)->toBeNull()
        ->and([$invoice->status, $invoice->amount_due, $invoice->billing_reason])->toBe(['draft', 1500, 'quote_accept'])
        ->and(Version::isBefore('2025-03-31.basil') ? $invoice->quote : $invoice->parent->quote_details->quote)->toBe($quote->id);
});

it('says what is paid now and what is paid every month', function () {
    $quote = quoted(['line_items' => [['price' => monthly()], ['price' => forOnePayment(500)]]]);

    expect($quote->computed->upfront->amount_total)->toBe(1500)
        ->and($quote->computed->recurring->amount_total)->toBe(1000)
        ->and(stripe()->quotes->allLineItems($quote->id)->data)->toHaveCount(2)
        ->and(stripe()->quotes->allComputedUpfrontLineItems($quote->id)->data)->toHaveCount(2);
});

it('changes a draft, and keeps the lines that are named', function () {
    $quote = quoted();
    $line = stripe()->quotes->allLineItems($quote->id)->data[0]->id;

    $changed = stripe()->quotes->update($quote->id, ['line_items' => [['id' => $line, 'quantity' => 3]]]);

    expect($changed->amount_total)->toBe(3000)
        ->and(stripe()->quotes->allLineItems($quote->id)->data[0]->id)->toBe($line);
});

it('starts later through a schedule', function () {
    $start = time() + 10 * DAY;
    $quote = accepted(quoted(['subscription_data' => ['effective_date' => $start]]));
    expect($quote->subscription)->toBeNull();

    $this->fake->subscriptionSchedule($quote->subscription_schedule)->starts();

    $schedule = stripe()->subscriptionSchedules->retrieve($quote->subscription_schedule);
    expect($schedule->status)->toBe('active')
        ->and(stripe()->subscriptions->retrieve($schedule->subscription)->start_date)->toBe($start)
        ->and($this->fake)->toHaveCaptured(2000, 'gbp');
});

it('copies and revises an open quote', function () {
    $quote = quoted();
    stripe()->quotes->finalizeQuote($quote->id);

    $revision = stripe()->quotes->create(['from_quote' => ['quote' => $quote->id, 'is_revision' => true]]);

    expect([$revision->status, $revision->amount_total, $revision->from_quote->quote])->toBe(['draft', 2000, $quote->id]);
});

it('takes only the steps that fit the status', function (callable $before, callable $step) {
    $quote = quoted();
    $before($quote->id);

    expect(thrownBy(fn () => $step($quote->id)))->toBeInstanceOf(InvalidRequestException::class);
})->with([
    'accept a draft' => [fn () => null, fn (string $id) => stripe()->quotes->accept($id)],
    'finalise twice' => [fn (string $id) => stripe()->quotes->finalizeQuote($id), fn (string $id) => stripe()->quotes->finalizeQuote($id)],
    'accept what was cancelled' => [fn (string $id) => stripe()->quotes->cancel($id), fn (string $id) => stripe()->quotes->accept($id)],
    'change the lines of an open quote' => [fn (string $id) => stripe()->quotes->finalizeQuote($id), fn (string $id) => stripe()->quotes->update($id, ['line_items' => [['price' => monthly()]]])],
]);

it('says why an accepted quote cannot be cancelled', function () {
    $quote = accepted(quoted());

    expect(thrownBy(fn () => stripe()->quotes->cancel($quote->id))->getStripeCode())->toBe('quote_cancellation_already_accepted');
});

// https://docs.stripe.com/api/coupons/object#coupon_object-times_redeemed. A draft uses its coupon at once. Checked in Stripe test mode on 2026-12-28.
it('uses its coupon once, however often it changes', function (Closure $price) {
    $coupon = stripe()->coupons->create(['percent_off' => 25])->id;
    $used = fn (): int => stripe()->coupons->retrieve($coupon)->times_redeemed;
    $quote = quoted(['line_items' => [['price' => $price()]], 'discounts' => [['coupon' => $coupon]]]);
    expect($used())->toBe(1);

    stripe()->quotes->update($quote->id, ['metadata' => ['deal' => '7']]);
    accepted($quote);

    expect($used())->toBe(1);
})->with(['for a subscription' => [fn () => monthly()], 'for one payment' => [fn () => forOnePayment(1000)]]);

it('takes discounts off single lines', function () {
    $once = stripe()->coupons->create(['amount_off' => 300, 'currency' => 'gbp', 'duration' => 'once'])->id;
    $lasting = stripe()->coupons->create(['percent_off' => 25, 'duration' => 'forever'])->id;
    $fee = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 500, 'product_data' => ['name' => 'Setup']])->id;
    $quote = quoted(['line_items' => [
        ['price' => monthly(4000), 'discounts' => [['coupon' => $once]]],
        ['price' => $fee, 'discounts' => [['coupon' => $lasting]]],
        ['price' => monthly(1000), 'discounts' => [['coupon' => $lasting]]],
    ]]);
    expect([$quote->amount_subtotal, $quote->computed->recurring->amount_total])->toBe([4825, 4750]);

    stripe()->quotes->finalizeQuote($quote->id);
    $subscription = stripe()->subscriptions->retrieve(stripe()->quotes->accept($quote->id)->subscription);

    // Stripe drops the discount for one invoice from the plan.
    expect(invoiceOf($subscription)->total)->toBe(5125)
        ->and(array_map(fn ($item) => count($item->discounts), $subscription->items->data))->toBe([0, 1]);
})->skip(Version::isBefore('2023-10-16'), 'Not in this API version.');

// https://docs.stripe.com/api/quotes/pdf
it('gives the file for the customer', function () {
    $quote = quoted(['header' => 'For your new shop']);
    stripe()->quotes->finalizeQuote($quote->id);
    $file = '';
    stripe()->quotes->pdf($quote->id, function (string $chunk) use (&$file) {
        $file .= $chunk;
    });

    expect($file)->toStartWith('%PDF-')->toContain('For your new shop')->toContain('20.00')
        ->and(thrownBy(fn () => stripe()->quotes->pdf('qt_none', fn () => null))->getStripeCode())->toBe('resource_missing');
});
