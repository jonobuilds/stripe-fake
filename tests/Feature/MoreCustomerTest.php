<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

afterEach(function () {
    expect(StripeFake::finish())->toBe([]);
});

// Checked in Stripe test mode on 2026-12-31.
it('takes older names for the source of a customer', function () {
    $this->fake->acceptsCardTokens();
    $customer = stripe()->customers->create(['source' => 'tok_visa']);
    $second = stripe()->customers->createSource($customer->id, ['source' => 'tok_mastercard'])->id;

    expect($customer->default_source)->toStartWith('card_')
        ->and(stripe()->customers->update($customer->id, ['default_card' => $second])->default_source)->toBe($second)
        ->and(stripe()->customers->update(customer(), ['bank_account' => 'btok_us_verified'])->default_source)->toStartWith('ba_')
        ->and(refusal(fn () => stripe()->customers->update($customer->id, ['card' => 'tok_nope']))[2])->toBe('card');
});

it('gives a customer five tax IDs at most', function () {
    $ids = array_map(fn (int $number): array => ['type' => 'eu_vat', 'value' => "DE12345678{$number}"], range(1, 6));
    $customer = stripe()->customers->create(['tax_id_data' => array_slice($ids, 0, 5)])->id;

    expect(refusal(fn () => stripe()->customers->create(['tax_id_data' => $ids])))->toBe([400, null, 'tax_id_data'])
        ->and(refusal(fn () => stripe()->customers->createTaxId($customer, $ids[5]))[0])->toBe(400)
        ->and(stripe()->customers->allTaxIds($customer)->data)->toHaveCount(5);
});

it('changes the lines of a payment link', function () {
    $link = stripe()->paymentLinks->create(['line_items' => [['price' => $price = monthly(), 'quantity' => 2, 'adjustable_quantity' => ['enabled' => true, 'maximum' => 5]], ['price' => monthly(300), 'quantity' => 1]]])->id;
    $lines = stripe()->paymentLinks->allLineItems($link)->data;
    $ids = array_column(array_map(fn ($line) => ['id' => $line->id, 'price' => $line->price->id], $lines), 'id', 'price');
    $change = fn (array $line) => stripe()->paymentLinks->update($link, ['line_items' => [['id' => $ids[$price]] + $line]]);

    expect(refusal(fn () => $change(['quantity' => 6]))[2])->toBe('line_items[0][adjustable_quantity][maximum]')
        ->and(refusal(fn () => stripe()->paymentLinks->update($link, ['line_items' => [['id' => 'li_nope', 'quantity' => 1]]])))->toBe([400, 'resource_missing', 'line_items[0][id]']);
    $change(['quantity' => 3]);
    $left = stripe()->paymentLinks->allLineItems($link)->data;
    expect($left)->toHaveCount(1)->and($left[0]->quantity)->toBe(3);
});

it('bills what waits less often than Checkout asks for', function (string $interval, int $count, bool $isTaken) {
    onlySince('2026-03-25.dahlia');
    $create = fn () => session(['mode' => 'subscription', 'line_items' => [['price' => monthly(), 'quantity' => 1]], 'subscription_data' => ['pending_invoice_item_interval' => ['interval' => $interval, 'interval_count' => $count]]]);

    $isTaken ? expect($create()->object)->toBe('checkout.session') : expect(refusal($create)[0])->toBe(400);
})->with([['week', 1, true], ['month', 1, false], ['day', 40, false], ['month', 13, false]]);

it('previews what a paused subscription costs when it goes on', function () {
    $subscription = subscribe();
    stripe()->subscriptions->pause($subscription->id, ['type' => 'subscription']);
    $preview = fn (array $details) => stripe()->invoices->createPreview(['subscription' => $subscription->id] + ($details === [] ? [] : ['subscription_details' => $details]));

    expect(refusal(fn () => $preview([])))->toBe([404, 'invoice_upcoming_none', null])
        ->and(array_column($preview(['resume_at' => 'now'])->toArray()['lines']['data'], 'amount'))->toContain(1000)
        ->and(refusal(fn () => $preview(['resume_at' => 'now', 'items' => [['price' => monthly()]]]))[0])->toBe(400);
})->skip(! Version::has('Subscription', 'pause'), 'Subscriptions could not be paused yet.');

it('adds the shipping rate to a tax calculation', function () {
    $this->fake->chargesTax(20, country: 'GB');
    $rate = stripe()->shippingRates->create(['display_name' => 'Post', 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => 500, 'currency' => 'gbp'], 'tax_behavior' => 'exclusive'])->id;
    $calculate = fn (array $shipping) => stripe()->tax->calculations->create(['currency' => 'gbp', 'line_items' => [['amount' => 1000, 'reference' => 'mug']], 'customer_details' => ['address' => ['country' => 'GB'], 'address_source' => 'billing'], 'shipping_cost' => $shipping]);

    expect($calculate(['shipping_rate' => $rate])->shipping_cost->toArray())->toMatchArray(['amount' => 500, 'amount_tax' => 100, 'shipping_rate' => $rate])
        ->and(refusal(fn () => $calculate(['shipping_rate' => $rate, 'amount' => 3])))->toBe([400, null, 'shipping_cost[amount]']);
});

it('reads the options of newer payment methods of an invoice', function () {
    onlySince('2026-08-26.dahlia');
    $invoice = stripe()->invoices->create(['customer' => customer(), 'currency' => 'pln', 'payment_settings' => ['payment_method_types' => ['card', 'blik'], 'payment_method_options' => ['blik' => []]]]);

    expect($invoice->payment_settings->payment_method_types)->toContain('blik');
});
