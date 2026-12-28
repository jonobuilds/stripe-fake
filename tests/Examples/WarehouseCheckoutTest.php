<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Examples\Order;
use JonoBuilds\StripeFake\Tests\Examples\WarehouseCheckout;
use Stripe\StripeClient;

// #region setup
beforeEach(function () {
    $this->stripe = StripeFake::install();
    $this->checkout = new WarehouseCheckout(new StripeClient('sk_test_example'));
    $this->order = new Order('1001', total: 10000);
});
// #endregion setup

// #region ships
it('takes the money when the order ships, and not before', function () {
    $this->checkout->place($this->order, 'pm_card_visa');
    expect($this->stripe)->toHaveCapturedTimes(0);

    $this->checkout->ship($this->order, 10000);

    expect($this->stripe)->toHaveCaptured(10000, 'gbp')
        ->and($this->order->status)->toBe('shipped');
});
// #endregion ships

// #region partial
it('charges only for the items that were in stock', function () {
    $this->checkout->place($this->order, 'pm_card_visa');
    $this->checkout->ship($this->order, 6500);

    expect($this->stripe)->toHaveCaptured(6500, 'gbp');
});
// #endregion partial

// #region expired
it('does not ship when the hold on the card has expired', function () {
    $this->checkout->place($this->order, 'pm_card_visa');
    $this->stripe->nextCapture()->isRejected();

    $this->checkout->ship($this->order, 10000);

    expect($this->order->status)->toBe('payment failed')
        ->and($this->stripe)->toHaveCapturedTimes(0);
});
// #endregion expired

// #region canceled
it('takes nothing when the order is canceled', function () {
    $this->checkout->place($this->order, 'pm_card_visa');
    $this->checkout->cancel($this->order);

    expect($this->stripe)->toHaveCapturedTimes(0)
        ->and($this->order->status)->toBe('canceled');
});
// #endregion canceled
