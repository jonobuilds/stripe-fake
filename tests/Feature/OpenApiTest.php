<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\ApiVersion;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\OpenApi;
use Stripe\Exception\ApiErrorException;

/** @return array<string, array{string, callable(): mixed}> */
function responses(): array
{
    $new = fn (array $extra = []) => stripe()->paymentIntents->create($extra + ['amount' => 10000, 'currency' => 'gbp']);
    $setup = ['confirm' => true, 'payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test'];

    return [
        'created' => ['payment_intent', fn () => $new(['description' => 'Mug', 'metadata' => ['order' => '7'], 'transfer_group' => 'g', 'receipt_email' => 'a@b.test'])],
        'needs confirming' => ['payment_intent', fn () => $new(['payment_method' => 'pm_card_visa'])],
        'paid' => ['payment_intent', fn () => $new(confirmed())],
        'authorised' => ['payment_intent', fn () => $new(confirmed(extra: ['capture_method' => 'manual']))],
        'needs authentication, with redirect' => ['payment_intent', fn () => $new(confirmed('pm_card_authenticationRequired', ['return_url' => 'https://shop.test']))],
        'needs authentication, without redirect' => ['payment_intent', fn () => $new(confirmed('pm_card_authenticationRequired'))],
        'declined' => ['error', fn () => $new(confirmed('pm_card_visa_chargeDeclined'))],
        'looked up after a decline' => ['payment_intent', function () use ($new) {
            $error = thrownBy(fn () => $new(confirmed('pm_card_visa_chargeDeclined')));

            return stripe()->paymentIntents->retrieve($error->getError()->payment_intent->id);
        }],
        'captured in part' => ['payment_intent', fn () => stripe()->paymentIntents->capture(authorised(), ['amount_to_capture' => 1])],
        'captured too much' => ['error', fn () => stripe()->paymentIntents->capture(authorised(), ['amount_to_capture' => 10001])],
        'capture refused' => ['error', function () {
            test()->fake->nextCapture()->isRejected();

            return stripe()->paymentIntents->capture(authorised());
        }],
        'updated' => ['payment_intent', fn () => stripe()->paymentIntents->update($new()->id, ['amount' => 5, 'receipt_email' => ''])],
        'canceled' => ['payment_intent', fn () => stripe()->paymentIntents->cancel($new()->id, ['cancellation_reason' => 'duplicate'])],
        'processing' => ['payment_intent', function () use ($new) {
            test()->fake->nextConfirmation()->staysProcessing();

            return $new(confirmed());
        }],
        'failed to settle' => ['payment_intent', function () use ($new) {
            test()->fake->nextConfirmation()->staysProcessing();
            $id = $new(confirmed())->id;
            test()->fake->lastPayment()->failsToSettle();

            return stripe()->paymentIntents->retrieve($id);
        }],
        'failed authentication' => ['payment_intent', function () use ($new) {
            $id = $new()->id;
            test()->fake->browser($id)->leaves();
            test()->fake->browser($id)->failsAuthentication();

            return stripe()->paymentIntents->retrieve($id);
        }],
        'refund' => ['refund', fn () => stripe()->refunds->create(['payment_intent' => paid(), 'reason' => 'duplicate', 'metadata' => ['a' => 'b']])],
        'pending refund' => ['refund', fn () => stripe()->refunds->create(['payment_intent' => paid('pm_card_pendingRefund')])],
        'failed refund' => ['refund', function () {
            $id = stripe()->refunds->create(['payment_intent' => paid()])->id;
            test()->fake->lastRefund()->fails();

            return stripe()->refunds->retrieve($id);
        }],
        'refunded too much' => ['error', fn () => stripe()->refunds->create(['payment_intent' => paid(), 'amount' => 10001])],
        'customer' => ['customer', fn () => stripe()->customers->create(['email' => 'a@b.test', 'address' => ['city' => 'Leeds'], 'metadata' => ['a' => 'b'], 'payment_method' => 'pm_card_visa'])],
        'deleted customer' => ['deleted_customer', fn () => stripe()->customers->delete(customer())],
        'attached card' => ['payment_method', fn () => stripe()->paymentMethods->attach('pm_card_amex', ['customer' => customer()])],
        'detached card' => ['payment_method', fn () => stripe()->paymentMethods->detach(savedCard(customer()))],
        'card that cannot be attached' => ['error', fn () => stripe()->paymentMethods->attach('pm_card_visa_chargeDeclined', ['customer' => customer()])],
        'card of another customer' => ['error', fn () => $new(confirmed(savedCard(customer()), ['customer' => customer()]))],
        'payment with a customer' => ['payment_intent', fn () => $new(confirmed(extra: ['customer' => customer(), 'setup_future_usage' => 'off_session']))],
        'setup' => ['setup_intent', fn () => stripe()->setupIntents->create(['customer' => customer(), 'description' => 'Card'])],
        'finished setup' => ['setup_intent', fn () => stripe()->setupIntents->create($setup)],
        'setup needs authentication' => ['setup_intent', fn () => stripe()->setupIntents->create(['payment_method' => 'pm_card_authenticationRequired'] + $setup)],
        'declined setup' => ['error', fn () => stripe()->setupIntents->create(['payment_method' => 'pm_card_visa_chargeDeclined'] + $setup)],
        'failed setup' => ['setup_intent', function () {
            $id = stripe()->setupIntents->create()->id;
            test()->fake->browserSetup($id)->leaves();
            test()->fake->browserSetup($id)->failsAuthentication();

            return stripe()->setupIntents->retrieve($id);
        }],
        'missing parameter' => ['error', fn () => stripe()->paymentIntents->create(['amount' => 1])],
        'not found' => ['error', fn () => stripe()->paymentIntents->retrieve('pi_nope')],
    ];
}

function rawBody(callable $call): string
{
    try {
        return $call()->getLastResponse()->body;
    } catch (ApiErrorException $e) {
        return (string) $e->getHttpBody();
    }
}

it('answers in the shape that the OpenAPI specification gives', function (string $name) {
    $this->fake = StripeFake::install();
    [$schema, $call] = responses()[$name];

    expect(OpenApi::differences(rawBody($call), $schema))->toBe([]);
})->with(fn () => array_keys(responses()));

it('would notice a response with the wrong shape', function (callable $damage, string $noticed) {
    StripeFake::install();
    $body = json_decode(rawBody(fn () => stripe()->paymentIntents->create(confirmed())), true);

    expect(OpenApi::differences(json_encode($damage($body)), 'payment_intent'))
        ->toHaveCount(1)->{0}->toContain($noticed);
})->with([
    'missing field' => [fn (array $body) => array_diff_key($body, ['status' => 1]), 'status'],
    'wrong type' => [fn (array $body) => ['created' => 'yesterday'] + $body, 'created'],
    'unknown status' => [fn (array $body) => ['status' => 'paid'] + $body, 'status'],
    'invented field' => [fn (array $body) => ['paid' => true] + $body, 'payment_intent.paid is not in the specification'],
]);

it('knows the parameters of every API version it supports', function (ApiVersion $version) {
    foreach (OpenApi::parameters($version->value) as $endpoint => $expected) {
        $known = $version->parameters($endpoint);
        sort($known);
        expect($known)->toBe($expected);
    }
})->with(ApiVersion::cases());
