<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeObject;

/*
 * Cards that an application issues: https://docs.stripe.com/issuing
 * What cards that spend a financial account do was compared with a sandbox in the US: see tests/Contract/IssuedCardStories.php.
 */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

const CARDHOLDER_ADDRESS = ['line1' => '123 Main Street', 'city' => 'San Francisco', 'state' => 'CA', 'postal_code' => '94111', 'country' => 'US'];

/** @param  array<string, mixed>  $extra */
function employee(array $extra = []): string
{
    return stripe()->issuing->cardholders->create($extra + ['name' => 'Jenny Rosen', 'email' => 'jenny@example.com', 'billing' => ['address' => CARDHOLDER_ADDRESS]])->id;
}

/** @param  array<string, mixed>  $extra */
function issued(array $extra = []): string
{
    return stripe()->issuing->cards->create($extra + ['cardholder' => $extra['cardholder'] ?? employee(), 'currency' => 'usd', 'type' => 'virtual', 'status' => 'active'])->id;
}

/** @param  array<string, mixed>  $extra */
function spend(string $card, int $amount, array $extra = []): StripeObject
{
    return stripe()->request('post', '/v1/test_helpers/issuing/authorizations', ['card' => $card, 'amount' => $amount] + $extra, []);
}

/** @param  array<string, mixed>  $params */
function helper(string $path, array $params = []): StripeObject
{
    return stripe()->request('post', "/v1/test_helpers/issuing/{$path}", $params, []);
}

/** @return list<string> */
function issuingEvents(StripeFake $fake): array
{
    return array_values(array_filter(array_map(fn ($event) => $event->type, $fake->events()), fn (string $type) => ! str_starts_with($type, 'issuing_card')));
}

it('issues a virtual card', function () {
    $card = stripe()->issuing->cards->retrieve(issued(), ['expand' => ['number', 'cvc']]);

    expect($card->number)->toMatch('/^400000999\d{7}$/')
        ->and(substr($card->number, -4))->toBe($card->last4)
        ->and($card->cvc)->toMatch('/^\d{3}$/')
        ->and($card->cardholder->name)->toBe('Jenny Rosen')
        ->and($card->status)->toBe('active')
        ->and($card->wallets->apple_pay->eligible)->toBeTrue()
        ->and($card->spending_controls->spending_limits[0]->toArray())->toBe(['amount' => 50000, 'categories' => [], 'interval' => 'daily'])
        ->and(stripe()->issuing->cards->retrieve($card->id)->toArray())->not->toHaveKeys(['number', 'cvc'])
        ->and(stripe()->issuing->cards->all(['cardholder' => $card->cardholder->id])->data)->toHaveCount(1)
        ->and(stripe()->issuing->cards->all(['cardholder' => employee()])->data)->toBe([]);
});

it('delivers a physical card', function () {
    $card = issued(['type' => 'physical', 'status' => 'inactive', 'shipping' => ['name' => 'Jenny Rosen', 'address' => CARDHOLDER_ADDRESS]]);
    expect(stripe()->issuing->cards->retrieve($card)->shipping->status)->toBe('pending');

    helper("cards/{$card}/shipping/ship");
    $delivered = helper("cards/{$card}/shipping/deliver");

    expect($delivered->shipping->status)->toBe('delivered')
        ->and($this->fake->lastEvent('issuing_card.updated')->decoded()->data->previous_attributes->shipping->status)->toBe('shipped');
    helper("cards/{$card}/shipping/ship");
})->throws(InvalidRequestException::class, 'shipping status is unavailable');

it('holds and takes the money of a purchase', function () {
    $card = issued();
    $authorization = spend($card, 2500, ['merchant_data' => ['category' => 'bakeries', 'name' => 'Bread']]);

    expect($authorization->approved)->toBeTrue()
        ->and($authorization->status)->toBe('pending')
        ->and($authorization->merchant_data->category_code)->toBe('5462')
        ->and($authorization->request_history[0]->reason)->toBe('card_active');

    $captured = helper("authorizations/{$authorization->id}/capture");

    expect($captured->status)->toBe('closed')
        ->and($captured->transactions[0]->amount)->toBe(-2500)
        ->and(stripe()->issuing->transactions->all(['card' => $card])->data[0]->merchant_data->name)->toBe('Bread')
        ->and(stripe()->issuing->authorizations->all(['card' => $card])->data)->toHaveCount(1)
        ->and(issuingEvents($this->fake))->toBe(['issuing_authorization.created', 'issuing_transaction.created', 'issuing_authorization.updated']);
});

it('asks the application', function (Closure $answer, bool $approved, int $amount, string $status, string $reason) {
    $card = issued();

    $event = $this->fake->issuedCard($card)->requests(5000, ['is_amount_controllable' => true]);
    $asked = $event->decoded()->data->object;
    expect($event->type)->toBe('issuing_authorization.request')
        ->and($asked)->amount->toBe(0)->approved->toBeFalse()->status->toBe('pending')
        ->and($asked->pending_request->amount)->toBe(5000);

    $answer($this->fake->issuedCard($card), $asked->id);

    $created = $this->fake->lastEvent('issuing_authorization.created')->decoded()->data->object;
    expect($created)->id->toBe($asked->id)->approved->toBe($approved)->amount->toBe($amount)->status->toBe($status)->pending_request->toBeNull()
        ->and($created->request_history[0]->reason)->toBe($reason);
})->with([
    'yes' => [fn ($card) => $card->answers(true), true, 5000, 'pending', 'webhook_approved'],
    'less' => [fn ($card) => $card->answers(true, 2000), true, 2000, 'pending', 'webhook_approved'],
    'no' => [fn ($card) => $card->answers(false), false, 5000, 'closed', 'webhook_declined'],
    'nothing' => [fn ($card) => $card->timesOut(), false, 5000, 'closed', 'webhook_timeout'],
    'yes by the API' => [fn ($card, $id) => stripe()->issuing->authorizations->approve($id, ['amount' => 100]), true, 100, 'pending', 'webhook_approved'],
    'no by the API' => [fn ($card, $id) => stripe()->issuing->authorizations->decline($id), false, 5000, 'closed', 'webhook_declined'],
]);

it('says no by itself', function (Closure $prepare, int $amount, array $details, string $reason) {
    $card = $prepare();

    $event = $this->fake->issuedCard($card)->requests($amount, $details);

    expect($event->type)->toBe('issuing_authorization.created')
        ->and($event->decoded()->data->object)->approved->toBeFalse()->status->toBe('closed')->amount->toBe($amount)
        ->and($event->decoded()->data->object->request_history[0]->reason)->toBe($reason);
})->with([
    'inactive' => [fn () => issued(['status' => 'inactive']), 100, [], 'card_inactive'],
    'canceled' => [function () {
        stripe()->issuing->cards->update($card = issued(), ['status' => 'canceled', 'cancellation_reason' => 'lost']);

        return $card;
    }, 100, [], Version::isBefore('2024-06-20') ? 'card_inactive' : 'card_canceled'],
    'person inactive' => [fn () => issued(['cardholder' => employee(['status' => 'inactive'])]), 100, [], 'cardholder_inactive'],
    'more than the limit of a day' => [fn () => issued(), 50001, [], 'authorization_controls'],
    'category' => [fn () => issued(['spending_controls' => ['blocked_categories' => ['bakeries']]]), 100, ['merchant_data' => ['category' => 'bakeries']], 'authorization_controls'],
    'other category' => [fn () => issued(['spending_controls' => ['allowed_categories' => ['bakeries']]]), 100, [], 'authorization_controls'],
    'too much at once' => [fn () => issued(['spending_controls' => ['spending_limits' => [['amount' => 1000, 'interval' => 'per_authorization']]]]), 1001, [], 'authorization_controls'],
    'too much in a month' => [function () {
        spend($card = issued(['spending_controls' => ['spending_limits' => [['amount' => 1000, 'interval' => 'monthly']]]]), 600);

        return $card;
    }, 401, [], 'authorization_controls'],
    'too much for the person' => [function () {
        $person = employee(['spending_controls' => ['spending_limits' => [['amount' => 1000, 'interval' => 'all_time']]]]);
        helper('transactions/create_force_capture', ['card' => issued(['cardholder' => $person]), 'amount' => 900]);

        return issued(['cardholder' => $person]);
    }, 101, [], 'authorization_controls'],
    'wrong code' => [fn () => issued(), 100, ['verification_data' => ['cvc_check' => 'mismatch']], 'verification_failed'],
]);

it('has room again after a reversal', function () {
    $card = issued(['spending_controls' => ['spending_limits' => [['amount' => 1000, 'interval' => 'daily']]]]);
    $first = spend($card, 1000);
    expect(spend($card, 1)->approved)->toBeFalse();

    expect(helper("authorizations/{$first->id}/reverse", ['reverse_amount' => 400]))->status->toBe('pending')->amount->toBe(600)
        ->and(fn () => helper("authorizations/{$first->id}/reverse"))->toThrow(InvalidRequestException::class, 'already partially reversed')
        ->and(helper('authorizations/'.($second = spend($card, 400))->id.'/reverse'))->status->toBe('reversed')->amount->toBe(0)
        ->and($second->approved)->toBeTrue()
        ->and(spend($card, 401)->approved)->toBeFalse();
});

it('grows and expires an authorization', function () {
    $first = spend(issued(), 10000);

    $grown = helper("authorizations/{$first->id}/increment", ['increment_amount' => 2000]);
    $refused = helper("authorizations/{$first->id}/increment", ['increment_amount' => 90000]);

    expect($grown)->amount->toBe(12000)->and($grown->request_history)->toHaveCount(2)
        ->and($refused)->amount->toBe(12000)->approved->toBeTrue()->and($refused->request_history[2]->approved)->toBeFalse()
        ->and(helper("authorizations/{$first->id}/expire")->status)->toBe(Version::isBefore('2025-03-31.basil') ? 'reversed' : 'expired');
});

it('captures in parts and refunds', function () {
    $authorization = spend(issued(), 3000);
    helper("authorizations/{$authorization->id}/capture", ['capture_amount' => 1000, 'close_authorization' => 'false']);
    $last = helper("authorizations/{$authorization->id}/capture");
    $refund = helper("transactions/{$last->transactions[1]->id}/refund", ['refund_amount' => 500]);

    expect($last->transactions[1]->amount)->toBe(-2000)
        ->and($refund)->type->toBe('refund')->amount->toBe(500)->authorization->toBe($authorization->id);
    helper("transactions/{$last->transactions[1]->id}/refund", ['refund_amount' => 2001]);
})->throws(InvalidRequestException::class, 'can not exceed');

it('replaces a card', function () {
    $old = issued();
    $new = stripe()->issuing->cards->create(['currency' => 'usd', 'type' => 'virtual', 'replacement_for' => $old, 'replacement_reason' => 'expired']);

    expect($new->last4)->toBe(stripe()->issuing->cards->retrieve($old)->last4)
        ->and(stripe()->issuing->cards->retrieve($old))->status->toBe('active')->replaced_by->toBe($new->id);

    stripe()->issuing->cards->update($new->id, ['status' => 'active']);
    expect(stripe()->issuing->cards->retrieve($old)->status)->toBe('canceled');

    stripe()->issuing->cards->create(['currency' => 'usd', 'type' => 'virtual', 'replacement_for' => $new->id, 'replacement_reason' => 'stolen']);
})->throws(InvalidRequestException::class, 'must have a `cancellation_reason`');

it('disputes a purchase', function (Closure $end, string $status, array $events) {
    $purchase = helper('transactions/create_force_capture', ['card' => issued(), 'amount' => 700]);
    $dispute = stripe()->issuing->disputes->create(['transaction' => $purchase->id, 'evidence' => ['reason' => 'not_received']]);
    expect($dispute)->amount->toBe(700)->status->toBe('unsubmitted')->and($dispute->evidence->reason)->toBe('not_received');
    expect(fn () => stripe()->issuing->disputes->submit($dispute->id))->toThrow(InvalidRequestException::class, 'the following evidence fields: product_type, product_description, expected_at');
    stripe()->issuing->disputes->update($dispute->id, ['evidence' => ['reason' => 'not_received', 'not_received' => ['expected_at' => 1798761600, 'product_description' => 'A chair', 'product_type' => 'merchandise']]]);

    $end($this->fake->issuedDispute($dispute->id), $dispute->id);

    expect(stripe()->issuing->disputes->retrieve($dispute->id)->status)->toBe($status)
        ->and(stripe()->issuing->transactions->retrieve($purchase->id)->dispute)->toBe($dispute->id)
        ->and(array_slice(issuingEvents($this->fake), 1))->toBe(['issuing_transaction.updated', 'issuing_dispute.created', 'issuing_dispute.updated', ...$events]);
})->with([
    'won' => [function ($times, $id) {
        stripe()->issuing->disputes->submit($id);
        $times->isWon();
    }, 'won', ['issuing_dispute.submitted', 'issuing_dispute.funds_reinstated', 'issuing_dispute.closed']],
    'lost' => [function ($times, $id) {
        stripe()->issuing->disputes->submit($id);
        $times->isLost('refund_issued');
    }, 'lost', ['issuing_dispute.submitted', 'issuing_dispute.closed']],
    'expired' => [fn ($times) => $times->expires(), 'expired', ['issuing_dispute.closed']],
]);

it('adds a card to a wallet', function () {
    $card = issued();
    $token = $this->fake->issuedCard($card)->isAddedTo('google_pay')->decoded()->data->object;

    $suspended = stripe()->issuing->tokens->update($token->id, ['status' => 'suspended']);

    expect($suspended)->status->toBe('suspended')->wallet_provider->toBe('google_pay')
        ->and(stripe()->issuing->tokens->all(['card' => $card])->data)->toHaveCount(1)
        ->and($this->fake->lastEvent('issuing_token.updated')->decoded()->data->previous_attributes->status)->toBe('active');
})->skip(Version::isBefore('2024-04-10'));

it('designs a card', function () {
    $bundle = stripe()->request('get', '/v1/issuing/physical_bundles', [], [])->data[0];
    $logo = stripe()->files->create(['purpose' => 'issuing_logo', 'file' => fopen(__DIR__.'/../Fixtures/card-logo.png', 'r')])->id;
    $design = stripe()->request('post', '/v1/issuing/personalization_designs', ['physical_bundle' => $bundle->id, 'card_logo' => $logo, 'carrier_text' => ['header_title' => 'Hello'], 'name' => 'Ours', 'lookup_key' => 'ours', 'preferences' => ['is_default' => 'true']], []);
    expect($design->status)->toBe('review');

    helper("personalization_designs/{$design->id}/activate");
    $card = issued(['type' => 'physical', 'shipping' => ['name' => 'Jenny Rosen', 'address' => CARDHOLDER_ADDRESS]]);

    expect(stripe()->issuing->cards->retrieve($card)->personalization_design)->toBe($design->id)
        ->and(stripe()->request('get', '/v1/issuing/personalization_designs', ['lookup_keys' => ['ours'], 'preferences' => ['is_default' => 'true']], [])->data)->toHaveCount(1)
        ->and(stripe()->request('get', '/v1/issuing/personalization_designs', ['lookup_keys' => ['theirs']], [])->data)->toBe([])
        ->and($this->fake->lastEvent('issuing_personalization_design.activated')->type)->toBeString();
})->skip(Version::isBefore('2023-10-16'));

it('refuses what cannot happen', function (Closure $happens, string $message) {
    expect(fn () => $happens($this->fake, issued()))->toThrow(StripeFakeException::class, $message);
})->with([
    'an answer to nothing' => [fn ($fake, $card) => $fake->issuedCard($card)->answers(true), 'no request that waits'],
    'an unknown card' => [fn ($fake) => $fake->issuedCard('ic_nope'), 'no issued card ic_nope'],
    'an unknown detail' => [fn ($fake, $card) => $fake->issuedCard($card)->requests(1, ['shop' => 'x']), 'has no shop'],
    'an unknown category' => [fn ($fake, $card) => $fake->issuedCard($card)->requests(1, ['merchant_data' => ['category' => 'x']]), 'category'],
    'a reason of the card' => [fn ($fake, $card) => $fake->issuedCard($card)->isDeclined(1, 'card_inactive'), 'finds out by itself'],
    'an unknown wallet' => [fn ($fake, $card) => $fake->issuedCard($card)->isAddedTo('purse'), 'not a wallet'],
    'an unknown dispute' => [fn ($fake) => $fake->issuedDispute('idp_nope'), 'no dispute idp_nope'],
]);

it('is declined by the network', function () {
    expect($this->fake->issuedCard(issued())->isDeclined(100)->decoded()->data->object->request_history[0]->reason)->toBe('insufficient_funds');
});

it('lets a purchase expire that the seller did not finish', function () {
    $card = issued();
    $open = spend($card, 1000);
    $done = helper("authorizations/{$open->id}/capture", ['capture_amount' => 400, 'close_authorization' => 'false']);
    $other = spend($card, 500);

    $this->fake->timePasses('6 days');
    expect(stripe()->issuing->authorizations->retrieve($other->id)->status)->toBe('pending');

    $this->fake->timePasses('2 days');
    expect(stripe()->issuing->authorizations->retrieve($other->id)->status)->toBe(Version::isBefore('2025-03-31.basil') ? 'reversed' : 'expired')
        ->and(stripe()->issuing->authorizations->retrieve($done->id)->status)->toBe('closed')
        ->and($this->fake->lastEvent('issuing_authorization.updated')->decoded()->data->previous_attributes->status)->toBe('pending');
});

/** @param  array<string, mixed>  $extra */
function treasuryCard(int $money, array $extra = []): array
{
    $asked = ['requested' => true];
    $account = stripe()->treasury->financialAccounts->create(['supported_currencies' => ['usd'], 'features' => ['card_issuing' => $asked, 'financial_addresses' => ['aba' => $asked]]])->id;
    stripe()->request('post', '/v1/test_helpers/treasury/received_credits', ['amount' => $money, 'currency' => 'usd', 'financial_account' => $account, 'network' => 'ach'], []);

    return [issued($extra + ['financial_account' => $account]), $account];
}

/** @return list<int> */
function issuingBalance(): array
{
    return array_map(fn ($one) => $one->amount, stripe()->balance->retrieve()->issuing->available ?? []);
}

// https://docs.stripe.com/issuing/funding/balance
it('spends the Issuing balance once it has money', function () {
    $card = issued();
    expect(spend($card, 5000)->approved)->toBeTrue()
        ->and(issuingBalance())->toBe([]);

    $topUp = stripe()->request('post', '/v1/topups', ['destination_balance' => 'issuing', 'amount' => 10000, 'currency' => 'usd', 'description' => 'Cards', 'statement_descriptor' => 'Cards'], []);
    $this->fake->topUp($topUp->id)->succeeds();
    expect(issuingBalance())->toBe([10000])
        ->and(stripe()->balance->retrieve()->available[0]->amount)->toBe(0);

    $held = spend($card, 6000);
    expect(issuingBalance())->toBe([4000])
        ->and($held->balance_transactions[0]->type)->toBe('issuing_authorization_hold')
        ->and($held->balance_transactions[0]->amount)->toBe(-6000)
        ->and(spend($card, 4001)->request_history[0]->reason)->toBe('insufficient_funds');

    $captured = helper("authorizations/{$held->id}/capture", ['capture_amount' => 5000]);
    expect(issuingBalance())->toBe([5000])
        ->and(array_map(fn ($one) => $one->type, $captured->balance_transactions))->toBe(['issuing_authorization_hold', 'issuing_authorization_release'])
        ->and(stripe()->balanceTransactions->retrieve($captured->transactions[0]->balance_transaction)->toArray())->toMatchArray(['type' => 'issuing_transaction', 'amount' => -5000]);

    helper("transactions/{$captured->transactions[0]->id}/refund");
    expect(issuingBalance())->toBe([10000]);

    stripe()->request('post', '/v1/payouts', ['source_balance' => 'issuing', 'amount' => 4000, 'currency' => 'usd'], []);
    expect(issuingBalance())->toBe([6000]);
});

it('takes bank transfers to the Issuing balance', function () {
    $bank = stripe()->request('post', '/v1/issuing/funding_instructions', ['funding_type' => 'bank_transfer', 'bank_transfer' => ['type' => 'gb_bank_transfer'], 'currency' => 'gbp'], []);
    expect($bank->object)->toBe('funding_instructions')
        ->and($bank->bank_transfer->financial_addresses[0]->type)->toBe('sort_code');
    helper('fund_balance', ['amount' => 700, 'currency' => 'eur']);
    expect(issuingBalance())->toBe([700])
        ->and(fn () => helper('fund_balance', ['amount' => 700, 'currency' => 'usd']))->toThrow(InvalidRequestException::class, 'eur and gbp')
        ->and(fn () => stripe()->request('post', '/v1/topups', ['destination_balance' => 'payments', 'amount' => 1, 'currency' => 'usd'], []))->toThrow(InvalidRequestException::class, 'issuing');
});

// https://docs.stripe.com/treasury/connect/legacy/v1/account-management/issuing-cards
it('spends the money of a financial account', function () {
    [$card, $account] = treasuryCard(10000);
    $money = fn () => stripe()->treasury->financialAccounts->retrieve($account)->balance;
    $held = spend($card, 6000);
    expect($money()->cash->usd)->toBe(4000)
        ->and($money()->outbound_pending->usd)->toBe(6000)
        ->and(spend($card, 4001)->request_history[0]->reason)->toBe('insufficient_funds')
        ->and(stripe()->treasury->transactions->retrieve($held->treasury->transaction)->flow_type)->toBe('issuing_authorization');

    $purchase = helper("authorizations/{$held->id}/capture", ['capture_amount' => 5000])->transactions[0];
    $debit = stripe()->treasury->receivedDebits->retrieve($purchase->treasury->received_debit);
    expect($money()->cash->usd)->toBe(5000)
        ->and($money()->outbound_pending->usd)->toBe(0)
        ->and($purchase->balance_transaction)->toBeNull()
        ->and([$debit->amount, $debit->network, $debit->initiating_payment_method_details->issuing_card])->toBe([5000, 'card', $card])
        ->and([$debit->linked_flows->issuing_authorization, $debit->linked_flows->issuing_transaction])->toBe([$held->id, $purchase->id])
        ->and(stripe()->treasury->transactions->retrieve($held->treasury->transaction)->status)->toBe('void');

    $refund = helper("transactions/{$purchase->id}/refund", ['refund_amount' => 1000]);
    expect(stripe()->treasury->receivedCredits->retrieve($refund->treasury->received_credit)->amount)->toBe(1000)
        ->and($money()->cash->usd)->toBe(6000);

    $dispute = stripe()->issuing->disputes->create(['treasury' => ['received_debit' => $debit->id], 'evidence' => ['reason' => 'fraudulent', 'fraudulent' => ['explanation' => 'Stolen']]]);
    expect($dispute->transaction)->toBe($purchase->id);
    stripe()->issuing->disputes->submit($dispute->id);
    $this->fake->issuedDispute($dispute->id)->isWon();
    $reversal = stripe()->treasury->debitReversals->retrieve(stripe()->issuing->disputes->retrieve($dispute->id)->treasury->debit_reversal);
    expect([$reversal->status, $reversal->amount, $reversal->linked_flows->issuing_dispute])->toBe(['succeeded', 4000, $dispute->id])
        ->and($money()->cash->usd)->toBe(10000);

    stripe()->treasury->financialAccounts->update($account, ['platform_restrictions' => ['outbound_flows' => 'restricted']]);
    expect(spend($card, 100)->approved)->toBeFalse();
});

// https://docs.stripe.com/issuing/controls/real-time-authorizations
it('asks the application about every purchase', function (mixed $answer, bool $isApproved, string $reason) {
    $asked = [];
    $this->fake->asksAboutPurchases(function ($event) use ($answer, &$asked) {
        $asked[] = $event->decoded()->data->object->pending_request->amount;

        return $answer;
    });
    $purchase = spend(issued(), 1200);

    expect($asked)->toBe([1200])
        ->and($purchase->approved)->toBe($isApproved)
        ->and($purchase->request_history[0]->reason)->toBe($reason)
        ->and(issuingEvents($this->fake))->toBe(['issuing_authorization.request', 'issuing_authorization.created']);
    if ($isApproved) {
        helper("authorizations/{$purchase->id}/increment", ['increment_amount' => 300]);
        expect($asked)->toBe([1200, 300]);
    }
})->with([
    [['approved' => true, 'metadata' => ['trip' => '6735']], true, 'webhook_approved'],
    [['approved' => false], false, 'webhook_declined'],
    [true, true, 'webhook_approved'],
    [null, false, 'webhook_timeout'],
    [['ok' => true], false, 'webhook_error'],
]);

it('lets the application answer with a request', function () {
    $this->fake->asksAboutPurchases(function ($event) {
        stripe()->issuing->authorizations->approve($event->decoded()->data->object->id);
    });

    expect(spend(issued(), 1200)->approved)->toBeTrue();
});

// https://docs.stripe.com/issuing/controls/fraud-challenges
it('asks the cardholder about a risky purchase', function (?string $phone, string $status) {
    $this->fake->challengesFraud();
    $risk = ['risk_assessment' => ['fraud_risk' => ['level' => 'highest', 'score' => 95]]];
    $card = issued(['cardholder' => employee($phone === null ? [] : ['phone_number' => $phone])]);
    $purchase = spend($card, 2300, $risk);
    expect($purchase->request_history[0]->reason)->toBe('suspected_fraud')
        ->and($purchase->fraud_challenges[0]->status)->toBe($status);
    if ($status !== 'pending') {
        return;
    }
    expect(helper("authorizations/{$purchase->id}/fraud_challenges/respond", ['confirmed' => 'true'])->fraud_challenges[0]->status)->toBe('verified');
    $again = spend($card, 2300, $risk);
    expect($again->approved)->toBeTrue()
        ->and($again->verified_by_fraud_challenge)->toBeTrue()
        ->and(spend($card, 2300, $risk + ['merchant_data' => ['name' => 'Elsewhere', 'network_id' => '9']])->approved)->toBeFalse();
})->with([['+18008675309', 'pending'], ['+33123456789', 'undeliverable'], [null, 'undeliverable']])
    ->skip(Version::isBefore('2025-11-17'), 'This API version has no fraud risk for a test purchase.');

// https://docs.stripe.com/issuing/controls/lifecycle-controls
it('cancels a card after its payments', function (Closure $spends) {
    $card = issued(['lifecycle_controls' => ['cancel_after' => ['payment_count' => 1]]]);
    $spends($card);

    expect(stripe()->issuing->cards->retrieve($card)->status)->toBe('canceled');
})->with([
    'a purchase' => [fn (string $card) => spend($card, 1000)],
    'a look at the card first' => [function (string $card) {
        expect(spend($card, 100)->approved)->toBeTrue()
            ->and(spend($card, 100)->approved)->toBeFalse()
            ->and(spend($card, 1500)->approved)->toBeTrue();
    }],
    'a small purchase' => [fn (string $card) => helper('authorizations/'.spend($card, 100)->id.'/capture')],
    'without asking' => [fn (string $card) => helper('transactions/create_force_capture', ['card' => $card, 'amount' => 500])],
])->skip(Version::isBefore('2026-03-25.dahlia'), 'Cards that end by themselves came later.');

it('declines the cards of someone whom Stripe does not know well enough', function () {
    $holder = employee();
    $card = issued(['cardholder' => $holder]);
    $times = $this->fake->issuedCardholder($holder);
    expect($times->needs('individual.first_name', 'individual.last_name')->type)->toBe('issuing_cardholder.updated')
        ->and(spend($card, 100)->request_history[0]->reason)->toBe('cardholder_verification_required');

    stripe()->issuing->cardholders->update($holder, ['individual' => ['first_name' => 'Jenny', 'last_name' => 'Rosen']]);
    expect(stripe()->issuing->cardholders->retrieve($holder)->requirements->disabled_reason)->toBeNull()
        ->and(spend($card, 100)->approved)->toBeTrue();

    $times->isUnderReview();
    expect(spend($card, 100)->approved)->toBeFalse();
    $times->isCleared();
    expect(spend($card, 100)->approved)->toBeTrue()
        ->and(fn () => $times->needs('individual.shoe_size'))->toThrow(StripeFakeException::class, 'never asks for');
});

it('buys in another currency at the rate that the test gives', function () {
    $card = issued();
    $purchase = $this->fake->issuedCard($card)->requests(400, ['merchant_amount' => 360, 'merchant_currency' => 'gbp'])->decoded()->data->object->pending_request;
    expect([$purchase->amount, $purchase->merchant_amount, $purchase->merchant_currency])->toBe([400, 360, 'gbp']);

    $half = helper("authorizations/{$this->fake->issuedCard($card)->answers(true)->decoded()->data->object->id}/capture", ['capture_amount' => 200])->transactions[0];
    expect([$half->amount, $half->merchant_amount])->toBe([-200, -180])
        ->and(fn () => spend($card, 400, ['merchant_currency' => 'gbp']))->toThrow(UnsupportedRequest::class, 'only the card network knows the rate');
    StripeFake::finish();
})->skip(Version::isBefore('2024-11-20'), 'This API version has no merchant_amount for a test purchase.');

it('uses an exchange rate of the test for a purchase in another currency', function () {
    $this->fake->hasExchangeRate('eur', 'usd', '1.2500');
    $card = issued();
    $purchase = spend($card, 1000, ['merchant_currency' => 'eur']);
    expect([$purchase->amount, $purchase->merchant_amount, $purchase->merchant_currency])->toBe([1000, 800, 'eur']);

    $purchase = stripe()->request('post', '/v1/test_helpers/issuing/authorizations', ['card' => $card, 'merchant_amount' => 800, 'merchant_currency' => 'eur'], []);
    expect($purchase->amount)->toBe(1000);

    $this->fake->hasExchangeRate('usd', 'jpy', '150');
    $taken = helper('transactions/create_force_capture', ['card' => $card, 'amount' => 1500, 'currency' => 'jpy']);
    expect([$taken->amount, $taken->currency, $taken->merchant_amount, $taken->merchant_currency])->toBe([-1000, 'usd', -1500, 'jpy'])
        ->and(spend($card, 1500, ['currency' => 'jpy'])->request_history[0]->reason)->toBe('not_allowed');
})->skip(Version::isBefore('2024-11-20'), 'This API version has no merchant_amount for a test purchase.');

// https://docs.stripe.com/issuing/cards/pin-management#online-and-offline-pins
it('blocks a card after three wrong PINs in a row', function () {
    $card = issued();
    $person = $this->fake->issuedCard($card);
    $person->entersPin(1000, isRight: false);
    $wrong = $person->entersPin(1000, isRight: false)->decoded()->data->object;
    expect([$wrong->approved, $wrong->request_history[0]->reason])->toBe([false, 'verification_failed'])
        ->and($person->entersPin(1000)->decoded()->data->object->approved)->toBeTrue();

    foreach ([1, 2, 3] as $time) {
        expect(stripe()->issuing->cards->retrieve($card)->status)->toBe('active');
        $person->entersPin(1000, isRight: false);
    }
    expect(stripe()->issuing->cards->retrieve($card)->status)->toBe('inactive')
        ->and($person->entersPin(1000)->decoded()->data->object->request_history[0]->reason)->toBe('pin_blocked')
        ->and(spend($card, 1000)->request_history[0]->reason)->toBe('card_inactive');

    stripe()->issuing->cards->update($card, ['status' => 'active']);
    expect($person->entersPin(1000)->decoded()->data->object->approved)->toBeTrue();
});

it('hears of a wrong PIN that a terminal checks only the third time', function () {
    $card = issued();
    $person = $this->fake->issuedCard($card);
    expect($person->entersPin(1000, isRight: false, isOffline: true))->toBeNull()
        ->and($person->entersPin(1000, isRight: false, isOffline: true))->toBeNull()
        ->and($person->entersPin(1000, isRight: false, isOffline: true)->decoded()->data->object->request_history[0]->reason)->toBe('verification_failed')
        ->and($person->entersPin(1000, isOffline: true))->toBeNull()
        ->and(stripe()->issuing->cards->retrieve($card)->status)->toBe('active')
        ->and(spend($card, 1000)->approved)->toBeTrue();

    stripe()->issuing->cards->update($card, ['pin' => ['encrypted_number' => 'eyJhbGciOiJSU0']]);
    expect($person->entersPin(1000, isOffline: true)->decoded()->data->object->approved)->toBeTrue();
});

// https://docs.stripe.com/issuing/cards/virtual/issue-cards#accept-authorized-user-terms
it('checks whether a cardholder is complete', function () {
    $this->fake->checksCardholders();
    $holder = employee(['individual' => ['first_name' => 'Jenny', 'last_name' => 'Rosen']]);
    expect(stripe()->issuing->cardholders->retrieve($holder)->requirements->disabled_reason)->toBe('under_review');
    $this->fake->timePasses('10 seconds');
    expect(stripe()->issuing->cardholders->retrieve($holder)->requirements->toArray())->toBe([
        'disabled_reason' => 'requirements.past_due', 'past_due' => ['individual.card_issuing.user_terms_acceptance.ip', 'individual.card_issuing.user_terms_acceptance.date'],
    ])->and(fn () => issued(['cardholder' => $holder]))->toThrow(InvalidRequestException::class, 'Stripe still needs');

    $card = issued(['cardholder' => $holder, 'status' => 'inactive']);
    expect(fn () => stripe()->issuing->cards->update($card, ['status' => 'active']))->toThrow(InvalidRequestException::class);
    stripe()->issuing->cardholders->update($holder, ['individual' => ['card_issuing' => ['user_terms_acceptance' => ['date' => 1470266163, 'ip' => '91.121.146.224']]]]);
    expect(stripe()->issuing->cards->update($card, ['status' => 'active'])->status)->toBe('active')
        ->and(stripe()->issuing->cardholders->create(['name' => 'Acme', 'type' => 'company', 'billing' => ['address' => CARDHOLDER_ADDRESS]])->requirements->past_due)->toBe([]);
});

// https://docs.stripe.com/issuing/purchases/disputes#testing-disputes
it('decides a dispute by its explanation', function (string $explanation, string $status, int $money) {
    [$card, $account] = treasuryCard(10000);
    $purchase = helper('transactions/create_force_capture', ['card' => $card, 'amount' => 700]);
    $dispute = stripe()->issuing->disputes->create(['transaction' => $purchase->id, 'evidence' => ['reason' => 'fraudulent', 'fraudulent' => ['explanation' => $explanation]]]);

    expect(stripe()->issuing->disputes->submit($dispute->id)->status)->toBe('submitted')
        ->and(stripe()->issuing->disputes->retrieve($dispute->id)->status)->toBe($status)
        ->and(stripe()->treasury->financialAccounts->retrieve($account)->balance->cash->usd)->toBe($money);
})->with([['winning_evidence', 'won', 10000], ['losing_evidence', 'lost', 9300]]);

it('needs a financial account for a card once there is one', function () {
    treasuryCard(100);
    issued();
})->throws(InvalidRequestException::class, 'The financial account id must be specified.');

it('makes a design for the cards that name none', function () {
    $made = fn () => stripe()->issuing->cards->retrieve(issued(['type' => 'physical', 'shipping' => ['name' => 'Jenny Rosen', 'service' => 'express', 'address' => CARDHOLDER_ADDRESS]]));
    $first = $made();

    expect($first->shipping->carrier)->toBe('fedex')
        ->and($first->personalization_design)->toStartWith('ipcd_')->toBe($made()->personalization_design);
})->skip(Version::isBefore('2023-10-16'));

it('answers a larger amount later through the API', function (string $answer, int $amount) {
    $id = spend(issued(), 1000)->id;
    $this->fake->asksAboutPurchases(true);
    helper("authorizations/{$id}/increment", ['increment_amount' => 300]);
    $after = stripe()->issuing->authorizations->{$answer}($id);

    expect([$after->status, $after->approved, $after->amount])->toBe(['pending', true, $amount])
        ->and(array_count_values(issuingEvents($this->fake))['issuing_authorization.created'])->toBe(1);
})->with([['approve', 1300], ['decline', 1000]]);
