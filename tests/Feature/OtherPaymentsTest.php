<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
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
