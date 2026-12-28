<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * The shipping rate endpoints, and the shipping options of Checkout and payment links.
 *
 * The rules were checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/shipping_rates
 */
final readonly class ShippingRates implements Endpoints
{
    private Resource $rates;

    public function __construct(private Library $library, Events $events)
    {
        $this->rates = new Resource(
            $library, $events, 'shipping_rate', '/v1/shipping_rates', 'shr', 'id',
            create: fn (array $given): array => self::values($given),
            update: fn (array $given, Record $rate): array => Input::merge($rate->values, $given),
            filters: ['active' => 'active', 'currency' => ''],
            called: 'shipping rate',
            isListed: fn (array $rate, array $given): bool => ! isset($given['currency']) || (is_array($rate['fixed_amount'] ?? null) && $rate['fixed_amount']['currency'] === $given['currency']),
        );
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return $this->rates->routes();
    }

    /**
     * What a shipping_options parameter makes. Stripe makes a rate that is not active for shipping_rate_data.
     *
     * @return list<Record>
     */
    public function read(mixed $given, ?string $account): array
    {
        $rates = [];
        foreach (is_array($given) ? array_values($given) : [] as $place => $option) {
            $option = is_array($option) ? $option : [];
            $id = $option['shipping_rate'] ?? null;
            if (is_string($id)) {
                $rates[] = $this->library->record('shipping_rate', $id, $account) ?? throw StripeError::noSuch(400, 'shipping rate', $id, "shipping_options[{$place}][shipping_rate]");
            } elseif (is_array($option['shipping_rate_data'] ?? null)) {
                $rates[] = $this->library->add(new Record('shipping_rate', Id::make('shr'), $account, ['active' => false] + self::values(Library::named($option['shipping_rate_data']))));
            } else {
                throw StripeError::refusedValue('A shipping option needs a shipping_rate or shipping_rate_data.', "shipping_options[{$place}]");
            }
        }

        return $rates;
    }

    public static function amount(Record $rate): int
    {
        $amount = $rate->map('fixed_amount')['amount'] ?? 0;

        return is_int($amount) ? $amount : 0;
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private static function values(array $given): array
    {
        if (! is_array($given['fixed_amount'] ?? null)) {
            throw StripeError::refusedValue('A shipping rate needs a fixed_amount.');
        }

        return $given + ['active' => true, 'metadata' => [], 'tax_behavior' => 'unspecified', 'type' => 'fixed_amount'];
    }
}
