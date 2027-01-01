<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * Reads the parameters of an endpoint for records, all of them checked against Stripe's OpenAPI specification.
 *
 * @internal
 */
final class Input
{
    /**
     * Whole numbers, decimals and true or false in the type that Stripe answers with. A value that a request unsets is null.
     *
     * @param  string  $endpoint  Such as 'POST /v1/coupons/{id}'.
     * @return array<string, mixed>
     */
    public static function read(RecordedRequest $request, ApiVersion $version, string $endpoint): array
    {
        $known = Specification::parameters($endpoint, $version) ?? throw UnsupportedRequest::endpoint($request->method, $request->path);

        return Library::named(self::object($known, $request->params, '', $request));
    }

    /**
     * The same for one object in a request.
     *
     * @param  array<array-key, mixed>  $types
     * @return array<string, mixed>|null
     */
    public static function inside(array $types, mixed $value, string $name, RecordedRequest $request): ?array
    {
        $read = self::value($types, $value, $name, $request);

        return is_array($read) ? Library::named($read) : null;
    }

    /**
     * What Stripe calls "unset" is an empty string. Objects are merged, and lists replaced.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $new
     * @return array<string, mixed>
     */
    public static function merge(array $values, array $new): array
    {
        foreach ($new as $name => $value) {
            $old = $values[$name] ?? null;
            $isObject = is_array($value) && is_array($old) && ! array_is_list($value) && ! array_is_list($old);
            $values[$name] = match (true) {
                $name === 'metadata' => Metadata::merge(is_array($old) ? $old : [], is_array($value) ? $value : ''),
                $isObject => array_replace($old, $value),
                default => $value,
            };
        }

        return $values;
    }

    /**
     * Like merge(), but objects inside objects are merged too, and only their metadata is replaced. Not every endpoint does this: a new
     * user_terms_acceptance of a cardholder replaces the old one. Checked in Stripe test mode on 2026-12-30.
     *
     * @param  array<array-key, mixed>  $values
     * @param  array<array-key, mixed>  $new
     * @return array<array-key, mixed>
     */
    public static function mergeInside(array $values, array $new): array
    {
        foreach ($new as $name => $value) {
            $old = $values[$name] ?? null;
            $isObject = $name !== 'metadata' && is_array($value) && is_array($old) && ! array_is_list($value) && ! array_is_list($old);
            $values[$name] = $isObject ? self::mergeInside($old, $value) : $value;
        }

        return $values;
    }

    /**
     * @param  array<array-key, mixed>  $known
     * @param  array<array-key, mixed>  $given
     * @return array<array-key, mixed>
     */
    private static function object(array $known, array $given, string $parent, RecordedRequest $request): array
    {
        $named = fn (int|string $name): string => $parent === '' ? (string) $name : "{$parent}[{$name}]";
        $values = [];
        foreach ($given as $name => $value) {
            $type = $known[$name] ?? $known['*'] ?? throw StripeError::unknownParameter($named($name));
            $values[$name] = self::value($type, $value, $named($name), $request);
        }
        foreach (is_array($known['!'] ?? null) ? $known['!'] : [] as $name) {
            if (is_string($name) && ! array_key_exists($name, $given)) {
                throw StripeError::missingParameter($named($name));
            }
        }

        return isset($known['*']) && array_is_list($given) ? array_values($values) : $values;
    }

    private static function value(mixed $type, mixed $value, string $name, RecordedRequest $request): mixed
    {
        if (is_array($type)) {
            if ($value === '') {
                if (isset($type['*']) && str_starts_with($name, 'spending_controls[')) { // Checked in Stripe test mode on 2026-12-31.
                    return [];
                }

                return isset($type['?']) ? null : throw StripeError::emptyParameter($name);
            }

            return is_array($value) ? self::object($type, $value, $name, $request) : throw StripeError::notAnObject($name, isset($type['*']));
        }
        $type = is_string($type) ? $type : 'x';
        if ($type[0] === 'm' && is_string($value) && $value !== '') {
            throw StripeError::notMetadata($name);
        }
        if ($type === 'x' || ($type[0] === 'm' && is_array($value))) {
            return $value;
        }
        if (! is_string($value)) {
            throw UnsupportedRequest::detail($request->method, $request->path, "a nested value for {$name}");
        }
        if ($value === '') {
            // An update takes it for any text, whatever the specification says. Checked in Stripe test mode on 2026-12-28.
            $isUpdate = $type[0] === 's' && ! str_starts_with($request->path, '/v1/terminal/configurations/') && preg_match('#^/v1/([a-z_/]+|accounts/[^/]+/(?:persons|external_accounts))/[^/]+$#', $request->path) === 1 && ! Specification::isEndpoint("POST {$request->path}");

            $isCleared = $isUpdate || ($request->path === '/v1/subscription_schedules' && str_ends_with($name, '[default_payment_method]')); // The card of a schedule too. Checked in Stripe test mode on 2027-01-01.

            $isCleared = $isCleared || (preg_match('#^/v1/accounts/[^/]+/persons$#', $request->path) === 1 && AccountValueRules::canBeEmpty($name)) || ($request->path === '/v1/transfers' && $name === 'description');

            return $isCleared || ($name === 'limit' && $request->method === 'GET') || str_contains(explode(':', $type)[0], '?') ? null : throw match ($type[0]) { // Checked in Stripe test mode on 2027-01-01.
                'i' => StripeError::notAnInteger($name, ''),
                'd' => StripeError::notANumber($name, ''),
                'b' => StripeError::notABoolean($name, ''),
                default => StripeError::emptyParameter($name),
            };
        }

        return match ($type[0]) {
            'i' => preg_match('/^-?[0-9]{1,18}$/', $value) === 1 ? (int) $value : throw StripeError::notAnInteger($name, $value),
            'd' => is_numeric($value) ? $value + 0 : throw StripeError::notANumber($name, $value),
            'b' => match ($value) {
                'true' => true,
                'false' => false,
                default => throw StripeError::notABoolean($name, $value),
            },
            'e' => in_array($value, $allowed = explode('|', explode(':', $type, 2)[1] ?? ''), true) ? $value : throw StripeError::notOneOf($name, $allowed),
            default => $value,
        };
    }
}
