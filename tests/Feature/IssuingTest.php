<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeObject;

/*
 * Cards that an application issues: https://docs.stripe.com/issuing
 * All of it follows the documentation, because Stripe test mode only has it for accounts with Issuing.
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
})->throws(InvalidRequestException::class, 'cannot become shipped');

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
    }, 100, [], 'card_canceled'],
    'person inactive' => [fn () => issued(['cardholder' => employee(['status' => 'inactive'])]), 100, [], 'cardholder_inactive'],
    'more than the limit of a day' => [fn () => issued(), 50001, [], 'spending_controls'],
    'category' => [fn () => issued(['spending_controls' => ['blocked_categories' => ['bakeries']]]), 100, ['merchant_data' => ['category' => 'bakeries']], 'spending_controls'],
    'other category' => [fn () => issued(['spending_controls' => ['allowed_categories' => ['bakeries']]]), 100, [], 'spending_controls'],
    'too much at once' => [fn () => issued(['spending_controls' => ['spending_limits' => [['amount' => 1000, 'interval' => 'per_authorization']]]]), 1001, [], 'spending_controls'],
    'too much in a month' => [function () {
        spend($card = issued(['spending_controls' => ['spending_limits' => [['amount' => 1000, 'interval' => 'monthly']]]]), 600);

        return $card;
    }, 401, [], 'spending_controls'],
    'too much for the person' => [function () {
        $person = employee(['spending_controls' => ['spending_limits' => [['amount' => 1000, 'interval' => 'all_time']]]]);
        helper('transactions/create_force_capture', ['card' => issued(['cardholder' => $person]), 'amount' => 900]);

        return issued(['cardholder' => $person]);
    }, 101, [], 'spending_controls'],
    'wrong code' => [fn () => issued(), 100, ['verification_data' => ['cvc_check' => 'mismatch']], 'verification_failed'],
]);

it('has room again after a reversal', function () {
    $card = issued(['spending_controls' => ['spending_limits' => [['amount' => 1000, 'interval' => 'daily']]]]);
    $first = spend($card, 1000);
    expect(spend($card, 1)->approved)->toBeFalse();

    expect(helper("authorizations/{$first->id}/reverse", ['reverse_amount' => 400]))->status->toBe('pending')->amount->toBe(600)
        ->and(helper("authorizations/{$first->id}/reverse"))->status->toBe('reversed')->amount->toBe(0)
        ->and(spend($card, 1000)->approved)->toBeTrue();
});

it('grows and expires an authorization', function () {
    $first = spend(issued(), 10000);

    $grown = helper("authorizations/{$first->id}/increment", ['increment_amount' => 2000]);
    $refused = helper("authorizations/{$first->id}/increment", ['increment_amount' => 90000]);

    expect($grown)->amount->toBe(12000)->and($grown->request_history)->toHaveCount(2)
        ->and($refused)->amount->toBe(12000)->approved->toBeTrue()->and($refused->request_history[0]->approved)->toBeFalse()
        ->and(helper("authorizations/{$first->id}/expire")->status)->toBe(Version::isBefore('2025-03-31.basil') ? 'reversed' : 'expired');
});

it('captures in parts and refunds', function () {
    $authorization = spend(issued(), 3000);
    helper("authorizations/{$authorization->id}/capture", ['capture_amount' => 1000, 'close_authorization' => 'false']);
    $last = helper("authorizations/{$authorization->id}/capture");
    $refund = helper("transactions/{$last->transactions[1]->id}/refund", ['refund_amount' => 500]);

    expect($last->transactions[1]->amount)->toBe(-2000)
        ->and($refund)->type->toBe('refund')->amount->toBe(500)->authorization->toBe($authorization->id);
    helper("transactions/{$last->transactions[1]->id}/refund", ['refund_amount' => 1501]);
})->throws(InvalidRequestException::class, 'Only 1500');

it('replaces a card', function () {
    $old = issued();
    $new = stripe()->issuing->cards->create(['currency' => 'usd', 'type' => 'virtual', 'replacement_for' => $old, 'replacement_reason' => 'expired']);

    expect($new->last4)->toBe(stripe()->issuing->cards->retrieve($old)->last4)
        ->and(stripe()->issuing->cards->retrieve($old))->status->toBe('active')->replaced_by->toBe($new->id);

    stripe()->issuing->cards->update($new->id, ['status' => 'active']);
    expect(stripe()->issuing->cards->retrieve($old)->status)->toBe('canceled');

    stripe()->issuing->cards->create(['currency' => 'usd', 'type' => 'virtual', 'replacement_for' => $new->id, 'replacement_reason' => 'stolen']);
})->throws(InvalidRequestException::class, 'Cancel a card');

it('disputes a purchase', function (Closure $end, string $status, array $events) {
    $purchase = helper('transactions/create_force_capture', ['card' => issued(), 'amount' => 700]);
    $dispute = stripe()->issuing->disputes->create(['transaction' => $purchase->id]);
    expect($dispute)->amount->toBe(700)->status->toBe('unsubmitted')->and($dispute->evidence->reason)->toBe('fraudulent');
    expect(fn () => stripe()->issuing->disputes->submit($dispute->id))->toThrow(InvalidRequestException::class, 'no explanation');
    stripe()->issuing->disputes->update($dispute->id, ['evidence' => ['fraudulent' => ['explanation' => 'Not mine.']]]);

    $end($this->fake->issuedDispute($dispute->id), $dispute->id);

    expect(stripe()->issuing->disputes->retrieve($dispute->id)->status)->toBe($status)
        ->and(stripe()->issuing->transactions->retrieve($purchase->id)->dispute)->toBe($dispute->id)
        ->and(array_slice(issuingEvents($this->fake), 1))->toBe(['issuing_dispute.created', 'issuing_dispute.updated', ...$events]);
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
    $design = stripe()->request('post', '/v1/issuing/personalization_designs', ['physical_bundle' => $bundle->id, 'name' => 'Ours', 'lookup_key' => 'ours', 'preferences' => ['is_default' => 'true']], []);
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
