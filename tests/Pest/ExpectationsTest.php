<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use PHPUnit\Framework\ExpectationFailedException;

/*
 * Every expectation is shown to pass and to fail, because one that cannot fail proves nothing.
 */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** @param  callable(): mixed  $assertion */
function failureOf(callable $assertion): string
{
    $failure = thrownBy($assertion);
    expect($failure)->toBeInstanceOf(ExpectationFailedException::class);

    return $failure->getMessage();
}

it('checks the exact amount captured', function () {
    stripe()->paymentIntents->capture(authorised(), ['amount_to_capture' => 4000]);

    expect($this->fake)->toHaveCaptured(4000, 'gbp')
        ->not->toHaveCaptured(10000, 'gbp');

    foreach ([[3999, 'gbp'], [4001, 'gbp'], [10000, 'gbp'], [0, 'gbp'], [4000, 'usd']] as [$amount, $currency]) {
        failureOf(fn () => expect($this->fake)->toHaveCaptured($amount, $currency));
    }
    failureOf(fn () => expect($this->fake)->not->toHaveCaptured(4000, 'gbp'));
});

it('tells two payments of 5000 from one of 10000', function () {
    stripe()->paymentIntents->create(confirmed(extra: ['amount' => 5000]));
    stripe()->paymentIntents->create(confirmed(extra: ['amount' => 5000]));

    expect($this->fake)->toHaveCaptured(10000, 'gbp')->toHaveCapturedTimes(2);

    expect(failureOf(fn () => expect($this->fake)->toHaveCapturedTimes(1)))
        ->toContain('1 capture')->toContain('5000 gbp');
    failureOf(fn () => expect($this->fake)->not->toHaveCapturedTimes(2));
});

it('explains what was captured instead', function () {
    $id = stripe()->paymentIntents->create(confirmed(extra: ['amount' => 5000]))->id;

    expect(failureOf(fn () => expect($this->fake)->toHaveCaptured(10000, 'gbp')))
        ->toContain('10000 gbp')->toContain("{$id}: 5000 gbp");
});

it('checks that money was captured once', function () {
    failureOf(fn () => expect($this->fake)->toHaveCapturedOnce());

    stripe()->paymentIntents->create(confirmed());
    expect($this->fake)->toHaveCapturedOnce()->toHaveCaptured(10000, 'gbp');
    failureOf(fn () => expect($this->fake)->not->toHaveCapturedOnce());

    stripe()->paymentIntents->create(confirmed());
    expect(failureOf(fn () => expect($this->fake)->toHaveCapturedOnce()))->toContain('Expected 1 capture.')
        ->and(fn () => expect(null)->not->toHaveCapturedOnce())->toThrow(StripeFakeException::class);
});

it('checks that money was captured once on a connected account', function () {
    stripe()->paymentIntents->create(confirmed(), ['stripe_account' => 'acct_1']);

    expect($this->fake)->toHaveCapturedOnce(account: 'acct_1');
    failureOf(fn () => expect($this->fake)->toHaveCapturedOnce());
});

it('counts nothing when nothing was captured', function () {
    authorised();

    expect($this->fake)->toHaveCaptured(0, 'gbp')->toHaveCapturedTimes(0);
    expect(failureOf(fn () => expect($this->fake)->toHaveCaptured(10000, 'gbp')))->toContain('Nothing was captured');
});

it('checks that nothing was sent', function () {
    expect($this->fake)->toHaveSentNothing();
    failureOf(fn () => expect($this->fake)->not->toHaveSentNothing());

    thrownBy(fn () => stripe()->paymentIntents->retrieve('pi_nope'));

    expect($this->fake)->not->toHaveSentNothing();
    expect(failureOf(fn () => expect($this->fake)->toHaveSentNothing()))->toContain('GET /v1/payment_intents/pi_nope');
});

it('refuses to check something that is not the fake, even when negated', function () {
    expect(fn () => expect('stripe')->toHaveCaptured(1, 'gbp'))->toThrow(StripeFakeException::class, 'StripeFake::install()')
        ->and(fn () => expect(null)->not->toHaveCapturedTimes(1))->toThrow(StripeFakeException::class)
        ->and(fn () => expect([])->not->toHaveSentNothing())->toThrow(StripeFakeException::class);
});

it('refuses a currency in the wrong case, which could never match', function () {
    expect(fn () => expect($this->fake)->not->toHaveCaptured(1, 'GBP'))->toThrow(StripeFakeException::class, 'GBP');
});

it('checks the exact amount and number of refunds', function () {
    $id = paid();
    stripe()->refunds->create(['payment_intent' => $id, 'amount' => 2500]);
    stripe()->refunds->create(['payment_intent' => $id, 'amount' => 2500]);

    expect($this->fake)->toHaveRefunded(5000, 'gbp')->toHaveRefundedTimes(2)->toHaveCaptured(10000, 'gbp')
        ->not->toHaveRefunded(2500, 'gbp')
        ->not->toHaveRefundedTimes(1);

    expect(failureOf(fn () => expect($this->fake)->toHaveRefunded(2500, 'gbp')))->toContain('2500 gbp')->toContain($id);
    expect(failureOf(fn () => expect($this->fake)->toHaveRefundedTimes(1)))->toContain('1 refund');
    failureOf(fn () => expect($this->fake)->toHaveRefunded(5000, 'usd'));
    failureOf(fn () => expect($this->fake)->not->toHaveRefunded(5000, 'gbp'));
    failureOf(fn () => expect($this->fake)->not->toHaveRefundedTimes(2));
});

it('does not count a refund that is pending or has failed, and says why', function () {
    stripe()->refunds->create(['payment_intent' => paid()]);
    expect($this->fake)->toHaveRefunded(10000, 'gbp');
    $this->fake->lastRefund()->fails();

    expect($this->fake)->toHaveRefunded(0, 'gbp')->toHaveRefundedTimes(0);
    expect(failureOf(fn () => expect($this->fake)->toHaveRefunded(10000, 'gbp')))->toContain('failed');
});

it('checks one account at a time, and names the account that has the money', function () {
    $account = ['stripe_account' => 'acct_1'];
    $id = stripe()->paymentIntents->create(confirmed(), $account)->id;
    stripe()->refunds->create(['payment_intent' => $id], $account);

    expect($this->fake)
        ->toHaveCaptured(10000, 'gbp', account: 'acct_1')->toHaveCapturedTimes(1, account: 'acct_1')
        ->toHaveRefunded(10000, 'gbp', account: 'acct_1')->toHaveRefundedTimes(1, account: 'acct_1')
        ->toHaveCaptured(0, 'gbp')->toHaveRefundedTimes(0);

    expect(failureOf(fn () => expect($this->fake)->toHaveCaptured(10000, 'gbp')))->toContain('acct_1');
    expect(failureOf(fn () => expect($this->fake)->toHaveRefunded(10000, 'gbp', account: 'acct_2')))->toContain('acct_2')->toContain('acct_1');
    failureOf(fn () => expect($this->fake)->toHaveCapturedTimes(1));
    failureOf(fn () => expect($this->fake)->toHaveRefundedTimes(1));
});
