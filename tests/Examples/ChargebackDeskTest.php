<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Examples\ChargebackDesk;
use Stripe\StripeClient;

// #region setup
beforeEach(function () {
    $this->stripe = StripeFake::install();
    $client = new StripeClient('sk_test_example');
    $this->desk = new ChargebackDesk($client);
    $this->payment = $client->paymentIntents->create([
        'amount' => 4000, 'currency' => 'gbp', 'payment_method' => 'pm_card_visa', 'confirm' => true, 'return_url' => 'https://shop.example/thanks',
    ])->id;
});
// #endregion setup

// #region won
it('gets the money back with proof of delivery', function () {
    $dispute = $this->stripe->disputePayment($this->payment, 'product_not_received');

    expect($this->desk->answer($dispute->id, 'AB123456789GB')->status)->toBe('under_review');

    $dispute->isWon();

    expect($this->desk->lost($this->payment))->toBe(0)
        ->and($this->stripe->lastEvent('charge.dispute.closed')->payload)->toContain('"status":"won"');
});
// #endregion won

// #region lost
it('counts what the bank decided against us', function () {
    $dispute = $this->stripe->disputePayment($this->payment);
    $this->desk->answer($dispute->id, 'AB123456789GB');
    $dispute->isLost();

    expect($this->desk->lost($this->payment))->toBe(4000);
});
// #endregion lost

// #region accept
it('gives in when there is no proof', function () {
    $dispute = $this->stripe->disputePayment($this->payment);

    expect($this->desk->answer($dispute->id, trackingNumber: null)->status)->toBe('lost');
});
// #endregion accept
