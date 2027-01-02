<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentIntent;

/*
 * How an application says that a saved card is used, and that it wants 3D Secure. What Stripe makes of it is compared in tests/Contract/SavedCardStories.php.
 */

beforeEach(function (): void {
    $this->fake = StripeFake::install();
    $this->customer = customer();
    $this->card = savedCard($this->customer);
});

/**
 * @param  array<string, mixed>  $card
 * @param  array<string, mixed>  $extra
 */
function payWith(string $customer, string $method, array $card, array $extra = []): PaymentIntent
{
    return stripe()->paymentIntents->create(confirmed($method, $extra + ['customer' => $customer, 'payment_method_options' => ['card' => $card]]));
}

// https://docs.stripe.com/api/payment_intents/create#create_payment_intent-off_session
it('charges a saved card once, or again and again, without the customer', function (string $kind): void {
    $payment = stripe()->paymentIntents->create(confirmed($this->card, ['customer' => $this->customer, 'off_session' => $kind]));
    $later = stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp', 'customer' => $this->customer, 'payment_method' => $this->card]);

    expect($payment->status)->toBe('succeeded')
        ->and(stripe()->paymentIntents->confirm($later->id, ['off_session' => $kind])->status)->toBe('succeeded');
})->with(['one_off', 'recurring']);

it('throws for a saved card that needs the customer', function (string $kind): void {
    $card = savedCard($this->customer, 'pm_card_authenticationRequired');

    $error = thrownBy(fn () => stripe()->paymentIntents->create(confirmed($card, ['customer' => $this->customer, 'off_session' => $kind])));

    expect($error)->toBeInstanceOf(CardException::class)
        ->and($error->getDeclineCode())->toBe('authentication_required');
})->with(['one_off', 'recurring']);

it('refuses any other kind', function (string $kind, ?string $code): void {
    $error = thrownBy(fn () => stripe()->paymentIntents->create(confirmed($this->card, ['customer' => $this->customer, 'off_session' => $kind])));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and([$error->getStripeCode(), $error->getError()->param])->toBe([$code, 'off_session']);
})->with([['sometimes', null], ['1', null], ['', 'parameter_invalid_empty']]);

// The bank decides about an old card, and usually has sent a new one. Compared with a test clock on 2026-12-30.
/** The card is good until the end of this month. */
function expiresThisMonth(string $card): void
{
    stripe()->paymentMethods->update($card, ['card' => ['exp_month' => (int) gmdate('n'), 'exp_year' => (int) gmdate('Y')]]);
}

it('charges a card in its last month, and declines it after that', function (bool $isOffSession): void {
    expiresThisMonth($this->card);
    $pay = fn (): PaymentIntent => stripe()->paymentIntents->create(confirmed($this->card, ['customer' => $this->customer, 'off_session' => $isOffSession]));
    expect($pay()->status)->toBe('succeeded');

    $this->fake->timePasses('32 days');

    $error = thrownBy($pay);
    expect($error)->toBeInstanceOf(CardException::class)
        ->and($error->getStripeCode())->toBe('expired_card')
        ->and($error->getError()->payment_intent->status)->toBe('requires_payment_method')
        ->and(stripe()->charges->retrieve($error->getError()->charge)->failure_code)->toBe('expired_card');
})->with([true, false]);

it('declines an expired card only after authentication', function (): void {
    expiresThisMonth($this->card);
    $this->fake->timePasses('32 days');
    $options = ['payment_method' => $this->card, 'customer' => $this->customer, 'confirm' => true, 'return_url' => 'https://shop.test', 'payment_method_options' => ['card' => ['request_three_d_secure' => 'any']]];
    $payment = stripe()->paymentIntents->create($options + ['amount' => 1000, 'currency' => 'gbp']);
    $setup = stripe()->setupIntents->create($options);
    expect([$payment->status, $setup->status])->toBe(['requires_action', 'requires_action']);

    $this->fake->browser($payment->id)->completesAuthentication();
    $this->fake->browserSetup($setup->id)->completesAuthentication();

    expect(stripe()->paymentIntents->retrieve($payment->id)->last_payment_error->code)->toBe('expired_card')
        ->and(stripe()->setupIntents->retrieve($setup->id)->last_setup_error->code)->toBe('expired_card');
});

it('does not set up an expired card, but starts the trial of a subscription with it', function (): void {
    expiresThisMonth($this->card);
    $this->fake->timePasses('32 days');

    $error = thrownBy(fn () => stripe()->setupIntents->create(['customer' => $this->customer, 'payment_method' => $this->card, 'confirm' => true, 'return_url' => 'https://shop.test']));
    $subscription = subscribe(null, ['customer' => $this->customer, 'default_payment_method' => $this->card, 'trial_period_days' => 3, 'expand' => ['pending_setup_intent']]);

    expect($error->getStripeCode())->toBe('expired_card')
        ->and($subscription->status)->toBe('trialing')
        ->and($subscription->pending_setup_intent->status)->toBe('requires_payment_method')
        ->and($subscription->pending_setup_intent->last_setup_error->code)->toBe('expired_card');
});

it('renews a subscription until its card expires, unless the bank sends a new one', function (bool $isRenewed, string $status): void {
    expiresThisMonth($this->card);
    $subscription = subscribe(null, ['customer' => $this->customer, 'default_payment_method' => $this->card]);
    $isRenewed && $this->fake->renewCard($this->card, expMonth: 12, expYear: (int) gmdate('Y') + 3);

    $this->fake->timePasses('32 days');

    expect(again($subscription)->status)->toBe($status);
})->with([[false, 'past_due'], [true, 'active']]);

it('does not count the time of a single subscription or a test clock for the expiry date', function (): void {
    expiresThisMonth($this->card);
    $subscription = subscribe(null, ['customer' => $this->customer, 'default_payment_method' => $this->card]);

    $this->fake->subscription($subscription->id)->renews();
    $this->fake->subscription($subscription->id)->renews();

    expect(again($subscription)->status)->toBe('active')
        ->and($this->fake->timesCaptured())->toBe(3);
});

it('declines a card as expired when the test says so', function (): void {
    $this->fake->nextConfirmation()->declines('expired_card');

    $error = thrownBy(fn () => stripe()->paymentIntents->create(confirmed($this->card, ['customer' => $this->customer, 'off_session' => true])));

    expect($error->getStripeCode())->toBe('expired_card')
        ->and($this->fake->timesCaptured())->toBe(0);
});

// https://docs.stripe.com/payments/3d-secure/authentication-flow#manual-three-ds
it('asks for 3D Secure when the application wants it', function (string $kind): void {
    $payment = payWith($this->customer, $this->card, ['request_three_d_secure' => $kind]);
    expect($payment->status)->toBe('requires_action');

    $this->fake->browser($payment->id)->completesAuthentication();

    $payment = stripe()->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]);
    expect($payment->status)->toBe('succeeded')
        ->and($payment->latest_charge->payment_method_details->card->three_d_secure->result)->toBe('attempt_acknowledged')
        ->and(thrownBy(fn () => payWith($this->customer, $this->card, ['request_three_d_secure' => $kind], ['off_session' => true]))->getStripeCode())->toBe('authentication_required');
})->with(['any', 'challenge']);

it('declines a card after the 3D Secure that the application wants', function (): void {
    $payment = payWith($this->customer, 'pm_card_visa_chargeDeclinedInsufficientFunds', ['request_three_d_secure' => 'any']);

    $this->fake->browser($payment->id)->completesAuthentication();

    expect(stripe()->paymentIntents->retrieve($payment->id)->last_payment_error->decline_code)->toBe('insufficient_funds');
});

it('leaves out 3D Secure for a card that does not know it, and once the application stops asking', function (): void {
    $payment = payWith($this->customer, $this->card, ['request_three_d_secure' => 'any']);
    $confirmed = stripe()->paymentIntents->confirm($payment->id, ['return_url' => 'https://shop.test', 'payment_method_options' => ['card' => ['request_three_d_secure' => 'automatic']]]);

    expect($confirmed->status)->toBe('succeeded')
        ->and(payWith($this->customer, 'pm_card_amex_threeDSecureNotSupported', ['request_three_d_secure' => 'any'])->status)->toBe('succeeded');
});

it('sets up a card with 3D Secure', function (string $card, string $status): void {
    $setup = stripe()->setupIntents->create(['customer' => $this->customer, 'payment_method' => $card, 'confirm' => true, 'return_url' => 'https://shop.test', 'payment_method_options' => ['card' => ['request_three_d_secure' => 'any']]]);
    expect($setup->status)->toBe('requires_action');

    $this->fake->browserSetup($setup->id)->completesAuthentication();

    expect(stripe()->setupIntents->retrieve($setup->id)->status)->toBe($status);
})->with([['pm_card_visa', 'succeeded'], ['pm_card_visa_chargeDeclined', 'requires_payment_method']]);

it('saves a card as its own option says', function (string $own, ?string $usage, bool $isSaved): void {
    $payment = payWith($this->customer, 'pm_card_visa', ['setup_future_usage' => $own], $usage === null ? [] : ['setup_future_usage' => $usage]);

    expect(stripe()->paymentMethods->retrieve($payment->payment_method)->customer)->toBe($isSaved ? $this->customer : null)
        ->and($payment->setup_future_usage)->toBe($usage)
        ->and($payment->payment_method_options->card->setup_future_usage)->toBe($own);
})->with([['off_session', null, true], ['on_session', 'off_session', true], ['none', 'off_session', false]]);

it('needs off_session=true and a confirmation to say how a saved card is used', function (array $extra): void {
    $error = thrownBy(fn () => payWith($this->customer, $this->card, ['stored_credential_usage' => 'recurring'], $extra));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and(payWith($this->customer, $this->card, ['stored_credential_usage' => 'recurring'], ['off_session' => true])->status)->toBe('succeeded');
})->with([[[]], [['off_session' => 'recurring']], [['confirm' => false]]]);

it('charges the network that the application chose', function (): void {
    $network = fn (array $card): string => stripe()->charges->retrieve(payWith($this->customer, 'pm_card_visa_cartesBancaires', $card, ['currency' => 'eur'])->latest_charge)->payment_method_details->card->network;

    expect($network([]))->toBe('cartes_bancaires')
        ->and($network(['network' => 'visa']))->toBe('visa')
        ->and(thrownBy(fn () => payWith($this->customer, 'pm_card_visa', ['network' => 'mastercard'])))->toBeInstanceOf(InvalidRequestException::class);
});

it('asks for 3D Secure for a subscription, which fails when it renews', function (): void {
    $asks = ['payment_method_options' => ['card' => ['request_three_d_secure' => 'any']]];
    $first = subscribe(null, ['customer' => $this->customer, 'default_payment_method' => $this->card, 'payment_settings' => $asks]);
    $trial = subscribe(null, ['customer' => $this->customer, 'default_payment_method' => $this->card, 'payment_settings' => $asks, 'trial_period_days' => 5, 'expand' => ['pending_setup_intent']]);
    $other = subscribe(null, ['customer' => $this->customer, 'default_payment_method' => $this->card]);
    stripe()->subscriptions->update($other->id, ['payment_settings' => $asks]);
    $this->fake->subscription($other->id)->renews();

    expect($first->status)->toBe('incomplete')
        ->and($trial->pending_setup_intent->status)->toBe('requires_action')
        ->and(again($other)->status)->toBe('past_due');
});

it('saves the card of a Checkout Session for later', function (array $extra, string $redisplay, bool $isSaved): void {
    $session = stripe()->checkout->sessions->create($extra + ['customer' => $this->customer, 'success_url' => 'https://shop.test'] + ($extra['mode'] === 'setup' ? ['currency' => 'gbp'] : ['line_items' => [['price_data' => ['currency' => 'gbp', 'unit_amount' => 1000, 'product_data' => ['name' => 'Mug']], 'quantity' => 1]]]));

    $this->fake->checkout($session->id)->completes();

    $done = stripe()->checkout->sessions->retrieve($session->id, ['expand' => ['payment_intent.payment_method', 'setup_intent.payment_method']]);
    $card = ($done->payment_intent ?? $done->setup_intent)->payment_method;
    expect($card->allow_redisplay ?? null)->toBe(Version::isBefore('2024-04-10') ? null : $redisplay)
        ->and($card->customer)->toBe($isSaved ? $this->customer : null);
})->with([
    'not at all' => [['mode' => 'payment'], 'limited', false],
    'by the option of the card' => [['mode' => 'payment', 'payment_method_options' => ['card' => ['setup_future_usage' => 'off_session']]], 'limited', true],
    'by a setup' => [['mode' => 'setup'], 'always', true],
]);

it('asks for 3D Secure on the page of Checkout', function (string $card, bool $isAsked): void {
    $session = session(['payment_method_options' => ['card' => ['request_three_d_secure' => 'any']]]);
    $page = $this->fake->pages()->at("/c/pay/{$session->id}");
    $form = ['way' => 'card', 'number' => $card === 'pm_card_visa' ? '4242424242424242' : '4000000000003055', 'expiry' => '12/34', 'cvc' => '123', 'name' => 'Sam', 'email' => 'sam@example.com', 'address' => ['country' => 'IE']];

    $page('POST', [], ['do' => 'pay'] + $form);
    expect(stripe()->checkout->sessions->retrieve($session->id)->status)->toBe($isAsked ? 'open' : 'complete');
    if ($isAsked) {
        $page('POST', [], ['do' => 'approve', 'method' => $card] + $form);
    }

    $charge = stripe()->checkout->sessions->retrieve($session->id, ['expand' => ['payment_intent.latest_charge']])->payment_intent->latest_charge;
    expect($charge->payment_method_details->card->three_d_secure->result)->toBe($isAsked ? 'authenticated' : 'attempt_acknowledged');
})->with([['pm_card_visa', false], ['pm_card_threeDSecureOptional', true]]);

it('refuses options for a card that Checkout does not take', function (string $mode, array $card, ?string $param): void {
    $error = thrownBy(fn () => stripe()->checkout->sessions->create(['mode' => $mode, 'currency' => 'gbp', 'success_url' => 'https://shop.test', 'payment_method_options' => ['card' => $card]] + ($mode === 'setup' ? [] : ['line_items' => [['price' => monthly(), 'quantity' => 1]]])));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getError()->param)->toBe($param);
})->with([
    ['setup', ['setup_future_usage' => 'off_session'], null],
    ['subscription', ['setup_future_usage' => 'off_session'], null],
    ['subscription', ['request_three_d_secure' => 'always'], 'payment_method_options[card][request_three_d_secure]'],
    ['setup', ['setup_credential_usage' => 'recurring'], 'payment_method_options[card][setup_credential_usage]'],
]);

// https://docs.stripe.com/india-recurring-payments
it('refuses to charge a card from India without the customer', function (string $kind): void {
    $card = savedCard($this->customer, 'pm_card_in');

    $error = thrownBy(fn () => stripe()->paymentIntents->create(confirmed($card, ['customer' => $this->customer, 'off_session' => $kind])));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getError()->payment_intent->status)->toBe('requires_confirmation');
})->with(['true', 'recurring']);

it('declines a card from India that is charged once without the customer', function (): void {
    $card = savedCard($this->customer, 'pm_card_in');

    $error = thrownBy(fn () => stripe()->paymentIntents->create(confirmed($card, ['customer' => $this->customer, 'off_session' => 'one_off'])));

    expect($error)->toBeInstanceOf(CardException::class)
        ->and($error->getDeclineCode())->toBe('authentication_required');
});

it('takes a mandate for a card from India once', function (): void {
    $agrees = fn (string $reference): array => ['mandate_options' => [
        'amount' => 5000, 'amount_type' => 'maximum', 'interval' => 'month', 'interval_count' => 1, 'reference' => $reference, 'start_date' => time(), 'supported_types' => ['india'],
    ]];
    $payment = payWith($this->customer, 'pm_card_in', $agrees('tea'), ['setup_future_usage' => 'off_session', 'return_url' => 'https://example.com']);
    $this->fake->browser($payment->id)->completesAuthentication();
    $paid = stripe()->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]);
    $mandate = $paid->latest_charge->payment_method_details->card->mandate;

    expect(stripe()->mandates->retrieve($mandate)->status)->toBe('pending')
        ->and(thrownBy(fn () => stripe()->paymentIntents->create(confirmed($paid->payment_method, ['customer' => $this->customer, 'mandate' => $mandate, 'off_session' => true])))->getStripeCode())->toBe('payment_intent_mandate_invalid')
        ->and(thrownBy(fn () => payWith($this->customer, 'pm_card_visa', $agrees('tea')))->getStripeCode())->toBe('resource_already_exists')
        ->and(payWith($this->customer, 'pm_card_visa', $agrees('coffee'))->status)->toBe('succeeded');
});

it('waits for the customer at every renewal with a card from India', function (): void {
    $card = savedCard($this->customer, 'pm_card_in');
    $price = stripe()->prices->create(['currency' => 'inr', 'unit_amount' => 50000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Tea']])->id;
    $subscription = stripe()->subscriptions->create(['customer' => $this->customer, 'default_payment_method' => $card, 'items' => [['price' => $price]]]);
    $payment = fn (): PaymentIntent => stripe()->paymentIntents->all(['customer' => $this->customer, 'limit' => 1])->data[0];
    $status = fn (): string => stripe()->subscriptions->retrieve($subscription->id)->status;

    expect($subscription->status)->toBe('incomplete')
        ->and($subscription->payment_settings->payment_method_options->card->mandate_options->toArray())->toBe(['amount' => 50000, 'amount_type' => 'maximum', 'description' => 'Tea']);

    $this->fake->browser($payment()->id)->completesAuthentication();
    expect($status())->toBe('active');

    $this->fake->subscription($subscription->id)->renews();
    expect($status())->toBe('past_due')
        ->and($payment()->status)->toBe('requires_action');

    $this->fake->browser($payment()->id)->completesAuthentication();
    expect($status())->toBe('active');
});

it('shows on the charge how the card is used', function (): void {
    onlySince('2026-10-28.endive');
    $payment = payWith($this->customer, $this->card, ['stored_credential_usage' => 'unscheduled'], ['off_session' => 'true', 'expand' => ['latest_charge']]);
    $saved = payWith($this->customer, $this->card, ['setup_credential_usage' => 'recurring'], ['setup_future_usage' => 'off_session', 'expand' => ['latest_charge']]);

    expect($payment->latest_charge->payment_method_details->card->toArray())->toMatchArray(['stored_credential_usage' => 'unscheduled'])
        ->and($saved->latest_charge->payment_method_details->card->toArray())->toMatchArray(['setup_credential_usage' => 'recurring']);
});
