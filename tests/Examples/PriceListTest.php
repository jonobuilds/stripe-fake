<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Examples\PriceList;
use Stripe\StripeClient;

// #region setup
beforeEach(function () {
    $this->stripe = StripeFake::install();
    $this->prices = new PriceList(new StripeClient('sk_test_example'));
    $this->prices->add('mug', 'Blue mug', 1200);
});
// #endregion setup

// #region receipt
it('charges the price in Stripe and names the card on the receipt', function () {
    expect($this->prices->buy('mug', 'pm_card_mastercard'))->toBe('Blue mug, paid with mastercard ending 4444')
        ->and($this->stripe)->toHaveCaptured(1200, 'gbp');
});
// #endregion receipt

// #region change
it('charges the new price after it changes', function () {
    $this->prices->change('mug', 1500);
    $this->prices->buy('mug', 'pm_card_visa');

    expect($this->stripe)->toHaveCaptured(1500, 'gbp');
});
// #endregion change

// #region bank
it('has no receipt while the bank waits for the customer', function () {
    $this->stripe->nextConfirmation()->requiresAction();

    expect($this->prices->buy('mug', 'pm_card_visa'))->toBe('Your bank needs you to confirm this payment.')
        ->and($this->stripe)->toHaveCapturedTimes(0);
});
// #endregion bank

// #region unknown
it('takes no money for something that is not for sale', function () {
    expect(fn () => $this->prices->buy('teapot', 'pm_card_visa'))->toThrow(InvalidArgumentException::class)
        ->and($this->stripe)->toHaveCapturedTimes(0);
});
// #endregion unknown
