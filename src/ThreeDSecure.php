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

    /** The bank was asked, and does not take part. */
    private const TRIED = '06';

    /** Nobody asked, or the customer did not pass. */
    public const NOT_VOUCHED = '07';

    /**
     * Once it is over. A bank that has no question for the customer only acknowledges the attempt that the application asked for.
     *
     * @return array<string, string|null>|null
     */
    public static function passed(PaymentMethod $card, PaymentTypes $types): ?array
    {
        return match (true) {
            ! $types->wantAuthentication($card) || TestCards::isEnrolled($card->testCard) => self::details(isPassed: true),
            $card->testCard === 'pm_card_threeDSecureOptionalProcessingError' => null,
            default => ['authentication_flow' => null, 'electronic_commerce_indicator' => self::TRIED, 'result' => 'attempt_acknowledged'] + self::details(isPassed: true),
        };
    }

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
