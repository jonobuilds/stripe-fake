<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

// https://docs.stripe.com/refunds#failed-refunds
it('fails a refund that had succeeded', function () {
    $refund = stripe()->refunds->create(['payment_intent' => paid()]);
    expect($refund->status)->toBe('succeeded')->and($refund->toArray())->not->toHaveKey('failure_reason');

    $this->fake->lastRefund()->fails('lost_or_stolen_card');
    $later = stripe()->refunds->retrieve($refund->id);

    expect($later->status)->toBe('failed')
        ->and($later->failure_reason)->toBe('lost_or_stolen_card')
        ->and($later->failure_balance_transaction)->toStartWith('txn_')
        ->and($this->fake->refunded('gbp'))->toBe(0)
        ->and($this->fake->timesRefunded())->toBe(0)
        ->and($this->fake->refunds()[0]->status)->toBe('failed');
});

// The reason comes from Stripe test mode, checked on 2026-12-28. The OpenAPI specification for 2023-08-16 has no such field.
it('says why a refund is pending, until it no longer is', function () {
    $id = stripe()->refunds->create(['payment_intent' => paid('pm_card_pendingRefund')])->id;
    $reason = fn () => stripe()->refunds->retrieve($id)->toArray()['pending_reason'] ?? null;

    expect($reason())->toBe(Version::isBefore('2025-04-30.basil') ? null : 'insufficient_funds');

    $this->fake->lastRefund()->succeeds();

    expect($reason())->toBeNull();
});

// https://docs.stripe.com/testing#refunds
it('keeps a refund pending until the test finishes it', function (bool $byCard, string $end, int $refunded) {
    $byCard || $this->fake->nextRefund()->staysPending();
    $refund = stripe()->refunds->create(['payment_intent' => paid($byCard ? 'pm_card_pendingRefund' : 'pm_card_visa')]);

    expect($refund->status)->toBe('pending')->and($refund->balance_transaction)->toStartWith('txn_')->and($this->fake->refunded('gbp'))->toBe(0);

    $end === 'succeeded' ? $this->fake->lastRefund()->succeeds() : $this->fake->lastRefund()->fails();

    expect(stripe()->refunds->retrieve($refund->id)->status)->toBe($end)
        ->and($this->fake->refunded('gbp'))->toBe($refunded);
})->with([[true, 'succeeded', 10000], [false, 'succeeded', 10000], [true, 'failed', 0]]);

it('starts as succeeded for the card whose refund fails later', function () {
    $id = stripe()->refunds->create(['payment_intent' => paid('pm_card_refundFail')])->id;
    $this->fake->lastRefund()->fails();

    expect(stripe()->refunds->retrieve($id)->failure_reason)->toBe('unknown');
});

it('counts a pending refund against what is left', function () {
    $this->fake->nextRefund()->staysPending();
    $id = paid();
    stripe()->refunds->create(['payment_intent' => $id]);

    expect(thrownBy(fn () => stripe()->refunds->create(['payment_intent' => $id]))->getStripeCode())->toBe('charge_already_refunded');
});

// The documentation does not say whether a failed refund can be made again.
it('refunds what was never refunded after a failure, and stops the test beyond that', function () {
    $id = paid();
    stripe()->refunds->create(['payment_intent' => $id, 'amount' => 6000]);
    $this->fake->lastRefund()->fails();

    expect(stripe()->refunds->create(['payment_intent' => $id, 'amount' => 3000])->status)->toBe('succeeded')
        ->and(thrownBy(fn () => stripe()->refunds->create(['payment_intent' => $id, 'amount' => 1001])))->toBeInstanceOf(UnsupportedRequest::class)
        ->and(thrownBy(fn () => stripe()->refunds->create(['payment_intent' => $id])))->toBeInstanceOf(UnsupportedRequest::class)
        ->and(StripeFake::finish())->toHaveCount(2)->{0}->toContain('failed');
});

it('refuses what cannot happen', function (Closure $act, string $message) {
    expect(fn () => $act($this->fake))->toThrow(StripeFakeException::class, $message);
})->with([
    'no refund' => [fn ($fake) => $fake->lastRefund()->fails(), 'No refund'],
    'unknown reason' => [function ($fake) {
        stripe()->refunds->create(['payment_intent' => paid()]);
        $fake->lastRefund()->fails('nope');
    }, 'lost_or_stolen_card'],
    'failed twice' => [function ($fake) {
        stripe()->refunds->create(['payment_intent' => paid()]);
        $fake->lastRefund()->fails();
        $fake->lastRefund()->fails();
    }, 'failed'],
    'succeeds when it already has' => [function ($fake) {
        stripe()->refunds->create(['payment_intent' => paid()]);
        $fake->lastRefund()->succeeds();
    }, 'succeeded'],
]);
