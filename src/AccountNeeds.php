<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What Stripe still asks the owner of an account below /v2 for.
 *
 * The lists are those of an account in Great Britain, as Stripe test mode shows them for a new one, for a company, and for one that has given some
 * of it, checked on 2026-12-29. The real list depends on the country, the capabilities and what Stripe can check.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/required-verification-information
 */
final class AccountNeeds
{
    private const PERSON = ['address.city', 'address.line1', 'address.postal_code', 'date_of_birth.day', 'date_of_birth.month', 'date_of_birth.year', 'email', 'given_name', 'phone', 'surname'];

    /** @link https://docs.stripe.com/connect/accounts-v2 What /v1 calls the same. Checked on 2026-12-29 for the terms of service. */
    private const NAMES = [
        'configuration.merchant.mcc' => 'business_profile.mcc',
        'configuration.merchant.support.phone' => 'business_profile.support_phone',
        'defaults.profile.business_url' => 'business_profile.url',
        'defaults.profile.product_description' => 'business_profile.product_description',
        'identity.attestations.persons_provided.directors' => 'company.directors_provided',
        'identity.attestations.persons_provided.owners' => 'company.owners_provided',
        'identity.attestations.terms_of_service.account' => 'tos_acceptance',
        'identity.business_details.id_numbers.gb_crn' => 'company.tax_id',
        'identity.business_details' => 'company',
        'identity.entity_type' => 'business_type',
        'identity.individual' => 'individual',
        'date_of_birth' => 'dob',
        'given_name' => 'first_name',
        'surname' => 'last_name',
    ];

    /**
     * @param  array<array-key, mixed>  $account  Its fields.
     * @param  array<array-key, mixed>|null  $representative
     * @return list<string>
     */
    public static function of(array $account, ?array $representative, bool $hasBank): array
    {
        $type = Tree::get($account, 'identity.entity_type');
        $country = Tree::get($account, 'identity.country');
        $isMerchant = Tree::get($account, 'configuration.merchant.applied') === true;
        $needed = array_filter([
            ...($isMerchant ? ['configuration.merchant.mcc', 'configuration.merchant.support.phone'] : []),
            'defaults.profile.business_url',
            // An account that gave its address on the web was not asked for this one.
            ...(Tree::get($account, 'defaults.profile.business_url') === null ? ['defaults.profile.product_description'] : []),
            'identity.attestations.terms_of_service.account.date',
            'identity.attestations.terms_of_service.account.ip',
            'identity.entity_type',
            ...(in_array($type, [null, 'individual'], true) ? [] : [
                'identity.business_details.address.city', 'identity.business_details.address.line1', 'identity.business_details.address.postal_code',
            ]),
        ], fn (string $path): bool => Tree::get($account, $path) === null);
        if (! $hasBank) {
            $needed[] = 'external_account';
        }
        $person = $type === 'individual' ? 'identity.individual' : 'representative';
        foreach (self::PERSON as $name) {
            if (Tree::get($representative ?? [], $name) === null) {
                $needed[] = "{$person}.{$name}";
            }
        }
        if (! in_array($type, [null, 'individual'], true)) {
            $needed = [...$needed, ...self::ofCompany($account, $country === 'GB')];
        }
        sort($needed);

        return $needed;
    }

    /**
     * @param  array<array-key, mixed>  $account
     * @return list<string>
     */
    private static function ofCompany(array $account, bool $isBritish): array
    {
        $needed = [];
        foreach (['directors' => ['relationship.title'], 'owners' => []] as $who => $more) {
            if (Tree::get($account, "identity.attestations.persons_provided.{$who}") !== true) {
                $needed[] = "identity.attestations.persons_provided.{$who}";
                foreach (array_diff([...self::PERSON, ...$more], ['phone']) as $name) {
                    $needed[] = "{$who}.{$name}";
                }
            }
        }
        if ($isBritish && ! in_array('gb_crn', array_column(array_filter(Tree::map($account, 'identity.business_details.id_numbers'), is_array(...)), 'type'), true)) {
            $needed[] = 'identity.business_details.id_numbers.gb_crn';
        }

        return $needed;
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function inV1(array $names): array
    {
        return array_map(fn (string $name): string => strtr($name, self::NAMES), $names);
    }

    public static function belowV2(string $name): string
    {
        return preg_match('/^(configuration|defaults|identity)\./', $name) === 1 ? $name : strtr($name, array_flip(self::NAMES));
    }
}
