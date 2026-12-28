<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use SensitiveParameter;
use Stripe\Stripe;
use Stripe\Util\Util;

/** One request that the application made, as Stripe would have received it, with the API key hidden. */
final readonly class RecordedRequest
{
    /**
     * @param  array<array-key, mixed>  $params  Decoded from the form encoding, so scalars are strings as they are on the wire.
     * @param  array<string, string>  $headers
     */
    private function __construct(
        public string $method,
        public string $path,
        public array $params,
        public array $headers,
        public ?string $idempotencyKey,
        /** Retries that stripe-php was set to make. The fake never makes them. */
        public int $configuredRetries,
        /** True when the real client would have added an idempotency key of its own. The fake does not. */
        public bool $wouldHaveAutomaticIdempotencyKey,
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

        // stripe-php's own encoder decides what reaches the wire, so 10.5 arrives here as "10.5" and is judged as Stripe would judge it.
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $wire = Util::objectsToIds($params, false);
        parse_str(is_array($wire) ? Util::encodeParameters($wire) : '', $form);

        return new self(
            method: $method,
            path: (string) parse_url($url, PHP_URL_PATH),
            params: array_replace($query, $form),
            headers: $named,
            idempotencyKey: $key,
            configuredRetries: $retries,
            wouldHaveAutomaticIdempotencyKey: $method === 'POST' && $key === null && $retries > 0,
        );
    }

    /** @internal */
    public function without(string $param): self
    {
        return new self($this->method, $this->path, array_diff_key($this->params, [$param => true]), $this->headers, $this->idempotencyKey, $this->configuredRetries, $this->wouldHaveAutomaticIdempotencyKey);
    }

    public function header(string $name): ?string
    {
        return self::find($this->headers, $name);
    }

    /** The connected account that the request was made for, or null for your own. */
    public function account(): ?string
    {
        return $this->header('Stripe-Account');
    }

    /** @param  array<string, string>  $headers */
    private static function find(array $headers, string $name): ?string
    {
        return array_change_key_case($headers)[strtolower($name)] ?? null;
    }
}
