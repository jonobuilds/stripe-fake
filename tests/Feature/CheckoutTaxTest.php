<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Checkout\Session;

// What comes to which amount was checked in Stripe test mode on 2026-12-29. The first helpers are in AutomaticTaxTest.php.
beforeEach(function () {
    $this->fake = StripeFake::install();
    $this->fake->chargesTax(20, country: 'GB');
});

const LIVES_IN_LEEDS = ['email' => 'sam@shop.test', 'name' => 'Sam', 'address' => ['country' => 'GB', 'postal_code' => 'LS1 1AA']];

/** @param  array<string, mixed>  $more */
function taxedSession(array $more = [], string $mode = 'payment'): Session
{
    return stripe()->checkout->sessions->create($more + [
        'automatic_tax' => ['enabled' => true], 'mode' => $mode, 'success_url' => 'https://shop.test/thanks',
        'line_items' => [['price' => behavingPrice(plan: $mode === 'subscription'), 'quantity' => 1]],
    ]);
}

function behavingPrice(int $amount = 1000, string $behaviour = 'exclusive', bool $plan = false): string
{
    return stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => $amount, 'tax_behavior' => $behaviour, 'product_data' => ['name' => 'Mug'], ...($plan ? ['recurring' => ['interval' => 'month']] : [])])->id;
}

/** @return array<string, mixed> */
function postageOf(int $amount, ?string $behaviour = 'exclusive'): array
{
    return ['shipping_rate_data' => ['display_name' => "Post {$amount}", 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => $amount, 'currency' => 'gbp']] + ($behaviour === null ? [] : ['tax_behavior' => $behaviour])];
}

function shopper(?array $address = LIVES_IN_LEEDS['address'], string $exempt = 'none'): string
{
    return stripe()->customers->create(['email' => 'sam@shop.test', 'tax_exempt' => $exempt] + ($address === null ? [] : ['address' => $address]))->id;
}

// https://docs.stripe.com/tax/checkout
it('adds the tax once the page has an address', function () {
    $session = taxedSession();
    expect($session->automatic_tax->status)->toBe('requires_location_inputs')
        ->and($session->amount_total)->toBe(1000);

    $this->fake->checkout($session->id)->completes(details: LIVES_IN_LEEDS);
    $done = stripe()->checkout->sessions->retrieve($session->id, ['expand' => ['payment_intent', 'line_items', 'total_details.breakdown']]);
    expect($done->automatic_tax->status)->toBe('complete')
        ->and($done->amount_total)->toBe(1200)
        ->and($done->total_details->amount_tax)->toBe(200)
        ->and($done->total_details->breakdown->taxes[0]->taxability_reason)->toBe('standard_rated')
        ->and($done->line_items->data[0]->amount_tax)->toBe(200)
        ->and($done->payment_intent->amount_received)->toBe(1200);
});

it('charges no tax in a country where you do not collect it', function () {
    $session = taxedSession();
    $this->fake->checkout($session->id)->completes(details: ['address' => ['country' => 'DE', 'postal_code' => '10115']] + LIVES_IN_LEEDS);

    expect(stripe()->checkout->sessions->retrieve($session->id)->amount_total)->toBe(1000);
});

it('says when the page still needs an address', function (array $details) {
    $session = taxedSession();

    expect(fn () => $this->fake->checkout($session->id)->completes(details: $details))->toThrow(StripeFakeException::class, "'address'")
        ->and(fn () => $this->fake->checkout($session->id)->declines())->toThrow(StripeFakeException::class, 'automatic tax');
    StripeFake::finish();
})->with(['nothing' => [[]], 'too little' => [['address' => ['country' => 'US']]]]);

it('knows the tax of a customer with an address at once', function (string $exempt, int $total) {
    $session = taxedSession(['customer' => shopper(exempt: $exempt)]);

    expect($session->automatic_tax->status)->toBe('complete')
        ->and($session->amount_total)->toBe($total)
        ->and($session->customer_details->tax_exempt)->toBe($exempt);
    $this->fake->checkout($session->id)->completes();
    expect(stripe()->checkout->sessions->retrieve($session->id)->amount_total)->toBe($total);
})->with([['none', 1200], ['exempt', 1000], ['reverse', 1000]]);

// https://docs.stripe.com/tax/checkout#use-an-existing-customer
it('needs a customer with an address, or a page that asks for one', function () {
    expect(thrownBy(fn () => taxedSession(['customer' => shopper(null)]))->getStripeCode())->toBe('customer_tax_location_invalid');

    $customer = shopper(null);
    $session = taxedSession(['customer' => $customer, 'customer_update' => ['address' => 'auto']]);
    expect($session->automatic_tax->status)->toBe('requires_location_inputs');
    $this->fake->checkout($session->id)->completes(details: LIVES_IN_LEEDS);

    expect(stripe()->checkout->sessions->retrieve($session->id)->amount_total)->toBe(1200)
        ->and(stripe()->customers->retrieve($customer)->address->country)->toBe('GB');
});

it('refuses what does not go with automatic tax', function (Closure $more, ?string $param) {
    expect(thrownBy(fn () => taxedSession($more()))->getStripeParam())->toBe($param);
})->with([
    'tax rates' => [fn () => ['line_items' => [['price' => behavingPrice(), 'quantity' => 1, 'tax_rates' => [stripe()->taxRates->create(['display_name' => 'VAT', 'percentage' => 20, 'inclusive' => false])->id]]]], null],
    'shipping without a tax behaviour' => [fn () => ['shipping_options' => [postageOf(300, null)]], 'shipping_options[0]'],
    'a shipping address that is not saved' => [fn () => ['customer' => shopper(), 'shipping_address_collection' => ['allowed_countries' => ['GB']]], null],
]);

// https://docs.stripe.com/payments/during-payment/charge-shipping
it('taxes the shipping', function () {
    $session = taxedSession(['customer' => shopper(), 'shipping_options' => [postageOf(300), postageOf(600, 'inclusive')]]);
    expect($session->amount_total)->toBe(1560)
        ->and($session->total_details->amount_tax)->toBe(260)
        ->and($session->total_details->amount_shipping)->toBe(300)
        ->and([$session->shipping_cost->amount_subtotal, $session->shipping_cost->amount_tax, $session->shipping_cost->amount_total])->toBe([300, 60, 360]);

    $this->fake->checkout($session->id)->choosesShipping('Post 600');
    $chosen = stripe()->checkout->sessions->retrieve($session->id, ['expand' => ['shipping_cost.taxes']]);
    expect($chosen->amount_total)->toBe(1800)
        ->and($chosen->shipping_cost->amount_total)->toBe(600)
        ->and($chosen->shipping_cost->taxes[0]->amount)->toBe(100);
});

it('uses the address to which it sends', function () {
    $session = taxedSession(['shipping_address_collection' => ['allowed_countries' => ['GB']]]);
    $this->fake->checkout($session->id)->completes(details: ['address' => ['country' => 'DE'], 'shipping' => ['name' => 'Sam', 'address' => LIVES_IN_LEEDS['address']]] + LIVES_IN_LEEDS);

    expect(stripe()->checkout->sessions->retrieve($session->id)->amount_total)->toBe(1200);
});

it('starts a subscription with automatic tax', function () {
    $session = taxedSession(mode: 'subscription');
    $this->fake->checkout($session->id)->completes(details: LIVES_IN_LEEDS);
    $done = stripe()->checkout->sessions->retrieve($session->id, ['expand' => ['subscription', 'customer', 'invoice']]);

    expect($done->amount_total)->toBe(1200)
        ->and($done->subscription->automatic_tax->enabled)->toBeTrue()
        ->and($done->invoice->total)->toBe(1200)
        ->and($done->customer->address->postal_code)->toBe('LS1 1AA');
    $this->fake->subscription($done->subscription->id)->renews();
    expect(invoiceOf(stripe()->subscriptions->retrieve($done->subscription->id))->total)->toBe(1200);
});

it('makes an invoice with the tax on the shipping', function () {
    $session = taxedSession(['customer_creation' => 'always', 'invoice_creation' => ['enabled' => true], 'shipping_options' => [postageOf(300)]]);
    $this->fake->checkout($session->id)->completes(details: LIVES_IN_LEEDS);
    $invoice = stripe()->checkout->sessions->retrieve($session->id, ['expand' => ['invoice']])->invoice;

    expect($invoice->total)->toBe(1560)
        ->and($invoice->subtotal)->toBe(1000)
        ->and($invoice->total_excluding_tax)->toBe(1300)
        ->and($invoice->amount_shipping)->toBe(300)
        ->and($invoice->shipping_cost->amount_tax)->toBe(60)
        ->and($invoice->status)->toBe('paid');
});

// https://docs.stripe.com/tax/payment-links
it('hands automatic tax from a payment link to its sessions', function () {
    $link = stripe()->paymentLinks->create(['automatic_tax' => ['enabled' => true], 'line_items' => [['price' => behavingPrice(), 'quantity' => 1]]]);
    expect($link->automatic_tax->enabled)->toBeTrue();
    $this->fake->openPaymentLink($link->id)->completes(details: LIVES_IN_LEEDS);

    expect(stripe()->checkout->sessions->all()->data[0]->amount_total)->toBe(1200);
});

// https://docs.stripe.com/quotes
it('quotes with tax', function () {
    $nowhere = stripe()->quotes->create(['customer' => shopper(null), 'automatic_tax' => ['enabled' => true], 'line_items' => [['price' => behavingPrice(), 'quantity' => 1]]]);
    expect($nowhere->automatic_tax->status)->toBe('requires_location_inputs')
        ->and(thrownBy(fn () => stripe()->quotes->finalizeQuote($nowhere->id)))->getError()->type->toBe('invalid_request_error')
        ->and(thrownBy(fn () => stripe()->quotes->create(['automatic_tax' => ['enabled' => true]])))->getError()->type->toBe('invalid_request_error');

    foreach ([false, true] as $isPlan) {
        $quote = stripe()->quotes->create(['customer' => shopper(), 'automatic_tax' => ['enabled' => true], 'line_items' => [['price' => behavingPrice(plan: $isPlan), 'quantity' => 1]]]);
        expect($quote->amount_total)->toBe(1200)->and($quote->total_details->amount_tax)->toBe(200);
        stripe()->quotes->finalizeQuote($quote->id);
        $invoice = stripe()->invoices->retrieve(stripe()->quotes->accept($quote->id)->invoice);
        expect($invoice->total)->toBe(1200)->and($invoice->automatic_tax->enabled)->toBeTrue();
    }
});

// https://docs.stripe.com/api/invoices/create_preview
it('previews the tax', function () {
    $details = ['items' => [['price' => behavingPrice(plan: true)]]];
    $preview = fn (array $given) => Version::isBefore('2024-06-20')
        ? stripe()->invoices->upcoming(array_diff_key($given, ['subscription_details' => 1]) + ['subscription_items' => $details['items']])
        : stripe()->invoices->createPreview($given);
    $tax = ['automatic_tax' => ['enabled' => true], 'subscription_details' => $details];

    expect($preview($tax + ['customer' => shopper()])->total)->toBe(1200)
        ->and($preview($tax + ['customer' => shopper(null)])->automatic_tax->status)->toBe('requires_location_inputs')
        ->and($preview($tax + ['customer' => shopper(), 'customer_details' => ['address' => ['country' => 'DE']]])->total)->toBe(1000)
        ->and($preview($tax + ['customer_details' => ['address' => ['country' => 'GB']]])->total)->toBe(1200)
        ->and($preview($tax + ['customer_details' => ['address' => ['country' => 'GB'], 'tax_exempt' => 'exempt']])->total)->toBe(1000);
    saysUnsupported('customer_details[tax_ids]', fn () => $preview($tax + ['customer_details' => ['address' => ['country' => 'GB'], 'tax_ids' => [['type' => 'gb_vat', 'value' => 'GB123456789']]]]));
});

it('refuses automatic tax in a schedule, by name', function () {
    saysUnsupported('automatic_tax', fn () => stripe()->subscriptionSchedules->create(['customer' => shopper(), 'start_date' => 'now', 'phases' => [['automatic_tax' => ['enabled' => true], 'items' => [['price' => behavingPrice(plan: true)]], 'duration' => ['interval' => 'month', 'interval_count' => 1]]]]));
});
