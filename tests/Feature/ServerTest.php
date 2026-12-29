<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Server\Request;
use JonoBuilds\StripeFake\Server\Server;
use Stripe\Webhook;

function askServer(Server $server, string $method, string $target, string $body = '', string $key = 'sk_test_one', string $type = 'application/x-www-form-urlencoded'): stdClass
{
    $answer = $server->answer(new Request($method, $target, ['authorization' => "Bearer {$key}", 'content-type' => $type], $body));

    return (object) ['status' => $answer?->status, 'body' => json_decode((string) $answer?->body)];
}

function callFake(Server $server, array $steps, string $key = 'sk_test_one'): mixed
{
    return askServer($server, 'POST', '/_fake', json_encode($steps), $key)->body->result;
}

it('sells a subscription and renews it', function () {
    $server = new Server;
    $customer = askServer($server, 'POST', '/v1/customers', 'payment_method=pm_card_visa&invoice_settings[default_payment_method]=pm_card_visa')->body;
    $price = askServer($server, 'POST', '/v1/prices', 'currency=gbp&unit_amount=1000&recurring[interval]=month&product_data[name]=Pro')->body;
    $subscription = askServer($server, 'POST', '/v1/subscriptions', "customer={$customer->id}&items[0][price]={$price->id}")->body;

    callFake($server, [['subscription', $subscription->id], ['renews']]);

    expect($subscription->status)->toBe('active')
        ->and(callFake($server, [['captured', 'gbp']]))->toBe(2000)
        ->and(askServer($server, 'GET', "/v1/invoices?customer={$customer->id}")->body->data)->toHaveCount(2);
});

it('keeps a Stripe for each key', function () {
    $server = new Server;
    askServer($server, 'POST', '/v1/customers', 'email=ada@example.com', 'sk_test_one');
    callFake($server, [['acceptsSmallAmounts']], 'sk_test_one');
    $pay = 'amount=1&currency=gbp&payment_method=pm_card_visa&automatic_payment_methods[enabled]=true&automatic_payment_methods[allow_redirects]=never&confirm=true';

    expect(askServer($server, 'GET', '/v1/customers', key: 'sk_test_two')->body->data)->toBe([])
        ->and(askServer($server, 'POST', '/v1/payment_intents', $pay, 'sk_test_two')->body->error->code)->toBe('amount_too_small')
        ->and(askServer($server, 'POST', '/v1/payment_intents', $pay, 'sk_test_one')->body->status)->toBe('succeeded');
});

it('gives a signed webhook', function () {
    $server = new Server;
    askServer($server, 'POST', '/v1/customers', 'email=ada@example.com');

    $webhook = callFake($server, [['lastEvent', 'customer.created'], ['signedWith', 'whsec_test']]);

    expect(Webhook::constructEvent($webhook->payload, $webhook->signature, 'whsec_test')->type)->toBe('customer.created');
});

it('reports what a test should fail on, and then forgets the key', function () {
    $server = new Server;
    callFake($server, [['nextConfirmation'], ['declines', 'insufficient_funds']]);
    expect(askServer($server, 'GET', '/v1/unknown')->status)->toBe(501);

    expect(askServer($server, 'DELETE', '/_fake')->body->problems)->toHaveCount(2)
        ->and(askServer($server, 'DELETE', '/_fake')->body->problems)->toBe([]);
});

it('breaks the connection when the test asks for it', function () {
    $server = new Server;
    callFake($server, [['nextRequest'], ['losesConnectionBeforeSending']]);

    expect($server->answer(new Request('GET', '/v1/customers', ['authorization' => 'Bearer sk_test_one'])))->toBeNull();
});

it('refuses live keys, no key, and methods that are not public', function () {
    $server = new Server;

    expect(askServer($server, 'GET', '/v1/customers', key: 'sk_live_one')->status)->toBe(401)
        ->and($server->answer(new Request('GET', '/v1/customers'))?->status)->toBe(401)
        ->and(askServer($server, 'POST', '/_fake', '[["finish"]]')->status)->toBe(501)
        ->and(askServer($server, 'POST', '/_fake', '[["problems"]]')->status)->toBe(501)
        ->and(askServer($server, 'POST', '/_fake', '[["__construct"]]')->status)->toBe(501)
        ->and(askServer($server, 'POST', '/_fake', 'nonsense')->status)->toBe(400);
});

it('takes JSON below /v2', function () {
    $server = new Server;
    $meter = askServer($server, 'POST', '/v1/billing/meters', 'display_name=Calls&event_name=calls&default_aggregation[formula]=sum')->body;
    $customer = askServer($server, 'POST', '/v1/customers')->body;

    $answer = askServer($server, 'POST', '/v2/billing/meter_events', json_encode(['event_name' => 'calls', 'payload' => ['stripe_customer_id' => $customer->id, 'value' => '3']]), type: 'application/json');

    expect($meter->status)->toBe('active')->and($answer->status)->toBe(200)->and($answer->body->event_name)->toBe('calls');
});

it('reads requests as they arrive', function () {
    $plain = "POST /v1/customers HTTP/1.1\r\nAuthorization: Basic ".base64_encode('sk_test_one:')."\r\nContent-Length: 9\r\n\r\nemail=a@b";
    $chunked = "POST /v1/customers HTTP/1.1\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n5\r\nemail\r\n4\r\n=a@b\r\n0\r\n\r\n";
    $half = substr($plain, 0, -1);
    $buffer = $plain.$chunked.$half;

    $first = Request::take($buffer);
    $second = Request::take($buffer);

    expect($first?->key())->toBe('sk_test_one')->and($first?->params())->toBe(['email' => 'a@b'])->and($first?->closes())->toBeFalse()
        ->and($second?->body)->toBe('email=a@b')->and($second?->closes())->toBeTrue()
        ->and(Request::take($buffer))->toBeNull()->and($buffer)->toBe($half);
});
