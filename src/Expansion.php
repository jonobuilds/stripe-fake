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
        'invoiceitem' => ['customer' => 'customer', 'invoice' => 'invoice', 'subscription' => 'subscription', 'test_clock' => 'test_helpers.test_clock'],
        'customer_balance_transaction' => ['checkout_session' => 'checkout.session', 'credit_note' => 'credit_note', 'customer' => 'customer', 'invoice' => 'invoice'],
        'customer.invoice_settings' => ['default_payment_method' => 'payment_method'],
        'invoice.parent' => [],
        'invoice.parent.subscription_details' => ['subscription' => 'subscription'],
        'invoice_payment.payment' => ['charge' => 'charge', 'payment_intent' => 'payment_intent', 'payment_record' => 'payment_record'],
    ];

    /** Fields that hold a list of IDs. */
    private const MANY = ['discounts' => 'discount'];

    /** Fields that hold something of a connected account, and the field with that account. */
    private const OF_ANOTHER_ACCOUNT = ['application_fee.charge' => 'account', 'transfer.destination_payment' => 'destination'];

    /** Objects that are always whole. */
    private const WHOLE = [
        'invoice.parent.subscription_details' => 'invoice.parent.subscription_details',
        'invoiceitem.price' => 'price',
        'line_item.price' => 'price',
        'subscription_item.price' => 'price',
    ];

    /** Lists inside an object, and what they contain. The name of a field in one goes through data, as in items.data.price. */
    private const LISTS = [
        'charge.refunds' => 'refund',
        'customer.subscriptions' => 'subscription',
        'invoice.lines' => 'line_item',
        'invoice.payments' => 'invoice_payment',
        'subscription.items' => 'subscription_item',
        'checkout.session.line_items' => 'item',
        'payment_link.line_items' => 'item',
        'quote.line_items' => 'item',
    ];

    /** Newer API versions no longer have these, and leave them out without an error. Checked in Stripe test mode on 2026-12-28. */
    private const REMOVED = [
        'invoice' => ['charge', 'payment_intent', 'subscription'],
        'invoiceitem' => ['price', 'subscription'],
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
        'invoiceitem' => ['discounts', 'invoicing_rules', 'parent', 'period', 'price', 'pricing', 'proration_details', 'tax_rates'],
        'customer_balance_transaction' => [],
    ];

    public function __construct(
        private PaymentIntents $payments,
        private Billing $billing,
        private Library $library,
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
    public function requested(RecordedRequest $request, ApiVersion $version): array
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
            $this->ensureExpandable($name, $request, $version);
            $checked[] = $name;
        }

        return $checked;
    }

    /**
     * What each field of an object can become. Null for an object that the fake does not have.
     *
     * @return array<string, string|null>|null
     */
    private function links(string $kind, ApiVersion $version): ?array
    {
        return self::LINKS[$kind] ?? Specification::links($kind, $version);
    }

    /** @param  list<string>  $names */
    public function apply(array $names, Response $response, RecordedRequest $request, ApiVersion $version): Response
    {
        $body = $response->body;
        foreach ($names as $name) {
            $refuse = fn (): UnsupportedRequest => UnsupportedRequest::detail($request->method, $request->path, "expanding {$name}");
            $steps = explode('.', $name);
            if (! $this->isList($request, $version)) {
                $body = $this->expand($body, $steps, $this->kind($request, $version), $request->account(), $version, $refuse);

                continue;
            }
            $objects = is_array($body['data'] ?? null) ? $body['data'] : [];
            $body['data'] = count($steps) === 1 ? $objects : array_map(
                fn (mixed $object): array => $this->expand(is_array($object) ? $object : [], array_slice($steps, 1), $this->kind($request, $version), $request->account(), $version, $refuse),
                $objects,
            );
        }

        return $response->withBody($body);
    }

    private function ensureExpandable(string $name, RecordedRequest $request, ApiVersion $version): void
    {
        $steps = explode('.', $name);
        if (count($steps) > self::DEEPEST) {
            throw StripeError::expandsTooDeep($name);
        }
        if ($this->isList($request, $version) && array_shift($steps) !== 'data') {
            throw StripeError::notExpandable($name, isInList: true);
        }
        $kind = $this->kind($request, $version);
        foreach ($steps as $step) {
            if (isset(self::LISTS[$kind])) {
                $kind = $step === 'data' ? self::LISTS[$kind] : throw StripeError::notExpandable($name);

                continue;
            }
            // Stripe test mode still knows the plan of a subscription, which its documentation no longer has.
            $links = $this->links($kind, $version);
            if ($links === null || $step === 'plan') {
                throw UnsupportedRequest::detail($request->method, $request->path, "expanding {$name}");
            }
            $isOther = in_array($step, self::OTHERS[$kind] ?? [], true) || (! isset(self::LINKS[$kind]) && array_key_exists($step, $links));
            $kind = self::MANY[$step] ?? $links[$step] ?? self::WHOLE["{$kind}.{$step}"] ?? ($isOther ? "{$kind}.{$step}" : throw StripeError::notExpandable($name));
        }
    }

    /**
     * @param  array<array-key, mixed>  $object
     * @param  list<string>  $steps
     * @param  callable(): UnsupportedRequest  $refuse
     * @param  array{string, string}|null  $owner  The kind and the ID of what this is part of, when it has no ID of its own.
     * @return array<array-key, mixed>
     */
    private function expand(array $object, array $steps, string $kind, ?string $account, ApiVersion $version, callable $refuse, ?array $owner = null): array
    {
        $field = $steps[0];
        $owner = is_string($object['id'] ?? null) ? [$kind, $object['id']] : $owner;
        if ($version !== ApiVersion::August2023 && in_array($field, self::REMOVED[$kind] ?? [], true)) {
            return $object;
        }
        if (! array_key_exists($field, $object) && $this->isAbsent($kind, $field, $object['id'] ?? null, $account, $version)) {
            return $object;
        }
        if (! array_key_exists($field, $object)) {
            $object[$field] = $this->inner("{$kind}.{$field}", $owner, $account, $version) ?? $this->hidden("{$kind}.{$field}", $object['id'] ?? null, $account, $version, $refuse);
        }
        $value = $object[$field];
        $linked = self::MANY[$field] ?? $this->links($kind, $version)[$field] ?? null;
        if (is_string($value) && $linked !== null) {
            $owning = $object[self::OF_ANOTHER_ACCOUNT["{$kind}.{$field}"] ?? ''] ?? null;
            $value = $this->find($linked, $value, is_string($owning) ? $owning : $account, $version) ?? throw $refuse();
        }
        $rest = array_slice($steps, 1);
        if (is_array($value) && $value !== [] && array_is_list($value) && $linked !== null) {
            $object[$field] = array_map(function (mixed $id) use ($linked, $account, $version, $refuse, $rest): mixed {
                $found = is_string($id) ? $this->find($linked, $id, $account, $version) ?? throw $refuse() : $id;

                return is_array($found) && $rest !== [] ? $this->expand($found, $rest, $linked, $account, $version, $refuse) : $found;
            }, $value);

            return $object;
        }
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
            ? $this->expand($value, $rest, $linked ?? self::WHOLE["{$kind}.{$field}"] ?? "{$kind}.{$field}", $account, $version, $refuse, $owner)
            : $value;

        return $object;
    }

    /**
     * A hidden field inside another one, such as total_details.breakdown.
     *
     * @param  array{string, string}|null  $owner
     * @return array<array-key, mixed>|null
     */
    private function inner(string $name, ?array $owner, ?string $account, ApiVersion $version): ?array
    {
        [$kind, $id] = $owner ?? ['', ''];
        $path = substr($name, strlen($kind) + 1);
        $value = str_contains($path, '.') ? $this->library->record($kind, $id, $account)?->values[$path] ?? null : null;

        return is_array($value) ? Specification::plain($value, $version) : null;
    }

    /** Whether a record does not have a field that a request names, which is no mistake. */
    private function isAbsent(string $kind, string $field, mixed $id, ?string $account, ApiVersion $version): bool
    {
        $record = is_string($id) ? $this->library->record($kind, $id, $account) : null;

        return $record !== null && Specification::has($kind, $field, $version) && ! isset($record->values[$field]);
    }

    /**
     * What an object shows only when a request asks for it.
     *
     * @param  callable(): UnsupportedRequest  $refuse
     * @return array<array-key, mixed>|string|null
     */
    private function hidden(string $name, mixed $id, ?string $account, ApiVersion $version, callable $refuse): array|string|null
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
            $name === 'customer.tax_ids' => [
                'object' => 'list',
                'data' => array_map(fn (Record $taxId): array => $taxId->toArray($version), array_reverse(array_values(array_filter($this->library->records('tax_id', $account), fn (Record $taxId): bool => $taxId->text('customer') === $id)))),
                'has_more' => false,
                'url' => "/v1/customers/{$id}/tax_ids",
            ],
            $name === 'charge.refunds' => $this->refunds($id, $account, $version),
            $name === 'invoice.payments' && $invoice !== null => $invoice->payments(),
            $name === 'invoice.confirmation_secret' && $invoice !== null => $invoice->confirmationSecret(),
            default => $this->recorded($name, $id, $account, $version) ?? throw $refuse(), // Stripe would add it.
        };
    }

    /** @return array<array-key, mixed>|string|null */
    private function recorded(string $name, string $id, ?string $account, ApiVersion $version): array|string|null
    {
        $dot = (int) strrpos($name, '.');
        $record = $this->library->record(substr($name, 0, $dot), $id, $account);
        $value = $record === null ? null : Specification::hidden($record->kind, substr($name, $dot + 1), $record->values, $version);

        return is_array($value) || is_string($value) ? $value : null;
    }

    /** @return array<string, mixed> */
    private function refunds(string $charge, ?string $account, ApiVersion $version): array
    {
        $refunds = ($this->payments->withCharge($charge, $account)->charges[$charge] ?? null)?->refunds() ?? [];

        return [
            'object' => 'list',
            'data' => array_map(fn (Refund $refund): array => $refund->toArray($version), array_reverse($refunds)),
            'has_more' => false,
            'url' => "/v1/charges/{$charge}/refunds",
        ];
    }

    /** @return array<string, mixed>|null Null when the fake cannot describe it. */
    private function find(string $kind, string $id, ?string $account, ApiVersion $version): ?array
    {
        // Some fields can hold one of several objects.
        foreach (str_contains($kind, '|') ? explode('|', $kind) : [] as $one) {
            $found = $this->find($one, $id, $account, $version);
            if ($found !== null) {
                return $found;
            }
        }
        $object = $this->library->find($kind, $id, $account);

        return $object instanceof Charge && ! $object->isKnown() ? null : ($object === null ? null : Library::show($object, $version));
    }

    /** What an endpoint returns, or what the list it returns contains. */
    private function kind(RecordedRequest $request, ApiVersion $version): string
    {
        $answer = Specification::answer($request, $version);
        if ($answer !== null) {
            return str_ends_with($answer, '[]') ? substr($answer, 0, -2) : $answer;
        }
        $parts = explode('/', trim($request->path, '/'));
        $inner = ['balance_transactions' => 'customer_balance_transaction', 'lines' => 'line_item', 'payment_methods' => 'payment_method'][$parts[3] ?? ''] ?? null;

        return $inner ?? rtrim($parts[1] ?? '', 's');
    }

    private function isList(RecordedRequest $request, ApiVersion $version): bool
    {
        $answer = Specification::answer($request, $version);
        if ($answer !== null) {
            return str_ends_with($answer, '[]');
        }

        return $request->method === 'GET' && $request->path !== '/v1/invoices/upcoming' && count(explode('/', trim($request->path, '/'))) % 2 === 0;
    }
}
