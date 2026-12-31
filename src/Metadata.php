<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** @internal */
final class Metadata
{
    public const MOST = 50;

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
        if (is_string($new)) {
            return [];
        }
        $merged = array_filter(array_replace($current, $new), fn (mixed $value): bool => $value !== '');
        if (count($merged) > self::MOST) { // Checked in Stripe test mode on 2026-12-31.
            throw StripeError::refusedValue('Metadata can have up to '.self::MOST.' keys. This metadata originally had '.count($current)." keys but you've made a request that would result in a total of ".count($merged).' keys. Consider pruning old values from the metadata.');
        }

        return $merged;
    }
}
