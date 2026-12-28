<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * Puts whole objects in the place of their IDs when a request asks for that with "expand".
 *
 * @internal
 *
 * @link https://docs.stripe.com/expand
 */
final readonly class Expansion
{
    /** "Expansions have a maximum depth of four levels." */
    private const DEEPEST = 4;

    /** The fields that hold the ID of another object, and what it is. From Stripe's OpenAPI specification, for both API versions together. */
    public const LINKS = [
        'payment_intent' => ['application' => 'application', 'customer' => 'customer', 'invoice' => 'invoice', 'latest_charge' => 'charge', 'on_behalf_of' => 'account', 'payment_method' => 'payment_method', 'payment_record' => 'payment_record', 'review' => 'review'],
        'charge' => ['application' => 'application', 'application_fee' => 'application_fee', 'balance_transaction' => 'balance_transaction', 'customer' => 'customer', 'failure_balance_transaction' => 'balance_transaction', 'invoice' => 'invoice', 'on_behalf_of' => 'account', 'payment_intent' => 'payment_intent', 'review' => 'review', 'source_transfer' => 'transfer', 'transfer' => 'transfer'],
        'refund' => ['application' => 'application', 'balance_transaction' => 'balance_transaction', 'charge' => 'charge', 'customer' => 'customer', 'failure_balance_transaction' => 'balance_transaction', 'payment_intent' => 'payment_intent', 'payment_method' => 'payment_method', 'source_transfer_reversal' => 'transfer_reversal', 'transfer_reversal' => 'transfer_reversal'],
        'customer' => ['default_source' => 'bank_account', 'test_clock' => 'test_helpers.test_clock'],
        'payment_method' => ['customer' => 'customer'],
        'setup_intent' => ['application' => 'application', 'customer' => 'customer', 'latest_attempt' => 'setup_attempt', 'mandate' => 'mandate', 'on_behalf_of' => 'account', 'payment_method' => 'payment_method', 'single_use_mandate' => 'mandate'],
        'product' => ['default_price' => 'price', 'tax_code' => 'tax_code'],
        'price' => ['product' => 'product'],
        'subscription' => ['application' => 'application', 'customer' => 'customer', 'default_payment_method' => 'payment_method', 'default_source' => 'bank_account', 'latest_invoice' => 'invoice', 'on_behalf_of' => 'account', 'pending_setup_intent' => 'setup_intent', 'schedule' => 'subscription_schedule', 'test_clock' => 'test_helpers.test_clock'],
        'subscription_item' => [],
        'invoice' => ['application' => 'application', 'charge' => 'charge', 'customer' => 'customer', 'default_payment_method' => 'payment_method', 'default_source' => 'bank_account', 'latest_revision' => 'invoice', 'on_behalf_of' => 'account', 'payment_intent' => 'payment_intent', 'quote' => 'quote', 'subscription' => 'subscription', 'test_clock' => 'test_helpers.test_clock'],
        'line_item' => ['invoice_item' => 'invoiceitem', 'subscription' => 'subscription', 'subscription_item' => 'subscription_item'],
        'invoice_payment' => ['invoice' => 'invoice'],
        'customer.invoice_settings' => ['default_payment_method' => 'payment_method'],
        'invoice.parent' => [],
        'invoice.parent.subscription_details' => ['subscription' => 'subscription'],
        'invoice_payment.payment' => ['charge' => 'charge', 'payment_intent' => 'payment_intent', 'payment_record' => 'payment_record'],
    ];

    /** Objects that are always whole. */
    private const WHOLE = [
        'invoice.parent.subscription_details' => 'invoice.parent.subscription_details',
        'line_item.price' => 'price',
        'subscription_item.price' => 'price',
    ];

    /** Lists inside an object, and what they contain. The name of a field in one goes through data, as in items.data.price. */
    private const LISTS = [
        'customer.subscriptions' => 'subscription',
        'invoice.lines' => 'line_item',
        'invoice.payments' => 'invoice_payment',
        'subscription.items' => 'subscription_item',
    ];

    /** Newer API versions no longer have these, and leave them out without an error. Checked in Stripe test mode on 2026-12-28. */
    private const REMOVED = [
        'invoice' => ['charge', 'payment_intent', 'subscription'],
        'line_item' => ['price'],
    ];

    /** The other fields that Stripe lets a request name. Either nothing changes, or the field is only there when asked for. */
    public const OTHERS = [
        'payment_intent' => ['amount_details', 'automatic_payment_methods', 'hooks', 'last_payment_error', 'managed_payments', 'next_action', 'payment_details', 'payment_method_configuration_details', 'payment_method_options', 'presentment_details', 'processing', 'shipping', 'transfer_data'],
        'charge' => ['billing_details', 'fraud_details', 'outcome', 'payment_method_details', 'presentment_details', 'radar_options', 'refunds', 'shipping', 'transfer_data'],
        'refund' => ['destination_details', 'next_action', 'presentment_details'],
        'customer' => ['address', 'cash_balance', 'discount', 'invoice_settings', 'shipping', 'sources', 'subscriptions', 'tax', 'tax_ids'],
        'payment_method' => ['acss_debit', 'affirm', 'afterpay_clearpay', 'alipay', 'alma', 'amazon_pay', 'au_becs_debit', 'bacs_debit', 'bancontact', 'billie', 'billing_details', 'bizum', 'blik', 'boleto', 'card', 'card_present', 'cashapp', 'crypto', 'custom', 'customer_balance', 'eps', 'fpx', 'giropay', 'grabpay', 'ideal', 'interac_present', 'kakao_pay', 'klarna', 'konbini', 'kr_card', 'link', 'mb_way', 'mobilepay', 'multibanco', 'naver_pay', 'nz_bank_account', 'oxxo', 'p24', 'pay_by_bank', 'payco', 'paynow', 'paypal', 'paypay', 'payto', 'pix', 'promptpay', 'radar_options', 'revolut_pay', 'samsung_pay', 'satispay', 'scalapay', 'sepa_debit', 'sequra', 'sofort', 'sunbit', 'swish', 'twint', 'upi', 'us_bank_account', 'wechat_pay', 'wero', 'zip'],
        'setup_intent' => ['automatic_payment_methods', 'last_setup_error', 'managed_payments', 'next_action', 'payment_method_configuration_details', 'payment_method_options'],
        'product' => ['features', 'marketing_features', 'package_dimensions', 'tax_details'],
        'price' => ['currency_options', 'custom_unit_amount', 'recurring', 'tiers', 'transform_quantity'],
        'subscription' => ['automatic_tax', 'billing_cycle_anchor_config', 'billing_mode', 'billing_schedules', 'billing_thresholds', 'cancellation_details', 'collection_details', 'default_tax_rates', 'discount', 'discounts', 'invoice_settings', 'items', 'managed_payments', 'pause_collection', 'payment_settings', 'pending_invoice_item_interval', 'pending_update', 'presentment_details', 'status_details', 'transfer_data', 'trial_settings'],
        'subscription_item' => ['billing_thresholds', 'current_trial', 'discounts', 'price', 'tax_rates'],
        'invoice' => ['account_tax_ids', 'automatic_tax', 'confirmation_secret', 'custom_fields', 'customer_address', 'customer_shipping', 'customer_tax_ids', 'default_tax_rates', 'discount', 'discounts', 'from_invoice', 'issuer', 'last_finalization_error', 'lines', 'parent', 'payment_settings', 'payments', 'rendering', 'shipping_cost', 'shipping_details', 'status_details', 'status_transitions', 'subscription_details', 'threshold_reason', 'total_discount_amounts', 'total_pretax_credit_amounts', 'total_tax_amounts', 'total_taxes', 'transfer_data'],
        'line_item' => ['discount_amounts', 'discounts', 'parent', 'period', 'pretax_credit_amounts', 'price', 'pricing', 'proration_details', 'tax_amounts', 'tax_rates', 'taxes'],
        'invoice_payment' => ['payment', 'status_transitions'],
    ];

    public function __construct(
        private Vault $vault,
        private PaymentIntents $payments,
        private SetupIntents $setups,
        private Catalogue $catalogue,
        private Billing $billing,
    ) {}

    /** Everything but the deletion of an object can expand what it returns. A subscription is cancelled, not deleted. */
    public static function isOffered(RecordedRequest $request): bool
    {
        return $request->method !== 'DELETE' || str_starts_with($request->path, '/v1/subscriptions/');
    }

    /**
     * The names to expand. All of them are checked before the request does anything, as Stripe takes no money
     * when one is wrong. Checked in Stripe test mode on 2026-12-28.
     *
     * @return list<string>
     */
    public function requested(RecordedRequest $request): array
    {
        if (! self::isOffered($request) || ! array_key_exists('expand', $request->params)) {
            return [];
        }
        $names = $request->params['expand'];
        if (! is_array($names)) {
            throw StripeError::refusedValue('expand takes a list of names.', 'expand');
        }
        $checked = [];
        foreach ($names as $name) {
            if (! is_string($name)) {
                throw UnsupportedRequest::detail($request->method, $request->path, 'a nested value in expand');
            }
            $this->ensureExpandable($name, $request);
            $checked[] = $name;
        }

        return $checked;
    }

    /** @param  list<string>  $names */
    public function apply(array $names, Response $response, RecordedRequest $request, ApiVersion $version): Response
    {
        $body = $response->body;
        foreach ($names as $name) {
            $refuse = fn (): UnsupportedRequest => UnsupportedRequest::detail($request->method, $request->path, "expanding {$name}");
            $steps = explode('.', $name);
            if (! $this->isList($request)) {
                $body = $this->expand($body, $steps, $this->kind($request), $request->account(), $version, $refuse);

                continue;
            }
            $objects = is_array($body['data'] ?? null) ? $body['data'] : [];
            $body['data'] = count($steps) === 1 ? $objects : array_map(
                fn (mixed $object): array => $this->expand(is_array($object) ? $object : [], array_slice($steps, 1), $this->kind($request), $request->account(), $version, $refuse),
                $objects,
            );
        }

        return $response->withBody($body);
    }

    private function ensureExpandable(string $name, RecordedRequest $request): void
    {
        $steps = explode('.', $name);
        if (count($steps) > self::DEEPEST) {
            throw StripeError::expandsTooDeep($name);
        }
        if ($this->isList($request) && array_shift($steps) !== 'data') {
            throw StripeError::notExpandable($name, isInList: true);
        }
        $kind = $this->kind($request);
        foreach ($steps as $step) {
            if (isset(self::LISTS[$kind])) {
                $kind = $step === 'data' ? self::LISTS[$kind] : throw StripeError::notExpandable($name);

                continue;
            }
            // Stripe test mode still knows the plan of a subscription, which its documentation no longer has.
            if (! isset(self::LINKS[$kind]) || $step === 'plan') {
                throw UnsupportedRequest::detail($request->method, $request->path, "expanding {$name}");
            }
            $isOther = in_array($step, self::OTHERS[$kind] ?? [], true);
            $kind = self::LINKS[$kind][$step] ?? self::WHOLE["{$kind}.{$step}"] ?? ($isOther ? "{$kind}.{$step}" : throw StripeError::notExpandable($name));
        }
    }

    /**
     * @param  array<array-key, mixed>  $object
     * @param  list<string>  $steps
     * @param  callable(): UnsupportedRequest  $refuse
     * @return array<array-key, mixed>
     */
    private function expand(array $object, array $steps, string $kind, ?string $account, ApiVersion $version, callable $refuse): array
    {
        $field = $steps[0];
        if ($version !== ApiVersion::August2023 && in_array($field, self::REMOVED[$kind] ?? [], true)) {
            return $object;
        }
        if (! array_key_exists($field, $object)) {
            $object[$field] = $this->hidden("{$kind}.{$field}", $object['id'] ?? null, $account, $version, $refuse);
        }
        $value = $object[$field];
        $linked = self::LINKS[$kind][$field] ?? null;
        if (is_string($value) && $linked !== null) {
            $value = $this->find($linked, $value, $account, $version) ?? throw $refuse();
        }
        $rest = array_slice($steps, 1);
        $contained = self::LISTS["{$kind}.{$field}"] ?? null;
        if ($contained !== null && is_array($value) && is_array($value['data'] ?? null)) {
            $inside = array_slice($rest, 1); // After "data".
            $value['data'] = $inside === [] ? $value['data'] : array_map(
                fn (mixed $entry): array => $this->expand(is_array($entry) ? $entry : [], $inside, $contained, $account, $version, $refuse),
                $value['data'],
            );
            $object[$field] = $value;

            return $object;
        }
        $object[$field] = is_array($value) && $rest !== [] && ! isset($value['deleted'])
            ? $this->expand($value, $rest, $linked ?? self::WHOLE["{$kind}.{$field}"] ?? "{$kind}.{$field}", $account, $version, $refuse)
            : $value;

        return $object;
    }

    /**
     * What an object shows only when a request asks for it.
     *
     * @param  callable(): UnsupportedRequest  $refuse
     * @return array<string, mixed>|null
     */
    private function hidden(string $name, mixed $id, ?string $account, ApiVersion $version, callable $refuse): ?array
    {
        $id = is_string($id) ? $id : '';
        $invoice = $this->billing->invoice($id, $account);

        return match (true) {
            $name === 'customer.subscriptions' => [
                'object' => 'list',
                'data' => array_values(array_map(fn (Subscription $subscription): array => $subscription->toArray($version), array_reverse($this->billing->running($id)))),
                'has_more' => false,
                'url' => "/v1/customers/{$id}/subscriptions",
            ],
            $name === 'invoice.payments' && $invoice !== null => $invoice->payments(),
            $name === 'invoice.confirmation_secret' && $invoice !== null => $invoice->confirmationSecret(),
            default => throw $refuse(), // Stripe would add it.
        };
    }

    /** @return array<string, mixed>|null Null when the fake cannot describe it. */
    private function find(string $kind, string $id, ?string $account, ApiVersion $version): ?array
    {
        $object = match ($kind) {
            'charge' => $this->payments->withCharge($id, $account)?->latestCharge,
            'invoice' => $this->billing->invoice($id, $account),
            'setup_intent' => $this->setups->named($id, $account),
            'subscription' => $this->billing->subscription($id, $account),
            'customer' => $this->vault->customer($id, $account),
            'payment_intent' => $this->payments->named($id, $account),
            'payment_method' => $this->vault->card($id),
            'price' => $this->catalogue->price($id, $account),
            'product' => $this->catalogue->product($id, $account),
            default => null,
        };

        return $object instanceof Charge && ! $object->isKnown() ? null : $object?->toArray($version);
    }

    /** What an endpoint returns, or what the list it returns contains. */
    private function kind(RecordedRequest $request): string
    {
        $parts = explode('/', trim($request->path, '/'));

        return rtrim(($parts[1] ?? '') === 'customers' && isset($parts[3]) ? $parts[3] : $parts[1] ?? '', 's');
    }

    private function isList(RecordedRequest $request): bool
    {
        return $request->method === 'GET' && count(explode('/', trim($request->path, '/'))) % 2 === 0;
    }
}
