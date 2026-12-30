<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\IdempotencyException;
use Stripe\Exception\InvalidRequestException;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** @return array{string|null, string, string|null} The code, the message and the param of a refusal. */
function refusalOf(callable $code): array
{
    $error = thrownBy($code);
    expect($error)->toBeInstanceOf(InvalidRequestException::class)->and($error->getHttpStatus())->toBe(400);

    return [$error->getStripeCode(), $error->getError()->message, $error->getError()->param];
}

/** @return array<string, mixed> One line of a page or a link in Checkout. */
function lineCosting(int $amount, string $currency = 'gbp'): array
{
    return ['quantity' => 1, 'price_data' => ['unit_amount' => $amount, 'currency' => $currency, 'product_data' => ['name' => 'Mug']]];
}

// https://docs.stripe.com/currencies#minimum-and-maximum-charge-amounts
it('refuses a payment that is too small', function (int $amount, string $currency, string $least) {
    $create = fn (int $amount) => stripe()->paymentIntents->create(['amount' => $amount, 'currency' => $currency]);

    expect(refusalOf(fn () => $create($amount - 1)))->toBe(['amount_too_small', "Amount must be at least {$least}", null])
        ->and($create($amount)->amount)->toBe($amount)
        ->and(stripe()->paymentIntents->all()->data)->toHaveCount(1);
})->with([
    [50, 'usd', '$0.50 USD'],
    [200, 'aed', 'د.إ2.00 AED'],
    [50, 'ars', '$0.50 ARS'],
    [50, 'aud', '$0.50 AUD'],
    [50, 'brl', 'R$ 0.50 BRL'],
    [50, 'cad', '$0.50 CAD'],
    [50, 'chf', 'CHF 0.50'],
    [50, 'cop', '$0.50 COP'],
    [1500, 'czk', 'Kč15.00 CZK'],
    [250, 'dkk', '2.50 kr DKK'],
    [50, 'eur', '€0.50 EUR'],
    [30, 'gbp', '£0.30 GBP'],
    [400, 'hkd', '$4.00 HKD'],
    [17500, 'huf', '175.00 Ft HUF'],
    [50, 'idr', 'Rp0.50 IDR'],
    [50, 'ils', '₪0.50 ILS'],
    [50, 'inr', '₹0.50 INR'],
    [50, 'jpy', '¥50 JPY'],
    [50, 'krw', '₩50 KRW'],
    [1000, 'mxn', '$10.00 MXN'],
    [200, 'myr', 'RM2.00 MYR'],
    [300, 'nok', 'kr3.00 NOK'],
    [50, 'nzd', '$0.50 NZD'],
    [50, 'php', '₱0.50 PHP'],
    [200, 'pln', '2.00 zł PLN'],
    [200, 'ron', 'Lei2.00 RON'],
    [50, 'rub', '0.50 р. RUB'],
    [300, 'sek', '3.00 kr SEK'],
    [50, 'sgd', '$0.50 SGD'],
    [1000, 'thb', '฿10.00 THB'],
    [50, 'zar', 'R0.50 ZAR'],
]);

// Checked in Stripe test mode on 2026-12-29 with 2026-12-16.endive. The answers have small letters.
it('reads a currency in capitals', function () {
    $id = stripe()->paymentIntents->create(['amount' => 30, 'currency' => 'GBP'])->id;

    expect(stripe()->paymentIntents->retrieve($id)->currency)->toBe('gbp')
        ->and(stripe()->paymentIntents->update($id, ['amount' => 50, 'currency' => 'JPY'])->currency)->toBe('jpy')
        ->and(thrownBy(fn () => stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'Gb'])))->toBeInstanceOf(UnsupportedRequest::class);
    StripeFake::finish();
});

it('writes the limit in the currency of the request on every endpoint', function (string $currency, array $few, string $least, int $many, string $most) {
    $id = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp'])->id;
    $price = fn (int $amount) => stripe()->prices->create(['unit_amount' => $amount, 'currency' => $currency, 'product_data' => ['name' => 'Mug']])->id;
    $calls = [
        'create' => fn (int $amount) => stripe()->paymentIntents->create(['amount' => $amount, 'currency' => $currency]),
        'update' => fn (int $amount) => stripe()->paymentIntents->update($id, ['amount' => $amount, 'currency' => $currency]),
        'charge' => fn (int $amount) => @stripe()->charges->create(['amount' => $amount, 'currency' => $currency, 'source' => 'tok_visa']),
        'page' => fn (int $amount) => stripe()->checkout->sessions->create(['mode' => 'payment', 'success_url' => 'https://shop.test', 'line_items' => [lineCosting($amount, $currency)]]),
        'link' => fn (int $amount) => stripe()->paymentLinks->create(['line_items' => [['price' => $price($amount), 'quantity' => 1]]]),
    ];

    foreach ($few as $amount) {
        foreach ($calls as $name => $call) {
            [$code, $message, $param] = refusalOf(fn () => $call($amount));
            expect([$name, $code, $param])->toBe([$name, 'amount_too_small', $name === 'charge' ? 'amount' : null])->and($message)->toEndWith("at least {$least}");
        }
    }
    foreach (['create', 'update', 'link'] as $name) {
        [$code, $message] = refusalOf(fn () => $calls[$name]($many));
        expect($code)->toBe('amount_too_large')->and($message)->toContain("no more than {$most}");
    }
})->with([
    'pounds in capitals' => ['GBP', [1, 29], '£0.30 GBP', 1_000_000_000_000, '£9,999,999,999.99 GBP'],
    'yen' => ['jpy', [1, 49], '¥50 JPY', 1_000_000_000_000, '¥999,999,999,999 JPY'],
    'yen in capitals' => ['JPY', [1, 49], '¥50 JPY', 1_000_000_000_000, '¥999,999,999,999 JPY'],
]);

it('refuses a payment that is too large', function () {
    $create = fn (int $amount) => stripe()->paymentIntents->create(['amount' => $amount, 'currency' => 'gbp']);

    expect(refusalOf(fn () => $create(1_000_000_000_000)))->toBe(['amount_too_large', 'Amount must be no more than £9,999,999,999.99 GBP', 'amount'])
        ->and($create(999_999_999_999)->amount)->toBe(999_999_999_999);
});

it('knows no smallest payment in a currency for which Stripe gives none', function () {
    expect(stripe()->paymentIntents->create(['amount' => 1, 'currency' => 'isk'])->amount)->toBe(1);
});

it('says what Stripe says about a payment of nothing', function () {
    $id = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp'])->id;
    $refusals = [
        refusalOf(fn () => stripe()->paymentIntents->create(['amount' => 0, 'currency' => 'gbp'])),
        refusalOf(fn () => stripe()->paymentIntents->update($id, ['amount' => 0])),
    ];

    foreach ($refusals as [$code, $message, $param]) {
        expect([$code, $param])->toBe(['parameter_invalid_integer', 'amount'])
            ->and($message)->toStartWith('The amount must be greater than or equal to the minimum charge amount allowed for your account');
    }
});

it('refuses to make a payment too small later', function () {
    $id = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp'])->id;
    $error = thrownBy(fn () => stripe()->paymentIntents->update($id, ['amount' => 29, 'description' => 'Tea']));

    expect([$error->getStripeCode(), $error->getError()->message])->toBe(['amount_too_small', 'Amount must be at least £0.30 GBP'])
        ->and($error->getError()->payment_intent->id)->toBe($id)
        ->and(refusalOf(fn () => stripe()->paymentIntents->update($id, ['amount' => 1_000_000_000_000]))[0])->toBe('amount_too_large')
        ->and(stripe()->paymentIntents->retrieve($id)->toArray())->toMatchArray(['amount' => 1000, 'description' => null]);
});

it('refuses to capture too little, and the money stays on hold', function () {
    $id = authorised();
    $error = thrownBy(fn () => stripe()->paymentIntents->capture($id, ['amount_to_capture' => 29]));

    expect([$error->getStripeCode(), $error->getError()->message])->toBe(['amount_too_small', 'Amount must be at least £0.30 GBP'])
        ->and($error->getError()->payment_intent->status)->toBe('requires_capture')
        ->and($this->fake->captures())->toBe([])
        ->and(stripe()->paymentIntents->capture($id, ['amount_to_capture' => 30])->amount_received)->toBe(30);
});

it('looks for the customer and the card before the amount', function () {
    $create = fn (array $extra) => refusalOf(fn () => stripe()->paymentIntents->create($extra + ['amount' => 29, 'currency' => 'gbp']))[0];

    expect($create(['customer' => 'cus_unknown']))->toBe('resource_missing')
        ->and($create(['payment_method' => 'pm_unknown']))->toBe('resource_missing')
        ->and($create(['payment_method' => savedCard(customer())]))->toBe('amount_too_small')
        ->and($create(['off_session' => true]))->toBe('amount_too_small');
});

it('gives the same refusal again for the same idempotency key', function () {
    $create = fn (int $amount) => stripe()->paymentIntents->create(['amount' => $amount, 'currency' => 'gbp'], ['idempotency_key' => 'tea']);

    expect(refusalOf(fn () => $create(29)))->toBe(refusalOf(fn () => $create(29)))
        ->and(thrownBy(fn () => $create(30)))->toBeInstanceOf(IdempotencyException::class);
});

it('names the param when a charge is too small', function () {
    expect(refusalOf(fn () => @stripe()->charges->create(['amount' => 29, 'currency' => 'gbp', 'source' => 'tok_visa'])))
        ->toBe(['amount_too_small', 'Amount must be at least £0.30 GBP', 'amount']);
});

it('refuses a page in Checkout that is too small', function () {
    $create = fn (int $amount, array $extra = []) => stripe()->checkout->sessions->create($extra + ['mode' => 'payment', 'success_url' => 'https://shop.test', 'line_items' => [lineCosting($amount)]]);
    $refusal = ['amount_too_small', "The Checkout Session's total amount due must add up to at least £0.30 GBP", null];
    $coupon = stripe()->coupons->create(['amount_off' => 990, 'currency' => 'gbp'])->id;

    expect(refusalOf(fn () => $create(29)))->toBe($refusal)
        ->and(refusalOf(fn () => $create(1000, ['discounts' => [['coupon' => $coupon]]])))->toBe($refusal)
        ->and($create(30)->amount_total)->toBe(30)
        ->and($create(0)->amount_total)->toBe(0)
        ->and(refusalOf(fn () => $create(1_000_000_000_000))[1])->toStartWith('No valid payment method types for this Checkout Session');
});

it('refuses a payment link that is too small or too large, also for a subscription', function () {
    $create = function (int $amount, bool $isMonthly) {
        $price = $isMonthly ? monthly($amount) : stripe()->prices->create(['unit_amount' => $amount, 'currency' => 'gbp', 'product_data' => ['name' => 'Mug']])->id;

        return stripe()->paymentLinks->create(['line_items' => [['price' => $price, 'quantity' => 1]]]);
    };

    foreach ([false, true] as $isMonthly) {
        expect(refusalOf(fn () => $create(29, $isMonthly)))->toBe(['amount_too_small', "The Checkout Session's total amount due must add up to at least £0.30 GBP", null])
            ->and($create(30, $isMonthly)->active)->toBeTrue();
    }
    expect(refusalOf(fn () => $create(1_000_000_000_000, false)))
        ->toBe(['amount_too_large', "The payment link's total amount due must be no more than £9,999,999,999.99 GBP.", null]);
});

it('leaves an invoice that is too large as it is', function () {
    $customer = member();
    stripe()->invoiceItems->create(['customer' => $customer, 'amount' => 999_999_999_999, 'currency' => 'gbp']);
    stripe()->invoiceItems->create(['customer' => $customer, 'amount' => 1, 'currency' => 'gbp']);
    $invoice = stripe()->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include'])->id;

    expect(refusalOf(fn () => stripe()->invoices->finalizeInvoice($invoice)))->toBe(['amount_too_large', 'Amount must be no more than £9,999,999,999.99 GBP', 'amount'])
        ->and(stripe()->invoices->retrieve($invoice)->status)->toBe('draft');
});

// https://docs.stripe.com/currencies#minimum-and-maximum-charge-amounts Checked in Stripe test mode on 2026-12-29, in both billing modes.
it('takes subscriptions up to the most that Stripe charges', function () {
    $most = subscribe(extra: ['items' => [['price' => monthly(999_999_999_999)]]]);
    $many = subscribe(extra: ['items' => [['price' => monthly(1000), 'quantity' => 999_999_999]]]);

    expect(invoiceOf($most)->amount_paid)->toBe(999_999_999_999)
        ->and(invoiceOf($many)->amount_paid)->toBe(999_999_999_000);

    $this->fake->subscription($most->id)->renews();
    expect(invoiceOf(again($most))->amount_paid)->toBe(999_999_999_999);
});

it('refuses a subscription whose first invoice is too large, and keeps nothing of it', function (string $mode, array $refusal) {
    $extra = Version::isBefore('2025-06-30.basil') ? [] : ['billing_mode' => ['type' => $mode]];
    $customer = member();
    $create = fn (int $amount, array $more = []) => stripe()->subscriptions->create($more + $extra + ['customer' => $customer, 'items' => [['price' => monthly($amount)]]]);

    expect(refusalOf(fn () => $create(1_000_000_000_000)))->toBe(['amount_too_large', 'Amount must be no more than £9,999,999,999.99 GBP', 'amount'])
        ->and(array_replace($found = refusalOf(fn () => $create(1_100_000_000_000)), [1 => null]))->toBe(['amount_too_large', null, $refusal[0]])
        ->and($found[1])->toContain($refusal[1])
        ->and(stripe()->subscriptions->all(['customer' => $customer])->data)->toBe([])
        ->and($create(1_100_000_000_000, ['trial_period_days' => 5])->status)->toBe('trialing');
})->with(['classic' => ['classic', [null, 'cannot be finalized']]] + (Version::isBefore('2025-06-30.basil') ? [] : ['flexible' => ['flexible', ['amount', 'no more than £9,999,999,999.99']]]));

it('leaves a subscription as it was when a change costs too much at once', function () {
    $subscription = subscribe();
    $change = fn (string $prorations) => stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'price' => monthly(2_000_000_000_000)]], 'proration_behavior' => $prorations]);

    expect(refusalOf(fn () => $change('always_invoice'))[0])->toBe('amount_too_large')
        ->and(again($subscription)->toArray())->toBe($subscription->toArray())
        ->and($change('create_prorations')->status)->toBe('active');
});

it('shares a large discount without losing a penny', function () {
    $coupon = stripe()->coupons->create(['percent_off' => 50, 'duration' => 'forever'])->id;
    $invoice = invoiceOf(subscribe(extra: ['items' => [['price' => monthly(599_999_999_999)], ['price' => monthly(399_999_999_999)]]] + (Version::isBefore('2023-10-16') ? ['coupon' => $coupon] : ['discounts' => [['coupon' => $coupon]]])));

    expect($invoice->total)->toBe(499_999_999_999)
        ->and(array_sum(array_map(fn ($line): int => $line->discount_amounts[0]->amount, $invoice->lines->data)))->toBe(499_999_999_999);
});

// https://docs.stripe.com/invoicing/integration/workflow-transitions#finalization-failure Checked in Stripe test mode on 2026-12-30.
it('leaves the invoice of a renewal a draft when it comes to more than Stripe charges', function () {
    $subscription = subscribe(extra: ['items' => [['price' => monthly(1_100_000_000_000)]], 'trial_period_days' => 5]);
    $this->fake->subscription($subscription->id)->trialEnds();

    $invoice = invoiceOf(again($subscription));
    expect(again($subscription)->status)->toBe('active')
        ->and([$invoice->status, $invoice->auto_advance, $invoice->attempted, $invoice->last_finalization_error->code])->toBe(['draft', false, false, 'amount_too_large'])
        ->and($this->fake->lastEvent('invoice.finalization_failed')->data->object->id)->toBe($invoice->id);

    stripe()->invoiceItems->create(['customer' => $subscription->customer, 'invoice' => $invoice->id, 'amount' => -200_000_000_000, 'currency' => 'gbp']);
    expect(stripe()->invoices->finalizeInvoice($invoice->id)->status)->toBe('open');
});

it('counts no more than Stripe does', function () {
    $most = 'Amount must be no more than £999,999,999,999.99';
    $trial = fn (array $items): Closure => fn () => subscribe(extra: ['items' => $items, 'trial_period_days' => 5]);

    expect($trial([['price' => monthly(99_999_999_999_999)]])()->status)->toBe('trialing')
        ->and(refusalOf($trial([['price' => monthly(100), 'quantity' => 1_000_000_000_000]])))->toBe(['amount_too_large', $most, null])
        ->and(refusalOf($trial([['price' => monthly(99_999_999_999_999)], ['price' => monthly(1)]])))->toBe(['amount_too_large', $most, null])
        ->and($trial([['price' => monthly(0), 'quantity' => 1_000_000_000_000_000]])()->items->data[0]->quantity)->toBe(1_000_000_000_000_000);
});

it('accepts small amounts when the test says so', function () {
    $create = fn (int $amount) => stripe()->paymentIntents->create(['amount' => $amount, 'currency' => 'gbp', 'payment_method' => 'pm_card_visa', 'confirm' => true, 'return_url' => 'https://shop.test']);
    expect(refusalOf(fn () => $create(1))[0])->toBe('amount_too_small');

    $this->fake->acceptsSmallAmounts();
    expect($create(1)->amount_received)->toBe(1)
        ->and(thrownBy(fn () => $create(0)))->toBeInstanceOf(InvalidRequestException::class)
        ->and(refusalOf(fn () => $create(1_000_000_000_000))[0])->toBe('amount_too_large');

    $page = stripe()->checkout->sessions->create(['mode' => 'payment', 'success_url' => 'https://shop.test', 'line_items' => [lineCosting(5)]]);
    $this->fake->checkout($page->id)->completes();
    expect(stripe()->checkout->sessions->retrieve($page->id)->payment_status)->toBe('paid');

    $customer = customer();
    stripe()->invoiceItems->create(['customer' => $customer, 'amount' => 5, 'currency' => 'gbp']);
    $invoice = stripe()->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include']);
    $paid = stripe()->invoices->pay($invoice->id, ['payment_method' => savedCard($customer)]);
    expect($paid->amount_paid)->toBe(5)
        ->and(stripe()->customers->retrieve($customer)->balance)->toBe(0); // It is charged, and not carried over.
});

it('refuses small amounts again in the next test', function () {
    $this->fake->acceptsSmallAmounts();
    StripeFake::finish();
    StripeFake::install();

    expect(refusalOf(fn () => stripe()->paymentIntents->create(['amount' => 1, 'currency' => 'gbp']))[0])->toBe('amount_too_small');
});
