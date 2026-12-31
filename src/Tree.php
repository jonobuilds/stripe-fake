<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Fields inside fields, as the objects below /v2 have them, by a path such as "defaults.profile.business_url".
 *
 * @internal
 */
final class Tree
{
    /** @param  array<array-key, mixed>  $values */
    public static function get(array $values, string $path): mixed
    {
        $value = $values;
        foreach (explode('.', $path) as $name) {
            $value = is_array($value) ? $value[$name] ?? null : null;
        }

        return $value;
    }

    /**
     * Whether there is anything, null too.
     *
     * @param  array<array-key, mixed>  $values
     */
    public static function has(array $values, string $path): bool
    {
        $names = explode('.', $path);
        $last = array_pop($names);

        return array_key_exists($last, $names === [] ? $values : self::map($values, implode('.', $names)));
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public static function map(array $values, string $path): array
    {
        $value = self::get($values, $path);

        return is_array($value) ? $value : [];
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    public static function words(array $values, string $path): array
    {
        return array_values(array_filter(self::map($values, $path), is_string(...)));
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public static function without(array $values, string $path): array
    {
        [$name, $rest] = explode('.', $path, 2) + [1 => null];
        if ($rest === null) {
            unset($values[$name]);
        } elseif (is_array($values[$name] ?? null)) {
            $values[$name] = self::without($values[$name], $rest);
        }

        return $values;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public static function set(array $values, string $path, mixed $new): array
    {
        [$name, $rest] = explode('.', $path, 2) + [1 => null];
        $values[$name] = $rest === null ? $new : self::set(is_array($values[$name] ?? null) ? $values[$name] : [], $rest, $new);

        return $values;
    }

    /**
     * What an update leaves. It only names what changes, a list replaces the old one, and null takes a value away.
     *
     * @link https://docs.stripe.com/api-v2-overview
     *
     * @param  array<array-key, mixed>  $old
     * @param  array<array-key, mixed>  $new
     * @return array<array-key, mixed>
     */
    public static function merge(array $old, array $new): array
    {
        foreach ($new as $name => $value) {
            $before = $old[$name] ?? null;
            $old[$name] = is_array($value) && ! ($value !== [] && array_is_list($value)) && is_array($before) && ! ($before !== [] && array_is_list($before))
                ? self::merge($before, $value)
                : $value;
        }

        return $old;
    }

    /**
     * Only what is null, which JsonInput leaves out.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public static function nulls(array $values): array
    {
        $nulls = [];
        foreach ($values as $name => $value) {
            $inside = is_array($value) && ! array_is_list($value) ? self::nulls($value) : [];
            if ($value === null || $inside !== []) {
                $nulls[$name] = $value === null ? null : $inside;
            }
        }

        return $nulls;
    }
}
