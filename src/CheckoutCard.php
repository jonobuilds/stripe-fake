<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * How a Checkout Session wants its card to be used: payment_method_options[card]. Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/checkout/sessions/create#create_checkout_session-payment_method_options-card
 */
final readonly class CheckoutCard
{
    /** What Stripe takes here. The fake acts on the two that read() answers, and shows the others. */
    private const NAMES = [
        'installments', 'request_extended_authorization', 'request_incremental_authorization', 'request_multicapture', 'request_overcapture', 'request_three_d_secure', 'restrictions',
        'setup_future_usage', 'statement_descriptor_suffix_kana', 'statement_descriptor_suffix_kanji',
    ];

    /** @return array{request_three_d_secure?: string, setup_future_usage?: string} */
    public static function read(RecordedRequest $request, string $mode): array
    {
        $options = Parameters::inside($request, 'payment_method_options');
        if ($options->isEmpty(PaymentTypes::CARD)) {
            throw StripeError::emptyParameter($options->name(PaymentTypes::CARD));
        }
        $card = $options->nested(PaymentTypes::CARD, null);
        $card->ensureOnly(self::NAMES);
        $wanted = array_filter([
            'request_three_d_secure' => $card->choice('request_three_d_secure', ['any', 'automatic', 'challenge']),
            'setup_future_usage' => $card->choice('setup_future_usage', ['off_session', 'on_session']),
        ], is_string(...));
        if (isset($wanted['setup_future_usage']) && $mode !== 'payment') {
            throw StripeError::refusedValue("payment_method_options[card][setup_future_usage] belongs to mode=payment, not to mode={$mode}.");
        }

        return $wanted;
    }

    /**
     * What the session shows, which always says how it asks for 3D Secure when it takes cards.
     *
     * @param  array<string, mixed>  $given  The parameters of the session.
     * @return array<array-key, mixed>|null
     */
    public static function shown(array $given): ?array
    {
        $options = is_array($given['payment_method_options'] ?? null) ? $given['payment_method_options'] : [];
        $types = $given['payment_method_types'] ?? $given['allowed_payment_method_types'] ?? [PaymentTypes::CARD];
        if (! is_array($types) || ! in_array(PaymentTypes::CARD, $types, true)) {
            return $options === [] ? null : $options;
        }
        $card = is_array($options[PaymentTypes::CARD] ?? null) ? $options[PaymentTypes::CARD] : [];
        if (is_array($card['installments'] ?? null) && is_string($card['installments']['enabled'] ?? null)) {
            $card['installments']['enabled'] = $card['installments']['enabled'] === 'true';
        }

        return [PaymentTypes::CARD => $card + ['request_three_d_secure' => 'automatic']] + $options;
    }
}
