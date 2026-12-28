<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Examples\CardPayment;
use JonoBuilds\StripeFake\Tests\Examples\Order;
use Stripe\StripeClient;

// #region setup
beforeEach(function () {
    $this->stripe = StripeFake::install();
    $this->payment = new CardPayment(new StripeClient('sk_test_example'));
    $this->order = new Order('1001', total: 4500);
});
// #endregion setup

// #region declined
it('tells the customer why their card was declined', function (string $code, string $message) {
    $this->stripe->nextConfirmation()->declines($code);

    $this->payment->pay($this->order, 'pm_card_visa');

    expect($this->order->status)->toBe('not paid')
        ->and($this->order->message)->toBe($message)
        ->and($this->stripe)->toHaveCapturedTimes(0);
})->with([
    ['insufficient_funds', 'Your card has insufficient funds. Try another card.'],
    ['expired_card', 'Your card has expired. Try another card.'],
    ['do_not_honor', 'Your bank declined the payment. Try another card.'],
]);
// #endregion declined

// #region authentication
it('waits for the customer to authenticate', function () {
    $this->stripe->nextConfirmation()->requiresAction();
    $this->payment->pay($this->order, 'pm_card_visa');

    expect($this->order->status)->toBe('needs authentication');

    $this->stripe->browser($this->order->paymentId)->completesAuthentication();
    $this->payment->customerReturned($this->order);

    expect($this->order->status)->toBe('paid')
        ->and($this->stripe)->toHaveCaptured(4500, 'gbp');
});
// #endregion authentication

// #region gives-up
it('does not treat a customer who gave up as paid', function (string $action, string $status) {
    $this->stripe->nextConfirmation()->requiresAction();
    $this->payment->pay($this->order, 'pm_card_visa');

    $this->stripe->browser($this->order->paymentId)->{$action}();
    $this->payment->customerReturned($this->order);

    expect($this->order->status)->toBe($status)
        ->and($this->stripe)->toHaveCapturedTimes(0);
})->with([
    'closed the page' => ['leaves', 'needs authentication'],
    'failed the check' => ['failsAuthentication', 'not paid'],
]);
// #endregion gives-up

// #region processing
it('does not treat a payment that takes days as paid', function () {
    $this->stripe->nextConfirmation()->staysProcessing();
    $this->payment->pay($this->order, 'pm_card_visa');

    expect($this->order->status)->toBe('waiting for the bank');

    $this->stripe->lastPayment()->settles();
    $this->payment->customerReturned($this->order);

    expect($this->order->status)->toBe('paid');
});
// #endregion processing
