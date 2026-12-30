<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentMethod;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

function card(array $extra = []): PaymentMethod
{
    return stripe()->paymentMethods->create($extra + ['type' => 'card', 'card' => ['token' => 'tok_visa']]);
}

/** @return list<string> */
function brands(iterable $cards): array
{
    $brands = [];
    foreach ($cards as $card) {
        $brands[] = $card->card->brand;
    }

    return $brands;
}

// https://docs.stripe.com/api/payment_methods/customer_list
it('lists the cards of a customer, newest first', function (bool $isUnderCustomer) {
    $customer = customer();
    $list = fn (array $params = []) => $isUnderCustomer
        ? stripe()->customers->allPaymentMethods($customer, $params)
        : stripe()->paymentMethods->all(['customer' => $customer] + $params);
    expect($list()->data)->toBe([]);

    savedCard($customer);
    $mastercard = savedCard($customer, 'pm_card_mastercard');
    $amex = savedCard($customer, 'pm_card_amex');
    savedCard(customer(), 'pm_card_jcb');
    card();

    expect(brands($list()->data))->toBe(['amex', 'mastercard', 'visa'])
        ->and($list()->url)->toBe($isUnderCustomer ? "/v1/customers/{$customer}/payment_methods" : '/v1/payment_methods')
        ->and(brands($list(['type' => 'card'])->data))->toBe(['amex', 'mastercard', 'visa'])
        ->and(brands($list(['limit' => 1])->data))->toBe(['amex'])
        ->and($list(['limit' => 1])->has_more)->toBeTrue()
        ->and(brands($list(['starting_after' => $amex])->data))->toBe(['mastercard', 'visa'])
        ->and(brands($list(['ending_before' => $mastercard])->data))->toBe(['amex'])
        ->and(brands($list(['limit' => 2])->autoPagingIterator()))->toBe(['amex', 'mastercard', 'visa']);

    stripe()->paymentMethods->detach($mastercard);
    expect(brands($list()->data))->toBe(['amex', 'visa']);

    stripe()->customers->delete($customer);
    $error = thrownBy(fn () => $list());
    expect([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()->param])
        ->toBe($isUnderCustomer ? [404, 'resource_missing', 'id'] : [400, 'resource_missing', 'customer']);
})->with(['under the customer' => true, 'as a filter' => false]);

// https://docs.stripe.com/api/payment_methods/customer
it('finds one card of a customer, and only of that customer', function () {
    $customer = customer();
    $card = savedCard($customer, 'pm_card_amex');
    $another = savedCard(customer());
    $find = fn (string $id) => stripe()->customers->retrievePaymentMethod($customer, $id);

    expect($find($card)->card->brand)->toBe('amex');

    stripe()->paymentMethods->detach($card);
    foreach ([[$card, null, 'customer'], [$another, null, 'customer'], ['pm_nope', 'resource_missing', 'payment_method']] as [$id, $code, $param]) {
        $error = thrownBy(fn () => $find($id));
        expect([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()->param])->toBe([404, $code, $param]);
    }
});

// https://docs.stripe.com/api/payment_methods/create
it('makes a card from a test token', function (string $token, string $brand, string $last4) {
    $card = card(['card' => ['token' => $token]]);

    expect($card->card->brand)->toBe($brand)->and($card->card->last4)->toBe($last4)->and($card->customer)->toBeNull();
})->with([['tok_visa', 'visa', '4242'], ['tok_amex', 'amex', '8431'], ['tok_visa_chargeDeclined', 'visa', '0002'], ['tok_authenticationRequired', 'visa', '3184']]);

it('keeps the billing details and metadata of a new card', function () {
    $customer = customer();
    $id = card(['metadata' => ['a' => 'b'], 'billing_details' => ['name' => 'Sam', 'email' => 'sam@shop.test', 'address' => ['line1' => '1 High St', 'postal_code' => 'LS1', 'country' => 'GB']]])->id;
    $checks = fn () => array_values(stripe()->paymentMethods->retrieve($id)->card->checks->toArray());
    expect($checks())->toBe(['unchecked', 'unchecked', 'unchecked']);

    $card = stripe()->paymentMethods->attach($id, ['customer' => $customer]);

    expect($card->billing_details->toArray())->toMatchArray(['name' => 'Sam', 'email' => 'sam@shop.test', 'phone' => null])
        ->and($card->billing_details->address->toArray())->toMatchArray(['line1' => '1 High St', 'line2' => null, 'postal_code' => 'LS1', 'country' => 'GB'])
        ->and($card->metadata->toArray())->toBe(['a' => 'b'])
        ->and($checks())->toBe(['pass', 'pass', 'pass'])
        ->and(stripe()->paymentIntents->create(confirmed($id, ['customer' => $customer]))->status)->toBe('succeeded');
});

// https://docs.stripe.com/api/payment_methods/update
it('updates a saved card, keeping what the request leaves out', function () {
    $id = savedCard(customer());
    stripe()->paymentMethods->update($id, ['billing_details' => ['name' => 'Sam', 'email' => 'sam@shop.test', 'address' => ['city' => 'Leeds', 'line1' => 'x']], 'metadata' => ['a' => 'b'], 'card' => ['exp_month' => 5, 'exp_year' => 2031]]);
    $card = stripe()->paymentMethods->update($id, ['billing_details' => ['email' => '', 'address' => ['city' => 'York']], 'card' => ['exp_month' => 6]]);

    expect($card->billing_details->toArray())->toMatchArray(['name' => 'Sam', 'email' => null])
        ->and($card->billing_details->address->toArray())->toMatchArray(['city' => 'York', 'line1' => 'x'])
        ->and([$card->card->exp_month, $card->card->exp_year])->toBe([6, 2031])
        ->and($card->metadata->toArray())->toBe(['a' => 'b'])
        ->and(stripe()->paymentMethods->update($id, ['billing_details' => ['address' => '']])->billing_details->address->city)->toBeNull()
        ->and(stripe()->paymentMethods->update($id, ['card' => ['exp_year' => 32]])->card->exp_year)->toBe(2032);
});

it('still updates the card of a deleted customer', function () {
    expect(stripe()->paymentMethods->update(cardOfDeletedCustomer(), ['metadata' => ['a' => 'b']])->metadata->toArray())->toBe(['a' => 'b']);
});

// The codes and params come from Stripe test mode, checked on 2026-12-28.
it('refuses what Stripe refuses about cards', function (Closure $call, int $status, ?string $code, ?string $param) {
    $error = thrownBy($call);

    expect($error)->toBeInstanceOf($status === 402 ? CardException::class : InvalidRequestException::class)
        ->and([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()->param])->toBe([$status, $code, $param]);
})->with([
    'new card without a type' => [fn () => stripe()->paymentMethods->create(['card' => ['token' => 'tok_visa']]), 400, 'parameter_missing', 'type'],
    'new card without a card' => [fn () => stripe()->paymentMethods->create(['type' => 'card']), 400, 'parameter_missing', 'card'],
    'new card for a customer' => [fn () => card(['customer' => customer()]), 400, null, null],
    'update of a card that is not saved' => [fn () => stripe()->paymentMethods->update(card()->id, ['metadata' => ['a' => 'b']]), 400, null, null],
    'update of a detached card' => [fn () => stripe()->paymentMethods->update(stripe()->paymentMethods->detach(savedCard(customer()))->id, ['metadata' => ['a' => 'b']]), 400, null, null],
    'update of an unknown card' => [fn () => stripe()->paymentMethods->update('pm_nope', ['metadata' => ['a' => 'b']]), 404, 'resource_missing', 'payment_method'],
    'month 13' => [fn () => stripe()->paymentMethods->update(savedCard(customer()), ['card' => ['exp_month' => 13]]), 402, 'invalid_expiry_month', 'exp_month'],
    'a past year' => [fn () => stripe()->paymentMethods->update(savedCard(customer()), ['card' => ['exp_month' => 1, 'exp_year' => 2020]]), 402, 'invalid_expiry_year', 'exp_year'],
    'bad email' => [fn () => stripe()->paymentMethods->update(savedCard(customer()), ['billing_details' => ['email' => 'nope']]), 400, 'email_invalid', 'billing_details[email]'],
    'bad country' => [fn () => stripe()->paymentMethods->update(savedCard(customer()), ['billing_details' => ['address' => ['country' => 'Britain']]]), 400, null, 'billing_details[address][country]'],
    'cards of an unknown customer' => [fn () => stripe()->customers->allPaymentMethods('cus_nope'), 404, 'resource_missing', 'id'],
    'cards after an unknown card' => [fn () => stripe()->customers->allPaymentMethods(customer(), ['starting_after' => 'pm_nope']), 400, 'resource_missing', 'starting_after'],
]);

it('stops the test instead of guessing about cards', function (Closure $call, string $named) {
    expect(thrownBy($call))->toBeInstanceOf(UnsupportedRequest::class)
        ->and(thrownBy($call)->getMessage())->toContain($named);
    StripeFake::finish();
})->with([
    'card number' => [fn () => card(['card' => ['number' => '1', 'exp_month' => 1, 'exp_year' => 2030]]), 'a card number. Use a test token, such as tok_visa,'],
    'unknown token' => [fn () => card(['card' => ['token' => 'tok_nope']]), "the token 'tok_nope'"],
    'other type' => [fn () => card(['type' => 'sepa_debit']), 'type=sepa_debit'],
    'list of another type' => [fn () => stripe()->customers->allPaymentMethods(customer(), ['type' => 'sofort']), 'type=sofort'],
    'list without a customer' => [fn () => stripe()->paymentMethods->all(['type' => 'card']), 'a list of payment methods without a customer'],
]);

// Checked in Stripe test mode on 2026-12-28.
it('sends an event when a card changes, and none when it is made or stays the same', function () {
    $id = card()->id;
    stripe()->paymentMethods->attach($id, ['customer' => customer()]);
    stripe()->paymentMethods->update($id, ['metadata' => ['a' => 'b'], 'billing_details' => ['name' => 'Sam']]);
    stripe()->paymentMethods->update($id, ['metadata' => ['a' => 'b']]);

    expect(array_map(fn ($event) => $event->type, $this->fake->events()))->toBe(['customer.created', 'payment_method.attached', 'payment_method.updated'])
        ->and(json_decode($this->fake->lastEvent('payment_method.updated')->payload, true)['data']['previous_attributes'])
        ->toBe(['billing_details' => ['name' => null], 'metadata' => ['a' => null]]);
});

// Checked in Stripe test mode on 2026-12-30.
it('keeps whether a card may be shown again', function () {
    $card = stripe()->paymentMethods->create(['type' => 'card', 'card' => ['token' => 'tok_visa'], 'allow_redisplay' => 'limited']);
    $customer = stripe()->customers->create()->id;
    stripe()->paymentMethods->attach($card->id, ['customer' => $customer]);

    expect($card->allow_redisplay)->toBe('limited')
        ->and(stripe()->customers->allPaymentMethods($customer, ['allow_redisplay' => 'always'])->data)->toBe([])
        ->and(stripe()->paymentMethods->update($card->id, ['allow_redisplay' => 'always'])->allow_redisplay)->toBe('always')
        ->and(stripe()->customers->allPaymentMethods($customer, ['allow_redisplay' => 'always'])->data)->toHaveCount(1);
})->skip(fn () => Version::isBefore('2024-04-10'), 'This API version has no allow_redisplay.');
