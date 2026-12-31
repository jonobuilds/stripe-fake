<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Server\CatalogueCopy;

/* The server and an application run as programs of their own here, and talk over real connections. */

/** Starts a program and waits for the first line that it writes about its address. */
function program(array $command, array $environment = [], int $output = 1): array
{
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment + getenv());
    preg_match('#http://\S+:\d+#', (string) fgets($pipes[$output]), $address);

    return ['process' => $process, 'pipes' => $pipes, 'url' => $address[0] ?? ''];
}

/** @return list<string> The server in this repository, or the packed program that the workflow has made of it. */
function serverCommand(): array
{
    $program = getenv('STRIPE_FAKE_PROGRAM');

    return $program === false ? [PHP_BINARY, dirname(__DIR__, 2).'/bin/stripe-fake'] : [$program];
}

function startServer(string ...$arguments): array
{
    return program([...serverCommand(), '--port=0', '--stop-with-stdin', ...$arguments]);
}

/** A port that was free a moment ago. */
function freePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);

    return $port;
}

function askRunning(string $method, string $url, string $body = '', string $key = 'sk_test_one'): stdClass
{
    $answer = file_get_contents($url, context: stream_context_create(['http' => [
        'method' => $method, 'header' => "Authorization: Bearer {$key}\r\nContent-Type: application/x-www-form-urlencoded", 'content' => $body, 'ignore_errors' => true, 'timeout' => 20,
    ]]));

    return json_decode((string) $answer);
}

/** An application that knows where Stripe is. */
function startApplication(string $stripe, string $file): array
{
    $port = freePort();

    return program([PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__.'/WebhookApplication.php'], ['RECEIVED' => $file, 'STRIPE' => $stripe], 2);
}

/** @return list<string> What the application has received, in order. */
function arrived(string $file): array
{
    return array_column(array_map(json_decode(...), (array) file($file, FILE_IGNORE_NEW_LINES)), 'type');
}

beforeEach(function () {
    $this->file = tempnam(sys_get_temp_dir(), 'webhooks');
    $this->stripe = startServer();
    $this->app = startApplication($this->stripe['url'], $this->file);
});

afterEach(function () {
    foreach ([$this->app, $this->stripe] as ['process' => $process]) {
        proc_terminate($process);
        proc_close($process);
    }
    array_map(unlink(...), (array) glob("{$this->file}*"));
});

it('delivers to an endpoint that was made through the API, to an application that asks Stripe back', function () {
    $endpoint = askRunning('POST', "{$this->stripe['url']}/v1/webhook_endpoints", http_build_query([
        'url' => "{$this->app['url']}/slow?key=sk_test_one", 'enabled_events' => ['customer.created', 'customer.deleted'],
    ]));
    file_put_contents("{$this->file}.secret", $endpoint->secret);

    $customer = askRunning('POST', "{$this->stripe['url']}/v1/customers", 'email=ada@example.com');
    askRunning('POST', "{$this->stripe['url']}/v1/customers/{$customer->id}", 'name=Ada');
    askRunning('GET', "{$this->stripe['url']}/_fake/webhooks"); // Otherwise the customer is gone before this slow application asks about them.
    askRunning('DELETE', "{$this->stripe['url']}/v1/customers/{$customer->id}");
    // Another test sees nothing of it.
    askRunning('POST', "{$this->stripe['url']}/v1/customers", 'email=grace@example.com', 'sk_test_two');
    $webhooks = askRunning('GET', "{$this->stripe['url']}/_fake/webhooks")->webhooks;

    expect(array_column($webhooks, 'type'))->toBe(['customer.created', 'customer.deleted'])
        ->and(array_column($webhooks, 'delivered'))->toBe([true, true])
        ->and($webhooks[0]->endpoint)->toBe($endpoint->id)
        ->and(arrived($this->file))->toBe(['customer.created', 'customer.deleted'])
        ->and((string) file_get_contents($this->file))->toContain('"path":"\/slow","type":"customer.created","found":"ada@example.com"');
});

it('sends a webhook again when the test asks for it', function () {
    askRunning('POST', "{$this->stripe['url']}/_fake/webhooks", (string) json_encode(['url' => "{$this->app['url']}/broken-once"]));
    askRunning('POST', "{$this->stripe['url']}/v1/customers", 'email=ada@example.com');

    $failed = askRunning('GET', "{$this->stripe['url']}/_fake/webhooks")->webhooks;
    $again = askRunning('POST', "{$this->stripe['url']}/_fake/webhooks/retry")->webhooks;
    $once = askRunning('POST', "{$this->stripe['url']}/_fake/webhooks/retry")->webhooks;

    expect([$failed[0]->delivered, $failed[0]->status, $failed[0]->attempts])->toBe([false, 500, 1])
        ->and([$again[0]->delivered, $again[0]->status, $again[0]->attempts])->toBe([true, 200, 2])
        ->and($once[0]->attempts)->toBe(2)
        ->and(arrived($this->file))->toBe(['customer.created']);
});

it('says why a webhook did not arrive', function () {
    $closed = freePort();
    foreach (["{$this->app['url']}/moved", "http://127.0.0.1:{$closed}/", "http://localhost:{$closed}/", 'https://93.184.216.34/stripe'] as $url) {
        askRunning('POST', "{$this->stripe['url']}/v1/webhook_endpoints", http_build_query(['url' => $url, 'enabled_events' => ['*']]));
    }
    askRunning('POST', "{$this->stripe['url']}/v1/customers");

    $webhooks = askRunning('GET', "{$this->stripe['url']}/_fake/webhooks")->webhooks;

    expect(array_column($webhooks, 'delivered'))->toBe([false, false, false, false])
        ->and($webhooks[0]->status)->toBe(302)
        ->and($webhooks[1]->error)->toBe('the server could not connect')
        ->and($webhooks[2]->error)->toBe('the server could not connect')
        ->and($webhooks[3]->error)->toContain('private network only')
        ->and(arrived($this->file))->toBe([]);
});

it('forwards every event of every key, and says so', function () {
    $stripe = startServer("--forward-to={$this->app['url']}/webhooks", '--webhook-secret=whsec_chosen');
    file_put_contents("{$this->file}.secret", 'whsec_chosen');
    try {
        $product = askRunning('POST', "{$stripe['url']}/v1/products", 'name=Pro', 'sk_test_one');
        askRunning('POST', "{$stripe['url']}/v1/products", 'name=Basic', 'sk_test_two');
        askRunning('GET', "{$stripe['url']}/_fake/webhooks");
        askRunning('GET', "{$stripe['url']}/_fake/webhooks", key: 'sk_test_two');

        expect($product->object)->toBe('product')
            ->and(arrived($this->file))->toBe(['product.created', 'product.created'])
            ->and((string) fgets($stripe['pipes'][2]))->toBe("product.created -> {$this->app['url']}/webhooks [200]\n");
    } finally {
        proc_terminate($stripe['process']);
        proc_close($stripe['process']);
    }
});

it('refuses to forward to the internet', function () {
    $process = proc_open([...serverCommand(), '--forward-to=https://93.184.216.34/stripe'], [2 => ['pipe', 'w']], $pipes);

    expect((string) stream_get_contents($pipes[2]))->toContain('private network only')->and(proc_close($process))->toBe(1);
});

it('delivers to an https:// address on this computer, whoever signed its certificate', function () {
    $secure = program([PHP_BINARY, __DIR__.'/SecureApplication.php'], ['RECEIVED' => $this->file]);
    $address = str_replace('http://127.0.0.1', 'https://shop.localhost', $secure['url']);
    try {
        askRunning('POST', "{$this->stripe['url']}/_fake/webhooks", (string) json_encode(['url' => "{$address}/webhooks"]));
        askRunning('POST', "{$this->stripe['url']}/v1/customers", http_build_query(['metadata' => array_fill(1, 50, str_repeat('long ', 100))]));
        askRunning('POST', "{$this->stripe['url']}/v1/products", 'name=Pro');
        $webhooks = askRunning('GET', "{$this->stripe['url']}/_fake/webhooks")->webhooks;

        expect(array_column($webhooks, 'error'))->toBe([null, null])
            ->and(array_column($webhooks, 'status'))->toBe([200, 200])
            ->and(arrived($this->file))->toBe(['customer.created', 'product.created'])
            ->and((string) file_get_contents($this->file))->toContain(substr($address, 8));
    } finally {
        proc_terminate($secure['process']);
        proc_close($secure['process']);
    }
});

it('says when an application does not take https://', function () {
    askRunning('POST', "{$this->stripe['url']}/_fake/webhooks", (string) json_encode(['url' => str_replace('http:', 'https:', $this->app['url'])]));
    askRunning('POST', "{$this->stripe['url']}/v1/products", 'name=Pro');

    expect(askRunning('GET', "{$this->stripe['url']}/_fake/webhooks")->webhooks[0]->error)->toContain('did not accept a secure connection');
});

it('stops when the program that started it does', function () {
    $stripe = startServer();
    expect(askRunning('GET', "{$stripe['url']}/_fake/health")->ok)->toBeTrue();

    fclose($stripe['pipes'][0]);
    for ($waited = 0; $waited < 100 && proc_get_status($stripe['process'])['running']; $waited++) {
        usleep(50_000);
    }

    expect(proc_get_status($stripe['process'])['running'])->toBeFalse();
});

it('sends the webhooks of a renewal while nobody asks for anything', function () {
    $stripe = startServer("--forward-to={$this->app['url']}/webhooks", '--speed=1296000'); // 15 days in a second.
    file_put_contents("{$this->file}.secret", 'whsec_test');
    try {
        $customer = askRunning('POST', "{$stripe['url']}/v1/customers", 'payment_method=pm_card_visa&invoice_settings[default_payment_method]=pm_card_visa');
        $price = askRunning('POST', "{$stripe['url']}/v1/prices", 'currency=gbp&unit_amount=1000&recurring[interval]=month&product_data[name]=Pro');
        askRunning('POST', "{$stripe['url']}/v1/subscriptions", "customer={$customer->id}&items[0][price]={$price->id}");
        for ($tries = 0; $tries < 100 && (array_count_values(arrived($this->file))['invoice.paid'] ?? 0) < 2; $tries++) {
            usleep(100_000);
        }

        expect(array_count_values(arrived($this->file))['invoice.paid'])->toBeGreaterThanOrEqual(2)
            ->and(arrived($this->file))->toContain('invoice.upcoming');
    } finally {
        proc_terminate($stripe['process']);
        proc_close($stripe['process']);
    }
});

it('goes on after a request that it cannot read', function (string $size) {
    $broken = stream_socket_client(str_replace('http', 'tcp', $this->stripe['url']));
    fwrite($broken, "POST /v1/customers HTTP/1.1\r\nAuthorization: Bearer sk_test_one\r\nTransfer-Encoding: chunked\r\n\r\n".str_pad("{$size};", 2044, 'a')."\r\n".str_repeat('x', 50));

    expect(askRunning('GET', "{$this->stripe['url']}/_fake/health")->ok)->toBeTrue();
})->with(['fffffffffffff800', '7fffffffffffffff', 'ffffffffffffffffffff']);

it('answers others while a program does not read its answer', function () {
    $text = str_repeat('a', 20_000_000); // More than a connection holds by itself.
    askRunning('POST', "{$this->stripe['url']}/_fake", (string) json_encode([['respondTo', 'GET', '/v1/large', ['text' => $text]]]));
    $slow = stream_socket_client(str_replace('http', 'tcp', $this->stripe['url']));
    $ask = fn (string $path, string $more = ''): string => "GET {$path} HTTP/1.1\r\nAuthorization: Bearer sk_test_one\r\n{$more}\r\n";
    fwrite($slow, $ask('/v1/large').$ask('/_fake/health', "Connection: close\r\n"));
    usleep(200_000);

    $other = askRunning('GET', "{$this->stripe['url']}/_fake/health");
    $answers = (string) stream_get_contents($slow);

    expect($other->ok)->toBeTrue()
        ->and(substr_count($answers, 'a'))->toBeGreaterThanOrEqual(strlen($text))
        ->and($answers)->toEndWith('{"ok":true}');
});

// https://docs.stripe.com/issuing/controls/real-time-authorizations
it('asks an application about a purchase with an issued card, and waits for its answer', function (string $path, array $expected) {
    $stripe = $this->stripe['url'];
    if ($path !== '') {
        askRunning('POST', "{$stripe}/_fake/webhooks", json_encode(['url' => $this->app['url'].$path]));
    }
    askRunning('POST', "{$stripe}/_fake", json_encode([['asksAboutPurchases', true]]));
    $holder = askRunning('POST', "{$stripe}/v1/issuing/cardholders", 'name=Jenny&billing[address][line1]=1+Main+Street&billing[address][city]=Boston&billing[address][state]=MA&billing[address][postal_code]=02110&billing[address][country]=US')->id;
    $card = askRunning('POST', "{$stripe}/v1/issuing/cards", "cardholder={$holder}&currency=usd&type=virtual&status=active")->id;

    foreach ([1000, 9000] as $i => $amount) {
        $purchase = askRunning('POST', "{$stripe}/v1/test_helpers/issuing/authorizations", "card={$card}&amount={$amount}");
        expect([$purchase->approved, $purchase->request_history[0]->reason])->toBe($expected[$i]);
        if ($path === '/late') {
            break;
        }
    }
    if ($path === '/webhooks') {
        $webhooks = askRunning('GET', "{$stripe}/_fake/webhooks")->webhooks;
        expect($purchase->metadata->by)->toBe('us')
            ->and(array_column($webhooks, 'type'))->toContain('issuing_authorization.request', 'issuing_authorization.created');
    }
})->with([
    'an answer' => ['/webhooks', [[true, 'webhook_approved'], [false, 'webhook_declined']]],
    'too late' => ['/late', [[false, 'webhook_timeout']]],
    'no endpoint' => ['', [[false, 'webhook_timeout'], [false, 'webhook_timeout']]],
]);

it('waits for an application whose name nobody has yet', function () {
    $stripe = startServer('--forward-to=http://not-started-yet.invalid:3000/webhooks');
    try {
        askRunning('POST', "{$stripe['url']}/v1/customers");

        expect((string) fgets($stripe['pipes'][2]))->toContain('cannot find not-started-yet.invalid')
            ->and(askRunning('GET', "{$stripe['url']}/_fake/webhooks")->webhooks[0]->error)->toContain('cannot find not-started-yet.invalid');
    } finally {
        proc_terminate($stripe['process']);
        proc_close($stripe['process']);
    }
});

it('listens for other computers, with pages at the address for a browser', function () {
    $port = freePort();
    $stripe = startServer("--port={$port}", '--host=0.0.0.0', '--url=http://shop.test:8080/');
    $isHealthy = function (int $port): bool {
        exec(implode(' ', array_map(escapeshellarg(...), [...serverCommand(), "--port={$port}", '--host=0.0.0.0', '--health'])), $output, $code);

        return $code === 0;
    };
    try {
        $session = askRunning('POST', "http://127.0.0.1:{$port}/v1/checkout/sessions", 'mode=setup&currency=gbp&success_url=https://example.com');

        expect($stripe['url'])->toBe('http://shop.test:8080')
            ->and($session->url)->toStartWith('http://shop.test:8080/c/pay/')
            ->and($isHealthy($port))->toBeTrue()
            ->and($isHealthy(freePort()))->toBeFalse();
    } finally {
        proc_terminate($stripe['process']);
        proc_close($stripe['process']);
    }
});

it('refuses an address for a browser that the server would not answer to', function () {
    $process = proc_open([...serverCommand(), '--url=https://stripe.example.com'], [2 => ['pipe', 'w']], $pipes);

    expect((string) stream_get_contents($pipes[2]))->toContain('does not answer to stripe.example.com')->and(proc_close($process))->toBe(1);
});

it('starts with a catalogue, and can be copied from as Stripe can', function () {
    $file = dirname(__DIR__).'/Fixtures/stripe-catalogue.json';
    $server = startServer("--catalogue={$file}");
    $copy = tempnam(sys_get_temp_dir(), 'catalogue');
    unlink($copy);
    $ids = fn (string $file): array => array_map(fn (array $all): array => array_column($all, 'id'), json_decode((string) file_get_contents($file), true));

    try {
        expect((new CatalogueCopy('sk_test_one', $server['url']))->into($copy, true))->toStartWith('Copied 2 products, 4 prices and 1 meter to')
            ->and($ids($copy))->toBe($ids($file))
            ->and(json_decode((string) file_get_contents($copy))->prices[1]->currency_options->eur->tiers[0]->unit_amount)->toBe(1);

        // Over the file that it wrote, without the archived price. The product of an active price stays, although it is archived.
        expect((new CatalogueCopy('sk_test_one', $server['url']))->into($copy, false))->toStartWith('Copied 2 products, 3 prices and 1 meter to');
    } finally {
        proc_terminate($server['process']);
        @unlink($copy);
    }
});

it('explains what is wrong with a command about a catalogue', function (array $arguments, string $problem) {
    $environment = array_diff_key(getenv(), array_flip(CatalogueCopy::KEYS));
    $process = proc_open([...serverCommand(), ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment + ['STRIPE_SECRET_KEY' => $problem === 'STRIPE_SECRET_KEY' ? '' : 'sk_live_one']);

    expect(stream_get_contents($pipes[2]))->toContain($problem)
        ->and(proc_close($process))->toBe(1);
})->with([
    'no key' => [['copy-catalogue'], 'STRIPE_SECRET_KEY'],
    'a live key' => [['copy-catalogue'], 'refuses to run with a live Stripe key'],
    'two files' => [['copy-catalogue', 'one.json', 'two.json'], 'Usage:'],
    'no such file' => [['--catalogue=/nowhere.json'], 'no catalogue to read at /nowhere.json'],
]);

it('sends a webhook twice at the same moment, without waiting for the first answer', function () {
    $application = stream_socket_server('tcp://127.0.0.1:0');
    askRunning('POST', "{$this->stripe['url']}/_fake/webhooks", (string) json_encode(['url' => 'http://'.stream_socket_get_name($application, false)]));
    askRunning('POST', "{$this->stripe['url']}/_fake", (string) json_encode([['webhooksArrive', 'at_once']]));
    askRunning('POST', "{$this->stripe['url']}/v1/customers");

    // Both have arrived before one is answered.
    $connections = [stream_socket_accept($application, 10), stream_socket_accept($application, 10)];
    $events = [];
    foreach ($connections as $connection) {
        $length = 0;
        while (($line = trim((string) fgets($connection))) !== '') {
            $length = preg_match('/^content-length: (\d+)/i', $line, $match) === 1 ? (int) $match[1] : $length;
        }
        $events[] = json_decode((string) stream_get_contents($connection, $length))->id;
    }
    foreach ($connections as $connection) {
        fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n");
        fclose($connection);
    }

    expect($events[0])->toBe($events[1])
        ->and(array_column(askRunning('GET', "{$this->stripe['url']}/_fake/webhooks")->webhooks, 'delivered'))->toBe([true, true]);
});
