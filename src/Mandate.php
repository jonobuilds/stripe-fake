<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a customer agrees to before their bank account is debited.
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
        if ($type !== PaymentTypes::BANK_ACCOUNT) {
            throw $params->unsupported('mandate_data with a payment method that is not a bank account');
        }
        $acceptance = $params->nested('mandate_data', ['customer_acceptance'])->nested('customer_acceptance', ['accepted_at', 'offline', 'online', 'type']);
        $acceptance->required('type');
        if ($acceptance->oneOf('type', ['offline', 'online']) === 'offline') {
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
