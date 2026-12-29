<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use stdClass;

/**
 * The US bank accounts that Stripe has for tests, and what a payment method or a charge says about them. For the ones that are not
 * here, lastPayment()->failsToSettle() does what they do.
 *
 * Checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/ach-direct-debit/accept-a-payment#test-integration
 */
final class TestBankAccounts
{
    /** It needs no microdeposits, whatever verification_method says. */
    private const VERIFIED = 'pm_usBankAccount_success';

    /** It waits for microdeposits. By itself it fails a few seconds later, but until then they can be confirmed. */
    private const UNVERIFIED = 'pm_usBankAccount_failMicrodeposits';

    /** The last four digits. */
    private const ACCOUNTS = [self::VERIFIED => '6789', self::UNVERIFIED => '6661'];

    public static function isKnown(string $name): bool
    {
        return isset(self::ACCOUNTS[$name]);
    }

    public static function isUnverified(string $name): bool
    {
        return $name === self::UNVERIFIED;
    }

    public static function billingDetails(string $name): BillingDetails
    {
        return new BillingDetails(
            ['email' => substr($name, strlen('pm_usBankAccount_')).'@example.com', 'name' => "Created from {$name}"],
            ['city' => 'city', 'country' => 'US', 'line1' => 'Test line1', 'postal_code' => '12345', 'state' => 'CA'],
        );
    }

    /** @return array<string, mixed> */
    public static function method(PaymentMethod $account): array
    {
        return self::details($account) + [
            'financial_connections_account' => null,
            'networks' => ['preferred' => 'ach', 'supported' => ['ach']],
            'status_details' => new stdClass,
        ];
    }

    /** @return array<string, mixed> */
    public static function charge(PaymentMethod $account, string $mandate): array
    {
        return self::details($account) + ['mandate' => $mandate, 'payment_reference' => null];
    }

    /** @return array<string, mixed> */
    private static function details(PaymentMethod $account): array
    {
        return [
            'account_holder_type' => 'individual',
            'account_type' => 'checking',
            'bank_name' => 'STRIPE TEST BANK',
            'fingerprint' => $account->fingerprint(),
            'last4' => self::ACCOUNTS[$account->testCard],
            'routing_number' => '110000000', // Stripe's own routing number for tests.
        ];
    }
}
