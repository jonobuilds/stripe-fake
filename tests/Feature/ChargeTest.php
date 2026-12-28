<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\BalanceTransaction;
use Stripe\Exception\InvalidRequestException;
use Stripe\Refund;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

function chargeOf(string $payment): string
{
    return stripe()->paymentIntents->retrieve($payment)->latest_charge;
}

// https://docs.stripe.com/api/charges/retrieve
it('finds the charge of a payment', function () {
    $charge = stripe()->charges->retrieve(chargeOf($payment = paid()));

    expect([$charge->object, $charge->amount, $charge->amount_captured, $charge->captured, $charge->paid, $charge->status, $charge->payment_intent])
        ->toBe(['charge', 10000, 10000, true, true, 'succeeded', $payment]);
});

// https://docs.stripe.com/api/charges/update
it('changes a charge without changing its payment', function () {
    $charge = chargeOf($payment = stripe()->paymentIntents->create(confirmed(extra: ['description' => 'Mug', 'metadata' => ['a' => 'b']]))->id);
    $sent = listenTo(fn () => stripe()->charges->update($charge, [
        'description' => 'Two mugs', 'receipt_email' => 'sam@shop.test', 'metadata' => ['c' => 'd'],
        'fraud_details' => ['user_report' => 'safe'], 'shipping' => ['name' => 'Sam', 'address' => ['line1' => '1 High Street']],
    ]));
    $changed = stripe()->charges->retrieve($charge);

    expect([$changed->description, $changed->receipt_email, $changed->metadata->toArray(), $changed->fraud_details->toArray(), $changed->shipping->address->line1, $changed->shipping->carrier])
        ->toBe(['Two mugs', 'sam@shop.test', ['a' => 'b', 'c' => 'd'], ['user_report' => 'safe'], '1 High Street', null])
        ->and(stripe()->paymentIntents->retrieve($payment)->description)->toBe('Mug')
        ->and($sent)->toBe(['charge.updated'])
        ->and(listenTo(fn () => stripe()->charges->update($charge, ['description' => 'Two mugs'])))->toBe([]);
});

it('refuses what Stripe refuses about a charge', function (Closure $call, int $status, ?string $code, ?string $param) {
    $error = thrownBy(fn () => $call(chargeOf(paid())));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and([$error->getHttpStatus(), $error->getStripeCode(), $error->getStripeParam()])->toBe([$status, $code, $param]);
})->with([
    'unknown' => [fn () => stripe()->charges->retrieve('ch_nope'), 404, 'resource_missing', 'id'],
    'captured already' => [fn (string $id) => stripe()->charges->capture($id), 400, 'charge_already_captured', null],
    'captured without its payment' => [fn () => stripe()->charges->capture(chargeOf(authorised())), 400, null, null],
    'grouped without its payment' => [fn (string $id) => stripe()->charges->update($id, ['transfer_group' => 'g']), 400, null, null],
    'unknown parameter' => [fn (string $id) => stripe()->charges->update($id, ['amount' => 1]), 400, 'parameter_unknown', 'amount'],
]);

it('keeps every attempt of a payment', function () {
    $payment = stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp'])->id;
    thrownBy(fn () => stripe()->paymentIntents->confirm($payment, ['payment_method' => 'pm_card_visa_chargeDeclined', 'return_url' => 'https://shop.test']));
    stripe()->paymentIntents->confirm($payment, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test']);
    [$last, $first] = stripe()->charges->all(['payment_intent' => $payment])->data;

    expect([$last->status, $last->captured, $last->amount_captured])->toBe(['succeeded', true, 100])
        ->and([$first->status, $first->captured, $first->amount_captured, $first->failure_code])->toBe(['failed', false, 0, 'card_declined'])
        ->and(stripe()->charges->retrieve($first->id)->id)->toBe($first->id);
});

// https://docs.stripe.com/api/balance_transactions
it('shows the money of a payment and its refund', function () {
    $charge = stripe()->charges->retrieve(chargeOf(stripe()->paymentIntents->create(confirmed(extra: ['capture_method' => 'automatic']))->id), ['expand' => ['balance_transaction']]);
    $refund = stripe()->refunds->create(['charge' => $charge->id, 'amount' => 4000]);
    $back = stripe()->balanceTransactions->retrieve($refund->balance_transaction, ['expand' => ['source']]);

    expect($charge->balance_transaction)->toBeInstanceOf(BalanceTransaction::class)
        ->and([$charge->balance_transaction->amount, $charge->balance_transaction->fee, $charge->balance_transaction->net, $charge->balance_transaction->type, $charge->balance_transaction->source])
        ->toBe([10000, 0, 10000, 'charge', $charge->id])
        ->and([$back->amount, $back->type, $back->description])->toBe([-4000, 'refund', 'REFUND FOR CHARGE'])
        ->and($back->source)->toBeInstanceOf(Refund::class)
        ->and(stripe()->balance->retrieve()->pending[0]->toArray())->toBe(['amount' => 6000, 'currency' => 'gbp', 'source_types' => ['card' => 6000]])
        ->and(array_column(stripe()->balanceTransactions->all()->toArray()['data'], 'amount'))->toBe([-4000, 10000]);
});

it('takes no money into the balance before it is captured', function () {
    $payment = authorised();
    expect(stripe()->balance->retrieve()->pending[0]->amount)->toBe(0)
        ->and(stripe()->charges->retrieve(chargeOf($payment))->balance_transaction)->toBeNull();

    stripe()->paymentIntents->capture($payment, ['amount_to_capture' => 400]);
    expect(stripe()->balance->retrieve()->pending[0]->amount)->toBe(400);
});

it('gives the money back to the balance when a refund fails', function () {
    stripe()->refunds->create(['payment_intent' => paid()]);
    expect(stripe()->balance->retrieve()->pending[0]->amount)->toBe(0);

    $this->fake->lastRefund()->fails();
    expect(stripe()->balance->retrieve()->pending[0]->amount)->toBe(10000);
});

it('keeps the money of accounts apart', function () {
    stripe()->paymentIntents->create(confirmed(), ['stripe_account' => 'acct_1']);

    expect(stripe()->balance->retrieve()->pending[0]->amount)->toBe(0)
        ->and(stripe()->balance->retrieve([], ['stripe_account' => 'acct_1'])->pending[0]->amount)->toBe(10000)
        ->and(stripe()->charges->all()->data)->toBe([])
        ->and(stripe()->charges->all([], ['stripe_account' => 'acct_1'])->data)->toHaveCount(1);
});

// https://docs.stripe.com/api/setup_attempts
it('lists the attempts of a setup', function () {
    $setup = stripe()->setupIntents->create(['usage' => 'off_session'])->id;
    thrownBy(fn () => stripe()->setupIntents->confirm($setup, ['payment_method' => 'pm_card_visa_chargeDeclined', 'return_url' => 'https://shop.test']));
    stripe()->setupIntents->confirm($setup, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test']);
    [$last, $first] = stripe()->setupAttempts->all(['setup_intent' => $setup])->data;

    expect([$last->status, $last->setup_error, $last->payment_method_details->card->last4])->toBe(['succeeded', null, '4242'])
        ->and([$first->status, $first->setup_error->code, $first->payment_method_details->card->last4])->toBe(['failed', 'card_declined', null])
        ->and(stripe()->setupIntents->retrieve($setup, ['expand' => ['latest_attempt']])->latest_attempt->id)->toBe($last->id)
        ->and(thrownBy(fn () => stripe()->setupAttempts->all([]))->getStripeCode())->toBe('parameter_missing');
});

it('stops the test when nothing is known about a charge', function () {
    $this->fake->nextConfirmation()->staysProcessing();
    $charge = chargeOf(paid());

    expect(thrownBy(fn () => stripe()->charges->retrieve($charge)))->toBeInstanceOf(UnsupportedRequest::class);
    StripeFake::finish();
});
