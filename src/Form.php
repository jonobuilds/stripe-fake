<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Reads a form or the end of an address. PHP's own parse_str() does the same, but leaves out everything after the first 1,000 values, and a
 * large request to Stripe has more.
 *
 * @internal
 *
 * @link https://www.php.net/manual/en/info.configuration.php#ini.max-input-vars
 */
final class Form
{
    /** @return array<array-key, mixed> */
    public static function parse(string $form): array
    {
        $all = [];
        foreach (explode('&', $form) as $pair) {
            [$name, $value] = explode('=', $pair, 2) + [1 => ''];
            $name = ltrim(urldecode($name));
            if ($name !== '') {
                self::put($all, self::keys($name), urldecode($value));
            }
        }

        return $all;
    }

    /** @return array<array-key, mixed> What an address asks for, after its question mark. */
    public static function in(string $address): array
    {
        return self::parse((string) parse_url($address, PHP_URL_QUERY));
    }

    /** @return non-empty-list<string> Such as items, 0 and price for items[0][price]. An empty one adds to a list. */
    private static function keys(string $name): array
    {
        $first = strpos($name, '[', 1);
        if ($first === false || preg_match_all('/\G\[([^\]]*)\]/', $name, $inside, offset: $first) < 1) {
            return [$name];
        }

        return [substr($name, 0, $first), ...$inside[1]];
    }

    /**
     * @param  array<array-key, mixed>  $all
     * @param  list<string>  $keys
     */
    private static function put(array &$all, array $keys, string $value): void
    {
        $at = &$all;
        foreach ($keys as $key) {
            $at = is_array($at) ? $at : [];
            if ($key === '') {
                $at[] = null;
                $key = array_key_last($at);
            }
            $at[$key] ??= null;
            $at = &$at[$key];
        }
        $at = $value;
    }
}
