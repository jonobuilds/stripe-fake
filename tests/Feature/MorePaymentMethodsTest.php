<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\PaymentIntent;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

// https://docs.stripe.com/payments/payment-methods/payment-method-support
it('pays with every other type', function (string $type, string $currency, string $since, string $action) {
    onlySince($since);
    $payment = madeBy($type, $currency);
    $sent = listenTo(fn () => $this->fake->browser($payment->id)->completesAuthentication());
    $after = stripe()->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge', 'payment_method']]);

    expect([$payment->status, $payment->next_action->type])->toBe(['requires_action', $action])
        ->and([$after->status, $after->payment_method->type, $after->latest_charge->payment_method_details->type, substr($after->latest_charge->id, 0, 3)])->toBe(['succeeded', $type, $type, $type === 'mobilepay' ? 'ch_' : 'py_'])
        ->and($sent)->toBe($type === 'payto'
            ? ['mandate.updated', 'payment_intent.processing', 'charge.pending', 'payment_intent.succeeded', 'charge.succeeded']
            : ['payment_intent.succeeded', 'charge.succeeded'])
        ->and($this->fake->captured($currency))->toBe(20000);
})->with([
    ['affirm', 'usd', '2023-08-16', 'redirect_to_url'],
    ['afterpay_clearpay', 'gbp', '2023-08-16', 'redirect_to_url'],
    ['alipay', 'gbp', '2023-08-16', 'alipay_handle_redirect'],
    ['alma', 'eur', '2025-02-24.acacia', 'redirect_to_url'],
    ['billie', 'gbp', '2025-08-27.basil', 'redirect_to_url'],
    ['bizum', 'eur', '2026-06-24.dahlia', 'await_authorization'],
    ['blik', 'pln', '2023-08-16', 'blik_authorize'],
    ['boleto', 'brl', '2023-08-16', 'boleto_display_details'],
    ['cashapp', 'usd', '2023-08-16', 'cashapp_handle_redirect_or_display_qr_code'],
    ['crypto', 'usd', '2025-08-27.basil', 'redirect_to_url'],
    ['fpx', 'myr', '2023-08-16', 'redirect_to_url'],
    ['grabpay', 'sgd', '2023-08-16', 'redirect_to_url'],
    ['kakao_pay', 'krw', '2025-02-24.acacia', 'redirect_to_url'],
    ['konbini', 'jpy', '2023-08-16', 'konbini_display_details'],
    ['kr_card', 'krw', '2025-02-24.acacia', 'redirect_to_url'],
    ['mb_way', 'eur', '2025-10-29.clover', 'mb_way_await_authorization'],
    ['mobilepay', 'dkk', '2023-10-16', 'redirect_to_url'],
    ['multibanco', 'eur', '2024-04-10', 'multibanco_display_details'],
    ['naver_pay', 'krw', '2025-02-24.acacia', 'redirect_to_url'],
    ['oxxo', 'mxn', '2023-08-16', 'oxxo_display_details'],
    ['payco', 'krw', '2025-02-24.acacia', 'redirect_to_url'],
    ['paynow', 'sgd', '2023-08-16', 'paynow_display_qr_code'],
    ['paypay', 'jpy', '2026-10-28.endive', 'redirect_to_url'],
    ['payto', 'aud', '2026-02-25.clover', 'payto_await_authorization'],
    ['pix', 'brl', '2023-08-16', 'pix_display_qr_code'],
    ['promptpay', 'thb', '2023-08-16', 'promptpay_display_qr_code'],
    ['samsung_pay', 'krw', '2025-02-24.acacia', 'redirect_to_url'],
    ['satispay', 'eur', '2025-08-27.basil', 'redirect_to_url'],
    ['scalapay', 'eur', '2026-06-24.dahlia', 'redirect_to_url'],
    ['sequra', 'eur', '2026-08-26.dahlia', 'redirect_to_url'],
    ['sunbit', 'usd', '2026-06-24.dahlia', 'redirect_to_url'],
    ['swish', 'sek', '2023-10-16', 'swish_handle_redirect_or_display_qr_code'],
    ['upi', 'inr', '2026-06-24.dahlia', 'upi_handle_redirect_or_display_qr_code'],
    ['wechat_pay', 'gbp', '2023-08-16', 'wechat_pay_display_qr_code'],
    ['wero', 'eur', '2026-12-16.endive', 'redirect_to_url'],
    ['zip', 'usd', '2023-08-16', 'redirect_to_url'],
]);

it('asks for what each type needs, as Stripe does', function (string $type, string $currency, string $since, array $change, array $refused) {
    onlySince($since);

    expect(refusal(fn () => madeBy($type, $currency, $change)))->toBe($refused);
})->with([
    'Afterpay without a name' => ['afterpay_clearpay', 'gbp', '2023-08-16', ['payment_method_data' => ['type' => 'afterpay_clearpay']], [400, 'parameter_missing', 'payment_method_data[billing_details][name]']],
    'Afterpay without an address for mail' => ['afterpay_clearpay', 'gbp', '2023-08-16', ['payment_method_data' => ['type' => 'afterpay_clearpay', 'billing_details' => ['name' => 'Sam']]], [400, 'parameter_missing', 'payment_method_data[billing_details][email]']],
    'MB WAY without a phone' => ['mb_way', 'eur', '2025-10-29.clover', ['payment_method_data' => ['type' => 'mb_way']], [400, 'parameter_missing', 'payment_method_data[billing_details][phone]']],
    'Konbini without an address for mail' => ['konbini', 'jpy', '2023-08-16', ['payment_method_data' => ['type' => 'konbini', 'billing_details' => ['name' => 'Sam']]], [400, 'parameter_missing', 'payment_method_data[billing_details][email]']],
    'too little for Konbini' => ['konbini', 'jpy', '2023-08-16', ['amount' => 119], [400, 'amount_too_small', 'amount']],
    'too much for Konbini' => ['konbini', 'jpy', '2023-08-16', ['amount' => 300001], [400, 'amount_too_large', 'amount']],
    'PayTo without a name' => ['payto', 'aud', '2026-02-25.clover', ['payment_method_data' => ['type' => 'payto', 'payto' => ['pay_id' => 'sam+succeed@example.com']]], [400, 'parameter_missing', 'payment_method_data[billing_details][name]']],
    'PayTo without an account' => ['payto', 'aud', '2026-02-25.clover', ['payment_method_data' => ['type' => 'payto', 'billing_details' => DETAILS]], [400, 'parameter_missing', null]],
    'PayTo with a PayID that is not for tests' => ['payto', 'aud', '2026-02-25.clover', ['payment_method_data' => ['type' => 'payto', 'payto' => ['pay_id' => 'sam@example.com'], 'billing_details' => DETAILS]], [400, 'payment_method_invalid_parameter_testmode', null]],
    'PayTo with something else' => ['payto', 'aud', '2026-02-25.clover', ['payment_method_data' => ['type' => 'payto', 'payto' => ['pay_id' => 'sam'], 'billing_details' => DETAILS]], [400, 'payment_method_invalid_parameter', null]],
    'Bizum without a phone' => ['bizum', 'eur', '2026-06-24.dahlia', ['payment_method_data' => ['type' => 'bizum']], [400, 'parameter_missing', 'billing_details[phone]']],
    'Pix without a tax ID' => ['pix', 'brl', '2023-08-16', ['payment_method_data' => ['type' => 'pix', 'billing_details' => DETAILS]], [400, 'parameter_missing', 'billing_details[tax_id]']],
    'WeChat Pay without a client' => ['wechat_pay', 'gbp', '2023-08-16', ['payment_method_options' => ['wechat_pay' => ['app_id' => 'x']]], [400, 'parameter_missing', 'payment_method_options[wechat_pay][client]']],
    'Alipay without a way back' => ['alipay', 'gbp', '2023-08-16', ['return_url' => null], [400, null, null]],
    'Link from a server' => ['link', 'gbp', '2023-08-16', [], [400, null, null]],
    'another currency' => ['cashapp', 'gbp', '2023-08-16', [], [400, null, 'currency']],
    'manual capture' => ['alipay', 'gbp', '2023-08-16', ['capture_method' => 'manual'], [400, null, null]],
]);

it('pays with Link in the browser', function () {
    $id = stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'gbp'] + methodTypes('card', 'link'))->id;
    $this->fake->browser($id)->pays('link');

    expect(stripe()->paymentIntents->retrieve($id, ['expand' => ['payment_method']])->payment_method->type)->toBe('link')
        ->and($this->fake->captured('gbp'))->toBe(2000);
});

// Checked in Stripe test mode on 2026-12-30.
it('lets a voucher expire', function () {
    onlySince('2024-04-10');
    $payment = madeBy('multibanco', 'eur');
    $sent = listenTo(fn () => $this->fake->browser($payment->id)->failsAuthentication());
    $after = stripe()->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]);

    expect([$after->status, $after->last_payment_error->code, $after->last_payment_error->decline_code ?? null])->toBe(['requires_payment_method', 'payment_intent_payment_attempt_expired', null])
        ->and([$after->latest_charge->status, $after->latest_charge->outcome->reason])->toBe(['failed', 'generic_decline'])
        ->and($sent)->toBe(['payment_intent.processing', 'payment_intent.payment_failed', 'charge.failed']);
});

it('lets a voucher expire when time passes', function () {
    onlySince('2024-04-10');
    $payment = madeBy('multibanco', 'eur');
    $this->fake->timePasses('6 days');
    expect(stripe()->paymentIntents->retrieve($payment->id)->status)->toBe('requires_action');
    $this->fake->timePasses('2 days');

    expect(stripe()->paymentIntents->retrieve($payment->id)->last_payment_error->code)->toBe('payment_intent_payment_attempt_expired');
});

it('holds the money of a payment by Afterpay', function () {
    $payment = madeBy('afterpay_clearpay', 'gbp', ['capture_method' => 'manual']);
    $this->fake->browser($payment->id)->completesAuthentication();

    expect(stripe()->paymentIntents->retrieve($payment->id)->status)->toBe('requires_capture')
        ->and(stripe()->paymentIntents->capture($payment->id)->status)->toBe('succeeded');
});

it('completes a page of Checkout with another type', function (string $type, string $currency) {
    $session = stripe()->checkout->sessions->create([
        'mode' => 'payment', 'success_url' => 'https://example.com',
        'line_items' => [['quantity' => 1, 'price_data' => ['currency' => $currency, 'unit_amount' => 20000, 'product_data' => ['name' => 'Mug']]]],
    ] + methodTypes('card', $type));
    $this->fake->checkout($session->id)->completes($type);
    $payment = stripe()->paymentIntents->retrieve(stripe()->checkout->sessions->retrieve($session->id)->payment_intent, ['expand' => ['payment_method']]);

    expect([$payment->status, $payment->payment_method->type])->toBe(['succeeded', $type]);
})->with([['link', 'gbp'], ['cashapp', 'usd'], ['afterpay_clearpay', 'gbp'], ['alipay', 'gbp'], ['boleto', 'brl'], ['fpx', 'myr']]);

// https://docs.stripe.com/payments/au-becs-debit https://docs.stripe.com/payments/nz-bank-account
it('debits bank accounts in Australia and New Zealand', function (string $account, string $currency, string $type, string $since, string $last4) {
    onlySince($since);
    $payment = stripe()->paymentIntents->create(['amount' => 2000, 'currency' => $currency, 'confirm' => true, 'payment_method' => $account, 'mandate_data' => ['customer_acceptance' => ['type' => 'offline']]] + methodTypes($type));
    $this->fake->lastPayment()->settles();
    $after = stripe()->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]);

    expect([$payment->status, $after->status, $after->latest_charge->payment_method_details[$type]->last4])->toBe(['processing', 'succeeded', $last4]);
})->with([
    ['pm_auBecsDebit_success', 'aud', 'au_becs_debit', '2023-08-16', '3456'],
    ['pm_nzBankAccount_success', 'nzd', 'nz_bank_account', '2025-08-27.basil', '0000'],
]);

/** What a customer in Canada agrees to. */
const CANADIAN = [
    'mandate_data' => ['customer_acceptance' => ['type' => 'online', 'online' => ['ip_address' => '127.0.0.1', 'user_agent' => 'Test']]],
    'payment_method_options' => ['acss_debit' => ['mandate_options' => ['payment_schedule' => 'sporadic', 'transaction_type' => 'personal']]],
];

/** A payment of 20.00 CAD from a Canadian bank account. */
function fromCanada(string $account = 'pm_acssDebit_success', array $extra = CANADIAN): PaymentIntent
{
    return stripe()->paymentIntents->create($extra + ['amount' => 2000, 'currency' => 'cad', 'confirm' => true, 'payment_method' => $account] + methodTypes('acss_debit'));
}

// Checked in Stripe test mode on 2026-12-30.
it('debits a Canadian bank account', function () {
    $payment = fromCanada();
    $this->fake->lastPayment()->settles();

    expect([$payment->status, stripe()->paymentIntents->retrieve($payment->id)->status])->toBe(['processing', 'succeeded'])
        ->and($payment->payment_method_options->acss_debit->mandate_options->payment_schedule)->toBe('sporadic');
});

it('tells why a Canadian debit fails', function (string $account, string $code, string $problem, string $network) {
    $payment = fromCanada($account);
    $this->fake->lastPayment()->failsToSettle();
    $after = stripe()->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]);

    expect([$after->last_payment_error->code, $after->latest_charge->failure_code, $after->last_payment_error->network_decline_code ?? null])->toBe([$code, $problem, Version::isBefore('2024-12-18.acacia') ? null : $network]);
})->with([
    ['pm_acssDebit_insufficientFunds', 'insufficient_funds', 'insufficient_funds', 'Non-sufficient funds'],
    ['pm_acssDebit_noAccount', 'payment_intent_payment_attempt_failed', 'bank_cannot_process', '5'],
]);

it('needs a mandate for every Canadian debit', function (Closure $call, array $refused) {
    expect(refusal($call))->toBe($refused);
})->with([
    'nothing agreed' => [fn () => fromCanada(extra: array_diff_key(CANADIAN, ['mandate_data' => 1])), [400, null, null]],
    'no terms' => [fn () => fromCanada(extra: array_diff_key(CANADIAN, ['payment_method_options' => 1])), [400, null, null]],
    'agreed on paper' => [fn () => fromCanada(extra: ['mandate_data' => ['customer_acceptance' => ['type' => 'offline']]] + CANADIAN), [400, null, 'mandate_data[customer_acceptance][type]']],
    'an interval without words' => [fn () => fromCanada(extra: ['payment_method_options' => ['acss_debit' => ['mandate_options' => ['payment_schedule' => 'interval']]]] + CANADIAN), [400, null, 'payment_method_options[acss_debit][mandate_options][interval_description]']],
]);

it('debits a saved Canadian bank account with its mandate', function () {
    $setup = stripe()->setupIntents->create([
        'customer' => $customer = customer(), 'confirm' => true, 'payment_method' => 'pm_acssDebit_success', 'mandate_data' => CANADIAN['mandate_data'],
        'payment_method_options' => ['acss_debit' => ['currency' => 'cad'] + CANADIAN['payment_method_options']['acss_debit']],
    ] + methodTypes('acss_debit'));
    $later = ['customer' => $customer, 'off_session' => true];

    expect($setup->status)->toBe('succeeded')
        ->and(refusal(fn () => fromCanada($setup->payment_method, $later)))->toBe([400, null, null])
        ->and(fromCanada($setup->payment_method, $later + ['mandate' => $setup->mandate])->status)->toBe('processing');
});

it('names the types that the browser knows', function () {
    $id = stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'gbp'])->id;

    expect(fn () => $this->fake->browser($id)->pays('sofrot'))->toThrow(StripeFakeException::class, 'cashapp')
        ->and(fn () => $this->fake->browser($id)->pays('sofort'))->toThrow(StripeFakeException::class, 'discontinued')
        ->and(fn () => $this->fake->browser($id)->pays('cashapp'))->toThrow(StripeFakeException::class, 'usd');
});

it('shows what became of a refund', function () {
    onlySince('2025-10-29.clover');
    $payment = madeBy('mb_way', 'eur');
    $this->fake->browser($payment->id)->completesAuthentication();
    $refund = stripe()->refunds->create(['payment_intent' => $payment->id]);
    $this->fake->lastRefund()->succeeds();

    expect([$refund->status, isset($refund->destination_details)])->toBe(['pending', false])
        ->and(stripe()->refunds->retrieve($refund->id)->destination_details->type)->toBe('mb_way');
})->skip(Version::isBefore('2025-08-27.basil'), 'Older versions show less.');

// Checked in Stripe test mode on 2026-12-30.
it('shows a payment that the customer turned down as Stripe does', function (string $type, string $currency, string $code) {
    $payment = stripe()->paymentIntents->create(['amount' => 2000, 'currency' => $currency, 'confirm' => true, 'return_url' => 'https://example.com', ...methodTypes($type),
        'payment_method_data' => ['type' => $type, 'billing_details' => ['name' => 'Jenny Rosen', 'email' => 'jenny@example.com', 'address' => ['line1' => '1 Road', 'city' => 'London', 'postal_code' => 'N1 1AA', 'country' => 'GB']]]]
        + ($type === 'afterpay_clearpay' ? ['shipping' => ['name' => 'Jenny Rosen', 'address' => ['line1' => '1 Road', 'city' => 'London', 'postal_code' => 'N1 1AA', 'country' => 'GB']]] : []));
    $this->fake->browser($payment->id)->failsAuthentication();
    $after = stripe()->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]);

    expect([$after->status, $after->last_payment_error->code])->toBe(['requires_payment_method', $code])
        ->and([$after->latest_charge->status, $after->latest_charge->captured, $after->latest_charge->amount_captured])->toBe(['failed', true, 2000]);
})->with([
    ['alipay', 'gbp', 'payment_intent_payment_attempt_failed'],
    ['afterpay_clearpay', 'gbp', 'payment_intent_payment_attempt_failed'],
    ['bancontact', 'eur', 'payment_method_provider_decline'],
]);
