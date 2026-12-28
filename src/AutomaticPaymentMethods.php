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
        if ($params->has('payment_method_types')) {
            if ($params->map('payment_method_types') !== ['card']) {
                throw $params->unsupported('payment_method_types other than card');
            }

            return null;
        }

        $given = $params->map('automatic_payment_methods', ['enabled', 'allow_redirects']);
        if ($given !== [] && ($given['enabled'] ?? null) !== 'true') {
            throw $params->unsupported('automatic_payment_methods without enabled=true');
        }

        $allowRedirects = $given['allow_redirects'] ?? 'always';
        if ($allowRedirects !== 'always' && $allowRedirects !== 'never') {
            throw $params->unsupported('automatic_payment_methods[allow_redirects]='.(is_string($allowRedirects) ? $allowRedirects : 'a nested value'));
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
