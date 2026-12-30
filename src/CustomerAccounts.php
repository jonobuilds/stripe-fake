<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Which account below /v2 a customer is, because everything with a customer also names their account. IDs are never made twice, so one list does for every fake.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/use-accounts-as-customers
 */
final class CustomerAccounts
{
    /** @var array<string, string> The ID of the account by that of the customer. */
    private static array $accounts = [];

    public static function join(Customer $customer, Record $account): void
    {
        self::$accounts[$customer->id] = $account->id;
    }

    public static function of(Customer $customer): ?string
    {
        return self::$accounts[$customer->id] ?? null;
    }

    /**
     * An object with the account of its customer. Checked in Stripe test mode on 2026-12-30.
     *
     * @param  array<string, mixed>  $object
     * @return array<string, mixed>
     */
    public static function named(array $object, string $of): array
    {
        if (self::$accounts === [] || ! array_key_exists('customer_account', $object)) {
            return $object;
        }
        $customer = $object[$of === 'customer' ? 'id' : 'customer'] ?? null;
        $object['customer_account'] ??= is_string($customer) ? self::$accounts[$customer] ?? null : null;

        return $object;
    }
}
