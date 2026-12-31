<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a Checkout Session or a payment link says about its page, with what Stripe fills in when a request leaves it out.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 */
final class PageSettings
{
    /** Without settings of its own, a session shows those of the account. These are the ones of an account that has not chosen any. */
    private const BRANDING = [
        'background_color' => '#ffffff', 'border_style' => 'rounded', 'button_color' => '#0074d4',
        'display_name' => 'stripe-fake', // Stripe has the name of your account here.
        'font_family' => 'default', 'icon' => null, 'logo' => null,
    ];

    /**
     * @link https://docs.stripe.com/payments/checkout/customization/appearance
     *
     * @return array<string, mixed>
     */
    public static function branding(mixed $given, string $page): array
    {
        if ($given !== null && $page === 'elements') {
            throw StripeError::rule('A session with ui_mode=elements takes no branding_settings.');
        }
        $given = is_array($given) ? Library::named($given) : [];
        foreach (['background_color', 'button_color'] as $name) {
            if (! array_key_exists($name, $given)) {
                continue;
            }
            $color = $given[$name];
            if (! is_string($color) || preg_match('/^#[0-9a-f]{6}$/i', $color) !== 1) {
                throw StripeError::rule("The {$name} has to be a hex code with 6 digits, such as #ababab.");
            }
            $given[$name] = strtolower($color);
        }
        foreach (['border_style', 'font_family'] as $name) {
            if (array_key_exists($name, $given) && $given[$name] === null) {
                throw StripeError::rule("The {$name} cannot be empty.");
            }
        }

        return $given + self::BRANDING;
    }

    /**
     * Whether the page asks for the name of a business or a person.
     *
     * @param  array<array-key, mixed>  $before  What a payment link said until now.
     * @return array<array-key, mixed>|null
     */
    public static function names(mixed $given, array $before = []): ?array
    {
        if (! is_array($given)) {
            return null;
        }
        foreach ($given as $kind => $one) {
            $one = is_array($one) ? $one : [];
            $isOn = ($one['enabled'] ?? false) === true;
            if (! $isOn && ($one['optional'] ?? false) === true) {
                throw StripeError::rule("name_collection[{$kind}][optional] needs name_collection[{$kind}][enabled].");
            }
            $old = $isOn && is_array($before[$kind] ?? null) ? $before[$kind] : [];
            $before[$kind] = $one + $old + ['optional' => false];
        }

        return $before;
    }

    /**
     * @param  array<array-key, mixed>  $before
     * @return array<array-key, mixed>|null
     */
    public static function consent(mixed $given, array $before = []): ?array
    {
        return is_array($given) ? $given + $before + ['promotions' => 'none', 'terms_of_service' => 'none'] : null;
    }

    /**
     * The fields that a business adds to the page.
     *
     * @param  array<string, null>  $answer  What the customer enters, which only a session shows.
     * @return list<array<array-key, mixed>>
     */
    public static function fields(mixed $given, array $answer = []): array
    {
        $fields = [];
        foreach (is_array($given) ? $given : [] as $field) {
            $field = is_array($field) ? $field : [];
            $type = is_string($field['type'] ?? null) ? $field['type'] : 'text';
            $fields[] = [...$field, 'optional' => $field['optional'] ?? false, $type => $answer + (is_array($field[$type] ?? null) ? $field[$type] : []) + ($type === 'dropdown' ? [] : ['maximum_length' => null])];
        }

        return $fields;
    }
}
