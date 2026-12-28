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

    private const PARAMETERS = [
        'POST /v1/payment_intents' => [
            'both' => ['amount', 'application_fee_amount', 'automatic_payment_methods', 'capture_method', 'confirm', 'confirmation_method', 'currency', 'customer', 'description', 'error_on_requires_action', 'expand', 'mandate', 'mandate_data', 'metadata', 'off_session', 'on_behalf_of', 'payment_method', 'payment_method_configuration', 'payment_method_data', 'payment_method_options', 'radar_options', 'receipt_email', 'return_url', 'setup_future_usage', 'shipping', 'statement_descriptor', 'statement_descriptor_suffix', 'transfer_data', 'transfer_group', 'use_stripe_sdk'],
            '2023-08-16' => ['payment_method_types'],
            '2026-12-16.endive' => ['allowed_payment_method_types', 'amount_details', 'confirmation_token', 'customer_account', 'excluded_payment_method_types', 'hooks', 'payment_details'],
        ],
        'POST /v1/payment_intents/{intent}' => [
            'both' => ['amount', 'application_fee_amount', 'capture_method', 'currency', 'customer', 'description', 'expand', 'metadata', 'payment_method', 'payment_method_configuration', 'payment_method_data', 'payment_method_options', 'receipt_email', 'setup_future_usage', 'shipping', 'statement_descriptor', 'statement_descriptor_suffix', 'transfer_data', 'transfer_group'],
            '2023-08-16' => ['payment_method_types'],
            '2026-12-16.endive' => ['allowed_payment_method_types', 'amount_details', 'customer_account', 'excluded_payment_method_types', 'hooks', 'payment_details'],
        ],
        'POST /v1/payment_intents/{intent}/cancel' => [
            'both' => ['cancellation_reason', 'expand'],
            '2023-08-16' => [],
            '2026-12-16.endive' => [],
        ],
        'POST /v1/payment_intents/{intent}/confirm' => [
            'both' => ['capture_method', 'client_secret', 'error_on_requires_action', 'expand', 'mandate', 'mandate_data', 'off_session', 'payment_method', 'payment_method_data', 'payment_method_options', 'radar_options', 'receipt_email', 'return_url', 'setup_future_usage', 'shipping', 'use_stripe_sdk'],
            '2023-08-16' => ['payment_method_types'],
            '2026-12-16.endive' => ['allowed_payment_method_types', 'amount_details', 'amount_to_confirm', 'confirmation_token', 'excluded_payment_method_types', 'hooks', 'payment_details'],
        ],
        'POST /v1/payment_intents/{intent}/capture' => [
            'both' => ['amount_to_capture', 'application_fee_amount', 'expand', 'final_capture', 'metadata', 'statement_descriptor', 'statement_descriptor_suffix', 'transfer_data'],
            '2023-08-16' => [],
            '2026-12-16.endive' => ['amount_details', 'hooks', 'payment_details'],
        ],
        'POST /v1/refunds' => [
            'both' => ['amount', 'charge', 'currency', 'customer', 'expand', 'instructions_email', 'metadata', 'origin', 'payment_intent', 'reason', 'refund_application_fee', 'reverse_transfer'],
            '2023-08-16' => [],
            '2026-12-16.endive' => [],
        ],
        'POST /v1/refunds/{refund}/cancel' => [
            'both' => ['expand'],
            '2023-08-16' => [],
            '2026-12-16.endive' => [],
        ],
        'POST /v1/refunds/{refund}' => [
            'both' => ['expand', 'metadata'],
            '2023-08-16' => [],
            '2026-12-16.endive' => [],
        ],
        'POST /v1/customers' => [
            'both' => ['address', 'balance', 'cash_balance', 'description', 'email', 'expand', 'invoice_prefix', 'invoice_settings', 'metadata', 'name', 'next_invoice_sequence', 'payment_method', 'phone', 'preferred_locales', 'shipping', 'source', 'tax', 'tax_exempt', 'tax_id_data', 'test_clock'],
            '2023-08-16' => ['coupon', 'promotion_code'],
            '2026-12-16.endive' => ['business_name', 'individual_name'],
        ],
        'POST /v1/customers/{customer}' => [
            'both' => ['address', 'balance', 'bank_account', 'card', 'cash_balance', 'default_alipay_account', 'default_bank_account', 'default_card', 'default_source', 'description', 'email', 'expand', 'invoice_prefix', 'invoice_settings', 'metadata', 'name', 'next_invoice_sequence', 'phone', 'preferred_locales', 'shipping', 'source', 'tax', 'tax_exempt'],
            '2023-08-16' => ['coupon', 'promotion_code'],
            '2026-12-16.endive' => ['business_name', 'individual_name'],
        ],
        'POST /v1/payment_methods/{payment_method}/attach' => [
            'both' => ['customer', 'expand'],
            '2023-08-16' => [],
            '2026-12-16.endive' => ['customer_account'],
        ],
        'POST /v1/payment_methods/{payment_method}/detach' => [
            'both' => ['expand'],
            '2023-08-16' => [],
            '2026-12-16.endive' => [],
        ],
        'POST /v1/setup_intents' => [
            'both' => ['attach_to_self', 'automatic_payment_methods', 'confirm', 'customer', 'description', 'expand', 'flow_directions', 'mandate_data', 'metadata', 'on_behalf_of', 'payment_method', 'payment_method_configuration', 'payment_method_data', 'payment_method_options', 'return_url', 'single_use', 'usage', 'use_stripe_sdk'],
            '2023-08-16' => ['payment_method_types'],
            '2026-12-16.endive' => ['allowed_payment_method_types', 'confirmation_token', 'customer_account', 'excluded_payment_method_types', 'radar_options'],
        ],
        'POST /v1/setup_intents/{intent}/confirm' => [
            'both' => ['client_secret', 'expand', 'mandate_data', 'payment_method', 'payment_method_data', 'payment_method_options', 'return_url', 'use_stripe_sdk'],
            '2023-08-16' => [],
            '2026-12-16.endive' => ['allowed_payment_method_types', 'confirmation_token', 'radar_options'],
        ],
        'POST /v1/payment_methods' => [
            'both' => ['acss_debit', 'affirm', 'afterpay_clearpay', 'alipay', 'au_becs_debit', 'bacs_debit', 'bancontact', 'billing_details', 'blik', 'boleto', 'card', 'cashapp', 'customer', 'customer_balance', 'eps', 'expand', 'fpx', 'giropay', 'grabpay', 'ideal', 'interac_present', 'klarna', 'konbini', 'link', 'metadata', 'oxxo', 'p24', 'payment_method', 'paynow', 'paypal', 'pix', 'promptpay', 'radar_options', 'sepa_debit', 'sofort', 'type', 'us_bank_account', 'wechat_pay', 'zip'],
            '2023-08-16' => [],
            '2026-12-16.endive' => ['allow_redisplay', 'alma', 'amazon_pay', 'billie', 'bizum', 'crypto', 'custom', 'kakao_pay', 'kr_card', 'mb_way', 'mobilepay', 'multibanco', 'naver_pay', 'nz_bank_account', 'pay_by_bank', 'payco', 'paypay', 'payto', 'revolut_pay', 'samsung_pay', 'satispay', 'scalapay', 'sequra', 'sunbit', 'swish', 'twint', 'upi', 'wero'],
        ],
        'POST /v1/payment_methods/{payment_method}' => [
            'both' => ['billing_details', 'card', 'expand', 'metadata', 'us_bank_account'],
            '2023-08-16' => ['link'],
            '2026-12-16.endive' => ['allow_redisplay'],
        ],
        'POST /v1/setup_intents/{intent}' => [
            'both' => ['attach_to_self', 'customer', 'description', 'expand', 'flow_directions', 'metadata', 'payment_method', 'payment_method_configuration', 'payment_method_data', 'payment_method_options'],
            '2023-08-16' => ['payment_method_types'],
            '2026-12-16.endive' => ['allowed_payment_method_types', 'customer_account', 'excluded_payment_method_types'],
        ],
        'POST /v1/setup_intents/{intent}/cancel' => [
            'both' => ['cancellation_reason', 'expand'],
            '2023-08-16' => [],
            '2026-12-16.endive' => [],
        ],
        'POST /v1/products' => [
            'both' => ['active', 'default_price_data', 'description', 'expand', 'id', 'images', 'metadata', 'name', 'package_dimensions', 'shippable', 'statement_descriptor', 'tax_code', 'unit_label', 'url'],
            '2023-08-16' => ['features'],
            '2026-12-16.endive' => ['marketing_features', 'tax_details'],
        ],
        'POST /v1/products/{id}' => [
            'both' => ['active', 'default_price', 'description', 'expand', 'images', 'metadata', 'name', 'package_dimensions', 'shippable', 'statement_descriptor', 'tax_code', 'unit_label', 'url'],
            '2023-08-16' => ['features'],
            '2026-12-16.endive' => ['marketing_features', 'tax_details'],
        ],
        'POST /v1/prices' => [
            'both' => ['active', 'billing_scheme', 'currency', 'currency_options', 'custom_unit_amount', 'expand', 'lookup_key', 'metadata', 'nickname', 'product', 'product_data', 'recurring', 'tax_behavior', 'tiers', 'tiers_mode', 'transfer_lookup_key', 'transform_quantity', 'unit_amount', 'unit_amount_decimal'],
            '2023-08-16' => [],
            '2026-12-16.endive' => [],
        ],
        'POST /v1/prices/{price}' => [
            'both' => ['active', 'currency_options', 'expand', 'lookup_key', 'metadata', 'nickname', 'tax_behavior', 'transfer_lookup_key'],
            '2023-08-16' => [],
            '2026-12-16.endive' => [],
        ],
        'GET /v1/customers/{customer}/payment_methods' => [
            'both' => ['ending_before', 'expand', 'limit', 'starting_after', 'type'],
            '2023-08-16' => [],
            '2026-12-16.endive' => ['allow_redisplay'],
        ],
        'GET /v1/payment_methods' => [
            'both' => ['customer', 'ending_before', 'expand', 'limit', 'starting_after', 'type'],
            '2023-08-16' => [],
            '2026-12-16.endive' => ['allow_redisplay', 'customer_account'],
        ],
        'GET /v1/products' => [
            'both' => ['active', 'created', 'ending_before', 'expand', 'ids', 'limit', 'shippable', 'starting_after', 'url'],
            '2023-08-16' => [],
            '2026-12-16.endive' => [],
        ],
        'GET /v1/prices' => [
            'both' => ['active', 'created', 'currency', 'ending_before', 'expand', 'limit', 'lookup_keys', 'product', 'recurring', 'starting_after', 'type'],
            '2023-08-16' => [],
            '2026-12-16.endive' => [],
        ],
        'POST /v1/subscriptions' => [
            'both' => ['add_invoice_items', 'application_fee_percent', 'automatic_tax', 'backdate_start_date', 'billing_cycle_anchor', 'billing_thresholds', 'cancel_at', 'cancel_at_period_end', 'collection_method', 'currency', 'customer', 'days_until_due', 'default_payment_method', 'default_source', 'default_tax_rates', 'description', 'expand', 'items', 'metadata', 'off_session', 'on_behalf_of', 'payment_behavior', 'payment_settings', 'pending_invoice_item_interval', 'proration_behavior', 'transfer_data', 'trial_end', 'trial_from_plan', 'trial_period_days', 'trial_settings'],
            '2023-08-16' => ['coupon', 'promotion_code'],
            '2026-12-16.endive' => ['billing_cycle_anchor_config', 'billing_mode', 'billing_schedules', 'customer_account', 'discounts', 'invoice_settings'],
        ],
        'POST /v1/subscriptions/{subscription_exposed_id}' => [
            'both' => ['add_invoice_items', 'application_fee_percent', 'automatic_tax', 'billing_cycle_anchor', 'billing_thresholds', 'cancel_at', 'cancel_at_period_end', 'cancellation_details', 'collection_method', 'days_until_due', 'default_payment_method', 'default_source', 'default_tax_rates', 'description', 'expand', 'items', 'metadata', 'off_session', 'on_behalf_of', 'pause_collection', 'payment_behavior', 'payment_settings', 'pending_invoice_item_interval', 'proration_behavior', 'proration_date', 'transfer_data', 'trial_end', 'trial_from_plan', 'trial_settings'],
            '2023-08-16' => ['coupon', 'promotion_code'],
            '2026-12-16.endive' => ['billing_schedules', 'discounts', 'invoice_settings'],
        ],
        'GET /v1/subscriptions' => [
            'both' => ['automatic_tax', 'collection_method', 'created', 'current_period_end', 'current_period_start', 'customer', 'ending_before', 'expand', 'limit', 'price', 'starting_after', 'status', 'test_clock'],
            '2023-08-16' => [],
            '2026-12-16.endive' => ['customer_account'],
        ],
        'GET /v1/invoices' => [
            'both' => ['collection_method', 'created', 'customer', 'due_date', 'ending_before', 'expand', 'limit', 'starting_after', 'status', 'subscription'],
            '2023-08-16' => [],
            '2026-12-16.endive' => ['customer_account'],
        ],
        'DELETE /v1/subscriptions/{subscription_exposed_id}' => [
            'both' => ['cancellation_details', 'expand', 'invoice_now', 'prorate'],
            '2023-08-16' => [],
            '2026-12-16.endive' => [],
        ],
    ];

    public static function supported(): string
    {
        return implode(' and ', array_map(fn (self $version): string => $version->value, self::cases()));
    }

    /** @return list<string> */
    public function parameters(string $endpoint): array
    {
        $lists = self::PARAMETERS[$endpoint] ?? null;

        return $lists === null ? [] : [...$lists['both'], ...$lists[$this->value]];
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

    /** @return array<string, null> */
    public function ownRecurringFields(): array
    {
        return $this === self::August2023 ? ['aggregate_usage' => null] : ['meter' => null];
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
