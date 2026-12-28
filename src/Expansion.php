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
        'customer.invoice_settings' => ['default_payment_method' => 'payment_method'],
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
    ];

    public function __construct(private Vault $vault, private PaymentIntents $payments, private Catalogue $catalogue) {}

    /**
     * The names to expand. All of them are checked before the request does anything, as Stripe takes no money
     * when one is wrong. Checked in Stripe test mode on 2026-12-28.
     *
     * @return list<string>
     */
    public function requested(RecordedRequest $request): array
    {
        if ($request->method === 'DELETE' || ! array_key_exists('expand', $request->params)) {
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
            if (! isset(self::LINKS[$kind])) {
                throw UnsupportedRequest::detail($request->method, $request->path, "expanding {$name}");
            }
            $isOther = in_array($step, self::OTHERS[$kind] ?? [], true);
            $kind = self::LINKS[$kind][$step] ?? ($isOther ? "{$kind}.{$step}" : throw StripeError::notExpandable($name));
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
        if (! array_key_exists($field, $object)) {
            throw $refuse(); // Stripe would add it.
        }
        $value = $object[$field];
        $linked = self::LINKS[$kind][$field] ?? null;
        if (is_string($value) && $linked !== null) {
            $value = $this->find($linked, $value, $account, $version) ?? throw $refuse();
        }
        $rest = array_slice($steps, 1);
        $object[$field] = is_array($value) && $rest !== [] && ! isset($value['deleted'])
            ? $this->expand($value, $rest, $linked ?? "{$kind}.{$field}", $account, $version, $refuse)
            : $value;

        return $object;
    }

    /** @return array<string, mixed>|null Null when the fake cannot describe it. */
    private function find(string $kind, string $id, ?string $account, ApiVersion $version): ?array
    {
        $object = match ($kind) {
            'charge' => $this->payments->withCharge($id, $account)?->latestCharge,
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
