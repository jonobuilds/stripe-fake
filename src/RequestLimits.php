<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What Stripe refuses in any request that makes or changes something: text that is too long, and metadata, email addresses and web
 * addresses that are none. Checked in Stripe test mode on 2026-12-31.
 *
 * @internal
 */
final class RequestLimits
{
    private const USUAL = 5000;

    private const LONGEST_KEY = 40;

    private const LONGEST_VALUE = 500;

    /** Where Stripe takes less than its specification says. */
    private const SHORTER = ['/v1/products' => ['name' => 250], '/v1/products/*' => ['name' => 250]];

    /** Where Stripe takes only an email address. */
    private const EMAILS = [
        'email' => ['#^/v1/customers(/[^/]+)?$#'],
        'receipt_email' => ['#^/v1/(payment_intents|charges)(/[^/]+)?(/confirm)?$#'],
        'customer_email' => ['#^/v1/checkout/sessions$#'],
        'payment_intent_data[receipt_email]' => ['#^/v1/checkout/sessions$#'],
    ];

    /** The parameters with a page to which the customer goes. */
    private const PAGES = ['custom_mandate_url', 'default_return_url', 'privacy_policy_url', 'terms_of_service_url', 'success_url', 'cancel_url', 'return_url', 'refresh_url'];

    /** These say more about their return_url. */
    private const OWN_CHECK = '#^/v1/(identity|financial_connections)/#';

    /** @var array<string, array<string, int>>|null */
    private static ?array $lengths = null;

    public static function ensure(RecordedRequest $request): void
    {
        if ($request->method === 'POST' && str_starts_with($request->path, '/v1/')) {
            self::walk($request->params, '', '', self::lengthsOf($request->path), $request);
        }
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  string  $parent  As Stripe's errors name it.
     * @param  string  $place  The same with a star for each place in a list.
     * @param  array<string, int>  $lengths
     */
    private static function walk(array $values, string $parent, string $place, array $lengths, RecordedRequest $request): void
    {
        foreach ($values as $key => $value) {
            $name = $parent === '' ? (string) $key : "{$parent}[{$key}]";
            $here = ltrim($place.'.'.(is_int($key) || isset($lengths["{$place}.*"]) ? '*' : $key), '.');
            if (is_array($value)) {
                $key === 'metadata' || str_ends_with((string) $key, '_metadata') ? self::ensureMetadata($value, $name) : self::walk($value, $name, $here, $lengths, $request);
            } elseif ($value === '') {
                OtherValueRules::ensureNotEmpty($name, $request->path);
            } elseif (is_string($value)) {
                self::ensureText(str_contains($name, 'statement_descriptor') ? trim($value) : $value, $name, $lengths[$here] ?? self::USUAL);
                if ((in_array($key, self::PAGES, true) && preg_match(self::OWN_CHECK, $request->path) !== 1) || ($key === 'url' && str_ends_with($parent, '[redirect]'))) {
                    self::ensurePage($value, $name);
                }
                ValueRules::ensure($name, $value, $values, $request->path);
                foreach (self::EMAILS[$name] ?? [] as $path) {
                    if (preg_match($path, $request->path) === 1 && ! self::isEmail($value)) {
                        throw StripeError::invalidEmail($value, $name);
                    }
                }
            }
        }
    }

    public static function isEmail(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false && str_contains((string) strrchr($value, '@'), '.');
    }

    private static function ensureText(string $value, string $name, int $most): void
    {
        if (strlen($value) <= $most || mb_strlen($value) <= $most) {
            return;
        }
        // Short texts come back whole. Checked in Stripe test mode on 2027-01-01.
        throw StripeError::refusedValue($name === 'phone' || $most <= 14
            ? "Invalid string length: {$value} must be at most {$most} characters"
            : 'Invalid string: '.self::shortened($value)."; must be at most {$most} characters", $name);
    }

    private static function shortened(string $value): string
    {
        return mb_substr($value, 0, 4).'...'.mb_substr($value, -4);
    }

    /**
     * An app can have a scheme of its own, such as myapp://done.
     *
     * @link https://docs.stripe.com/error-codes#url-invalid
     */
    private static function ensurePage(string $url, string $name): void
    {
        $hasScheme = preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) === 1;
        if (! $hasScheme || preg_match('#^https?:(?!//[^/?\#]+)#i', $url) === 1) {
            throw StripeError::refusedValue($hasScheme || in_array($url[0], ['/', '?', '#'], true) ? 'Not a valid URL' : 'Invalid URL: An explicit scheme (such as https) must be provided.', $name, 'url_invalid');
        }
    }

    /**
     * @link https://docs.stripe.com/api/metadata
     *
     * @param  array<array-key, mixed>  $metadata
     */
    private static function ensureMetadata(array $metadata, string $name): void
    {
        if (count($metadata) > Metadata::MOST) {
            throw StripeError::refusedValue('Metadata can have up to '.Metadata::MOST." keys, but you've set ".count($metadata).'.', $name);
        }
        foreach ($metadata as $key => $value) {
            $key = (string) $key;
            if (preg_match('/^([^\[\]]*)[\[\]]/', $key, $match) === 1) { // A form reads it as something inside something.
                throw StripeError::refusedValue("Metadata values must be strings, but for key `{$match[1]}` you passed in a value of type `hash`.", $name);
            }
            if (is_array($value)) {
                throw StripeError::refusedValue("Metadata values must be strings, but for key `{$key}` you passed in a value of type `".(array_is_list($value) ? 'array' : 'hash').'`.', $name);
            }
            if (mb_strlen($key) > self::LONGEST_KEY) {
                throw StripeError::refusedValue('Metadata keys can have up to '.self::LONGEST_KEY.' characters, but you passed in a key that is '.mb_strlen($key)." characters. Invalid key: {$key}", $name);
            }
            if (is_string($value) && mb_strlen($value) > self::LONGEST_VALUE) {
                throw StripeError::refusedValue('Metadata values can have up to '.self::LONGEST_VALUE.' characters, but you passed in a value that is '.mb_strlen($value).' characters. Invalid value: '.self::shortened($value), $name);
            }
        }
    }

    /** @return array<string, int> By place, such as phases.*.description. */
    private static function lengthsOf(string $path): array
    {
        if (self::$lengths === null) {
            /** @var array<string, array<string, int>> $lengths */
            $lengths = require __DIR__.'/text-lengths.php';
            self::$lengths = $lengths;
        }
        if (isset(self::$lengths[$path])) {
            return [...self::$lengths[$path], ...self::SHORTER[$path] ?? []];
        }
        $steps = explode('/', $path);
        foreach (self::$lengths as $known => $lengths) {
            $parts = str_contains($known, '*') ? explode('/', $known) : [];
            if (count($parts) === count($steps) && array_diff_assoc($parts, $steps) === array_intersect($parts, ['*'])) {
                return [...$lengths, ...self::SHORTER[$known] ?? []];
            }
        }

        return [];
    }
}
