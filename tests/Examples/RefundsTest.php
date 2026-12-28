<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Examples\Order;
use JonoBuilds\StripeFake\Tests\Examples\Refunds;
use Stripe\StripeClient;

// #region setup
beforeEach(function () {
    $this->stripe = StripeFake::install();
    $client = new StripeClient('sk_test_example');
    $this->refunds = new Refunds($client);

    $this->order = new Order('1001', total: 8000);
    $this->order->paymentId = $client->paymentIntents->create([
        'amount' => 8000,
        'currency' => 'gbp',
        'payment_method' => 'pm_card_visa',
        'confirm' => true,
        'return_url' => 'https://shop.example/orders/1001',
    ])->id;
});
// #endregion setup

// #region partial
it('refunds one item of an order', function () {
    $this->refunds->refund($this->order, 2500);

    expect($this->stripe)->toHaveRefunded(2500, 'gbp')
        ->and($this->order->status)->toBe('refunded');
});
// #endregion partial

// #region too-much
it('never refunds more than the customer paid', function () {
    $this->refunds->refund($this->order, 5000);
    $this->refunds->refund($this->order, 5000);

    expect($this->stripe)->toHaveRefunded(5000, 'gbp')
        ->and($this->order->message)->toBe('This refund is not possible. Check the payment in Stripe.');
});
// #endregion too-much

// #region dashboard
it('copes when someone has already refunded it in the Dashboard', function () {
    $this->stripe->nextRefund()->isRejected('charge_already_refunded');

    expect($this->refunds->refund($this->order, 8000))->toBeNull()
        ->and($this->stripe)->toHaveRefundedTimes(0);
});
// #endregion dashboard

// #region fails-later
it('notices a refund that fails days later', function () {
    $refundId = $this->refunds->refund($this->order, 8000);
    expect($this->order->status)->toBe('refunded');

    $this->stripe->lastRefund()->fails('lost_or_stolen_card');
    $this->refunds->check($this->order, $refundId);

    expect($this->order->status)->toBe('refund failed')
        ->and($this->stripe)->toHaveRefunded(0, 'gbp');
});
// #endregion fails-later
