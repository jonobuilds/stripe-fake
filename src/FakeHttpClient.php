<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\LiveKeyRefused;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\Pages\StripeJs;
use SensitiveParameter;
use stdClass;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\StreamingClientInterface;
use Stripe\Util\CaseInsensitiveArray;

/**
 * Stands in for stripe-php's CurlClient. The two optional arguments of request() do not exist in
 * stripe-php 12, and PHP lets an implementation add them, so one class fits every supported release.
 *
 * @internal
 */
final class FakeHttpClient implements ClientInterface, StreamingClientInterface
{
    /** @var list<RecordedRequest> */
    public array $requests = [];

    /** @var list<string> */
    public array $problems = [];

    /** @var (Closure(): void)|null What Stripe did by itself since the last request, when time runs. */
    public ?Closure $catchUp = null;

    /** @var array<string, Response> */
    private array $customResponses = [];

    /** @var array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> By pattern, the fixed paths before those with an ID. */
    private readonly array $routes;

    /** @param  list<Endpoints>  $endpoints */
    public function __construct(
        array $endpoints,
        private readonly Expansion $expansion,
        private readonly Events $events,
        private readonly OutcomeQueue $failures,
        private readonly Accounts $accounts,
        private readonly PageAddresses $pages = new PageAddresses,
        private readonly IdempotencyKeys $idempotencyKeys = new IdempotencyKeys,
    ) {
        $routes = array_merge(...array_map(fn (Endpoints $some): array => $some->routes(), $endpoints));
        uksort($routes, fn (string $one, string $other): int => substr_count($one, '{id}') <=> substr_count($other, '{id}'));
        $patterns = array_map(fn (string $route): string => '#^'.str_replace('{id}', '([^/]+)', $route).'$#', array_keys($routes));
        $this->routes = array_combine($patterns, array_values($routes));
    }

    public function respondTo(string $method, string $path, Response $response): void
    {
        $this->customResponses[strtoupper($method).' '.$path] = $response;
    }

    /**
     * @param  string  $method
     * @param  string  $absUrl
     * @param  array<array-key, mixed>  $headers
     * @param  array<array-key, mixed>  $params
     * @param  bool  $hasFile
     * @param  string  $apiMode
     * @param  int|null  $maxNetworkRetries
     * @return array{string, int, CaseInsensitiveArray}
     */
    public function request($method, $absUrl, #[SensitiveParameter] $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        if ($this->catchUp !== null) {
            ($this->catchUp)();
        }

        return $this->reportingProblems(function () use ($method, $absUrl, $headers, $params, $maxNetworkRetries): array {
            $request = $this->record($method, $absUrl, $headers, $params, $maxNetworkRetries);
            $id = Id::make('req'); // https://docs.stripe.com/api/request_ids

            try {
                $response = $this->answer($request, $id);
            } catch (StripeError $error) {
                $response = $error->toResponse();
            }

            if ($response->isLost) {
                throw LostConnection::after($request);
            }

            return [
                $this->pages->in(json_encode($response->body === [] ? new stdClass : $response->body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)),
                $response->status,
                new CaseInsensitiveArray([
                    'Content-Type' => 'application/json',
                    'Request-Id' => $id,
                    ...$response->headers,
                    ...($response->isReplay ? ['Idempotent-Replayed' => 'true'] : []), // https://docs.stripe.com/error-low-level#idempotency
                ]),
            ];
        });
    }

    /**
     * What a page asks with a publishable key. Your application made no such request, so none is recorded.
     *
     * @param  callable(ApiVersion): array<string, mixed>  $code
     */
    public function fromBrowser(callable $code): string
    {
        return $this->reportingProblems(function () use ($code): string {
            $version = $this->events->latestVersion() ?? ApiVersion::newest();
            try {
                $body = $this->events->during(Id::make('req'), null, $version, fn (): array => $code($version));
            } catch (StripeError $error) {
                $body = ['error' => StripeJs::publicError($error->error)];
            }

            return $this->pages->in(json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        });
    }

    /**
     * @param  string  $method
     * @param  string  $absUrl
     * @param  array<array-key, mixed>  $headers
     * @param  array<array-key, mixed>  $params
     * @param  bool  $hasFile
     * @param  callable  $readBodyChunkCallable
     * @param  mixed  $apiMode
     * @param  int|null  $maxNetworkRetries
     */
    public function requestStream($method, $absUrl, #[SensitiveParameter] $headers, $params, $hasFile, $readBodyChunkCallable, $apiMode = 'v1', $maxNetworkRetries = null): never
    {
        $this->reportingProblems(function () use ($method, $absUrl, $headers, $params): never {
            $request = $this->record($method, $absUrl, $headers, $params, null);

            throw UnsupportedRequest::streaming($request->method, $request->path);
        });
    }

    /**
     * Application code may catch any exception, so every problem is also kept for the end of the test.
     *
     * @template T
     *
     * @param  callable(): T  $code
     * @return T
     */
    private function reportingProblems(callable $code): mixed
    {
        try {
            return $code();
        } catch (StripeFakeException $problem) {
            $this->problems[] = $problem->getMessage();

            throw $problem;
        }
    }

    /**
     * @param  array<array-key, mixed>  $headers
     * @param  array<array-key, mixed>  $params
     */
    private function record(string $method, string $url, #[SensitiveParameter] array $headers, array $params, ?int $maxNetworkRetries): RecordedRequest
    {
        foreach ($headers as $line) {
            if (is_string($line) && preg_match('/^Authorization: Bearer (.+)$/i', $line, $match) === 1) {
                $key = ApiKey::from($match[1]);
                if ($key->isLive) {
                    throw LiveKeyRefused::key($key->redacted);
                }
            }
        }

        return $this->requests[] = RecordedRequest::fromStripePhp($method, $url, $headers, $params, $maxNetworkRetries);
    }

    private function answer(RecordedRequest $request, string $id): Response
    {
        $custom = $this->customResponses["{$request->method} {$request->path}"] ?? null;
        if ($custom !== null) {
            return $this->plannedFailure($request) ?? $custom;
        }

        // https://docs.stripe.com/api-v2-overview There is no expand below /v2.
        $isBelowV2 = str_starts_with($request->path, '/v2/');
        // The endpoints that can expand what they return never see this parameter.
        $endpoint = $this->endpoint(Expansion::isOffered($request) && ! $isBelowV2 ? $request->without('expand') : $request) ?? throw UnsupportedRequest::endpoint($request->method, $request->path);

        if ($request->header('Stripe-Context') !== null && ! $request->takesContext()) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'the Stripe-Context header');
        }
        // https://docs.stripe.com/connect/authentication "which begins with the prefix acct_"
        if ($request->account() !== null && preg_match('/^acct_[A-Za-z0-9]+$/', $request->account()) !== 1) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'a Stripe-Account or Stripe-Context header that is not an account ID');
        }
        if ($request->account() !== null) {
            $request->takesContext() ? $this->accounts->ensureOpen($request->account()) : $this->accounts->ensureUsable($request->account());
        }

        $sent = (string) $request->header('Stripe-Version');

        $version = ApiVersion::tryFrom($sent) ?? SharedPaymentTokens::versionOf($request) ?? throw UnsupportedRequest::apiVersion($sent, ApiVersion::supported());

        // Before the idempotency keys, because such a failure is not saved: https://docs.stripe.com/error-low-level#content-errors
        $failure = $this->plannedFailure($request);
        if ($failure !== null) {
            return $failure;
        }

        $answer = fn (): Response => $this->events->during($id, $request->idempotencyKey, $version, function () use ($request, $endpoint, $version, $isBelowV2): Response {
            if ($isBelowV2) {
                return $endpoint($version);
            }
            $names = $this->expansion->requested($request, $version);

            return $this->expansion->apply($names, $endpoint($version), $request, $version);
        });

        if ($isBelowV2 && $request->idempotencyKey !== null && in_array($request->method, ['POST', 'DELETE'], true) && ! str_starts_with($request->path, '/v2/billing/')) {
            return $this->idempotencyKeys->answerBelowV2($request->idempotencyKey, $request, $answer, function (string $made) use ($request, $version): ?Response {
                $show = $this->endpoint($request->reading($made));

                return $show === null ? null : $show($version);
            });
        }

        // Keys only matter for POST: https://docs.stripe.com/api/idempotent_requests
        // Those of usage below /v2 count every request, also with a key that was used before. Checked in Stripe test mode on 2026-12-29.
        return $request->method === 'POST' && $request->idempotencyKey !== null && ! str_starts_with($request->path, '/v2/billing/')
            ? $this->idempotencyKeys->answer($request->idempotencyKey, $request, $answer)
            : $answer();
    }

    private function plannedFailure(RecordedRequest $request): ?Response
    {
        return match ($this->failures->take()?->outcome) {
            null => null,
            Outcome::LosesConnection => throw LostConnection::before($request),
            default => StripeError::rateLimited()->toResponse(),
        };
    }

    /** @return (callable(ApiVersion): Response)|null */
    private function endpoint(RecordedRequest $request): ?callable
    {
        foreach ($this->routes as $pattern => $answer) {
            if (preg_match($pattern, "{$request->method} {$request->path}", $match) === 1) {
                return fn (ApiVersion $version): Response => $answer($request, $version, urldecode($match[1] ?? ''), urldecode($match[2] ?? ''));
            }
        }

        return null;
    }
}
