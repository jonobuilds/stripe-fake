<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * A quantity such as 2.5 of an invoice item. Its quantity shows the whole units.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/invoiceitems/create#create_invoiceitem-quantity_decimal
 */
final class DecimalQuantity
{
    private const PLACES = 12;

    /** The quantity of a request without the zeros at its end. Null without one, and for an amount, which Stripe counts once. */
    public static function read(Parameters $params): ?string
    {
        if (! $params->has('quantity_decimal')) {
            return null;
        }
        $name = $params->name('quantity_decimal');
        if ($params->has('quantity')) {
            throw StripeError::refusedValue('An invoice item takes quantity or quantity_decimal, not both.', $params->name('quantity'));
        }
        $value = (string) $params->string('quantity_decimal');
        if (preg_match('/^(-?)([0-9]+)(?:\.([0-9]+))?$/', $value, $parts) !== 1) {
            throw StripeError::notANumber($name, $value);
        }
        if ($parts[1] === '-') {
            throw StripeError::refusedValue('A quantity cannot be negative.', $name);
        }
        $places = rtrim($parts[3] ?? '', '0');
        if (strlen($places) > self::PLACES) {
            throw StripeError::refusedValue('A quantity has at most '.self::PLACES.' decimal places.', $name);
        }
        $whole = ltrim($parts[2], '0') ?: '0';

        return $params->has('amount') ? null : $whole.($places === '' ? '' : ".{$places}");
    }

    /** What so many units cost. A part of a package is a package more or less. */
    public static function cost(Price $price, string $quantity): int
    {
        if (! str_contains($quantity, '.')) {
            return $price->total((int) $quantity);
        }
        if ($price->transform !== null) {
            $packages = (float) $quantity / $price->transform['divide_by'];

            return Rounding::nearest((float) $price->amount * ($price->transform['round'] === 'up' ? ceil($packages) : floor($packages)));
        }

        return Rounding::nearest(round((float) $price->amount * (float) $quantity, 6)); // Without the small errors of fractions.
    }
}
