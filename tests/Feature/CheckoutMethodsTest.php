<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Checkout\Session;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** A page that sells something for 20.00. */
function pageFor(array $types, string $currency = 'gbp', array $extra = []): Session
{
    return stripe()->checkout->sessions->create($extra + [
        'mode' => 'payment', 'success_url' => 'https://example.com',
        'line_items' => [['quantity' => 1, 'price_data' => ['currency' => $currency, 'unit_amount' => 2000, 'product_data' => ['name' => 'Mug']]]],
    ] + ($types === [] ? [] : methodTypes(...$types)));
}

function planPageFor(array $types, array $extra = []): Session
{
    return stripe()->checkout->sessions->create($extra + [
        'mode' => 'subscription', 'success_url' => 'https://example.com', 'line_items' => [['quantity' => 1, 'price' => weekly(2000)]],
    ] + methodTypes(...$types));
}

function pageNow(Session $session): Session
{
    return stripe()->checkout->sessions->retrieve($session->id);
}

// https://docs.stripe.com/payments/checkout/fulfill-orders#delayed-notification
it('completes a page before the money of a direct debit is there', function () {
    $session = pageFor(['bacs_debit']);
    $sent = listenTo(fn () => $this->fake->checkout($session->id)->completes('pm_bacsDebit_success'));

    expect([pageNow($session)->status, pageNow($session)->payment_status])->toBe(['complete', 'unpaid'])
        ->and($sent)->toContain('payment_intent.processing')->toContain('checkout.session.completed')->not->toContain('payment_intent.succeeded');

    $later = listenTo(fn () => $this->fake->lastPayment()->settles());
    expect($later)->toBe(['payment_intent.succeeded', 'charge.succeeded', 'checkout.session.async_payment_succeeded'])
        ->and(pageNow($session)->payment_status)->toBe('paid');
});

it('says when the money for a page does not come', function () {
    $session = pageFor(['bacs_debit']);
    $this->fake->checkout($session->id)->completes('pm_bacsDebit_insufficientFunds');
    $later = listenTo(fn () => $this->fake->lastPayment()->failsToSettle());

    expect($later)->toBe(['payment_intent.payment_failed', 'charge.failed', 'checkout.session.async_payment_failed'])
        ->and([pageNow($session)->status, pageNow($session)->payment_status])->toBe(['complete', 'unpaid']);
});

it('subscribes on a page by direct debit', function () {
    $session = planPageFor(['card', 'bacs_debit']);
    $this->fake->checkout($session->id)->completes('pm_bacsDebit_success');
    $now = pageNow($session);
    $subscription = stripe()->subscriptions->retrieve($now->subscription, ['expand' => ['default_payment_method', 'latest_invoice']]);

    expect([$now->status, $now->payment_status, $subscription->status, $subscription->latest_invoice->status])->toBe(['complete', 'unpaid', 'active', 'open'])
        ->and($subscription->default_payment_method->type)->toBe('bacs_debit');

    $later = listenTo(fn () => $this->fake->lastPayment()->settles());
    expect($later)->toBe(['payment_intent.succeeded', 'charge.succeeded', 'invoice.updated', 'invoice.paid', 'invoice.payment_succeeded', 'checkout.session.async_payment_succeeded'])
        ->and(pageNow($session)->payment_status)->toBe('paid');

    $this->fake->subscription($subscription->id)->renews();
    expect(listenTo(fn () => $this->fake->lastPayment()->settles()))->not->toContain('checkout.session.async_payment_succeeded')
        ->and($this->fake->captured('gbp'))->toBe(4000);
});

it('saves a bank account on a page', function (string $account, string $type) {
    $customer = customer();
    $session = stripe()->checkout->sessions->create(['mode' => 'setup', 'customer' => $customer, 'success_url' => 'https://example.com'] + methodTypes($type));
    $this->fake->checkout($session->id)->completes($account);

    expect([pageNow($session)->status, pageNow($session)->payment_status])->toBe(['complete', 'no_payment_required'])
        ->and(stripe()->customers->allPaymentMethods($customer)->data[0]->type)->toBe($type)
        ->and(stripe()->setupIntents->retrieve($session->setup_intent)->status)->toBe('succeeded');
})->with([['pm_bacsDebit_success', 'bacs_debit'], ['pm_sepaDebit_success_de', 'sepa_debit'], ['pm_usBankAccount_success', 'us_bank_account']]);

it('pays on another page after Checkout', function (string $type, string $currency) {
    $session = pageFor([$type], $currency);
    $sent = listenTo(fn () => $this->fake->checkout($session->id)->completes($type));
    $payment = stripe()->paymentIntents->retrieve(pageNow($session)->payment_intent, ['expand' => ['latest_charge']]);

    expect(pageNow($session)->payment_status)->toBe('paid')
        ->and([$payment->status, $payment->latest_charge->payment_method_details->type])->toBe(['succeeded', $type])
        ->and($sent)->toBe(['payment_intent.created', 'payment_intent.requires_action', 'payment_intent.succeeded', 'charge.succeeded', 'checkout.session.completed']);
})->with([['klarna', 'gbp'], ['ideal', 'eur'], ['p24', 'pln']]);

it('takes any method that it knows on a page that names none', function () {
    $session = pageFor([]);
    $this->fake->checkout($session->id)->completes('klarna');

    expect(pageNow($session)->payment_status)->toBe('paid');
});

it('says what a page does not have', function (Closure $open, string $method, string $named) {
    $session = $open();

    expect(fn () => $this->fake->checkout($session->id)->completes($method))->toThrow(StripeFakeException::class, $named)
        ->and(pageNow($session)->status)->toBe('open');
})->with([
    'a type that it does not name' => [fn () => pageFor(['card']), 'pm_bacsDebit_success', 'bacs_debit'],
    'a card where it names another type' => [fn () => pageFor(['klarna']), 'pm_card_visa', 'card'],
    'another currency' => [fn () => pageFor([]), 'pm_sepaDebit_success_de', 'eur'],
    'something unknown' => [fn () => pageFor([]), 'pm_bacsDebit_nope', 'pm_bacsDebit_nope'],
    'EPS for a plan' => [fn () => planPageFor(['card', 'eps']), 'eps', 'by subscriptions'],
    'Boleto for a plan' => [fn () => planPageFor(['card', 'boleto']), 'boleto', 'mandate'],
    'an invoice by direct debit' => [fn () => pageFor(['bacs_debit'], extra: ['customer' => customer(), 'invoice_creation' => ['enabled' => true]]), 'pm_bacsDebit_success', 'invoice_creation'],
]);

it('is past due when the money for a subscription on a page does not come', function () {
    $session = planPageFor(['bacs_debit']);
    $this->fake->checkout($session->id)->completes('pm_bacsDebit_insufficientFunds');
    $later = listenTo(fn () => $this->fake->lastPayment()->failsToSettle());
    $subscription = stripe()->subscriptions->retrieve(pageNow($session)->subscription, ['expand' => ['latest_invoice']]);

    expect([$subscription->status, $subscription->latest_invoice->status, $subscription->latest_invoice->next_payment_attempt])->toBe(['past_due', 'open', null])
        ->and($later)->toContain('invoice.payment_failed')->toContain('checkout.session.async_payment_failed')->not->toContain('invoice.updated');
});
