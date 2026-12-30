<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * How an invoice or a subscription wants to be paid with each type: payment_settings[payment_method_options]. A bank transfer is in PaymentTypes.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/subscriptions/create#create_subscription-payment_settings-payment_method_options
 */
final class BillingOptions
{
    /** What each option takes: one of a list, a text of a length, or a number of at least so much. */
    private const TAKES = [
        'acss_debit' => ['mandate_options' => ['transaction_type' => ['business', 'personal']], 'verification_method' => ['automatic', 'instant', 'microdeposits']],
        'bancontact' => ['preferred_language' => ['de', 'en', 'fr', 'nl']],
        'card' => ['mandate_options' => ['amount' => 1, 'amount_type' => ['fixed', 'maximum'], 'description' => '200']],
        'payto' => ['mandate_options' => ['amount' => 1, 'purpose' => ['dependant_support', 'government', 'loan', 'mortgage', 'other', 'pension', 'personal', 'retail', 'salary', 'tax', 'utility']]],
        'pix' => ['amount_includes_iof' => ['always', 'never'], 'expires_after_seconds' => 10],
        'upi' => ['mandate_options' => ['amount' => 1, 'amount_type' => ['fixed', 'maximum'], 'description' => '20', 'end_date' => 1]],
        'us_bank_account' => ['verification_method' => ['automatic', 'instant', 'microdeposits']],
    ];

    /** Stripe takes these without any option of their own. */
    private const PLAIN = ['billie', 'blik', 'konbini', 'sepa_debit'];

    /** Those that a customer pays only by themselves. */
    private const ONLY_SENT = ['bancontact', 'konbini', 'pix'];

    /** @return list<string> */
    public static function types(): array
    {
        return [...array_keys(self::TAKES), ...self::PLAIN];
    }

    /**
     * What a request makes of them. The types that it does not name stay as they are.
     *
     * @param  array<string, array<string, mixed>>  $before
     * @return array<string, array<string, mixed>> By type.
     */
    public static function read(Parameters $settings, array $before, ?string $currency, bool $isSent, bool $isSubscription): array
    {
        if (! $settings->has('payment_method_options')) {
            return $before;
        }
        $options = $settings->nested('payment_method_options', [...self::types(), PaymentTypes::CASH]);
        foreach (self::types() as $type) {
            if ($options->isEmpty($type)) {
                unset($before[$type]);
            } elseif ($options->has($type) && in_array($type, self::PLAIN, true)) {
                $options->nested($type, []);
            } elseif ($options->has($type)) {
                $before[$type] = self::ofType($options->nested($type, null), $type);
                if ($currency !== null && ! PaymentTypes::isTaken($type, $currency)) {
                    throw StripeError::refusedValue("Nobody can pay in {$currency} with {$type}.", $settings->name($isSubscription ? 'payment_method_types' : 'payment_method_options'));
                }
                if (! $isSent && in_array($type, self::ONLY_SENT, true)) {
                    throw StripeError::refusedValue("What is charged automatically cannot be paid by {$type}. Use collection_method=send_invoice.", $isSubscription ? 'collection_method' : $settings->name('payment_method_options'));
                }
            }
        }

        return $before;
    }

    /**
     * How Stripe shows them, together with those that it shows already.
     *
     * @param  array<string, array<string, mixed>>  $options
     * @param  array<string, mixed>|null  $shown
     * @return array<string, mixed>|null
     */
    public static function show(array $options, ?array $shown): ?array
    {
        if ($options === []) {
            return $shown;
        }
        $shown ??= array_fill_keys([...self::types(), PaymentTypes::CASH], null);
        foreach ($options as $type => $one) {
            $shown[$type] = $one + (is_array($shown[$type] ?? null) ? $shown[$type] : []);
        }

        return $shown;
    }

    /**
     * An invoice does not show the mandate that the subscription asks a card for.
     *
     * @param  array<string, array<string, mixed>>  $options
     * @return array<string, array<string, mixed>>
     */
    public static function ofInvoice(array $options): array
    {
        if (isset($options['card'])) {
            $options['card'] = array_diff_key($options['card'], ['mandate_options' => 1, 'network' => 1]);
        }

        return $options;
    }

    /** @return array<string, mixed> */
    private static function ofType(Parameters $given, string $type): array
    {
        $values = self::values($given, self::TAKES[$type]);
        if ($type === 'card') {
            $values = ['mandate_options' => (is_array($values['mandate_options'] ?? null) ? $values['mandate_options'] : []) + ['amount' => null, 'amount_type' => null, 'description' => null], 'network' => null, 'request_three_d_secure' => 'automatic'];
        }
        if ($type === 'payto' && is_array($values['mandate_options'] ?? null)) {
            $values['mandate_options'] += ['amount_type' => 'maximum'];
        }
        if ($type === 'us_bank_account' && $given->has('financial_connections')) {
            $values['financial_connections'] = self::connections($given->nested('financial_connections', ['filters', 'permissions', 'prefetch']));
        }

        return $values;
    }

    /**
     * @param  array<array-key, mixed>  $takes
     * @return array<string, mixed>
     */
    private static function values(Parameters $given, array $takes): array
    {
        $values = [];
        foreach ($takes as $name => $rule) {
            $name = (string) $name;
            if (! $given->has($name) || $given->isEmpty($name)) {
                continue;
            }
            $values[$name] = match (true) {
                is_int($rule) => self::number($given, $name, $rule),
                is_string($rule) => self::text($given, $name, (int) $rule),
                is_array($rule) && array_is_list($rule) => $given->choice($name, array_values(array_filter($rule, is_string(...)))),
                default => self::values($given->nested($name, array_map(strval(...), array_keys((array) $rule))), (array) $rule),
            };
        }

        return $values;
    }

    private static function number(Parameters $given, string $name, int $least): int
    {
        $value = $given->required($name);
        if (! ctype_digit(ltrim($value, '-'))) {
            throw StripeError::notAnInteger($given->name($name));
        }

        return (int) $value >= $least ? (int) $value : throw StripeError::outOfRange($given->name($name), $least, PHP_INT_MAX);
    }

    private static function text(Parameters $given, string $name, int $longest): string
    {
        $value = $given->required($name);

        return mb_strlen($value) <= $longest ? $value : throw StripeError::refusedValue("{$name} has at most {$longest} characters.", $given->name($name));
    }

    /** @return array<string, mixed> */
    private static function connections(Parameters $given): array
    {
        $permissions = $given->strings('permissions');
        sort($permissions);
        $filters = $given->nested('filters', ['account_subcategories']);

        return [
            ...($filters->has('account_subcategories') ? ['filters' => ['account_subcategories' => $filters->strings('account_subcategories')]] : []),
            'permissions' => $permissions,
            'prefetch' => $given->strings('prefetch'),
        ];
    }
}
