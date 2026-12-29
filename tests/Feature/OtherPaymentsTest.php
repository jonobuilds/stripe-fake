<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Time;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\CardException;
use Stripe\PaymentIntent;
use Stripe\SetupIntent;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** The parameter that names what a payment can be made with. */
function methodTypes(string ...$types): array
{
    return [Version::isBefore('2026-09-30.endive') ? 'payment_method_types' : 'allowed_payment_method_types' => $types];
}

const BY_TRANSFER = ['payment_method_options' => ['customer_balance' => ['funding_type' => 'bank_transfer', 'bank_transfer' => ['type' => 'gb_bank_transfer']]]];

/** A payment of 20.00 GBP by bank transfer. */
function byBankTransfer(string $customer, array $extra = []): PaymentIntent
{
    return stripe()->paymentIntents->create($extra + [
        'amount' => 2000, 'currency' => 'gbp', 'customer' => $customer, 'confirm' => true,
        'payment_method_data' => ['type' => 'customer_balance'],
    ] + BY_TRANSFER + methodTypes('customer_balance'));
}

function buyerWithoutReconciliation(): string
{
    return stripe()->customers->create(['cash_balance' => ['settings' => ['reconciliation_mode' => 'manual']]])->id;
}

function sendMoney(string $customer, int $amount): void
{
    stripe()->testHelpers->customers->fundCashBalance($customer, ['amount' => $amount, 'currency' => 'gbp']);
}

function cashOf(string $customer): int
{
    return stripe()->customers->retrieveCashBalance($customer)->available?->gbp ?? 0;
}

/** A payment of 20.00 USD from a bank account. */
function byBankAccount(string $account = 'pm_usBankAccount_failMicrodeposits', array $extra = []): PaymentIntent
{
    return stripe()->paymentIntents->create($extra + ['amount' => 2000, 'currency' => 'usd', 'confirm' => true, 'payment_method' => $account] + methodTypes('us_bank_account'));
}

const AGREED = ['mandate_data' => ['customer_acceptance' => ['type' => 'offline']]];

function savedBankAccount(string $account = 'pm_usBankAccount_failMicrodeposits', array $extra = []): SetupIntent
{
    return stripe()->setupIntents->create($extra + ['confirm' => true, 'payment_method' => $account] + AGREED + methodTypes('us_bank_account'));
}

/** @return array{int|null, string|null, string|null} */
function refusal(Closure $call): array
{
    $error = thrownBy($call);

    return $error instanceof ApiErrorException ? [$error->getHttpStatus(), $error->getStripeCode(), $error->getStripeParam()] : throw $error;
}

// The documentation still shows it, but Stripe test mode refused every source on every API version, checked on 2026-12-28.
// https://docs.stripe.com/api/charges/create
it('refuses to make a charge without a payment, as Stripe does', function (array $params, int $status, ?string $code, ?string $param) {
    $params = array_map(fn (mixed $value): mixed => match ($value) {
        'CUSTOMER' => customer(),
        'METHOD' => stripe()->paymentMethods->create(['type' => 'card', 'card' => ['token' => 'tok_visa']])->id,
        default => $value,
    }, $params);

    expect(refusal(fn () => stripe()->charges->create($params + ['amount' => 1000, 'currency' => 'gbp'])))->toBe([$status, $code, $param])
        ->and($this->fake->timesCaptured())->toBe(0);
})->with([
    'a token' => [['source' => 'tok_visa', 'capture' => false], 400, null, null],
    'a token that declines' => [['source' => 'tok_visa_chargeDeclined'], 400, null, null],
    'a payment method' => [['source' => 'METHOD'], 400, null, 'source'],
    'the payment method of a customer' => [['source' => 'METHOD', 'customer' => 'CUSTOMER'], 400, null, 'source'],
    'an unknown token' => [['source' => 'tok_nope'], 400, 'resource_missing', 'source'],
    'the name of a test card' => [['source' => 'pm_card_visa'], 400, 'resource_missing', 'source'],
    'an old card without its customer' => [['source' => 'card_123'], 400, null, null],
    'a token for a customer' => [['source' => 'tok_visa', 'customer' => 'CUSTOMER'], 404, 'resource_missing', 'card'],
    'an unknown card of a customer' => [['source' => 'card_123', 'customer' => 'CUSTOMER'], 404, 'missing', 'source'],
    'a customer alone' => [['customer' => 'CUSTOMER'], 402, 'missing', 'card'],
    'an unknown customer' => [['customer' => 'cus_nope'], 400, 'resource_missing', 'customer'],
    'neither' => [[], 400, 'parameter_missing', null],
    'no amount at all' => [['source' => 'tok_visa', 'amount' => 0], 400, 'parameter_invalid_integer', 'amount'],
    'a bad address' => [['source' => 'tok_visa', 'receipt_email' => 'x'], 400, 'email_invalid', 'receipt_email'],
    'an unknown parameter' => [['source' => 'tok_visa', 'foo' => 'bar'], 400, 'parameter_unknown', 'foo'],
]);

it('says what a developer needs to change about a direct charge', function () {
    expect(thrownBy(fn () => stripe()->charges->create(['amount' => 1000, 'currency' => 'gbp', 'source' => 'tok_visa']))->getMessage())->toContain('PaymentIntent')
        ->and(thrownBy(fn () => stripe()->charges->create(['amount' => 1000, 'currency' => 'usd', 'source' => 'btok_us_verified'])))->toBeInstanceOf(UnsupportedRequest::class)
        ->and(StripeFake::finish())->toHaveCount(1);
});

const MAY_INCREASE = ['payment_method_options' => ['card' => ['request_incremental_authorization' => 'if_available']]];

function increasable(string $card = 'pm_card_debit_incrementalAuthAuthorized', array $extra = []): string
{
    return stripe()->paymentIntents->create(confirmed($card, $extra + ['amount' => 1000, 'currency' => 'usd', 'capture_method' => 'manual'] + MAY_INCREASE))->id;
}

// https://docs.stripe.com/payments/incremental-authorization
it('raises what a payment holds and then takes it', function () {
    $id = increasable();
    $before = stripe()->paymentIntents->retrieve($id, ['expand' => ['latest_charge']]);
    $sent = listenTo(fn () => stripe()->paymentIntents->incrementAuthorization($id, ['amount' => 1500, 'description' => 'Longer stay', 'metadata' => ['nights' => 3]]));
    $after = stripe()->paymentIntents->retrieve($id, ['expand' => ['latest_charge']]);
    $card = $after->latest_charge->payment_method_details->card;

    expect($before->latest_charge->payment_method_details->card->incremental_authorization->status)->toBe('available')
        ->and($before->payment_method_options->card->request_incremental_authorization)->toBe('if_available')
        ->and([$after->status, $after->amount, $after->amount_capturable, $after->description, $after->metadata->nights])->toBe(['requires_capture', 1500, 1500, 'Longer stay', '3'])
        ->and([$after->latest_charge->id, $after->latest_charge->amount, $card->amount_authorized])->toBe([$before->latest_charge->id, 1500, 1500])
        ->and($sent)->toContain('payment_intent.amount_capturable_updated');

    stripe()->paymentIntents->capture($id);
    expect($this->fake->captured('usd'))->toBe(1500);
});

it('keeps the first authorisation when the bank refuses more', function () {
    $id = increasable('pm_card_credit_disableEnterpriseCardFeatures');
    $error = thrownBy(fn () => stripe()->paymentIntents->incrementAuthorization($id, ['amount' => 1500, 'description' => 'Longer stay']));
    $payment = stripe()->paymentIntents->retrieve($id);

    expect($error)->toBeInstanceOf(CardException::class)
        ->and($error->getStripeCode())->toBe('card_declined')
        ->and([$payment->status, $payment->amount, $payment->amount_capturable, $payment->description])->toBe(['requires_capture', 1000, 1000, null])
        ->and(stripe()->paymentIntents->capture($id)->amount_received)->toBe(1000);
});

it('refuses to raise a payment that cannot be raised', function (Closure $payment, int $amount, ?string $code) {
    $id = $payment();

    expect(refusal(fn () => stripe()->paymentIntents->incrementAuthorization($id, ['amount' => $amount]))[1])->toBe($code)
        ->and(stripe()->paymentIntents->retrieve($id)->amount_capturable)->toBeIn([0, 1000]);
})->with([
    'not asked for' => [fn () => authorised(1000, 'usd'), 1500, null],
    'captured' => [fn () => paid(), 15000, null],
    'not more' => [fn () => increasable(), 1000, null],
    'too much at once' => [fn () => increasable(), 51001, null],
    'nothing' => [fn () => increasable(), 0, 'parameter_invalid_integer'],
]);

it('counts at most ten attempts to raise a payment', function () {
    $id = increasable();
    foreach (range(1, 10) as $more) {
        stripe()->paymentIntents->incrementAuthorization($id, ['amount' => 1000 + $more]);
    }

    expect(refusal(fn () => stripe()->paymentIntents->incrementAuthorization($id, ['amount' => 2000]))[0])->toBe(400)
        ->and(stripe()->paymentIntents->retrieve($id)->amount)->toBe(1010);
});

it('names what it does not know about raising a payment', function (Closure $call, string $named) {
    expect(thrownBy($call))->toBeInstanceOf(UnsupportedRequest::class)
        ->and(StripeFake::finish())->toHaveCount(1)->{0}->toContain($named);
})->with([
    'a brand with limited support' => [fn () => increasable('pm_card_discover'), 'discover'],
    'without manual capture' => [fn () => increasable(extra: ['capture_method' => 'automatic']), 'request_incremental_authorization'],
    'the cap in another currency' => [fn () => stripe()->paymentIntents->incrementAuthorization(increasable(extra: ['currency' => 'gbp']), ['amount' => 9000]), '500 USD'],
]);

// https://docs.stripe.com/payments/bank-transfers/accept-a-payment
it('tells the customer where to send the money', function () {
    $payment = byBankTransfer(customer());
    $instructions = $payment->next_action->display_bank_transfer_instructions;

    expect([$payment->status, $payment->next_action->type, $payment->latest_charge])->toBe(['requires_action', 'display_bank_transfer_instructions', null])
        ->and([$instructions->amount_remaining, $instructions->currency, $instructions->type, $instructions->financial_addresses[0]->type])->toBe([2000, 'gbp', 'gb_bank_transfer', 'sort_code'])
        ->and($instructions->reference)->toBeString()->not->toBeEmpty()
        ->and(stripe()->paymentMethods->retrieve($payment->payment_method)->type)->toBe('customer_balance')
        ->and(eventTypes())->toBe(['customer.created', 'payment_intent.created', 'payment_intent.requires_action']);
});

// https://docs.stripe.com/payments/customer-balance/reconciliation#manual-cash-reconciliation
it('pays from the cash of a customer in two parts', function () {
    $id = byBankTransfer($customer = buyerWithoutReconciliation())->id;
    sendMoney($customer, 3000);
    expect(stripe()->paymentIntents->retrieve($id)->status)->toBe('requires_action');

    $first = listenTo(fn () => stripe()->paymentIntents->applyCustomerBalance($id, ['amount' => 500, 'currency' => 'gbp']));
    $part = stripe()->paymentIntents->retrieve($id);
    expect([$part->status, $part->amount_received, $part->next_action->display_bank_transfer_instructions->amount_remaining, cashOf($customer)])->toBe(['requires_action', 0, 1500, 2500])
        ->and($first)->toBe(['customer_cash_balance_transaction.created', 'payment_intent.partially_funded', 'payment_intent.requires_action'])
        ->and($this->fake->timesCaptured())->toBe(0);

    $answer = stripe()->paymentIntents->applyCustomerBalance($id);
    $paid = stripe()->paymentIntents->retrieve($id, ['expand' => ['latest_charge']]);
    $movement = stripe()->customers->allCashBalanceTransactions($customer)->data[0];

    // The answer to this call is shorter than a payment usually is. Checked in Stripe test mode on 2026-12-28.
    expect($answer->status)->toBe('succeeded')->and(array_key_exists('amount_received', $answer->toArray()))->toBeFalse()
        ->and([$paid->status, $paid->amount_received, $paid->next_action, cashOf($customer)])->toBe(['succeeded', 2000, null, 1000])
        ->and($paid->latest_charge->id)->toStartWith('py_')
        ->and($paid->latest_charge->payment_method_details->toArray())->toBe(['customer_balance' => [], 'type' => 'customer_balance'])
        ->and([$movement->type, $movement->net_amount, $movement->ending_balance, $movement->applied_to_payment->payment_intent])->toBe(['applied_to_payment', -1500, 1000, $id])
        ->and($this->fake->captured('gbp'))->toBe(2000)
        ->and($this->fake->timesCaptured())->toBe(1);
});

// https://docs.stripe.com/payments/customer-balance/reconciliation#automatic-cash-reconciliation
it('uses a bank transfer for the payment that waits for it', function () {
    $id = byBankTransfer($customer = customer())->id;
    sendMoney($customer, 500);
    expect(stripe()->paymentIntents->retrieve($id)->next_action->display_bank_transfer_instructions->amount_remaining)->toBe(1500)->and(cashOf($customer))->toBe(0);

    $sent = listenTo(fn () => sendMoney($customer, 1700));
    expect(stripe()->paymentIntents->retrieve($id)->status)->toBe('succeeded')
        ->and(cashOf($customer))->toBe(200)
        ->and($sent)->toContain('payment_intent.succeeded', 'charge.succeeded', 'cash_balance.funds_available')
        ->and(byBankTransfer($customer, ['amount' => 150])->status)->toBe('succeeded')
        ->and(cashOf($customer))->toBe(50);
});

it('gives back the cash of a payment that is canceled', function () {
    $id = byBankTransfer($customer = buyerWithoutReconciliation())->id;
    sendMoney($customer, 600);
    stripe()->paymentIntents->applyCustomerBalance($id, ['amount' => 500, 'currency' => 'gbp']);
    stripe()->paymentIntents->cancel($id);
    $movement = stripe()->customers->allCashBalanceTransactions($customer)->data[0];

    expect(cashOf($customer))->toBe(600)
        ->and([$movement->type, $movement->net_amount, $movement->unapplied_from_payment->payment_intent])->toBe(['unapplied_from_payment', 500, $id])
        ->and(refusal(fn () => stripe()->paymentIntents->applyCustomerBalance($id)))->toBe([400, 'payment_intent_unexpected_state', null])
        ->and(refusal(fn () => stripe()->customers->delete($customer)))->toBe([400, null, null]);
});

it('refuses to apply cash that it cannot apply', function (array $params, array $refused) {
    $id = byBankTransfer($customer = buyerWithoutReconciliation())->id;
    sendMoney($customer, 1500);

    expect(refusal(fn () => stripe()->paymentIntents->applyCustomerBalance($id, $params)))->toBe($refused)->and(cashOf($customer))->toBe(1500);
})->with([
    'the whole amount' => [[], [400, null, null]],
    'more than there is' => [['amount' => 1800, 'currency' => 'gbp'], [400, null, null]],
    'more than it needs' => [['amount' => 2500, 'currency' => 'gbp'], [400, null, null]],
    'no currency' => [['amount' => 500], [400, null, null]],
    'another currency' => [['amount' => 500, 'currency' => 'usd'], [400, null, null]],
    'zero' => [['amount' => 0, 'currency' => 'gbp'], [400, 'parameter_invalid_integer', 'amount']],
]);

it('refuses to apply cash to other payments', function () {
    expect(refusal(fn () => stripe()->paymentIntents->applyCustomerBalance(authorised())))->toBe([400, null, null])
        ->and(refusal(fn () => stripe()->paymentIntents->applyCustomerBalance('pi_nope')))->toBe([404, 'resource_missing', 'intent']);
});

it('needs a customer and a kind of transfer for a payment by bank transfer', function () {
    $payment = ['amount' => 2000, 'currency' => 'gbp'] + methodTypes('customer_balance');
    expect(refusal(fn () => stripe()->paymentIntents->create($payment)))->toBe([400, null, null])
        ->and(refusal(fn () => stripe()->paymentIntents->create($payment + ['customer' => customer(), 'capture_method' => 'manual'])))->toBe([400, null, null])
        ->and(refusal(fn () => byBankTransfer(customer(), ['payment_method_options' => ['customer_balance' => ['funding_type' => 'bank_transfer']]])))->toBe([400, null, null])
        ->and(refusal(fn () => byBankTransfer(customer(), ['currency' => 'usd'])))->toBe([400, null, null]);
    // Without a transfer only the cash that is there can pay.
    expect(thrownBy(fn () => byBankTransfer(customer(), ['payment_method_options' => []])))->toBeInstanceOf(CardException::class);
});

// https://docs.stripe.com/payments/ach-direct-debit/accept-a-payment
it('waits for the microdeposits of a bank account', function (array $proof) {
    $id = byBankAccount()->id;
    $waiting = stripe()->paymentIntents->retrieve($id);
    expect([$waiting->status, $waiting->next_action->type, $waiting->next_action->verify_with_microdeposits->microdeposit_type, $waiting->latest_charge])->toBe(['requires_action', 'verify_with_microdeposits', 'descriptor_code', null]);

    $verified = stripe()->paymentIntents->verifyMicrodeposits($id, $proof);
    $charge = stripe()->charges->retrieve($verified->latest_charge);
    expect([$verified->status, $verified->next_action, $charge->status, $charge->paid, $charge->payment_method_details->us_bank_account->last4])->toBe(['processing', null, 'pending', false, '6661'])
        ->and(eventTypes())->toContain('charge.pending', 'payment_intent.processing')
        ->and($this->fake->timesCaptured())->toBe(0);

    $this->fake->lastPayment()->settles();
    expect(stripe()->paymentIntents->retrieve($id)->status)->toBe('succeeded')
        ->and(stripe()->charges->retrieve($charge->id)->paid)->toBeTrue()
        ->and(eventTypes())->toContain('charge.succeeded', 'payment_intent.succeeded')
        ->and($this->fake->captured('usd'))->toBe(2000);
})->with([
    'amounts' => [['amounts' => [32, 45]]],
    'amounts the other way round' => [['amounts' => [45, 32]]],
    'code' => [['descriptor_code' => 'SM11AA']],
]);

it('refuses microdeposits that are wrong', function (array $proof, array $refused, string $status) {
    $id = byBankAccount()->id;
    $setup = savedBankAccount()->id;

    expect(refusal(fn () => stripe()->paymentIntents->verifyMicrodeposits($id, $proof)))->toBe($refused)
        ->and(stripe()->paymentIntents->retrieve($id)->status)->toBe($status)
        ->and(refusal(fn () => stripe()->setupIntents->verifyMicrodeposits($setup, $proof)))->toBe($refused)
        ->and(stripe()->setupIntents->retrieve($setup)->status)->toBe($status);
})->with([
    'wrong code' => [['descriptor_code' => 'SM99ZZ'], [400, 'payment_method_microdeposit_verification_descriptor_code_mismatch', null], 'requires_action'],
    'wrong amounts' => [['amounts' => [7, 8]], [400, 'payment_method_microdeposit_verification_descriptor_code_mismatch', null], 'requires_action'],
    'one amount' => [['amounts' => [32]], [400, 'payment_method_microdeposit_verification_amounts_invalid', 'amounts'], 'requires_action'],
    'words' => [['amounts' => ['a', 'b']], [400, 'parameter_invalid_integer', 'amounts[0]'], 'requires_action'],
    'both' => [['amounts' => [32, 45], 'descriptor_code' => 'SM11AA'], [400, 'parameters_exclusive', null], 'requires_action'],
    'neither' => [[], [400, 'parameter_missing', 'descriptor_code'], 'requires_action'],
    'too many attempts' => [['amounts' => [10, 11]], [400, 'payment_method_microdeposit_verification_attempts_exceeded', null], 'requires_payment_method'],
    'too many attempts with a code' => [['descriptor_code' => 'SM33CC'], [400, 'payment_method_microdeposit_verification_attempts_exceeded', null], 'requires_payment_method'],
]);

it('gives up on microdeposits that nobody confirms in time', function () {
    $payment = stripe()->paymentIntents->verifyMicrodeposits(byBankAccount()->id, ['descriptor_code' => 'SM44DD']);
    $setup = stripe()->setupIntents->verifyMicrodeposits(savedBankAccount()->id, ['amounts' => [40, 41]]);

    expect([$payment->status, $payment->last_payment_error->code])->toBe(['requires_payment_method', 'payment_intent_payment_attempt_expired'])
        ->and(stripe()->charges->retrieve($payment->latest_charge)->status)->toBe('failed')
        ->and([$setup->status, $setup->last_setup_error->code])->toBe(['requires_payment_method', 'setup_intent_setup_attempt_expired'])
        ->and(eventTypes())->toContain('payment_intent.payment_failed', 'charge.failed', 'setup_intent.setup_failed');
});

it('verifies only what waits for microdeposits', function () {
    expect(refusal(fn () => stripe()->paymentIntents->verifyMicrodeposits(byBankAccount('pm_usBankAccount_success')->id, ['amounts' => [32, 45]])))->toBe([400, 'payment_intent_unexpected_state', null])
        ->and(refusal(fn () => stripe()->setupIntents->verifyMicrodeposits(savedBankAccount('pm_usBankAccount_success')->id, ['amounts' => [32, 45]])))->toBe([400, 'intent_invalid_state', null])
        ->and(refusal(fn () => stripe()->paymentIntents->verifyMicrodeposits('pi_nope', ['amounts' => [32, 45]])))->toBe([404, 'resource_missing', 'intent'])
        ->and(refusal(fn () => stripe()->setupIntents->verifyMicrodeposits('seti_nope', ['amounts' => [32, 45]])))->toBe([404, 'resource_missing', 'intent']);
});

it('saves a bank account for a customer once it is verified', function () {
    $id = savedBankAccount(extra: ['customer' => $customer = customer()])->id;
    $account = stripe()->setupIntents->retrieve($id)->payment_method;
    expect(stripe()->paymentMethods->retrieve($account)->customer)->toBeNull();

    $setup = stripe()->setupIntents->verifyMicrodeposits($id, ['amounts' => [32, 45]]);
    expect($setup->status)->toBe('succeeded')->and($setup->mandate)->toStartWith('mandate_')
        ->and(stripe()->paymentMethods->retrieve($account)->customer)->toBe($customer)
        ->and(stripe()->paymentMethods->all(['customer' => $customer, 'type' => 'us_bank_account'])->data[0]->us_bank_account->last4)->toBe('6661')
        ->and(stripe()->paymentMethods->all(['customer' => $customer, 'type' => 'card'])->data)->toBe([])
        ->and(byBankAccount($account, ['customer' => $customer])->status)->toBe('processing');
});

it('needs a mandate to save a bank account', function () {
    $id = stripe()->setupIntents->create(['payment_method' => 'pm_usBankAccount_success'] + methodTypes('us_bank_account'))->id;

    expect(refusal(fn () => stripe()->setupIntents->confirm($id)))->toBe([400, 'parameter_missing', 'mandate_data'])
        ->and(stripe()->setupIntents->retrieve($id)->status)->toBe('requires_payment_method');
});

it('shows a bank debit that fails', function () {
    $payment = byBankAccount('pm_usBankAccount_success');
    $sent = listenTo(fn () => $this->fake->lastPayment()->failsToSettle());
    $charge = stripe()->charges->retrieve($payment->latest_charge);

    expect([$charge->status, $charge->paid, $charge->failure_code])->toBe(['failed', false, 'insufficient_funds'])
        ->and(stripe()->paymentIntents->retrieve($payment->id)->last_payment_error->code)->toBe('insufficient_funds')
        ->and($sent)->toBe(['payment_intent.payment_failed', 'charge.failed'])
        ->and($this->fake->timesCaptured())->toBe(0);
});

it('can cancel a payment from a bank account', function (string $account) {
    $id = byBankAccount($account)->id;

    expect(stripe()->paymentIntents->cancel($id)->status)->toBe('canceled')
        ->and(thrownBy(fn () => $this->fake->lastPayment()->settles()))->toBeInstanceOf(StripeFakeException::class);
})->with(['pm_usBankAccount_success', 'pm_usBankAccount_failMicrodeposits']);

it('refuses a payment method of another kind than the payment takes', function (Closure $call, ?string $param) {
    expect(refusal($call))->toBe([400, null, $param]);
})->with([
    'a card for a bank payment' => [fn () => byBankAccount('pm_card_visa'), null],
    'a bank account for a card payment' => [fn () => byBankAccount(extra: methodTypes('card')), null],
    'pounds from a US account' => [fn () => byBankAccount(extra: ['currency' => 'gbp']), 'currency'],
    'manual capture' => [fn () => byBankAccount(extra: ['capture_method' => 'manual']), null],
]);

it('names what it does not do with bank payments', function (Closure $call, string $named) {
    $error = thrownBy($call);

    expect($error)->toBeInstanceOf(StripeFakeException::class)->and($error->getMessage())->toContain($named);
    StripeFake::finish();
})->with([
    'another test account' => [fn () => byBankAccount('pm_usBankAccount_accountClosed'), 'pm_usBankAccount_accountClosed'],
    'an account number' => [fn () => stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'usd', 'payment_method_data' => ['type' => 'us_bank_account']] + methodTypes('us_bank_account')), 'payment_method_data[type]'],
    'another type' => [fn () => stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'eur'] + methodTypes('sepa_debit')), 'sepa_debit'],
    'a mandate for a card' => [fn () => stripe()->paymentIntents->create(confirmed(extra: AGREED)), 'mandate_data'],
    'a refund of a bank transfer' => [function () {
        $payment = byBankTransfer($customer = customer());
        sendMoney($customer, 2000);
        stripe()->refunds->create(['payment_intent' => $payment->id]);
    }, 'refund'],
    'a dispute about a bank debit' => [function () {
        $payment = byBankAccount('pm_usBankAccount_success');
        test()->fake->lastPayment()->settles();
        test()->fake->disputePayment($payment->id);
    }, 'us_bank_account'],
    'a planned outcome' => [function () {
        test()->fake->nextConfirmation()->declines();
        byBankAccount();
    }, 'nextConfirmation()'],
    'a planned setup' => [function () {
        test()->fake->nextSetup()->declines();
        savedBankAccount();
    }, 'nextSetup()'],
    'a card in the browser' => [fn () => test()->fake->browser(stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'usd'] + methodTypes('us_bank_account'))->id)->pays(), 'us_bank_account'],
    'authentication of a transfer' => [fn () => test()->fake->browser(byBankTransfer(customer())->id)->completesAuthentication(), 'customer_balance'],
    'a subscription' => [function () {
        $customer = customer();
        $account = stripe()->paymentMethods->attach('pm_usBankAccount_success', ['customer' => $customer])->id;
        stripe()->subscriptions->create(['customer' => $customer, 'default_payment_method' => $account, 'items' => [['price' => weekly()]]]);
    }, 'us_bank_account'],
    'a default of a customer' => [function () {
        $customer = customer();
        $account = stripe()->paymentMethods->attach('pm_usBankAccount_success', ['customer' => $customer])->id;
        stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => $account]]);
    }, 'us_bank_account'],
    'two payments that wait' => [function () {
        byBankTransfer($customer = customer());
        byBankTransfer($customer);
        sendMoney($customer, 500);
    }, 'reconciliation_mode'],
]);

afterEach(function () {
    Time::$frozenAt = null;
});

/** What the payment still waits for, or null when it waits for nothing. */
function stillNeeded(string $payment): ?int
{
    return stripe()->paymentIntents->retrieve($payment)->next_action?->display_bank_transfer_instructions->amount_remaining;
}

function verifiedBankAccount(string $customer): string
{
    return stripe()->paymentMethods->attach('pm_usBankAccount_success', ['customer' => $customer])->id;
}

// Everything here about payments and invoices ended in a decline that Stripe would not give.
it('says that it does not pay invoices from a bank account', function (Closure $call) {
    $customer = customer();
    $account = verifiedBankAccount($customer);
    stripe()->invoiceItems->create(['customer' => $customer, 'amount' => 1000, 'currency' => 'usd']);
    $invoice = stripe()->invoices->create(['customer' => $customer, 'currency' => 'usd', 'pending_invoice_items_behavior' => 'include']);
    $payment = function () use ($invoice): string {
        stripe()->invoices->finalizeInvoice($invoice->id);

        return stripe()->paymentIntents->all(['customer' => $invoice->customer])->data[0]->id;
    };

    expect(thrownBy(fn () => $call($account, $invoice->id, $payment)))->toBeInstanceOf(UnsupportedRequest::class)
        ->and(StripeFake::finish())->toHaveCount(1)->{0}->toContain('us_bank_account');
})->with([
    'a draft' => [fn (string $account, string $invoice) => stripe()->invoices->pay($invoice, ['payment_method' => $account])],
    'a final invoice' => [function (string $account, string $invoice, Closure $payment) {
        $payment();
        stripe()->invoices->pay($invoice, ['payment_method' => $account]);
    }],
    'its default' => [fn (string $account, string $invoice) => stripe()->invoices->update($invoice, ['default_payment_method' => $account])],
    'confirming its payment' => [fn (string $account, string $invoice, Closure $payment) => stripe()->paymentIntents->confirm($payment(), ['payment_method' => $account])],
    'changing its payment' => [fn (string $account, string $invoice, Closure $payment) => stripe()->paymentIntents->update($payment(), ['payment_method' => $account])],
]);

it('says that it does not bill subscriptions to a bank account', function (Closure $call) {
    expect(thrownBy($call))->toBeInstanceOf(UnsupportedRequest::class)
        ->and(StripeFake::finish())->toHaveCount(1)->{0}->toContain('us_bank_account');
})->with([
    'after a trial' => [function () {
        $customer = customer();
        stripe()->subscriptions->create(['customer' => $customer, 'default_payment_method' => verifiedBankAccount($customer), 'trial_period_days' => 7, 'items' => [['price' => weekly()]]]);
    }],
    'from now on' => [function () {
        $subscription = subscribe();
        stripe()->subscriptions->update($subscription->id, ['default_payment_method' => verifiedBankAccount($subscription->customer)]);
    }],
    'saved for later' => [function () {
        $setup = subscribe(null, ['trial_period_days' => 7, 'payment_behavior' => 'default_incomplete', 'payment_settings' => ['save_default_payment_method' => 'on_subscription']])->pending_setup_intent;
        stripe()->setupIntents->confirm($setup, ['payment_method' => 'pm_usBankAccount_success'] + AGREED);
    }],
]);

// https://docs.stripe.com/payments/customer-balance/reconciliation#automatic-cash-reconciliation
it('gives the cash of a canceled payment to the next one that waits', function () {
    $first = byBankTransfer($customer = customer())->id;
    sendMoney($customer, 500);
    $second = byBankTransfer($customer)->id;

    $sent = listenTo(fn () => stripe()->paymentIntents->cancel($first));
    expect([stillNeeded($second), cashOf($customer)])->toBe([1500, 0])
        ->and($sent)->toBe(['customer_cash_balance_transaction.created', 'payment_intent.canceled', 'customer_cash_balance_transaction.created', 'payment_intent.partially_funded'])
        ->and(array_map(fn ($movement) => [$movement->type, $movement->net_amount], stripe()->customers->allCashBalanceTransactions($customer)->data))
        ->toBe([['applied_to_payment', -500], ['unapplied_from_payment', 500], ['applied_to_payment', -500], ['funded', 500]]);

    $third = byBankTransfer($customer, ['amount' => 300])->id;
    $sent = listenTo(fn () => stripe()->paymentIntents->cancel($second));
    expect(stripe()->paymentIntents->retrieve($third)->status)->toBe('succeeded')
        ->and(cashOf($customer))->toBe(200)
        ->and($sent)->toContain('payment_intent.succeeded', 'cash_balance.funds_available');
});

it('leaves the cash of a canceled payment alone when the application applies it', function () {
    $first = byBankTransfer($customer = buyerWithoutReconciliation())->id;
    sendMoney($customer, 500);
    stripe()->paymentIntents->applyCustomerBalance($first, ['amount' => 500, 'currency' => 'gbp']);
    $second = byBankTransfer($customer)->id;
    stripe()->paymentIntents->cancel($first);

    expect([stillNeeded($second), cashOf($customer)])->toBe([2000, 500]);
});

it('does not guess which payment gets the cash of a canceled one', function () {
    $first = byBankTransfer($customer = customer())->id;
    sendMoney($customer, 500);
    byBankTransfer($customer);
    byBankTransfer($customer);

    expect(thrownBy(fn () => stripe()->paymentIntents->cancel($first)))->toBeInstanceOf(UnsupportedRequest::class)
        ->and(StripeFake::finish())->toHaveCount(1)->{0}->toContain('reconciliation_mode');
});

it('uses all the cash that there is when a payment begins', function () {
    sendMoney($customer = customer(), 500);
    $id = byBankTransfer($customer)->id;

    expect([stillNeeded($id), cashOf($customer)])->toBe([1500, 0]);
});

it('uses a bank transfer only for payments in its currency', function () {
    $id = byBankTransfer($customer = customer(), ['currency' => 'usd', 'payment_method_options' => ['customer_balance' => ['funding_type' => 'bank_transfer', 'bank_transfer' => ['type' => 'us_bank_transfer']]]])->id;
    $inPounds = byBankTransfer($customer)->id;
    sendMoney($customer, 500);

    expect([stillNeeded($id), stillNeeded($inPounds), cashOf($customer)])->toBe([2000, 1500, 0]);
});

it('never applies more cash than a payment needs', function () {
    $id = byBankTransfer($customer = buyerWithoutReconciliation())->id;
    sendMoney($customer, 3000);

    expect(refusal(fn () => stripe()->paymentIntents->applyCustomerBalance($id, ['amount' => 2001, 'currency' => 'gbp'])))->toBe([400, null, null])
        ->and([stillNeeded($id), cashOf($customer)])->toBe([2000, 3000]);
});

// https://docs.stripe.com/api/cash_balance/update#update_cash_balance-settings-reconciliation_mode
it('can go back to the reconciliation mode of the account', function () {
    $customer = buyerWithoutReconciliation();
    $settings = stripe()->customers->updateCashBalance($customer, ['settings' => ['reconciliation_mode' => 'merchant_default']])->settings;
    $id = byBankTransfer($customer)->id;
    sendMoney($customer, 500);

    expect([$settings->reconciliation_mode, $settings->using_merchant_default])->toBe(['automatic', true])
        ->and(stillNeeded($id))->toBe(1500);
});

it('keeps the payment options of a later request', function () {
    $create = fn (): string => stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'gbp', 'customer' => customer(), 'payment_method_data' => ['type' => 'customer_balance']] + methodTypes('customer_balance'))->id;

    expect(stripe()->paymentIntents->confirm($create(), BY_TRANSFER)->next_action->type)->toBe('display_bank_transfer_instructions')
        ->and(stripe()->paymentIntents->update($id = $create(), BY_TRANSFER)->payment_method_options->customer_balance->funding_type)->toBe('bank_transfer')
        ->and(stripe()->paymentIntents->confirm($id)->next_action->type)->toBe('display_bank_transfer_instructions');
});

// https://docs.stripe.com/payments/ach-direct-debit/accept-a-payment#microdeposit-verification-failure
it('counts ten wrong attempts for each bank account', function () {
    $id = byBankAccount()->id;
    $setup = savedBankAccount()->id;
    $calls = [
        [fn (array $proof) => stripe()->paymentIntents->verifyMicrodeposits($id, $proof), fn () => stripe()->paymentIntents->confirm($id, ['payment_method' => 'pm_usBankAccount_failMicrodeposits'])],
        [fn (array $proof) => stripe()->setupIntents->verifyMicrodeposits($setup, $proof), fn () => stripe()->setupIntents->confirm($setup, ['payment_method' => 'pm_usBankAccount_failMicrodeposits'] + AGREED)],
    ];
    foreach ($calls as [$verify, $restart]) {
        refusal(fn () => $verify(['amounts' => [7, 8]]));
        refusal(fn () => $verify(['descriptor_code' => 'SM33CC']));
        $restart(); // Another account gets microdeposits of its own.
        $codes = array_map(fn (): ?string => refusal(fn () => $verify(['amounts' => [7, 8]]))[1], range(1, 10));
        expect(array_count_values($codes))->toBe(['payment_method_microdeposit_verification_descriptor_code_mismatch' => 9, 'payment_method_microdeposit_verification_attempts_exceeded' => 1]);
    }
});

it('cannot use a bank account again after its microdeposits failed', function () {
    $payment = byBankAccount();
    refusal(fn () => stripe()->paymentIntents->verifyMicrodeposits($payment->id, ['descriptor_code' => 'SM33CC']));

    expect(refusal(fn () => stripe()->paymentIntents->confirm($payment->id, ['payment_method' => $payment->payment_method])))->toBe([400, null, null]);
});

it('attaches a bank account only once it is verified', function () {
    $customer = customer();
    $setup = savedBankAccount();
    $attach = fn (string $account) => stripe()->paymentMethods->attach($account, ['customer' => $customer]);

    expect(refusal(fn () => $attach('pm_usBankAccount_failMicrodeposits')))->toBe([400, null, null])
        ->and(refusal(fn () => $attach($setup->payment_method)))->toBe([400, null, null])
        ->and(refusal(fn () => stripe()->customers->create(['payment_method' => 'pm_usBankAccount_failMicrodeposits'])))->toBe([400, null, null])
        ->and($attach('pm_usBankAccount_success')->customer)->toBe($customer);

    stripe()->setupIntents->verifyMicrodeposits($setup->id, ['amounts' => [32, 45]]);
    expect($attach($setup->payment_method)->customer)->toBe($customer);
});

// The next working day begins in San Francisco.
it('says when the microdeposits arrive', function (string $now, string $arrival) {
    Time::$frozenAt = (int) strtotime("{$now} UTC");

    expect(gmdate('Y-m-d H:i', byBankAccount()->next_action->verify_with_microdeposits->arrival_date))->toBe($arrival);
})->with([
    'on a Monday' => ['2027-02-01 12:00', '2027-02-02 08:00'],
    'on a Friday' => ['2027-02-05 12:00', '2027-02-08 08:00'],
    'on a Saturday' => ['2027-02-06 12:00', '2027-02-08 08:00'],
    'on a Thursday evening there' => ['2027-02-05 03:00', '2027-02-05 08:00'],
]);

it('checks what the customer agreed to', function (array $acceptance, ?string $missing) {
    $mandate = ['mandate_data' => ['customer_acceptance' => $acceptance]];
    $later = stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'usd', 'payment_method' => 'pm_usBankAccount_success'] + methodTypes('us_bank_account'))->id;
    $setup = stripe()->setupIntents->create(['payment_method' => 'pm_usBankAccount_success'] + methodTypes('us_bank_account'))->id;
    $calls = [
        fn () => byBankAccount('pm_usBankAccount_success', $mandate),
        fn () => stripe()->paymentIntents->confirm($later, $mandate),
        fn () => savedBankAccount('pm_usBankAccount_success', $mandate),
        fn () => stripe()->setupIntents->confirm($setup, $mandate),
    ];
    foreach ($calls as $call) {
        $missing === null
            ? expect($call()->status)->toBeIn(['processing', 'succeeded'])
            : expect(refusal($call))->toBe([400, 'parameter_missing', "mandate_data[customer_acceptance]{$missing}"]);
    }
})->with([
    'online' => [['type' => 'online', 'online' => ['ip_address' => '127.0.0.1', 'user_agent' => 'Safari']], null],
    'offline' => [['type' => 'offline'], null],
    'no type' => [['accepted_at' => 1766900000], '[type]'],
    'online without more' => [['type' => 'online'], '[online]'],
    'no address' => [['type' => 'online', 'online' => ['user_agent' => 'Safari']], '[online][ip_address]'],
    'no browser' => [['type' => 'online', 'online' => ['ip_address' => '127.0.0.1']], '[online][user_agent]'],
]);

it('calls the money of a bank debit a payment in the balance', function () {
    $payment = byBankAccount('pm_usBankAccount_success');
    $this->fake->lastPayment()->settles();

    expect(stripe()->balanceTransactions->all(['source' => $payment->latest_charge])->data[0]->type)->toBe('payment');
});

// https://docs.stripe.com/connect/destination-charges
it('changes how a raised payment is shared', function (array $before, array $change, ?int $fee, ?int $amount) {
    $seller = stripe()->accounts->create(['type' => 'express'])->id;
    $id = increasable(extra: array_merge_recursive(['transfer_data' => ['destination' => $seller]], $before));
    $raised = stripe()->paymentIntents->incrementAuthorization($id, ['amount' => 1500] + $change);
    stripe()->paymentIntents->capture($id);
    $charge = stripe()->charges->retrieve($raised->latest_charge, ['expand' => ['transfer']]);

    expect([$raised->application_fee_amount, $raised->transfer_data->amount ?? null])->toBe([$fee, $amount])
        ->and([$charge->application_fee_amount, $charge->transfer->amount])->toBe([$fee, $amount ?? 1500]);
})->with([
    'the fee' => [['application_fee_amount' => 100], ['application_fee_amount' => 150], 150, null],
    'the amount' => [['transfer_data' => ['amount' => 800]], ['transfer_data' => ['amount' => 1200]], null, 1200],
    'neither' => [['application_fee_amount' => 100], [], 100, null],
]);

it('raises a payment only for the account that has it', function () {
    $account = ['stripe_account' => 'acct_1'];
    $id = stripe()->paymentIntents->create(confirmed('pm_card_visa', ['amount' => 1000, 'currency' => 'usd', 'capture_method' => 'manual'] + MAY_INCREASE), $account)->id;

    expect(refusal(fn () => stripe()->paymentIntents->incrementAuthorization($id, ['amount' => 1500])))->toBe([404, 'resource_missing', 'intent'])
        ->and(stripe()->paymentIntents->incrementAuthorization($id, ['amount' => 1500], $account)->amount_capturable)->toBe(1500);
});

it('sends one event about a raised payment', function () {
    $id = increasable();

    expect(listenTo(fn () => stripe()->paymentIntents->incrementAuthorization($id, ['amount' => 1500])))->toBe(['payment_intent.amount_capturable_updated']);
});

it('raises a large payment to six times its amount at most', function () {
    $id = increasable(extra: ['amount' => 20000]);

    expect(refusal(fn () => stripe()->paymentIntents->incrementAuthorization($id, ['amount' => 120001])))->toBe([400, null, null])
        ->and(stripe()->paymentIntents->incrementAuthorization($id, ['amount' => 120000])->amount)->toBe(120000);
});

it('refuses to hold more than Stripe charges', function () {
    $id = increasable(extra: ['amount' => 999_999_999_999]);

    expect(refusal(fn () => stripe()->paymentIntents->incrementAuthorization($id, ['amount' => 1_000_000_000_000])))->toBe([400, 'amount_too_large', 'amount'])
        ->and(stripe()->paymentIntents->retrieve($id)->amount)->toBe(999_999_999_999);
});

// https://docs.stripe.com/get-started/account/statement-descriptors#requirements
it('changes the statement descriptor of a raised payment', function () {
    $id = increasable();
    $raise = fn (string $descriptor) => stripe()->paymentIntents->incrementAuthorization($id, ['amount' => 1500, 'statement_descriptor' => $descriptor]);

    foreach (['Long enough hotel stays', 'Hotel <b>', '12345'] as $descriptor) {
        expect(refusal(fn () => $raise($descriptor)))->toBe([400, null, 'statement_descriptor']);
    }
    expect(refusal(fn () => $raise('')))->toBe([400, 'parameter_invalid_empty', 'statement_descriptor'])
        ->and(stripe()->paymentIntents->retrieve($id)->amount)->toBe(1000)
        ->and($raise('Long enough hotel stay ')->statement_descriptor)->toBe('Long enough hotel stay')
        ->and(thrownBy(fn () => $raise('Hôtel')))->toBeInstanceOf(UnsupportedRequest::class);
    StripeFake::finish();
});

it('says in the browser too what it does not know about raising a payment', function (array $payment, string $named) {
    $id = stripe()->paymentIntents->create($payment + ['amount' => 1000, 'currency' => 'usd'] + MAY_INCREASE)->id;

    foreach (['pays', 'staysProcessing'] as $step) {
        if ($step === 'pays' || ! isset($payment['capture_method'])) {
            expect(thrownBy(fn () => $this->fake->browser($id)->{$step}())->getMessage())->toContain('request_incremental_authorization')->toContain($named);
        }
    }
})->with([
    'without manual capture' => [[], 'capture_method=manual'],
    'a brand with limited support' => [['capture_method' => 'manual', 'payment_method' => 'pm_card_discover'], 'discover'],
]);

it('names what it does not know about other ways to pay', function (Closure $call, string $named) {
    $error = thrownBy($call);

    expect($error)->toBeInstanceOf(StripeFakeException::class)->and($error->getMessage())->toContain($named);
    StripeFake::finish();
})->with([
    'a transfer without the customer' => [fn () => byBankTransfer(customer(), ['off_session' => true]), 'off_session'],
    'a transfer that is used again' => [fn () => byBankTransfer(customer(), ['setup_future_usage' => 'off_session']), 'setup_future_usage'],
    'a transfer that was to be used again' => [function () {
        $payment = stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'gbp', 'customer' => customer(), 'setup_future_usage' => 'on_session', 'payment_method_data' => ['type' => 'customer_balance']] + BY_TRANSFER + methodTypes('customer_balance'));
        stripe()->paymentIntents->confirm($payment->id);
    }, 'setup_future_usage'],
    'a transfer with a mandate' => [fn () => byBankTransfer(customer(), AGREED), 'mandate_data'],
    'a mandate for a transfer that exists' => [function () {
        $payment = stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'gbp', 'customer' => customer(), 'payment_method_data' => ['type' => 'customer_balance']] + BY_TRANSFER + methodTypes('customer_balance'));
        stripe()->paymentIntents->confirm($payment->id, AGREED);
    }, 'mandate_data'],
    'a mandate for a card that is there' => [function () {
        $payment = stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'usd', 'payment_method' => 'pm_card_visa'] + methodTypes('card'));
        stripe()->paymentIntents->confirm($payment->id, AGREED);
    }, 'mandate_data'],
    'cash alone that the application applies' => [fn () => byBankTransfer(buyerWithoutReconciliation(), ['payment_method_options' => []]), 'reconciliation_mode'],
    'microdeposits from a browser' => [function () {
        $payment = byBankAccount();
        stripe()->paymentIntents->verifyMicrodeposits($payment->id, ['client_secret' => $payment->client_secret, 'amounts' => [32, 45]]);
    }, 'client_secret'],
    'a mandate before the confirmation' => [fn () => savedBankAccount('pm_usBankAccount_success', ['confirm' => false]), 'mandate_data without confirm=true'],
    'a direct charge with a fee' => [fn () => stripe()->charges->create(['amount' => 1000, 'currency' => 'gbp', 'source' => 'tok_visa', 'application_fee' => 10]), 'application_fee'],
    'a direct charge for another account' => [fn () => stripe()->charges->create(['amount' => 1000, 'currency' => 'gbp', 'source' => 'tok_visa', 'destination' => ['account' => 'acct_1']]), 'destination'],
    'a direct charge with a Radar session' => [fn () => stripe()->charges->create(['amount' => 1000, 'currency' => 'gbp', 'source' => 'tok_visa', 'radar_options' => ['session' => 'rse_1']]), 'radar_options'],
    'a bank account in the browser' => [fn () => test()->fake->browserSetup(stripe()->setupIntents->create(methodTypes('us_bank_account'))->id)->savesCard(), 'us_bank_account'],
    'authentication of a bank account' => [fn () => test()->fake->browserSetup(savedBankAccount()->id)->completesAuthentication(), 'microdeposits'],
    'attaching cash' => [fn () => stripe()->paymentMethods->attach(byBankTransfer($customer = customer())->payment_method, ['customer' => $customer]), 'customer_balance'],
    'cash or a card' => [fn () => byBankTransfer(customer(), methodTypes('customer_balance', 'card')), 'customer_balance and another type'],
    'euros outside Germany' => [fn () => byBankTransfer(customer(), ['currency' => 'eur', 'payment_method_options' => ['customer_balance' => ['funding_type' => 'bank_transfer', 'bank_transfer' => ['type' => 'eu_bank_transfer', 'eu_bank_transfer' => ['country' => 'FR']]]]]), 'FR'],
]);

it('takes euros by a German bank transfer', function () {
    $payment = byBankTransfer(customer(), ['currency' => 'eur', 'payment_method_options' => ['customer_balance' => ['funding_type' => 'bank_transfer', 'bank_transfer' => ['type' => 'eu_bank_transfer', 'eu_bank_transfer' => ['country' => 'DE']]]]]);

    expect($payment->next_action->display_bank_transfer_instructions->type)->toBe('eu_bank_transfer');
});

it('refuses a direct charge for an account that does not exist', function () {
    expect(refusal(fn () => stripe()->charges->create(['amount' => 1000, 'currency' => 'gbp', 'source' => 'tok_visa', 'transfer_data' => ['destination' => 'acct_nope']])))->toBe([400, 'resource_missing', 'destination']);
});

it('makes confirmation tokens for cards only', function () {
    expect(thrownBy(fn () => stripe()->testHelpers->confirmationTokens->create(['payment_method' => 'pm_usBankAccount_success']))->getMessage())->toContain('us_bank_account');
    StripeFake::finish();
})->skip(fn () => ! Version::has('ConfirmationToken'), 'This stripe-php release has no confirmation tokens.');
