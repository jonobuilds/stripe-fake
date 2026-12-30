<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

// https://docs.stripe.com/payments/paymentintents/lifecycle
it('follows the documented statuses before a payment is attempted', function () {
    $empty = stripe()->paymentIntents->create(['amount' => 10000, 'currency' => 'gbp']);
    $ready = stripe()->paymentIntents->create(['amount' => 10000, 'currency' => 'gbp', 'payment_method' => 'pm_card_visa']);

    expect($empty->status)->toBe('requires_payment_method')
        ->and($empty->latest_charge)->toBeNull()
        ->and($ready->status)->toBe('requires_confirmation')
        ->and($ready->payment_method)->toStartWith('pm_')->not->toBe('pm_card_visa')
        ->and(stripe()->paymentIntents->retrieve($ready->id)->toArray())->toBe($ready->toArray());
});

it('takes the money at once when it confirms with automatic capture', function () {
    $payment = stripe()->paymentIntents->create(confirmed());

    expect($payment->status)->toBe('succeeded')
        ->and($payment->amount_received)->toBe(10000)
        ->and($payment->amount_capturable)->toBe(0)
        ->and($payment->latest_charge)->toStartWith('ch_')
        ->and(stripe()->paymentIntents->retrieve($payment->id)->toArray())->toBe($payment->toArray());
});

it('only holds the money when it confirms with manual capture', function () {
    $payment = stripe()->paymentIntents->create(['amount' => 10000, 'currency' => 'gbp', 'capture_method' => 'manual']);
    $payment = stripe()->paymentIntents->confirm($payment->id, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test/done']);

    expect($payment->status)->toBe('requires_capture')
        ->and($payment->amount_capturable)->toBe(10000)
        ->and($payment->amount_received)->toBe(0);
});

// https://docs.stripe.com/changelog/2024-04-10/automatic-sync-default-paymentintents
it('uses the default capture method of the API version in use', function () {
    expect(stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp'])->capture_method)
        ->toBe(Version::isBefore('2024-04-10') ? 'automatic' : 'automatic_async');
});

// https://docs.stripe.com/payments/3d-secure/authentication-flow A failed confirmation is a 402 and leaves requires_payment_method.
it('declines the next confirmation with a real CardException', function () {
    $this->fake->nextConfirmation()->declines('insufficient_funds');
    $id = stripe()->paymentIntents->create(['amount' => 10000, 'currency' => 'gbp'])->id;

    $error = thrownBy(fn () => stripe()->paymentIntents->confirm($id, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test/done']));
    $later = stripe()->paymentIntents->retrieve($id);

    expect($error)->toBeInstanceOf(CardException::class)
        ->and($error->getHttpStatus())->toBe(402)
        ->and($error->getStripeCode())->toBe('card_declined')
        ->and($error->getDeclineCode())->toBe('insufficient_funds')
        ->and($error->getRequestId())->toStartWith('req_')
        ->and($error->getError()->payment_intent->id)->toBe($id)
        ->and($error->getError()->payment_intent->status)->toBe('requires_payment_method')
        ->and($later->status)->toBe('requires_payment_method')
        ->and($later->amount_received)->toBe(0)
        ->and($later->last_payment_error->decline_code)->toBe('insufficient_funds')
        ->and($later->latest_charge)->toBe($error->getError()->charge);
});

it('keeps a payment that was declined while being created, so it can be tried again', function () {
    $this->fake->nextConfirmation()->declines();

    $error = thrownBy(fn () => stripe()->paymentIntents->create(confirmed()));
    $paid = stripe()->paymentIntents->confirm($error->getError()->payment_intent->id, ['payment_method' => 'pm_card_visa']);

    expect($error->getDeclineCode())->toBe('generic_decline')
        ->and($paid->status)->toBe('succeeded')
        ->and($paid->last_payment_error)->toBeNull();
});

// The exact words, checked in Stripe test mode on 2026-12-28 with 2023-08-16 and 2026-12-16.endive. An application may show them to the customer.
it('declines a card in the words of Stripe', function (string $card, string $message, string $ofTheBank) {
    $error = thrownBy(fn () => stripe()->paymentIntents->create(confirmed($card)));
    $payment = stripe()->paymentIntents->retrieve($error->getError()->payment_intent->id, ['expand' => ['latest_charge']]);

    expect($error->getError()->message)->toBe($message)
        ->and($payment->last_payment_error->message)->toBe($message)
        ->and($payment->latest_charge->failure_message)->toBe($message)
        ->and($payment->latest_charge->outcome->seller_message)->toBe($ofTheBank);
})->with([
    ['pm_card_visa_chargeDeclined', 'Your card was declined.', 'The bank did not return any further details with this decline.'],
    ['pm_card_visa_chargeDeclinedInsufficientFunds', 'Your card has insufficient funds. Use a different payment method to complete this purchase.', 'The bank returned the decline code `insufficient_funds`.'],
    ['pm_card_visa_chargeDeclinedLostCard', 'Your card was declined.', 'The bank returned the decline code `lost_card`.'],
    ['pm_card_visa_chargeDeclinedStolenCard', 'Your card was declined.', 'The bank returned the decline code `stolen_card`.'],
    ['pm_card_visa_chargeDeclinedVelocityLimitExceeded', "Your card's balance, credit limit, or transaction amount limit was exceeded. Contact your card issuer.", 'The bank returned the decline code `card_velocity_exceeded`.'],
    ['pm_card_chargeDeclinedExpiredCard', 'Your card has expired.', 'The bank returned the decline code `expired_card`.'],
    ['pm_card_chargeDeclinedIncorrectCvc', "Your card's security code is incorrect.", 'The bank returned the decline code `incorrect_cvc`.'],
    ['pm_card_chargeDeclinedProcessingError', "The card couldn't be processed. Try the payment again. If it still fails, contact your card issuer.", 'The bank returned the decline code `processing_error`.'],
]);

it('says in the words of Stripe that a payment off session needs authentication', function () {
    $error = thrownBy(fn () => stripe()->paymentIntents->create(confirmed('pm_card_authenticationRequired', ['off_session' => true])));

    expect($error->getError()->message)->toBe('This payment requires authentication. If the customer is off session, ask them to return to your application and complete the payment.');
});

it('refuses to save a card in the words of Stripe', function () {
    expect(thrownBy(fn () => stripe()->paymentMethods->attach('pm_card_visa_chargeDeclinedInsufficientFunds', ['customer' => customer()]))->getError()->message)
        ->toBe('Your card has insufficient funds. Use a different payment method to complete this purchase.')
        ->and(thrownBy(fn () => stripe()->setupIntents->create(['confirm' => true, 'payment_method' => 'pm_card_chargeDeclinedProcessingError', 'return_url' => 'https://shop.test']))->getError()->message)
        ->toBe("The card couldn't be processed. Try the payment again. If it still fails, contact your card issuer.");
});

// https://docs.stripe.com/testing#declined-payments
it('declines the same test cards as Stripe', function (string $card, string $code, string $declineCode, ?string $param = null) {
    $error = thrownBy(fn () => stripe()->paymentIntents->create(confirmed($card)));

    expect($error)->toBeInstanceOf(CardException::class)
        ->and($error->getStripeCode())->toBe($code)
        ->and($error->getDeclineCode())->toBe($declineCode)
        ->and($error->getError()->param)->toBe($param);
})->with([
    ['pm_card_visa_chargeDeclined', 'card_declined', 'generic_decline'],
    ['pm_card_visa_chargeDeclinedInsufficientFunds', 'card_declined', 'insufficient_funds'],
    ['pm_card_visa_chargeDeclinedLostCard', 'card_declined', 'lost_card'],
    ['pm_card_visa_chargeDeclinedStolenCard', 'card_declined', 'stolen_card'],
    ['pm_card_visa_chargeDeclinedVelocityLimitExceeded', 'card_declined', 'card_velocity_exceeded'],
    ['pm_card_chargeDeclinedExpiredCard', 'expired_card', 'expired_card', 'exp_month'],
    ['pm_card_chargeDeclinedIncorrectCvc', 'incorrect_cvc', 'incorrect_cvc', 'cvc'],
    ['pm_card_chargeDeclinedProcessingError', 'processing_error', 'processing_error'],
]);

// https://docs.stripe.com/payments/3d-secure/authentication-flow
it('asks for authentication with a 200, not an exception', function () {
    $this->fake->nextConfirmation()->requiresAction();

    $payment = stripe()->paymentIntents->create(confirmed(extra: ['return_url' => 'https://shop.test/done']));

    expect($payment->getLastResponse()->code)->toBe(200)
        ->and($payment->status)->toBe('requires_action')
        ->and($payment->amount_received)->toBe(0)
        ->and($payment->next_action->type)->toBe('redirect_to_url')
        ->and($payment->next_action->redirect_to_url->return_url)->toBe('https://shop.test/done')
        ->and(stripe()->paymentIntents->retrieve($payment->id)->status)->toBe('requires_action');
});

// https://docs.stripe.com/testing#regulatory-cards
it('asks for authentication for the test cards that need it', function (string $card) {
    expect(stripe()->paymentIntents->create(confirmed($card))->status)->toBe('requires_action');
})->with(['pm_card_authenticationRequired', 'pm_card_threeDSecure2Required']);

// https://docs.stripe.com/payments/save-and-reuse An off-session attempt that needs authentication fails with a 402.
it('declines instead of asking for authentication when the customer is off session', function () {
    $error = thrownBy(fn () => stripe()->paymentIntents->create(confirmed('pm_card_authenticationRequired', ['off_session' => true])));

    expect($error)->toBeInstanceOf(CardException::class)
        ->and($error->getStripeCode())->toBe('authentication_required')
        ->and($error->getDeclineCode())->toBe('authentication_required')
        ->and($error->getError()->payment_intent->latest_charge)->toBeNull()
        ->and($error->getError()->payment_intent->status)->toBe('requires_payment_method');
});

// https://docs.stripe.com/changelog/2023-08-16/automatic-payment-methods
it('requires a return_url when automatic payment methods may redirect', function () {
    $params = ['amount' => 10000, 'currency' => 'gbp', 'confirm' => true, 'payment_method' => 'pm_card_visa'];

    $error = thrownBy(fn () => stripe()->paymentIntents->create($params));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getHttpStatus())->toBe(400)
        ->and($error->getMessage())->toContain('return_url')
        ->and(stripe()->paymentIntents->create($params + ['return_url' => 'https://shop.test/done'])->status)->toBe('succeeded')
        ->and(stripe()->paymentIntents->create($params + ['off_session' => true])->status)->toBe('succeeded');
});

// The codes come from Stripe test mode. The documentation gives only the rule.
it('accepts return_url and off_session on create only with confirm', function (string $name, mixed $value, ?string $code) {
    $error = thrownBy(fn () => stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp', $name => $value]));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getStripeCode())->toBe($code)
        ->and($error->getError()->param)->toBeNull();
})->with([['return_url', 'https://shop.test', 'payment_intent_invalid_parameter'], ['off_session', true, null]]);

// https://docs.stripe.com/changelog/endive/2026-09-30/removes-the-payment-method-types-parameter-from-payment-intents-and-setup-intents
it('accepts payment_method_types only on the API version that still has it', function () {
    $params = ['amount' => 10000, 'currency' => 'gbp', 'confirm' => true, 'payment_method' => 'pm_card_visa', 'payment_method_types' => ['card']];

    if (Version::isBefore('2026-09-30.endive')) {
        $payment = stripe()->paymentIntents->create($params);
        expect($payment->status)->toBe('succeeded')->and($payment->automatic_payment_methods)->toBeNull();

        return;
    }

    $error = thrownBy(fn () => stripe()->paymentIntents->create($params));
    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getHttpStatus())->toBe(400)
        // The changelog promises the code payment_method_types_no_longer_supported. Stripe test mode sent none.
        ->and($error->getStripeCode())->toBeNull();
});

// https://docs.stripe.com/error-codes#payment-intent-unexpected-state
it('will not confirm a payment that is already paid or has no payment method', function () {
    $paid = stripe()->paymentIntents->create(confirmed())->id;
    $empty = stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp'])->id;

    foreach ([$paid, $empty] as $id) {
        $error = thrownBy(fn () => stripe()->paymentIntents->confirm($id, ['return_url' => 'https://shop.test/done']));
        expect($error)->toBeInstanceOf(InvalidRequestException::class)
            ->and($error->getStripeCode())->toBe('payment_intent_unexpected_state');
    }
    expect(stripe()->paymentIntents->retrieve($paid)->amount_received)->toBe(10000);
});

it('rejects a payment method that does not exist', function () {
    $error = thrownBy(fn () => stripe()->paymentIntents->create(confirmed('pm_123')));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getStripeCode())->toBe('resource_missing')
        ->and($error->getError()->param)->toBe('payment_method');
});

it('cannot use a payment method for another payment without a customer', function () {
    $first = stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp', 'payment_method' => 'pm_card_visa']);
    $same = stripe()->paymentIntents->confirm($first->id, ['payment_method' => $first->payment_method, 'return_url' => 'https://shop.test/done']);

    $error = thrownBy(fn () => stripe()->paymentIntents->create(confirmed($first->payment_method)));

    expect($same->status)->toBe('succeeded')
        ->and($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and(StripeFake::finish())->toBe([]);
});

it('refuses a value of allow_redirects that does not exist', function () {
    $params = ['amount' => 100, 'currency' => 'gbp', 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'nevr']];

    expect(refusal(fn () => stripe()->paymentIntents->create($params)))->toBe([400, null, 'automatic_payment_methods[allow_redirects]']);
});

it('refuses a card that does not exist, and names the test cards', function () {
    $error = thrownBy(fn () => stripe()->paymentIntents->create(confirmed('pm_card_visa_debit_unknownThing')));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getStripeCode())->toBe('resource_missing')
        ->and($error->getMessage())->toContain('pm_card_visa');
});

// https://docs.stripe.com/error-codes and https://docs.stripe.com/currencies#minor-units
it('rejects bad parameters with the documented code', function (array $params, string $code, string $param) {
    $error = thrownBy(fn () => stripe()->paymentIntents->create($params));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getHttpStatus())->toBe(400)
        ->and($error->getStripeCode())->toBe($code)
        ->and($error->getError()->param)->toBe($param);
})->with([
    'no amount' => [['currency' => 'gbp'], 'parameter_missing', 'amount'],
    'no currency' => [['amount' => 100], 'parameter_missing', 'currency'],
    'pounds instead of pence' => [['amount' => 10.50, 'currency' => 'gbp'], 'parameter_invalid_integer', 'amount'],
    'zero' => [['amount' => 0, 'currency' => 'gbp'], 'parameter_invalid_integer', 'amount'],
    'negative' => [['amount' => -5, 'currency' => 'gbp'], 'parameter_invalid_integer', 'amount'],
    'misspelt parameter' => [['amount' => 100, 'currency' => 'gbp', 'recipt_email' => 'a@b.test'], 'parameter_unknown', 'recipt_email'],
]);

it('uses planned outcomes in order, one confirmation each', function () {
    $this->fake->nextConfirmation()->declines('lost_card');
    $this->fake->nextConfirmation()->requiresAction();

    expect(thrownBy(fn () => stripe()->paymentIntents->create(confirmed()))->getDeclineCode())->toBe('lost_card')
        ->and(stripe()->paymentIntents->create(confirmed())->status)->toBe('requires_action')
        ->and(stripe()->paymentIntents->create(confirmed())->status)->toBe('succeeded')
        ->and(StripeFake::finish())->toBe([]);
});

it('reports a planned outcome that was never used', function () {
    $this->fake->nextConfirmation()->declines('lost_card');
    stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp']);

    expect(StripeFake::finish())->toHaveCount(1)->{0}->toContain("nextConfirmation()->declines('lost_card')");
});

it('refuses a decline code that Stripe does not document', function () {
    expect(fn () => $this->fake->nextConfirmation()->declines('insuficient_funds'))
        ->toThrow(StripeFakeException::class, 'insuficient_funds');
});

// Stripe test mode, checked on 2026-12-28.
it('changes nothing when a payment that waits for authentication is confirmed again', function () {
    $payment = stripe()->paymentIntents->create(confirmed('pm_card_authenticationRequired'));
    $this->fake->nextConfirmation()->declines();

    expect(stripe()->paymentIntents->confirm($payment->id)->toArray())->toBe($payment->toArray())
        ->and(StripeFake::finish())->toHaveCount(1)->{0}->toContain('never used');
});

it('keeps waiting for the customer when that second confirmation changes something', function (array $change, int $times) {
    $id = stripe()->paymentIntents->create(confirmed('pm_card_authenticationRequired'))->id;

    expect(stripe()->paymentIntents->confirm($id, $change)->status)->toBe('requires_action')
        ->and(array_count_values(eventTypes())['payment_intent.requires_action'])->toBe($times);
})->with([
    'where the customer returns to, which Stripe announces' => [['return_url' => 'https://shop.test'], 2],
    'nothing of importance' => [['off_session' => false], 1],
    'saving the card, which Stripe announces' => [['setup_future_usage' => 'off_session', 'return_url' => 'https://shop.test'], 2],
]);

it('starts again with another card while the first one waits for authentication', function (string $card, string $status) {
    $payment = stripe()->paymentIntents->create(confirmed('pm_card_authenticationRequired'));

    try {
        stripe()->paymentIntents->confirm($payment->id, ['payment_method' => $card, 'return_url' => 'https://shop.test']);
    } catch (CardException) {
        // Only the one that is declined.
    }
    $after = stripe()->paymentIntents->retrieve($payment->id);

    expect($after->status)->toBe($status)
        ->and($after->payment_method)->not->toBe($payment->payment_method)
        ->and($after->next_action === null)->toBe($status !== 'requires_action');
})->with([
    ['pm_card_visa', 'succeeded'],
    ['pm_card_visa_chargeDeclined', 'requires_payment_method'],
    ['pm_card_authenticationRequired', 'requires_action'],
]);

it('forgets the last error once the payment waits for the customer or is cancelled', function (Closure $next) {
    $id = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp'])->id;
    thrownBy(fn () => stripe()->paymentIntents->confirm($id, ['payment_method' => 'pm_card_visa_chargeDeclined', 'return_url' => 'https://shop.test']));
    expect(stripe()->paymentIntents->retrieve($id)->last_payment_error->code)->toBe('card_declined');

    $next($id);

    expect(stripe()->paymentIntents->retrieve($id)->last_payment_error)->toBeNull();
})->with([
    'authentication' => fn (string $id) => stripe()->paymentIntents->confirm($id, ['payment_method' => 'pm_card_authenticationRequired', 'return_url' => 'https://shop.test']),
    'cancelled' => fn (string $id) => stripe()->paymentIntents->cancel($id),
]);

// Checked in Stripe test mode on 2026-12-30.
it('pays with another card while a payment with manual confirmation waits', function () {
    $id = stripe()->paymentIntents->create(confirmed('pm_card_authenticationRequired', ['confirmation_method' => 'manual', 'return_url' => 'https://shop.test']))->id;

    expect(stripe()->paymentIntents->confirm($id, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test'])->status)->toBe('succeeded');
});

// Stripe test mode, checked on 2026-12-30.
it('tells which payment method was refused, so that the customer can use it again', function () {
    $id = customer();
    $card = savedCard($id, 'pm_card_authenticationRequired');
    $error = thrownBy(fn () => stripe()->paymentIntents->create(confirmed($card, ['customer' => $id, 'off_session' => true])))->getError();
    $payment = stripe()->paymentIntents->retrieve($error->payment_intent->id);

    expect([$error->payment_method->id, $payment->last_payment_error->payment_method->id, $payment->payment_method])->toBe([$card, $card, null])
        ->and($payment->last_payment_error->payment_method_type)->toBe('card');
});

it('refuses automatic payment methods together with a confirmation method', function (string $method) {
    expect(fn () => stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp', 'confirmation_method' => $method, 'automatic_payment_methods' => ['enabled' => true]]))
        ->toThrow(InvalidRequestException::class, 'You may only specify one of these parameters: automatic_payment_methods, confirmation_method.');
})->with(['automatic', 'manual']);
