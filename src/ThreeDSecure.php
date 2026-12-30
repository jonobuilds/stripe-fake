<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a charge and an attempt to save a card say about the customer's answer to their bank. Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/charges/object#charge_object-payment_method_details-card-three_d_secure
 */
final class ThreeDSecure
{
    /** The bank vouches for the customer. */
    public const VOUCHED = '05';

    /** Nobody asked, or the customer did not pass. */
    public const NOT_VOUCHED = '07';

    /** @return array<string, string|null> */
    public static function details(bool $isPassed): array
    {
        return [
            'authentication_flow' => 'challenge',
            'electronic_commerce_indicator' => $isPassed ? self::VOUCHED : self::NOT_VOUCHED,
            'result' => $isPassed ? 'authenticated' : 'failed',
            'result_reason' => $isPassed ? null : 'canceled',
            'transaction_id' => Id::make('3ds'),
            'version' => '2.1.0',
        ];
    }
}
