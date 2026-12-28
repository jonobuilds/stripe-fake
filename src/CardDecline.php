<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/** @internal */
final class CardDecline
{
    /**
     * Declines reported with the error code card_declined.
     *
     * @link https://docs.stripe.com/declines/codes
     */
    private const CARD_DECLINED = [
        'approve_with_id', 'call_issuer', 'card_not_supported', 'card_velocity_exceeded', 'currency_not_supported', 'do_not_honor',
        'duplicate_transaction', 'fraudulent', 'generic_decline', 'incorrect_pin', 'insufficient_funds', 'invalid_account',
        'invalid_amount', 'invalid_pin', 'issuer_not_available', 'lost_card', 'merchant_blacklist', 'mobile_device_authentication_required',
        'new_account_information_available', 'no_action_taken', 'not_permitted', 'offline_pin_required', 'online_or_offline_pin_required',
        'pickup_card', 'pin_try_exceeded', 'reenter_transaction', 'restricted_card', 'revocation_of_all_authorizations',
        'revocation_of_authorization', 'security_violation', 'service_not_allowed', 'stolen_card', 'stop_payment_order',
        'testmode_decline', 'transaction_not_allowed', 'withdrawal_count_limit_exceeded',
    ];

    /**
     * Declines with an error code of their own. The testing page gives no decline code for the first three,
     * but Stripe test mode sends one, and the param. Checked on 2026-12-28 with 2026-12-16.endive.
     *
     * @link https://docs.stripe.com/testing#declined-payments
     * @link https://docs.stripe.com/payments/save-and-reuse authentication_required is both the code and the decline code.
     */
    private const OWN_CODE = [
        'expired_card' => ['code' => 'expired_card', 'decline_code' => 'expired_card', 'param' => 'exp_month', 'message' => 'Your card has expired.'],
        'incorrect_cvc' => ['code' => 'incorrect_cvc', 'decline_code' => 'incorrect_cvc', 'param' => 'cvc', 'message' => "Your card's security code is incorrect."],
        'processing_error' => ['code' => 'processing_error', 'decline_code' => 'processing_error', 'message' => 'An error occurred while processing your card.'],
        'authentication_required' => [
            'code' => 'authentication_required',
            'decline_code' => 'authentication_required',
            'message' => 'Your card was declined. This transaction requires authentication.',
        ],
    ];

    public static function ensureSupported(string $declineCode): void
    {
        if (! in_array($declineCode, self::CARD_DECLINED, true) && ! isset(self::OWN_CODE[$declineCode])) {
            throw new StripeFakeException(
                "stripe-fake cannot decline a card with '{$declineCode}'. Either Stripe does not document it for cards, "
                .'or the documentation does not say how the error reports it. See https://docs.stripe.com/declines/codes'
            );
        }
    }

    /** @return array<string, string> */
    public static function error(string $declineCode): array
    {
        return ['type' => 'card_error'] + (self::OWN_CODE[$declineCode] ?? [
            'code' => 'card_declined',
            'decline_code' => $declineCode,
            'message' => 'Your card was declined.',
        ]);
    }
}
