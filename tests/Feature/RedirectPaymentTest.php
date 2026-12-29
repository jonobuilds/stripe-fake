<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\PaymentIntent;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** A payment of 20.00 for which the customer goes to another page. */
function redirected(string $type, string $currency = 'eur', array $extra = []): PaymentIntent
{
    onlySince(['revolut_pay' => '2023-10-16', 'amazon_pay' => '2024-04-10', 'twint' => '2024-04-10', 'pay_by_bank' => '2025-02-24.acacia'][$type] ?? '2023-08-16');

    return stripe()->paymentIntents->create($extra + [
        'amount' => 2000, 'currency' => $currency, 'confirm' => true, 'return_url' => 'https://example.com/back',
        'payment_method_data' => ['type' => $type, 'billing_details' => ['email' => 'sam@example.com']],
    ] + methodTypes($type));
}

const PAGES = [
    ['amazon_pay', 'gbp'], ['bancontact', 'eur'], ['eps', 'eur'], ['ideal', 'eur'], ['klarna', 'gbp'],
    ['p24', 'pln'], ['pay_by_bank', 'gbp'], ['paypal', 'eur'], ['revolut_pay', 'gbp'], ['twint', 'chf'],
];

// https://docs.stripe.com/payments/payment-methods/payment-method-support
it('sends the customer to another page to pay', function (string $type, string $currency) {
    $payment = redirected($type, $currency);
    $sent = listenTo(fn () => $this->fake->browser($payment->id)->completesAuthentication());
    $after = stripe()->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]);

    expect([$payment->status, $payment->next_action->type, $payment->next_action->redirect_to_url->return_url])->toBe(['requires_action', 'redirect_to_url', 'https://example.com/back'])
        ->and($after->status)->toBe('succeeded')
        ->and([substr($after->latest_charge->id, 0, 3), $after->latest_charge->status, $after->latest_charge->payment_method_details->type])->toBe(['py_', 'succeeded', $type])
        ->and($sent)->toBe(['payment_intent.succeeded', 'charge.succeeded'])
        ->and($this->fake->captured($currency))->toBe(2000);
})->with(PAGES);

it('tells how the customer did not approve a payment', function (string $type, string $currency, string $code, bool $leavesCharge) {
    $payment = redirected($type, $currency);
    $sent = listenTo(fn () => $this->fake->browser($payment->id)->failsAuthentication());
    $after = stripe()->paymentIntents->retrieve($payment->id);

    expect([$after->status, $after->last_payment_error->code, $after->last_payment_error->payment_method_type])->toBe(['requires_payment_method', $code, $type])
        ->and($after->latest_charge !== null)->toBe($leavesCharge)
        ->and($sent)->toBe($leavesCharge ? ['payment_intent.payment_failed', 'charge.failed'] : ['payment_intent.payment_failed']);
})->with([
    ['ideal', 'eur', 'payment_method_customer_decline', false],
    ['p24', 'eur', 'payment_intent_authentication_failure', false],
    ['bancontact', 'eur', 'payment_method_provider_decline', true],
    ['paypal', 'eur', 'payment_intent_authentication_failure', true],
    ['revolut_pay', 'gbp', 'payment_method_customer_decline', true],
]);

it('lets a customer choose another page in the browser', function () {
    $id = stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'gbp'])->id;
    $this->fake->browser($id)->leaves('klarna');
    $this->fake->browser($id)->failsAuthentication();
    $this->fake->browser($id)->pays('paypal');

    expect(stripe()->paymentIntents->retrieve($id, ['expand' => ['payment_method']])->payment_method->type)->toBe('paypal')
        ->and($this->fake->captured('gbp'))->toBe(2000);
});

it('pays in the only way that a payment takes', function () {
    $id = stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'gbp'] + methodTypes('klarna'))->id;
    $this->fake->browser($id)->pays();

    expect(stripe()->paymentIntents->retrieve($id, ['expand' => ['payment_method']])->payment_method->type)->toBe('klarna');
});

it('holds the money of a payment on another page', function () {
    $payment = redirected('klarna', 'gbp', ['capture_method' => 'manual']);
    $this->fake->browser($payment->id)->completesAuthentication();
    $held = stripe()->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]);

    expect([$held->status, $held->latest_charge->status, $held->latest_charge->captured, $held->latest_charge->amount_captured])->toBe(['requires_capture', 'succeeded', false, 0])
        ->and(stripe()->paymentIntents->capture($payment->id, ['amount_to_capture' => 1500])->amount_received)->toBe(1500);
});

it('refunds a payment on another page later', function () {
    $payment = redirected('klarna', 'gbp');
    $this->fake->browser($payment->id)->completesAuthentication();
    $refund = stripe()->refunds->create(['payment_intent' => $payment->id]);

    expect([$refund->status, $refund->pending_reason])->toBe(['pending', Version::isBefore('2025-08-27.basil') ? null : 'processing']);
    $this->fake->lastRefund()->succeeds();
    expect(stripe()->refunds->retrieve($refund->id)->status)->toBe('succeeded')
        ->and(stripe()->charges->retrieve(stripe()->paymentIntents->retrieve($payment->id)->latest_charge)->refunded)->toBeTrue();
});

it('makes a payment method before the payment', function () {
    $method = stripe()->paymentMethods->create(['type' => 'ideal', 'billing_details' => ['name' => 'Sam']]);
    $payment = stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'eur', 'confirm' => true, 'payment_method' => $method->id, 'return_url' => 'https://example.com'] + methodTypes('ideal', 'card'));

    expect([$method->type, $payment->status])->toBe(['ideal', 'requires_action']);
});

it('refuses a payment on another page as Stripe does', function (Closure $call, array $refused) {
    expect(refusal($call))->toBe($refused);
})->with([
    'iDEAL in pounds' => [fn () => redirected('ideal', 'gbp'), [400, null, 'currency']],
    'no way back' => [fn () => stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'eur', 'confirm' => true, 'payment_method_data' => ['type' => 'ideal']] + methodTypes('ideal')), [400, null, null]],
    'manual capture' => [fn () => redirected('ideal', extra: ['capture_method' => 'manual']), [400, null, null]],
    'P24 without an address' => [fn () => redirected('p24', extra: ['payment_method_data' => ['type' => 'p24']]), [400, 'parameter_missing', 'payment_method_data[billing_details][email]']],
    'a P24 payment method without an address' => [fn () => stripe()->paymentMethods->create(['type' => 'p24']), [400, 'parameter_missing', 'billing_details[email]']],
    'another type' => [fn () => redirected('klarna', extra: methodTypes('card')), [400, null, null]],
]);

it('names what it does not know about payments on another page', function (Closure $call, string $named) {
    $error = thrownBy($call);

    expect($error)->toBeInstanceOf(UnsupportedRequest::class)->and($error->getMessage())->toContain($named);
    StripeFake::finish();
})->with([
    'saving it' => [fn () => redirected('klarna', extra: ['customer' => customer(), 'setup_future_usage' => 'off_session']), 'setup_future_usage'],
    'without the customer' => [fn () => redirected('klarna', extra: ['off_session' => true]), 'off_session'],
    'attaching it' => [fn () => stripe()->paymentMethods->attach(stripe()->paymentMethods->create(['type' => 'klarna'])->id, ['customer' => customer()]), 'klarna'],
    'without redirects' => [fn () => stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'eur', 'confirm' => true, 'return_url' => 'https://example.com', 'payment_method_data' => ['type' => 'ideal'], 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']]), 'allow_redirects'],
    'another type' => [fn () => redirected('alipay'), 'alipay'],
]);

it('has no decline codes for a payment on another page', function () {
    $id = stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'gbp'] + methodTypes('klarna'))->id;

    expect(fn () => $this->fake->browser($id)->declines())->toThrow(StripeFakeException::class, 'failsAuthentication()');
});
