<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;

/* Checked in Stripe test mode on 2026-12-31. */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** @return array{int, ?string, ?string, string} */
function refusedFor(Closure $call): array
{
    $error = thrownBy($call);

    return [...refusal(fn () => throw $error), preg_replace('/^\[req_\w+\] /', '', $error->getMessage())];
}

it('refuses metadata that Stripe does not keep', function (array $metadata, string $message) {
    expect(refusedFor(fn () => stripe()->customers->create(['metadata' => $metadata])))->toBe([400, null, 'metadata', $message]);
})->with([
    'a long value' => [['k' => str_repeat('x', 501)], 'Metadata values can have up to 500 characters, but you passed in a value that is 501 characters. Invalid value: xxxx...xxxx'],
    'a long key' => [[str_repeat('k', 41) => 'v'], 'Metadata keys can have up to 40 characters, but you passed in a key that is 41 characters. Invalid key: '.str_repeat('k', 41)],
    'too many keys' => [array_fill(1, 51, 'v'), "Metadata can have up to 50 keys, but you've set 51."],
    'something inside' => [['a' => ['b' => 'c']], 'Metadata values must be strings, but for key `a` you passed in a value of type `hash`.'],
    'brackets' => [['a[b]' => 'c'], 'Metadata values must be strings, but for key `a` you passed in a value of type `hash`.'],
]);

it('counts the metadata that is already there', function () {
    $id = stripe()->customers->create(['metadata' => array_fill(1, 50, str_repeat('é', 500))])->id;

    expect(refusal(fn () => stripe()->customers->update($id, ['metadata' => ['one' => 'more']]))[0])->toBe(400)
        ->and(stripe()->customers->update($id, ['metadata' => ['1' => '', 'one' => 'more']])->metadata->count())->toBe(50);
});

it('names the parameter that holds the metadata', function () {
    $create = fn () => session(['payment_intent_data' => ['metadata' => ['k' => str_repeat('x', 501)]]]);

    expect(refusal($create))->toBe([400, null, 'payment_intent_data[metadata]']);
});

it('refuses what is no email address', function (Closure $call, string $param) {
    expect(refusedFor($call))->toBe([400, 'email_invalid', $param, 'Invalid email address: nope']);
})->with([
    'customer' => [fn () => stripe()->customers->create(['email' => 'nope']), 'email'],
    'changed customer' => [fn () => stripe()->customers->update(customer(), ['email' => 'nope']), 'email'],
    'receipt' => [fn () => stripe()->paymentIntents->create(['amount' => 500, 'currency' => 'gbp', 'receipt_email' => 'nope']), 'receipt_email'],
    'Checkout' => [fn () => session(['customer_email' => 'nope']), 'customer_email'],
]);

it('refuses text that is too long', function (Closure $call, string $param, int $most) {
    expect(refusedFor($call))->toBe([400, null, $param, "Invalid string: nnnn...nnnn; must be at most {$most} characters"]);
})->with([
    [fn () => stripe()->customers->create(['name' => str_repeat('n', 257)]), 'name', 256],
    [fn () => stripe()->customers->create(['description' => str_repeat('n', 5001)]), 'description', 5000],
    [fn () => stripe()->products->create(['name' => str_repeat('n', 251)]), 'name', 250],
    [fn () => stripe()->paymentIntents->create(['amount' => 500, 'currency' => 'gbp', 'description' => str_repeat('n', 1001)]), 'description', 1000],
    [fn () => session(['client_reference_id' => str_repeat('n', 201)]), 'client_reference_id', 200],
]);

it('takes text of exactly the longest length', function () {
    expect(mb_strlen(stripe()->customers->create(['name' => str_repeat('é', 256), 'phone' => str_repeat('1', 20)])->name))->toBe(256)
        ->and(refusal(fn () => stripe()->customers->create(['phone' => str_repeat('1', 21)])))->toBe([400, null, 'phone']);
});

it('refuses a page without a full address', function (string $name, string $url, string $message) {
    expect(refusedFor(fn () => session([$name => $url])))->toBe([400, 'url_invalid', $name, $message]);
})->with([
    ['success_url', '/thanks', 'Not a valid URL'],
    ['success_url', 'example.com/thanks', 'Invalid URL: An explicit scheme (such as https) must be provided.'],
    ['cancel_url', '/back', 'Not a valid URL'],
]);

it('takes the address of an app or of your own computer', function (string $url) {
    expect(session(['success_url' => $url])->success_url)->toBe($url);
})->with(['myapp://done', 'http://localhost:8000/ok?session={CHECKOUT_SESSION_ID}']);

it('charges whole amounts only in a currency that lost its smaller unit', function (string $currency) {
    expect(refusal(fn () => stripe()->paymentIntents->create(['amount' => 500050, 'currency' => $currency]))[0])->toBe(400)
        ->and(stripe()->paymentIntents->create(['amount' => 500000, 'currency' => $currency])->amount)->toBe(500000);
})->with(['isk', 'ugx']);

it('keeps to the limits of a payment method', function (string $type, string $currency, int $amount, string $code) {
    $create = fn (int $amount) => stripe()->paymentIntents->create(['amount' => $amount, 'currency' => $currency] + methodTypes($type));

    expect(refusal(fn () => $create($amount)))->toBe([400, $code, 'amount'])
        ->and($create($code === 'amount_too_small' ? $amount + 1 : $amount - 1)->status)->toBe('requires_payment_method');
})->with([
    ['affirm', 'usd', 3499, 'amount_too_small'], ['affirm', 'usd', 3_000_001, 'amount_too_large'],
    ['alma', 'eur', 4999, 'amount_too_small'], ['twint', 'chf', 500_001, 'amount_too_large'],
    ['zip', 'usd', 3499, 'amount_too_small'], ['konbini', 'jpy', 300_001, 'amount_too_large'],
]);

it('leaves out a payment method that does not take the amount', function () {
    $payment = stripe()->paymentIntents->create(['amount' => 3000, 'currency' => 'usd', 'allowed_payment_method_types' => ['card', 'affirm']]);

    expect($payment->payment_method_types)->toBe(['card'])
        ->and(stripe()->paymentIntents->update($payment->id, ['amount' => 5000])->payment_method_types)->toBe(['card', 'affirm']);
})->skip(fn () => Version::isBefore('2026-09-30.endive'), 'This API version has payment_method_types.');

it('does not offer it on the page either', function () {
    $session = session(methodTypes('card', 'affirm') + ['line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'usd', 'unit_amount' => 3000, 'product_data' => ['name' => 'Desk']]]]]);

    expect($session->payment_method_types)->toBe(['card'])
        ->and(fn () => $this->fake->checkout($session->id)->completes('affirm'))->toThrow(StripeFakeException::class, 'does not offer affirm');
});
