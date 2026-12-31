<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Server\Server;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\TestCards;

require_once dirname(__DIR__).'/pages.php';

const ALWAYS_DECLINED = [
    'pm_card_visa_chargeDeclined', 'pm_card_chargeDeclined', 'pm_card_chargeDeclinedInsufficientFunds', 'pm_card_chargeDeclinedFraudulent', 'pm_card_visa_chargeDeclinedFraudulent',
    'pm_card_radarBlock', 'pm_card_riskLevelHighest', 'pm_card_chargeCustomerFail', 'pm_card_threeDSecureRequiredChargeDeclined', 'pm_card_authenticationRequiredChargeDeclinedInsufficientFunds',
];

it('stops a test in which the customer pays with a card that never does', function (string $card) {
    $fake = StripeFake::install();
    $payment = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp'])->id;

    expect(fn () => $fake->browser($payment)->pays($card))->toThrow(StripeFakeException::class, 'Use declines()')
        ->and(fn () => $fake->checkout(session()->id)->completes($card))->toThrow(StripeFakeException::class, 'Use declines()')
        ->and($fake->timesCaptured())->toBe(0)
        ->and(TestCards::details($card)[0])->toBe('visa');
})->with(ALWAYS_DECLINED);

it('still pays with a card that asks first', function (string $card) {
    $fake = StripeFake::install();
    $payment = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp'])->id;

    $fake->browser($payment)->pays($card);
    $fake->checkout(session()->id)->completes($card);

    expect($fake->timesCaptured())->toBe(2);
})->with(['pm_card_threeDSecureRequired', 'pm_card_authenticationRequired', 'pm_card_visa']);

it('stops a test in which the customer saves a card that cannot be saved', function () {
    $fake = StripeFake::install();
    $setup = fn (string $card): string => stripe()->setupIntents->create(['payment_method' => $card])->id;

    expect(fn () => $fake->browserSetup($setup('pm_card_visa_chargeDeclined'))->savesCard())->toThrow(StripeFakeException::class, 'cannot be saved');

    $id = $setup('pm_card_chargeCustomerFail');
    $fake->browserSetup($id)->savesCard();
    expect(stripe()->setupIntents->retrieve($id)->status)->toBe('succeeded');
});

it('declines a card on the page after the customer approved the payment', function () {
    $server = new Server;
    $session = sessionPage($server);

    $page = browse($server, $session->url, ['do' => 'approve', 'method' => 'pm_card_threeDSecureRequiredChargeDeclined', 'email' => 'ada@example.com', 'name' => 'Ada']);

    expect($page->body)->toContain('declined')
        ->and(stripeApi($server, 'GET', "/v1/checkout/sessions/{$session->id}")->status)->toBe('open');
});
