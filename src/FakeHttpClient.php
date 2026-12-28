<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\LiveKeyRefused;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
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

    /** @var array<string, Response> */
    private array $customResponses = [];

    public function __construct(
        private readonly PaymentIntents $paymentIntents,
        private readonly Refunds $refunds,
        private readonly Customers $customers,
        private readonly PaymentMethods $paymentMethods,
        private readonly SetupIntents $setupIntents,
        private readonly Products $products,
        private readonly Prices $prices,
        private readonly Subscriptions $subscriptions,
        private readonly Invoices $invoices,
        private readonly Expansion $expansion,
        private readonly Events $events,
        private readonly OutcomeQueue $failures,
        private readonly IdempotencyKeys $idempotencyKeys = new IdempotencyKeys,
    ) {}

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
                json_encode($response->body === [] ? new stdClass : $response->body, JSON_THROW_ON_ERROR),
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

        // The endpoints that can expand what they return never see this parameter.
        $endpoint = $this->endpoint(Expansion::isOffered($request) ? $request->without('expand') : $request) ?? throw UnsupportedRequest::endpoint($request->method, $request->path);

        if ($request->header('Stripe-Context') !== null) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'the Stripe-Context header');
        }
        // https://docs.stripe.com/connect/authentication "which begins with the prefix acct_"
        if ($request->account() !== null && preg_match('/^acct_[A-Za-z0-9]+$/', $request->account()) !== 1) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'a Stripe-Account header that is not an account ID');
        }

        $sent = (string) $request->header('Stripe-Version');

        $version = ApiVersion::tryFrom($sent) ?? throw UnsupportedRequest::apiVersion($sent, ApiVersion::supported());

        // Before the idempotency keys, because such a failure is not saved: https://docs.stripe.com/error-low-level#content-errors
        $failure = $this->plannedFailure($request);
        if ($failure !== null) {
            return $failure;
        }

        $answer = fn (): Response => $this->events->during($id, $request->idempotencyKey, $version, function () use ($request, $endpoint, $version): Response {
            $names = $this->expansion->requested($request);

            return $this->expansion->apply($names, $endpoint($version), $request, $version);
        });

        // Keys only matter for POST: https://docs.stripe.com/api/idempotent_requests
        return $request->method === 'POST' && $request->idempotencyKey !== null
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
        if (preg_match('#^/v1/(payment_intents|refunds|customers|payment_methods|setup_intents|products|prices|subscriptions|invoices)(?:/([^/]+)(?:/([^/]+)(?:/([^/]+))?)?)?$#', $request->path, $match) !== 1) {
            return null;
        }
        $id = isset($match[2]) ? urldecode($match[2]) : '';
        $innerId = isset($match[4]) ? urldecode($match[4]) : '';
        if (in_array($id, ['search', 'upcoming'], true)) {
            return null;
        }

        return match ($request->method.' '.$match[1].($id === '' ? '' : '/{id}').(isset($match[3]) ? '/'.$match[3] : '').(isset($match[4]) ? '/{id}' : '')) {
            'POST payment_intents' => fn (ApiVersion $version): Response => $this->paymentIntents->create($request, $version),
            'GET payment_intents/{id}' => fn (ApiVersion $version): Response => $this->paymentIntents->retrieve($request, $id, $version),
            'POST payment_intents/{id}' => fn (ApiVersion $version): Response => $this->paymentIntents->update($request, $id, $version),
            'POST payment_intents/{id}/cancel' => fn (ApiVersion $version): Response => $this->paymentIntents->cancel($request, $id, $version),
            'POST payment_intents/{id}/confirm' => fn (ApiVersion $version): Response => $this->paymentIntents->confirm($request, $id, $version),
            'POST payment_intents/{id}/capture' => fn (ApiVersion $version): Response => $this->paymentIntents->capture($request, $id, $version),
            'POST refunds' => fn (ApiVersion $version): Response => $this->refunds->create($request, $version),
            'GET refunds/{id}' => fn (ApiVersion $version): Response => $this->refunds->retrieve($request, $id, $version),
            'POST refunds/{id}' => fn (ApiVersion $version): Response => $this->refunds->update($request, $id, $version),
            'POST refunds/{id}/cancel' => fn (ApiVersion $version): Response => $this->refunds->cancel($request, $id, $version),
            'POST customers' => fn (ApiVersion $version): Response => $this->customers->create($request, $version),
            'GET customers/{id}' => fn (ApiVersion $version): Response => $this->customers->retrieve($request, $id, $version),
            'POST customers/{id}' => fn (ApiVersion $version): Response => $this->customers->update($request, $id, $version),
            'DELETE customers/{id}' => fn (ApiVersion $version): Response => $this->customers->delete($request, $id, $version),
            'GET customers/{id}/payment_methods' => fn (ApiVersion $version): Response => $this->paymentMethods->listOfCustomer($request, $id, $version),
            'GET customers/{id}/payment_methods/{id}' => fn (ApiVersion $version): Response => $this->paymentMethods->retrieveOfCustomer($request, $id, $innerId, $version),
            'GET payment_methods' => fn (ApiVersion $version): Response => $this->paymentMethods->list($request, $version),
            'POST payment_methods' => fn (ApiVersion $version): Response => $this->paymentMethods->create($request, $version),
            'POST payment_methods/{id}' => fn (ApiVersion $version): Response => $this->paymentMethods->update($request, $id, $version),
            'GET payment_methods/{id}' => fn (ApiVersion $version): Response => $this->paymentMethods->retrieve($request, $id, $version),
            'POST payment_methods/{id}/attach' => fn (ApiVersion $version): Response => $this->paymentMethods->attach($request, $id, $version),
            'POST payment_methods/{id}/detach' => fn (ApiVersion $version): Response => $this->paymentMethods->detach($request, $id, $version),
            'POST setup_intents' => fn (ApiVersion $version): Response => $this->setupIntents->create($request, $version),
            'GET setup_intents/{id}' => fn (ApiVersion $version): Response => $this->setupIntents->retrieve($request, $id, $version),
            'POST setup_intents/{id}' => fn (ApiVersion $version): Response => $this->setupIntents->update($request, $id, $version),
            'POST setup_intents/{id}/cancel' => fn (ApiVersion $version): Response => $this->setupIntents->cancel($request, $id, $version),
            'POST setup_intents/{id}/confirm' => fn (ApiVersion $version): Response => $this->setupIntents->confirm($request, $id, $version),
            'GET products' => fn (ApiVersion $version): Response => $this->products->list($request, $version),
            'POST products' => fn (ApiVersion $version): Response => $this->products->create($request, $version),
            'GET products/{id}' => fn (ApiVersion $version): Response => $this->products->retrieve($request, $id, $version),
            'POST products/{id}' => fn (ApiVersion $version): Response => $this->products->update($request, $id, $version),
            'DELETE products/{id}' => fn (ApiVersion $version): Response => $this->products->delete($request, $id),
            'GET prices' => fn (ApiVersion $version): Response => $this->prices->list($request, $version),
            'POST prices' => fn (ApiVersion $version): Response => $this->prices->create($request, $version),
            'GET prices/{id}' => fn (ApiVersion $version): Response => $this->prices->retrieve($request, $id, $version),
            'POST prices/{id}' => fn (ApiVersion $version): Response => $this->prices->update($request, $id, $version),
            'GET subscriptions' => fn (ApiVersion $version): Response => $this->subscriptions->list($request, $version),
            'POST subscriptions' => fn (ApiVersion $version): Response => $this->subscriptions->create($request, $version),
            'GET subscriptions/{id}' => fn (ApiVersion $version): Response => $this->subscriptions->retrieve($request, $id, $version),
            'POST subscriptions/{id}' => fn (ApiVersion $version): Response => $this->subscriptions->update($request, $id, $version),
            'DELETE subscriptions/{id}' => fn (ApiVersion $version): Response => $this->subscriptions->cancel($request, $id, $version),
            'GET invoices' => fn (ApiVersion $version): Response => $this->invoices->list($request, $version),
            'GET invoices/{id}' => fn (ApiVersion $version): Response => $this->invoices->retrieve($request, $id, $version),
            default => null,
        };
    }
}
