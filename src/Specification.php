<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use LogicException;
use stdClass;

/**
 * What Stripe's OpenAPI specification says about the objects that the fake keeps as records, and about their endpoints.
 *
 * @internal
 *
 * @link https://github.com/stripe/openapi
 *
 * @phpstan-type Fields array<string, mixed>
 */
final class Specification
{
    /** What an object only shows when a request asks for it with "expand", which the specification does not say. */
    private const HIDDEN = [
        'apps.secret' => ['payload'],
        'checkout.session' => ['line_items'],
        'coupon' => ['applies_to', 'currency_options'],
        'item' => ['discounts', 'taxes'],
        'payment_link' => ['line_items'],
        'plan' => ['tiers'],
        'quote' => ['line_items'],
        'tax.calculation' => ['line_items'],
        'tax.calculation_line_item' => ['tax_breakdown'],
        'tax.transaction' => ['line_items'],
    ];

    /** Whether an object has a field in an API version. */
    public static function has(string $kind, string $field, ApiVersion $version): bool
    {
        return array_key_exists($field, self::fields($kind, $version));
    }

    /**
     * An object with every field that it has in an API version. What was not given is null or empty, as with Stripe.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<string, mixed>
     */
    public static function complete(string $kind, array $values, ApiVersion $version): array
    {
        return self::filled(array_diff_key(self::fields($kind, $version), array_flip(self::HIDDEN[$kind] ?? [])), $values, $version, $kind);
    }

    /**
     * A field that an object only shows when a request asks for it with "expand".
     *
     * @param  array<array-key, mixed>  $values
     */
    public static function hidden(string $kind, string $field, array $values, ApiVersion $version): mixed
    {
        $fields = self::fields($kind, $version);

        return isset($fields[$field]) ? self::filled([$field => $fields[$field]], $values, $version, $kind)[$field] ?? null : null;
    }

    /**
     * Values with every object in them as Stripe shows it.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public static function plain(array $values, ApiVersion $version): array
    {
        $shown = self::shown($values, null, $version, '');

        return is_array($shown) ? $shown : [];
    }

    /**
     * What an object can expand: the object that an ID stands for, or null for something else that a request may name.
     *
     * @return array<string, string|null>|null Null for an object that is no record.
     */
    public static function links(string $kind, ApiVersion $version): ?array
    {
        /** @var array<string, array<string, array<string, string|null>>> $all */
        static $all = require __DIR__.'/object-links.php';

        return isset($all[$kind]) ? ($all[$kind][$version->value] ?? $all[$kind]['both'] ?? []) + array_fill_keys(self::HIDDEN[$kind] ?? [], null) : null;
    }

    /**
     * What an endpoint takes. Null when this API version does not have it.
     *
     * @return array<string, mixed>|null
     */
    public static function parameters(string $endpoint, ApiVersion $version): ?array
    {
        /** @var array<string, array<string, array<string, mixed>>> $all */
        static $all = require __DIR__.'/record-parameters.php';

        return isset($all[$endpoint]) ? $all[$endpoint][$version->value] ?? $all[$endpoint]['both'] ?? null : null;
    }

    /** Whether any API version has this endpoint. */
    public static function isEndpoint(string $endpoint): bool
    {
        return self::parameters($endpoint, ApiVersion::December2026) !== null || self::parameters($endpoint, ApiVersion::August2023) !== null;
    }

    /** What an endpoint for records returns, with [] after it for a list. */
    public static function answer(RecordedRequest $request, ApiVersion $version): ?string
    {
        /** @var array<string, string>|null $patterns The patterns of all paths, the fixed ones first. */
        static $patterns = null;
        if ($patterns === null) {
            /** @var array<string, mixed> $all */
            $all = require __DIR__.'/record-parameters.php';
            $names = array_keys($all);
            usort($names, fn (string $one, string $other): int => substr_count($one, '{id}') <=> substr_count($other, '{id}'));
            $patterns = [];
            foreach ($names as $name) {
                $patterns[$name] = '#^'.str_replace('{id}', '[^/]+', $name).'$#';
            }
        }
        foreach ($patterns as $name => $pattern) {
            if (preg_match($pattern, "{$request->method} {$request->path}") === 1) {
                $answer = self::parameters($name, $version)['>'] ?? null;

                return is_string($answer) ? $answer : null;
            }
        }

        return null;
    }

    /**
     * The fields of an object inside another one.
     *
     * @return Fields
     */
    public static function inside(string $kind, string $field, ApiVersion $version): array
    {
        $inside = self::fields($kind, $version)[$field] ?? null;

        return is_array($inside) && is_array($inside[1] ?? null) ? Library::named($inside[1]) : [];
    }

    /**
     * Every setting in an object that has nothing but settings to switch on, all of them off.
     *
     * @return array<string, mixed>
     */
    public static function switches(string $kind, string $field, ApiVersion $version): array
    {
        return self::off(self::inside($kind, $field, $version));
    }

    /**
     * @param  Fields  $fields
     * @return array<string, mixed>
     */
    private static function off(array $fields): array
    {
        return array_map(fn (mixed $field): mixed => match (true) {
            ! is_array($field) => false,
            is_array($field[1] ?? null) && $field[1] !== [] => self::off(Library::named($field[1])),
            default => new stdClass,
        }, $fields);
    }

    /** @return Fields */
    private static function fields(string $kind, ApiVersion $version): array
    {
        /** @var array<string, array<string, Fields>> $all */
        static $all = require __DIR__.'/object-fields.php';

        return $all[$kind][$version->value] ?? $all[$kind]['both'] ?? [];
    }

    /**
     * @param  Fields  $fields
     * @param  array<array-key, mixed>  $values
     * @return array<string, mixed>
     */
    private static function filled(array $fields, array $values, ApiVersion $version, string $of): array
    {
        $filled = [];
        foreach ($fields as $name => $field) {
            $letter = is_array($field) ? $field[0] : $field;
            $inside = is_array($field) && is_array($field[1] ?? null) ? Library::named($field[1]) : null;
            if (! array_key_exists($name, $values)) {
                if ($letter === 'o') {
                    continue;
                }
                $filled[$name] = match (true) {
                    $letter === 'n' => null,
                    $letter === 'a' => [],
                    $letter === 'm' => new stdClass,
                    $name === 'livemode' => false,
                    default => throw new LogicException("The fake does not say what {$name} is in {$of}."),
                };

                continue;
            }
            $filled[$name] = self::shown($values[$name], $inside, $version, "{$of}.{$name}");
        }

        return $filled;
    }

    /** @param  Fields|null  $fields  What is inside, when the specification describes that. */
    private static function shown(mixed $value, ?array $fields, ApiVersion $version, string $of): mixed
    {
        if (is_object($value) && method_exists($value, 'toArray')) {
            return $value->toArray($version);
        }
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value) && $value !== []) {
            return array_map(fn (mixed $entry): mixed => self::shown($entry, $fields, $version, $of), $value);
        }

        return $fields === null
            ? array_map(fn (mixed $entry): mixed => self::shown($entry, null, $version, $of), $value)
            : ($value === [] ? [] : self::filled($fields, $value, $version, $of));
    }
}
