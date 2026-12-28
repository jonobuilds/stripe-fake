<?php

declare(strict_types=1);

// #region code
use JonoBuilds\StripeFake\StripeFake;
use Stripe\StripeClient;

it('takes a payment', function () {
    $stripe = StripeFake::install();

    // This would be your own code.
    (new StripeClient('sk_test_example'))->paymentIntents->create([
        'amount' => 10000,
        'currency' => 'gbp',
        'payment_method' => 'pm_card_visa',
        'confirm' => true,
        'return_url' => 'https://shop.example/thanks',
    ]);

    expect($stripe)->toHaveCaptured(10000, 'gbp');
});
// #endregion code
