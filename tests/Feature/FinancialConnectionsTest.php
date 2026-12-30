<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\ConnectedBankTimes;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;

/*
 * Bank accounts that customers connect: https://docs.stripe.com/financial-connections
 * The stories compare sessions with Stripe. The rest follows the documentation, because only a person can connect an account.
 */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** @param  array<string, mixed>  $params */
function bank(StripeFake $fake, array $params = []): ConnectedBankTimes
{
    $session = stripe()->financialConnections->sessions->create($params + [
        'account_holder' => ['type' => 'customer', 'customer' => stripe()->customers->create()->id],
        'permissions' => ['balances', 'ownership', 'payment_method', 'transactions'],
    ]);

    return $fake->connectBank($session->id);
}

it('connects a bank account', function () {
    $customer = stripe()->customers->create()->id;
    $session = stripe()->financialConnections->sessions->create(['account_holder' => ['type' => 'customer', 'customer' => $customer], 'permissions' => ['balances']]);

    $bank = $this->fake->connectBank($session->id, ['last4' => '1234', 'institution_name' => 'My Bank']);

    $account = stripe()->financialConnections->accounts->retrieve($bank->id);
    expect($account->last4)->toBe('1234')
        ->and($account->institution_name)->toBe('My Bank')
        ->and($account->status)->toBe('active')
        ->and($account->permissions)->toBe(['balances'])
        ->and($account->account_holder->customer)->toBe($customer)
        ->and($this->fake->lastEvent('financial_connections.account.created')->decoded()->data->object->id)->toBe($bank->id)
        ->and(stripe()->financialConnections->sessions->retrieve($session->id)->accounts->data[0]->id)->toBe($bank->id)
        ->and(stripe()->financialConnections->accounts->all(['account_holder' => ['customer' => $customer]])->data)->toHaveCount(1)
        ->and(stripe()->financialConnections->accounts->all(['account_holder' => ['customer' => stripe()->customers->create()->id]])->data)->toBe([]);
});

it('refreshes the balance', function () {
    $bank = bank($this->fake);
    $pending = stripe()->financialConnections->accounts->refresh($bank->id, ['features' => ['balance']]);
    expect($pending->balance_refresh->status)->toBe('pending')->and($pending->balance)->toBeNull();

    $event = $bank->refreshesBalance(6000, available: 5000);

    $account = stripe()->financialConnections->accounts->retrieve($bank->id);
    expect($event->type)->toBe('financial_connections.account.refreshed_balance')
        ->and($account->balance_refresh->status)->toBe('succeeded')
        ->and($account->balance->current->usd)->toBe(6000)
        ->and($account->balance->cash->available->usd)->toBe(5000);
});

it('says who owns the account', function () {
    $bank = bank($this->fake, ['prefetch' => ['ownership']]);
    $bank->refreshesOwnership([['name' => 'Jenny Rosen', 'email' => 'jenny@example.com'], ['name' => 'Sam']]);

    $account = stripe()->financialConnections->accounts->retrieve($bank->id, ['expand' => ['ownership']]);
    expect($account->ownership->owners->data[0]->object)->toBe('financial_connections.account_owner')
        ->and(stripe()->financialConnections->accounts->allOwners($bank->id, ['ownership' => $account->ownership->id])->data)->toHaveCount(2);
});

it('brings new transactions to an application that subscribed', function () {
    $bank = bank($this->fake);
    stripe()->financialConnections->accounts->subscribe($bank->id, ['features' => ['transactions']]);

    $bank->refreshesTransactions([['amount' => -1200, 'description' => 'Coffee', 'status' => 'pending'], ['amount' => 5000]]);
    $all = fn (array $params = []) => stripe()->financialConnections->transactions->all($params + ['account' => $bank->id])->data;
    $coffee = array_values(array_filter($all(), fn ($transaction) => $transaction->description === 'Coffee'))[0];
    $refresh = stripe()->financialConnections->accounts->retrieve($bank->id)->transaction_refresh->id;
    expect($all())->toHaveCount(2)->and($coffee->status_transitions->posted_at)->toBeNull();

    $bank->refreshesTransactions([['id' => $coffee->id, 'status' => 'posted']]);
    $new = $all(['transaction_refresh' => ['after' => $refresh]]);
    expect($all())->toHaveCount(2)
        ->and($new)->toHaveCount(1)
        ->and($new[0]->status)->toBe('posted')
        ->and($new[0]->amount)->toBe(-1200)
        ->and(stripe()->financialConnections->accounts->unsubscribe($bank->id, ['features' => ['transactions']])->subscriptions ?? [])->toBe([]);
})->skip(! Version::has('FinancialConnections\Account', 'subscribe'), 'This stripe-php cannot subscribe to transactions.');

it('loses an account and gets it back', function () {
    $bank = bank($this->fake);
    expect($bank->isDeactivated()->type)->toBe('financial_connections.account.deactivated')
        ->and(fn () => stripe()->financialConnections->accounts->refresh($bank->id, ['features' => ['balance']]))->toThrow(InvalidRequestException::class, 'inactive');

    $bank->isReactivated();
    stripe()->financialConnections->accounts->refresh($bank->id, ['features' => ['balance']]);
    expect($bank->failsToRefresh('balance')->decoded()->data->object->balance_refresh->status)->toBe('failed')
        ->and(stripe()->financialConnections->accounts->disconnect($bank->id)->status)->toBe('disconnected')
        ->and($this->fake->lastEvent('financial_connections.account.disconnected')->decoded()->data->previous_attributes->status)->toBe('active');
});

it('refuses what the customer did not allow', function () {
    $bank = bank($this->fake, ['permissions' => ['payment_method']]);

    expect(fn () => stripe()->financialConnections->accounts->refresh($bank->id, ['features' => ['balance']]))->toThrow(InvalidRequestException::class, 'balances');
});

it('refuses what cannot happen at a bank', function (Closure $do, string $problem) {
    expect(fn () => $do(bank($this->fake), $this->fake))->toThrow(StripeFakeException::class, $problem);
})->with([
    'an answer to nothing' => [fn (ConnectedBankTimes $bank) => $bank->refreshesBalance(1), 'Nobody asked'],
    'connecting an active account again' => [fn (ConnectedBankTimes $bank) => $bank->isReactivated(), 'is active, not inactive'],
    'a transaction without an amount' => [fn (ConnectedBankTimes $bank) => $bank->refreshesTransactions([['description' => 'x']]), 'needs an amount'],
    'an unknown session' => [fn (ConnectedBankTimes $bank, StripeFake $fake) => $fake->connectBank('fcsess_nope'), 'no Financial Connections session'],
    'an unknown account' => [fn (ConnectedBankTimes $bank, StripeFake $fake) => $fake->connectedBank('fca_nope'), 'no connected bank account'],
]);

it('pays with the connected account', function () {
    $bank = bank($this->fake);
    $new = fn (array $params = []) => stripe()->paymentMethods->create($params + ['type' => 'us_bank_account', 'us_bank_account' => ['financial_connections_account' => $bank->id], 'billing_details' => ['name' => 'Jenny Rosen']]);
    $method = $new();
    $pay = fn (string $method) => stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'usd', 'confirm' => true, 'payment_method' => $method, 'mandate_data' => ['customer_acceptance' => ['type' => 'offline']], ...methodTypes('us_bank_account')]);
    expect($method->us_bank_account->financial_connections_account)->toBe($bank->id)
        ->and($method->us_bank_account->bank_name)->toBe('StripeBank')
        ->and($method->us_bank_account->last4)->toBe('6789')
        ->and(fn () => $new(['billing_details' => ['email' => 'a@example.com']]))->toThrow(InvalidRequestException::class, 'billing_details[name]')
        ->and(fn () => $new(['us_bank_account' => ['financial_connections_account' => 'fca_nope']]))->toThrow(InvalidRequestException::class, 'fca_nope')
        ->and($pay($method->id)->status)->toBe('processing');

    $method = $new();
    $bank->hasTokenizedNumber('deactivated');
    $changed = $this->fake->lastEvent('payment_method.automatically_updated')->decoded()->data->object;
    expect($changed->us_bank_account->status_details->blocked->reason)->toBe('tokenized_account_number_deactivated')
        ->and(thrownBy(fn () => $pay($method->id))->getStripeCode())->toBe('bank_account_unusable');

    $bank->hasTokenizedNumber();
    expect($pay($new()->id)->status)->toBe('processing');
})->skip(Version::isBefore('2025-11-17'), 'This API version has no account numbers.');

it('says that an account number will expire', function () {
    $bank = bank($this->fake);
    $event = $bank->numberExpires(40);
    $types = fn () => array_map(fn ($sent) => $sent->type, $this->fake->events());
    expect($event->type)->toBe('financial_connections.account.account_numbers_updated')
        ->and($types())->not->toContain('financial_connections.account.upcoming_account_number_expiry');

    $this->fake->timePasses('11 days');
    expect($types())->toContain('financial_connections.account.upcoming_account_number_expiry');
    $this->fake->timePasses('30 days');
    $number = stripe()->financialConnections->accounts->retrieve($bank->id)->account_numbers[0];
    expect($number->status)->toBe(Version::isBefore('2026-09-30') ? 'deactivated' : 'expired')
        ->and($number->identifier_type)->toBe('tokenized_account_number');
})->skip(Version::isBefore('2025-11-17'), 'This API version has no account numbers.');

it('says that an account will be lost', function () {
    $bank = bank($this->fake);
    $bank->willBeDeactivated(10);
    $account = fn () => stripe()->financialConnections->accounts->retrieve($bank->id);
    expect(array_map(fn ($sent) => $sent->type, $this->fake->events()))->toContain('financial_connections.account.upcoming_deactivation')
        ->and($account()->status_details->active->action)->toBe('relink_required');

    $bank->willBeDeactivated(null);
    $this->fake->timePasses('20 days');
    expect($account()->status)->toBe('active');

    $bank->willBeDeactivated(40, 'institution_requirement');
    $this->fake->timePasses('41 days');
    expect($account()->status)->toBe('inactive')
        ->and(fn () => $bank->willBeDeactivated())->toThrow(StripeFakeException::class, 'inactive');
})->skip(Version::isBefore('2026-06-24'), 'This API version does not say when an account will be lost.');

it('refuses an address without https', function (string $url) {
    stripe()->financialConnections->sessions->create(['account_holder' => ['type' => 'customer', 'customer' => stripe()->customers->create()->id], 'permissions' => ['balances'], 'return_url' => $url]);
})->with(['foo', 'http://localhost', 'https://'])->throws(InvalidRequestException::class, 'return_url');

it('pays and saves with a connected bank account in payment_method_data', function () {
    $bank = bank($this->fake);
    $data = ['type' => 'us_bank_account', 'us_bank_account' => ['financial_connections_account' => $bank->id], 'billing_details' => ['name' => 'Jenny Rosen']];
    $mandate = ['customer_acceptance' => ['type' => 'offline']];
    $never = ['automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']];
    $payment = stripe()->paymentIntents->create($never + ['amount' => 1000, 'currency' => 'usd', 'payment_method_data' => $data, 'mandate_data' => $mandate, 'confirm' => true]);
    $method = stripe()->paymentMethods->retrieve($payment->payment_method);
    expect($payment->status)->toBe('processing')
        ->and($method->us_bank_account->financial_connections_account)->toBe($bank->id)
        ->and($method->billing_details->name)->toBe('Jenny Rosen');

    $setup = stripe()->setupIntents->create($never + ['payment_method_data' => $data, 'mandate_data' => $mandate, 'confirm' => true]);
    expect($setup->status)->toBe('succeeded');
});

// https://docs.stripe.com/financial-connections/tokenized-account-numbers#external-bank-accounts
it('stops payouts to a connected bank account whose number ends', function () {
    $bank = bank($this->fake);
    $account = $this->fake->connectAccount()->id;
    $external = stripe()->accounts->createExternalAccount($account, ['external_account' => $bank->givesToken(), 'default_for_currency' => true]);
    expect([$external->status, $external->last4])->toBe(['new', stripe()->financialConnections->accounts->retrieve($bank->id)->last4]);

    $bank->hasTokenizedNumber('deactivated');
    $status = fn (): string => stripe()->accounts->retrieveExternalAccount($account, $external->id)->status;
    $event = $this->fake->lastEvent('account.external_account.updated')->decoded();
    expect($status())->toBe('tokenized_account_number_deactivated')
        ->and($event->account)->toBe($account)
        ->and($event->data->previous_attributes->status)->toBe('new');

    $as = ['stripe_account' => $account];
    stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'usd', 'payment_method' => 'pm_card_bypassPending', 'confirm' => true, 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']], $as);
    $payout = stripe()->payouts->create(['amount' => 500, 'currency' => 'usd', 'destination' => $external->id], $as)->id;
    $this->fake->payout($payout)->arrives();
    expect(stripe()->payouts->retrieve($payout, [], $as)->failure_code)->toBe('invalid_account_number');

    $bank->hasTokenizedNumber();
    expect($status())->toBe('new');
})->skip(Version::isBefore('2025-11-17'), 'This API version has no account numbers.');
