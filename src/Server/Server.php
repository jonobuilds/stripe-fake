<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Server;

use JonoBuilds\StripeFake\ApiVersion;
use JonoBuilds\StripeFake\ChargeLimits;
use JonoBuilds\StripeFake\Clock;
use JonoBuilds\StripeFake\Exceptions\Interrupted;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Id;
use JonoBuilds\StripeFake\Library;
use JonoBuilds\StripeFake\PageAddresses;
use JonoBuilds\StripeFake\Pages\Html;
use JonoBuilds\StripeFake\Pages\StripeJs;
use JonoBuilds\StripeFake\Pages\Words;
use JonoBuilds\StripeFake\StripeError;
use JonoBuilds\StripeFake\StripeFake;
use JsonException;
use ReflectionMethod;
use SensitiveParameter;
use Stripe\Exception\ApiConnectionException;
use Throwable;

/**
 * Answers Stripe's API for programs in any language. Every test key has a Stripe of its own.
 *
 * POST /_fake calls the methods of the StripeFake class: a list of steps, each a method and its arguments.
 * [["subscription", "sub_123"], ["renews"]] is $stripe->subscription('sub_123')->renews().
 *
 * DELETE /_fake forgets what a key has made, and answers with what its test should fail on.
 *
 * POST /_fake/webhooks sends every event of a key to an address: {"url": "http://localhost:3000/webhooks", "secret": "whsec_test"}.
 *
 * GET /_fake/webhooks answers how the deliveries went, once all have ended. POST /_fake/webhooks/retry first repeats those that failed, which
 * Stripe also does by itself while time passes.
 *
 * It also shows the pages that Stripe has for customers, such as that of Checkout, to a browser. The addresses in its answers lead there.
 *
 * @internal
 */
final class Server
{
    /** What webhooks are signed with when nobody chose a secret. */
    public const SECRET = 'whsec_test';

    private const HEADERS = [
        'authorization' => 'Authorization',
        'stripe-version' => 'Stripe-Version',
        'idempotency-key' => 'Idempotency-Key',
        'stripe-account' => 'Stripe-Account',
        'stripe-context' => 'Stripe-Context',
    ];

    /** @var array<string, StripeFake> By API key. */
    private array $fakes = [];

    /** @var array<string, bool> Whether each takes small amounts, which the library keeps for the whole process. */
    private array $takesSmallAmounts = [];

    /** @var array<string, Webhooks> By API key. */
    private array $webhooks = [];

    /** @var array<string, string> The links that somebody agreed to on the page, by the code that they got. The key of the platform that uses it is not known before. */
    private array $agreed = [];

    /** @var array<string, float> When something happens by itself for a key, for those whose time runs. */
    private array $alarms = [];

    /**
     * @param  array<string, string>  $forwards  Addresses that get every event of every key, with the secret to sign with.
     * @param  string  $address  Where a browser finds the server.
     * @param  float|null  $speed  How many seconds pass in one, for every key. Null when time does not pass by itself.
     * @param  array<array-key, mixed>|null  $catalogue  The products and prices that every key begins with, as hasCatalogue() takes them.
     */
    public function __construct(#[SensitiveParameter] private readonly array $forwards = [], private readonly string $address = 'http://127.0.0.1:12111', private readonly ?float $speed = null, private readonly ?array $catalogue = null) {}

    /** Does what Stripe does by itself, for the keys whose time runs. */
    public function keepTime(): void
    {
        foreach ($this->alarms as $key => $alarm) {
            if ($alarm <= microtime(true)) {
                try {
                    $this->as((string) $key, fn (StripeFake $fake) => $fake->catchUp());
                } catch (Throwable) {
                    // The key has it among its problems, and its time no longer runs.
                }
            }
        }
    }

    /** How many seconds until something happens by itself, or null when nothing will. */
    public function patience(): ?float
    {
        return $this->alarms === [] ? null : max(0.0, min($this->alarms) - microtime(true));
    }

    /** @return list<Delivery> The webhooks to send now. */
    public function due(): array
    {
        foreach ($this->webhooks as $key => $of) {
            foreach ($this->fakes[$key]->purchasesThatWait() as $id) {
                $said = $of->answerAbout($id);
                if ($said !== null) {
                    $this->as((string) $key, fn (StripeFake $fake) => $fake->decidePurchase($id, ...$said));
                }
            }
        }
        $due = array_merge(...array_map(fn (Webhooks $of): array => $of->due(), array_values($this->webhooks)));
        foreach ($this->webhooks as $key => $of) {
            if ($of->haveFailed()) {
                $this->as((string) $key, fn () => $of->noteFailures());
            }
        }

        return $due;
    }

    /** Null when the connection should break instead. */
    public function answer(Request $request): Answer|Later|null
    {
        if (! $request->isForThisComputer()) {
            return Answer::error(403, 'invalid_request_error', "stripe-fake does not answer to this name, because a website could use it that way. Use {$this->address} instead.");
        }

        $path = (string) parse_url("http://localhost{$request->target}", PHP_URL_PATH);
        if ($path === '/_fake/health') {
            return Answer::json(200, ['ok' => true]);
        }

        if (str_starts_with($path, '/files/')) {
            return $this->moveFile($path, $request);
        }

        if (PageAddresses::isPage($path)) {
            return $this->show($path, $request);
        }
        if (preg_match('#^/(express/)?oauth/(v2/)?authorize$#', $path) === 1) {
            return $this->askToConnect($request);
        }
        if (preg_match('#^/(?:(v3)/?|([a-z0-9]+)/stripe\.js)$#', $path, $match) === 1) {
            return new Answer(200, StripeJs::script($match[2] ?? $match[1], $this->address), ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => 'no-store']);
        }
        if (preg_match('#^/v\d(\.\d+)?/connect\.js$#', $path) === 1) {
            return new Answer(200, StripeJs::connect($this->address), ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => 'no-store']);
        }
        if ($path === '/_fake/elements') {
            return $this->answerPage($request);
        }

        $key = $request->key();
        if ($key === '') {
            return Answer::error(401, 'invalid_request_error', 'You did not provide an API key.');
        }
        if (preg_match('/^(sk|rk)_live_/', $key) === 1) {
            return Answer::error(401, 'invalid_request_error', 'stripe-fake refuses live keys. Use a test key.');
        }

        try {
            $token = $key;
            foreach (isset($this->fakes[$key]) ? [] : $this->fakes as $platform => $fake) {
                $key = $fake->gave($token) ? (string) $platform : $key;
            }
            if ($path === '/_fake' && $request->method === 'DELETE') {
                $problems = isset($this->fakes[$key]) ? $this->fakes[$key]->problems() : [];
                ($this->webhooks[$key] ?? null)?->forget();
                unset($this->fakes[$key], $this->takesSmallAmounts[$key], $this->webhooks[$key], $this->alarms[$key]);

                return Answer::json(200, ['problems' => $problems]);
            }

            if (str_starts_with($path, '/_fake/webhooks')) {
                return $this->answerAboutWebhooks("{$request->method} {$path}", $request, $key);
            }

            if ($request->method === 'GET' && preg_match('#^/v1/files/(\w+)/contents$#', $path, $match) === 1) {
                Words::hear('');

                return $this->as($key, fn (StripeFake $fake): Answer => $fake->pages()->file($match[1], $request->headers['stripe-account'] ?? null));
            }

            Words::hear('');
            $answer = $this->as($key, fn (StripeFake $fake): Answer => $path === '/_fake'
                ? Answer::json(200, ['result' => $this->callInTime($fake, json_decode($request->body, true, flags: JSON_THROW_ON_ERROR))])
                : $this->askStripe($fake, $request, $token));

            return $request->method === 'POST' && str_starts_with($path, '/v1/test_helpers/issuing/authorizations') ? $this->onceDecided($answer, $request, $key) : $answer;
        } catch (ApiConnectionException|Interrupted) {
            return null;
        } catch (JsonException $wrong) {
            return Answer::error(400, 'invalid_request_error', 'The body is not JSON: '.$wrong->getMessage());
        } catch (StripeError $refusal) {
            $told = $refusal->toResponse();

            return Answer::json($told->status, $told->body);
        } catch (StripeFakeException $problem) {
            return Answer::error(501, 'stripe_fake_error', $problem->getMessage());
        } catch (Throwable $bug) {
            return Answer::error(500, 'stripe_fake_error', $bug::class.': '.$bug->getMessage().' in '.basename($bug->getFile()).':'.$bug->getLine());
        }
    }

    /** A purchase with an issued card waits for what the application answers to the webhook about it. */
    private function onceDecided(Answer $answer, Request $request, string $key): Answer|Later
    {
        $fake = $this->fakes[$key];
        $made = json_decode($answer->body);
        $id = is_object($made) && is_string($made->id ?? null) ? $made->id : '';
        if (! in_array($id, $fake->purchasesThatWait(), true)) {
            return $answer;
        }

        return new Later(fn (): ?Answer => match (true) {
            ($this->fakes[$key] ?? null) !== $fake => $answer, // The test is over.
            in_array($id, $fake->purchasesThatWait(), true) => null,
            default => $this->as($key, fn (): Answer => $this->askStripe($fake, new Request('GET', "/v1/issuing/authorizations/{$id}", $request->headers, ''), $key)),
        });
    }

    /**
     * The page where the owner of an account lets a platform use it.
     *
     * @link https://docs.stripe.com/connect/oauth-standard-accounts
     */
    private function askToConnect(Request $request): Answer
    {
        $link = "{$this->address}{$request->target}";
        $does = $request->method === 'POST' ? Html::text($request->params(), 'do') : '';
        $isAgreed = $does === 'connect';
        try {
            $code = Id::make('ac');
            // Also before anybody chose, so that a wrong link says so at once.
            $back = StripeFake::separate($this->address)->oauth()->answer($link, $isAgreed, code: $code);
        } catch (StripeFakeException $wrong) {
            return Html::say('This link does not work', $wrong->getMessage(), status: 400);
        }
        if ($isAgreed) {
            $this->agreed[$code] = $link;
        }

        return in_array($does, ['connect', 'cancel'], true) ? Html::go($back) : Html::page('Connect your account', '<div class="box"><h1>Connect your account</h1>'
            .'<p>This application wants to use your Stripe account. If you agree, it gets a new test account that can take payments.</p>'
            .'<div class="actions">'.Html::button('Connect my Stripe account', 'connect', isMain: true).Html::button('Cancel', 'cancel').'</div></div>', isNarrow: true);
    }

    /** The file of a product catalogue import, which goes to its address without a key. */
    private function moveFile(string $path, Request $request): Answer
    {
        foreach (array_keys($this->fakes) as $key) {
            $done = $this->as((string) $key, fn (StripeFake $fake): ?array => $fake->catalogueFileAt($path, $request->method, $request->body));
            if ($done !== null) {
                return new Answer($done[0], $done[1], ['Content-Type' => 'text/csv']);
            }
        }

        return new Answer(403, '', ['Content-Type' => 'text/plain']);
    }

    /** A page needs no key. Whoever knows its address may open it, as with Stripe. */
    private function show(string $path, Request $request): Answer
    {
        Words::hear($request->headers['accept-language'] ?? '');
        foreach ($this->fakes as $key => $fake) {
            if ($fake->pages()->at($path) !== null) {
                parse_str((string) parse_url("http://localhost{$request->target}", PHP_URL_QUERY), $query);
                try {
                    return $this->as((string) $key, function (StripeFake $fake) use ($path, $request, $query): Answer {
                        $fake->catchUp(); // Such as a Checkout page that has expired since.
                        $page = $fake->pages()->at($path);

                        return $page === null ? $this->gone() : $page($request->method, $query, $request->params());
                    });
                } catch (Throwable $bug) {
                    return Html::say('stripe-fake has a problem', $bug::class.': '.$bug->getMessage().' in '.basename($bug->getFile()).':'.$bug->getLine(), status: 500);
                }
            }
        }

        return $this->gone();
    }

    /**
     * What stripe.js asks from a page of the application, which is at another address than the server. It has a publishable key, as with
     * Stripe, and can do no more than that allows.
     */
    private function answerPage(Request $request): ?Answer
    {
        $headers = ['Content-Type' => 'application/json', 'Access-Control-Allow-Origin' => '*'];
        if ($request->method !== 'POST') {
            return new Answer($request->method === 'OPTIONS' ? 200 : 405, '{}', $headers + ['Access-Control-Allow-Headers' => 'content-type', 'Access-Control-Allow-Methods' => 'POST']);
        }
        try {
            $asked = json_decode($request->body, true, flags: JSON_THROW_ON_ERROR);
            $asked = is_array($asked) ? Library::named($asked) : [];
            $key = $this->secretKeyFor(Html::text($asked, 'key'), array_filter([Html::text($asked, 'secret'), Html::text($asked, 'customerSession')], fn (string $secret): bool => $secret !== ''));

            return new Answer(200, $this->as($key, fn (StripeFake $fake): string => $fake->answerBrowser($asked)), $headers);
        } catch (ApiConnectionException) {
            return null;
        } catch (JsonException|StripeFakeException $problem) {
            return new Answer(200, json_encode(['error' => ['type' => 'api_error', 'code' => 'stripe_fake_problem', 'message' => $problem->getMessage()]], JSON_THROW_ON_ERROR), $headers);
        } catch (Throwable $bug) {
            return new Answer(200, json_encode(['error' => ['type' => 'api_error', 'code' => 'stripe_fake_problem', 'message' => $bug::class.': '.$bug->getMessage().' in '.basename($bug->getFile()).':'.$bug->getLine()]], JSON_THROW_ON_ERROR), $headers);
        }
    }

    /**
     * The secret key of the application whose page this is. A client secret says it. Without one, the publishable key does: pk_test_shop
     * goes with sk_test_shop, and the keys of a real account begin alike.
     *
     * @param  array<string>  $secrets
     */
    private function secretKeyFor(string $publishable, #[SensitiveParameter] array $secrets): string
    {
        foreach ($this->fakes as $key => $fake) {
            foreach ($secrets as $secret) {
                if ($fake->knowsSecret($secret)) {
                    return (string) $key;
                }
            }
        }
        if (preg_match('/^pk_test_(.+)$/', $publishable, $match) !== 1) {
            throw new StripeFakeException(str_starts_with($publishable, 'pk_live_') ? 'stripe-fake refuses live keys. Use a test key.' : 'This is no publishable test key. Use one such as pk_test_shop, with sk_test_shop on your server.');
        }
        foreach (["sk_test_{$match[1]}", "rk_test_{$match[1]}"] as $key) {
            if (isset($this->fakes[$key])) {
                return $key;
            }
        }
        $account = strlen($match[1]) > 40 ? substr($match[1], 0, 16) : null;
        $keys = array_map(strval(...), array_keys($this->fakes));
        $own = $account === null ? [] : array_values(array_filter($keys, fn (string $key): bool => substr($key, strlen('sk_test_'), 16) === $account));

        return match (true) {
            count($own) === 1 => $own[0],
            count($keys) === 1 => $keys[0],
            default => "sk_test_{$match[1]}",
        };
    }

    private function gone(): Answer
    {
        return Html::say('This page is gone', 'The server does not know it. It forgets everything when it stops, and when a test ends.', status: 404);
    }

    private function answerAboutWebhooks(string $endpoint, Request $request, string $key): Answer|Later
    {
        $webhooks = $this->webhooksOf($key);
        if ($endpoint === 'POST /_fake/webhooks') {
            $given = json_decode($request->body, true, flags: JSON_THROW_ON_ERROR);
            $url = is_array($given) ? $given['url'] ?? null : null;
            $secret = is_array($given) ? $given['secret'] ?? self::SECRET : null;
            if (! is_string($url) || ! is_string($secret) || trim($secret) === '') {
                return Answer::error(400, 'invalid_request_error', 'Send the address and the secret to sign with, such as {"url": "http://localhost:3000/webhooks", "secret": "'.self::SECRET.'"}.');
            }
            try {
                Address::of($url);
            } catch (StripeFakeException $wrong) {
                return Answer::error(400, 'invalid_request_error', $wrong->getMessage());
            }
            $webhooks->forward($url, $secret);

            return Answer::json(200, ['url' => $url]);
        }
        if (! in_array($endpoint, ['GET /_fake/webhooks', 'POST /_fake/webhooks/retry'], true)) {
            return Answer::error(404, 'invalid_request_error', "There is no {$endpoint}.");
        }
        if ($request->method === 'POST') {
            $webhooks->retry();
        }

        return new Later(fn (): ?Answer => $webhooks->areOver() ? Answer::json(200, ['webhooks' => $webhooks->toArray()]) : null);
    }

    private function fakeOf(string $key): StripeFake
    {
        if (! isset($this->fakes[$key])) {
            $this->fakes[$key] = StripeFake::separate($this->address);
            if ($this->catalogue !== null) {
                $this->fakes[$key]->hasCatalogue($this->catalogue);
            }
            if ($this->speed !== null) {
                $this->fakes[$key]->timeRuns($this->speed);
            }
        }

        return $this->fakes[$key];
    }

    private function webhooksOf(string $key): Webhooks
    {
        if (! isset($this->webhooks[$key])) {
            $fake = $this->fakeOf($key);
            $fake->expect($this->webhooks[$key] = new Webhooks($fake->outbox(), $this->forwards, $fake->arrivals()));
        }

        return $this->webhooks[$key];
    }

    /**
     * @template T
     *
     * @param  callable(StripeFake): T  $code
     * @return T
     */
    private function as(string $key, callable $code): mixed
    {
        $fake = $this->fakeOf($key);
        ChargeLimits::acceptSmall($this->takesSmallAmounts[$key] ?? false);
        $clock = Clock::use($fake->clock());
        try {
            return $code($fake);
        } finally {
            $this->takesSmallAmounts[$key] = ChargeLimits::acceptsSmall();
            $this->webhooksOf($key)->gather(); // Also when the answer gets lost.
            $wait = $fake->secondsUntilNext();
            if ($wait === null) {
                unset($this->alarms[$key]);
            } else {
                $this->alarms[$key] = microtime(true) + $wait;
            }
            Clock::use($clock);
        }
    }

    private function askStripe(StripeFake $fake, Request $request, string $key): Answer
    {
        $headers = ['authorization' => "Bearer {$key}"] + $request->headers;
        // Stripe uses the default version of the account when a request names none.
        $headers['stripe-version'] ??= ApiVersion::newest()->value;
        $lines = [];
        foreach (array_intersect_key($headers, self::HEADERS) as $name => $value) {
            $lines[] = self::HEADERS[$name].": {$value}";
        }

        $code = Html::text($request->params(), 'code');
        if (isset($this->agreed[$code]) && str_ends_with((string) parse_url("http://localhost{$request->target}", PHP_URL_PATH), '/oauth/token')) {
            $fake->oauth()->answer($this->agreed[$code], true, code: $code);
            unset($this->agreed[$code]);
        }

        [$body, $status, $answered] = $fake->answer($request->method, "http://localhost{$request->target}", $lines, $request->params());

        // A program can use another name for the server than a browser, such as that of a container.
        $host = $request->headers['host'] ?? '';
        if (preg_match('/^[\w.:\[\]-]+$/D', $host) === 1 && $host !== preg_replace('#^https?://#', '', $this->address)) {
            $body = PageAddresses::filesAt($body, $this->address, "http://{$host}");
        }

        return new Answer($status, $body, $answered);
    }

    /** What Stripe did by itself comes before what the test does now. */
    private function callInTime(StripeFake $fake, mixed $steps): mixed
    {
        $fake->catchUp();

        return $this->call($fake, $steps);
    }

    private function call(StripeFake $fake, mixed $steps): mixed
    {
        if (! is_array($steps) || $steps === [] || ! array_is_list($steps)) {
            throw new StripeFakeException('Send a list of steps, such as [["nextConfirmation"], ["declines", "insufficient_funds"]].');
        }
        $on = $fake;
        foreach ($steps as $step) {
            $step = is_array($step) ? $step : [];
            $name = array_shift($step);
            $method = is_string($name) && is_object($on) && method_exists($on, $name) ? new ReflectionMethod($on, $name) : null;
            if ($method === null || ! $method->isPublic() || $method->isStatic() || $method->isConstructor() || str_contains((string) $method->getDocComment(), '@internal')) {
                throw new StripeFakeException('There is no public method '.json_encode($name).' on '.get_debug_type($on).'.');
            }
            $on = $method->invokeArgs($on, $step);
        }

        return $on;
    }
}
