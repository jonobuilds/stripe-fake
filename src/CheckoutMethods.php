<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use stdClass;

/**
 * What a Checkout Session can be paid with, and what it wants from each type of payment method.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/checkout/sessions/create#create_checkout_session-payment_method_options
 */
final readonly class CheckoutMethods
{
    /** What only the page of Checkout knows. */
    private const OF_PAGE = ['restrictions'];

    /** What only makes sense for a payment that is captured later. */
    private const OF_HOLDS = ['request_extended_authorization' => 1, 'request_incremental_authorization' => 1, 'request_multicapture' => 1, 'request_overcapture' => 1];

    /** The brands of cards that restrictions[brands_blocked] calls something else. */
    private const BRANDS = ['amex' => 'american_express', 'diners' => 'discover_global_network', 'discover' => 'discover_global_network', 'jcb' => 'discover_global_network', 'unionpay' => 'discover_global_network'];

    /** @param  array<string, array<string, mixed>>  $options  By type, as the session shows them. */
    private function __construct(public PaymentTypes $types, private array $options) {}

    /**
     * @param  array<string, mixed>  $given  The parameters of the session, once the types in them were checked.
     * @param  string|null  $currency  Null for a setup.
     */
    public static function read(array $given, RecordedRequest $request, ApiVersion $version, MethodConfigurations $offers, string $mode, ?string $currency): self
    {
        $params = Parameters::ofPage($request);
        $options = [];
        foreach ($params->typed('payment_method_options', Specification::options('POST /v1/checkout/sessions', $version)) ?? [] as $type => $one) {
            $options[$type] = is_array($one) ? Library::named($one) : [];
            if (isset($options[$type]['setup_future_usage']) && $mode !== 'payment') {
                throw StripeError::refusedValue("payment_method_options[{$type}][setup_future_usage] belongs to mode=payment, not to mode={$mode}.");
            }
        }
        $data = is_array($given['payment_intent_data'] ?? null) ? $given['payment_intent_data'] : [];
        $card = $options[PaymentTypes::CARD] ?? [];
        if (array_intersect_key($card, self::OF_HOLDS) !== [] && ($data['capture_method'] ?? null) !== 'manual' && ($card['capture_method'] ?? null) !== 'manual') {
            throw StripeError::refusedValue('What a card can do between the hold and the capture needs payment_intent_data[capture_method]=manual.');
        }
        $brands = is_array($card['restrictions'] ?? null) ? $card['restrictions']['brands_blocked'] ?? null : null;
        if (is_array($brands) && count(array_unique($brands, SORT_REGULAR)) < count($brands)) {
            throw StripeError::refusedValue('restrictions[brands_blocked] names a brand twice.');
        }
        $wanted = array_map(fn (array $one): array => array_diff_key($one, array_flip(self::OF_PAGE)), $options);
        $namedBy = PaymentTypes::parameter($params);
        $named = $namedBy !== null && is_array($given[$namedBy] ?? null) ? array_values(array_filter($given[$namedBy], is_string(...))) : null;
        $types = new PaymentTypes(
            $named === null ? [PaymentTypes::CARD] : array_values(array_filter($named, fn (string $type): bool => ! PaymentTypes::isSwitchedOff($type))), $named === null ? null : $namedBy, $wanted, $namedBy === 'allowed_payment_method_types' ? $named : null,
        );

        return new self($offers->choose($types, $params, 'session', $request->account(), $currency, $currency === null ? 'off_session' : null), $options);
    }

    /** Those that take what the customer has to pay. */
    public function forAmount(int $amount, string $currency): self
    {
        return new self($this->types->forAmount($amount, $currency, isPage: true), $this->options);
    }

    /** @return array<string, array<string, mixed>|stdClass>|stdClass What the session says about each type: what was given, and what Stripe always says. */
    public function shown(): array|stdClass
    {
        $shown = $this->options;
        foreach (['p24' => ['tos_shown_and_accepted'], 'klarna' => ['subscriptions']] as $type => $hidden) {
            if (isset($shown[$type])) {
                $shown[$type] = array_diff_key($shown[$type], array_flip($hidden));
            }
        }
        if (isset($shown[PaymentTypes::CARD]) || in_array(PaymentTypes::CARD, $this->types->types, true)) {
            $shown = [PaymentTypes::CARD => ($shown[PaymentTypes::CARD] ?? []) + ['request_three_d_secure' => 'automatic']] + $shown;
        }
        if (isset($shown['paypal'])) {
            $shown['paypal'] += ['preferred_locale' => null, 'reference' => null];
        }
        if (isset($shown['acss_debit'])) {
            $debit = $shown['acss_debit'] + ['verification_method' => 'automatic'];
            if (is_array($debit['mandate_options'] ?? null)) {
                $debit['mandate_options'] += ['interval_description' => null];
                ksort($debit['mandate_options']);
            }
            $shown['acss_debit'] = $debit;
        }
        if (is_array($shown['customer_balance']['bank_transfer'] ?? null)) {
            $shown['customer_balance']['bank_transfer'] = ['type' => $shown['customer_balance']['bank_transfer']['type'] ?? null];
        }
        if (isset($shown[PaymentTypes::BANK_ACCOUNT])) {
            $bank = $shown[PaymentTypes::BANK_ACCOUNT] + ['verification_method' => 'automatic'];
            if (is_array($bank['financial_connections'] ?? null)) {
                $bank['financial_connections'] += ['prefetch' => []];
            }
            $shown[PaymentTypes::BANK_ACCOUNT] = $bank;
        }
        if (isset($shown['wechat_pay']) || in_array('wechat_pay', $this->types->types, true)) {
            $shown['wechat_pay'] = ($shown['wechat_pay'] ?? []) + ['app_id' => null, 'client' => 'web'];
        }

        ksort($shown);

        return $shown === [] ? new stdClass : array_map(function (array $one): array|stdClass {
            ksort($one);

            return $one === [] ? new stdClass : $one;
        }, $shown);
    }

    /** Whether the page offers a type. Without named types, your settings in the Dashboard decide, and the fake takes it that they allow what the test uses. */
    public function offer(string $type): bool
    {
        return $this->types->namedBy === null ? ! in_array($type, $this->types->excluded ?? [], true) : in_array($type, $this->types->types, true);
    }

    /**
     * Why the page does not take a card, or null when it does.
     *
     * @link https://docs.stripe.com/payments/checkout/customization/policies#restrict-card-brands
     */
    public function refusal(string $testCard): ?string
    {
        $blocked = $this->options[PaymentTypes::CARD]['restrictions'] ?? null;
        $blocked = is_array($blocked) ? $blocked : [];
        [$brand, , $funding] = TestCards::details($testCard);
        $names = fn (string $list): array => is_array($blocked[$list] ?? null) ? $blocked[$list] : [];

        return match (true) {
            in_array(self::BRANDS[$brand] ?? $brand, $names('brands_blocked'), true) => "its restrictions block the brand {$brand}",
            in_array($funding, $names('funding_types_blocked'), true) => "its restrictions block {$funding} cards",
            default => null,
        };
    }
}
