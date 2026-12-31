<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\SetupIntent;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

const AGREED_LATER = ['mandate_data' => ['customer_acceptance' => ['type' => 'offline']]];

/** A setup that waits for the customer on the page of the provider. */
function savingBy(string $type, array $extra = AGREED_LATER): SetupIntent
{
    return stripe()->setupIntents->create($extra + ['customer' => customer(), 'confirm' => true, 'return_url' => 'https://example.com/back', 'payment_method_data' => ['type' => $type, 'billing_details' => ['name' => 'Ada', 'email' => 'ada@example.com']]] + ($type === 'klarna' ? ['payment_method_options' => ['klarna' => ['currency' => 'gbp', 'subscriptions' => [['interval' => 'month', 'next_billing' => ['amount' => 2000, 'date' => '2027-02-01'], 'reference' => 'plan']]]]] : []) + methodTypes($type));
}

/** @return array{string, string} A customer who has saved this type, which is their default, and the ID of the payment method. */
function savedBy(string $type): array
{
    $setup = stripe()->setupIntents->create(['customer' => $customer = customer()] + methodTypes($type));
    test()->fake->browserSetup($setup->id)->saves($type);
    $method = stripe()->setupIntents->retrieve($setup->id)->payment_method;
    stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => $method]]);

    return [$customer, $method];
}

/** @return array<string, mixed> A payment of 20.00 with a saved payment method. */
function laterBy(string $type, string $customer, string $method, array $extra = ['off_session' => true]): array
{
    return $extra + ['amount' => 2000, 'currency' => 'gbp', 'confirm' => true, 'customer' => $customer, 'payment_method' => $method] + methodTypes($type);
}

// https://docs.stripe.com/payments/paypal/set-up-future-payments
it('saves a payment method through a setup and charges it later', function (string $type) {
    $setup = savingBy($type);
    $sent = listenTo(fn () => $this->fake->browserSetup($setup->id)->completesAuthentication());
    $after = stripe()->setupIntents->retrieve($setup->id, ['expand' => ['payment_method']]);
    $payment = stripe()->paymentIntents->create(laterBy($type, $setup->customer, $after->payment_method->id));

    expect([$setup->status, $setup->next_action->type, substr($setup->mandate, 0, 8)])->toBe(['requires_action', 'redirect_to_url', 'mandate_'])
        ->and([$after->status, $after->payment_method->type, $after->payment_method->customer])->toBe(['succeeded', $type, $setup->customer])
        ->and($sent)->toContain('payment_method.attached')->toContain('setup_intent.succeeded')
        ->and([$payment->status, $this->fake->captured('gbp')])->toBe(['succeeded', 2000]);
})->with(['paypal', 'klarna']);

it('saves a payment method while it pays', function () {
    $payment = stripe()->paymentIntents->create(AGREED_LATER + [
        'amount' => 2000, 'currency' => 'gbp', 'confirm' => true, 'customer' => $customer = customer(), 'setup_future_usage' => 'off_session', 'return_url' => 'https://example.com',
        'payment_method_data' => ['type' => 'paypal'],
    ] + methodTypes('paypal'));
    $this->fake->browser($payment->id)->completesAuthentication();

    expect(stripe()->paymentMethods->retrieve($payment->payment_method)->customer)->toBe($customer)
        ->and(stripe()->paymentIntents->create(laterBy('paypal', $customer, $payment->payment_method))->status)->toBe('succeeded');
});

// Checked in Stripe test mode on 2026-12-30.
it('asks the customer again when they are there', function () {
    [$customer, $method] = savedBy('revolut_pay');

    expect(stripe()->paymentIntents->create(laterBy('revolut_pay', $customer, $method, []))->status)->toBe('requires_action');
})->skip(Version::isBefore('2023-10-16'), 'Stripe has Revolut Pay since 2023-10-16.');

// https://docs.stripe.com/payments/paypal/set-up-future-payments
it('needs to know the device for a saved PayPal while the customer is there', function () {
    [$customer, $method] = savedBy('paypal');
    $pay = fn (array $extra) => stripe()->paymentIntents->create(laterBy('paypal', $customer, $method, $extra));

    expect(refusal(fn () => $pay(['return_url' => 'https://example.com'])))->toBe([400, 'parameter_missing', 'payment_method_options[paypal][risk_correlation_id]'])
        ->and($pay(['payment_method_options' => ['paypal' => ['risk_correlation_id' => 'device-1']]])->status)->toBe('succeeded');
});

it('refuses a payment without the customer when the test says so', function () {
    [$customer, $method] = savedBy('paypal');
    $this->fake->nextConfirmation()->declines();
    $error = thrownBy(fn () => stripe()->paymentIntents->create(laterBy('paypal', $customer, $method)));

    expect([$error->getHttpStatus(), $error->getStripeCode()])->toBe([402, 'payment_method_provider_decline']);
});

// https://docs.stripe.com/payments/ideal/set-up-payment
it('saves the bank account behind iDEAL and Bancontact', function (string $type) {
    $setup = savingBy($type);
    $this->fake->browserSetup($setup->id)->completesAuthentication();
    $attempt = stripe()->setupIntents->retrieve($setup->id, ['expand' => ['latest_attempt']])->latest_attempt->payment_method_details[$type];
    $account = stripe()->paymentMethods->retrieve($attempt->generated_sepa_debit);
    $payment = stripe()->paymentIntents->create(['currency' => 'eur'] + laterBy('sepa_debit', $setup->customer, $account->id));

    expect([$setup->mandate, $account->type, $account->customer, $account->sepa_debit->generated_from->setup_attempt])->toBe([null, 'sepa_debit', $setup->customer, stripe()->setupIntents->retrieve($setup->id)->latest_attempt])
        ->and($payment->status)->toBe('processing');
})->with(['ideal', 'bancontact']);

it('saves the bank account behind a payment by iDEAL', function () {
    $id = stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'eur', 'customer' => $customer = customer(), 'setup_future_usage' => 'off_session'] + methodTypes('ideal'))->id;
    $this->fake->browser($id)->pays('ideal');
    $payment = stripe()->paymentIntents->retrieve($id, ['expand' => ['latest_charge', 'payment_method']]);
    $account = stripe()->paymentMethods->retrieve($payment->latest_charge->payment_method_details->ideal->generated_sepa_debit);

    expect([$payment->payment_method->customer, $account->customer, $account->sepa_debit->generated_from->charge])->toBe([null, $customer, $payment->latest_charge->id]);
});

// Checked in Stripe test mode on 2026-12-30.
it('refuses to save what Stripe cannot save', function (Closure $call, array $refused) {
    expect(refusal($call))->toBe($refused);
})->with([
    'nothing agreed' => [fn () => stripe()->paymentIntents->create(laterBy('paypal', customer(), stripe()->paymentMethods->create(['type' => 'paypal'])->id, ['setup_future_usage' => 'off_session', 'return_url' => 'https://example.com'])), [400, 'parameter_missing', null]],
    'nothing agreed in a setup' => [fn () => savingBy('paypal', []), [400, 'parameter_missing', 'mandate_data']],
    'iDEAL without a name' => [fn () => stripe()->paymentIntents->create(AGREED_LATER + ['amount' => 2000, 'currency' => 'eur', 'confirm' => true, 'return_url' => 'https://example.com', 'setup_future_usage' => 'off_session', 'payment_method_data' => ['type' => 'ideal']] + methodTypes('ideal')), [400, 'parameter_missing', null]],
    'Klarna without a currency' => [fn () => savingBy('klarna', ['payment_method_options' => ['klarna' => ['preferred_locale' => 'en-GB']]]), [400, null, 'payment_method_options[klarna][currency]']],
    'EPS' => [fn () => savingBy('eps'), [400, 'setup_intent_invalid_parameter', Version::isBefore('2026-09-30.endive') ? 'payment_method_types' : null]],
    'EPS in a setup that takes any type' => [fn () => stripe()->setupIntents->confirm(stripe()->setupIntents->create(['customer' => customer(), 'automatic_payment_methods' => ['enabled' => true]])->id, AGREED_LATER + ['return_url' => 'https://example.com', 'payment_method_data' => ['type' => 'eps']]), [400, 'setup_intent_invalid_parameter', 'payment_method_types']],
    'EPS in a payment' => [fn () => stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'eur', 'confirm' => true, 'return_url' => 'https://example.com', 'setup_future_usage' => 'off_session', 'payment_method_data' => ['type' => 'eps']] + methodTypes('eps')), [400, null, Version::isBefore('2026-09-30.endive') ? null : 'setup_future_usage']],
    'iDEAL for payments with the customer' => [fn () => stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'eur', 'confirm' => true, 'return_url' => 'https://example.com', 'setup_future_usage' => 'on_session', 'payment_method_data' => ['type' => 'ideal']] + methodTypes('ideal')), [400, 'payment_intent_invalid_parameter', null]],
    'Klarna before its page' => [fn () => stripe()->paymentMethods->attach(stripe()->paymentMethods->create(['type' => 'klarna'])->id, ['customer' => customer()]), [400, null, null]],
    'iDEAL itself' => [fn () => stripe()->paymentMethods->attach(stripe()->paymentMethods->create(['type' => 'ideal'])->id, ['customer' => customer()]), [400, null, null]],
    'PayPal without the customer, who never agreed' => [function () {
        $method = stripe()->paymentMethods->create(['type' => 'paypal'])->id;
        stripe()->paymentMethods->attach($method, ['customer' => $customer = customer()]);
        stripe()->paymentIntents->create(laterBy('paypal', $customer, $method));
    }, [400, null, null]],
]);

// Checked in Stripe test mode on 2026-12-30.
it('says when the customer did not approve saving it', function (string $type, string $code, ?string $decline) {
    $setup = savingBy($type);
    $this->fake->browserSetup($setup->id)->failsAuthentication();
    $after = stripe()->setupIntents->retrieve($setup->id, ['expand' => ['latest_attempt']]);

    expect([$after->status, $after->payment_method, $after->last_setup_error->code, $after->last_setup_error->decline_code ?? null])->toBe(['requires_payment_method', null, $code, $decline])
        ->and([$after->latest_attempt->status, $after->latest_attempt->payment_method_details->type, $after->latest_attempt->payment_method])->toBe(['failed', $type, $setup->payment_method]);
})->with([
    ['paypal', 'setup_intent_authentication_failure', 'generic_decline'],
    ['ideal', 'payment_method_customer_decline', null],
    ['bancontact', 'payment_method_provider_decline', 'generic_decline'],
    ['klarna', 'payment_method_customer_decline', 'generic_decline'],
]);

it('waits while the customer has left the page', function () {
    $setup = stripe()->setupIntents->create(['customer' => customer()] + methodTypes('paypal'));
    $this->fake->browserSetup($setup->id)->leaves('paypal');
    expect(stripe()->setupIntents->retrieve($setup->id)->status)->toBe('requires_action');
    $this->fake->browserSetup($setup->id)->completesAuthentication();

    expect(stripe()->setupIntents->retrieve($setup->id)->status)->toBe('succeeded')
        ->and(fn () => $this->fake->browserSetup(stripe()->setupIntents->create()->id)->saves('eps'))->toThrow(StripeFakeException::class, 'paypal');
});

// https://docs.stripe.com/billing/subscriptions/paypal
it('renews a subscription with a saved payment method', function (string $type) {
    [$customer] = savedBy($type);
    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]], 'off_session' => true]);
    $this->fake->subscription($subscription->id)->renews();
    expect([$subscription->status, $this->fake->captured('gbp')])->toBe(['active', 2000]);

    $this->fake->subscription($subscription->id)->failsToRenew();
    expect(stripe()->subscriptions->retrieve($subscription->id)->status)->toBe('past_due');
    $this->fake->subscription($subscription->id)->retries();
    expect([stripe()->subscriptions->retrieve($subscription->id)->status, $this->fake->captured('gbp')])->toBe(['active', 3000]);
})->with(['paypal', 'klarna', 'link']);

it('starts a subscription that the customer pays in the browser', function (string $type) {
    $subscription = stripe()->subscriptions->create([
        'customer' => $customer = customer(), 'items' => [['price' => monthly()]], 'payment_behavior' => 'default_incomplete',
        'payment_settings' => ['payment_method_types' => [$type], 'save_default_payment_method' => 'on_subscription'],
    ]);
    $payment = stripe()->paymentIntents->all(['customer' => $customer])->data[0];
    $this->fake->browser($payment->id)->pays();
    $now = stripe()->subscriptions->retrieve($subscription->id, ['expand' => ['default_payment_method']]);
    $this->fake->subscription($subscription->id)->renews();

    expect([$subscription->status, $payment->payment_method_types, $payment->setup_future_usage])->toBe(['incomplete', [$type], 'off_session'])
        ->and([$now->status, $now->default_payment_method->type])->toBe(['active', $type])
        ->and($this->fake->captured('gbp'))->toBe(2000);
})->with(['paypal', 'klarna', 'link']);

// Checked in Stripe test mode on 2026-12-30.
it('waits for the customer when PayPal was only attached', function (string $behaviour) {
    $method = stripe()->paymentMethods->create(['type' => 'paypal'])->id;
    stripe()->paymentMethods->attach($method, ['customer' => $customer = customer()]);
    stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => $method]]);
    $start = fn () => stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]], 'payment_behavior' => $behaviour]);
    if ($behaviour === 'error_if_incomplete') {
        expect(refusal($start))->toBe([402, 'subscription_payment_intent_requires_action', null]);

        return;
    }
    $subscription = $start();
    $payment = stripe()->paymentIntents->all(['customer' => $customer])->data[0];
    $invoice = stripe()->invoices->retrieve($subscription->latest_invoice);
    $this->fake->browser($payment->id)->completesAuthentication();

    expect([$subscription->status, $payment->status, $payment->next_action->type])->toBe(['incomplete', 'requires_action', 'redirect_to_url'])
        ->and([$invoice->status, $invoice->attempted, $invoice->attempt_count])->toBe(['open', true, 0])
        ->and(stripe()->subscriptions->retrieve($subscription->id)->status)->toBe('active');
})->with(['allow_incomplete', 'error_if_incomplete']);

it('refuses types that cannot pay a subscription', function (array $types, array $extra, ?array $refused) {
    $start = fn () => stripe()->subscriptions->create($extra + ['customer' => customer(), 'items' => [['price' => monthly()]], 'payment_behavior' => 'default_incomplete', 'payment_settings' => ['payment_method_types' => $types]]);

    $refused === null ? expect($start()->status)->toBe('active') : expect(refusal($start))->toBe($refused);
})->with([
    'iDEAL by itself' => [['card', 'ideal'], [], [400, null, 'payment_settings[payment_method_types]']],
    'Afterpay' => [['card', 'afterpay_clearpay'], [], [400, null, 'payment_settings[payment_method_types][1]']],
    'iDEAL for an invoice that is sent' => [['card', 'eps'], ['payment_behavior' => 'allow_incomplete', 'collection_method' => 'send_invoice', 'days_until_due' => 7], null],
]);

it('saves a payment method on a page of Checkout', function (string $type) {
    $session = stripe()->checkout->sessions->create(['mode' => 'setup', 'customer' => $customer = customer(), 'success_url' => 'https://example.com', 'currency' => 'gbp'] + methodTypes($type));
    $this->fake->checkout($session->id)->completes($type);
    $setup = stripe()->setupIntents->retrieve(stripe()->checkout->sessions->retrieve($session->id)->setup_intent);

    expect($setup->status)->toBe('succeeded')
        ->and(stripe()->paymentIntents->create(laterBy($type, $customer, $setup->payment_method))->status)->toBe('succeeded');
})->with(['paypal', 'link']);

it('subscribes on a page of Checkout and renews', function (string $type) {
    $session = stripe()->checkout->sessions->create(['mode' => 'subscription', 'success_url' => 'https://example.com', 'line_items' => [['quantity' => 1, 'price' => monthly()]]] + methodTypes('card', $type));
    $this->fake->checkout($session->id)->completes($type);
    $id = stripe()->checkout->sessions->retrieve($session->id)->subscription;
    $this->fake->subscription($id)->renews();

    expect(stripe()->subscriptions->retrieve($id, ['expand' => ['default_payment_method']])->default_payment_method->type)->toBe($type)
        ->and($this->fake->captured('gbp'))->toBe(2000);
})->with(['paypal', 'klarna', 'link']);

// Checked in Stripe test mode on 2026-12-30.
it('asks for the first payment of a subscription, unless the customer is not there', function (string $type, array $extra, string $status) {
    [$customer, $method] = savedBy($type);
    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'default_payment_method' => $method, 'items' => [['price' => monthly()]]] + $extra);

    expect($subscription->status)->toBe($status);
})->with([
    ['paypal', [], 'active'],
    ['revolut_pay', [], 'incomplete'],
    ['revolut_pay', ['off_session' => true], 'active'],
])->skip(Version::isBefore('2023-10-16'), 'Stripe has Revolut Pay since 2023-10-16.');

it('starts a trial with a saved payment method', function () {
    [$customer] = savedBy('paypal');
    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]], 'trial_period_days' => 7, 'expand' => ['pending_setup_intent']]);
    $this->fake->subscription($subscription->id)->trialEnds();

    // Stripe asks for a setup all the same, and the payment does not need it. Checked in Stripe test mode on 2026-12-30.
    expect([$subscription->status, $subscription->pending_setup_intent->status, $this->fake->captured('gbp')])->toBe(['trialing', 'requires_confirmation', 1000]);
});

// https://docs.stripe.com/payments/pix/set-up-future-payments and checked in Stripe test mode on 2026-12-30.
it('saves Pix with a QR code that expires at midnight in Brazil, and charges it later', function () {
    $details = ['type' => 'pix', 'billing_details' => ['name' => 'Ada', 'email' => 'ada@example.com', 'tax_id' => '000.000.000-00']];
    $setup = stripe()->setupIntents->create(['payment_method_data' => $details, 'customer' => $customer = customer(), 'confirm' => true, 'return_url' => 'https://example.com'] + AGREED_LATER + methodTypes('pix'));
    $expires = $setup->next_action->pix_display_qr_code->expires_at;

    expect($expires - $setup->created)->toBeGreaterThan(0)->toBeLessThanOrEqual(24 * 60 * 60)
        ->and((new DateTimeImmutable("@{$expires}"))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('H:i:s'))->toBe('00:00:00');

    $this->fake->browserSetup($setup->id)->completesAuthentication();
    $payment = stripe()->paymentIntents->create(['currency' => 'brl'] + laterBy('pix', $customer, $setup->payment_method));
    expect($payment->status)->toBe('processing');
})->skip(Version::isBefore('2026-05-27'), 'Older versions do not know saved Pix in every part.');
