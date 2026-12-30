<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * What Stripe does by itself with its own endpoints, such as starting the subscription of a Checkout Session.
 * The application made no such request, so none is recorded.
 *
 * @internal
 */
final class Inside
{
    /** @var array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    private array $routes = [];

    /** @param  list<Endpoints>  $endpoints */
    public function use(array $endpoints): void
    {
        $this->routes = array_merge(...array_map(fn (Endpoints $some): array => $some->routes(), $endpoints));
    }

    /**
     * @param  string  $endpoint  Such as 'POST /v1/setup_intents/{id}/confirm'.
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function call(string $endpoint, array $params, ?string $account, ApiVersion $version, string $id = '', string $second = ''): array
    {
        [$method, $path] = explode(' ', vsprintf(str_replace('{id}', '%s', $endpoint), [$id, $second]), 2);
        $request = RecordedRequest::fromStripePhp($method, $path, $account === null ? [] : ["Stripe-Account: {$account}"], $params, 0);
        $answer = $this->routes[$endpoint] ?? throw UnsupportedRequest::endpoint($method, $path);

        return Library::named($answer($request, $version, $id, $second)->body);
    }

    /**
     * @param  string  $endpoint  One that makes something.
     * @param  array<string, mixed>  $params
     */
    public function make(string $endpoint, array $params, ?string $account, ApiVersion $version): string
    {
        $id = $this->call($endpoint, $params, $account, $version)['id'] ?? null;

        return is_string($id) ? $id : '';
    }
}
