<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Server;

use JonoBuilds\StripeFake\ApiVersion;
use JonoBuilds\StripeFake\ChargeLimits;
use JonoBuilds\StripeFake\Clock;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\PageAddresses;
use JonoBuilds\StripeFake\Pages\Html;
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
 * GET /_fake/webhooks answers how the deliveries went, once all have ended. POST /_fake/webhooks/retry first repeats those that failed.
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

    /** @var array<string, float> When something happens by itself for a key, for those whose time runs. */
    private array $alarms = [];

    /**
     * @param  array<string, string>  $forwards  Addresses that get every event of every key, with the secret to sign with.
     * @param  string  $address  Where a browser finds the server.
     * @param  float|null  $speed  How many seconds pass in one, for every key. Null when time does not pass by itself.
     */
    public function __construct(#[SensitiveParameter] private readonly array $forwards = [], private readonly string $address = 'http://127.0.0.1:12111', private readonly ?float $speed = null) {}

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
        return array_merge(...array_map(fn (Webhooks $of): array => $of->due(), array_values($this->webhooks)));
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

        if (PageAddresses::isPage($path)) {
            return $this->show($path, $request);
        }

        $key = $request->key();
        if ($key === '') {
            return Answer::error(401, 'invalid_request_error', 'You did not provide an API key.');
        }
        if (preg_match('/^(sk|rk)_live_/', $key) === 1) {
            return Answer::error(401, 'invalid_request_error', 'stripe-fake refuses live keys. Use a test key.');
        }

        try {
            if ($path === '/_fake' && $request->method === 'DELETE') {
                $problems = isset($this->fakes[$key]) ? $this->fakes[$key]->problems() : [];
                ($this->webhooks[$key] ?? null)?->forget();
                unset($this->fakes[$key], $this->takesSmallAmounts[$key], $this->webhooks[$key], $this->alarms[$key]);

                return Answer::json(200, ['problems' => $problems]);
            }

            if (str_starts_with($path, '/_fake/webhooks')) {
                return $this->answerAboutWebhooks("{$request->method} {$path}", $request, $key);
            }

            return $this->as($key, fn (StripeFake $fake): Answer => $path === '/_fake'
                ? Answer::json(200, ['result' => $this->callInTime($fake, json_decode($request->body, true, flags: JSON_THROW_ON_ERROR))])
                : $this->askStripe($fake, $request, $key));
        } catch (ApiConnectionException) {
            return null;
        } catch (JsonException $wrong) {
            return Answer::error(400, 'invalid_request_error', 'The body is not JSON: '.$wrong->getMessage());
        } catch (StripeFakeException $problem) {
            return Answer::error(501, 'stripe_fake_error', $problem->getMessage());
        } catch (Throwable $bug) {
            return Answer::error(500, 'stripe_fake_error', $bug::class.': '.$bug->getMessage().' in '.basename($bug->getFile()).':'.$bug->getLine());
        }
    }

    /** A page needs no key. Whoever knows its address may open it, as with Stripe. */
    private function show(string $path, Request $request): Answer
    {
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
            if ($this->speed !== null) {
                $this->fakes[$key]->timeRuns($this->speed);
            }
        }

        return $this->fakes[$key];
    }

    private function webhooksOf(string $key): Webhooks
    {
        return $this->webhooks[$key] ??= new Webhooks($this->fakeOf($key)->outbox(), $this->forwards);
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

        [$body, $status, $answered] = $fake->answer($request->method, "http://localhost{$request->target}", $lines, $request->params());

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
