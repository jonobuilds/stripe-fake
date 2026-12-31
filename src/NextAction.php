<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use DateTimeImmutable;
use DateTimeZone;
use stdClass;

/** @internal */
final class NextAction
{
    /** The number on every voucher of OXXO in Stripe test mode. */
    public const OXXO_NUMBER = '12345678901234657890123456789012';

    /**
     * The customer proves that a bank account is theirs with the money that Stripe sends to it, which arrives on the next working day.
     * That day begins in San Francisco. Checked in Stripe test mode on 2026-12-28. The fake knows no bank holidays.
     *
     * @link https://docs.stripe.com/payments/ach-direct-debit/accept-a-payment#verify-with-microdeposits
     *
     * @param  bool  $isInCanada  Where the customer looks for two amounts, and not for a code.
     * @return array<string, mixed>
     */
    public static function verify(string $id, bool $isInCanada): array
    {
        return ['type' => 'verify_with_microdeposits', 'verify_with_microdeposits' => [
            'arrival_date' => (new DateTimeImmutable('@'.Clock::now()))->setTimezone(new DateTimeZone('America/Los_Angeles'))->modify('next weekday')->setTime(0, 0)->getTimestamp(),
            'hosted_verification_url' => "https://stripe-fake.invalid/microdeposits/{$id}",
            'microdeposit_type' => $isInCanada ? 'amounts' : 'descriptor_code',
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

    /** When the QR code of a Pix setup expires, which is three hours after midnight UTC. Checked in Stripe test mode on 2026-12-30. */
    private static function midnightInBrazil(): int
    {
        $brazil = Clock::now() - 3 * 60 * 60;

        return $brazil - $brazil % 86400 + 27 * 60 * 60;
    }

    /**
     * Where the customer goes on with a payment method of a type in RedirectMethods. Checked in Stripe test mode on 2026-12-30, except those of
     * boleto, promptpay and swish, which follow the specification and the documentation.
     *
     * @param  array<string, mixed>  $wanted  What payment_method_options says about the type.
     * @return array<string, mixed>
     */
    public static function leave(string $type, string $id, ?string $returnUrl, array $wanted = []): array
    {
        $page = "https://stripe-fake.invalid/authenticate/{$id}";
        $images = ['image_url_png' => "{$page}.png", 'image_url_svg' => "{$page}.svg"];
        $minutes = fn (int $minutes): int => Clock::now() + $minutes * 60;
        // A voucher is good until the end of a day in its own country.
        $endOfDay = fn (int $days, string $zone): int => (new DateTimeImmutable('@'.Clock::now()))->setTimezone(new DateTimeZone($zone))->modify("+{$days} days")->setTime(23, 59, 59)->getTimestamp();
        $days = is_int($wanted['expires_after_days'] ?? null) ? $wanted['expires_after_days'] : null;
        $end = is_int($wanted['expires_at'] ?? null) ? $wanted['expires_at'] : null;

        [$name, $details] = match ($type) {
            'alipay' => ['alipay_handle_redirect', ['native_data' => $page, 'native_url' => $page, 'return_url' => $returnUrl, 'url' => $page]],
            'bizum' => ['await_authorization', null],
            'blik' => ['blik_authorize', new stdClass],
            'boleto' => ['boleto_display_details', ['expires_at' => $endOfDay($days ?? 3, 'America/Sao_Paulo'), 'hosted_voucher_url' => $page, 'number' => '01010101010101010101010101010101010101010101010', 'pdf' => "{$page}.pdf"]],
            'cashapp' => ['cashapp_handle_redirect_or_display_qr_code', ['hosted_instructions_url' => $page, 'mobile_auth_url' => $page, 'qr_code' => ['expires_at' => Clock::now() + 21, ...$images]]], // The page of Stripe then shows another one.
            'konbini' => ['konbini_display_details', ['expires_at' => $end ?? $endOfDay($days ?? 3, 'Asia/Tokyo'), 'hosted_voucher_url' => $page, 'stores' => array_fill_keys(['familymart', 'lawson', 'ministop', 'seicomart'], ['confirmation_number' => $wanted['confirmation_number'] ?? '17041655993', 'payment_code' => '123456'])]],
            'mb_way' => ['mb_way_await_authorization', null],
            'multibanco' => ['multibanco_display_details', ['entity' => '12345', 'expires_at' => $minutes(7 * 24 * 60), 'hosted_voucher_url' => $page, 'reference' => '123456789']],
            'oxxo' => ['oxxo_display_details', ['expires_after' => $endOfDay($days ?? 5, 'America/Mexico_City'), 'hosted_voucher_url' => $page, 'number' => self::OXXO_NUMBER]],
            'paynow' => ['paynow_display_qr_code', ['data' => 'stripe-fake', 'hosted_instructions_url' => $page, ...$images]],
            'payto' => ['payto_await_authorization', null],
            'pix' => ['pix_display_qr_code', ['data' => 'stripe-fake', 'expires_at' => str_starts_with($id, 'seti_') ? self::midnightInBrazil() : $end ?? Clock::now() + (is_int($wanted['expires_after_seconds'] ?? null) ? $wanted['expires_after_seconds'] : 4 * 60 * 60), 'hosted_instructions_url' => $page, ...$images]],
            'promptpay' => ['promptpay_display_qr_code', ['data' => 'stripe-fake', 'hosted_instructions_url' => $page, ...$images]],
            'swish' => ['swish_handle_redirect_or_display_qr_code', ['hosted_instructions_url' => $page, 'qr_code' => ['data' => 'stripe-fake', 'expires_at' => $minutes(3), ...$images]]],
            'upi' => ['upi_handle_redirect_or_display_qr_code', ['hosted_instructions_url' => $page, 'qr_code' => ['expires_at' => $minutes(5), ...$images]]],
            'wechat_pay' => ['wechat_pay_display_qr_code', ['data' => 'weixin://stripe-fake', 'hosted_instructions_url' => $page, 'image_data_url' => 'data:image/png;base64,', ...$images]],
            default => ['redirect_to_url', ['return_url' => $returnUrl, 'url' => $page]],
        };

        return $details === null ? ['type' => $name] : ['type' => $name, $name => $details];
    }

    /**
     * When a voucher or a QR code of Pix can no longer be paid, or null when the customer has none.
     *
     * @param  array<string, mixed>|null  $action
     */
    public static function voucherEnds(?array $action): ?int
    {
        foreach (['boleto_display_details' => 'expires_at', 'konbini_display_details' => 'expires_at', 'multibanco_display_details' => 'expires_at', 'oxxo_display_details' => 'expires_after', 'pix_display_qr_code' => 'expires_at'] as $type => $name) {
            $details = $action[$type] ?? null;
            if (is_array($details) && is_int($details[$name] ?? null)) {
                return $details[$name];
            }
        }

        return null;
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
