<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Server\Answer;
use JonoBuilds\StripeFake\Server\Request;
use JonoBuilds\StripeFake\Server\Server;
use JonoBuilds\StripeFake\TestBankAccounts;

/** What the server of the application asks, with its secret key. */
function askAsShop(Server $server, string $method, string $path, array $params = []): stdClass
{
    $answer = $server->answer(new Request($method, $path, ['authorization' => 'Bearer sk_test_pages', 'content-type' => 'application/x-www-form-urlencoded'], http_build_query($params)));
    expect($answer->status)->toBe(200, $answer->body);

    return json_decode($answer->body);
}

/** What the script of the page asks the server, without a secret key. */
function askAsPage(Server $server, array $asked): Answer
{
    return $server->answer(new Request('POST', '/_fake/elements', ['content-type' => 'text/plain', 'origin' => 'http://localhost:3000'], json_encode($asked + ['key' => 'pk_test_pages'])));
}

function pageGets(Server $server, array $asked): array
{
    return json_decode(askAsPage($server, $asked)->body, true);
}

function typedCard(string $number = '4242424242424242'): array
{
    return ['data' => ['type' => 'card', 'card' => ['number' => $number, 'exp_month' => 12, 'exp_year' => 2034, 'cvc' => '123']]];
}

function teaSession(Server $server, array $params = []): stdClass
{
    return askAsShop($server, 'POST', '/v1/checkout/sessions', $params + [
        'mode' => 'payment', 'ui_mode' => 'elements', 'return_url' => 'https://shop.example/thanks?session={CHECKOUT_SESSION_ID}',
        'line_items' => [['quantity' => 2, 'price_data' => ['currency' => 'gbp', 'unit_amount' => 1200, 'product_data' => ['name' => 'Tea']]]],
    ]);
}

it('serves the script at the addresses that Stripe uses', function (string $path, string $release) {
    $answer = (new Server)->answer(new Request('GET', $path, ['host' => '127.0.0.1:12111'], ''));

    expect($answer->status)->toBe(200)
        ->and($answer->headers['Content-Type'])->toStartWith('text/javascript')
        ->and($answer->body)->toContain($release, 'http://127.0.0.1:12111')
        ->not->toContain('__RELEASE__', '__SERVER__', '__COUNTRIES__');
})->with([['/v3', '3'], ['/v3/', '3'], ['/endive/stripe.js', '"endive"']]);

it('takes a card on a page of the application', function () {
    $server = new Server;
    $payment = askAsShop($server, 'POST', '/v1/payment_intents', ['amount' => 5000, 'currency' => 'usd']);

    $declined = pageGets($server, ['do' => 'confirm', 'secret' => $payment->client_secret] + typedCard('4000000000009995'));
    $paid = pageGets($server, ['do' => 'confirm', 'secret' => $payment->client_secret] + typedCard());

    expect($declined['error'])->toMatchArray(['code' => 'card_declined', 'decline_code' => 'insufficient_funds'])
        ->and($paid['paymentIntent'])->toMatchArray(['id' => $payment->id, 'status' => 'succeeded'])
        ->and(askAsShop($server, 'GET', "/v1/payment_intents/{$payment->id}")->amount_received)->toBe(5000);
});

it('asks the page to authenticate a card', function (string $answer, string $status) {
    $server = new Server;
    $payment = askAsShop($server, 'POST', '/v1/payment_intents', ['amount' => 5000, 'currency' => 'usd']);

    $waiting = pageGets($server, ['do' => 'confirm', 'secret' => $payment->client_secret] + typedCard('4000002760003184'));
    pageGets($server, ['do' => $answer, 'secret' => $payment->client_secret]);

    expect($waiting['paymentIntent']['status'])->toBe('requires_action')
        ->and($waiting['paymentIntent']['next_action']['type'])->toBe('use_stripe_sdk')
        ->and(askAsShop($server, 'GET', "/v1/payment_intents/{$payment->id}")->status)->toBe($status);
})->with([['approve', 'succeeded'], ['refuse', 'requires_payment_method']]);

it('shows a page no more than Stripe does', function () {
    $server = new Server;
    $payment = askAsShop($server, 'POST', '/v1/payment_intents', ['amount' => 5000, 'currency' => 'usd', 'metadata' => ['margin' => '60%']]);

    $seen = askAsPage($server, ['do' => 'retrieve', 'secret' => $payment->client_secret]);
    $wrong = pageGets($server, ['do' => 'retrieve', 'secret' => "{$payment->id}_secret_guess"]);

    expect($seen->headers['Access-Control-Allow-Origin'])->toBe('*')
        ->and($seen->body)->toContain($payment->id)->not->toContain('margin')
        ->and($wrong['error'])->toMatchArray(['code' => 'payment_intent_invalid_parameter', 'param' => 'client_secret']);
});

it('finds the application by its publishable key', function () {
    $server = new Server;
    askAsShop($server, 'GET', '/v1/customers');

    $method = pageGets($server, ['do' => 'payment_method'] + typedCard())['paymentMethod'];
    $live = pageGets($server, ['do' => 'payment_method', 'key' => 'pk_live_pages'] + typedCard());

    expect(askAsShop($server, 'GET', "/v1/payment_methods/{$method['id']}")->card->last4)->toBe('4242')
        ->and($live['error']['message'])->toContain('refuses live keys');
});

it('pays on the server with what the page collected', function () {
    $server = new Server;
    askAsShop($server, 'GET', '/v1/customers');
    $token = pageGets($server, ['do' => 'confirmation_token', 'return_url' => 'https://shop.example/back'] + typedCard())['confirmationToken'];

    $payment = askAsShop($server, 'POST', '/v1/payment_intents', ['amount' => 5000, 'currency' => 'usd', 'confirm' => 'true', 'confirmation_token' => $token['id']]);

    expect($payment->status)->toBe('succeeded');
});

it('refuses a card number that is not for tests', function () {
    $server = new Server;
    $payment = askAsShop($server, 'POST', '/v1/payment_intents', ['amount' => 5000, 'currency' => 'usd']);

    expect(pageGets($server, ['do' => 'confirm', 'secret' => $payment->client_secret] + typedCard('4111111111111111'))['error']['decline_code'])->toBe('test_mode_live_card');
});

it('completes a Checkout Session with elements', function () {
    $server = new Server;
    $session = teaSession($server);
    $details = ['email' => 'ada@example.com', 'name' => 'Ada'];

    $open = pageGets($server, ['do' => 'session', 'secret' => $session->client_secret]);
    $asks = pageGets($server, ['do' => 'session_confirm', 'secret' => $session->client_secret, 'details' => $details] + typedCard('4000002760003184'));
    $done = pageGets($server, ['do' => 'session_confirm', 'secret' => $session->client_secret, 'details' => $details, 'answer' => 'approve'] + typedCard('4000002760003184'));

    expect($open['uiMode'])->toBe('elements')
        ->and($open['session']['total']['total'])->toMatchArray(['minorUnitsAmount' => 2400, 'amount' => '£24.00'])
        ->and($asks['approve'])->toBe('card')
        ->and($done['returnUrl'])->toBe("https://shop.example/thanks?session={$session->id}")
        ->and(askAsShop($server, 'GET', "/v1/checkout/sessions/{$session->id}")->payment_status)->toBe('paid');
});

it('reads the numbers of test bank accounts', function () {
    expect(TestBankAccounts::fromNumber('sepa_debit', 'DE89370400440532013000'))->not->toBeNull()
        ->and(TestBankAccounts::fromNumber('sepa_debit', 'DE00000000000000000000'))->toBeNull();
});

it('offers the ways to pay that the payment names and that fit its currency', function () {
    $server = new Server;
    $payment = askAsShop($server, 'POST', '/v1/payment_intents', ['amount' => 5000, 'currency' => 'eur', 'allowed_payment_method_types' => ['card', 'klarna', 'multibanco']]);
    $asked = ['do' => 'confirm', 'secret' => $payment->client_secret, 'return_url' => 'https://shop.example'];

    expect(pageGets($server, ['do' => 'open', 'secret' => $payment->client_secret])['ways'])->toBe(['card', 'klarna', 'multibanco'])
        ->and(pageGets($server, $asked + ['data' => ['type' => 'klarna', 'billing_details' => ['email' => 'ada@example.com', 'address' => ['country' => 'GB']]]])['paymentIntent']['next_action']['type'])->toBe('redirect_to_url')
        ->and(askAsPage($server, $asked + ['data' => ['type' => 'sofort']])->body)->toContain('sofort');
});

it('gives a page the errors that Stripe has for customers', function () {
    $server = new Server;
    $payment = askAsShop($server, 'POST', '/v1/payment_intents', ['amount' => 5000, 'currency' => 'usd']);
    $asked = ['secret' => $payment->client_secret];

    $declined = pageGets($server, ['do' => 'confirm'] + $asked + typedCard('4000000000000002'))['error'];
    $unknown = pageGets($server, ['do' => 'retrieve', 'secret' => 'pi_unknown_secret_x'])['error'];
    pageGets($server, ['do' => 'confirm'] + $asked + typedCard());
    $again = pageGets($server, ['do' => 'confirm'] + $asked + typedCard())['error'];

    expect($declined)->toMatchArray(['message' => 'Your card has been declined.', 'shouldRetry' => false, 'doc_url' => 'https://stripe.com/docs/error-codes/card-declined'])
        ->and($declined['request_log_url'])->toStartWith('https://dashboard.stripe.com/')
        ->and($declined['payment_intent']['last_payment_error']['payment_method'])->toBe($declined['payment_method'])
        ->and($declined['payment_method'])->toHaveKey('shared_payment_granted_token')->not->toHaveKey('metadata')
        ->and($declined['payment_method']['card'])->not->toHaveKey('fingerprint')
        ->and($declined['payment_intent']['last_payment_error'])->toMatchArray(['message' => 'Your card was declined.', 'payment_method_type' => 'card'])
        ->and($unknown)->toMatchArray(['code' => 'resource_missing', 'message' => "No such payment_intent: 'pi_unknown'"])
        ->and($again)->toMatchArray(['code' => 'payment_intent_unexpected_state', 'message' => 'A processing error occurred.']);
});

it('shows a page less of a payment method than a server', function () {
    $server = new Server;
    askAsShop($server, 'GET', '/v1/customers');

    $method = pageGets($server, ['do' => 'payment_method'] + typedCard())['paymentMethod'];
    $token = pageGets($server, ['do' => 'confirmation_token'] + typedCard())['confirmationToken'];

    expect($method)->not->toHaveKey('metadata')
        ->and($method['card'])->not->toHaveKey('fingerprint')
        ->and($method['card']['checks']['cvc_check'])->toBeNull()
        ->and($token)->not->toHaveKey('mandate_data')
        ->and($token['payment_method_preview']['card'])->not->toHaveKey('fingerprint');
});

it('refuses a confirmation token whose types the payment does not name', function (string $path, array $params) {
    $server = new Server;
    askAsShop($server, 'GET', '/v1/customers');
    $usage = str_contains($path, 'setup') ? ['setup_future_usage' => 'off_session'] : [];
    $token = pageGets($server, ['do' => 'confirmation_token', 'typesNamedBy' => 'allowed_payment_method_types', 'return_url' => 'https://shop.example'] + $usage + typedCard())['confirmationToken']['id'];
    $ask = fn (array $more): Answer => $server->answer(new Request('POST', $path, ['authorization' => 'Bearer sk_test_pages', 'content-type' => 'application/x-www-form-urlencoded'], http_build_query(['confirm' => 'true', 'confirmation_token' => $token] + $params + $more)));

    $automatic = $ask(['automatic_payment_methods' => ['enabled' => 'true']]);
    $named = $ask(['allowed_payment_method_types' => ['card']]);

    expect($automatic->status)->toBe(400)
        ->and($automatic->body)->toContain('uses automatic payment methods')
        ->and($named->status)->toBe(200, $named->body);
})->with([['/v1/payment_intents', ['amount' => 5000, 'currency' => 'usd']], ['/v1/setup_intents', []]]);

// The tests below: compared with Stripe.js in test mode on 2026-12-31.
it('refuses a payment that is not like the elements of the page', function (array $elements, array $intent, ?string $message, string $param = '') {
    $server = new Server;
    $isSetup = array_key_exists('usage', $intent) || $intent === ['setup'];
    $one = askAsShop($server, 'POST', $isSetup ? '/v1/setup_intents' : '/v1/payment_intents', ($intent === ['setup'] ? [] : $intent) + (isset($intent['allowed_payment_method_types']) ? [] : ['automatic_payment_methods' => ['enabled' => 'true']]) + ($isSetup ? [] : ['amount' => 5000, 'currency' => 'usd']));

    $answer = pageGets($server, ['do' => 'confirm', 'secret' => $one->client_secret, 'elements' => $elements] + typedCard());

    if ($message === null) {
        expect($answer[$isSetup ? 'setupIntent' : 'paymentIntent']['status'])->toBe('succeeded');
    } else {
        expect($answer['error'])->toMatchArray(['type' => 'invalid_request_error', 'message' => $message] + ($param === '' ? [] : ['param' => $param]))
            ->and($answer['error'][$isSetup ? 'setup_intent' : 'payment_intent']['status'])->toBe('requires_payment_method');
    }
})->with([
    'the same' => [['mode' => 'payment', 'currency' => 'usd'], [], null],
    'a subscription' => [['mode' => 'subscription', 'currency' => 'usd', 'usage' => 'off_session'], ['setup_future_usage' => 'off_session'], null],
    'a subscription with a trial' => [['mode' => 'subscription', 'currency' => 'usd', 'usage' => 'off_session'], ['setup'], null],
    'a setup' => [['mode' => 'setup', 'currency' => 'eur'], ['setup'], null],
    'another currency' => [['mode' => 'payment', 'currency' => 'usd'], ['currency' => 'eur'], 'The provided currency (eur) does not match the expected currency (usd). Try confirming with a Payment Intent that is configured to use the same parameters as Stripe Elements.', 'currency'],
    'a card that is not kept' => [['mode' => 'payment', 'currency' => 'usd', 'usage' => 'off_session'], [], 'The provided setup_future_usage (null) does not match the expected setup_future_usage (off_session). Try confirming with a Payment Intent that is configured to use the same parameters as Stripe Elements.', 'setup_future_usage'],
    'a card that is kept' => [['mode' => 'payment', 'currency' => 'usd'], ['setup_future_usage' => 'off_session'], 'The provided setup_future_usage (off_session) does not match the expected setup_future_usage (null). Try confirming with a Payment Intent that is configured to use the same parameters as Stripe Elements.', 'setup_future_usage'],
    'another capture' => [['mode' => 'payment', 'currency' => 'usd'], ['capture_method' => 'manual'], 'The provided capture_method (manual) does not match the expected capture_method (automatic). Try confirming with a Payment Intent that is configured to use the same parameters as Stripe Elements.', 'capture_method'],
    'another usage' => [['mode' => 'setup', 'currency' => 'usd', 'usage' => 'on_session'], ['usage' => 'off_session'], 'The provided usage (off_session) does not match the expected setup_future_usage (on_session). Try confirming with a Setup Intent that is configured to use the same parameters as Stripe Elements.', 'usage'],
    'a setup for a payment' => [['mode' => 'payment', 'currency' => 'usd'], ['setup'], 'Payment details were collected through Stripe Elements in `payment` mode and cannot be confirmed with a Setup Intent.'],
    'a payment for a setup' => [['mode' => 'setup', 'currency' => 'usd'], [], 'Payment details were collected through Stripe Elements in `setup` mode and cannot be confirmed with a Payment Intent.'],
    'types that only the page names' => [['mode' => 'payment', 'currency' => 'usd', 'named' => 'payment_method_types', 'types' => ['card']], [], 'Payment details were collected through Stripe Elements using payment_method_types and cannot be confirmed through the API configured with automatic payment methods or allowed_payment_method_types.'],
    'types that only the payment names' => [['mode' => 'payment', 'currency' => 'usd'], ['allowed_payment_method_types' => ['card']], 'Payment details were collected through Stripe Elements using automatic payment methods and cannot be confirmed through the API configured with payment_method_types or allowed_payment_method_types.'],
]);

it('shows no form for a payment that is over, or too small', function () {
    $server = new Server;
    $payment = askAsShop($server, 'POST', '/v1/payment_intents', ['amount' => 5000, 'currency' => 'usd']);
    askAsShop($server, 'POST', "/v1/payment_intents/{$payment->id}/cancel");
    $open = fn (string $release): array => pageGets($server, ['do' => 'open', 'release' => $release, 'secret' => $payment->client_secret]);
    $sum = fn (int $amount): array => pageGets($server, ['do' => 'open', 'release' => 'endive', 'mode' => 'payment', 'currency' => 'usd', 'amount' => $amount]);

    expect($open('endive')['error']['message'])->toStartWith('This PaymentIntent is in a terminal state and cannot be used to initialize Elements.')
        ->and($open('basil'))->not->toHaveKey('error')
        ->and($sum(10)['error'])->toMatchArray(['type' => 'validation_error'])
        ->and($sum(5000))->not->toHaveKey('error');
});

it('takes no tax of what is sold once with the next payment of a plan', function () {
    $server = new Server;
    $rate = askAsShop($server, 'POST', '/v1/tax_rates', ['display_name' => 'VAT', 'percentage' => 20, 'inclusive' => 'false'])->id;
    $line = fn (int $amount, array $more = []): array => ['quantity' => 1, 'tax_rates' => [$rate], 'price_data' => ['currency' => 'gbp', 'unit_amount' => $amount, 'product_data' => ['name' => 'Tea']] + $more];
    $session = teaSession($server, ['mode' => 'subscription', 'line_items' => [$line(1000, ['recurring' => ['interval' => 'month']]), $line(5000)]]);

    $next = pageGets($server, ['do' => 'session', 'secret' => $session->client_secret])['session']['recurring']['dueNext'];

    expect($next['total']['minorUnitsAmount'])->toBe(1200)
        ->and($next['taxExclusive']['minorUnitsAmount'])->toBe(200);
});
