<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Charge;
use Stripe\Customer;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod;
use Stripe\Price;
use Stripe\Product;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** The charge of a payment, as it is now. */
function charge(string $payment): Charge
{
    return stripe()->paymentIntents->retrieve($payment, ['expand' => ['latest_charge']])->latest_charge;
}

// https://docs.stripe.com/expand
it('puts the whole object in the place of its ID', function () {
    $customer = customer();
    $card = savedCard($customer);

    $payment = stripe()->paymentIntents->create(confirmed($card, ['customer' => $customer, 'expand' => ['customer', 'payment_method', 'latest_charge']]));

    expect($payment->customer)->toBeInstanceOf(Customer::class)
        ->and($payment->customer->toArray())->toBe(stripe()->customers->retrieve($customer)->toArray())
        ->and($payment->payment_method->toArray())->toBe(stripe()->paymentMethods->retrieve($card)->toArray())
        ->and($payment->latest_charge)->toBeInstanceOf(Charge::class)
        ->and(stripe()->paymentIntents->retrieve($payment->id)->toArray())
        ->toBe(array_replace($payment->toArray(), ['customer' => $customer, 'payment_method' => $card, 'latest_charge' => $payment->latest_charge->id]));
});

it('expands through several objects', function () {
    $customer = customer();
    $card = savedCard($customer);
    stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => $card]]);

    $payment = stripe()->paymentIntents->create(confirmed($card, ['customer' => $customer, 'expand' => [
        'payment_method', 'payment_method.customer.invoice_settings.default_payment_method', 'latest_charge.payment_intent',
    ]]));

    expect($payment->payment_method->customer->invoice_settings->default_payment_method->id)->toBe($card)
        ->and($payment->latest_charge->payment_intent)->toBeInstanceOf(PaymentIntent::class)
        ->and($payment->customer)->toBe($customer);
});

it('expands what every endpoint returns', function (Closure $call, string $class) {
    expect($call())->toBeInstanceOf($class);
})->with([
    'refund' => [fn () => stripe()->refunds->create(['payment_intent' => paid(), 'expand' => ['payment_intent.latest_charge']])->payment_intent->latest_charge, Charge::class],
    'charge of a refund' => [fn () => stripe()->refunds->create(['payment_intent' => paid(), 'expand' => ['charge']])->charge, Charge::class],
    'setup' => [fn () => stripe()->setupIntents->create(['customer' => customer(), 'expand' => ['customer']])->customer, Customer::class],
    'saved card' => [fn () => stripe()->paymentMethods->attach('pm_card_visa', ['customer' => customer(), 'expand' => ['customer']])->customer, Customer::class],
    'customer' => [fn () => stripe()->customers->retrieve(cardIsDefault(), ['expand' => ['invoice_settings.default_payment_method']])->invoice_settings->default_payment_method, PaymentMethod::class],
    'price' => [fn () => stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 1, 'product_data' => ['name' => 'Mug'], 'expand' => ['product']])->product, Product::class],
    'product' => [fn () => stripe()->products->create(['name' => 'Mug', 'default_price_data' => ['currency' => 'gbp', 'unit_amount' => 1], 'expand' => ['default_price']])->default_price, Price::class],
    'update' => [fn () => stripe()->paymentIntents->update(paid(), ['description' => 'x', 'expand' => ['payment_method']])->payment_method, PaymentMethod::class],
    'static calls' => [fn () => PaymentIntent::retrieve(['id' => paid(), 'expand' => ['payment_method']], ['api_key' => 'sk_test_x'])->payment_method, PaymentMethod::class],
]);

function cardIsDefault(): string
{
    $customer = customer();
    stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => savedCard($customer)]]);

    return $customer;
}

// https://docs.stripe.com/expand#lists
it('expands every object of a list', function () {
    foreach (['Mug', 'Cup'] as $name) {
        stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 1, 'product_data' => ['name' => $name]]);
    }
    $prices = stripe()->prices->all(['expand' => ['data.product'], 'limit' => 1]);

    expect($prices->data[0]->product->name)->toBe('Cup')
        ->and(array_map(fn (Price $price) => $price->product->name, iterator_to_array($prices->autoPagingIterator(), false)))->toBe(['Cup', 'Mug'])
        ->and(stripe()->prices->all(['expand' => ['data']])->data[0]->product)->toBeString();
});

it('leaves null as it is, and shows a deleted customer as deleted', function () {
    $customer = customer();
    $id = stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp', 'customer' => $customer])->id;
    stripe()->customers->delete($customer);

    $payment = stripe()->paymentIntents->retrieve($id, ['expand' => ['customer', 'payment_method.customer', 'latest_charge', 'automatic_payment_methods']]);

    expect(stripe()->paymentIntents->retrieve($id, ['expand' => ['customer.invoice_settings.default_payment_method']])->customer->deleted)->toBeTrue()
        ->and($payment->customer->deleted)->toBeTrue()->and($payment->payment_method)->toBeNull()->and($payment->latest_charge)->toBeNull();
});

it('expands a subscription as far as its payment', function () {
    $customer = member();

    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]], 'expand' => ['customer', 'items.data.price.product', 'latest_invoice']]);
    // The payment of a new subscription is one level too deep on newer versions.
    $path = Version::isBefore('2025-03-31.basil') ? 'payment_intent' : 'payments.data.payment.payment_intent';
    $invoice = stripe()->invoices->retrieve($subscription->latest_invoice->id, ['expand' => [$path]]);
    $payment = Version::isBefore('2025-03-31.basil') ? $invoice->payment_intent : $invoice->payments->data[0]->payment->payment_intent;

    expect($subscription->customer->id)->toBe($customer)
        ->and($subscription->items->data[0]->price->product->name)->toBe('Plan')
        ->and([$payment->object, $payment->status])->toBe(['payment_intent', 'succeeded']);
});

it('gives the browser what it needs to pay the first invoice', function () {
    $subscription = subscribe(null, ['payment_behavior' => 'default_incomplete', 'expand' => ['latest_invoice.confirmation_secret']]);

    expect($subscription->latest_invoice->confirmation_secret->type)->toBe('payment_intent')
        ->and($subscription->latest_invoice->confirmation_secret->client_secret)->toBe(paymentOf(stripe()->subscriptions->retrieve($subscription->id))->client_secret);
});

it('lists the subscriptions of a customer when it is asked for them', function () {
    $customer = member();
    $running = subscribe(extra: ['customer' => $customer]);
    stripe()->subscriptions->cancel(subscribe(extra: ['customer' => $customer])->id);

    expect(stripe()->customers->retrieve($customer)->toArray())->not->toHaveKey('subscriptions')
        ->and(array_column(stripe()->customers->retrieve($customer, ['expand' => ['subscriptions']])->toArray()['subscriptions']['data'], 'id'))->toBe([$running->id]);
});

it('expands what a cancelled subscription returns, because nothing is deleted', function () {
    expect(stripe()->subscriptions->cancel(subscribe()->id, ['expand' => ['latest_invoice']])->latest_invoice->object)->toBe('invoice');
});

// Laravel Cashier asks for these. Checked in Stripe test mode on 2026-12-29.
it('expands the tax rates of an invoice, also when it has none', function () {
    $isOlder = Version::isBefore('2025-03-31.basil');
    [$field, $path] = $isOlder ? ['tax_amounts', 'tax_rate'] : ['taxes', 'tax_rate_details'];
    $rate = stripe()->taxRates->create(['display_name' => 'VAT', 'percentage' => 20, 'inclusive' => false])->id;
    $of = fn (array $extra): array => stripe()->invoices->retrieve(subscribe(extra: $extra)->latest_invoice, ['expand' => ["lines.data.{$field}.{$path}", "total_{$field}.{$path}"]])->toArray();
    $taxed = $of(['default_tax_rates' => [$rate]]);
    $untaxed = $of([]);

    foreach ([$taxed["total_{$field}"], $taxed['lines']['data'][0][$field]] as $taxes) {
        expect($taxes)->toHaveCount(1)->and($isOlder ? $taxes[0]['tax_rate']['id'] : $taxes[0]['tax_rate_details']['tax_rate'])->toBe($rate);
    }
    expect([$untaxed["total_{$field}"], $untaxed['lines']['data'][0][$field]])->toBe([[], []]);
});

it('expands the promotion code of a discount', function () {
    $coupon = stripe()->coupons->create(['percent_off' => 50, 'duration' => 'forever'])->id;
    $code = stripe()->promotionCodes->create(['coupon' => $coupon])->id;
    $customer = stripe()->customers->update(customer(), ['promotion_code' => $code])->id;
    $subscription = subscribe(extra: ['promotion_code' => $code])->id;
    $plain = subscribe(extra: ['coupon' => $coupon])->id;
    $expand = ['expand' => ['discount.promotion_code']];

    expect(stripe()->customers->retrieve($customer, $expand)->discount->promotion_code->id)->toBe($code)
        ->and(stripe()->subscriptions->retrieve($subscription, $expand)->discount->promotion_code->id)->toBe($code)
        ->and(stripe()->subscriptions->retrieve($plain, $expand)->discount->promotion_code)->toBeNull()
        ->and(thrownBy(fn () => stripe()->subscriptions->retrieve($subscription, ['expand' => ['discount.nope']])))->toBeInstanceOf(InvalidRequestException::class);
})->skip(! Version::isBefore('2025-03-31.basil'), 'Only older versions have the field discount and the parameter promotion_code.');

// Checked in Stripe test mode on 2026-12-28.
it('leaves out what a newer version no longer has', function () {
    $invoice = stripe()->invoices->retrieve(subscribe()->latest_invoice, ['expand' => ['payment_intent', 'subscription', 'lines.data.price']])->toArray();

    expect(array_intersect(['payment_intent', 'subscription'], array_keys($invoice)))->toBe([]);
})->skip(Version::isBefore('2025-03-31.basil'), 'Only newer versions.');

// Nothing happens at all then. Checked in Stripe test mode on 2026-12-28.
it('refuses a name that cannot be expanded before it takes any money', function (string $name) {
    $error = thrownBy(fn () => stripe()->paymentIntents->create(confirmed(extra: ['expand' => [$name]])));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()->param])->toBe([400, null, null])
        ->and($error->getMessage())->toContain($name)
        ->and($this->fake->timesCaptured())->toBe(0)
        ->and($this->fake->events())->toBe([]);
})->with(['amount', 'nonsense', 'payment_method.nonsense', 'latest_charge.payment_method']);

it('refuses the other mistakes that Stripe refuses', function (Closure $call, ?string $code, ?string $param) {
    $error = thrownBy($call);

    expect($error)->toBeInstanceOf(InvalidRequestException::class)->and([$error->getStripeCode(), $error->getError()->param])->toBe([$code, $param]);
})->with([
    'five levels' => [fn () => stripe()->paymentIntents->create(confirmed(extra: ['expand' => ['payment_method.customer.invoice_settings.default_payment_method.customer']])), 'property_expansion_max_depth', null],
    'not a list' => [fn () => stripe()->paymentIntents->create(confirmed(extra: ['expand' => 'customer'])), null, 'expand'],
    'list without data' => [fn () => stripe()->prices->all(['expand' => ['product']]), null, null],
    'unknown name in an empty list' => [fn () => stripe()->prices->all(['expand' => ['data.nonsense']]), null, null],
    'before the payment is looked for' => [fn () => stripe()->paymentIntents->retrieve('pi_nope', ['expand' => ['nonsense']]), null, null],
]);

it('names what it cannot expand instead of leaving the ID', function (Closure $call, string $named) {
    expect(thrownBy($call))->toBeInstanceOf(UnsupportedRequest::class)
        ->and(thrownBy($call)->getMessage())->toContain($named);
    StripeFake::finish();
})->with([
    'lists of a customer' => [fn () => stripe()->customers->create(['expand' => ['sources']]), 'expanding sources'],
    'charge of a payment that is processing' => [function () {
        test()->fake->nextConfirmation()->staysProcessing();

        return stripe()->paymentIntents->create(confirmed(extra: ['expand' => ['latest_charge']]));
    }, 'expanding latest_charge'],
    'charge after a refund failed' => [function () {
        stripe()->refunds->create(['payment_intent' => $id = paid()]);
        test()->fake->lastRefund()->fails();

        return charge($id);
    }, 'expanding latest_charge'],
    'when deleting' => [fn () => stripe()->customers->delete(customer(), ['expand' => ['x']]), 'the expand parameter'],
]);

it('keeps the expanded answer for an idempotency key, and events without expansion', function () {
    $pay = fn () => stripe()->paymentIntents->create(confirmed(extra: ['expand' => ['payment_method']]), ['idempotency_key' => 'k']);

    expect($pay()->payment_method)->toBeInstanceOf(PaymentMethod::class)
        ->and($pay()->payment_method)->toBeInstanceOf(PaymentMethod::class)
        ->and($this->fake->timesCaptured())->toBe(1)
        ->and(json_decode($this->fake->lastEvent('payment_intent.succeeded')->payload, true)['data']['object']['payment_method'])->toBeString()
        ->and($this->fake->requests()[0]->params['expand'])->toBe(['payment_method']);
});

it('does not expand the payment inside an error', function () {
    $error = thrownBy(fn () => stripe()->paymentIntents->create(confirmed('pm_card_visa_chargeDeclined', ['expand' => ['latest_charge']])));

    expect($error->getError()->payment_intent->latest_charge)->toStartWith('ch_');
});

// https://docs.stripe.com/api/charges/object
it('describes the charge of a payment', function () {
    $payment = stripe()->paymentIntents->create(confirmed('pm_card_amex', ['metadata' => ['order' => '7'], 'description' => 'Mug', 'receipt_email' => 'sam@shop.test', 'transfer_group' => 'g']));
    stripe()->paymentIntents->update($payment->id, ['description' => 'Changed', 'metadata' => ['a' => 'b']]);
    $charge = charge($payment->id);

    expect($charge->id)->toBe($payment->latest_charge)
        ->and($charge->toArray())->toMatchArray([
            'object' => 'charge', 'amount' => 10000, 'amount_captured' => 10000, 'amount_refunded' => 0, 'captured' => true, 'paid' => true, 'refunded' => false,
            'status' => 'succeeded', 'currency' => 'gbp', 'payment_intent' => $payment->id, 'payment_method' => $payment->payment_method, 'customer' => null,
            // Changing the payment afterwards does not change these. Checked in Stripe test mode on 2026-12-28.
            'description' => 'Mug', 'metadata' => ['order' => '7'], 'receipt_email' => 'sam@shop.test', 'transfer_group' => 'g', 'failure_code' => null,
        ])
        ->and($charge->receipt_url)->toStartWith('https://pay.stripe.com/receipts/')
        ->and($charge->outcome->type)->toBe('authorized')
        ->and($charge->payment_method_details->type)->toBe('card')
        ->and($charge->payment_method_details->card->brand)->toBe('amex')
        ->and($charge->payment_method_details->card->last4)->toBe('8431');
});

it('follows the money in the charge', function () {
    $id = authorised();
    expect(charge($id)->toArray())->toMatchArray(['status' => 'succeeded', 'paid' => true, 'captured' => false, 'amount_captured' => 0, 'refunded' => false, 'balance_transaction' => null]);

    expect(charge($id)->payment_method_details->card->toArray()['capture_before'] ?? null)->toBe(Version::isBefore('2023-10-16') ? null : charge($id)->created + 604800)
        ->and(charge(paid())->payment_method_details->card->toArray())->not->toHaveKey('capture_before');

    stripe()->paymentIntents->capture($id);
    expect(charge($id)->toArray())->toMatchArray(['captured' => true, 'amount_captured' => 10000])
        ->and(charge($id)->balance_transaction)->toStartWith('txn_');

    stripe()->refunds->create(['payment_intent' => $id, 'amount' => 4000]);
    expect(charge($id)->toArray())->toMatchArray(['amount_refunded' => 4000, 'refunded' => false]);

    stripe()->refunds->create(['payment_intent' => $id]);
    expect(charge($id)->toArray())->toMatchArray(['amount_refunded' => 10000, 'refunded' => true]);
});

// The older version counts money that was released as refunded. Checked in Stripe test mode on 2026-12-28.
it('shows money that was held but never taken as each API version does', function () {
    stripe()->paymentIntents->capture($part = authorised(), ['amount_to_capture' => 4000]);
    stripe()->paymentIntents->cancel($none = authorised());

    expect(charge($part)->toArray())->toMatchArray(['amount_captured' => 4000, 'amount_refunded' => Version::isBefore('2025-03-31.basil') ? 6000 : 0, 'refunded' => false])
        ->and(charge($none)->toArray())->toMatchArray(['amount_captured' => 0, 'amount_refunded' => Version::isBefore('2025-03-31.basil') ? 10000 : 0, 'refunded' => Version::isBefore('2025-03-31.basil')]);
});

it('says why a charge failed', function (string $card, string $code, string $reason) {
    $id = stripe()->paymentIntents->create(['amount' => 10000, 'currency' => 'gbp'])->id;
    thrownBy(fn () => stripe()->paymentIntents->confirm($id, ['payment_method' => $card, 'return_url' => 'https://shop.test']));
    $charge = charge($id);

    expect($charge->toArray())->toMatchArray(['status' => 'failed', 'paid' => false, 'captured' => false, 'amount_captured' => 0, 'failure_code' => $code, 'receipt_url' => null])
        ->and($charge->outcome->toArray())->toMatchArray(['type' => 'issuer_declined', 'network_status' => 'declined_by_network', 'reason' => $reason])
        ->and($charge->payment_method)->toStartWith('pm_');
})->with([
    ['pm_card_visa_chargeDeclinedInsufficientFunds', 'card_declined', 'insufficient_funds'],
    ['pm_card_chargeDeclinedExpiredCard', 'expired_card', 'expired_card'],
]);

it('keeps the charge as it was when the card changes later', function () {
    $card = savedCard($customer = customer());
    $id = stripe()->paymentIntents->create(confirmed($card, ['customer' => $customer]))->id;
    stripe()->paymentMethods->update($card, ['billing_details' => ['name' => 'Later'], 'card' => ['exp_month' => 1, 'exp_year' => (int) date('Y') + 3]]);

    expect(charge($id)->billing_details->name)->toBeNull()
        ->and(charge($id)->payment_method_details->card->exp_month)->toBe(12)
        ->and(charge($id)->customer)->toBe($customer);
});

it('has the charge of a payment made in the browser', function () {
    $id = stripe()->paymentIntents->create(['amount' => 10000, 'currency' => 'gbp'])->id;
    $this->fake->browser($id)->declines('insufficient_funds');
    expect(charge($id)->failure_code)->toBe('card_declined');

    $this->fake->browser($id)->pays();
    expect(charge($id)->status)->toBe('succeeded');
});
