<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use CURLFile;
use JonoBuilds\StripeFake\Server\Upload;
use SensitiveParameter;
use stdClass;
use Stripe\Stripe;
use Stripe\Util\Util;

/** One request that the application made, as Stripe would have received it, with the API key hidden. */
final readonly class RecordedRequest
{
    /**
     * @param  array<array-key, mixed>  $params  Decoded from the form encoding, so scalars are strings as they are on the wire. Below /v2, a POST is JSON and keeps its types.
     * @param  array<string, string>  $headers
     * @param  array<string, array{name: string, size: int}>  $uploads  The files that were uploaded, by parameter.
     * @param  array<string, string>  $contents  What is in those that the local server got.
     */
    private function __construct(
        public string $method,
        public string $path,
        public array $params,
        public array $headers,
        public ?string $idempotencyKey,
        /** Retries that stripe-php was set to make. */
        public int $configuredRetries,
        /** True when your application gave no idempotency key, and stripe-php adds one of its own. */
        public bool $wouldHaveAutomaticIdempotencyKey,
        public array $uploads = [],
        private array $contents = [],
    ) {}

    /**
     * @internal
     *
     * @param  array<array-key, mixed>  $headers
     * @param  array<array-key, mixed>  $params
     */
    public static function fromStripePhp(string $method, string $url, #[SensitiveParameter] array $headers, array $params, ?int $maxNetworkRetries): self
    {
        $named = [];
        foreach ($headers as $line) {
            [$name, $value] = explode(': ', is_string($line) ? $line : '', 2) + [1 => ''];
            if ($value === '') {
                continue; // curl does not send a header without a value: https://curl.se/libcurl/c/CURLOPT_HTTPHEADER.html
            }
            $named[$name] = strcasecmp($name, 'Authorization') === 0
                ? 'Bearer '.ApiKey::from((string) preg_replace('/^Bearer /i', '', $value))->redacted
                : $value;
        }

        $method = strtoupper($method);
        $key = self::find($named, 'Idempotency-Key');
        $retries = $maxNetworkRetries ?? Stripe::getMaxNetworkRetries();

        // Before 22.1.0, stripe-php only looked at the setting for every client: https://github.com/stripe/stripe-php/blob/master/CHANGELOG.md
        $looksAtClient = version_compare(Stripe::VERSION, '22.1.0', '>=');

        [$params, $uploads, $contents] = self::uploads($params);

        // stripe-php's own encoder decides what reaches the wire, so 10.5 arrives here as "10.5" and is judged as Stripe would judge it.
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $wire = Util::objectsToIds($params, false);
        $path = (string) parse_url($url, PHP_URL_PATH);
        if ($method === 'POST' && str_starts_with($path, '/v2/')) {
            // Null unsets something there: https://docs.stripe.com/api-v2-overview
            // What cannot be JSON, such as text that is not UTF-8, leaves stripe-php's request without a body.
            $form = self::plain(json_decode((string) json_encode(Util::objectsToIds($params, true))));
        } else {
            parse_str(is_array($wire) ? Util::encodeParameters($wire) : '', $form);
        }

        return new self(
            method: $method,
            path: $path,
            params: array_replace($query, is_array($form) ? $form : []),
            headers: $named,
            idempotencyKey: $key,
            configuredRetries: $retries,
            wouldHaveAutomaticIdempotencyKey: $key === null && (str_starts_with($path, '/v2/') ? $method !== 'GET' : $method === 'POST' && ($looksAtClient ? /** @phpstan-ignore ternary.alwaysTrue */ $retries : Stripe::getMaxNetworkRetries()) > 0),
            uploads: $uploads,
            contents: $contents,
        );
    }

    /** Arrays instead of objects, except for an empty object: Stripe refuses an empty list in its place. */
    private static function plain(mixed $json): mixed
    {
        $values = $json instanceof stdClass ? get_object_vars($json) : $json;

        return is_array($values) && ($values !== [] || is_array($json)) ? array_map(self::plain(...), $values) : $json;
    }

    /**
     * Files go to Stripe as they are, so only their names are left among the parameters.
     *
     * @param  array<array-key, mixed>  $params
     * @return array{array<array-key, mixed>, array<string, array{name: string, size: int}>, array<string, string>}
     */
    private static function uploads(array $params): array
    {
        $uploads = [];
        $contents = [];
        foreach ($params as $name => $value) {
            if ($value instanceof Upload) {
                $params[$name] = $value->name;
                $uploads[(string) $name] = ['name' => $value->name, 'size' => $value->size];
                $contents[(string) $name] = $value->content;

                continue;
            }
            $path = match (true) {
                $value instanceof CURLFile => $value->getFilename(),
                is_resource($value) => stream_get_meta_data($value)['uri'] ?? '',
                default => null,
            };
            if ($path !== null) {
                $given = $value instanceof CURLFile ? $value->getPostFilename() : '';
                $params[$name] = $given === '' ? basename($path) : $given;
                $contents[(string) $name] = is_file($path) ? (string) file_get_contents($path) : '';
                $uploads[(string) $name] = ['name' => $params[$name], 'size' => strlen($contents[(string) $name])];
            }
        }

        return [$params, $uploads, $contents];
    }

    /** @internal */
    public function without(string $param): self
    {
        return new self($this->method, $this->path, array_diff_key($this->params, [$param => true]), $this->headers, $this->idempotencyKey, $this->configuredRetries, $this->wouldHaveAutomaticIdempotencyKey, $this->uploads, $this->contents);
    }

    /**
     * What this request does through another endpoint.
     *
     * @internal
     *
     * @param  array<array-key, mixed>  $params
     */
    public function through(string $method, string $path, array $params): self
    {
        return new self($method, $path, $params, $this->headers, $this->idempotencyKey, $this->configuredRetries, $this->wouldHaveAutomaticIdempotencyKey);
    }

    /**
     * The same request with other names for what it is about.
     *
     * @internal
     *
     * @param  array<array-key, mixed>  $params
     */
    public function translated(string $path, array $params): self
    {
        return new self($this->method, $path, $params, $this->headers, $this->idempotencyKey, $this->configuredRetries, $this->wouldHaveAutomaticIdempotencyKey, $this->uploads, $this->contents);
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>  $params  Those that the request does not have itself.
     */
    public function with(array $params): self
    {
        return new self($this->method, $this->path, $this->params + $params, $this->headers, $this->idempotencyKey, $this->configuredRetries, $this->wouldHaveAutomaticIdempotencyKey, $this->uploads, $this->contents);
    }

    /**
     * What is in a file of this request.
     *
     * @internal
     */
    public function content(string $param): ?string
    {
        return $this->contents[$param] ?? null;
    }

    public function header(string $name): ?string
    {
        return self::find($this->headers, $name);
    }

    /**
     * The request that reads what this one made, with the same fields.
     *
     * @internal
     */
    public function reading(string $id): self
    {
        return new self('GET', "{$this->path}/{$id}", array_intersect_key($this->params, ['include' => 1]), $this->headers, null, $this->configuredRetries, false);
    }

    /** The connected account that the request was made for, or null for your own. Stripe-Context can also be a path that leads to it. */
    public function account(): ?string
    {
        // "The `Stripe-Context` header supersedes the `Stripe-Account` header." https://docs.stripe.com/context
        return $this->header('Stripe-Context') ?? $this->header('Stripe-Account');
    }

    /**
     * Whether it is about the money or the bank accounts of a recipient, who needs to be no connected account.
     *
     * @internal
     */
    public function isAboutMoney(): bool
    {
        return preg_match('#^/v2/(money_management|test_helpers/money_management|core/vault)/#', $this->path) === 1;
    }

    /** @internal */
    public function withContext(?string $account): self
    {
        $others = array_filter($this->headers, fn (string $name): bool => ! in_array(strtolower($name), ['stripe-context', 'stripe-account'], true), ARRAY_FILTER_USE_KEY);

        return new self($this->method, $this->path, $this->params, $others + ($account === null ? [] : ['Stripe-Context' => $account]), $this->idempotencyKey, $this->configuredRetries, $this->wouldHaveAutomaticIdempotencyKey, $this->uploads);
    }

    /** @param  array<string, string>  $headers */
    private static function find(array $headers, string $name): ?string
    {
        return array_change_key_case($headers)[strtolower($name)] ?? null;
    }
}
