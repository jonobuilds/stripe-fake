<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What an account below /v2 needs before you can send it payouts from a financial account.
 *
 * Checked in Stripe test mode on 2026-12-29 for people and companies in Great Britain and the US, and for a person in France and in Germany. The test
 * account was a British one, which could not pay cards, by RTP or by Fedwire in the US. The documentation has those for a sender in the US.
 *
 * @internal
 *
 * @link https://docs.stripe.com/global-payouts/recipient-creation#capabilities
 */
final readonly class PayoutCapabilities
{
    /** Where each one works. Those with null work in every country that the fake knows. */
    private const COUNTRIES = [
        'bank_accounts.ach' => ['US'], 'bank_accounts.fedwire' => ['US'], 'bank_accounts.rtp' => ['US'], 'bank_accounts.fps' => ['GB'],
        'bank_accounts.sepa' => self::EUROZONE, 'bank_accounts.sepa_instant' => self::EUROZONE, 'bank_accounts.local' => null, 'bank_accounts.swift' => null, 'cards' => ['US', 'GB'],
    ];

    private const EUROZONE = ['AT', 'BE', 'BG', 'CY', 'DE', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PT', 'SI', 'SK'];

    private const ADDRESS = ['city', 'line1', 'postal_code', 'state'];

    public function __construct(private Library $library) {}

    /** @return list<string> */
    private static function wanted(Record $account): array
    {
        return array_values(array_filter(Tree::words($account->values, 'wanted.recipient'), self::isOne(...)));
    }

    public static function isOne(string $capability): bool
    {
        return str_starts_with($capability, 'bank_accounts.') || $capability === 'cards';
    }

    public static function isInEurozone(string $country): bool
    {
        return in_array($country, self::EUROZONE, true);
    }

    public static function isKnown(string $capability): bool
    {
        return array_key_exists($capability, self::COUNTRIES);
    }

    /** Whether an account is one that you send payouts to. */
    public static function isWanted(Record $account): bool
    {
        return self::wanted($account) !== [];
    }

    /** @return list<string> */
    public function active(Record $account): array
    {
        return array_values(array_filter(self::wanted($account), fn (string $name): bool => $this->status($account, $name)['status'] === 'active'));
    }

    /** @return array{status: string, status_details: list<array{code: string, resolution: string}>} */
    public function status(Record $account, string $capability): array
    {
        $countries = self::COUNTRIES[$capability] ?? null;

        return match (true) {
            $countries !== null && ! in_array(Tree::get($account->values, 'identity.country'), $countries, true) => ['status' => 'unsupported', 'status_details' => [['code' => 'unsupported_country', 'resolution' => 'no_resolution']]],
            $this->needs($account) !== [] => ['status' => 'restricted', 'status_details' => [['code' => 'requirements_past_due', 'resolution' => 'provide_info']]],
            self::isBeingChecked($account) => ['status' => 'pending', 'status_details' => [['code' => 'requirements_pending_verification', 'resolution' => 'no_resolution']]],
            default => ['status' => 'active', 'status_details' => []],
        };
    }

    /**
     * What the owner still has to give.
     *
     * @return list<string>
     */
    private function needs(Record $account): array
    {
        $type = Tree::get($account->values, 'identity.entity_type');
        if ($type === null) {
            return ['identity.entity_type'];
        }
        $isPerson = $type === 'individual';
        $person = CorePersons::representativeOf($this->library, $account)->values ?? [];
        $needed = $isPerson ? ['identity.individual.given_name', 'identity.individual.surname'] : ['identity.business_details.registered_name'];
        if (Tree::get($account->values, 'identity.country') === 'US') {
            $needed = [...array_map(fn (string $part): string => ($isPerson ? 'identity.individual' : 'identity.business_details').".address.{$part}", self::ADDRESS), ...$needed];
        }

        return array_values(array_filter($needed, fn (string $path): bool => Tree::get(['identity' => ['individual' => $person] + Tree::map($account->values, 'identity')], $path) === null));
    }

    /** Test mode asked for a check in the US and in France, and not in Great Britain or by SEPA in Germany. */
    private static function isBeingChecked(Record $account): bool
    {
        $country = Tree::get($account->values, 'identity.country');

        return ! $account->is('is_checked') && $country !== 'GB' && Tree::get($account->values, 'identity.entity_type') !== null
            && ($country === 'US' || in_array('bank_accounts.local', self::wanted($account), true));
    }

    /**
     * @return list<array<string, mixed>> The entries of its requirements.
     */
    public function requirements(Record $account): array
    {
        $deadline = ['status' => 'past_due'];
        $wanted = array_values(array_filter(self::wanted($account), fn (string $name): bool => $this->status($account, $name)['status'] !== 'unsupported'));
        if ($wanted === []) {
            return [];
        }
        $all = array_fill_keys($this->needs($account), 'user') + (self::isBeingChecked($account) ? ['recipient.recipient_verification' => 'stripe'] : []);

        return array_map(fn (string $name, string $who): array => [
            'awaiting_action_from' => $who, 'description' => $name, 'errors' => [],
            'impact' => ['restricts_capabilities' => array_map(fn (string $capability): array => ['capability' => $capability, 'configuration' => 'recipient', 'deadline' => $deadline], $wanted)],
            'minimum_deadline' => $deadline, 'reference' => null, 'requested_reasons' => [['code' => 'routine_onboarding']],
        ], array_keys($all), $all);
    }
}
