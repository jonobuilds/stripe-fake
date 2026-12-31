<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * How an invoice or a subscription wants to be paid with each type: payment_settings[payment_method_options]. A card and a bank transfer are in PaymentTypes.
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
        'payto' => ['mandate_options' => ['amount' => 1, 'purpose' => ['dependant_support', 'government', 'loan', 'mortgage', 'other', 'pension', 'personal', 'retail', 'salary', 'tax', 'utility']]],
        'pix' => ['amount_includes_iof' => ['always', 'never'], 'expires_after_seconds' => 10],
        'upi' => ['mandate_options' => ['amount' => 1, 'amount_type' => ['fixed', 'maximum'], 'description' => '20', 'end_date' => 1]],
        'us_bank_account' => ['verification_method' => ['automatic', 'instant', 'microdeposits']],
    ];

    /** Stripe takes these without any option of their own. */
    private const PLAIN = ['konbini', 'sepa_debit'];

    /** Those with options since 2026-08-26.dahlia. */
    private const NEWER = ['billie', 'blik'];

    private const COMPANY = [
        'registered_address' => ['?' => true, 'city' => 's', 'country' => 's', 'line1' => 's', 'line2' => 's', 'postal_code' => 's', 'state' => 's'],
        'registered_name' => 's',
        'registration_number' => 's',
        'registration_type' => 'e?:ch_ein|de_hrb|dk_cvr|es_cif|fi_tunnus|fr_siren|fr_siret|it_rea|nl_kvk|no_org_number|no_pno|se_org_number|se_pno|uk_crn',
        'vat' => 's',
    ];

    /** Those that a customer pays only by themselves. */
    private const ONLY_SENT = ['bancontact', 'billie', 'konbini', 'pix'];

    /** @return list<string> */
    public static function types(): array
    {
        return [...array_keys(self::TAKES), ...self::PLAIN, ...self::NEWER];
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
        $options = $settings->nested('payment_method_options', [PaymentTypes::CARD, PaymentTypes::CASH, ...self::types()]);
        foreach (self::types() as $type) {
            if ($options->isEmpty($type)) {
                unset($before[$type]);
            } elseif ($options->has($type) && in_array($type, self::PLAIN, true)) {
                $options->nested($type, []);
            } elseif ($options->has($type)) {
                $before[$type] = in_array($type, self::NEWER, true) ? self::newer($options, $type, $before[$type] ?? [], $isSubscription) : self::ofType($options->nested($type, null), $type);
                if ($before[$type] === []) {
                    unset($before[$type]);

                    continue;
                }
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
        $shown ??= array_fill_keys([PaymentTypes::CARD, PaymentTypes::CASH, ...self::types()], null);
        foreach ($options as $type => $one) {
            $shown[$type] = $one + (is_array($shown[$type] ?? null) ? $shown[$type] : []);
        }

        return $shown;
    }

    /**
     * Checked in Stripe test mode on 2026-12-31.
     *
     * @param  array<string, mixed>  $before
     * @return array<string, mixed>
     */
    private static function newer(Parameters $options, string $type, array $before, bool $isSubscription): array
    {
        $isKnown = ! $options->version()->isBefore(ApiVersion::August2026);
        $given = $options->typed($type, match (true) {
            ! $isKnown => [],
            $type === 'blik' => $isSubscription ? ['mandate_options' => ['expires_at' => 'i']] : [],
            default => ['company_details' => ['?' => true] + self::COMPANY] + ($isSubscription ? [] : ['reference' => 's']),
        }) ?? [];
        if ($type === 'blik') {
            $until = is_array($given['mandate_options'] ?? null) ? $given['mandate_options']['expires_at'] ?? null : null;

            return is_int($until) && $until <= Clock::now()
                ? throw StripeError::refusedValue('The expires_at of a blik mandate has to be in the future.', 'payment_method_options[blik][mandate_options][expires_at]', 'payment_method_invalid_parameter')
                : $given;
        }
        if (array_key_exists('company_details', $given)) {
            $company = $given['company_details'];
            unset($given['company_details'], $before['company_details']);
            if (is_array($company)) {
                if (is_array($company['registered_address'] ?? null)) {
                    $company['registered_address'] += array_fill_keys(['city', 'country', 'line1', 'line2', 'postal_code', 'state'], null);
                    ksort($company['registered_address']);
                }
                $company += ['registered_name' => null, 'registration_number' => null, 'vat' => null];
                ksort($company);
                $before['company_details'] = $company;
            }
        }

        return $given + $before;
    }

    /** @return array<string, mixed> */
    private static function ofType(Parameters $given, string $type): array
    {
        $values = self::values($given, self::TAKES[$type]);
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
