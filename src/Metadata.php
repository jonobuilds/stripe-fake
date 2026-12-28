<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** @internal */
final class Metadata
{
    /**
     * New keys are merged in, an empty value removes a key, and an empty string removes them all.
     *
     * @link https://docs.stripe.com/api/metadata
     *
     * @param  array<array-key, mixed>  $current
     * @param  array<array-key, mixed>|string  $new
     * @return array<array-key, mixed>
     */
    public static function merge(array $current, array|string $new): array
    {
        return is_string($new)
            ? []
            : array_filter(array_replace($current, $new), fn (mixed $value): bool => $value !== '');
    }
}
