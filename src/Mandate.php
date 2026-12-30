<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a customer agrees to before their bank account is debited, or before a payment method such as PayPal is charged without them.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/ach-direct-debit#mandates
 */
final class Mandate
{
    /** Checks what a request says about it. Nothing of it is ever shown. */
    public static function read(Parameters $params, ?string $type): void
    {
        if ($type === null || (! PaymentTypes::isDebit($type) && RedirectMethods::usages($type) === [])) {
            throw $params->unsupported('mandate_data with a payment method that is no bank account and cannot be saved');
        }
        if ($type === PaymentTypes::BACS) {
            // Only a page of Stripe can ask for a Bacs mandate, unless Stripe allows your account more. Checked in Stripe test mode on 2026-12-29.
            throw StripeError::refusedValue('An account needs the permission of Stripe to send mandate_data for bacs_debit. Let the customer agree in Checkout or in the browser instead.');
        }
        $acceptance = $params->nested('mandate_data', ['customer_acceptance'])->nested('customer_acceptance', ['accepted_at', 'offline', 'online', 'type']);
        $acceptance->required('type');
        if ($acceptance->oneOf('type', ['offline', 'online']) === 'offline') {
            if ($type === PaymentTypes::ACSS) { // Checked in Stripe test mode on 2026-12-30.
                throw StripeError::refusedValue('A mandate for acss_debit cannot be accepted offline.', $acceptance->name('type'));
            }

            return;
        }
        if (! $acceptance->has('online')) {
            throw StripeError::missingParameter($acceptance->name('online')); // Checked in Stripe test mode on 2026-12-28.
        }
        $online = $acceptance->nested('online', ['ip_address', 'user_agent']);
        $online->required('ip_address');
        $online->required('user_agent');
    }
}
