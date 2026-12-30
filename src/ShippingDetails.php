<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Where a payment is sent, as a payment and its charge show it.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/payment_intents/object#payment_intent_object-shipping
 */
final class ShippingDetails
{
    private const ADDRESS = ['city', 'country', 'line1', 'line2', 'postal_code', 'state'];

    private const OTHERS = ['carrier', 'name', 'phone', 'tracking_number'];

    /**
     * What a customer entered in Checkout.
     *
     * @param  array{name: string, address: array<string, string>}  $given
     * @return array<string, mixed>
     */
    public static function entered(array $given): array
    {
        return ['address' => $given['address'] + array_fill_keys(self::ADDRESS, null), 'name' => $given['name']] + array_fill_keys(self::OTHERS, null);
    }

    /**
     * New details replace all of the old ones. Checked in Stripe test mode on 2026-12-29.
     *
     * @param  array<string, mixed>|null  $current  What stays when the request names none.
     * @return array<string, mixed>|null
     */
    public static function read(Parameters $params, ?array $current = null, bool $canGo = false): ?array
    {
        if (! $params->has('shipping')) {
            return $current;
        }
        if ($params->isEmpty('shipping')) {
            return $canGo ? null : throw StripeError::emptyParameter('shipping');
        }
        $given = $params->nested('shipping', [...self::OTHERS, 'address']);
        if (! $given->has('address')) {
            throw StripeError::missingParameter($given->name('address'));
        }
        $given->required('name');
        $address = $given->nested('address', self::ADDRESS);

        return ['address' => self::lines($address, self::ADDRESS), ...self::lines($given, self::OTHERS)];
    }

    /**
     * @param  list<string>  $names
     * @return array<string, string|null>
     */
    private static function lines(Parameters $given, array $names): array
    {
        $lines = [];
        foreach ($names as $name) {
            $value = $given->string($name);
            $lines[$name] = $value === '' ? null : ($name === 'country' && $value !== null ? strtoupper($value) : $value); // Checked in Stripe test mode on 2026-12-30.
        }

        return $lines;
    }
}
