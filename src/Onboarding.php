<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Pages\Html;
use JonoBuilds\StripeFake\Server\Upload;

/**
 * What the owner of a connected account gives Stripe on the page of an account link, whether /v1 or /v2 made the account.
 *
 * What they give is named as in /v1: business_type, business_profile, company, email and person, who is the representative.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/hosted-onboarding
 */
final readonly class Onboarding
{
    /** Stripe has found nothing wrong. */
    public const APPROVED = 'approved';

    /** Stripe wants to see an identity document. */
    public const ASKED = 'asked';

    /** Stripe has not decided yet. */
    public const CHECKING = 'checking';

    /** What /v2 calls the numbers that /v1 has under one name. */
    private const NUMBERS = ['GB' => ['company' => 'gb_crn', 'person' => 'gb_nino'], 'US' => ['company' => 'us_ein', 'person' => 'us_ssn']];

    /** What somebody can be in a company, next to its representative. */
    public const ROLES = ['owner', 'director', 'executive'];

    public function __construct(private Library $library, private Accounts $accounts, private CoreAccounts $belowV2, private Inside $inside, private Events $events) {}

    /** The account, unless your platform cannot use it any more. */
    public function account(string $id): ?Record
    {
        $belowV2 = $this->library->onAnyAccount(CoreAccounts::KIND, $id);

        return $belowV2 === null ? $this->library->onAnyAccount('account', $id) : ($belowV2->is('closed') ? null : $belowV2);
    }

    /** Whether the platform rejected the account, so that nothing more is asked. */
    public function isRejected(string $id): bool
    {
        return $this->library->onAnyAccount('account', $id)?->text('is_rejected') !== null;
    }

    /** Whether the account only gets payouts. Stripe asks such an account for no documents here. */
    public function isOnlyPaid(Record $account): bool
    {
        return $account->kind === CoreAccounts::KIND && PayoutCapabilities::isWanted($account);
    }

    /** Whether the owner has sent everything before, so that they are only asked for what Stripe needs since. */
    public function isSubmitted(Record $account): bool
    {
        return $this->isOnlyPaid($account) ? $account->is('is_checked') : $this->library->onAnyAccount('account', $account->id)?->is('details_submitted') === true;
    }

    /** @return list<string> What Stripe still needs, as /v1 names it. */
    public function due(Record $account): array
    {
        if ($this->isOnlyPaid($account)) {
            return $this->belowV2->neededForPayouts($account);
        }

        return Tree::words($this->library->onAnyAccount('account', $account->id)->values ?? [], 'requirements.currently_due');
    }

    /** @return array<string, mixed> What Stripe knows already. */
    public function known(Record $account): array
    {
        return $account->kind === CoreAccounts::KIND ? $this->belowV2->given($account) : $this->accounts->given($account);
    }

    /**
     * What the owner filled in before they left the page to go on later.
     *
     * @param  array<string, mixed>  $given
     */
    public function save(Record $account, array $given): void
    {
        $this->give($account, $given, false);
    }

    /**
     * The owner has sent everything, and Stripe looks at it.
     *
     * @param  array<string, mixed>  $given
     * @param  string  $result  One of the constants above.
     */
    public function submit(Record $account, array $given, string $result): void
    {
        $this->give($account, $given, true);
        if ($result === self::APPROVED) {
            (new ConnectedAccount($this->accounts, $account->id))->finishesOnboarding();
        } elseif ($result === self::ASKED && ! $this->isOnlyPaid($account)) {
            $known = $this->known($account);
            $who = ($known['business_type'] ?? 'individual') === 'individual' ? 'individual' : Tree::get($known, 'person.id');
            (new ConnectedAccount($this->accounts, $account->id))->needsInformation((is_string($who) ? $who : 'representative').'.verification.document');
        }
    }

    /**
     * Whether the owner says in which country they are: the platform made the account without one.
     *
     * @link https://docs.stripe.com/api/accounts/create#create_account-country
     */
    public function choosesCountry(Record $account): bool
    {
        return ! $this->isSubmitted($account) && ($account->kind === CoreAccounts::KIND ? Tree::get($account->values, 'identity.country') === null : $account->is('has_no_country'));
    }

    public function move(Record $account, string $country): void
    {
        if ($account->kind === CoreAccounts::KIND) {
            $this->belowV2->give($account, ['country' => $country], false);
        }
        $known = $this->library->onAnyAccount('account', $account->id);
        if ($known !== null) {
            $this->accounts->move($known, $country);
        }
    }

    /** Whether an account has a list of bank accounts in /v1. */
    public function hasBanks(Record $account): bool
    {
        return ! $this->isOnlyPaid($account) && $this->library->onAnyAccount('account', $account->id) !== null;
    }

    /** @return list<string> Such as "STRIPE TEST BANK, ending in 6789". */
    public function banks(Record $account): array
    {
        return array_values(array_map(fn (Record $bank): string => $bank->text('bank_name').', ending in '.$bank->text('last4').($bank->is('default_for_currency') ? ', gets your payouts' : ''), $this->library->records('bank_account', $account->id)));
    }

    /** @param  array<string, string>  $details  As in the bank_account of /v1. */
    public function addBank(Record $account, array $details): void
    {
        $this->inside->call('POST /v1/accounts/{id}/external_accounts', [
            'external_account' => ['object' => 'bank_account', 'currency' => $this->library->onAnyAccount('account', $account->id)?->text('default_currency')] + $details, 'default_for_currency' => 'true',
        ], null, $this->events->version(), $account->id);
    }

    /**
     * Something that Stripe asks for and that has no field of its own, such as the number of an identity card. A file becomes a document.
     *
     * @param  string  $name  As in the requirements, such as "individual.id_number".
     * @return bool Whether the account can keep it.
     */
    public function keep(Record $account, string $name, string|Upload $answer): bool
    {
        if ($answer instanceof Upload) {
            $answer = $this->inside->make('POST /v1/files', ['purpose' => 'identity_document', 'file' => $answer], $account->id, $this->events->version());
            $name = preg_match('/\.(front|back)$/', $name) === 1 ? $name : "{$name}.front";
        }
        [$who, $what] = explode('.', $name, 2) + [1 => ''];
        $value = preg_match('/^dob\.(day|month|year)$/', $what) === 1 ? (int) $answer : $answer;
        $person = in_array($who, ['individual', 'representative'], true) ? Tree::get($this->known($account), 'person.id') : $who;
        if (is_string($person) && str_starts_with($person, 'person_')) {
            return $this->tellOfPerson($account, $person, $what, $value);
        }
        if ($account->kind === CoreAccounts::KIND) {
            $type = self::NUMBERS[Html::text($this->known($account), 'country')]['company'] ?? null;
            if ($name !== 'company.tax_id' || $type === null) {
                return false;
            }
            $this->belowV2->give($account, ['company' => ['id_numbers' => [['type' => $type]]]], false);

            return true;
        }
        $this->accounts->give($account, fn () => $this->accounts->fill($account, Library::named(Tree::set([], $name, $value))), false);

        return true;
    }

    private function tellOfPerson(Record $account, string $id, string $what, int|string $value): bool
    {
        $isBelowV2 = $account->kind === CoreAccounts::KIND;
        $person = $this->library->record($isBelowV2 ? CorePersons::KIND : 'person', $id, $account->id);
        if ($person === null) {
            return false;
        }
        if (! $isBelowV2) {
            $this->accounts->tellOfPerson($person, Tree::set([], $what, $value));

            return true;
        }
        $type = self::NUMBERS[Html::text($this->known($account), 'country')]['person'] ?? null;
        if ($what === 'id_number' && $type !== null) {
            $person->values['id_numbers'] = [['type' => $type]];

            return true;
        }
        if (preg_match('/^verification\.document\.(front|back)$/', $what, $side) !== 1) {
            return false;
        }
        $person->values['documents'] = Tree::merge($person->map('documents'), ['primary_verification' => ['type' => 'front_back', 'front_back' => [$side[1] => $value]]]);

        return true;
    }

    /**
     * Everybody but the representative, whom the page asks for anyway.
     *
     * @return array<string, array{name: string, roles: list<string>}> By ID.
     */
    public function people(Record $account): array
    {
        $isBelowV2 = $account->kind === CoreAccounts::KIND;
        $people = [];
        foreach ($this->library->records($isBelowV2 ? CorePersons::KIND : 'person', $account->id) as $person) {
            $roles = $person->map('relationship');
            if (($roles['representative'] ?? null) !== true) {
                $people[$person->id] = [
                    'name' => trim($person->text($isBelowV2 ? 'given_name' : 'first_name').' '.$person->text($isBelowV2 ? 'surname' : 'last_name')),
                    'roles' => array_values(array_filter(self::ROLES, fn (string $role): bool => ($roles[$role] ?? null) === true)),
                ];
            }
        }

        return $people;
    }

    /** @param  list<string>  $roles */
    public function addPerson(Record $account, string $first, string $last, string $email, array $roles, ?float $share): void
    {
        $relationship = array_fill_keys($roles, $account->kind === CoreAccounts::KIND ? true : 'true') + ($share === null ? [] : ['percent_ownership' => (string) $share]);
        if ($account->kind === CoreAccounts::KIND) {
            $this->inside->call('POST /v2/core/accounts/{id}/persons', ['given_name' => $first, 'surname' => $last, 'email' => $email, 'relationship' => $relationship], null, $this->events->version(), $account->id);
        } else {
            $this->inside->call('POST /v1/accounts/{id}/persons', ['first_name' => $first, 'last_name' => $last, 'email' => $email, 'relationship' => $relationship], null, $this->events->version(), $account->id);
        }
    }

    public function removePerson(Record $account, string $id): void
    {
        if (isset($this->people($account)[$id])) {
            $path = ($account->kind === CoreAccounts::KIND ? '/v2/core/accounts/' : '/v1/accounts/').'{id}/persons/{id}';
            $this->inside->call("DELETE {$path}", [], null, $this->events->version(), $account->id, $id);
        }
    }

    /** @param  array<string, mixed>  $given */
    private function give(Record $account, array $given, bool $isEverything): void
    {
        if ($account->kind === CoreAccounts::KIND) {
            $this->belowV2->give($account, $given, $isEverything);
        } else {
            $this->accounts->give($account, fn () => $this->accounts->fill($account, $given), $isEverything);
        }
    }
}
