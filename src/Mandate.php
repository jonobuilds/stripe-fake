<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use stdClass;

/**
 * What a customer agrees to before their bank account is debited, or before a payment method such as PayPal is charged without them.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/ach-direct-debit#mandates
 */
final class Mandate
{
    /**
     * Checks what a request says about it.
     *
     * @return array<string, mixed> As a mandate shows it.
     */
    public static function read(Parameters $params, ?string $type): array
    {
        if ($type === PaymentTypes::BACS) {
            // Only a page of Stripe can ask for a Bacs mandate, unless Stripe allows your account more. Checked in Stripe test mode on 2026-12-29.
            throw StripeError::refusedValue('An account needs the permission of Stripe to send mandate_data for bacs_debit. Let the customer agree in Checkout or in the browser instead.');
        }
        if ($params->isEmpty('mandate_data')) {
            throw StripeError::emptyParameter('mandate_data'); // Checked in Stripe test mode on 2026-12-31.
        }
        $acceptance = $params->nested('mandate_data', ['customer_acceptance'])->nested('customer_acceptance', ['accepted_at', 'offline', 'online', 'type']);
        $acceptance->required('type');
        if ($acceptance->oneOf('type', ['offline', 'online']) === 'offline') {
            if ($type === PaymentTypes::ACSS) { // Checked in Stripe test mode on 2026-12-30.
                throw StripeError::refusedValue('A mandate for acss_debit cannot be accepted offline.', $acceptance->name('type'));
            }

            return ['accepted_at' => self::when($acceptance), 'offline' => new stdClass, 'type' => 'offline'];
        }
        if (! $acceptance->has('online')) {
            throw StripeError::missingParameter($acceptance->name('online')); // Checked in Stripe test mode on 2026-12-28.
        }
        $online = $acceptance->nested('online', ['ip_address', 'user_agent']);

        return [
            'accepted_at' => self::when($acceptance),
            'online' => ['ip_address' => $online->required('ip_address'), 'user_agent' => $online->required('user_agent')],
            'type' => 'online',
        ];
    }

    /**
     * What Stripe says itself for its test accounts, and what the fake says for a customer in the browser. Checked in Stripe test mode on 2026-12-30.
     *
     * @return array<string, mixed>
     */
    public static function accepted(int $when): array
    {
        return ['accepted_at' => $when, 'online' => ['ip_address' => '127.0.0.1', 'user_agent' => 'Stripe System'], 'type' => 'online'];
    }

    private static function when(Parameters $acceptance): int
    {
        $given = $acceptance->string('accepted_at');

        return $given === null ? Clock::now() : (int) $given;
    }
}
