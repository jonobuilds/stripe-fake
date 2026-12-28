<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Examples\Order;
use JonoBuilds\StripeFake\Tests\Examples\TicketShop;
use Stripe\StripeClient;

// #region setup
beforeEach(function () {
    $this->stripe = StripeFake::install();
    $this->shop = new TicketShop(new StripeClient('sk_test_example'));
    $this->order = new Order('T-1001', 2500);
    $this->session = $this->shop->sell($this->order, tickets: 2);
});
// #endregion setup

// #region paid
it('sends the tickets once the customer has paid', function () {
    $this->stripe->checkout($this->session)->completes();
    $this->shop->fulfil($this->order, $this->session);
    $this->shop->fulfil($this->order, $this->session); // The webhook comes as well.

    expect($this->stripe)->toHaveCaptured(5000, 'gbp')
        ->and($this->order->status)->toBe('paid')
        ->and($this->order->receiptsSent)->toBe(1);
});
// #endregion paid

// #region early
it('sends nothing when somebody opens the thank you page without paying', function () {
    $this->shop->fulfil($this->order, $this->session);

    expect($this->order->status)->toBe('new');
});
// #endregion early

// #region declined
it('lets the customer try another card', function () {
    $this->stripe->checkout($this->session)->declines('insufficient_funds');
    $this->stripe->checkout($this->session)->completes('pm_card_mastercard');
    $this->shop->fulfil($this->order, $this->session);

    expect($this->order->status)->toBe('paid')
        ->and($this->stripe)->toHaveCapturedOnce();
});
// #endregion declined

// #region expired
it('hears about it when nobody pays in time', function () {
    $this->stripe->checkout($this->session)->expires();
    $this->shop->fulfil($this->order, $this->session);

    expect($this->order->status)->toBe('new')
        ->and($this->stripe->lastEvent('checkout.session.expired')->payload)->toContain($this->session);
});
// #endregion expired
