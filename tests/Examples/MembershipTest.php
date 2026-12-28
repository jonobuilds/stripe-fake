<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Examples\Membership;
use Stripe\StripeClient;

// #region setup
beforeEach(function () {
    $this->stripe = StripeFake::install();
    $this->membership = new Membership(new StripeClient('sk_test_example'));
});
// #endregion setup

// #region monthly
it('takes nothing on joining, then the fee every month', function () {
    $this->membership->join('sam@example.com', 'pm_card_visa');
    expect($this->stripe)->toHaveCapturedTimes(0);

    $this->membership->charge('2027-01');
    $this->membership->charge('2027-02');

    expect($this->stripe)->toHaveCaptured(5800, 'gbp')->toHaveCapturedTimes(2);
});
// #endregion monthly

// #region twice
it('charges once when the monthly job runs twice', function () {
    $this->membership->join('sam@example.com', 'pm_card_visa');

    $this->membership->charge('2027-01');
    $this->membership->charge('2027-01');

    expect($this->stripe)->toHaveCapturedTimes(1);
});
// #endregion twice

// #region emails
it('sends the right email when the bank says no', function (string $code, string $email) {
    $this->membership->join('sam@example.com', 'pm_card_visa');
    $this->stripe->nextConfirmation()->declines($code);

    $this->membership->charge('2027-01');

    expect($this->membership->emails)->toBe([$email]);
})->with([
    ['insufficient_funds', 'Your payment failed. Please update your card.'],
    ['authentication_required', 'Your bank wants you to confirm this payment.'],
]);
// #endregion emails

// #region test-card
it('works with Stripe\'s own test cards too', function () {
    $this->membership->join('sam@example.com', 'pm_card_chargeCustomerFail');
    $this->membership->charge('2027-01');

    expect($this->membership->emails)->toBe(['Your payment failed. Please update your card.']);
});
// #endregion test-card
