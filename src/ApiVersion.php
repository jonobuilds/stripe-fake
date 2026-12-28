<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What differs between the API versions that the supported stripe-php releases send.
 *
 * tests/Feature/OpenApiTest.php checks these lists against Stripe's OpenAPI specification.
 *
 * @internal
 */
enum ApiVersion: string
{
    case August2023 = '2023-08-16';
    case December2026 = '2026-12-16.endive';

    public static function supported(): string
    {
        return implode(' and ', array_map(fn (self $version): string => $version->value, self::cases()));
    }

    /** @return list<string> */
    public function parameters(string $endpoint): array
    {
        /** @var array<string, array<string, list<string>>> $all */
        static $all = require __DIR__.'/endpoint-parameters.php';

        return [...$all[$endpoint]['both'] ?? [], ...$all[$endpoint][$this->value] ?? []];
    }

    /** @link https://docs.stripe.com/changelog/2024-04-10/automatic-sync-default-paymentintents */
    public function defaultCaptureMethod(): string
    {
        return $this === self::August2023 ? 'automatic' : 'automatic_async';
    }

    /**
     * PaymentIntent fields that only this version returns. All of them are nullable.
     *
     * @return list<string>
     */
    public function ownPaymentIntentFields(): array
    {
        return $this === self::August2023
            ? []
            : ['allowed_payment_method_types', 'customer_account', 'excluded_payment_method_types', 'managed_payments', 'payment_record'];
    }

    /**
     * SetupIntent fields that only this version returns. All of them are nullable.
     *
     * @return list<string>
     */
    public function ownSetupIntentFields(): array
    {
        return $this === self::August2023
            ? []
            : ['allowed_payment_method_types', 'customer_account', 'excluded_payment_method_types', 'managed_payments'];
    }

    /** @return array<string, null> */
    public function ownCustomerFields(): array
    {
        return $this === self::August2023 ? [] : ['customer_account' => null];
    }

    /** @return array<string, list<never>|null> */
    public function ownProductFields(): array
    {
        return $this === self::August2023 ? ['features' => []] : ['marketing_features' => [], 'tax_details' => null];
    }

    /** @return array<string, string|null> */
    public function ownPaymentMethodFields(): array
    {
        return $this === self::August2023 ? [] : ['allow_redisplay' => 'unspecified', 'customer_account' => null];
    }

    /** @return array<string, null> */
    public function ownBillingDetails(): array
    {
        return $this === self::August2023 ? [] : ['tax_id' => null];
    }

    /** @return array<string, string> */
    public function ownCardFields(string $brand): array
    {
        return $this === self::August2023 ? [] : [
            // The specification names three brands differently here.
            'display_brand' => ['amex' => 'american_express', 'diners' => 'diners_club', 'unionpay' => 'union_pay'][$brand] ?? $brand,
            'regulated_status' => 'unregulated',
        ];
    }
}
