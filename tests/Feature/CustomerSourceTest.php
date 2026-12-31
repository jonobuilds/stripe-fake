<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** A customer with a card in the old way, in an account that still takes card tokens. */
function customerWithOldCard(string $token = 'tok_visa'): string
{
    test()->fake->acceptsCardTokens();

    return stripe()->customers->create(['source' => $token])->id;
}

function oldCard(string $customer, string $token): string
{
    return stripe()->customers->createSource($customer, ['source' => $token])->id;
}

it('refuses card tokens for customers, as Stripe does', function (Closure $call) {
    $error = thrownBy(fn () => $call(customer()));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getHttpStatus())->toBe(400)
        ->and($error->getStripeCode())->toBeNull()
        ->and($error->getMessage())->toContain('acceptsCardTokens()');
})->with([
    'createSource' => [fn (string $id) => stripe()->customers->createSource($id, ['source' => 'tok_visa'])],
    'update' => [fn (string $id) => stripe()->customers->update($id, ['source' => 'tok_visa'])],
    'create' => [fn () => stripe()->customers->create(['source' => 'tok_visa'])],
]);

// https://docs.stripe.com/api/cards/create
it('saves a card in an account that still takes card tokens', function () {
    $this->fake->acceptsCardTokens();
    $customer = customer();

    $card = stripe()->customers->createSource($customer, ['source' => 'tok_visa', 'metadata' => ['a' => 'b']]);

    expect($card->id)->toStartWith('card_')
        ->and($card->object)->toBe('card')
        ->and($card->brand)->toBe('Visa')
        ->and($card->last4)->toBe('4242')
        ->and($card->customer)->toBe($customer)
        ->and($card->metadata->toArray())->toBe(['a' => 'b'])
        ->and(stripe()->customers->retrieve($customer)->default_source)->toBe($card->id)
        ->and(stripe()->paymentMethods->retrieve($card->id)->customer)->toBe($customer)
        ->and(eventTypes())->toBe(['customer.created', 'customer.source.created', 'customer.updated']);
});

// https://docs.stripe.com/testing#declined-payments
it('refuses to save a card that the bank declines', function () {
    $this->fake->acceptsCardTokens();
    $customer = customer();

    expect(thrownBy(fn () => stripe()->customers->createSource($customer, ['source' => 'tok_visa_chargeDeclined'])))->toBeInstanceOf(CardException::class)
        ->and(stripe()->customers->allSources($customer)->data)->toBe([]);
});

it('does not take the details of a card as a source', function () {
    saysUnsupported('test tokens', fn () => stripe()->customers->createSource(customer(), ['source' => ['object' => 'card', 'number' => '4242424242424242', 'exp_month' => 1, 'exp_year' => 2035]]));
});

// https://docs.stripe.com/api/cards/list
it('lists the default source first and then the newest', function () {
    $customer = customerWithOldCard();
    $first = stripe()->customers->retrieve($customer)->default_source;
    $second = oldCard($customer, 'tok_mastercard');
    $third = oldCard($customer, 'tok_amex');
    $bank = oldCard($customer, 'btok_us_verified');
    $ids = fn (array $params = []): array => array_column(stripe()->customers->allSources($customer, $params)->data, 'id');

    expect($ids())->toBe([$first, $bank, $third, $second])
        ->and($ids(['object' => 'card']))->toBe([$first, $third, $second])
        ->and($ids(['object' => 'bank_account']))->toBe([$bank])
        ->and($ids(['limit' => 1, 'starting_after' => $first]))->toBe([$bank])
        ->and(stripe()->customers->retrieve($customer, ['expand' => ['sources']])->sources->total_count)->toBe(4)
        ->and(stripe()->customers->retrieve($customer, ['expand' => ['default_source']])->default_source->last4)->toBe('4242');

    stripe()->customers->update($customer, ['default_source' => $third]);

    expect($ids())->toBe([$third, $bank, $second, $first]);
});

// https://docs.stripe.com/api/cards/update
it('changes a card and keeps its payment method the same', function () {
    $customer = customerWithOldCard();
    $id = stripe()->customers->retrieve($customer)->default_source;

    $card = stripe()->customers->updateSource($customer, $id, ['name' => 'Sam', 'address_zip' => 'LS1 1AA', 'exp_month' => 3, 'exp_year' => 2040, 'metadata' => ['a' => 'b']]);
    $method = stripe()->paymentMethods->retrieve($id);

    expect([$card->name, $card->address_zip, $card->exp_month, $card->exp_year])->toBe(['Sam', 'LS1 1AA', 3, 2040])
        ->and($method->billing_details->name)->toBe('Sam')
        ->and($method->billing_details->address->postal_code)->toBe('LS1 1AA')
        ->and($method->card->exp_year)->toBe(2040)
        ->and($method->metadata->toArray())->toBe([])
        ->and(eventTypes())->toContain('customer.source.updated')
        ->and(thrownBy(fn () => stripe()->customers->updateSource($customer, $id, ['account_holder_name' => 'Sam']))->getStripeCode())->toBe('parameter_unknown');
});

// https://docs.stripe.com/api/cards/delete
it('makes the newest other source the default when the default is deleted', function () {
    $customer = customerWithOldCard();
    $first = stripe()->customers->retrieve($customer)->default_source;
    oldCard($customer, 'tok_mastercard');
    $newest = oldCard($customer, 'tok_amex');

    expect(stripe()->customers->deleteSource($customer, $first)->toArray())->toBe(['id' => $first, 'object' => 'card', 'deleted' => true])
        ->and(stripe()->customers->retrieve($customer)->default_source)->toBe($newest)
        ->and(thrownBy(fn () => stripe()->customers->retrieveSource($customer, $first))->getHttpStatus())->toBe(404);
});

it('replaces the default card when a customer gets a new source', function () {
    $customer = customerWithOldCard();
    $old = stripe()->customers->retrieve($customer)->default_source;

    $new = stripe()->customers->update($customer, ['source' => 'tok_mastercard'])->default_source;

    expect($new)->not->toBe($old)
        ->and(array_column(stripe()->customers->allSources($customer)->data, 'id'))->toBe([$new]);
});

it('keeps the sources of one customer from another', function () {
    $card = stripe()->customers->retrieve(customerWithOldCard())->default_source;
    $other = customer();

    expect(thrownBy(fn () => stripe()->customers->retrieveSource($other, $card))->getStripeCode())->toBe('resource_missing')
        ->and(thrownBy(fn () => stripe()->customers->update($other, ['default_source' => $card]))->getStripeCode())->toBe('resource_missing');
});

// https://docs.stripe.com/payments/payment-methods/migrate-from-legacy-cards-sources
it('pays with the default source of the customer when a payment names nothing', function () {
    $customer = customerWithOldCard();
    $card = stripe()->customers->retrieve($customer)->default_source;

    $payment = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'customer' => $customer, 'confirm' => true, 'return_url' => 'https://shop.test']);
    $charge = stripe()->charges->retrieve($payment->latest_charge);

    expect($payment->status)->toBe('succeeded')
        ->and($payment->payment_method)->toBeNull()
        ->and($payment->source)->toBe($card)
        ->and($charge->payment_method)->toBe($card)
        ->and($charge->payment_method_details->card->last4)->toBe('4242');
});

it('pays with a card that is named as a source or as a payment method', function (string $name) {
    $customer = customerWithOldCard();
    $card = oldCard($customer, 'tok_mastercard');

    $payment = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'customer' => $customer, $name => $card]);
    $payment = stripe()->paymentIntents->confirm($payment->id, ['return_url' => 'https://shop.test']);

    expect($payment->status)->toBe('succeeded')
        ->and($payment->{$name})->toBe($card);
})->with(['source', 'payment_method']);

it('declines a card that was saved in the old way', function () {
    $customer = customerWithOldCard('tok_chargeCustomerFail');

    $error = thrownBy(fn () => stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'customer' => $customer, 'confirm' => true, 'return_url' => 'https://shop.test']));

    expect($error)->toBeInstanceOf(CardException::class)
        ->and($error->getDeclineCode())->toBe('generic_decline')
        ->and($error->getError()->source->object)->toBe('card');
});

// https://docs.stripe.com/api/subscriptions/create#create_subscription-default_source
it('bills a subscription from the card that comes first', function () {
    $customer = customerWithOldCard();
    $named = oldCard($customer, 'tok_mastercard');
    $method = stripe()->paymentMethods->attach('pm_card_amex', ['customer' => $customer])->id;
    $paidBy = function (array $params) use ($customer): string {
        $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]]] + $params);
        expect($subscription->status)->toBe('active');

        return $this->fake->lastPayment()->card->last4 ?? stripe()->charges->all(['limit' => 1])->data[0]->payment_method_details->card->last4;
    };

    expect($paidBy([]))->toBe('4242')
        ->and($paidBy(['default_source' => $named]))->toBe('4444')
        ->and($paidBy(['default_source' => $named, 'default_payment_method' => $method]))->toBe('8431');

    stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => $method]]);

    expect($paidBy([]))->toBe('8431')
        ->and($paidBy(['default_source' => $named]))->toBe('4444');
});

it('renews a subscription from the default source, and fails when the card does', function () {
    $customer = customerWithOldCard();
    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]]])->id;
    $this->fake->subscription($subscription)->renews();
    expect(stripe()->subscriptions->retrieve($subscription)->status)->toBe('active');

    stripe()->customers->update($customer, ['source' => 'tok_chargeCustomerFail']);
    $this->fake->subscription($subscription)->renews();

    $invoice = stripe()->invoices->retrieve(stripe()->subscriptions->retrieve($subscription)->latest_invoice);
    expect(stripe()->subscriptions->retrieve($subscription)->status)->toBe('past_due')
        ->and($invoice->status)->toBe('open')
        ->and($invoice->attempt_count)->toBe(1)
        ->and($invoice->next_payment_attempt)->not->toBeNull();

    stripe()->customers->update($customer, ['source' => 'tok_visa']);
    stripe()->invoices->pay($invoice->id);

    expect(stripe()->subscriptions->retrieve($subscription)->status)->toBe('active');
});

// https://docs.stripe.com/api/invoices/pay#pay_invoice-source
it('pays an invoice from a source', function () {
    $customer = customerWithOldCard('tok_chargeCustomerFail');
    $card = oldCard($customer, 'tok_visa');
    $invoice = stripe()->invoices->create(['customer' => $customer, 'currency' => 'gbp']);
    stripe()->invoiceItems->create(['customer' => $customer, 'invoice' => $invoice->id, 'amount' => 1000, 'currency' => 'gbp']);
    stripe()->invoices->finalizeInvoice($invoice->id);

    expect(thrownBy(fn () => stripe()->invoices->pay($invoice->id)))->toBeInstanceOf(CardException::class)
        ->and(stripe()->invoices->pay($invoice->id, ['source' => $card])->status)->toBe('paid');
});

// https://docs.stripe.com/api/charges/create
it('points a charge to a saved card to a payment', function () {
    $customer = customerWithOldCard();

    saysUnsupported('PaymentIntent', fn () => @stripe()->charges->create(['amount' => 1000, 'currency' => 'gbp', 'customer' => $customer]));
});

// https://docs.stripe.com/ach-deprecated
it('saves a bank account, which has to be verified', function () {
    $customer = customer();
    $bank = stripe()->customers->createSource($customer, ['source' => 'btok_us']);

    expect($bank->object)->toBe('bank_account')
        ->and($bank->status)->toBe('new')
        ->and(thrownBy(fn () => stripe()->customers->verifySource($customer, $bank->id, ['amounts' => [1, 2]]))->getStripeCode())->toBe('bank_account_verification_failed')
        ->and(stripe()->customers->verifySource($customer, $bank->id, ['amounts' => [32, 45]])->status)->toBe('verified')
        ->and(array_slice(eventTypes(), -1))->toBe(['customer.source.updated']);
});

it('does not verify a bank account after three wrong attempts', function () {
    $customer = customer();
    $bank = stripe()->customers->createSource($customer, ['source' => 'btok_us'])->id;
    foreach ([1, 2, 3] as $try) {
        thrownBy(fn () => stripe()->customers->verifySource($customer, $bank, ['amounts' => [1, 2]]));
    }

    expect(stripe()->customers->retrieveSource($customer, $bank)->status)->toBe('verification_failed')
        ->and(thrownBy(fn () => stripe()->customers->verifySource($customer, $bank, ['amounts' => [32, 45]]))->getHttpStatus())->toBe(402);
});

it('does not debit a bank account that is a source, as Stripe does not any more', function () {
    $customer = stripe()->customers->create(['source' => 'btok_us_verified'])->id;

    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly(1000, 'usd')]]]);

    expect($subscription->status)->toBe('incomplete')
        ->and(thrownBy(fn () => @stripe()->charges->create(['amount' => 1000, 'currency' => 'usd', 'customer' => $customer]))->getHttpStatus())->toBe(400)
        ->and(thrownBy(fn () => stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'usd', 'customer' => $customer, 'confirm' => true, 'return_url' => 'https://shop.test']))->getStripeCode())->toBe('payment_intent_incompatible_payment_method');
});

it('forgets that the account takes card tokens for the next test', function () {
    $this->fake->acceptsCardTokens();
    StripeFake::finish();
    StripeFake::install();

    stripe()->customers->create(['source' => 'tok_visa']);
})->throws(InvalidRequestException::class);
