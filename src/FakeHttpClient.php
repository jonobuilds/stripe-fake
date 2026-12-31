<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\LiveKeyRefused;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\Pages\ForBrowser;
use SensitiveParameter;
use stdClass;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\StreamingClientInterface;
use Stripe\Stripe;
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

    /** @var (Closure(): bool)|null Whether the test wants the saved answer to an earlier request to get lost as well. */
    public ?Closure $losesAgain = null;

    public ?OlderPaths $older = null;

    /** The customers that accounts below /v2 are too. */
    public ?AccountCustomers $customers = null;

    /** How the account is set up that this one answers for. */
    public ?AccountSettings $settings = null;

    /** @var array<string, self> Those that answer for other accounts, by secret key. */
    public array $others = [];

    /** @var array<string, Response> */
    private array $customResponses = [];

    /** The account of an organization that its key was used for. */
    private ?string $platform = null;

    /** @var array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> By pattern, the fixed paths before those with an ID. */
    private readonly array $routes;

    /** @param  list<Endpoints>  $endpoints */
    public function __construct(
        array $endpoints,
        private readonly Expansion $expansion,
        private readonly Events $events,
        private readonly OutcomeQueue $failures,
        private readonly Accounts $accounts,
        private readonly OAuth $oauth,
        private readonly PageAddresses $pages = new PageAddresses,
        private readonly IdempotencyKeys $idempotencyKeys = new IdempotencyKeys,
        public readonly Interruption $interruption = new Interruption,
    ) {
        $routes = array_merge(...array_map(fn (Endpoints $some): array => $some->routes(), $endpoints));
        uksort($routes, fn (string $one, string $other): int => substr_count($one, '{id}') <=> substr_count($other, '{id}'));
        $patterns = array_map(fn (string $route): string => '#^'.str_replace('{id}', '([^/]+)', $route).'$#', array_keys($routes));
        $this->routes = array_combine($patterns, array_values($routes));
    }

    /**
     * Answers that were never used although the application asked for nearly the same.
     *
     * @return list<string>
     */
    public function mistypedResponses(): array
    {
        $asked = array_map(fn (RecordedRequest $request): string => "{$request->method} {$request->path}", $this->requests);
        $problems = [];
        foreach (array_diff(array_keys($this->customResponses), $asked) as $unused) {
            foreach (array_diff($asked, array_keys($this->customResponses)) as $request) {
                if (self::isNearly($unused, $request)) {
                    $problems[] = "respondTo() has an answer for {$unused}, which was never used. Your application asked for {$request}.";
                    break;
                }
            }
        }

        return $problems;
    }

    /** Whether a word of the path has a letter or two more, less or different. IDs are never mistakes. */
    private static function isNearly(string $answered, string $asked): bool
    {
        [$method, $path] = explode(' ', $answered, 2);
        [$askedMethod, $askedPath] = explode(' ', $asked, 2);
        [$words, $askedWords] = [explode('/', $path), explode('/', $askedPath)];
        if ($method !== $askedMethod || count($words) !== count($askedWords)) {
            return false;
        }
        foreach ($words as $place => $word) {
            $other = $askedWords[$place];
            if ($word !== $other && (preg_match('/^[a-z_]{5,} [a-z_]{5,}$/', "{$word} {$other}") !== 1 || levenshtein($word, $other) > 2)) {
                return false;
            }
        }

        return true;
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
        $this->interruption->refuseIfStopped();
        $answer = $this->ask($method, $absUrl, $headers, $params, $hasFile, $apiMode, $maxNetworkRetries);
        $this->interruption->pass();

        return $answer;
    }

    /**
     * @param  array<array-key, mixed>  $headers
     * @param  array<array-key, mixed>  $params
     * @return array{string, int, CaseInsensitiveArray}
     */
    private function ask(string $method, string $absUrl, #[SensitiveParameter] array $headers, array $params, bool $hasFile, string $apiMode, ?int $maxNetworkRetries): array
    {
        $other = $this->others === [] ? null : $this->others[self::keyIn($headers)] ?? null;
        if ($other !== null) {
            return $other->request($method, $absUrl, $headers, $params, $hasFile, $apiMode, $maxNetworkRetries);
        }
        if ($this->catchUp !== null) {
            ($this->catchUp)();
        }

        return $this->withRetries(fn (?string $key): array => $this->attempt($method, $absUrl, $headers, $params, $maxNetworkRetries, $key), $maxNetworkRetries);
    }

    /**
     * Tries again when stripe-php's own client would, as often as the application has set it to, but without waiting in between.
     *
     * @link https://docs.stripe.com/error-low-level#network-errors
     *
     * @param  Closure(string|null): array{string, int, CaseInsensitiveArray}  $attempt  Takes the idempotency key that stripe-php adds.
     * @return array{string, int, CaseInsensitiveArray}
     */
    private function withRetries(Closure $attempt, ?int $maxNetworkRetries): array
    {
        $left = $maxNetworkRetries ?? Stripe::getMaxNetworkRetries();
        $key = Id::uuid(); // One for all attempts, so that Stripe does the work once.
        for ($retries = 0; ; $retries++, $left--) {
            try {
                $answer = $attempt($key);
            } catch (ApiConnectionException $lost) {
                if ($left > 0) {
                    continue;
                }
                throw LostConnection::retried($lost, $retries);
            }
            $wish = $answer[2]['Stripe-Should-Retry'] ?? null;
            if ($left <= 0 || $wish === 'false' || ($wish !== 'true' && $answer[1] !== 409 && $answer[1] < 500)) {
                return $answer;
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $headers
     * @param  array<array-key, mixed>  $params
     * @return array{string, int, CaseInsensitiveArray}
     */
    private function attempt(string $method, string $absUrl, #[SensitiveParameter] array $headers, array $params, ?int $maxNetworkRetries, ?string $key): array
    {
        return $this->reportingProblems(function () use ($method, $absUrl, $headers, $params, $maxNetworkRetries, $key): array {
            $request = $this->record($method, $absUrl, $headers, $params, $maxNetworkRetries);
            $id = Id::make('req'); // https://docs.stripe.com/api/request_ids

            try {
                $secret = self::keyIn($headers);
                $account = $this->oauth->accountOf($secret);
                if (! $this->oauth->isToken($secret) && $request->path !== '/v2/billing/meter_event_stream') { // The other takes the token of a session.
                    ApiKey::ensureSecret($secret, $request->method, $request->path, $request->params);
                }
                if ($account !== null && $account !== $this->accounts->ownId()) {
                    $request = $request->withContext($account);
                    array_splice($this->requests, -1, 1, [$request]);
                }
                $response = $this->answer($request, $id, $request->wouldHaveAutomaticIdempotencyKey ? $key : $request->idempotencyKey);
            } catch (StripeError $error) {
                $response = $this->logged($error, $id, $request)->toResponse();
            }

            if ($response->isLost || ($response->isReplay && $this->losesAgain !== null && ($this->losesAgain)())) {
                throw LostConnection::after($request);
            }

            return [
                $response->file ?? $this->pages->in(json_encode($response->body === [] ? new stdClass : Contents::cutOff($response->body), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)),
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
            $id = Id::make('req');
            try {
                $body = $this->events->during($id, null, $version, fn (): array => $code($version));
            } catch (StripeError $error) {
                $body = ['error' => ForBrowser::error($error->loggedAs($id, $this->accounts->ownId(), false)->error)];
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
     * @param  callable(string): mixed  $readBodyChunkCallable
     * @param  mixed  $apiMode
     * @param  int|null  $maxNetworkRetries
     * @return array{string|null, int, CaseInsensitiveArray}
     */
    public function requestStream($method, $absUrl, #[SensitiveParameter] $headers, $params, $hasFile, $readBodyChunkCallable, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        [$body, $status, $answered] = $this->request($method, $absUrl, $headers, $params, $hasFile, 'v1', $maxNetworkRetries);
        if ($status >= 300) {
            return [$body, $status, $answered]; // stripe-php makes an exception of it.
        }
        foreach (str_split($body, 16384) as $chunk) { // The most that curl gives at once.
            $readBodyChunkCallable($chunk);
        }

        return [null, $status, $answered];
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
            return ($this->settings ?? AccountSettings::current())->during($code(...));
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
        $key = ApiKey::from(self::keyIn($headers));
        if ($key->isLive) {
            throw LiveKeyRefused::key($key->redacted);
        }

        return $this->requests[] = RecordedRequest::fromStripePhp($method, $url, $headers, $params, $maxNetworkRetries);
    }

    /** @param  array<array-key, mixed>  $headers */
    private static function keyIn(#[SensitiveParameter] array $headers): string
    {
        foreach ($headers as $line) {
            if (is_string($line) && preg_match('/^Authorization: Bearer (.+)$/i', $line, $match) === 1) {
                return $match[1];
            }
        }

        return '';
    }

    private function answer(RecordedRequest $request, string $id, ?string $key): Response
    {
        $request = $this->inContext($request);
        $custom = $this->customResponses["{$request->method} {$request->path}"] ?? null;
        if ($custom !== null) {
            $planned = $this->plannedFailure($request);

            return $planned === null ? $custom : $planned(fn (): Response => $custom);
        }

        // https://docs.stripe.com/api-v2-overview There is no expand below /v2.
        $isBelowV2 = str_starts_with($request->path, '/v2/');
        // The endpoints that can expand what they return never see this parameter.
        $endpoint = $this->endpoint(Expansion::isOffered($request) && ! $isBelowV2 ? $request->without('expand') : $request) ?? throw UnsupportedRequest::endpoint($request->method, $request->path);

        // https://docs.stripe.com/connect/authentication "which begins with the prefix acct_"
        if ($request->account() !== null && preg_match('/^acct_[A-Za-z0-9]+$/', $request->account()) !== 1) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'a Stripe-Account or Stripe-Context header that is not an account ID');
        }
        if ($request->account() !== null) {
            $request->isAboutMoney() ? $this->accounts->ensureOpen($request->account()) : $this->accounts->ensureUsable($request->account());
        }

        // The endpoints that connect accounts are the same in every version.
        $sent = (string) ($request->header('Stripe-Version') ?? (str_starts_with($request->path, '/oauth/') ? ApiVersion::newest()->value : ''));

        $version = ApiVersion::tryFrom($sent) ?? SharedPaymentTokens::versionOf($request) ?? throw UnsupportedRequest::apiVersion($sent, ApiVersion::supported());

        // Before the idempotency keys, because such a failure is not saved: https://docs.stripe.com/error-low-level#content-errors
        $failure = $this->plannedFailure($request);

        $answer = fn (): Response => $this->events->during($id, $key, $version, function () use ($request, $endpoint, $version, $isBelowV2): Response {
            if ($isBelowV2) {
                return $endpoint($version);
            }
            RequestLimits::ensure($request);
            $asked = $request;
            $translated = $this->older?->translate($request) ?? $request;
            $translated = $request->account() === null ? $this->customers?->translate($translated, $version) ?? $translated : $translated;
            if ($translated !== $request) {
                $request = $translated;
                $endpoint = $this->endpoint(Expansion::isOffered($request) ? $request->without('expand') : $request) ?? $endpoint;
            }
            $names = $this->expansion->requested($request, $version);
            $response = $this->expansion->apply($names, $endpoint($version), $request, $version);

            return $asked === $request ? $response : $this->older?->finished($response, $asked) ?? $response;
        });
        if ($failure !== null) {
            $work = $answer;
            $answer = fn (): Response => $failure($work); // Stripe repeats an error of its own for the same key.
        }
        $answer = function () use ($answer, $id, $request): Response {
            try {
                return $answer();
            } catch (StripeError $error) {
                throw $this->logged($error, $id, $request);
            }
        };

        if ($isBelowV2 && $key !== null && in_array($request->method, ['POST', 'DELETE'], true) && ! str_starts_with($request->path, '/v2/billing/')) {
            return $this->idempotencyKeys->answerBelowV2($key, $request, $answer, function (string $made) use ($request, $version): ?Response {
                $show = $this->endpoint($request->reading($made));

                return $show === null ? null : $show($version);
            });
        }

        // Keys only matter for POST: https://docs.stripe.com/api/idempotent_requests
        // Those of usage below /v2 count every request, also with a key that was used before. Checked in Stripe test mode on 2026-12-29.
        return $request->method === 'POST' && $key !== null && ! str_starts_with($request->path, '/v2/billing/')
            ? $this->idempotencyKeys->answer($key, $request, $answer)
            : $answer();
    }

    private function logged(StripeError $error, string $id, RecordedRequest $request): StripeError
    {
        return $error->loggedAs($id, $request->account() ?? $this->accounts->ownId(), str_starts_with($request->path, '/v2/'));
    }

    /**
     * With the account alone in Stripe-Context, which can also be a path that leads there, or your own account.
     *
     * @link https://docs.stripe.com/context
     */
    private function inContext(RecordedRequest $request): RecordedRequest
    {
        $isOfOrganization = preg_match('/^Bearer (sk|rk)_org_/', (string) $request->header('Authorization')) === 1;
        $context = $request->header('Stripe-Context');
        if ($context === null) {
            if (! $isOfOrganization) { // Your own account can name itself too. Checked in Stripe test mode on 2026-12-31.
                return $request->account() === $this->accounts->ownId() ? $request->withContext(null) : $request;
            }

            throw UnsupportedRequest::detail($request->method, $request->path, 'the key of an organization without the Stripe-Context header');
        }
        $path = explode('/', $context);
        if ($isOfOrganization) {
            $platform = array_shift($path);
            $this->platform ??= $platform;
            if ($platform !== $this->platform) {
                throw UnsupportedRequest::detail($request->method, $request->path, "a second account of an organization, {$platform} after {$this->platform},");
            }
        }
        $account = $path === [] ? null : end($path);

        return $request->withContext($account === $this->accounts->ownId() ? null : $account);
    }

    /**
     * What a test planned for this request. The connection and the rate limit fail at once, before Stripe looks at the idempotency key.
     *
     * @return (Closure(Closure(): Response): Response)|null Takes what Stripe would have done.
     */
    private function plannedFailure(RecordedRequest $request): ?Closure
    {
        $planned = $this->failures->take();

        return match ($planned?->outcome) {
            null => null,
            Outcome::LosesConnection => throw LostConnection::before($request),
            Outcome::HasServerError, Outcome::WorksButHasServerError => function (Closure $work) use ($planned, $request): never {
                if ($planned->outcome === Outcome::WorksButHasServerError) {
                    $work();
                }

                throw StripeError::ofStripe((int) $planned->code, str_starts_with($request->path, '/v2/'));
            },
            default => throw StripeError::rateLimited(),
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
