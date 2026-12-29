<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\PaymentIntent;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

const ONLINE_MANDATE = ['mandate_data' => ['customer_acceptance' => ['type' => 'online', 'online' => ['ip_address' => '127.0.0.1', 'user_agent' => 'Test']]]];

const BACS_ACCOUNT = ['bacs_debit', 'gbp', 'pm_bacsDebit_success'];

const SEPA_ACCOUNT = ['sepa_debit', 'eur', 'pm_sepaDebit_success_de'];

/** A payment of 20.00 by direct debit. */
function debited(string $account, array $extra = []): PaymentIntent
{
    [$type, $currency] = str_starts_with($account, 'pm_bacs') ? BACS_ACCOUNT : SEPA_ACCOUNT;

    return stripe()->paymentIntents->create($extra + ['amount' => 2000, 'currency' => $currency, 'confirm' => true, 'payment_method' => $account] + methodTypes($type));
}

// https://docs.stripe.com/payments/bacs-debit and https://docs.stripe.com/payments/sepa-debit
it('takes days to get the money of a direct debit', function (string $type, string $currency, string $account) {
    $payment = null;
    $sent = listenTo(function () use (&$payment, $account) {
        $payment = debited($account);
    });
    $pending = stripe()->charges->retrieve($payment->latest_charge);
    $later = listenTo(fn () => $this->fake->lastPayment()->settles());
    $settled = stripe()->charges->retrieve($payment->latest_charge);

    expect([$payment->status, $payment->payment_method_types])->toBe(['processing', [$type]])
        ->and($sent)->toBe(['payment_intent.created', 'payment_intent.processing', 'charge.pending'])
        ->and([$pending->status, $pending->paid, substr($pending->id, 0, 3)])->toBe(['pending', false, 'py_'])
        ->and($pending->payment_method_details->toArray())->toHaveKeys(['type', "{$type}.last4", "{$type}.mandate"])
        ->and($later)->toBe(['payment_intent.succeeded', 'charge.succeeded'])
        ->and([$settled->status, $settled->paid])->toBe(['succeeded', true])
        ->and($this->fake->captured($currency))->toBe(2000);
})->with(['Bacs' => BACS_ACCOUNT, 'SEPA' => SEPA_ACCOUNT]);

it('says why a direct debit failed', function (string $account, string $code, string $failure, string $network) {
    $network = Version::isBefore('2024-10-28.acacia') ? null : $network;
    $payment = debited($account);
    $sent = listenTo(fn () => $this->fake->lastPayment()->failsToSettle());
    $error = stripe()->paymentIntents->retrieve($payment->id)->last_payment_error;
    $charge = stripe()->charges->retrieve($payment->latest_charge);

    expect([$error->code, $error->decline_code, $error->network_decline_code])->toBe([$code, 'generic_decline', $network])
        ->and([$charge->status, $charge->failure_code, $charge->outcome->network_decline_code, $charge->outcome->advice_code])->toBe(['failed', $failure, $network, null])
        ->and($sent)->toBe(['payment_intent.payment_failed', 'charge.failed']);
})->with([
    ['pm_bacsDebit_success', 'insufficient_funds', 'insufficient_funds', '0'],
    ['pm_bacsDebit_insufficientFunds', 'insufficient_funds', 'insufficient_funds', '0'],
    ['pm_bacsDebit_debitNotAuthorized', 'debit_not_authorized', 'debit_not_authorized', '4'],
    ['pm_sepaDebit_insufficientFunds_fr', 'insufficient_funds', 'insufficient_funds', 'AM04'],
    ['pm_sepaDebit_mandateRevoked_nl', 'debit_not_authorized', 'debit_not_authorized', 'MD01'],
    ['pm_sepaDebit_failed_de', 'payment_intent_payment_attempt_failed', 'incorrect_account_holder_name', 'RR01'],
]);

it('says why a US bank debit failed', function (string $account, string $code, string $network) {
    byBankAccount($account);
    $this->fake->lastPayment()->failsToSettle();

    expect(stripe()->paymentIntents->all()->data[0]->last_payment_error)->code->toBe($code)->network_decline_code->toBe(Version::isBefore('2024-10-28.acacia') ? null : $network);
})->with([
    ['pm_usBankAccount_accountClosed', 'account_closed', 'R02'],
    ['pm_usBankAccount_noAccount', 'no_account', 'R03'],
    ['pm_usBankAccount_insufficientFunds', 'insufficient_funds', 'R01'],
    ['pm_usBankAccount_debitNotAuthorized', 'debit_not_authorized', 'R05'],
]);

it('gets no money from an account that Stripe never gets it from', function () {
    debited('pm_bacsDebit_insufficientFunds');

    expect(fn () => $this->fake->lastPayment()->settles())->toThrow(StripeFakeException::class, 'pm_bacsDebit_insufficientFunds');
});

it('shows the bank account of a direct debit', function (string $account, array $shown) {
    $method = stripe()->paymentMethods->retrieve($account);

    expect($method->{$method->type}->toArray())->toMatchArray($shown)
        ->and($method->billing_details->name)->toBe("Created from {$account}");
})->with([
    ['pm_bacsDebit_success', ['last4' => '2345', 'sort_code' => '108800']],
    ['pm_sepaDebit_success_de', ['last4' => '3000', 'bank_code' => '37040044', 'country' => 'DE']],
    ['pm_sepaDebit_failed_nl', ['last4' => '4300', 'bank_code' => 'RABO', 'country' => 'NL']],
]);

it('refuses a direct debit as Stripe does', function (Closure $call, array $refused) {
    expect(refusal($call))->toBe($refused);
})->with([
    'Bacs in euros' => [fn () => debited('pm_bacsDebit_success', ['currency' => 'eur']), [400, null, 'currency']],
    'SEPA in pounds' => [fn () => debited('pm_sepaDebit_success_de', ['currency' => 'gbp']), [400, null, 'currency']],
    'manual capture' => [fn () => debited('pm_bacsDebit_success', ['capture_method' => 'manual']), [400, null, null]],
    'another account' => [fn () => debited('pm_bacsDebit_success', ['payment_method' => 'pm_sepaDebit_success_de']), [400, null, null]],
    'a mandate that only a page of Stripe can ask for' => [fn () => debited('pm_bacsDebit_success', ONLINE_MANDATE), [400, null, null]],
    'saving a SEPA account without a mandate' => [fn () => debited('pm_sepaDebit_success_de', ['customer' => customer(), 'setup_future_usage' => 'off_session']), [400, null, null]],
]);

it('saves the account of a direct debit at once', function (string $account, array $extra) {
    $payment = debited($account, ['customer' => $customer = customer(), 'setup_future_usage' => 'off_session'] + $extra);

    expect($payment->status)->toBe('processing')
        ->and(stripe()->paymentMethods->retrieve($payment->payment_method)->customer)->toBe($customer);
})->with([
    'Bacs' => ['pm_bacsDebit_success', []],
    'SEPA' => ['pm_sepaDebit_success_de', ONLINE_MANDATE],
]);

it('lists the saved accounts of a customer by their type', function () {
    $customer = customer();
    foreach (['pm_bacsDebit_success', 'pm_sepaDebit_success_de', 'pm_card_visa'] as $method) {
        stripe()->paymentMethods->attach($method, ['customer' => $customer]);
    }

    expect(stripe()->customers->allPaymentMethods($customer, ['type' => 'bacs_debit'])->data)->toHaveCount(1)
        ->and(stripe()->customers->allPaymentMethods($customer)->data)->toHaveCount(3);
});

it('debits an account that the customer gave in the browser', function (string $type, string $currency, string $account) {
    $id = stripe()->paymentIntents->create(['amount' => 2000, 'currency' => $currency])->id;
    $this->fake->browser($id)->staysProcessing($account);
    $payment = stripe()->paymentIntents->retrieve($id, ['expand' => ['payment_method']]);

    expect([$payment->status, $payment->payment_method->type])->toBe(['processing', $type]);
    $this->fake->lastPayment()->settles();
    expect($this->fake->captured($currency))->toBe(2000);
})->with(['Bacs' => BACS_ACCOUNT, 'SEPA' => SEPA_ACCOUNT, 'the US' => ['us_bank_account', 'usd', 'pm_usBankAccount_success']]);

it('takes a test account by itself when a payment takes direct debits only', function () {
    $id = stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'gbp'] + methodTypes('bacs_debit'))->id;
    $this->fake->browser($id)->staysProcessing();

    expect(stripe()->paymentIntents->retrieve($id, ['expand' => ['payment_method']])->payment_method->type)->toBe('bacs_debit');
});

it('explains what a customer cannot do with a direct debit', function (Closure $do, string $named) {
    $id = stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'gbp'])->id;

    expect(fn () => $do($this->fake->browser($id)))->toThrow(StripeFakeException::class, $named);
})->with([
    'pay at once' => [fn ($browser) => $browser->pays('pm_bacsDebit_success'), 'staysProcessing()'],
    'pay in another currency' => [fn ($browser) => $browser->staysProcessing('pm_sepaDebit_success_de'), 'eur'],
    'pay with an unknown account' => [fn ($browser) => $browser->staysProcessing('pm_bacsDebit_nope'), 'pm_bacsDebit_nope'],
]);

it('refunds a direct debit days later', function () {
    $payment = debited('pm_bacsDebit_success');
    $this->fake->lastPayment()->settles();
    $refund = null;
    $sent = listenTo(function () use (&$refund, $payment) {
        $refund = stripe()->refunds->create(['payment_intent' => $payment->id, 'amount' => 500]);
    });

    expect([$refund->status, substr($refund->id, 0, 4), stripe()->charges->retrieve($payment->latest_charge)->amount_refunded])->toBe(['pending', 'pyr_', 500])
        ->and(end($sent))->toBe('charge.refunded');
    $this->fake->lastRefund()->succeeds();
    expect(stripe()->refunds->retrieve($refund->id)->status)->toBe('succeeded');
});

it('sets up a SEPA account for later', function () {
    $customer = customer();
    $setup = stripe()->setupIntents->create(['customer' => $customer, 'confirm' => true, 'payment_method' => 'pm_sepaDebit_success_de'] + ONLINE_MANDATE + methodTypes('sepa_debit'));

    expect([$setup->status, stripe()->paymentMethods->retrieve($setup->payment_method)->customer])->toBe(['succeeded', $customer])
        ->and($setup->mandate)->toStartWith('mandate_');
    $again = debited('pm_sepaDebit_success_de', ['customer' => $customer, 'payment_method' => $setup->payment_method, 'off_session' => true]);
    expect($again->status)->toBe('processing');
});

it('sets up a Bacs account in the browser only', function () {
    $customer = customer();
    $setup = fn () => ['customer' => $customer] + methodTypes('bacs_debit');
    $confirm = fn (array $extra) => fn () => stripe()->setupIntents->create($setup() + $extra + ['confirm' => true, 'payment_method' => 'pm_bacsDebit_success']);

    expect(refusal($confirm([])))->toBe([400, 'parameter_missing', 'mandate_data'])
        ->and(refusal($confirm(ONLINE_MANDATE)))->toBe([400, null, null]);

    $id = stripe()->setupIntents->create($setup())->id;
    $this->fake->browserSetup($id)->savesBankAccount('pm_bacsDebit_success');
    $saved = stripe()->setupIntents->retrieve($id, ['expand' => ['payment_method']]);

    expect([$saved->status, $saved->payment_method->type, $saved->payment_method->customer])->toBe(['succeeded', 'bacs_debit', $customer]);
});

// https://docs.stripe.com/reports/balance-transaction-types
it('takes the money of a direct debit that failed out of the balance again', function () {
    $payment = stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'gbp', 'confirm' => true, 'payment_method' => 'pm_bacsDebit_insufficientFunds'] + methodTypes('bacs_debit'));
    $this->fake->lastPayment()->failsToSettle();
    $charge = stripe()->charges->retrieve($payment->latest_charge);
    [$came, $went] = array_map(fn (string $id) => stripe()->balanceTransactions->retrieve($id), [$charge->balance_transaction, $charge->failure_balance_transaction]);

    expect([$came->type, $came->amount, $went->type, $went->amount])->toBe(['payment', 2000, 'payment_failure_refund', -2000]);
});

it('says where the money of a refund went', function () {
    $payment = stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'gbp', 'confirm' => true, 'payment_method' => 'pm_bacsDebit_success'] + methodTypes('bacs_debit'));
    $this->fake->lastPayment()->settles();
    $refund = stripe()->refunds->create(['payment_intent' => $payment->id]);
    $this->fake->lastRefund()->succeeds();

    expect($refund->toArray()['destination_details'] ?? null)->toBeNull();
    if (! Version::isBefore('2024-10-28.acacia')) {
        expect(stripe()->refunds->retrieve($refund->id)->destination_details->gb_bank_transfer->reference_status)->toBe('available');
    }
});
