<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
use Stripe\Invoice;
use Stripe\Subscription;

// https://docs.stripe.com/subscriptions/pricing-models/tiered-pricing
// The amounts come from that page and from Stripe test mode, checked on 2026-12-28. The contract tests in TierStories compare whole answers.

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** The tiers of the example on that page: 5.00 each and 10.00 once for up to 5, 4.00 and 20.00 for up to 10, and 3.00 and 30.00 beyond. */
const SEAT_TIERS = [
    ['up_to' => 5, 'unit_amount' => 500, 'flat_amount' => 1000],
    ['up_to' => 10, 'unit_amount' => 400, 'flat_amount' => 2000],
    ['up_to' => 'inf', 'unit_amount' => 300, 'flat_amount' => 3000],
];

/** @param  array<string, mixed>  $more */
function tieredPrice(string $mode = 'graduated', array $tiers = SEAT_TIERS, array $more = []): string
{
    return stripe()->prices->create($more + ['currency' => 'gbp', 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Seats'], 'billing_scheme' => 'tiered', 'tiers_mode' => $mode, 'tiers' => $tiers])->id;
}

/** @param  array<string, mixed>  $more */
function packagePrice(string $round = 'up', array $more = []): string
{
    $price = array_filter($more + ['currency' => 'gbp', 'unit_amount' => 1000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Credits'], 'transform_quantity' => ['divide_by' => 10, 'round' => $round]]);

    return stripe()->prices->create($price)->id;
}

function subscribeToTiers(string $price, int $quantity, array $extra = []): Subscription
{
    return subscribe(extra: ['items' => [['price' => $price, 'quantity' => $quantity]]] + $extra);
}

/** @return list<array{int, int}> The quantity and the amount of each line. */
function tierLinesOf(Invoice $invoice): array
{
    return array_map(fn ($line): array => [$line->quantity, $line->amount], $invoice->lines->data);
}

function nextTieredInvoiceOf(Subscription $subscription, array $items = []): Invoice
{
    return Version::isBefore('2025-03-31.basil')
        ? stripe()->invoices->upcoming(['subscription' => $subscription->id] + ($items === [] ? [] : ['subscription_items' => $items]))
        : stripe()->invoices->createPreview(['subscription' => $subscription->id] + ($items === [] ? [] : ['subscription_details' => ['items' => $items]]));
}

it('shows the tiers of a price only when a request expands them', function () {
    $id = tieredPrice();
    $price = stripe()->prices->retrieve($id);

    expect([$price->billing_scheme, $price->tiers_mode, $price->unit_amount, $price->unit_amount_decimal])->toBe(['tiered', 'graduated', null, null])
        ->and(isset($price->tiers))->toBeFalse();

    $tiers = stripe()->prices->retrieve($id, ['expand' => ['tiers']])->tiers;

    expect($tiers)->toHaveCount(3)
        ->and($tiers[0]->toArray())->toBe(['flat_amount' => 1000, 'flat_amount_decimal' => '1000', 'unit_amount' => 500, 'unit_amount_decimal' => '500', 'up_to' => 5])
        ->and($tiers[2]->up_to)->toBeNull()
        ->and(stripe()->prices->all(['expand' => ['data.tiers']])->data[0]->tiers)->toHaveCount(3);
});

it('shows the tiers of the price inside a subscription', function () {
    $subscription = subscribeToTiers(tieredPrice(), 1);

    expect(isset($subscription->items->data[0]->price->tiers))->toBeFalse()
        ->and(stripe()->subscriptions->retrieve($subscription->id, ['expand' => ['items.data.price.tiers']])->items->data[0]->price->tiers)->toHaveCount(3);
});

it('is the same tiered price as a plan', function () {
    $plan = stripe()->plans->create(['currency' => 'gbp', 'interval' => 'month', 'product' => ['name' => 'Seats'], 'billing_scheme' => 'tiered', 'tiers_mode' => 'volume', 'tiers' => SEAT_TIERS]);

    expect([$plan->amount, $plan->tiers_mode, isset($plan->tiers)])->toBe([null, 'volume', false])
        ->and(stripe()->plans->retrieve($plan->id, ['expand' => ['tiers']])->tiers)->toHaveCount(3)
        ->and(stripe()->prices->retrieve($plan->id)->tiers_mode)->toBe('volume');
});

it('refuses tiers that Stripe refuses', function (array $change, string $param) {
    $error = thrownBy(fn () => tieredPrice(more: $change));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getError()->param)->toBe($param);
})->with([
    'no last tier' => [['tiers' => [['up_to' => 5, 'unit_amount' => 1]]], 'tiers[0][up_to]'],
    'wrong order' => [['tiers' => [['up_to' => 5, 'unit_amount' => 1], ['up_to' => 4, 'unit_amount' => 1], ['up_to' => 'inf', 'unit_amount' => 1]]], 'tiers[1][up_to]'],
    'the same border twice' => [['tiers' => [['up_to' => 5, 'unit_amount' => 1], ['up_to' => 5, 'unit_amount' => 1], ['up_to' => 'inf', 'unit_amount' => 1]]], 'tiers[1][up_to]'],
    'two ends' => [['tiers' => [['up_to' => 'inf', 'unit_amount' => 1], ['up_to' => 'inf', 'unit_amount' => 1]]], 'tiers[1][up_to]'],
    'empty tiers' => [['tiers' => ''], 'tiers'],
    'no amount' => [['tiers' => [['up_to' => 'inf']]], 'amount'],
    'an amount of its own' => [['unit_amount' => 5], 'amount'],
    'packages' => [['transform_quantity' => ['divide_by' => 10, 'round' => 'up']], 'tiers'],
]);

it('refuses a plan with tiers and packages', function () {
    $error = thrownBy(fn () => stripe()->plans->create(['currency' => 'gbp', 'interval' => 'month', 'product' => ['name' => 'Seats'], 'billing_scheme' => 'tiered', 'tiers_mode' => 'volume', 'tiers' => SEAT_TIERS, 'transform_usage' => ['divide_by' => 10, 'round' => 'up']]));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()->param])->toBe([400, null, 'tiers']);
});

it('refuses packages that Stripe refuses', function (mixed $packages, ?string $code, string $param) {
    $error = thrownBy(fn () => packagePrice(more: ['transform_quantity' => $packages]));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and([$error->getStripeCode(), $error->getError()->param])->toBe([$code, $param]);
})->with([
    'of a fraction' => [['divide_by' => '2.5', 'round' => 'up'], 'parameter_invalid_integer', 'transform_quantity[divide_by]'],
    'of one' => [['divide_by' => 1, 'round' => 'up'], null, 'transform_quantity[divide_by]'],
]);

it('refuses empty packages', function () {
    $error = thrownBy(fn () => stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 1000, 'product_data' => ['name' => 'Credits'], 'transform_quantity' => '']));

    expect([$error->getStripeCode(), $error->getError()->param])->toBe(['parameter_invalid_empty', 'transform_quantity']);
});

it('refuses tiers for one payment and inside price_data', function () {
    $once = thrownBy(fn () => stripe()->prices->create(['currency' => 'gbp', 'product_data' => ['name' => 'Seats'], 'billing_scheme' => 'tiered', 'tiers_mode' => 'volume', 'tiers' => SEAT_TIERS]));
    $product = stripe()->products->create(['name' => 'Seats'])->id;
    $inline = thrownBy(fn () => subscribe(extra: ['items' => [['price_data' => ['currency' => 'gbp', 'product' => $product, 'recurring' => ['interval' => 'month'], 'tiers' => SEAT_TIERS]]]]));

    expect($once->getError()->param)->toBe('interval')
        ->and($inline->getError()->param)->toBe('items[0][price_data][tiers]');
});

it('charges what each tier costs', function (string $mode, int $quantity, array $lines) {
    $invoice = invoiceOf(subscribeToTiers(tieredPrice($mode), $quantity));

    expect(tierLinesOf($invoice))->toBe($lines)
        ->and($invoice->total)->toBe(array_sum(array_column($lines, 1)))
        ->and($invoice->status)->toBe('paid');
})->with([
    'graduated, none' => ['graduated', 0, [[0, 0], [0, 1000]]],
    'graduated, the first tier' => ['graduated', 5, [[5, 2500], [0, 1000]]],
    'graduated, one more' => ['graduated', 6, [[5, 2500], [0, 1000], [1, 400], [0, 2000]]],
    'graduated, 111.00 for 12' => ['graduated', 12, [[5, 2500], [0, 1000], [5, 2000], [0, 2000], [2, 600], [0, 3000]]],
    'volume, none' => ['volume', 0, [[0, 0], [0, 1000]]],
    'volume, the first tier' => ['volume', 5, [[5, 2500], [0, 1000]]],
    'volume, one more' => ['volume', 6, [[6, 2400], [0, 2000]]],
    'volume, 66.00 for 12' => ['volume', 12, [[12, 3600], [0, 3000]]],
]);

it('rounds a fraction for each tier', function () {
    $price = tieredPrice(tiers: [['up_to' => 5, 'unit_amount_decimal' => '0.1'], ['up_to' => 'inf', 'unit_amount_decimal' => '0.3']]);

    // 0.5 and 0.9 are 1 each, although together they are 1.4.
    expect(tierLinesOf(invoiceOf(subscribeToTiers($price, 8))))->toBe([[5, 1], [3, 1]]);
});

it('charges for whole packages', function (string $round, int $quantity, int $total) {
    $invoice = invoiceOf(subscribeToTiers(packagePrice($round), $quantity));

    expect(tierLinesOf($invoice))->toBe([[$quantity, $total]])
        ->and($invoice->total)->toBe($total);
})->with(['one, up' => ['up', 1, 1000], 'ten, up' => ['up', 10, 1000], 'eleven, up' => ['up', 11, 2000], 'nine, down' => ['down', 9, 0], 'nineteen, down' => ['down', 19, 1000], 'twenty, down' => ['down', 20, 2000]]);

it('counts packages and tiers when it says that a subscription costs too much', function () {
    $tiers = tieredPrice(tiers: [['up_to' => 10, 'unit_amount' => 1000], ['up_to' => 'inf', 'unit_amount' => 1]]);
    $flat = tieredPrice(tiers: [['up_to' => 'inf', 'unit_amount' => 0, 'flat_amount' => 20_000_000_000_000]]);

    expect(invoiceOf(subscribeToTiers(packagePrice(), 900_000))->total)->toBe(90_000_000)
        ->and(invoiceOf(subscribeToTiers($tiers, 900_000))->total)->toBe(909_990)
        ->and(thrownBy(fn () => subscribeToTiers(tieredPrice(), 900_000_000_000))?->getStripeCode())->toBe('amount_too_large')
        ->and(thrownBy(fn () => subscribeToTiers($flat, 1))?->getStripeCode())->toBe('amount_too_large');
});

it('sells packages for one payment', function () {
    $price = packagePrice(more: ['recurring' => null]);
    $customer = member();
    stripe()->invoiceItems->create(['customer' => $customer, 'quantity' => 25] + (Version::isBefore('2025-03-31.basil') ? ['price' => $price] : ['pricing' => ['price' => $price]]));
    $session = stripe()->checkout->sessions->create(['mode' => 'payment', 'success_url' => 'https://shop.test', 'line_items' => [['price' => $price, 'quantity' => 25]]]);

    expect(stripe()->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include'])->total)->toBe(3000)
        ->and($session->amount_total)->toBe(3000);
});

it('takes a discount and a tax off every tier', function () {
    $coupon = stripe()->coupons->create(['amount_off' => 1001, 'currency' => 'gbp', 'duration' => 'forever'])->id;
    $rate = stripe()->taxRates->create(['display_name' => 'VAT', 'percentage' => 20, 'inclusive' => false])->id;
    $invoice = invoiceOf(subscribeToTiers(tieredPrice(), 6, ['default_tax_rates' => [$rate]] + (Version::isBefore('2023-10-16') ? ['coupon' => $coupon] : ['discounts' => [['coupon' => $coupon]]])));

    expect($invoice->subtotal)->toBe(5900)
        ->and($invoice->total)->toBe(5879) // 48.99 and 20%.
        ->and(array_sum(array_map(fn ($line): int => $line->discount_amounts[0]->amount, $invoice->lines->data)))->toBe(1001);
});

it('credits and charges a change of the quantity by the tiers', function () {
    $subscription = subscribeToTiers(tieredPrice(), 5);
    $this->fake->subscription($subscription->id)->daysPass(10);
    [$start, $end] = periodOf($subscription);
    $part = ($end - $start - 10 * DAY) / ($end - $start);
    stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 6]], 'proration_behavior' => 'always_invoice']);

    // 35.00 for five seats, and 59.00 for six. A proration has no line for each tier.
    expect(tierLinesOf(invoiceOf(again($subscription))))->toBe([[5, -(int) round(3500 * $part)], [6, (int) round(5900 * $part)]]);
});

it('shows what each unit of a changed package costs without the tax', function () {
    $rate = stripe()->taxRates->create(['display_name' => 'VAT', 'percentage' => 20, 'inclusive' => true])->id;
    $subscription = subscribeToTiers(packagePrice(), 17, ['default_tax_rates' => [$rate]]);
    $this->fake->subscription($subscription->id)->daysPass(10);
    stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 33]], 'proration_behavior' => 'always_invoice']);
    $lines = invoiceOf(again($subscription))->lines->data;

    expect(array_column(tierLinesOf(invoiceOf(again($subscription))), 0))->toBe([17, 33])
        ->and($lines[0]->unit_amount_excluding_tax)->toBe((string) (int) round($lines[0]->amount_excluding_tax / 17))
        ->and($lines[1]->unit_amount_excluding_tax)->toBe((string) (int) round($lines[1]->amount_excluding_tax / 33));
})->skip(! Version::isBefore('2025-03-31.basil'), 'Lines do not show it any more.');

it('sells nothing at all in a quote', function () {
    $quote = stripe()->quotes->create(['customer' => member(), 'line_items' => [['price' => tieredPrice(), 'quantity' => 0], ['price' => monthly(), 'quantity' => 0]]]);
    $negative = thrownBy(fn () => stripe()->quotes->create(['customer' => member(), 'line_items' => [['price' => monthly(), 'quantity' => -1]]]));

    expect($quote->amount_total)->toBe(1000)
        ->and([$negative->getStripeCode(), $negative->getError()->param])->toBe([null, 'line_items[0][quantity]']);
});

it('refuses a sale without a number of units', function (array $line, string $where, ?string $code, string $param) {
    $lines = ['line_items' => [['price' => monthly()] + $line]];
    $error = thrownBy(fn () => $where === 'link' ? stripe()->paymentLinks->create($lines) : stripe()->checkout->sessions->create(['mode' => 'subscription', 'success_url' => 'https://shop.test'] + $lines));

    expect([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()->param])->toBe([400, $code, $param]);
})->with([
    'Checkout, none named' => [[], 'Checkout', null, 'line_items[0]'],
    'Checkout, zero' => [['quantity' => 0], 'Checkout', 'parameter_invalid_integer', 'line_items[0][quantity]'],
    'payment link, none named' => [[], 'link', 'parameter_missing', 'line_items[0][quantity]'],
    'payment link, zero' => [['quantity' => 0], 'link', 'parameter_invalid_integer', 'line_items[0][quantity]'],
]);

it('credits and charges a change of the plan by its tiers', function () {
    $subscription = subscribeToTiers(tieredPrice(), 6);
    $this->fake->subscription($subscription->id)->daysPass(10);
    $items = [['id' => $subscription->items->data[0]->id, 'price' => tieredPrice('volume'), 'quantity' => 6]];
    $preview = nextTieredInvoiceOf($subscription, $items);
    [$start, $end] = periodOf($subscription);
    $part = ($end - $start - 10 * DAY) / ($end - $start);

    expect(tierLinesOf($preview))->toBe([[6, -(int) round(5900 * $part)], [6, (int) round(4400 * $part)], [6, 2400], [0, 2000]]);
});

it('charges nothing for a change inside a package', function () {
    $subscription = subscribeToTiers(packagePrice(), 11);
    $this->fake->subscription($subscription->id)->daysPass(10);
    stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 19]], 'proration_behavior' => 'always_invoice']);

    expect(invoiceOf(again($subscription))->total)->toBe(0);
});

it('renews with the tiers', function () {
    $subscription = subscribeToTiers(tieredPrice(), 12);
    $this->fake->subscription($subscription->id)->renews();

    expect(invoiceOf(again($subscription))->total)->toBe(11100)
        ->and(tierLinesOf(nextTieredInvoiceOf($subscription)))->toHaveCount(6);
});

it('costs nothing in a trial, not even a flat amount', function () {
    $subscription = subscribeToTiers(tieredPrice(), 6, ['trial_period_days' => 7]);

    expect(tierLinesOf(invoiceOf($subscription)))->toBe([[6, 0]]);

    $this->fake->subscription($subscription->id)->trialEnds();

    expect(invoiceOf(again($subscription))->total)->toBe(5900);
});

it('sells tiers in Checkout, with a payment link and with a quote', function () {
    $lines = ['line_items' => [['price' => tieredPrice(), 'quantity' => 12]]];
    $session = stripe()->checkout->sessions->create(['mode' => 'subscription', 'success_url' => 'https://shop.test'] + $lines);
    $link = stripe()->paymentLinks->create($lines + ['expand' => ['line_items']]);
    $quote = stripe()->quotes->create(['customer' => member()] + $lines);

    expect([$session->amount_total, $link->line_items->data[0]->amount_total, $quote->amount_total])->toBe([11100, 11100, 11100]);

    $this->fake->checkout($session->id)->completes();

    expect(stripe()->invoices->all()->data[0]->total)->toBe(11100)
        ->and(stripe()->invoices->all()->data[0]->lines->data)->toHaveCount(6);
});

it('starts a phase of a schedule with the tiers', function () {
    $price = tieredPrice();
    $schedule = stripe()->subscriptionSchedules->create(['customer' => member(), 'start_date' => 'now', 'phases' => [['items' => [['price' => $price, 'quantity' => 12]], 'end_date' => time() + 90 * DAY]]]);

    expect(invoiceOf(stripe()->subscriptions->retrieve($schedule->subscription))->total)->toBe(11100);
});

it('credits an amount of what a tier costs once, but no quantity', function () {
    $invoice = invoiceOf(subscribeToTiers(tieredPrice(), 6, ['collection_method' => 'send_invoice', 'days_until_due' => 30]));
    stripe()->invoices->finalizeInvoice($invoice->id);
    $credit = fn (int $line, array $what): int => stripe()->creditNotes->preview(['invoice' => $invoice->id, 'lines' => [['type' => 'invoice_line_item', 'invoice_line_item' => $invoice->lines->data[$line]->id] + $what]])->total;

    expect($credit(0, ['quantity' => 2]))->toBe(1000)
        ->and($credit(1, ['amount' => 300]))->toBe(300)
        ->and(thrownBy(fn () => $credit(1, ['quantity' => 1])))->toBeInstanceOf(InvalidRequestException::class);
});

describe('usage', function () {
    /** @return array{Subscription, Closure(int): void} A subscription that is billed by use, and what reports it. */
    function usedInTiers(array $price, array $extra = []): array
    {
        $isReported = Version::isBefore('2025-03-31.basil');
        $meter = $isReported ? null : stripe()->billing->meters->create(['display_name' => 'Seats', 'event_name' => 'seats', 'default_aggregation' => ['formula' => 'sum']])->id;
        $id = stripe()->prices->create($price + ['currency' => 'gbp', 'recurring' => ['interval' => 'month', 'usage_type' => 'metered'] + ($meter === null ? [] : ['meter' => $meter]), 'product_data' => ['name' => 'Seats']])->id;
        $subscription = subscribe(extra: ['items' => [['price' => $id]]] + $extra);

        return [$subscription, function (int $value) use ($isReported, $subscription): void {
            $isReported
                ? stripe()->subscriptionItems->createUsageRecord($subscription->items->data[0]->id, ['quantity' => $value])
                : stripe()->billing->meterEvents->create(['event_name' => 'seats', 'payload' => ['stripe_customer_id' => $subscription->customer, 'value' => (string) $value]]);
        }];
    }

    it('bills what was used by the tiers', function (array $price, int $value, int $total) {
        [$subscription, $use] = usedInTiers($price);
        $use($value);
        $this->fake->subscription($subscription->id)->renews();

        expect(invoiceOf(again($subscription))->total)->toBe($total);
    })->with([
        'graduated' => [['billing_scheme' => 'tiered', 'tiers_mode' => 'graduated', 'tiers' => SEAT_TIERS], 12, 11100],
        'volume' => [['billing_scheme' => 'tiered', 'tiers_mode' => 'volume', 'tiers' => SEAT_TIERS], 12, 6600],
        'packages' => [['unit_amount' => 1000, 'transform_quantity' => ['divide_by' => 10, 'round' => 'up']], 12, 2000],
    ]);

    // "Stripe always bills the first flat rate tier when quantity=0."
    it('bills the first flat amount when nothing was used, but not before the first period is over', function () {
        [$subscription] = usedInTiers(['billing_scheme' => 'tiered', 'tiers_mode' => 'graduated', 'tiers' => SEAT_TIERS]);

        expect($subscription->latest_invoice === null ? 0 : invoiceOf($subscription)->total)->toBe(0);

        $this->fake->subscription($subscription->id)->renews();

        expect(tierLinesOf(invoiceOf(again($subscription))))->toBe([[0, 0], [0, 1000]]);
    });

    it('credits nothing when usage gives way to a plan', function () {
        [$subscription] = usedInTiers(['billing_scheme' => 'tiered', 'tiers_mode' => 'graduated', 'tiers' => SEAT_TIERS]);
        $this->fake->subscription($subscription->id)->daysPass(10);
        // Usage records have to be cleared, also when there are none. Checked in Stripe test mode on 2026-12-29.
        $clears = Version::isBefore('2025-03-31.basil') ? ['clear_usage' => true] : [];
        stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'deleted' => true] + $clears, ['price' => monthly()]], 'proration_behavior' => 'always_invoice']);

        expect(array_filter(array_column(tierLinesOf(invoiceOf(again($subscription))), 1), fn (int $amount): bool => $amount < 0))->toBe([]);
    });

    it('takes no quantity for usage in Checkout', function (?int $quantity, ?string $code, ?string $param) {
        [$subscription] = usedInTiers(['unit_amount' => 5]);
        $line = ['price' => $subscription->items->data[0]->price->id] + ($quantity === null ? [] : ['quantity' => $quantity]);
        $sell = fn () => stripe()->checkout->sessions->create(['mode' => 'subscription', 'success_url' => 'https://shop.test', 'line_items' => [$line]]);

        if ($quantity === null) {
            $session = $sell();
            $this->fake->checkout($session->id)->completes();
            $session = stripe()->checkout->sessions->retrieve($session->id, ['expand' => ['subscription']]);

            // Newer API versions make no invoice for usage alone.
            expect($session->status)->toBe('complete')
                ->and($session->payment_status)->toBe(Version::isBefore('2025-09-30.clover') ? 'paid' : 'unpaid')
                ->and($session->invoice === null)->toBe(! Version::isBefore('2025-09-30.clover'))
                ->and(isset($session->subscription->items->data[0]->quantity))->toBeFalse();

            return;
        }
        $error = thrownBy($sell);

        expect([$error->getStripeCode(), $error->getError()->param])->toBe([$code, $param]);
    })->with([
        'none named' => [null, null, null],
        'zero' => [0, 'parameter_invalid_integer', 'line_items[0][quantity]'],
        'one' => [1, null, 'line_items[0]'],
        'two' => [2, null, 'line_items[0]'],
    ]);

    it('takes no quantity for usage in a quote, not even zero', function () {
        [$subscription] = usedInTiers(['unit_amount' => 5]);
        $price = $subscription->items->data[0]->price->id;
        $offer = fn (array $line) => stripe()->quotes->create(['customer' => $subscription->customer, 'line_items' => [['price' => $price] + $line], 'expand' => ['line_items']]);
        $quote = $offer([]);
        $line = $quote->line_items->data[0];

        expect([$quote->amount_total, $line->quantity])->toBe([0, 1]);

        foreach ([0, 1, 2] as $quantity) {
            $errors = [thrownBy(fn () => $offer(['quantity' => $quantity])), thrownBy(fn () => stripe()->quotes->update($quote->id, ['line_items' => [['id' => $line->id, 'quantity' => $quantity]]]))];
            foreach ($errors as $error) {
                expect([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()->param])->toBe([400, null, null]);
            }
        }

        // The line stays when a change names nothing but its ID.
        expect(stripe()->quotes->update($quote->id, ['line_items' => [['id' => $line->id]]])->amount_total)->toBe(0);
    });

    it('cannot be sold with a payment link', function () {
        [$subscription] = usedInTiers(['unit_amount' => 5]);
        $error = thrownBy(fn () => stripe()->paymentLinks->create(['line_items' => [['price' => $subscription->items->data[0]->price->id, 'quantity' => 1]]]));

        expect([$error->getStripeCode(), $error->getError()->param])->toBe([null, 'line_items[0][price]']);
    });

    it('costs nothing in a first period that is cut short', function () {
        [$subscription] = usedInTiers(['billing_scheme' => 'tiered', 'tiers_mode' => 'graduated', 'tiers' => SEAT_TIERS], ['billing_cycle_anchor' => time() + 10 * DAY]);

        expect($subscription->latest_invoice === null ? 0 : invoiceOf($subscription)->total)->toBe(0)
            ->and($subscription->status)->toBe('active');
    });

    it('bills usage in one line, after the share of a plan, when a subscription began earlier', function (array $extra) {
        [$used] = usedInTiers(['unit_amount' => 5]);
        $items = [['price' => $used->items->data[0]->price->id], ['price' => monthly()]];
        $subscription = subscribe(extra: ['items' => $items] + array_map(fn (int $days): int => time() + $days * DAY, $extra));

        // Newer API versions bill usage only after the period.
        expect(array_column(tierLinesOf(invoiceOf($subscription)), 0))->toBe(match (true) {
            ! Version::isBefore('2025-09-30.clover') => [1],
            isset($extra['billing_cycle_anchor']) => [1, 0],
            default => [1, 0, 1],
        });
        if (Version::isBefore('2025-09-30.clover')) {
            // A meter counts from the earlier day, and usage records from now.
            $start = invoiceOf($subscription)->lines->data[1]->period->start;
            expect((int) round(($start - $subscription->created) / DAY))->toBe(Version::isBefore('2025-03-31.basil') || ! isset($extra['backdate_start_date']) ? 0 : -10);
        }
    })->with(['began earlier' => [['backdate_start_date' => -10]], 'billed on another day' => [['billing_cycle_anchor' => 10]]]);

    it('sends no invoice when usage joins a plan', function () {
        [$used] = usedInTiers(['unit_amount' => 5]);
        $subscription = subscribe();
        $this->fake->subscription($subscription->id)->daysPass(10);
        $changed = stripe()->subscriptions->update($subscription->id, ['items' => [['price' => $used->items->data[0]->price->id]], 'proration_behavior' => 'always_invoice']);

        expect($changed->items->data)->toHaveCount(2)
            ->and($changed->latest_invoice)->toBe($subscription->latest_invoice)
            ->and(stripe()->invoiceItems->all(['customer' => $subscription->customer])->data)->toBe([]);
    });

    it('counts a lot of usage at a fraction of a penny exactly', function (string $each, int $value, int $total) {
        [$subscription, $use] = usedInTiers(['unit_amount_decimal' => $each]);
        $use($value);
        $this->fake->subscription($subscription->id)->renews();

        expect(invoiceOf(again($subscription))->total)->toBe($total);
    })->with([
        'twenty million halves' => ['0.5', 20_000_000, 10_000_000],
        'a half more' => ['0.5', 20_000_001, 10_000_001],
        'a thousand million' => ['0.04', 1_000_000_000, 40_000_000],
        'all twelve decimals, just below a half' => ['0.000000499999', 1_000_000, 0],
        'all twelve decimals, a half' => ['0.000000500000', 1_000_000, 1],
        'all twelve decimals of many' => ['0.000999999999', 10_000_000_000, 9_999_999 + 1],
        'more than a million million, just below a half' => ['0.000000499999', 3_000_001_000_001, 1_499_997],
        'more than a million million, just above a half' => ['0.000000500001', 3_000_001_000_001, 1_500_004],
        'a whole and a fraction' => ['1.000000000001', 50_000_000, 50_000_000],
    ]);

    it('says that it cannot count more than that', function () {
        [$subscription, $use] = usedInTiers(['unit_amount_decimal' => '0.5']);
        $use(400_000_000_000_000);

        expect(fn () => $this->fake->subscription($subscription->id)->renews())->toThrow(StripeFakeException::class, 'costs more than Stripe counts');
    });
});
