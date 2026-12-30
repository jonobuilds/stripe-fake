<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Payout;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

function payOut(int $amount = 4000, array $extra = [], array $options = []): Payout
{
    return stripe()->payouts->create(['amount' => $amount, 'currency' => 'gbp', ...$extra], $options);
}

// https://docs.stripe.com/api/payouts/create Checked in Stripe test mode on 2026-12-28.
it('pays money out that is available', function () {
    paid('pm_card_bypassPending');
    $payout = payOut(extra: ['description' => 'March', 'metadata' => ['a' => 'b']]);
    $entry = stripe()->balanceTransactions->retrieve($payout->balance_transaction);

    expect($payout->status)->toBe('pending')
        ->and($payout->method)->toBe('standard')
        ->and($payout->arrival_date % 86400)->toBe(0)
        ->and($payout->automatic)->toBeFalse()
        ->and($entry->type)->toBe('payout')
        ->and($entry->amount)->toBe(-4000)
        ->and($entry->description)->toBe('March')
        ->and(stripe()->balance->retrieve()->available[0]->amount)->toBe(6000);

    $this->fake->payout($payout->id)->arrives();

    expect(stripe()->payouts->retrieve($payout->id)->status)->toBe('paid')
        ->and(contentOf('payout.paid')->id)->toBe($payout->id)
        ->and(thrownBy(fn () => stripe()->payouts->cancel($payout->id))->getHttpStatus())->toBe(400);
});

// Checked in Stripe test mode on 2026-12-28.
it('cannot pay out what is not available', function () {
    paid();
    $error = thrownBy(payOut(...));

    expect($error->getStripeCode())->toBe('balance_insufficient')
        ->and($error->getStripeParam())->toBeNull();

    $this->fake->fundsBecomeAvailable();

    expect(payOut()->status)->toBe('pending');
});

// https://docs.stripe.com/api/payouts/failures
it('brings the money back when a payout fails', function () {
    paid('pm_card_bypassPending');
    $id = payOut()->id;
    $this->fake->payout($id)->arrives();
    $this->fake->payout($id)->fails('account_closed');
    $payout = stripe()->payouts->retrieve($id);

    expect($payout->status)->toBe('failed')
        ->and($payout->failure_code)->toBe('account_closed')
        ->and(stripe()->balanceTransactions->retrieve($payout->failure_balance_transaction)->amount)->toBe(4000)
        ->and(stripe()->balance->retrieve()->available[0]->amount)->toBe(10000)
        ->and(contentOf('payout.failed')->failure_code)->toBe('account_closed')
        ->and(thrownBy(fn () => $this->fake->payout($id)->arrives()))->toBeInstanceOf(StripeFakeException::class)
        ->and(thrownBy(fn () => $this->fake->payout(payOut()->id)->fails('bored')))->toBeInstanceOf(StripeFakeException::class);
});

it('can be canceled while it waits, and reversed once it is paid', function () {
    $account = ['stripe_account' => $this->fake->connectAccount()->id];
    stripe()->paymentIntents->create(confirmed('pm_card_bypassPending', ['currency' => 'usd']), $account);
    $first = payOut(extra: ['currency' => 'usd'], options: $account);

    expect(stripe()->payouts->cancel($first->id, [], $account)->status)->toBe('canceled')
        ->and(stripe()->balance->retrieve([], $account)->available[0]->amount)->toBe(10000);

    $second = payOut(extra: ['currency' => 'usd'], options: $account);
    $this->fake->payout($second->id)->arrives();
    expect(stripe()->payouts->all([], $account)->data)->toHaveCount(2);
    $reversal = stripe()->payouts->reverse($second->id, ['metadata' => ['why' => 'mistake']], $account);

    expect($reversal->original_payout)->toBe($second->id)
        ->and($reversal->amount)->toBe(-4000)
        ->and(stripe()->payouts->retrieve($second->id, [], $account)->reversed_by)->toBe($reversal->id)
        ->and($this->fake->lastEvent('payout.canceled')->account)->toBe($account['stripe_account']);
});

it('can be changed and listed', function () {
    paid('pm_card_bypassPending');
    $first = payOut();
    $second = payOut(1000);
    $this->fake->payout($first->id)->arrives();

    expect(stripe()->payouts->update($first->id, ['metadata' => ['a' => 'b']])->metadata->toArray())->toBe(['a' => 'b'])
        ->and(array_column(stripe()->payouts->all()->toArray()['data'], 'id'))->toBe([$second->id, $first->id])
        ->and(stripe()->payouts->all(['status' => 'paid'])->data)->toHaveCount(1)
        ->and(stripe()->payouts->all(['destination' => $first->destination])->data)->toHaveCount(2);
});

// Checked in Stripe test mode on 2026-12-28.
it('gives the errors that Stripe gives', function (Closure $call, int $status, ?string $code, ?string $param) {
    $error = thrownBy($call);

    expect($error->getHttpStatus())->toBe($status)
        ->and($error->getStripeCode())->toBe($code)
        ->and($error->getStripeParam())->toBe($param);
})->with([
    'nothing' => [fn () => payOut(0), 400, 'parameter_invalid_integer', 'amount'],
    'unknown payout' => [fn () => stripe()->payouts->retrieve('po_nope'), 404, 'resource_missing', 'payout'],
    'unknown top-up' => [fn () => stripe()->topups->retrieve('tu_nope'), 404, 'resource_missing', 'topup'],
    'top-up with a long text' => [fn () => stripe()->topups->create(['amount' => 100, 'currency' => 'usd', 'statement_descriptor' => str_repeat('A', 16)]), 400, null, 'statement_descriptor'],
    'unknown bank account' => [fn () => payOut(extra: ['destination' => 'ba_nope']), 400, 'resource_missing', 'destination'],
    'list of an unknown bank account' => [fn () => stripe()->payouts->all(['destination' => 'ba_nope']), 400, 'resource_missing', 'destination'],
]);

// https://docs.stripe.com/connect/top-ups Checked in Stripe test mode on 2026-12-30, in an account in the United States.
it('adds money to the balance', function () {
    $topUp = stripe()->topups->create(['amount' => 5000, 'currency' => 'usd', 'description' => 'For refunds']);

    expect($topUp->status)->toBe('pending')
        ->and(stripe()->topups->update($topUp->id, ['metadata' => ['a' => 'b']])->metadata->toArray())->toBe(['a' => 'b']);

    $this->fake->topUp($topUp->id)->succeeds();

    expect(stripe()->topups->retrieve($topUp->id)->status)->toBe('succeeded')
        ->and(stripe()->balance->retrieve()->available[0]->amount)->toBe(5000)
        ->and(contentOf('topup.succeeded')->id)->toBe($topUp->id)
        ->and(stripe()->topups->all(['status' => 'succeeded'])->data)->toHaveCount(1);
});

it('may not get the money of a top-up', function () {
    $failed = stripe()->topups->create(['amount' => 5000, 'currency' => 'usd'])->id;
    $canceled = stripe()->topups->create(['amount' => 5000, 'currency' => 'usd'])->id;
    $this->fake->topUp($failed)->fails();

    expect(stripe()->topups->cancel($canceled)->status)->toBe('canceled')
        ->and(stripe()->topups->retrieve($failed)->failure_code)->toBe('insufficient_funds')
        ->and(thrownBy(fn () => stripe()->topups->cancel($failed))->getHttpStatus())->toBe(400)
        ->and(stripe()->balance->retrieve()->available[0]->amount ?? 0)->toBe(0);
});
