<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use Stripe\StripeClient;

// Run in a separate process by tests/EndToEnd/CleanUpTest.php. Some of these tests are meant to fail.

/** What careless application code does: it hides every error. */
$hidingErrors = function (callable $code): void {
    try {
        $code();
    } catch (Throwable) {
    }
};

test('unexpected call hidden by the application', function () use ($hidingErrors) {
    StripeFake::install();
    $hidingErrors(fn () => (new StripeClient('sk_test_x'))->request('get', '/v1/capital/financing_offers', [], []));
    expect(true)->toBeTrue();
});

test('live key hidden by the application', function () use ($hidingErrors) {
    StripeFake::install();
    $hidingErrors(fn () => (new StripeClient('sk_live_'.'51HqLyjWDarjtT1zdp7dc'))->paymentIntents->retrieve('pi_1'));
    expect(true)->toBeTrue();
});

test('planned outcome never used', function () {
    StripeFake::install()->nextCapture()->isRejected();
    expect(true)->toBeTrue();
});

test('an earlier failure is still the one reported', function () use ($hidingErrors) {
    StripeFake::install();
    $hidingErrors(fn () => (new StripeClient('sk_test_x'))->request('get', '/v1/capital/financing_offers', [], []));
    expect('original failure')->toBe('something else');
});

test('clean after a failing test', function () {
    expect(StripeFake::install()->requests())->toBe([])->and(StripeFake::finish())->toBe([]);
});

test('a decline that the application handles is not a problem', function () use ($hidingErrors) {
    $stripe = StripeFake::install();
    $stripe->nextConfirmation()->declines();
    $hidingErrors(fn () => (new StripeClient('sk_test_x'))->paymentIntents->create([
        'amount' => 1000, 'currency' => 'gbp', 'confirm' => true, 'payment_method' => 'pm_card_visa', 'off_session' => true,
    ]));
    expect($stripe)->toHaveCapturedTimes(0);
});
