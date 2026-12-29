<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Server;

use JonoBuilds\StripeFake\ApiVersion;
use JonoBuilds\StripeFake\ChargeLimits;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JsonException;
use ReflectionMethod;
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
 * @internal
 */
final class Server
{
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

    /** Null when the connection should break instead. */
    public function answer(Request $request): ?Answer
    {
        $path = (string) parse_url("http://localhost{$request->target}", PHP_URL_PATH);
        if ($path === '/_fake/health') {
            return Answer::json(200, ['ok' => true]);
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
                unset($this->fakes[$key], $this->takesSmallAmounts[$key]);

                return Answer::json(200, ['problems' => $problems]);
            }

            return $this->as($key, fn (StripeFake $fake): Answer => $path === '/_fake'
                ? Answer::json(200, ['result' => $this->call($fake, json_decode($request->body, true, flags: JSON_THROW_ON_ERROR))])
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

    /** @param  callable(StripeFake): Answer  $code */
    private function as(string $key, callable $code): Answer
    {
        $fake = $this->fakes[$key] ??= StripeFake::separate();
        ChargeLimits::acceptSmall($this->takesSmallAmounts[$key] ?? false);
        try {
            return $code($fake);
        } finally {
            $this->takesSmallAmounts[$key] = ChargeLimits::acceptsSmall();
        }
    }

    private function askStripe(StripeFake $fake, Request $request, string $key): Answer
    {
        $headers = ['authorization' => "Bearer {$key}"] + $request->headers;
        // Stripe uses the default version of the account when a request names none.
        $headers['stripe-version'] ??= ApiVersion::cases()[count(ApiVersion::cases()) - 1]->value;
        $lines = [];
        foreach (array_intersect_key($headers, self::HEADERS) as $name => $value) {
            $lines[] = self::HEADERS[$name].": {$value}";
        }

        [$body, $status, $answered] = $fake->answer($request->method, "http://localhost{$request->target}", $lines, $request->params());

        return new Answer($status, $body, $answered);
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
