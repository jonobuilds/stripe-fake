<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What Stripe fills in on a connected account by itself: by its country, and from what its owner says about the business.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 */
final class AccountDefaults
{
    /** How many days money waits before it can go out. Seven in every other country. */
    private const DELAYS = ['AE' => 5, 'AU' => 2, 'JP' => 4, 'MY' => 5, 'NZ' => 4, 'US' => 2];

    /** The ones of Stripe itself, which collects direct debits for the account. */
    private const CREDITORS = ['BE39ZZZCITD000000037' => [...Accounts::EURO, 'CZ', 'DK', 'GI', 'HU', 'LI', 'NO', 'PL', 'RO', 'SE'], 'GB67ZZZSDDDEUT0000000184776' => ['CH', 'GB']];

    private const CITIES = ['GI' => 'Gibraltar', 'SG' => 'Singapore'];

    /** @return array<string, mixed> */
    public static function settings(string $country, string $type): array
    {
        $creditors = array_filter(self::CREDITORS, fn (array $countries): bool => in_array($country, $countries, true));

        return [
            'bacs_debit_payments' => ['display_name' => null],
            'branding' => ['icon' => null],
            'card_issuing' => ['tos_acceptance' => ['date' => null]],
            'card_payments' => ['decline_on' => ['avs_failure' => false, 'cvc_failure' => false]],
            'dashboard' => ['display_name' => null, 'timezone' => 'Etc/UTC'],
            'invoices' => ['default_account_tax_ids' => null, 'hosted_payment_method_save' => 'offer'],
            'payments' => ['statement_descriptor' => null],
            'payouts' => ['debit_negative_balances' => $type !== 'custom', 'schedule' => self::schedule($country), 'statement_descriptor' => null],
            'sepa_debit_payments' => ['creditor_id' => array_key_first($creditors) ?? 'DE16ZZZ00001941136'],
            'treasury' => ['tos_acceptance' => ['date' => null]], // Checked in Stripe test mode on 2027-01-01.
        ];
    }

    /** The fewest days that money waits. */
    public static function delay(string $country): int
    {
        return self::DELAYS[$country] ?? 7;
    }

    /** @return array<string, mixed> */
    private static function schedule(string $country): array
    {
        $delay = ['delay_days' => self::delay($country)];

        return $delay + ($country === 'JP' ? ['interval' => 'weekly', 'weekly_anchor' => 'friday', 'weekly_payout_days' => ['friday']] : ['interval' => 'daily']);
    }

    /** The one of Stripe's test numbers for a phone that is written without its country. */
    public static function phone(mixed $number, string $param, string $country): mixed
    {
        return match (true) {
            in_array($number, ['0000000000', '000 000 0000', '+10000000000'], true) => '+10000000000', // https://docs.stripe.com/connect/testing
            is_string($number) => PhoneNumbers::read($number, $param, $country),
            default => $number,
        };
    }

    /** @return array<string, mixed> Where somebody lives, before they said it. */
    public static function address(string $country): array
    {
        return ['city' => null, 'country' => $country, 'line1' => null, 'line2' => null, 'postal_code' => null, 'state' => null];
    }

    /** @return array<string, mixed> The business of an account whose type is known. That of one person has nobody else in it. */
    public static function company(string $country, bool $isAlone): array
    {
        $address = ['city' => self::CITIES[$country] ?? null] + self::address($country);

        return ($country === 'JP' ? ['address_kana' => $address + ['town' => null], 'address_kanji' => $address + ['town' => null]] : ['address' => $address]) + [
            'directors_provided' => $isAlone, 'executives_provided' => $isAlone, 'name' => null, 'owners_provided' => $isAlone, 'phone' => null,
            'physical_address' => ['country' => null] + self::address($country),
            'tax_id_provided' => false, 'vat_id_provided' => false, 'verification' => ['document' => ['back' => null]],
        ];
    }

    /**
     * How the business is called on the statements of its customers, unless your application said it.
     *
     * @param  array<string, mixed>  $values  The fields of the account.
     * @return array<string, mixed>
     */
    public static function named(array $values, ?Record $person, bool $isOld): array
    {
        $company = Tree::get($values, 'company.name');
        $shop = Tree::get($values, 'business_profile.name');
        if ($shop === null && $company !== null) {
            $values = Library::named(Tree::set($values, 'business_profile.name', $company));
        }
        $shop = $shop === $company ? null : $shop; // The name of the company, which counts less than the name of the shop.
        $url = Tree::get($values, 'business_profile.url');
        $host = is_string($url) ? preg_replace('/^www\./', '', (string) parse_url($url, PHP_URL_HOST)) : null;
        $owner = ($values['business_type'] ?? null) === 'individual' ? trim($person?->text('first_name').' '.$person?->text('last_name')) : $company;
        $kept = is_array($values['is_named'] ?? null) ? $values['is_named'] : [];
        if ($isOld) { // https://docs.stripe.com/changelog/2023-10-16/auto-populates-statement-descriptor-accounts
            $kept[] = 'card_payments.statement_descriptor_prefix';
            $kept = Tree::get($values, 'settings.payments.statement_descriptor') === null && $host !== null ? $kept : [...$kept, 'payments.statement_descriptor'];
        }
        $name = ($isOld ? null : $shop) ?? ($host === '' ? null : $host) ?? $owner;
        if (! is_string($name) || $name === '') {
            return $values;
        }
        $name = trim((string) preg_replace('/[<>\'"*\\\\]/', '', $name));
        $text = trim(strtoupper(substr($name, 0, 22)));
        foreach (['payments.statement_descriptor' => $text, 'card_payments.statement_descriptor_prefix' => trim(substr($text, 0, 10)), 'dashboard.display_name' => $shop ?? preg_replace('/\.\w+$/', '', (string) $host)] as $path => $value) {
            if ($value !== '' && ! in_array($path, $kept, true)) {
                $values = Library::named(Tree::set($values, "settings.{$path}", $value));
            }
        }

        return $values;
    }
}
