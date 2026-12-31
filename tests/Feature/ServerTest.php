<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Server\Delivery;
use JonoBuilds\StripeFake\Server\Later;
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

it('answers to names of this computer only', function (string $host, int $status) {
    $server = new Server(address: 'http://127.0.0.1:12111');
    $key = ['authorization' => 'Bearer sk_test_one'];

    foreach ([['GET', '/v1/customers', $key], ['POST', '/_fake/webhooks/retry', $key], ['GET', '/_fake/health', []]] as [$method, $target, $headers]) {
        $answer = $server->answer(new Request($method, $target, ['host' => $host] + $headers));
        $answer = $answer instanceof Later ? ($answer->answer)() : $answer;

        expect($answer?->status)->toBe($status)->and(str_contains((string) $answer?->body, '127.0.0.1:12111'))->toBe($status === 403);
    }
})->with([
    ['127.0.0.1:12111', 200], ['localhost:12111', 200], ['LOCALHOST', 200], ['localhost.:12111', 200], ['[::1]:12111', 200], ['192.168.1.20:12111', 200],
    ['stripe.localhost', 200], ['stripe-fake:12111', 200], ['stripe.test', 200], ['host.docker.internal:12111', 200], ['', 200],
    ['example.com:12111', 403], ['example.com.', 403], ['127.0.0.1.example.com:12111', 403], ['localhost.example.com', 403], ['test.example.com', 403], ['[::1].example.com', 403],
]);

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

/** The lines of a request with a file, as programs write them. */
function multipart(array $parts, string $boundary = 'x'): string
{
    return implode('', array_map(fn (string $disposition, string $content): string => "--{$boundary}\r\nContent-Disposition: form-data; {$disposition}\r\n\r\n{$content}\r\n", array_keys($parts), $parts))."--{$boundary}--\r\n";
}

// https://docs.stripe.com/file-upload
it('takes a file', function () {
    $server = new Server;
    $content = "%PDF\r\n\r\n--\0\xff\r\n--y\r\n";
    $upload = fn (array $parts): stdClass => askServer($server, 'POST', '/v1/files', multipart($parts), type: 'multipart/form-data; boundary="x"')->body;

    $file = $upload(['name="purpose"' => 'dispute_evidence', 'name="file"; filename="the %22signed%22 receipt.PDF"' => $content, 'name="file_link_data[create]"' => 'true']);
    $plain = $upload(['name="purpose"' => 'dispute_evidence', 'name="file"' => $content]);

    expect($file->filename)->toBe('the "signed" receipt.PDF')->and($file->size)->toBe(strlen($content))->and($file->type)->toBe('pdf')
        ->and($file->links->data)->toHaveCount(1)
        ->and(askServer($server, 'GET', '/v1/files?purpose=dispute_evidence')->body->data)->toHaveCount(1)
        ->and($plain->error->param)->toBe('file');
});

it('opens a file and a link to it', function () {
    $server = new Server;
    $upload = fn (string $name, string $content): stdClass => askServer($server, 'POST', '/v1/files', multipart(['name="purpose"' => 'dispute_evidence', "name=\"file\"; filename=\"{$name}\"" => $content, 'name="file_link_data[create]"' => 'true']), type: 'multipart/form-data; boundary="x"')->body;
    $open = fn (string $url, array $headers = []): object => $server->answer(new Request('GET', str_replace('http://127.0.0.1:12111', '', $url), $headers));

    $picture = $upload('receipt.png', "\x89PNG");
    $page = $upload('page.html', '<script>');
    $link = $picture->links->data[0];
    $public = $open($link->url);
    askServer($server, 'POST', "/v1/file_links/{$link->id}", 'expires_at=now');

    expect($picture->url)->toBe("http://127.0.0.1:12111/v1/files/{$picture->id}/contents")
        ->and($open($picture->url)->status)->toBe(401)
        ->and($open($picture->url, ['authorization' => 'Bearer sk_test_one'])->body)->toBe("\x89PNG")
        ->and([$public->status, $public->body, $public->headers['Content-Type']])->toBe([200, "\x89PNG", 'image/png'])
        // The server shares its address with the page, so nothing in it may run.
        ->and($open($page->links->data[0]->url)->headers)->toMatchArray(['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff'])
        ->and($open($link->url)->status)->toBe(404);
});

it('tells a program to go on when it waits before it sends a file', function () {
    $head = "POST /v1/files HTTP/1.1\r\nExpect: 100-continue\r\nContent-Length: 5\r\n";

    expect(Request::waits($head))->toBeFalse()->and(Request::waits("{$head}\r\n"))->toBeTrue()
        ->and(Request::waits("POST /v1/files HTTP/1.1\r\nContent-Length: 5\r\n\r\n"))->toBeFalse();
});

/** @return list<string> The type of each webhook that is due, and where it goes. */
function dueWebhooks(Server $server): array
{
    return array_map(function (Delivery $delivery): string {
        $delivery->start();
        $delivery->end(200);

        return $delivery->event->type.' '.basename($delivery->url);
    }, $server->due());
}

// https://docs.stripe.com/connect/webhooks
it('sends events of connected accounts to the endpoints that ask for them', function () {
    $server = new Server;
    $account = callFake($server, [['connectAccount']])->id;
    foreach (['own' => '', 'connected' => '&connect=true'] as $name => $connect) {
        askServer($server, 'POST', '/v1/webhook_endpoints', "url=http://localhost/{$name}&enabled_events[]=customer.created{$connect}");
    }
    $server->answer(new Request('POST', '/v1/customers', ['authorization' => 'Bearer sk_test_one', 'stripe-account' => $account]));
    $ofAccount = dueWebhooks($server);
    askServer($server, 'POST', '/v1/customers');

    expect($ofAccount)->toBe(['customer.created connected'])->and(dueWebhooks($server))->toBe(['customer.created own']);
});

it('sends nothing to an endpoint that is disabled or deleted, and never what came before it', function () {
    $server = new Server;
    askServer($server, 'POST', '/v1/customers');
    $endpoint = askServer($server, 'POST', '/v1/webhook_endpoints', 'url=http://localhost/hook&enabled_events[]=*')->body;
    expect($server->due())->toBe([]);

    askServer($server, 'POST', "/v1/webhook_endpoints/{$endpoint->id}", 'disabled=true');
    askServer($server, 'POST', '/v1/customers');
    expect($server->due())->toBe([]);

    askServer($server, 'POST', "/v1/webhook_endpoints/{$endpoint->id}", 'disabled=false');
    askServer($server, 'POST', '/v1/customers');
    expect(dueWebhooks($server))->toBe(['customer.created hook']);

    askServer($server, 'DELETE', "/v1/webhook_endpoints/{$endpoint->id}");
    askServer($server, 'POST', '/v1/customers');
    expect($server->due())->toBe([]);
});

it('never shows how it signs for an endpoint', function () {
    $server = new Server;
    $endpoint = askServer($server, 'POST', '/v1/webhook_endpoints', 'url=http://localhost/hook&enabled_events[]=*')->body;
    $found = askServer($server, 'GET', "/v1/webhook_endpoints/{$endpoint->id}")->body;

    expect(json_encode($found))->not->toContain('whsec_')->not->toContain('delivery');
});

// https://docs.stripe.com/api/v2/core/event-destinations
it('sends thin events and pings to event destinations', function () {
    $server = new Server;
    $made = [];
    foreach (['thin' => 'v1.customer.created', 'snapshot' => 'customer.created', 'other' => 'v1.product.created'] as $name => $type) {
        $made[$name] = askServer($server, 'POST', '/v2/core/event_destinations', (string) json_encode([
            'name' => $name, 'type' => 'webhook_endpoint', 'event_payload' => $name === 'snapshot' ? 'snapshot' : 'thin',
            'enabled_events' => [$type], 'webhook_endpoint' => ['url' => "http://localhost/{$name}"],
        ]), type: 'application/json')->body->id;
    }
    askServer($server, 'POST', '/v1/customers');
    $created = dueWebhooks($server);
    askServer($server, 'POST', "/v2/core/event_destinations/{$made['other']}/ping", type: 'application/json');

    expect($created)->toBe(['customer.created snapshot', 'v1.customer.created thin'])
        ->and(dueWebhooks($server))->toBe(['v2.core.event_destination.ping other']);
});

it('sends to one address in order, and one by one', function () {
    $server = new Server(['http://localhost/hook' => 'whsec_test']);
    askServer($server, 'POST', '/v1/customers');
    askServer($server, 'POST', '/v1/products', 'name=Pro');
    $first = $server->due();
    $first[0]->start();

    expect($first)->toHaveCount(1)->and($server->due())->toBe([]);
    $first[0]->end(200);
    expect(dueWebhooks($server))->toBe(['product.created hook']);
});

it('refuses an address on the internet', function (string $url) {
    expect(askServer(new Server, 'POST', '/_fake/webhooks', (string) json_encode(['url' => $url]))->status)->toBe(400);
})->with(['https://example.com/stripe', 'https://93.184.216.34/', 'ftp://localhost/', 'http://93.184.216.34/', 'http://169.254.169.254/', 'localhost:3000', "http://localhost/\r\nX: y"]);

it('names files where the program found the server, and pages where a browser does', function () {
    $server = new Server(address: 'http://localhost:12111');
    $ask = fn (string $host, string $path, string $body, string $type = 'application/x-www-form-urlencoded'): stdClass => json_decode((string) $server->answer(new Request('POST', $path, ['authorization' => 'Bearer sk_test_one', 'content-type' => $type, 'host' => $host], $body))?->body);
    $file = multipart(['name="purpose"' => 'dispute_evidence', 'name="file"; filename="a.txt"' => 'Hello']);

    expect($ask('stripe-fake:12111', '/v1/files', $file, 'multipart/form-data; boundary=x')->url)->toStartWith('http://stripe-fake:12111/v1/files/')
        ->and($ask('localhost:12111', '/v1/files', $file, 'multipart/form-data; boundary=x')->url)->toStartWith('http://localhost:12111/v1/files/')
        ->and($ask('stripe-fake:12111', '/v1/checkout/sessions', 'mode=setup&currency=gbp&success_url=https://example.com')->url)->toStartWith('http://localhost:12111/c/pay/');
});

it('keeps the time of each key apart', function () {
    $server = new Server;
    callFake($server, [['timePasses', '1 year']], 'sk_test_one');
    $ahead = askServer($server, 'POST', '/v1/customers', key: 'sk_test_one')->body->created;
    $other = askServer($server, 'POST', '/v1/customers', key: 'sk_test_two')->body->created;

    expect($ahead - $other)->toBeGreaterThan(364 * DAY)->and($server->patience())->toBeNull();
});

it('wakes up for what happens by itself, for the keys whose time runs', function () {
    $server = new Server(['http://localhost:3000/hooks' => 'whsec_test'], speed: 3600.0);
    askServer($server, 'POST', '/v1/customers', key: 'sk_test_two');
    expect($server->patience())->toBeNull();

    askServer($server, 'POST', '/v1/payment_intents', 'amount=1000&currency=gbp&payment_method=pm_card_visa&capture_method=manual&confirm=true&automatic_payment_methods[enabled]=true&automatic_payment_methods[allow_redirects]=never');
    expect($server->patience())->toBeGreaterThan(160.0)->toBeLessThanOrEqual(168.0); // Seven days, with an hour every second.

    callFake($server, [['timeRuns', 86400 * 365]]);
    dueWebhooks($server);
    usleep((int) ($server->patience() * 1_000_000) + 2000);
    $server->keepTime();

    expect($server->due())->not->toBe([])->and(callFake($server, [['lastEvent', 'charge.expired']])->type)->toBe('charge.expired');

    askServer($server, 'DELETE', '/_fake');
    expect($server->patience())->toBeNull();
});

// https://docs.stripe.com/webhooks/versioning
it('sends an endpoint its events in its own API version', function () {
    $server = new Server;
    foreach (['old' => '2024-06-20', 'new' => '2025-04-30.basil'] as $name => $version) {
        askServer($server, 'POST', '/v1/webhook_endpoints', "url=http://localhost/{$name}&enabled_events[]=payment_intent.succeeded&enabled_events[]=charge.updated&enabled_events[]=refund.created&api_version={$version}");
    }
    $payment = askServer($server, 'POST', '/v1/payment_intents', 'amount=500&currency=gbp&confirm=true&payment_method=pm_card_visa&automatic_payment_methods[enabled]=true&automatic_payment_methods[allow_redirects]=never')->body->id;
    askServer($server, 'POST', '/v1/refunds', "payment_intent={$payment}");

    $sent = [];
    while (($due = $server->due()) !== []) {
        foreach ($due as $delivery) {
            $delivery->start();
            $delivery->end(200);
            $event = json_decode($delivery->event->payload);
            $sent[basename($delivery->url)][] = [$event->type, $event->api_version, $event->id, property_exists($event->data->object, 'invoice')];
        }
    }

    expect(array_column($sent['old'], 1))->toBe(['2024-06-20'])
        ->and(array_column($sent['new'], 0))->toBe(['payment_intent.succeeded', 'refund.created'])
        ->and(array_unique(array_column($sent['new'], 1)))->toBe(['2025-04-30.basil'])
        ->and($sent['old'][0][2])->toBe($sent['new'][0][2])
        ->and([$sent['old'][0][3], $sent['new'][0][3]])->toBe([true, false]);
});

// https://docs.stripe.com/webhooks#automatic-retries
it('repeats a failed webhook while time passes, three times', function () {
    $server = new Server(['http://localhost/hook' => 'whsec_test']);
    askServer($server, 'POST', '/v1/customers');
    $attempts = 0;
    $fail = function () use ($server, &$attempts): void {
        while (($due = $server->due()) !== []) {
            $due[0]->start();
            $due[0]->end(500);
            $attempts++;
        }
    };
    $fail();
    expect($attempts)->toBe(1);
    foreach (['20 minutes' => 1, '10 minutes' => 2, '1 hour' => 3, '2 hours' => 4, '30 days' => 4] as $time => $expected) {
        callFake($server, [['timePasses', $time]]);
        $fail();
        expect($attempts)->toBe($expected);
    }
});

it('takes the file of a product catalogue import, and gives the rows with errors', function () {
    $server = new Server(address: 'http://127.0.0.1:12111');
    $ask = fn (string $method, string $path, string $body = ''): array => json_decode((string) $server->answer(new Request($method, $path, ['authorization' => 'Bearer sk_test_one', 'content-type' => 'application/json', 'stripe-version' => '2026-12-16.endive'], $body))?->body, true);
    $move = fn (string $method, string $url, string $body = ''): array => array_slice(get_object_vars($server->answer(new Request($method, substr($url, strlen('http://127.0.0.1:12111')), [], $body))), 0, 2);
    $import = $ask('POST', '/v2/commerce/product_catalog/imports', '{"feed_type":"pricing","mode":"upsert","metadata":{}}');
    $url = $import['status_details']['awaiting_upload']['upload_url']['url'];

    expect($url)->toStartWith('http://127.0.0.1:12111/files/us-west-2/upload/')
        ->and($move('GET', $url))->toBe(['status' => 403, 'body' => ''])
        ->and($move('PUT', "{$url}x", 'id,price'))->toBe(['status' => 403, 'body' => ''])
        ->and($move('PUT', $url, "id,price\nmug,12.00 USD\n"))->toBe(['status' => 200, 'body' => '']);

    $done = $ask('GET', "/v2/commerce/product_catalog/imports/{$import['id']}");

    expect($done['status'])->toBe('succeeded_with_errors')
        ->and($move('GET', $done['status_details']['succeeded_with_errors']['error_file']['download_url']['url']))->toBe([
            'status' => 200, 'body' => "row,stripe_error_message,id,price\r\n2,id: Product not found with the given SKU,mug,12.00 USD\r\n",
        ]);
});

it('begins every key with a catalogue, also after a test has ended', function () {
    $catalogue = json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/stripe-catalogue.json'), true);
    $server = new Server(catalogue: $catalogue);

    foreach (['sk_test_one', 'sk_test_two', 'sk_test_one'] as $key) {
        expect(askServer($server, 'GET', '/v1/prices/price_Pro', key: $key)->body->unit_amount)->toBe(1500);
        askServer($server, 'DELETE', '/_fake', key: $key);
    }
});

it('gives one key a catalogue', function () {
    $server = new Server;
    callFake($server, [['hasCatalogue', dirname(__DIR__).'/Fixtures/stripe-catalogue.json']]);

    expect(askServer($server, 'GET', '/v1/prices/price_Pro')->status)->toBe(200)
        ->and(askServer($server, 'GET', '/v1/prices/price_Pro', key: 'sk_test_two')->status)->toBe(404)
        ->and(askServer($server, 'POST', '/_fake', '[["hasCatalogue", "/nowhere.json"]]')->body->error->message)->toContain('no catalogue to read at /nowhere.json');
});

it('keeps the settings of each key of the server apart', function () {
    $server = new Server;
    $pay = fn (string $key): object => askServer($server, 'POST', '/v1/payment_intents', 'amount=10&currency=gbp', $key);
    callFake($server, [['acceptsSmallAmounts']], 'sk_test_small');
    callFake($server, [['settlesIn', 'eur']], 'sk_test_euro');

    expect($pay('sk_test_small')->status)->toBe(200)
        ->and($pay('sk_test_other')->status)->toBe(400)
        ->and(askServer($server, 'GET', '/v1/balance', key: 'sk_test_euro')->body->available[0]->currency)->toBe('eur')
        ->and(askServer($server, 'GET', '/v1/balance', key: 'sk_test_other')->body->available[0]->currency)->toBe('usd');

    askServer($server, 'DELETE', '/_fake', key: 'sk_test_small');
    expect($pay('sk_test_small')->status)->toBe(400);
});

// https://docs.stripe.com/error-codes#secret-key-required Checked in Stripe test mode on 2026-12-31.
it('takes no key but a secret one', function () {
    $server = new Server;
    $refused = askServer($server, 'GET', '/v1/customers', key: 'pk_test_shop');

    expect($refused->status)->toBe(403)->and($refused->body->error->code)->toBe('secret_key_required')
        ->and(askServer($server, 'GET', '/v1/customers', key: 'nonsense')->body->error->message)->toBe('Invalid API Key provided: ****ense')
        ->and(askServer($server, 'POST', '/v1/payment_methods', 'type=card&card[token]=tok_visa', 'pk_test_shop')->status)->toBe(200);
});

it('takes the token of a meter event session', function () {
    $server = new Server;
    askServer($server, 'POST', '/v1/billing/meters', 'display_name=Calls&event_name=calls&default_aggregation[formula]=sum');
    $token = askServer($server, 'POST', '/v2/billing/meter_event_session', '{}', type: 'application/json')->body->authentication_token;
    $customer = askServer($server, 'POST', '/v1/customers')->body->id;

    $answer = askServer($server, 'POST', '/v2/billing/meter_event_stream', json_encode(['events' => [['event_name' => 'calls', 'payload' => ['stripe_customer_id' => $customer, 'value' => '3']]]]), $token, 'application/json');

    expect($answer->status)->toBe(200)->and(askServer($server, 'DELETE', '/_fake')->body->problems)->toBe([]);
});

it('takes a request with more than 1,000 values', function () {
    $metadata = implode('&', array_map(fn (int $number): string => "metadata[key{$number}]={$number}", range(1, 30)));
    $server = new Server;
    $body = str_repeat('expand[]=default_source&', 1100).$metadata;

    expect(array_filter((array) askServer($server, 'POST', '/v1/customers', $body)->body->metadata))->toHaveCount(30);
});

// stripe-node sends a request once more when the connection closes, also without retries: https://github.com/stripe/stripe-node/issues/1040
it('loses the answer to a request that stripe-node sends again by itself', function (array $options, int $lost) {
    $server = new Server;
    callFake($server, [['nextConfirmation'], ['succeedsButLosesResponse', ...$options]]);
    $headers = ['authorization' => 'Bearer sk_test_one', 'x-stripe-client-user-agent' => '{"httplib":"node"}', 'idempotency-key' => 'k'];
    $pay = fn () => $server->answer(new Request('POST', '/v1/payment_intents', $headers, 'amount=1000&currency=gbp&confirm=true&payment_method=pm_card_visa&return_url=https://shop.test'));

    for ($times = 0; ($answer = $pay()) === null; $times++);

    expect($times)->toBe($lost)
        ->and(json_decode($answer->body)->status)->toBe('succeeded')
        ->and(callFake($server, [['timesCaptured']]))->toBe(1)
        ->and(askServer($server, 'DELETE', '/_fake')->body->problems)->toBe([]);
})->with(['once' => [[], 2], 'three times' => [[3], 4]]);

it('takes no function from a program, and no file from another folder', function (array $step, string $message) {
    expect(askServer(new Server, 'POST', '/_fake', (string) json_encode([$step]))->body->error->message)->toContain($message);
})->with([
    'a function for the time' => [['timeFollows', 'time'], 'takes a function of PHP'],
    'a function for webhooks' => [['deliverWebhooks', 'strtoupper'], 'takes a function of PHP'],
    'a function by its name' => [['deliverWebhooks', ['DateTime', 'createFromFormat']], 'takes a function of PHP'],
    'a function for purchases' => [['asksAboutPurchases', 'time'], 'takes a function of PHP'],
    'a file of the computer' => [['hasCatalogue', '/etc/hostname'], 'only reads a catalogue from a JSON file in the folder'],
    'a file of the folder that is no catalogue' => [['hasCatalogue', 'README.md'], 'only reads a catalogue from a JSON file in the folder'],
]);

// Checked in Stripe test mode on 2026-12-31.
it('refuses JSON below /v1', function () {
    $answer = askServer(new Server, 'POST', '/v1/customers', '{"metadata": {"a": "b"}}', type: 'application/json');

    expect($answer->status)->toBe(400)->and($answer->body->error->message)->toContain('check that your POST content type is application');
});

it('fails the test when the server itself failed', function () {
    $server = new Server;
    (fn () => $this->fault('sk_test_one', new TypeError('Oops')))->call($server);

    expect(askServer($server, 'DELETE', '/_fake')->body->problems[0])->toStartWith('The server failed: TypeError: Oops')
        ->and(askServer($server, 'DELETE', '/_fake')->body->problems)->toBe([]);
});

it('goes on when programs leave more connections open than PHP can wait for', function () {
    $server = proc_open([PHP_BINARY, 'bin/stripe-fake', '--port=0'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    preg_match('#127\.0\.0\.1:\d+#', (string) fgets($pipes[1]), $match);
    $open = [];
    for ($count = 0; $count < 820; $count++) {
        $open[] = stream_socket_client("tcp://{$match[0]}", timeout: 5);
    }
    fwrite(end($open), "GET /_fake/health HTTP/1.1\r\nHost: localhost\r\n\r\n");
    stream_set_timeout(end($open), 5);
    $answer = fgets(end($open));
    proc_terminate($server);

    expect($answer)->toStartWith('HTTP/1.1 200');
});
