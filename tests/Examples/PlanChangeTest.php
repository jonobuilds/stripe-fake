<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Examples\PlanChange;
use Stripe\StripeClient;

// #region setup
beforeEach(function () {
    $this->stripe = StripeFake::install();
    $this->client = new StripeClient('sk_test_example');
    $this->plans = new PlanChange($this->client);

    $price = fn (int $amount) => $this->client->prices->create([
        'currency' => 'gbp', 'unit_amount' => $amount, 'recurring' => ['interval' => 'week'], 'product_data' => ['name' => 'Plan'],
    ])->id;
    [$this->basic, $this->pro] = [$price(700), $price(2100)];

    $customer = $this->client->customers->create([
        'payment_method' => 'pm_card_visa', 'invoice_settings' => ['default_payment_method' => 'pm_card_visa'],
    ])->id;
    $this->subscription = $this->client->subscriptions->create(['customer' => $customer, 'items' => [['price' => $this->basic]]])->id;
});
// #endregion setup

$inOlderVersions = fn () => version_compare(Stripe\Stripe::VERSION, '18.0.0', '<');

// #region upgrade
it('charges the difference for the days that are left', function () {
    $this->stripe->subscription($this->subscription)->daysPass(2);

    // Five of seven days are left: 15.00 for the new plan, less 5.00 of the old one.
    expect($this->plans->costToday($this->subscription, $this->pro))->toBe(1000)
        ->and($this->plans->upgrade($this->subscription, $this->pro))->toBeTrue()
        ->and($this->stripe)->toHaveCaptured(700 + 1000, 'gbp');
})->skip($inOlderVersions, 'Older versions call this preview invoices->upcoming().');
// #endregion upgrade

// #region declined
it('keeps the old plan when the card is declined', function () {
    $this->stripe->subscription($this->subscription)->daysPass(2);
    $this->stripe->nextConfirmation()->declines('insufficient_funds');

    expect($this->plans->upgrade($this->subscription, $this->pro))->toBeFalse()
        ->and($this->client->subscriptions->retrieve($this->subscription)->items->data[0]->price->id)->toBe($this->basic)
        ->and($this->stripe)->toHaveCaptured(700, 'gbp');
});
// #endregion declined

// #region renewal
it('renews at the new price', function () {
    $this->plans->upgrade($this->subscription, $this->pro);
    $this->stripe->subscription($this->subscription)->renews();

    expect($this->client->invoices->all(['subscription' => $this->subscription])->data[0]->amount_paid)->toBe(2100);
});
// #endregion renewal
