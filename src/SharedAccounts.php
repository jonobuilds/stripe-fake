<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * An account is one of /v1 and one below /v2 at the same time, whichever of them made it. This says what one calls the fields of the other.
 *
 * Both directions come from Stripe test mode, checked on 2026-12-30 with an account that was made below /v2 and changed with /v1. Which configurations
 * an account from /v1 has follows its capabilities here, because Stripe did not make such an account available below /v2 while this was compared.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/accounts-v2/migrate-integration
 */
final readonly class SharedAccounts
{
    /** What an account made with /v1 has, so that it keeps following /v1. */
    public const FROM_V1 = 'is_from_v1';

    private const FIELDS = [
        'business_profile.mcc' => 'configuration.merchant.mcc',
        'business_profile.name' => 'defaults.profile.doing_business_as',
        'business_profile.product_description' => 'defaults.profile.product_description',
        'business_profile.support_address' => 'configuration.merchant.support.address',
        'business_profile.support_email' => 'configuration.merchant.support.email',
        'business_profile.support_phone' => 'configuration.merchant.support.phone',
        'business_profile.support_url' => 'configuration.merchant.support.url',
        'business_profile.url' => 'defaults.profile.business_url',
        'business_type' => 'identity.entity_type',
        'country' => 'identity.country',
        'default_currency' => 'defaults.currency',
        'email' => 'contact_email',
        'metadata' => 'metadata',
        'settings.branding.icon' => 'configuration.merchant.branding.icon',
        'settings.branding.logo' => 'configuration.merchant.branding.logo',
        'settings.branding.primary_color' => 'configuration.merchant.branding.primary_color',
        'settings.branding.secondary_color' => 'configuration.merchant.branding.secondary_color',
        'settings.card_payments.decline_on' => 'configuration.merchant.card_payments.decline_on',
        'settings.card_payments.statement_descriptor_prefix' => 'configuration.merchant.statement_descriptor.prefix',
        'settings.dashboard.display_name' => 'display_name',
        'settings.payments.statement_descriptor' => 'configuration.merchant.statement_descriptor.descriptor',
    ];

    private const COMPANY = [
        'company.address' => 'identity.business_details.address',
        'company.address_kana' => 'identity.business_details.script_addresses.kana',
        'company.address_kanji' => 'identity.business_details.script_addresses.kanji',
        'company.directors_provided' => 'identity.attestations.persons_provided.directors',
        'company.executives_provided' => 'identity.attestations.persons_provided.executives',
        'company.name' => 'identity.business_details.registered_name',
        'company.name_kana' => 'identity.business_details.script_names.kana.registered_name',
        'company.name_kanji' => 'identity.business_details.script_names.kanji.registered_name',
        'company.owners_provided' => 'identity.attestations.persons_provided.owners',
        'company.phone' => 'identity.business_details.phone',
        'company.structure' => 'identity.business_details.structure',
    ];

    private const PERSON = [
        'address' => 'address',
        'address_kana' => 'script_addresses.kana',
        'address_kanji' => 'script_addresses.kanji',
        'dob' => 'date_of_birth',
        'email' => 'email',
        'first_name' => 'given_name',
        'first_name_kana' => 'script_names.kana.given_name',
        'first_name_kanji' => 'script_names.kanji.given_name',
        'gender' => 'legal_gender',
        'last_name' => 'surname',
        'last_name_kana' => 'script_names.kana.surname',
        'last_name_kanji' => 'script_names.kanji.surname',
        'phone' => 'phone',
        'political_exposure' => 'political_exposure',
        'relationship' => 'relationship',
    ];

    /** The tax number that a company in each country has first. */
    private const NUMBERS = ['GB' => 'gb_crn', 'US' => 'us_ein'];

    /** What /v1 cannot be without, so that it stays when it is not given below /v2. */
    private const KEPT = ['business_profile.support_address', 'business_type', 'country', 'default_currency', 'settings.card_payments.decline_on'];

    /**
     * What a change in /v1 means below /v2.
     *
     * @param  array<array-key, mixed>  $before  The fields of the account of /v1.
     * @param  array<array-key, mixed>  $after
     * @param  array<array-key, mixed>  $account  The fields below /v2.
     * @return array<string, mixed>
     */
    public static function belowV2(array $before, array $after, array $account): array
    {
        foreach (self::FIELDS + self::COMPANY as $name => $path) {
            $new = self::value($after, $name);
            if (json_encode($new) !== json_encode(self::value($before, $name)) && json_encode($new) !== json_encode(Tree::get($account, $path))) {
                $account = Tree::set($account, $path, $new);
            }
        }
        $terms = Tree::map($after, 'tos_acceptance');
        if (is_int($terms['date'] ?? null) && $terms !== Tree::map($before, 'tos_acceptance')) {
            $account = Tree::set($account, 'identity.attestations.terms_of_service.account', ['date' => JsonInput::moment($terms['date'])] + $terms);
        }
        if (Tree::get($after, 'company.tax_id_provided') === true && Tree::get($before, 'company.tax_id_provided') !== true) {
            $country = Tree::get($account, 'identity.country');
            $type = is_string($country) ? self::NUMBERS[$country] ?? null : null;
            $numbers = Tree::map($account, 'identity.business_details.id_numbers');
            if ($type !== null && ! in_array($type, array_column($numbers, 'type'), true)) {
                $account = Tree::set($account, 'identity.business_details.id_numbers', [...$numbers, ['type' => $type]]);
            }
        }
        $rejection = $after['is_rejected'] ?? null;
        if ($rejection !== ($before['is_rejected'] ?? null)) {
            $account['rejection'] = is_string($rejection) ? ['platform_rejection' => ['reason' => $after['rejection_reason'] ?? 'other']] : null;
        }

        return Library::named($account);
    }

    /**
     * What /v1 shows of an account below /v2.
     *
     * @param  array<array-key, mixed>  $account
     * @param  array<array-key, mixed>  $known  The fields of the account of /v1 until now.
     * @return array<string, mixed>
     */
    public static function inV1(array $account, array $known): array
    {
        foreach (self::FIELDS as $name => $path) {
            $new = Tree::get($account, $path);
            if ($new !== null || ! in_array($name, self::KEPT, true)) {
                $known = Tree::set($known, $name, $name === 'default_currency' && is_string($new) ? strtolower($new) : $new ?? ($name === 'metadata' ? [] : null));
            }
        }
        $terms = Tree::map($account, 'identity.attestations.terms_of_service.account');
        $known['tos_acceptance'] = ['date' => is_string($terms['date'] ?? null) ? strtotime($terms['date']) : null] + $terms;
        if (Tree::map($account, 'identity.business_details') !== []) {
            $known['company'] = array_replace(['directors_provided' => false, 'executives_provided' => false, 'owners_provided' => false, 'verification' => ['document' => ['back' => null]]], Tree::map($known, 'company'));
            foreach (self::COMPANY as $name => $path) {
                $new = Tree::get($account, $path);
                $known = $new === null && Tree::get($known, $name) === null ? $known : Tree::set($known, $name, $new ?? (str_ends_with($name, '_provided') ? false : null));
            }
            $types = array_column(Tree::map($account, 'identity.business_details.id_numbers'), 'type');
            $taxes = array_filter($types, fn (mixed $type): bool => is_string($type) && ! str_ends_with($type, '_vat'));
            $known = Tree::set($known, 'company.tax_id_provided', $taxes !== [] || Tree::get($known, 'company.tax_id_provided') === true);
            $known = Tree::set($known, 'company.vat_id_provided', $taxes !== $types || Tree::get($known, 'company.vat_id_provided') === true);
        }

        return Library::named($known);
    }

    /**
     * @param  array<array-key, mixed>  $person  Of /v1.
     * @return array<string, mixed>
     */
    public static function personBelowV2(array $person, ?string $country): array
    {
        $given = [];
        foreach (self::PERSON as $name => $path) {
            $value = Tree::get($person, $name);
            $given = $value === null || (is_array($value) && array_filter($value, fn (mixed $part): bool => $part !== null) === []) ? $given : Tree::set($given, $path, $value);
        }
        $share = Tree::get($given, 'relationship.percent_ownership');
        $given = is_numeric($share) ? Tree::set($given, 'relationship.percent_ownership', (string) $share) : $given;
        if (is_string($person['nationality'] ?? null)) {
            $given['nationalities'] = [$person['nationality']];
        }
        $numbers = $country === 'US' ? array_filter([
            ($person['id_number_provided'] ?? false) === true ? 'us_ssn' : null, ($person['ssn_last_4_provided'] ?? false) === true ? 'us_ssn_last_4' : null,
        ]) : [];

        return Library::named($given + ($numbers === [] ? [] : ['id_numbers' => array_map(fn (string $type): array => ['type' => $type], array_values($numbers))]));
    }

    /**
     * @param  array<array-key, mixed>  $person  Below /v2.
     * @return array<string, mixed>
     */
    public static function personInV1(array $person): array
    {
        $given = [];
        foreach (self::PERSON as $name => $path) {
            $value = Tree::get($person, $path);
            $given = $value === null ? $given : Tree::set($given, $name, $value);
        }
        $share = Tree::get($given, 'relationship.percent_ownership');
        $given = is_numeric($share) ? Tree::set($given, 'relationship.percent_ownership', (float) $share) : $given;
        $nationality = Tree::get($person, 'nationalities.0');
        $types = array_column(Tree::map($person, 'id_numbers'), 'type');

        return Library::named($given + ($nationality === null ? [] : ['nationality' => $nationality]) + ($types === [] ? [] : [
            'id_number_provided' => $types !== ['us_ssn_last_4'], 'ssn_last_4_provided' => in_array('us_ssn', $types, true) || in_array('us_ssn_last_4', $types, true),
        ]));
    }

    /** @param  array<array-key, mixed>  $values */
    private static function value(array $values, string $name): mixed
    {
        $value = Tree::get($values, $name);

        // An address without any line, and the empty support address that every account shows.
        return is_array($value) && $name !== 'metadata' && array_filter($value, fn (mixed $part): bool => $part !== null) === [] ? null : $value;
    }
}
