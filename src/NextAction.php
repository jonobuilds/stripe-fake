<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use DateTimeImmutable;
use DateTimeZone;
use stdClass;

/** @internal */
final class NextAction
{
    /**
     * The customer proves that a bank account is theirs with the money that Stripe sends to it, which arrives on the next working day.
     * That day begins in San Francisco. Checked in Stripe test mode on 2026-12-28. The fake knows no bank holidays.
     *
     * @link https://docs.stripe.com/payments/ach-direct-debit/accept-a-payment#verify-with-microdeposits
     *
     * @return array<string, mixed>
     */
    public static function verify(string $id): array
    {
        return ['type' => 'verify_with_microdeposits', 'verify_with_microdeposits' => [
            'arrival_date' => (new DateTimeImmutable('@'.Clock::now()))->setTimezone(new DateTimeZone('America/Los_Angeles'))->modify('next weekday')->setTime(0, 0)->getTimestamp(),
            'hosted_verification_url' => "https://stripe-fake.invalid/microdeposits/{$id}",
            'microdeposit_type' => 'descriptor_code',
        ]];
    }

    /**
     * The agent asks its customer to authenticate, and the shop has nothing to do. Checked in Stripe test mode on 2026-12-29.
     *
     * @return array<string, mixed>
     */
    public static function askAgent(): array
    {
        return ['type' => 'shared_payment_token_action', 'shared_payment_token_action' => new stdClass];
    }

    /**
     * Where the customer comes back to after authenticating a card, or null when Stripe.js asks them on your own page.
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/payment_intents/create#create_payment_intent-use_stripe_sdk
     */
    public static function returnUrl(Parameters $params, ?string $given): ?string
    {
        return $params->boolean('use_stripe_sdk') ? null : $given;
    }

    /**
     * @link https://docs.stripe.com/api/payment_intents/object#payment_intent_object-next_action
     * @link https://docs.stripe.com/api/setup_intents/object#setup_intent_object-next_action
     *
     * @return array<string, mixed>
     */
    public static function authenticate(string $id, ?string $returnUrl): array
    {
        return $returnUrl === null
            ? ['type' => 'use_stripe_sdk', 'use_stripe_sdk' => new stdClass]
            : ['type' => 'redirect_to_url', 'redirect_to_url' => [
                'return_url' => $returnUrl,
                // A reserved domain that can never resolve: https://www.rfc-editor.org/rfc/rfc2606#section-2
                'url' => "https://stripe-fake.invalid/authenticate/{$id}",
            ]];
    }
}
