<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Examples\Order;
use JonoBuilds\StripeFake\Tests\Examples\PayOrderJob;
use Stripe\StripeClient;

// #region setup
beforeEach(function () {
    $this->stripe = StripeFake::install();
    $this->job = new PayOrderJob(new StripeClient('sk_test_example'));
    $this->order = new Order('1001', total: 4500);
});
// #endregion setup

// #region failures
it('charges exactly once, whatever goes wrong on the way', function (Closure $trouble) {
    $trouble($this->stripe);

    expect($this->job->handle($this->order, 'pm_card_visa'))->toBeFalse()
        ->and($this->job->handle($this->order, 'pm_card_visa'))->toBeTrue()
        ->and($this->stripe)->toHaveCaptured(4500, 'gbp')
        ->toHaveCapturedTimes(1);
})->with([
    'paid, but the answer was lost' => [fn (StripeFake $stripe) => $stripe->nextConfirmation()->succeedsButLosesResponse()],
    'never reached Stripe' => [fn (StripeFake $stripe) => $stripe->nextRequest()->losesConnectionBeforeSending()],
    'too many requests' => [fn (StripeFake $stripe) => $stripe->nextRequest()->isRateLimited()],
]);
// #endregion failures
