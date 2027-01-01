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
    /** What Stripe takes for a price of its own only. Checked in Stripe test mode on 2026-12-28. */
    private const NOT_IN_PRICE_DATA = ['billing_scheme', 'tiers', 'tiers_mode', 'transform_quantity'];

    /**
     * @param  array<array-key, mixed>  $values
     * @param  string|null  $parent  The parameter that holds these values, when they are nested in one.
     * @param  ApiVersion|null  $version  Null where it makes no difference.
     */
    private function __construct(private RecordedRequest $request, private array $values, private ?string $parent = null, private ?ApiVersion $version = null) {}

    /**
     * @param  list<string>  $modelled
     * @param  list<string>  $undocumented  What Stripe takes although its specification does not have it.
     */
    public static function read(RecordedRequest $request, ApiVersion $version, string $endpoint, array $modelled, array $undocumented = []): self
    {
        $known = [...Specification::names($endpoint, $version), ...$undocumented];

        foreach (array_keys($request->params) as $name) {
            $name = (string) $name;
            if (! in_array($name, $known, true)) {
                throw $name === 'payment_method_types' ? StripeError::paymentMethodTypesRemoved() : StripeError::unknownParameter($name);
            }
            if (! in_array($name, $modelled, true)) {
                throw UnsupportedRequest::detail($request->method, $request->path, "the {$name} parameter");
            }
        }

        return new self($request, $request->params, version: $version);
    }

    /** For a list whose parameters are checked elsewhere. */
    public static function ofPage(RecordedRequest $request): self
    {
        return new self($request, $request->params);
    }

    /**
     * What a request means under other names.
     *
     * @param  array<array-key, mixed>  $values
     */
    public static function of(RecordedRequest $request, array $values): self
    {
        return new self($request, $values);
    }

    /** An object somewhere in the request, such as phases[0][items][1][price_data]. */
    public static function inside(RecordedRequest $request, string $name): self
    {
        $values = $request->params;
        foreach (explode('[', str_replace(']', '', $name)) as $step) {
            $values = is_array($values[$step] ?? null) ? $values[$step] : [];
        }

        return new self($request, $values, $name);
    }

    /** For lookups, which the fake answers without parameters only. */
    public static function refuseAll(RecordedRequest $request): void
    {
        foreach (array_keys($request->params) as $name) {
            throw UnsupportedRequest::detail($request->method, $request->path, "the {$name} parameter");
        }
    }

    /**
     * The values inside one parameter, such as recurring[interval].
     *
     * @param  list<string>|null  $modelled  Null when ensureOnly() says what Stripe takes.
     */
    public function nested(string $name, ?array $modelled): self
    {
        return new self($this->request, $this->map($name, $modelled), $this->name($name), $this->version);
    }

    /**
     * The same for what an empty string takes away.
     *
     * @param  list<string>|null  $modelled
     */
    public function clearable(string $name, ?array $modelled): self
    {
        return $this->has($name) && $this->isEmpty($name) ? new self($this->request, [], $this->name($name), $this->version) : $this->nested($name, $modelled);
    }

    /**
     * The entries of a list of objects, such as items[0][price].
     *
     * @param  list<string>|null  $modelled  Null when ensureOnly() says what Stripe takes.
     * @return list<self>
     */
    public function each(string $name, ?array $modelled = null): array
    {
        $entries = $this->map($name);
        $list = new self($this->request, $entries, $this->name($name), $this->version);

        return array_map(fn (int|string $key): self => $list->nested((string) $key, $modelled), array_keys($entries));
    }

    /**
     * Refuses what Stripe does not take here.
     *
     * @param  list<string>  $names
     */
    public function ensureOnly(array $names): void
    {
        foreach (array_keys($this->values) as $name) {
            in_array($name, $names, true) || throw StripeError::unknownParameter($this->name((string) $name));
        }
    }

    /**
     * An object with everything in it in the type that Stripe answers with, checked against what Stripe takes. What the request unsets is null.
     *
     * @param  array<array-key, mixed>|null  $types  From Specification. Null for what this API version does not take.
     * @return array<string, mixed>|null Null when the request unsets it or does not have it.
     */
    public function typed(string $name, ?array $types): ?array
    {
        if (! $this->has($name)) {
            return null;
        }

        return $types === null ? throw StripeError::unknownParameter($this->name($name)) : Input::inside($types, $this->values[$name], $this->name($name), $this->request);
    }

    /** The API version of the request. */
    public function version(): ApiVersion
    {
        return $this->version ?? ApiVersion::newest();
    }

    /** Whether the request also confirms the payment or the setup. */
    public function isConfirming(): bool
    {
        return ($this->values['confirm'] ?? null) === 'true' || str_ends_with($this->request->path, '/confirm');
    }

    /** Whether the request makes something new, and does not change what is there. */
    public function isCreating(): bool
    {
        return $this->request->method === 'POST' && substr_count($this->request->path, '/') === 2;
    }

    /** The full name of a parameter, as Stripe's errors give it. */
    public function name(string $name): string
    {
        return $this->parent === null ? $name : "{$this->parent}[{$name}]";
    }

    /**
     * Some of the parameters as they were sent, when the request has them.
     *
     * @return array<string, mixed>
     */
    public function given(string ...$names): array
    {
        return Library::named(array_intersect_key($this->values, array_flip($names)));
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->values);
    }

    /** Whether it is one value, and not a list or an object. */
    public function isPlain(string $name): bool
    {
        return ! is_array($this->values[$name] ?? '');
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
            throw $this->unsupported("a nested value for {$this->name($name)}");
        }

        return $value;
    }

    public function required(string $name): string
    {
        return $this->string($name) ?? throw StripeError::missingParameter($this->name($name));
    }

    /** @link https://docs.stripe.com/currencies#minor-units Amounts are in the currency's smallest unit. */
    public function amount(string $name, string $value): int
    {
        if (! self::isAmount($value)) {
            throw StripeError::notAnInteger($this->name($name), preg_match('/^-?[0-9]+$/', $value) === 1 ? null : $value);
        }

        return (int) $value;
    }

    public static function isAmount(string $value): bool
    {
        return preg_match('/^[0-9]{1,18}$/', $value) === 1 && (int) $value > 0;
    }

    /** @return list<string> */
    public function strings(string $name): array
    {
        return array_values(array_map(
            fn (mixed $value): string => is_string($value) ? $value : throw $this->unsupported("a nested value in {$this->name($name)}"),
            $this->map($name),
        ));
    }

    /** Text that a request may leave out but not empty. */
    public function notEmpty(string $name): ?string
    {
        return $this->isEmpty($name) ? throw StripeError::emptyParameter($this->name($name)) : $this->string($name);
    }

    /** @param  list<string>  $names  That cannot be empty in this place. */
    public function notUnset(array $names): self
    {
        foreach ($names as $name) {
            $this->notEmpty($name);
        }

        return $this;
    }

    public function boolean(string $name): bool
    {
        return match ($this->string($name)) {
            'true' => true,
            null, 'false' => false,
            '0', '1' => throw $this->unsupported("a value other than true or false for {$this->name($name)}"),
            default => throw StripeError::notABoolean($this->name($name), (string) $this->string($name)), // Checked in Stripe test mode on 2026-12-30.
        };
    }

    /**
     * Whether the customer is not there to authenticate a payment: true, or the kind of payment. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/payment_intents/create#create_payment_intent-off_session
     */
    public function isOffSession(): bool
    {
        return match ($this->notEmpty('off_session')) {
            'true', 'one_off', 'recurring' => true,
            null, 'false' => false,
            default => throw StripeError::refusedValue('off_session is true, false, one_off or recurring.', 'off_session'),
        };
    }

    /**
     * One of the values that Stripe takes, for a parameter of which the fake knows them all.
     *
     * @param  list<string>  $allowed
     */
    public function choice(string $name, array $allowed): ?string
    {
        $value = $this->notEmpty($name);

        return $value === null || in_array($value, $allowed, true) ? $value : throw StripeError::notOneOf($this->name($name), $allowed);
    }

    /** @param  list<string>  $allowed */
    public function oneOf(string $name, array $allowed): ?string
    {
        $value = $this->string($name);
        if ($value !== null && ! in_array($value, $allowed, true)) {
            throw $this->unsupported("{$this->name($name)}={$value}");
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
        if ($value === '' && $name === 'metadata') { // Something new has none to remove. Checked in Stripe test mode on 2027-01-01.
            throw StripeError::emptyParameter($this->name($name));
        }
        if (! is_array($value) && $name === 'metadata') {
            throw StripeError::notMetadata($this->name($name));
        }
        if (! is_array($value)) {
            throw $this->unsupported("a plain value for {$this->name($name)}");
        }
        foreach (array_keys($value) as $key) {
            if ($modelled !== null && str_ends_with($name, 'price_data') && in_array($key, self::NOT_IN_PRICE_DATA, true)) {
                throw StripeError::unknownParameter("{$this->name($name)}[{$key}]");
            }
            if ($modelled !== null && ! in_array($key, $modelled, true)) {
                throw $this->unsupported("{$this->name($name)}[{$key}]");
            }
        }

        return $value;
    }

    public function unsupported(string $what): UnsupportedRequest
    {
        return UnsupportedRequest::detail($this->request->method, $this->request->path, $what);
    }
}
