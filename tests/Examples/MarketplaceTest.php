<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Examples\Marketplace;
use Stripe\StripeClient;

// #region setup
beforeEach(function () {
    $this->stripe = StripeFake::install();
    $this->stripe->connectAccount('acct_host', country: 'GB');
    $this->client = new StripeClient('sk_test_example');
    $this->marketplace = new Marketplace($this->client);
});
// #endregion setup

// #region deposit
it('pays the host, not the platform', function () {
    $this->marketplace->book('acct_host', 12000, 'pm_card_visa');

    expect($this->stripe)
        ->toHaveCaptured(12000, 'gbp', account: 'acct_host')
        ->toHaveCaptured(0, 'gbp');
});
// #endregion deposit

// #region fee
it('keeps a tenth of the deposit', function () {
    $this->marketplace->book('acct_host', 12000, 'pm_card_visa');

    expect($this->client->applicationFees->all()->data[0]->amount)->toBe(1200);
});
// #endregion fee

// #region onboarding
it('takes no bookings until Stripe has checked the host', function () {
    $host = $this->client->accounts->create(['type' => 'express', 'country' => 'GB'])->id;

    expect($this->marketplace->canTakeBookings($host))->toBeFalse();

    $this->stripe->connectedAccount($host)->finishesOnboarding();

    expect($this->marketplace->canTakeBookings($host))->toBeTrue();
});
// #endregion onboarding

// #region refund
it('refunds the guest from the host\'s account', function () {
    $payment = $this->marketplace->book('acct_host', 12000, 'pm_card_visa');
    $this->marketplace->cancel('acct_host', $payment);

    expect($this->stripe)->toHaveRefunded(12000, 'gbp', account: 'acct_host')
        ->and($this->client->applicationFees->all()->data[0]->refunded)->toBeTrue();
});
// #endregion refund
