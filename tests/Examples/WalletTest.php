<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Examples\Wallet;
use Stripe\StripeClient;

// #region setup
beforeEach(function () {
    StripeFake::install();
    $this->client = new StripeClient('sk_test_example');
    $this->sam = $this->client->customers->create(['email' => 'sam@example.com'])->id;
    $this->visa = $this->client->paymentMethods->attach('pm_card_visa', ['customer' => $this->sam])->id;
    $this->wallet = new Wallet($this->client, $this->sam);
});
// #endregion setup

// #region list
it('shows the newest card first, and every one of them', function () {
    $mastercard = $this->client->paymentMethods->attach('pm_card_mastercard', ['customer' => $this->sam])->id;

    expect($this->wallet->cards())->toBe([
        $mastercard => 'mastercard ending 4444',
        $this->visa => 'visa ending 4242',
    ]);
});

it('shows more cards than fit on one page of Stripe\'s answer', function () {
    foreach (range(1, 11) as $ignored) {
        $this->client->paymentMethods->attach('pm_card_visa', ['customer' => $this->sam]);
    }

    expect($this->wallet->cards())->toHaveCount(12);
});
// #endregion list

// #region remove
it('no longer shows a card that was removed', function () {
    $this->wallet->remove($this->visa);

    expect($this->wallet->cards())->toBe([]);
});
// #endregion remove

// #region stranger
it('never touches the card of another customer', function () {
    $lee = $this->client->customers->create(['email' => 'lee@example.com'])->id;
    $card = $this->client->paymentMethods->attach('pm_card_visa', ['customer' => $lee])->id;

    expect(fn () => $this->wallet->remove($card))->toThrow(DomainException::class)
        ->and((new Wallet($this->client, $lee))->cards())->toHaveCount(1);
});
// #endregion stranger

// #region renew
it('accepts a new expiry date, but not one in the past', function () {
    expect($this->wallet->renew($this->visa, 5, (int) date('Y') + 2))->toBeNull()
        ->and($this->wallet->renew($this->visa, 1, 2020))->toBe('Please check the expiry date.');
});
// #endregion renew
