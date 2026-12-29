<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use stdClass;

/**
 * Reads the parameters of an endpoint below /v2, which come as JSON and so have a type. Stripe names everything that is wrong at once.
 *
 * The messages come from Stripe test mode, checked on 2026-12-29.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api-v2-overview
 */
final class JsonInput
{
    /** @var array<string, string> What is wrong, by field. */
    private array $problems = [];

    /** @param  bool  $isText  The query of an address has no types. */
    private function __construct(private readonly bool $isText) {}

    /**
     * A field that may be left out can be null too.
     *
     * @param  string  $endpoint  Such as 'POST /v2/billing/meter_events'.
     * @return array<string, mixed>
     */
    public static function read(RecordedRequest $request, ApiVersion $version, string $endpoint): array
    {
        $known = Specification::parameters($endpoint, $version) ?? throw UnsupportedRequest::endpoint($request->method, $request->path);
        $input = new self($request->method === 'GET');
        $values = $input->object($known, $request->params, '');
        if ($input->problems !== []) {
            throw StripeError::invalidFields($input->problems);
        }

        return Library::named($values);
    }

    /** A moment as the endpoints below /v2 write it, such as 2026-12-29T12:36:42.000Z. */
    public static function moment(int $time): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z', $time);
    }

    /**
     * @param  array<array-key, mixed>  $known
     * @param  array<array-key, mixed>  $given
     * @return array<array-key, mixed>
     */
    private function object(array $known, array $given, string $parent): array
    {
        $named = fn (int|string $name): string => $parent === '' ? (string) $name : (isset($known['*']) && is_int($name) ? "{$parent}[{$name}]" : "{$parent}.{$name}");
        foreach (isset($known['*']) ? [] : array_keys(array_diff_key($given, $known)) as $name) {
            $this->problems[$named($name)] = 'Unknown field.';
        }
        foreach (is_array($known['!'] ?? null) ? $known['!'] : [] as $name) {
            if (is_string($name) && ! array_key_exists($name, $given) && ($known[$name] ?? null) !== 'm') {
                $this->problems[$named($name)] = 'Required request field missing';
            }
        }
        $values = [];
        foreach ($given as $name => $value) {
            $type = $known[$name] ?? $known['*'] ?? null;
            if ($value === null && ! isset($known['*'])) {
                if (is_array($known['!'] ?? null) && in_array($name, $known['!'], true)) {
                    $this->problems[$named($name)] = 'Required request field set to null';
                }
            } elseif ($type !== null) {
                $values[$name] = $this->value($type, $value, $named($name));
            }
        }

        return $values;
    }

    private function value(mixed $type, mixed $value, string $name): mixed
    {
        $isEmptyObject = $value instanceof stdClass && is_array($type) && ! isset($type['*']);
        $value = $isEmptyObject ? [] : $value;
        if (is_array($type)) {
            return is_array($value) && ($isEmptyObject || array_is_list($value) === isset($type['*']))
                ? $this->object($type, $value, $name)
                : $this->refuse($name, isset($type['*']) ? 'Expected a list.' : 'Expected a JSON object value.');
        }
        $type = is_string($type) ? $type : 'x';

        return match ($type[0]) {
            'i' => is_int($value) || (is_string($value) && preg_match('/^-?\d{1,18}$/D', $value) === 1)
                ? (int) $value
                : $this->refuse($name, 'Expected an Integer value got: '.(is_scalar($value) ? (string) $value : '').'.'),
            's' => is_string($value) ? $value : $this->refuse($name, 'Expected a string value.'),
            'b' => is_bool($value) || ($this->isText && in_array($value, ['true', 'false'], true))
                ? $value === true || $value === 'true'
                : $this->refuse($name, 'Expected a boolean value.'),
            'd' => is_string($value) && is_numeric($value)
                ? $value
                : $this->refuse($name, 'Decimal fields must be passed as string-encoded numbers'.(is_int($value) || is_float($value) ? ": pass \"{$value}\" instead of {$value}." : '.')),
            't' => self::time($value) ?? $this->refuse($name, 'Invalid timestamp string. Must be an RFC 3339 date & time value, for example: 1972-01-01T10:00:20.021-05:00'),
            'e' => $this->word(explode('|', explode(':', $type, 2)[1] ?? ''), $value, $name),
            // Anything else than an object is an empty one to Stripe, which the endpoint refuses.
            'm' => is_array($value) && ! array_is_list($value) ? $this->map($value, $name) : [],
            default => $value,
        };
    }

    /**
     * Null takes a key out of the metadata, and is wrong anywhere else.
     *
     * @link https://docs.stripe.com/api-v2-overview
     *
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private function map(array $value, string $name): array
    {
        $gone = $name === 'metadata' ? array_filter($value, fn (mixed $each): bool => $each === null) : [];

        return $this->object(['*' => 's'], array_diff_key($value, $gone), $name) + $gone;
    }

    /** In UTC. Stripe checks only the digits, so an hour 25 is 1:00 on the next day. */
    private static function time(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d\d)-(\d\d)T(\d\d):(\d\d):(\d\d)(?:\.(\d{1,9}))?(?:Z|([+-])(\d\d):(\d\d))$/D', $value, $parts) !== 1) {
            return null;
        }
        $ahead = isset($parts[8], $parts[9], $parts[10]) ? ((int) $parts[9] * 60 + (int) $parts[10]) * ($parts[8] === '-' ? -1 : 1) : 0;
        $time = gmmktime((int) $parts[4], (int) $parts[5] - $ahead, (int) $parts[6], (int) $parts[2], (int) $parts[3], (int) $parts[1]);
        $fraction = $parts[7] ?? '';

        return gmdate('Y-m-d\TH:i:s.', (int) $time).str_pad($fraction, max(3, (int) ceil(strlen($fraction) / 3) * 3), '0').'Z';
    }

    /** @param  list<string>  $words */
    private function word(array $words, mixed $value, string $name): mixed
    {
        return match (true) {
            ! is_string($value) => $this->refuse($name, 'Expected a string value.'),
            ! in_array($value, $words, true) => $this->refuse($name, "Unrecognized enum value '{$value}', valid values are: ".implode(', ', $words).'.'),
            default => $value,
        };
    }

    private function refuse(string $name, string $why): null
    {
        $this->problems[$name] = $why;

        return null;
    }
}
