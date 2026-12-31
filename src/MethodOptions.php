<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use DateTimeImmutable;
use DateTimeZone;
use stdClass;

/**
 * What a request says about each type of payment method in payment_method_options. Its names and values come from Stripe's specification of the
 * API version. The rules here are the ones that the specification does not have.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/payment_intents/create#create_payment_intent-payment_method_options
 */
final class MethodOptions
{
    /** What Stripe takes without showing it again. */
    private const HIDDEN = [
        'blik' => ['code'], 'card' => ['cvc_token', 'three_d_secure'], 'klarna' => ['currency', 'on_demand', 'subscriptions'], 'link' => ['persistent_token'], 'p24' => ['tos_shown_and_accepted'],
        'upi' => ['mandate_options'], 'us_bank_account' => ['networks'],
    ];

    /** What only counts for one attempt. */
    private const USED_UP = ['card' => ['cvc_token', 'three_d_secure'], 'paypal' => ['risk_correlation_id']];

    /** What only makes sense while a payment is confirmed. */
    private const WHEN_CONFIRMING = ['cvc_token', 'network', 'stored_credential_usage', 'three_d_secure'];

    /** Between how many days from now a debit can be asked for. */
    private const TARGET = [3, 15];

    /** What the reference of a mandate may not start with. */
    private const RESERVED = ['bacs_debit' => ['DDIC', 'STRIPE'], 'sepa_debit' => ['STRIPE']];

    private const COMPANY = ['registered_address', 'registered_name', 'registration_number', 'vat'];

    /**
     * The options after a request, by type. A request changes only what it names. An empty string takes one of them back, or all of a type.
     *
     * @param  'payment'|'setup'  $kind
     * @param  array<string, array<string, mixed>>  $before
     * @return array<string, array<string, mixed>>
     */
    public static function read(Parameters $params, string $kind, array $before): array
    {
        $mandate = self::mandateOfCard($params, $kind); // Its own rules come first.
        $given = $params->typed('payment_method_options', Specification::options($kind === 'setup' ? 'POST /v1/setup_intents' : 'POST /v1/payment_intents', $params->version())) ?? [];
        $isNew = $params->isCreating();
        $all = $before;
        foreach ($given as $type => $options) {
            $name = "payment_method_options[{$type}]";
            if (! is_array($options)) {
                $all[$type] = match (true) {
                    $type !== PaymentTypes::CARD => [],
                    $isNew => ['request_three_d_secure' => false], // Which Stripe then shows as null.
                    default => array_intersect_key($before[$type] ?? [], ['request_three_d_secure' => 1]),
                };

                continue;
            }
            $options = Library::named($options);
            self::ensure($type, $options, $name, $kind, $params->isConfirming());
            if ($type === PaymentTypes::CARD && $mandate !== null) {
                $options['mandate_options'] = $mandate;
            }
            if ($type === PaymentTypes::CARD && is_array($options['installments'] ?? null) && is_array($before[$type]['installments'] ?? null)) {
                $options['installments'] = array_replace($before[$type]['installments'], $options['installments']);
            }
            $all[$type] = array_filter(array_replace($before[$type] ?? [], self::filled($type, $options)), fn (mixed $value): bool => $value !== null);
        }

        return $all;
    }

    /**
     * What a Checkout Session says about them, for its payment or its setup.
     *
     * @param  array<string, array<string, mixed>>  $wanted
     * @return array<string, array<string, mixed>>
     */
    public static function ofSession(array $wanted): array
    {
        $all = [];
        foreach ($wanted as $type => $options) {
            $all[$type] = self::filled($type, $options);
        }

        return $all;
    }

    /**
     * What Stripe shows of them.
     *
     * @param  array<string, mixed>  $wanted
     * @return array<string, mixed>
     */
    public static function shown(string $type, array $wanted, bool $isSetup): array
    {
        $hidden = self::HIDDEN[$type] ?? [];
        if ($isSetup) {
            $hidden = array_diff($hidden, ['currency', 'mandate_options']);
        }
        if ($type === PaymentTypes::CARD && ($wanted['request_three_d_secure'] ?? null) === false) {
            $wanted['request_three_d_secure'] = null;
        }

        return array_diff_key($wanted, array_flip($hidden));
    }

    /**
     * What stays for the next attempt.
     *
     * @param  array<string, array<string, mixed>>  $wanted
     * @return array<string, array<string, mixed>>
     */
    public static function afterAttempt(array $wanted): array
    {
        foreach (self::USED_UP as $type => $names) {
            if (isset($wanted[$type])) {
                $wanted[$type] = array_diff_key($wanted[$type], array_flip($names));
            }
        }

        return $wanted;
    }

    /** @return array<string, mixed>|null */
    private static function mandateOfCard(Parameters $params, string $kind): ?array
    {
        $options = $params->has('payment_method_options') ? $params->nested('payment_method_options', null) : null;
        $mandate = $options !== null && $options->has(PaymentTypes::CARD) && ! $options->isEmpty(PaymentTypes::CARD) ? IndianMandate::read($options->nested(PaymentTypes::CARD, null)) : null;

        return $kind === 'payment' && isset($mandate['currency']) ? throw StripeError::unknownParameter('currency') : $mandate; // Only a setup names it.
    }

    /** @param  array<string, mixed>  $options */
    private static function ensure(string $type, array $options, string $name, string $kind, bool $isConfirming): void
    {
        if ($type === PaymentTypes::CARD) {
            self::ensureCard($options, $name, $isConfirming);
        }
        if ($type === 'blik' && isset($options['code']) && ! $isConfirming) {
            throw StripeError::onlyWhenConfirming("{$name}[code]");
        }
        if ($type === 'alipay' && ($options['setup_future_usage'] ?? null) === 'off_session') {
            throw StripeError::refusedValue('Stripe takes later payments by alipay only from accounts that it allowed to.');
        }
        if (is_string($options['target_date'] ?? null)) {
            self::ensureTarget($options['target_date'], "{$name}[target_date]");
        }
        $mandate = $options['mandate_options'] ?? null;
        if (is_array($mandate) && is_string($mandate['reference_prefix'] ?? null)) {
            self::ensurePrefix($type, $mandate['reference_prefix'], "{$name}[mandate_options][reference_prefix]");
        }
        if ($type === PaymentTypes::BANK_ACCOUNT && is_array($options['financial_connections'] ?? null)) {
            $connections = $options['financial_connections'];
            $permissions = is_array($connections['permissions'] ?? null) ? array_filter($connections['permissions'], is_string(...)) : [];
            if ($permissions !== [] && ! in_array('payment_method', $permissions, true)) {
                throw StripeError::refusedValue('The permissions for a payment need payment_method.', "{$name}[financial_connections][permissions]");
            }
            if (is_array($connections['prefetch'] ?? null) && array_diff(array_filter($connections['prefetch'], is_string(...)), $permissions) !== []) {
                throw StripeError::refusedValue('Stripe can only fetch ahead what the permissions name.', "{$name}[financial_connections][prefetch]");
            }
        }
    }

    /** @param  array<string, mixed>  $options */
    private static function ensureCard(array $options, string $name, bool $isConfirming): void
    {
        foreach ($isConfirming ? [] : self::WHEN_CONFIRMING as $option) {
            if (isset($options[$option])) {
                throw StripeError::onlyWhenConfirming("{$name}[{$option}]");
            }
        }
        if (! $isConfirming && is_array($options['installments'] ?? null) && isset($options['installments']['plan'])) {
            throw StripeError::onlyWhenConfirming("{$name}[installments][plan]");
        }
    }

    private static function ensureTarget(string $date, string $name): void
    {
        $utc = new DateTimeZone('UTC');
        $target = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $utc);
        if ($target === false || $target->format('Y-m-d') !== $date) {
            throw StripeError::refusedValue("{$name} is a date such as 2030-01-31.", $name);
        }
        $days = (int) (new DateTimeImmutable('@'.Clock::now()))->setTimezone($utc)->setTime(0, 0)->diff($target)->format('%r%a');
        if ($days < self::TARGET[0] || $days > self::TARGET[1]) {
            throw StripeError::refusedValue("{$name} has to be between ".self::TARGET[0].' and '.self::TARGET[1].' days from now.', $name);
        }
    }

    private static function ensurePrefix(string $type, string $prefix, string $name): void
    {
        if (strlen($prefix) > 12) {
            throw StripeError::refusedValue("{$name} has at most 12 characters.", $name);
        }
        $isReserved = array_filter(self::RESERVED[$type] ?? [], fn (string $start): bool => str_starts_with($prefix, $start)) !== [];
        if ($isReserved || preg_match('#^[A-Z0-9 /_&.-]+$#', $prefix) !== 1) {
            throw StripeError::rule("{$name} takes capitals, digits, spaces and / _ - & . only, and does not start with ".implode(' or ', self::RESERVED[$type] ?? ['STRIPE']).'.', $name, 'invalid_mandate_reference_prefix_format');
        }
    }

    /**
     * With what Stripe adds inside them.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private static function filled(string $type, array $options): array
    {
        $mandate = $options['mandate_options'] ?? null;
        if (is_array($mandate)) {
            $options['mandate_options'] = match ($type) {
                PaymentTypes::CARD => $mandate + ['description' => null, 'end_date' => null],
                'blik' => $mandate + ['expires_at' => null, 'type' => null],
                default => array_filter($mandate, fn (mixed $value): bool => $value !== null),
            };
            if ($options['mandate_options'] === []) {
                $options['mandate_options'] = new stdClass;
            }
        }
        if ($type === 'billie' && is_array($options['company_details'] ?? null)) {
            $company = $options['company_details'] + array_fill_keys(self::COMPANY, null);
            $company['registered_address'] = is_array($company['registered_address']) ? $company['registered_address'] + array_fill_keys(['city', 'country', 'line1', 'line2', 'postal_code', 'state'], null) : null;
            $options['company_details'] = $company;
        }
        if ($type === PaymentTypes::BANK_ACCOUNT && is_array($options['financial_connections'] ?? null)) {
            $options['financial_connections'] += ['prefetch' => []];
        }

        return $options;
    }
}
