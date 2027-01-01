<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use LogicException;
use stdClass;

/**
 * What Stripe's OpenAPI specification says about the objects that the fake keeps as records, and about their endpoints.
 *
 * @internal
 *
 * @link https://github.com/stripe/openapi
 *
 * @phpstan-type Fields array<string, mixed>
 */
final class Specification
{
    /**
     * What an object or a part of it only shows when a request asks for it with "expand", or for something else than what the fake has. The
     * specification does not say so. Checked in Stripe test mode on 2026-12-28.
     */
    private const HIDDEN = [
        'account' => ['groups'],
        'account.company' => ['address_kana', 'address_kanji'], // As those of a person, only in Japan. Checked in Stripe test mode on 2027-01-01.
        'apps.secret' => ['payload'],
        'billing_portal.configuration.features.subscription_update' => ['products'],
        'card' => ['account', 'allow_redisplay', 'available_payout_methods', 'customer', 'default_for_currency', 'status'], // Stripe leaves these out of a token. Checked in Stripe test mode on 2026-12-29.
        'charge' => ['refunds'],
        'checkout.session' => ['line_items', 'optional_items'],
        'checkout.session.collected_information.shipping_details' => ['carrier', 'phone', 'tracking_number'],
        'coupon' => ['applies_to', 'currency_options'],
        'customer' => ['cash_balance', 'tax'],
        'customer.shipping' => ['carrier', 'tracking_number'], // Only a payment has them. Checked in Stripe test mode on 2026-12-29.
        'identity.verification_report.document' => ['dob', 'expiration_date', 'number'],
        'identity.verification_report.id_number' => ['dob', 'id_number'],
        'identity.verification_session' => ['provided_details', 'verified_outputs'],
        'identity.verification_session.verified_outputs' => ['dob', 'id_number'],
        'person' => ['address_kana', 'address_kanji'],
        'invoice.customer_shipping' => ['carrier', 'tracking_number'],
        'invoice.shipping_details' => ['carrier', 'tracking_number'],
        'invoice' => ['amount_paid_off_stripe', 'confirmation_secret', 'payments'],
        'invoice.total_pretax_credit_amounts' => ['credit_balance_transaction'],
        'issuing.authorization' => ['fraud_challenges'],
        'issuing.card' => ['cvc', 'number'],
        'issuing.dispute' => ['balance_transactions'],
        'issuing.token' => ['network_data'],
        'issuing.transaction' => ['purchase_details'],
        'item' => ['discounts', 'taxes'],
        'line_item.pretax_credit_amounts' => ['credit_balance_transaction'],
        'payment_attempt_record.payment_method_details.card' => ['description', 'iin', 'issuer'],
        'payment_link' => ['line_items', 'optional_items'],
        'payment_record.payment_method_details.card' => ['description', 'iin', 'issuer'],
        'plan' => ['tiers'],
        'price' => ['currency_options'],
        'promotion_code.restrictions' => ['currency_options'],
        'quote' => ['line_items'],
        'shipping_rate.fixed_amount' => ['currency_options'],
        'tax.calculation' => ['line_items'],
        'tax.calculation_line_item' => ['tax_breakdown'],
        'tax.transaction' => ['line_items'],
        'three_d_secure.authentication' => ['outcome_details'],
        'treasury.financial_account' => ['features'],
        'treasury.financial_account.financial_addresses.aba' => ['account_number'],
        'treasury.received_credit.linked_flows' => ['source_flow_details'],
        'treasury.transaction' => ['entries', 'flow_details'],
        'treasury.transaction_entry' => ['flow_details'],
    ];

    /** Hidden until a business or a person in Japan has them. */
    private const JAPANESE = ['address_kana' => true, 'address_kanji' => true];

    /** Parts of which Stripe shows more than the specification of an older API version lists. Checked in Stripe test mode on 2026-12-28 with 2023-08-16, and on 2026-12-30. */
    private const ALWAYS_WHOLE = ['charge.payment_method_details.card.three_d_secure', 'mandate.payment_method_details.card', 'payment_intent.amount_details'];

    /** Whether an object has a field in an API version. */
    public static function has(string $kind, string $field, ApiVersion $version): bool
    {
        return array_key_exists($field, self::fields($kind, $version));
    }

    /**
     * Whether an object has a field that can be inside another one.
     *
     * @param  list<string>  $path  Such as ['status_transitions', 'paid_at'].
     */
    public static function hasInside(string $kind, array $path, ApiVersion $version): bool
    {
        $fields = self::fields($kind, $version);
        foreach ($path as $name) {
            if (! isset($fields[$name])) {
                return false;
            }
            $field = $fields[$name];
            $fields = is_array($field) && is_array($field[1] ?? null) ? $field[1] : [];
        }

        return true;
    }

    /**
     * An object with every field that it has in an API version. What was not given is null or empty, as with Stripe.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<string, mixed>
     */
    public static function complete(string $kind, array $values, ApiVersion $version): array
    {
        // The card or bank account that an account is paid out to is not shown like one of a customer. Checked in Stripe test mode on 2026-12-30.
        $hidden = match (true) {
            ! isset($values['account']) => self::HIDDEN[$kind] ?? [],
            $kind === 'card' => ['customer', 'networks'],
            $kind === 'bank_account' => ['customer'],
            default => self::HIDDEN[$kind] ?? [],
        };
        if (isset($values['fraud_challenges'])) { // Stripe only shows them once there is one.
            $hidden = array_diff($hidden, ['fraud_challenges']);
        }

        $hidden = array_filter($hidden, fn (string $name): bool => ! isset(self::JAPANESE[$name], $values[$name]));

        return self::filled(array_diff_key(self::fields($kind, $version), array_flip($hidden)), $values, $version, $kind);
    }

    /**
     * A field that an object only shows when a request asks for it with "expand".
     *
     * @param  array<array-key, mixed>  $values
     */
    public static function hidden(string $kind, string $field, array $values, ApiVersion $version): mixed
    {
        $fields = self::fields($kind, $version);

        return isset($fields[$field]) ? self::filled([$field => $fields[$field]], $values, $version, $kind)[$field] ?? null : null;
    }

    /**
     * Values with every object in them as Stripe shows it.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public static function plain(array $values, ApiVersion $version): array
    {
        $shown = self::shown($values, null, $version, '');

        return is_array($shown) ? $shown : [];
    }

    /**
     * An object as an API version shows it, in the order in which it was given. What this version does not have is left out, and what
     * can be null and was not given is null.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function only(string $kind, array $values, ApiVersion $version): array
    {
        return self::known(self::fields($kind, $version), $values, $kind);
    }

    /**
     * What an object can expand: the object that an ID stands for, or null for something else that a request may name.
     * Older API versions expand what came later too, such as the payments of an invoice. Checked in Stripe test mode on 2026-12-29.
     *
     * @return array<string, string|null>|null Null for an object that the fake does not have.
     */
    public static function links(string $kind, ApiVersion $version): ?array
    {
        $links = self::of('object-links.php', $kind, $version);

        $hidden = array_fill_keys(self::HIDDEN[$kind] ?? [], null);

        return $links === null ? ($hidden === [] ? null : $hidden) : array_map(fn (mixed $link): ?string => is_string($link) ? $link : null, $links) + $hidden;
    }

    /**
     * What an endpoint takes. Null when this API version does not have it.
     *
     * @return array<string, mixed>|null
     */
    public static function parameters(string $endpoint, ApiVersion $version): ?array
    {
        $all = self::of('record-parameters.php', $endpoint, $version);
        if ($endpoint === 'POST /v1/files' && is_string($all['purpose'] ?? null)) { // Only the reference has the logo of a card. Checked in Stripe test mode on 2026-12-31.
            $all['purpose'] .= '|issuing_logo';
        }
        if (str_starts_with($endpoint, 'GET /v1/treasury/')) { // Stripe lists those of all accounts without it. Checked in Stripe test mode on 2027-01-01.
            unset($all['!']);
        }

        return $all;
    }

    /**
     * What payment_method_options takes for each type of payment method. Every API version takes what came later too, such as `challenge`. Checked in
     * Stripe test mode on 2026-12-31 with 2023-08-16.
     *
     * @return array<string, mixed>
     */
    public static function options(string $endpoint, ApiVersion $version): array
    {
        $options = self::of('payment-method-options.php', $endpoint, $version) ?? [];
        foreach (self::all('payment-method-options.php')[$endpoint] ?? [] as $type => $changes) {
            $newest = end($changes);
            if ($type !== '' && is_array($newest)) {
                $options[$type] = $newest + (is_array($options[$type] ?? null) ? $options[$type] : []);
            }
        }

        return $options;
    }

    /**
     * The names of what an endpoint for payments, customers, products and billing takes.
     *
     * @return list<string>
     */
    public static function names(string $endpoint, ApiVersion $version): array
    {
        return array_keys(self::of('endpoint-parameters.php', $endpoint, $version) ?? []);
    }

    /** Whether any API version has this endpoint. */
    public static function isEndpoint(string $endpoint): bool
    {
        return isset(self::all('record-parameters.php')[$endpoint]);
    }

    /** What an endpoint for records returns, with [] after it for a list. */
    public static function answer(RecordedRequest $request, ApiVersion $version): ?string
    {
        /** @var array<string, string>|null $patterns The patterns of all paths, the fixed ones first. */
        static $patterns = null;
        if ($patterns === null) {
            $names = array_keys(self::all('record-parameters.php'));
            usort($names, fn (string $one, string $other): int => substr_count($one, '{id}') <=> substr_count($other, '{id}'));
            $patterns = [];
            foreach ($names as $name) {
                $patterns[$name] = '#^'.str_replace('{id}', '[^/]+', $name).'$#';
            }
        }
        foreach ($patterns as $name => $pattern) {
            if (preg_match($pattern, "{$request->method} {$request->path}") === 1) {
                $answer = self::parameters($name, $version)['>'] ?? null;

                return is_string($answer) ? $answer : null;
            }
        }

        return null;
    }

    /**
     * The fields of an object inside another one.
     *
     * @return Fields
     */
    public static function inside(string $kind, string $field, ApiVersion $version): array
    {
        $inside = self::fields($kind, $version)[$field] ?? null;

        return is_array($inside) && is_array($inside[1] ?? null) ? Library::named($inside[1]) : [];
    }

    /**
     * Every setting in an object that has nothing but settings to switch on, all of them off.
     *
     * @return array<string, mixed>
     */
    public static function switches(string $kind, string $field, ApiVersion $version): array
    {
        return self::off(self::inside($kind, $field, $version));
    }

    /**
     * @param  Fields  $fields
     * @return array<string, mixed>
     */
    private static function off(array $fields): array
    {
        return array_map(fn (mixed $field): mixed => match (true) {
            ! is_array($field) => false,
            is_array($field[1] ?? null) && $field[1] !== [] => self::off(Library::named($field[1])),
            default => new stdClass,
        }, $fields);
    }

    /** @return Fields */
    private static function fields(string $kind, ApiVersion $version): array
    {
        // The events about it are older than its endpoints, under another name. Stripe does not say that the object was different.
        $version = $kind === Apps::INSTALL && $version->isBefore(ApiVersion::September2026) ? ApiVersion::September2026 : $version;

        return self::of('object-fields.php', $kind, $version) ?? [];
    }

    /**
     * What a file says about something in one API version. Null when this version does not have it.
     *
     * @return array<string, mixed>|null
     */
    private static function of(string $file, string $name, ApiVersion $version): ?array
    {
        /** @var array<string, array<string, mixed>|null> $found */
        static $found = [];
        $key = "{$file} {$name} {$version->value}";
        if (! array_key_exists($key, $found)) {
            $parts = self::all($file)[$name] ?? [];
            $exists = $version->pick($parts[''] ?? []) !== null;
            unset($parts['']);
            $values = array_filter(array_map($version->pick(...), $parts), fn (mixed $value): bool => $value !== null);
            ksort($values);
            $found[$key] = $exists ? $values : null;
        }

        return $found[$key];
    }

    /** @return array<string, array<string, array<string, mixed>>> By name, part and the API version that brought a change. */
    private static function all(string $file): array
    {
        /** @var array<string, array<string, array<string, array<string, mixed>>>> $files */
        static $files = [];
        if (! isset($files[$file])) {
            /** @var array<string, array<string, array<string, mixed>>> $read */
            $read = require __DIR__.'/'.$file;
            $files[$file] = $read;
        }

        return $files[$file];
    }

    /**
     * @param  Fields  $fields
     * @param  array<array-key, mixed>  $values
     * @return array<string, mixed>
     */
    private static function known(array $fields, array $values, string $of): array
    {
        $fields = array_diff_key($fields, self::hiddenIn($of, $values));
        $known = [];
        foreach ($values as $name => $value) {
            if (isset($fields[$name])) {
                $field = $fields[$name];
                $inside = is_array($field) && is_array($field[1] ?? null) ? Library::named($field[1]) : [];
                $known[(string) $name] = match (true) {
                    $inside === [] || ! is_array($value) || in_array("{$of}.{$name}", self::ALWAYS_WHOLE, true) => $value,
                    array_is_list($value) => array_map(fn (mixed $one): mixed => is_array($one) ? self::known($inside, $one, "{$of}.{$name}") : $one, $value),
                    default => self::known($inside, $value, "{$of}.{$name}"),
                };
            }
        }

        foreach (array_diff_key($fields, $known) as $name => $field) {
            $letter = is_array($field) ? $field[0] : $field;
            if ($letter !== 'o') {
                $known[$name] = self::blank($letter, $name, $of);
            }
        }

        return CustomerAccounts::named($known, $of);
    }

    /**
     * @param  Fields  $fields
     * @param  array<array-key, mixed>  $values
     * @return array<string, mixed>
     */
    private static function filled(array $fields, array $values, ApiVersion $version, string $of): array
    {
        $filled = [];
        foreach ($fields as $name => $field) {
            $letter = is_array($field) ? $field[0] : $field;
            $inside = is_array($field) && is_array($field[1] ?? null) ? Library::named($field[1]) : null;
            if (! array_key_exists($name, $values)) {
                if (str_starts_with($of, 'terminal.configuration.tipping.')) {
                    continue; // Only what was sent. Checked in Stripe test mode on 2026-12-29.
                }
                if ($letter === 'o') {
                    // Accounts and setup intents below /v2 show null for what is not there. Checked in Stripe test mode on 2026-12-29.
                    $filled += preg_match('/^v2\.(core\.(account|vault|claimable)|money_management)/', $of) === 1 ? [$name => null] : [];

                    continue;
                }
                $filled[$name] = self::blank($letter, $name, $of);

                continue;
            }
            $filled[$name] = self::shown($values[$name], in_array("{$of}.{$name}", self::ALWAYS_WHOLE, true) ? null : $inside, $version, "{$of}.{$name}");
        }

        return CustomerAccounts::named($filled, $of);
    }

    /** What a field is that was not given. */
    private static function blank(mixed $letter, string $name, string $of): mixed
    {
        return match (true) {
            $letter === 'n' => null,
            $letter === 'a' => [],
            $letter === 'm' => new stdClass,
            $name === 'livemode' => false,
            default => throw new LogicException("The fake does not say what {$name} is in {$of}."),
        };
    }

    /** @param  Fields|null  $fields  What is inside, when the specification describes that. */
    private static function shown(mixed $value, ?array $fields, ApiVersion $version, string $of): mixed
    {
        if (is_object($value) && method_exists($value, 'toArray')) {
            return $value->toArray($version);
        }
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value) && $value !== []) {
            return array_map(fn (mixed $entry): mixed => self::shown($entry, $fields, $version, $of), $value);
        }

        return $fields === null
            ? array_map(fn (mixed $entry): mixed => self::shown($entry, null, $version, $of), $value)
            : ($value === [] ? [] : self::filled(array_diff_key($fields, self::hiddenIn($of, $value)), $value, $version, $of));
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<string, int>
     */
    private static function hiddenIn(string $of, array $values): array
    {
        $hidden = array_diff_key(array_flip(self::HIDDEN[$of] ?? []), array_intersect_key(self::JAPANESE, array_filter($values, is_array(...))));

        return isset($values['credit_balance_transaction']) ? array_diff_key($hidden, ['credit_balance_transaction' => 0]) : $hidden; // Of billing credits, once an invoice is final.
    }
}
