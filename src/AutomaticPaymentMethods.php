<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The payment methods that a PaymentIntent or a SetupIntent accepts, and the return_url that follows from them.
 *
 * @internal
 *
 * @link https://docs.stripe.com/changelog/2023-08-16/automatic-payment-methods
 */
final class AutomaticPaymentMethods
{
    /**
     * On by default since 2023-08-16, unless the request names its payment method types.
     *
     * @return array{enabled: bool, allow_redirects: string}|null
     */
    public static function from(Parameters $params): ?array
    {
        $given = $params->map('automatic_payment_methods', ['enabled', 'allow_redirects']);
        // Checked in Stripe test mode on 2026-12-30.
        if (PaymentTypes::parameter($params) !== null) {
            return ($given['enabled'] ?? null) === 'true' ? throw StripeError::refusedValue('Send either automatic_payment_methods or the types of payment methods, not both.') : null;
        }
        if ($given !== [] && ! isset($given['enabled'])) {
            throw StripeError::missingParameter('automatic_payment_methods[enabled]');
        }
        if ($given !== [] && $given['enabled'] !== 'true') {
            throw StripeError::refusedValue('Without automatic_payment_methods, the request has to name the payment_method_types.');
        }

        $allowRedirects = $given['allow_redirects'] ?? 'always';
        if ($allowRedirects !== 'always' && $allowRedirects !== 'never') {
            throw StripeError::refusedValue('automatic_payment_methods[allow_redirects] is always or never.', 'automatic_payment_methods[allow_redirects]');
        }

        return ['enabled' => true, 'allow_redirects' => $allowRedirects];
    }

    /** @param  array{enabled: bool, allow_redirects: string}|null  $settings */
    public static function ensureReturnUrl(?array $settings, Parameters $params): void
    {
        $mayRedirect = ($settings['allow_redirects'] ?? 'never') !== 'never';
        if ($mayRedirect && ! $params->has('return_url')) {
            throw StripeError::missingReturnUrl();
        }
    }
}
