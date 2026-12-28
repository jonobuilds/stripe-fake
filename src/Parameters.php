<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * Reads request parameters as strictly as Stripe does.
 *
 * A parameter Stripe would reject gets Stripe's error. One that Stripe accepts but the fake
 * does not model stops the test instead, because ignoring it could hide a mistake.
 *
 * @internal
 */
final readonly class Parameters
{
    /** @param  array<array-key, mixed>  $values */
    private function __construct(private RecordedRequest $request, private array $values) {}

    /** @param  list<string>  $modelled */
    public static function read(RecordedRequest $request, ApiVersion $version, string $endpoint, array $modelled): self
    {
        $known = $version->parameters($endpoint);

        foreach (array_keys($request->params) as $name) {
            $name = (string) $name;
            if (! in_array($name, $known, true)) {
                throw $name === 'payment_method_types' ? StripeError::paymentMethodTypesRemoved() : StripeError::unknownParameter($name);
            }
            if (! in_array($name, $modelled, true)) {
                throw UnsupportedRequest::detail($request->method, $request->path, "the {$name} parameter");
            }
        }

        return new self($request, $request->params);
    }

    /** For lookups, which the fake answers without parameters only. */
    public static function refuseAll(RecordedRequest $request): void
    {
        foreach (array_keys($request->params) as $name) {
            throw UnsupportedRequest::detail($request->method, $request->path, "the {$name} parameter");
        }
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->values);
    }

    /** An empty string is how a request unsets a value. */
    public function isEmpty(string $name): bool
    {
        return ($this->values[$name] ?? null) === '';
    }

    /**
     * @link https://docs.stripe.com/api/metadata An empty string removes every key.
     *
     * @return array<array-key, mixed>|string
     */
    public function metadata(): array|string
    {
        return $this->isEmpty('metadata') ? '' : $this->map('metadata');
    }

    public function string(string $name): ?string
    {
        $value = $this->values[$name] ?? null;
        if ($value !== null && ! is_string($value)) {
            throw $this->unsupported("a nested value for {$name}");
        }

        return $value;
    }

    public function required(string $name): string
    {
        return $this->string($name) ?? throw StripeError::missingParameter($name);
    }

    /** @link https://docs.stripe.com/currencies#minor-units Amounts are in the currency's smallest unit. */
    public function amount(string $name, string $value): int
    {
        if (! self::isAmount($value)) {
            throw StripeError::notAnInteger($name);
        }

        return (int) $value;
    }

    public static function isAmount(string $value): bool
    {
        return preg_match('/^[0-9]{1,18}$/', $value) === 1 && (int) $value > 0;
    }

    public function boolean(string $name): bool
    {
        return match ($this->string($name)) {
            'true' => true,
            null, 'false' => false,
            default => throw $this->unsupported("a value other than true or false for {$name}"),
        };
    }

    /** @param  list<string>  $allowed */
    public function oneOf(string $name, array $allowed): ?string
    {
        $value = $this->string($name);
        if ($value !== null && ! in_array($value, $allowed, true)) {
            throw $this->unsupported("{$name}={$value}");
        }

        return $value;
    }

    /**
     * @param  list<string>|null  $modelled  Null when any key is allowed, as in metadata.
     * @return array<array-key, mixed>
     */
    public function map(string $name, ?array $modelled = null): array
    {
        $value = $this->values[$name] ?? [];
        if (! is_array($value)) {
            throw $this->unsupported("a plain value for {$name}");
        }
        foreach (array_keys($value) as $key) {
            if ($modelled !== null && ! in_array($key, $modelled, true)) {
                throw $this->unsupported("{$name}[{$key}]");
            }
        }

        return $value;
    }

    public function unsupported(string $what): UnsupportedRequest
    {
        return UnsupportedRequest::detail($this->request->method, $this->request->path, $what);
    }
}
