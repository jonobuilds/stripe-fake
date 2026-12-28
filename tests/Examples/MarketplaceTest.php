<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Examples\Marketplace;
use Stripe\StripeClient;

// #region setup
beforeEach(function () {
    $this->stripe = StripeFake::install();
    $this->marketplace = new Marketplace(new StripeClient('sk_test_example'));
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

// #region refund
it('refunds the guest from the host\'s account', function () {
    $payment = $this->marketplace->book('acct_host', 12000, 'pm_card_visa');
    $this->marketplace->cancel('acct_host', $payment);

    expect($this->stripe)->toHaveRefunded(12000, 'gbp', account: 'acct_host');
});
// #endregion refund
