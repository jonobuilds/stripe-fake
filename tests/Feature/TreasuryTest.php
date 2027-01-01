<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeObject;

/*
 * Financial accounts: https://docs.stripe.com/treasury/connect/legacy/v1
 * What Stripe does here is compared in tests/Contract/TreasuryStories.php.
 */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** A financial account with all features. */
function vault(int $money = 0): string
{
    $asked = ['requested' => true];
    $id = stripe()->treasury->financialAccounts->create(['supported_currencies' => ['usd'], 'features' => [
        'financial_addresses' => ['aba' => $asked], 'inbound_transfers' => ['ach' => $asked], 'intra_stripe_flows' => $asked,
        'outbound_payments' => ['ach' => $asked, 'us_domestic_wire' => $asked], 'outbound_transfers' => ['ach' => $asked],
    ]])->id;
    if ($money > 0) {
        treasury('received_credits', ['amount' => $money, 'financial_account' => $id, 'network' => 'ach']);
    }

    return $id;
}

/** @param  array<string, mixed>  $params */
function treasury(string $path, array $params = []): StripeObject
{
    return stripe()->request('post', "/v1/test_helpers/treasury/{$path}", $params + (isset($params['amount']) ? ['currency' => 'usd'] : []), []);
}

/** @param  array<string, mixed>  $params */
function payFrom(string $account, int $amount, array $params = []): StripeObject
{
    return stripe()->treasury->outboundPayments->create($params + ['financial_account' => $account, 'amount' => $amount, 'currency' => 'usd', 'customer' => stripe()->customers->create()->id, 'destination_payment_method' => 'pm_usBankAccount']);
}

/** @param  array<string, mixed>  $params  Without a saved bank account. */
function payBank(string $account, int $amount, array $params): StripeObject
{
    return stripe()->treasury->outboundPayments->create($params + ['financial_account' => $account, 'amount' => $amount, 'currency' => 'usd']);
}

/** Moves money to another financial account of the same owner. */
function transferTo(string $to, string $from, int $amount): StripeObject
{
    return stripe()->treasury->outboundTransfers->create(['financial_account' => $from, 'amount' => $amount, 'currency' => 'usd', 'destination_payment_method_data' => ['type' => 'financial_account', 'financial_account' => $to]]);
}

/** @return array{int, int, int} */
function moneyIn(string $account): array
{
    $balance = stripe()->treasury->financialAccounts->retrieve($account)->balance;

    return [$balance->cash->usd, $balance->inbound_pending->usd, $balance->outbound_pending->usd];
}

it('opens a financial account', function () {
    $account = stripe()->treasury->financialAccounts->create(['supported_currencies' => ['usd'], 'features' => ['financial_addresses' => ['aba' => ['requested' => true]]]]);
    expect($account->status)->toBe('open')
        ->and($account->pending_features)->toBe(['financial_addresses.aba'])
        ->and($account->financial_addresses)->toBe([])
        ->and(isset($account->features))->toBeFalse();

    $account = stripe()->treasury->financialAccounts->retrieve($account->id, ['expand' => ['features', 'financial_addresses.aba.account_number']]);
    expect($account->active_features)->toBe(['financial_addresses.aba'])
        ->and($account->features->financial_addresses->aba->status)->toBe('active')
        ->and($account->financial_addresses[0]->aba->account_number)->toEndWith($account->financial_addresses[0]->aba->account_number_last4)
        ->and($this->fake->lastEvent('treasury.financial_account.features_status_updated')->decoded()->data->previous_attributes->pending_features)->toBe(['financial_addresses.aba']);
});

it('changes the features and closes the account', function () {
    $id = vault();
    stripe()->treasury->financialAccounts->updateFeatures($id, ['intra_stripe_flows' => ['requested' => false], 'card_issuing' => ['requested' => true]]);
    expect(stripe()->treasury->financialAccounts->retrieve($id)->active_features)->toContain('card_issuing')->not->toContain('intra_stripe_flows')
        ->and(stripe()->treasury->financialAccounts->retrieveFeatures($id)->card_issuing->status)->toBe('active');

    if (! Version::has('Treasury\FinancialAccount', 'close')) {
        return;
    }
    $active = stripe()->treasury->financialAccounts->retrieve($id)->active_features;
    $closed = stripe()->treasury->financialAccounts->close($id);
    expect($closed->status)->toBe('closed')
        ->and($closed->status_details->closed->reasons)->toBe(['closed_by_platform'])
        ->and($closed->active_features)->toBe([])
        ->and($closed->restricted_features)->toBe($active)
        ->and(stripe()->treasury->financialAccounts->close($id)->status)->toBe('closed');
});

it('closes an account that was used only when later money has somewhere to go', function () {
    $used = vault(100);
    $forwards = ['forwarding_settings' => ['type' => 'financial_account', 'financial_account' => vault()]];
    expect(fn () => stripe()->treasury->financialAccounts->close($used))->toThrow(InvalidRequestException::class, 'activity in the past 75 days')
        ->and(fn () => stripe()->treasury->financialAccounts->close($used, $forwards))->toThrow(InvalidRequestException::class, 'has to be zero');

    treasury('received_debits', ['amount' => 100, 'financial_account' => $used, 'network' => 'ach']);
    expect(stripe()->treasury->financialAccounts->close($used, $forwards)->status)->toBe('closed');

    treasury('received_debits', ['amount' => 100, 'financial_account' => $quiet = vault(100), 'network' => 'ach']);
    $this->fake->timePasses('76 days');
    expect(stripe()->treasury->financialAccounts->close($quiet)->status)->toBe('closed');
})->skip(! Version::has('Treasury\FinancialAccount', 'close'), 'This version of stripe-php cannot close a financial account.');

it('pays someone', function () {
    $account = vault(5000);
    $payment = payFrom($account, 2000, ['statement_descriptor' => 'Rent']);
    expect($payment->status)->toBe('processing')->and($payment->cancelable)->toBeTrue()->and(moneyIn($account))->toBe([3000, 0, 2000]);

    treasury("outbound_payments/{$payment->id}/post");

    $payment = stripe()->treasury->outboundPayments->retrieve($payment->id, ['expand' => ['transaction.entries', 'transaction.flow_details']]);
    expect($payment->status)->toBe('posted')
        ->and($payment->status_transitions->posted_at)->toBeInt()
        ->and(moneyIn($account))->toBe([3000, 0, 0])
        ->and($payment->transaction->status)->toBe('posted')
        ->and($payment->transaction->amount)->toBe(-2000)
        ->and($payment->transaction->description)->toBe('Created from pm_usBankAccount (6789) | Outbound payment | Rent')
        ->and($payment->transaction->flow_details->outbound_payment->id)->toBe($payment->id)
        ->and(array_map(fn ($entry) => $entry->type, $payment->transaction->entries->data))->toBe(['outbound_payment_posting', 'outbound_payment'])
        ->and($this->fake->lastEvent('treasury.outbound_payment.posted')->decoded()->data)->not->toHaveProperty('previous_attributes');
});

it('gives the money back when a payment does not arrive', function (string $step, string $status, int $cash) {
    $account = vault(5000);
    $payment = payFrom($account, 2000);
    if ($step === 'return') {
        treasury("outbound_payments/{$payment->id}/post");
    }

    $step === 'cancel' ? stripe()->treasury->outboundPayments->cancel($payment->id) : treasury("outbound_payments/{$payment->id}/{$step}");

    $payment = stripe()->treasury->outboundPayments->retrieve($payment->id);
    expect($payment->status)->toBe($status)
        ->and(moneyIn($account))->toBe([$cash, 0, 0])
        ->and($this->fake->lastEvent("treasury.outbound_payment.{$status}")->decoded()->data->object->id)->toBe($payment->id)
        ->and(stripe()->treasury->transactions->all(['financial_account' => $account])->data)->toHaveCount($step === 'return' ? 3 : 2);
})->with([['cancel', 'canceled', 5000], ['fail', 'failed', 5000], ['return', 'returned', 5000]]);

it('lets the test bank accounts decide when time passes', function (string $method, string $status, int $cash) {
    $account = vault(5000);
    $transfer = stripe()->treasury->outboundTransfers->create(['financial_account' => $account, 'amount' => 1000, 'currency' => 'usd', 'destination_payment_method' => $method]);

    $this->fake->timePasses('10 days');

    expect(stripe()->treasury->outboundTransfers->retrieve($transfer->id)->status)->toBe($status)
        ->and(moneyIn($account)[0])->toBe($cash);
})->with([
    ['pm_usBankAccount', 'posted', 4000], ['pm_usBankAccount_processing', 'processing', 4000], ['pm_usBankAccount_canceledByUser', 'canceled', 5000],
    ['pm_usBankAccount_internalFailure', 'failed', 5000], ['pm_usBankAccount_noAccount', 'returned', 5000], ['pm_usBankAccount_expectedArrivalDateUpdated', 'posted', 4000],
]);

it('pays a bank account that the request describes', function () {
    $account = vault(5000);
    $payment = payBank($account, 1000, ['destination_payment_method_options' => ['us_bank_account' => ['network' => 'us_domestic_wire']], 'destination_payment_method_data' => [
        'type' => 'us_bank_account', 'us_bank_account' => ['account_number' => '000111111113', 'routing_number' => '110000000', 'account_holder_type' => 'company'],
        'billing_details' => ['name' => 'Sam', 'address' => ['line1' => 'Main Street 1', 'city' => 'San Francisco', 'state' => 'CA', 'postal_code' => '94111', 'country' => 'US']],
    ]]);
    expect($payment->destination_payment_method_details->us_bank_account->last4)->toBe('1113')
        ->and($payment->destination_payment_method_details->us_bank_account->network)->toBe('us_domestic_wire');

    $this->fake->timePasses('3 days');
    expect(stripe()->treasury->outboundPayments->retrieve($payment->id)->returned_details->code)->toBe('account_closed');
});

it('pays another financial account at once', function () {
    $as = ['stripe_account' => $this->fake->connectAccount()->id];
    $from = vault(5000);
    $to = stripe()->treasury->financialAccounts->create(['supported_currencies' => ['usd'], 'features' => ['intra_stripe_flows' => ['requested' => true]]], $as)->id;
    $send = fn (string $to) => stripe()->treasury->outboundPayments->create(['financial_account' => $from, 'amount' => 1500, 'currency' => 'usd', 'destination_payment_method_data' => ['type' => 'financial_account', 'financial_account' => $to]]);
    $payment = $send($to);

    $credit = stripe()->treasury->receivedCredits->all(['financial_account' => $to, 'expand' => ['data.linked_flows.source_flow_details']], $as)->data[0];
    expect(stripe()->treasury->outboundPayments->retrieve($payment->id)->status)->toBe('posted')
        ->and([moneyIn($from)[0], stripe()->treasury->financialAccounts->retrieve($to, [], $as)->balance->cash->usd])->toBe([3500, 1500])
        ->and($credit->network)->toBe('stripe')
        ->and($credit->linked_flows->source_flow)->toBe($payment->id)
        ->and($credit->linked_flows->source_flow_details->outbound_payment->amount)->toBe(1500)
        ->and(fn () => stripe()->treasury->creditReversals->create(['received_credit' => $credit->id], $as))->toThrow(InvalidRequestException::class, 'source_flow_restricted')
        ->and(fn () => $send($from))->toThrow(InvalidRequestException::class, 'must be different')
        ->and(fn () => $send(vault()))->toThrow(InvalidRequestException::class, 'Use an OutboundTransfer');
});

it('adds the number of a payment once it is on its way', function () {
    $payment = payFrom(vault(5000), 100);
    $track = fn (string $type, array $number) => treasury("outbound_payments/{$payment->id}", ['tracking_details' => ['type' => $type, $type => $number]]);
    expect(fn () => $track('ach', ['trace_id' => '1234']))->toThrow(InvalidRequestException::class, 'in the `processing` state');

    treasury("outbound_payments/{$payment->id}/post");
    expect($track('ach', ['trace_id' => '1234'])->tracking_details->ach->trace_id)->toBe('1234')
        ->and(fn () => $track('us_domestic_wire', ['imad' => '1']))->toThrow(InvalidRequestException::class, 'bank account network `ach`');
})->skip(! Version::has('Treasury\OutboundPayment', 'cancel') || Version::isBefore('2024-06-20'), 'No tracking details before 2024-06-20.');

it('brings money from a bank account', function () {
    $account = vault();
    $pull = fn (string $method) => stripe()->treasury->inboundTransfers->create(['financial_account' => $account, 'amount' => 1000, 'currency' => 'usd', 'origin_payment_method' => $method]);
    $transfer = $pull('pm_usBankAccount');
    expect($transfer->status)->toBe('processing')->and($transfer->transaction)->toBeNull()->and(moneyIn($account)[0])->toBe(0);

    treasury("inbound_transfers/{$transfer->id}/succeed");
    expect(moneyIn($account)[0])->toBe(1000);

    $returned = treasury("inbound_transfers/{$transfer->id}/return");
    expect($returned->status)->toBe('succeeded')
        ->and($returned->returned)->toBeTrue()
        ->and(stripe()->treasury->receivedDebits->retrieve($returned->linked_flows->received_debit)->linked_flows->inbound_transfer)->toBe($transfer->id)
        ->and(moneyIn($account)[0])->toBe(0);

    $failing = $pull('pm_usBankAccount_insufficientFunds');
    $this->fake->timePasses('3 days');
    expect(stripe()->treasury->inboundTransfers->retrieve($failing->id)->failure_details->code)->toBe('insufficient_funds')
        ->and(stripe()->treasury->inboundTransfers->cancel($pull('pm_usBankAccount')->id)->status)->toBe('canceled');
});

it('reverses what others sent and took', function () {
    $account = vault(5000);
    $credit = stripe()->treasury->receivedCredits->all(['financial_account' => $account])->data[0];
    $debit = treasury('received_debits', ['amount' => 700, 'financial_account' => $account, 'network' => 'ach']);
    expect(moneyIn($account))->toBe([4300, 0, 0]);

    $back = stripe()->treasury->debitReversals->create(['received_debit' => $debit->id]);
    expect($back->status)->toBe('processing')->and($back->transaction)->toBeNull()->and(moneyIn($account))->toBe([4300, 0, 0]);
    $this->fake->timePasses('25 hours');
    expect(stripe()->treasury->debitReversals->retrieve($back->id)->status)->toBe('succeeded')->and(moneyIn($account))->toBe([5000, 0, 0]);

    stripe()->treasury->creditReversals->create(['received_credit' => $credit->id]);
    expect(moneyIn($account))->toBe([0, 0, 5000])
        ->and(fn () => stripe()->treasury->creditReversals->create(['received_credit' => $credit->id]))->toThrow(InvalidRequestException::class, 'already_reversed');
    $this->fake->timePasses('25 hours');
    expect(moneyIn($account))->toBe([0, 0, 0])
        ->and($this->fake->lastEvent('treasury.credit_reversal.posted')->decoded()->data->object->status)->toBe('posted');
});

it('fails a debit without enough money', function () {
    $account = vault(100);
    $debit = treasury('received_debits', ['amount' => 700, 'financial_account' => $account, 'network' => 'ach']);

    expect($debit->status)->toBe('failed')
        ->and($debit->failure_code)->toBe('insufficient_funds')
        ->and($debit->transaction)->toBeNull()
        ->and(moneyIn($account)[0])->toBe(100);
});

it('refuses what Stripe does not allow', function (Closure $do, string $problem) {
    expect(fn () => $do(vault(100)))->toThrow(InvalidRequestException::class, $problem);
})->with([
    'too much money' => [fn (string $account) => payFrom($account, 101), 'create an OutboundPayment of this amount $1.01 usd.'],
    'another currency' => [fn (string $account) => payFrom($account, 1, ['currency' => 'gbp']), 'the gbp currency is not supported'],
    'a card' => [fn (string $account) => payFrom($account, 1, ['destination_payment_method' => stripe()->paymentMethods->create(['type' => 'card', 'card' => ['token' => 'tok_visa']])->id]), 'US bank accounts only'],
    'an unknown bank account' => [fn (string $account) => payFrom($account, 1, ['destination_payment_method' => 'pm_nope']), 'pm_nope'],
    'a feature that nobody asked for' => [fn (string $account) => stripe()->treasury->outboundTransfers->create(['financial_account' => $account, 'amount' => 1, 'currency' => 'usd', 'destination_payment_method' => 'pm_usBankAccount', 'destination_payment_method_options' => ['us_bank_account' => ['network' => 'us_domestic_wire']]]), 'outbound_transfers.us_domestic_wire'],
    'an unknown account' => [fn () => payFrom('fa_nope', 1), 'fa_nope'],
    'a payment that is over' => [function (string $account) {
        $id = payFrom($account, 1)->id;
        treasury("outbound_payments/{$id}/post");
        stripe()->treasury->outboundPayments->cancel($id);
    }, 'not cancelable'],
    'a long text' => [fn (string $account) => payFrom($account, 1, ['statement_descriptor' => 'RENT OF MAY']), 'at most 10 characters'],
    'a test bank account of nobody' => [fn (string $account) => stripe()->treasury->outboundPayments->create(['financial_account' => $account, 'amount' => 1, 'currency' => 'usd', 'destination_payment_method' => 'pm_usBankAccount']), 'provide a Customer'],
]);

// https://docs.stripe.com/treasury/connect/legacy/v1/account-management/financial-account-features#restricted-features
it('restricts what goes in and out', function () {
    $account = vault(5000);
    $changed = stripe()->treasury->financialAccounts->update($account, ['platform_restrictions' => ['outbound_flows' => 'restricted']]);
    expect($changed->platform_restrictions->toArray())->toBe(['inbound_flows' => 'unrestricted', 'outbound_flows' => 'restricted'])
        ->and($changed->restricted_features)->toBe(['financial_addresses.aba', 'intra_stripe_flows', 'outbound_payments.ach', 'outbound_payments.us_domestic_wire', 'outbound_transfers.ach'])
        ->and($changed->active_features)->toBe(['inbound_transfers.ach'])
        ->and(stripe()->treasury->financialAccounts->retrieveFeatures($account)->outbound_payments->ach->status_details[0]->toArray())
        ->toBe(['code' => 'restricted_by_platform', 'resolution' => 'remove_restriction', 'restriction' => 'outbound_flows'])
        ->and(fn () => payFrom($account, 100))->toThrow(InvalidRequestException::class, 'outbound_flows')
        ->and(treasury('received_credits', ['amount' => 100, 'financial_account' => $account, 'network' => 'ach'])->status)->toBe('succeeded');

    stripe()->treasury->financialAccounts->update($account, ['platform_restrictions' => ['outbound_flows' => 'unrestricted']]);
    expect(payFrom($account, 100)->status)->toBe('processing');
});

it('opens the account number once nothing is restricted', function () {
    $new = stripe()->treasury->financialAccounts->create(['supported_currencies' => ['usd'], 'platform_restrictions' => ['inbound_flows' => 'restricted'], 'features' => ['financial_addresses' => ['aba' => ['requested' => true]]]])->id;
    expect(stripe()->treasury->financialAccounts->retrieve($new)->financial_addresses)->toBe([]);

    stripe()->treasury->financialAccounts->update($new, ['platform_restrictions' => ['inbound_flows' => 'unrestricted']]);
    expect(stripe()->treasury->financialAccounts->retrieve($new)->financial_addresses)->toHaveCount(1);
});

it('lists by the time at which money moved', function () {
    $account = vault(5000);
    $first = payFrom($account, 100, ['destination_payment_method' => 'pm_usBankAccount_processing']);
    $this->fake->timePasses('1 minute');
    $second = payFrom($account, 200);
    treasury("outbound_payments/{$second->id}/post");
    $this->fake->timePasses('1 minute');
    treasury("outbound_payments/{$first->id}/post");
    $ids = fn (array $by) => array_map(fn ($one) => $one->id, stripe()->treasury->transactions->all(['financial_account' => $account, 'limit' => 2] + $by)->data);

    expect($ids([]))->toBe([$second->transaction, $first->transaction])
        ->and($ids(['order_by' => 'posted_at', 'status' => 'posted']))->toBe([$first->transaction, $second->transaction])
        ->and(fn () => $ids(['status_transitions' => ['posted_at' => ['gt' => 0]]]))->toThrow(InvalidRequestException::class, 'order_by=posted_at')
        ->and($ids(['status' => 'posted', 'order_by' => 'posted_at', 'status_transitions' => ['posted_at' => ['gt' => 0]]]))->toHaveCount(2);
});

// https://docs.stripe.com/treasury/connect/legacy/v1/moving-money/payouts
it('moves money between the payments balance and a financial account', function () {
    $account = vault(3000);
    $this->fake->banksWith($account);
    $topUp = fn (int $amount) => stripe()->topups->create(['amount' => $amount, 'currency' => 'usd', 'description' => 'More'])->id;
    $this->fake->topUp($paid = $topUp(2000))->succeeds();
    $debit = stripe()->treasury->receivedDebits->all(['financial_account' => $account])->data[0];
    expect(moneyIn($account)[0])->toBe(1000)
        ->and($debit->linked_flows->topup ?? null)->toBe(Version::isBefore('2026-01-28') ? null : $paid)
        ->and($debit->initiating_payment_method_details->balance)->toBe('payments');

    $payout = stripe()->payouts->create(['amount' => 500, 'currency' => 'usd'])->id;
    $this->fake->payout($payout)->arrives();
    $credit = stripe()->treasury->receivedCredits->all(['financial_account' => $account])->data[0];
    expect(moneyIn($account)[0])->toBe(1500)
        ->and($credit->linked_flows->source_flow)->toBe($payout)
        ->and($credit->linked_flows->source_flow_type)->toBe('payout');

    $tooMuch = $topUp(9000);
    $this->fake->timePasses('7 days');
    expect(stripe()->topups->retrieve($tooMuch)->status)->toBe('failed');
});

it('says where money goes after an account is closed', function () {
    $close = fn (string $to) => stripe()->treasury->financialAccounts->close(vault(), ['forwarding_settings' => ['type' => 'payment_method', 'payment_method' => $to]]);

    expect($close('pm_usBankAccount')->status)->toBe('closed')
        ->and(fn () => $close('pm_unknown'))->toThrow(InvalidRequestException::class, 'pm_unknown');
})->skip(! Version::has('Treasury\FinancialAccount', 'close'), 'This version of stripe-php cannot close a financial account.');

// https://docs.stripe.com/api/setup_intents/create#create_setup_intent-attach_to_self
it('saves a bank account for the own account', function () {
    $save = fn (array $extra = [], string $type = 'us_bank_account') => stripe()->setupIntents->create($extra + ['attach_to_self' => true, 'confirm' => true, 'payment_method' => 'pm_usBankAccount_success', 'mandate_data' => ['customer_acceptance' => ['type' => 'offline']], ...methodTypes($type)]);
    $setup = $save(['flow_directions' => ['inbound', 'outbound']]);
    expect($setup->status)->toBe('succeeded')
        ->and($setup->attach_to_self)->toBeTrue()
        ->and($save(['payment_method' => $setup->payment_method])->status)->toBe('succeeded')
        ->and(stripe()->treasury->inboundTransfers->create(['financial_account' => vault(), 'amount' => 100, 'currency' => 'usd', 'origin_payment_method' => $setup->payment_method])->status)->toBe('processing')
        ->and(fn () => $save(['customer' => stripe()->customers->create()->id]))->toThrow(InvalidRequestException::class, 'no customer')
        ->and(thrownBy(fn () => stripe()->setupIntents->create(['attach_to_self' => true, 'confirm' => true, 'payment_method' => 'pm_card_visa', ...methodTypes('card')]))->getStripeCode())->toBe('payment_method_unsupported_type')
        ->and(isset(stripe()->setupIntents->create(methodTypes('card'))->attach_to_self))->toBeFalse()
        ->and(stripe()->paymentMethods->detach($setup->payment_method)->id)->toBe($setup->payment_method);
});

// https://docs.stripe.com/treasury/connect/legacy/v1/account-management/financial-accounts#handle-transactions-on-closed-accounts
it('forwards what reaches a closed account', function () {
    $close = fn (?array $to) => stripe()->treasury->financialAccounts->close(vault(), $to === null ? [] : ['forwarding_settings' => $to])->id;
    $other = vault(1000);
    $closed = $close(['type' => 'financial_account', 'financial_account' => $other]);
    transferTo($closed, vault(1000), 500);
    expect(moneyIn($other)[0])->toBe(1500)
        ->and(moneyIn($closed)[0])->toBe(0);

    $closed = $close(['type' => 'payment_method', 'payment_method' => 'pm_usBankAccount']);
    transferTo($closed, vault(1000), 500);
    expect(moneyIn($closed)[0])->toBe(0)
        ->and(stripe()->treasury->transactions->all(['financial_account' => $closed])->data)->toHaveCount(2)
        // The test helpers of Stripe do not follow the settings.
        ->and(treasury('received_credits', ['amount' => 500, 'financial_account' => $closed, 'network' => 'ach'])->failure_code)->toBe('account_closed')
        ->and(treasury('received_debits', ['amount' => 500, 'financial_account' => $closed, 'network' => 'ach'])->failure_code)->toBe('account_closed');
})->skip(! Version::has('Treasury\FinancialAccount', 'close'), 'This version of stripe-php cannot close a financial account.');

it('keeps money away from an account that the platform restricted', function () {
    $restricted = vault(1000);
    stripe()->treasury->financialAccounts->update($restricted, ['platform_restrictions' => ['inbound_flows' => 'restricted', 'outbound_flows' => 'restricted']]);
    expect(treasury('received_credits', ['amount' => 500, 'financial_account' => $restricted, 'network' => 'ach'])->failure_code)->toBe('account_frozen')
        ->and(treasury('received_credits', ['amount' => 500, 'financial_account' => $restricted, 'network' => 'us_domestic_wire'])->status)->toBe('succeeded')
        ->and(treasury('received_debits', ['amount' => 500, 'financial_account' => $restricted, 'network' => 'ach'])->failure_code)->toBe('account_frozen')
        ->and(moneyIn($restricted)[0])->toBe(1500);

    if (Version::isBefore('2025-01-27')) { // Transfers go to banks only.
        return;
    }
    $payment = transferTo($restricted, $sender = vault(1000), 400);
    $payment = stripe()->treasury->outboundTransfers->retrieve($payment->id);
    expect([$payment->status, $payment->returned_details->code, moneyIn($sender)[0]])->toBe(['returned', 'account_frozen', 1000]);
});

it('takes a payout back from a financial account', function () {
    $as = ['stripe_account' => $this->fake->connectAccount()->id];
    $account = stripe()->treasury->financialAccounts->create(['supported_currencies' => ['usd'], 'features' => ['financial_addresses' => ['aba' => ['requested' => true]]]], $as)->id;
    $this->fake->banksWith($account);
    stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'usd', 'payment_method' => 'pm_card_bypassPending', 'confirm' => true, 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']], $as);
    $payout = stripe()->payouts->create(['amount' => 600, 'currency' => 'usd'], $as)->id;
    $this->fake->payout($payout)->arrives();

    $reversing = stripe()->payouts->reverse($payout, [], $as)->id;
    $this->fake->payout($reversing)->arrives();
    $debit = stripe()->treasury->receivedDebits->all(['financial_account' => $account], $as)->data[0];
    expect([$debit->amount, $debit->linked_flows->payout ?? null])->toBe([600, Version::isBefore('2023-10-16') ? null : $reversing])
        ->and(stripe()->treasury->financialAccounts->retrieve($account, [], $as)->balance->cash->usd)->toBe(0);
});

// Checked in Stripe test mode on 2026-12-31.
it('takes money only from a bank account that was verified', function () {
    $bank = stripe()->paymentMethods->create(['type' => 'us_bank_account', 'us_bank_account' => ['routing_number' => '110000000', 'account_number' => '000123456789', 'account_holder_type' => 'individual'], 'billing_details' => ['name' => 'Jenny Rosen']])->id;
    $pull = fn (string $method) => stripe()->treasury->inboundTransfers->create(['amount' => 500, 'currency' => 'usd', 'financial_account' => vault(), 'origin_payment_method' => $method, 'description' => 'Savings']);

    expect(fn () => $pull($bank))->toThrow(InvalidRequestException::class, 'Only verified bank accounts')
        ->and($pull('pm_usBankAccount')->status)->toBe('processing');
});

it('pays only a bank account of the customer that it names', function () {
    $customer = stripe()->customers->create()->id;
    $bank = stripe()->paymentMethods->attach('pm_usBankAccount_success', ['customer' => $customer])->id;
    $from = vault(1000);

    expect(fn () => payFrom($from, 100, ['destination_payment_method' => $bank]))->toThrow(InvalidRequestException::class, 'belongs to the customer')
        ->and(payFrom($from, 100, ['destination_payment_method' => $bank, 'customer' => $customer, 'currency' => 'USD'])->currency)->toBe('usd');
});

it('changes nothing when an account cannot close', function () {
    $used = vault(100);
    expect(fn () => stripe()->treasury->financialAccounts->close($used, ['forwarding_settings' => ['type' => 'financial_account', 'financial_account' => vault()]]))->toThrow(InvalidRequestException::class, 'has to be zero')
        ->and(fn () => stripe()->treasury->financialAccounts->close($used))->toThrow(InvalidRequestException::class, 'activity in the past 75 days');
})->skip(! Version::has('Treasury\FinancialAccount', 'close'), 'This version of stripe-php cannot close a financial account.');
