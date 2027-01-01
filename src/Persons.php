<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * The people behind a connected account, such as its owners and the one who represents it.
 *
 * Compared with Stripe test mode on 2026-12-30, for the owners of accounts in the United States and Great Britain.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/persons
 */
final readonly class Persons implements Endpoints
{
    private const PATH = '/v1/accounts/{id}/persons';

    /** Stripe never gives these back, and only says that it has them. */
    private const SECRET = ['id_number' => 'id_number_provided', 'id_number_secondary' => 'id_number_secondary_provided', 'ssn_last_4' => 'ssn_last_4_provided'];

    private const NOT_NEEDED = 'This person does not need to be verified to enable account capabilities';

    private const NOTHING_NEEDED = ['alternatives' => [], 'currently_due' => [], 'errors' => [], 'eventually_due' => [], 'past_due' => [], 'pending_verification' => []];

    public function __construct(private Library $library, private Events $events, private Accounts $accounts, private IdentityDocuments $documents) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'POST '.self::PATH => $this->create(...),
            'GET '.self::PATH => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => (new Lists($this->library))->list(
                $request, $version, 'GET '.self::PATH, 'person', ['relationship' => 'relationship'], owner: $this->accounts->find($id, $request)->id,
            ),
            'GET '.self::PATH.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id, string $person): Response => new Response(200, $this->find($id, $person, $request)->toArray($version)),
            'POST '.self::PATH.'/{id}' => $this->update(...),
            'DELETE '.self::PATH.'/{id}' => $this->delete(...),
        ];
    }

    /** @link https://docs.stripe.com/api/persons/create */
    private function create(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = $this->read($request, $version, 'POST '.self::PATH);
        $account = $this->accounts->find($id, $request);
        $this->ensurePossible($account, $given);
        $given = $this->documents->place($account, $given, '', $request);
        $person = null;
        $this->accounts->around($account, function () use ($account, $given, &$person): void {
            $person = $this->add($account, $given);
            $this->accounts->refresh($account);
        });

        return new Response(200, $person instanceof Record ? $person->toArray($version) : []);
    }

    /** @param  array<array-key, mixed>  $given */
    private function add(Record $account, array $given): Record
    {
        $person = $this->library->add(new Record('person', Id::make('person'), $account->id, $this->changed([
            'account' => $account->id,
            'additional_tos_acceptances' => ['account' => ['date' => null, 'ip' => null, 'user_agent' => null]],
            'address' => AccountDefaults::address((string) $account->text('country')),
            'dob' => ['day' => null, 'month' => null, 'year' => null],
            'future_requirements' => self::NOTHING_NEEDED,
            'id_number_provided' => false,
            'metadata' => [],
            'relationship' => ['authorizer' => false, 'director' => false, 'executive' => false, 'legal_guardian' => false, 'owner' => false, 'percent_ownership' => null, 'representative' => false, 'title' => null],
            'requirements' => self::NOTHING_NEEDED,
            'ssn_last_4_provided' => false,
            'verification' => ['additional_document' => ['back' => null], 'details' => null, 'details_code' => null, 'document' => ['back' => null], 'status' => 'unverified'],
        ], $given, (string) $account->text('country'))));
        $this->events->record('person.created', $person);
        $this->tell($person);

        return $person;
    }

    /**
     * The person whom an account of an individual stands for. It is the "individual" of the account.
     *
     * @param  array<array-key, mixed>  $given
     */
    public function represent(Record $account, array $given): Record
    {
        $person = $this->representative($account);
        if ($person === null) {
            return $this->add($account, $given + ['relationship' => ['representative' => true]]);
        }
        $this->change($person, $given);

        return $person;
    }

    /**
     * What Stripe needs to know of each of them, out of what it needs for the account.
     *
     * @param  array<string, mixed>  $requirements
     * @param  bool|null  $isChecked  Whether Stripe has looked at them, or null when a test says it.
     */
    public function ask(Record $account, array $requirements, ?bool $isChecked): void
    {
        foreach ($this->library->records('person', $account->id) as $person) {
            $isAlone = $account->text('business_type') === 'individual' && ($person->map('relationship')['representative'] ?? null) === true;
            $start = ($isAlone ? 'individual' : $person->id).'.';
            $own = fn (string $list): array => array_values(array_map(
                fn (string $name): string => substr($name, strlen($start)),
                array_filter(Tree::words($requirements, $list), fn (string $name): bool => str_starts_with($name, $start)),
            ));
            $person->values['requirements'] = array_map($own, array_combine($lists = ['currently_due', 'eventually_due', 'past_due', 'pending_verification'], $lists)) + self::NOTHING_NEEDED;
            $roles = array_filter(array_diff_key($person->map('relationship'), ['percent_ownership' => 1, 'title' => 1]), fn (mixed $one): bool => $one === true);
            if ($isChecked !== null && $roles === [] && ! $isAlone && Tree::get($person->values, 'verification.status') === 'unverified') { // Checked in Stripe test mode on 2027-01-01.
                $person->values = Library::named(Tree::set($person->values, 'verification.details', self::NOT_NEEDED));
            } elseif ($isChecked !== null && $person->values['requirements']['eventually_due'] === [] && Tree::get($person->values, 'verification.status') !== 'verified') {
                $person->values = Library::named(Tree::set($person->values, 'verification.status', $isChecked ? 'verified' : 'pending'));
                $person->values = Tree::get($person->values, 'verification.details') === self::NOT_NEEDED ? Library::named(Tree::set($person->values, 'verification.details', null)) : $person->values;
                $person->values['id_number_provided'] = $person->is('id_number_provided') || ($isChecked && $person->is('ssn_last_4_provided')); // Stripe finds the whole number.
            }
        }
    }

    /** @param  array<array-key, mixed>  $given */
    public function change(Record $person, array $given): void
    {
        $before = clone $person;
        $person->values = $this->changed($person->values, $given, $this->accounts->countryOf($person->account));
        $this->events->changed('person.updated', $before, $person);
        $this->tell($person);
    }

    private function tell(Record $person, bool $isGone = false): void
    {
        if ($this->accounts->sharePerson !== null) {
            ($this->accounts->sharePerson)($person, $isGone);
        }
    }

    /**
     * What a request below /v2 says about a person. Checked in Stripe test mode on 2026-12-30.
     *
     * @param  Record  $other  The person below /v2.
     */
    public function share(Record $account, Record $other, bool $isGone): void
    {
        $id = $other->text('id_in_v1');
        $person = $id === null ? null : $this->library->record('person', $id, $account->id);
        $given = SharedAccounts::personInV1($other->values);
        if ($isGone) {
            $person === null ? null : $this->remove($person);
        } elseif ($person === null) {
            $person = $this->add($account, array_diff_key($given, ['id_number_provided' => 1, 'ssn_last_4_provided' => 1]));
            $person->values = array_intersect_key($given, ['id_number_provided' => 1, 'ssn_last_4_provided' => 1]) + $person->values;
            $other->values['id_in_v1'] = $person->id;
        } else {
            $this->change($person, $given);
        }
    }

    private function remove(Record $person): void
    {
        $this->events->record('person.deleted', $person);
        $this->library->forget($person);
        $this->tell($person, true);
    }

    public function representative(Record $account): ?Record
    {
        foreach ($this->library->records('person', $account->id) as $person) {
            if (($person->map('relationship')['representative'] ?? null) === true) {
                return $person;
            }
        }

        return null;
    }

    /**
     * What a request about a person cannot say. Checked in Stripe test mode on 2027-01-01.
     *
     * @param  array<string, mixed>  $given
     */
    private function ensurePossible(Record $account, array $given, ?Record $person = null): void
    {
        AccountRules::ensureJapanese($given);
        $agreed = Tree::map($given, 'additional_tos_acceptances.account');
        foreach (array_filter($agreed, fn (mixed $one): bool => $one !== null) === [] ? [] : ['date', 'ip'] as $name) {
            if (! isset($agreed[$name]) && Tree::get($person->values ?? [], "additional_tos_acceptances.account.{$name}") === null) {
                throw StripeError::missingParameter("additional_tos_acceptances[account][{$name}]");
            }
        }
        if ($person !== null && array_key_exists('dob', $given) && ! is_array($given['dob'])) {
            throw StripeError::refusedValue('Unsetting the `dob` parameter is not supported.', 'dob');
        }
        if (isset($given['id_number_secondary']) && $account->text('country') === 'US') {
            throw StripeError::refusedValue('Unexpected id_number_secondary for US.', 'id_number_secondary');
        }
        if (in_array('other_pacific_islander', Tree::map($given, 'us_cfpb_data.race_details.race'), true) && Tree::get($given, 'us_cfpb_data.race_details.race_other') === null) {
            throw StripeError::refusedValue('Race must be provided in `us_cfpb_data.race_details.race_other` if `other_pacific_islander` was specified.', 'race_other');
        }
        if (Tree::get($given, 'relationship.authorizer') === true && $account->text('country') === 'US' && ! in_array($account->text('business_type'), [null, 'government_entity'], true)) {
            throw StripeError::rule('The authorizer role is not supported for an account with your business type. The following business types are supported in your country: government_entity, public_corporation.');
        }
        $first = $this->representative($account);
        if (Tree::get($given, 'relationship.representative') === true && $first !== null && $first->id !== $person?->id) {
            throw StripeError::refusedValue("An account can only have one representative. To change the representative's information, update the existing representative ({$first->id}).", 'relationship[representative]');
        }
        if (Tree::get($given, 'relationship.legal_guardian') === true && $first === null) {
            throw StripeError::rule('A legal guardian may not be added to the account without an existing representative.');
        }
    }

    /** @link https://docs.stripe.com/api/persons/update */
    private function update(RecordedRequest $request, ApiVersion $version, string $id, string $personId): Response
    {
        $given = $this->read($request, $version, 'POST '.self::PATH.'/{id}');
        $person = $this->find($id, $personId, $request);
        $account = $this->accounts->find($id, $request);
        $this->ensurePossible($account, $given, $person);
        $given = $this->documents->place($account, $given, '', $request, $person);
        $this->accounts->around($account, function () use ($account, $person, $given): void {
            $this->change($person, $given);
            $this->accounts->refresh($account);
        });

        return new Response(200, $person->toArray($version));
    }

    /** @link https://docs.stripe.com/api/persons/delete */
    private function delete(RecordedRequest $request, ApiVersion $version, string $id, string $personId): Response
    {
        Input::read($request, $version, 'DELETE '.self::PATH.'/{id}');
        $person = $this->find($id, $personId, $request);
        $account = $this->accounts->find($id, $request);
        $this->accounts->around($account, function () use ($account, $person): void {
            $this->remove($person);
            $this->accounts->refresh($account);
        });
        $gone = clone $person;
        $gone->isDeleted = true;

        return new Response(200, $gone->toArray($version));
    }

    /** @return array<string, mixed> */
    private function read(RecordedRequest $request, ApiVersion $version, string $endpoint): array
    {
        $given = Input::read($request, $version, $endpoint);

        return DetailTokens::spend($this->library, 'person', $given, $request);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<array-key, mixed>  $given
     * @return array<string, mixed>
     */
    private function changed(array $values, array $given, string $country): array
    {
        if (isset($given['id_number']) && $country === 'US') { // The last four of it are those that Stripe asks for first. Checked in Stripe test mode on 2027-01-01.
            $values['ssn_last_4_provided'] = true;
        }
        if (isset($given['phone'])) {
            $given['phone'] = AccountDefaults::phone($given['phone'], 'phone', $country);
        }
        foreach (self::SECRET as $name => $shown) {
            if (isset($given[$name])) {
                $values[$shown] = true;
            }
            unset($given[$name]);
        }

        $verification = Tree::map($given, 'verification');
        if ($verification !== []) {
            $given['verification'] = IdentityDocuments::merge(is_array($values['verification'] ?? null) ? $values['verification'] : [], $verification);
            if (Tree::get($verification, 'document.front') !== null || Tree::get($verification, 'additional_document.front') !== null) {
                $given['verification'] = ['status' => 'pending', 'details' => null, 'details_code' => null] + $given['verification']; // Until connectedAccount() says what Stripe finds.
            }
        }

        return Input::merge($values, Library::named($given));
    }

    /**
     * What Stripe says about a person whose document it has looked at.
     *
     * @param  array{string, string}|null  $problem  The code and the words, or null when nothing is wrong.
     */
    public function judge(Record $person, ?array $problem): void
    {
        $this->change($person, ['verification' => $problem === null
            ? ['status' => 'verified']
            : ['status' => 'unverified', 'document' => ['details' => $problem[1], 'details_code' => $problem[0]]]]);
    }

    /** @return array<string, Record> Those of whom Stripe has a document that it has not looked at. */
    public function waiting(Record $account): array
    {
        return array_filter($this->library->records('person', $account->id), fn (Record $person): bool => Tree::get($person->values, 'verification.status') === 'pending');
    }

    private function find(string $account, string $id, RecordedRequest $request): Record
    {
        return $this->library->record('person', $id, $this->accounts->find($account, $request)->id) ?? throw StripeError::noSuch(404, 'person', $id, 'person');
    }
}
