<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * The people behind an account below /v2. The answers and errors come from Stripe test mode, checked on 2026-12-29.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/v2/core/persons
 */
final readonly class CorePersons
{
    public const KIND = 'v2.core.account_person';

    private const PATH = '/v2/core/accounts/{id}/persons';

    private const TOKENS = '/v2/core/accounts/{id}/person_tokens';

    public function __construct(private Library $library, private ThinEvents $events, private CoreAccounts $accounts, private AccountTokens $tokens) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET '.self::PATH => $this->list(...),
            'POST '.self::PATH => $this->create(...),
            'GET '.self::PATH.'/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id, string $person): Response {
                JsonInput::read($request, $version, 'GET '.self::PATH.'/{id}');

                return new Response(200, $this->find($this->accounts->find($id, $request), $person)->toArray($version));
            },
            'POST '.self::PATH.'/{id}' => $this->update(...),
            'DELETE '.self::PATH.'/{id}' => $this->delete(...),
            'POST '.self::TOKENS => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->tokens->create(
                $request, $version, 'POST '.self::TOKENS, AccountTokens::OF_PERSON, $id, fn (string $account): Record => $this->accounts->find($account, $request, true),
            ),
            'GET '.self::TOKENS.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id, string $token): Response => $this->tokens->retrieve($request, $version, 'GET '.self::TOKENS.'/{id}', AccountTokens::OF_PERSON, $token, $this->accounts->find($id, $request)->id),
        ];
    }

    private function list(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = JsonInput::read($request, $version, 'GET '.self::PATH);
        $account = $this->accounts->find($id, $request);

        return TokenPage::of(array_map(fn (Record $person): array => $person->toArray($version), array_reverse($this->library->records(self::KIND, $account->id))), $request, $given);
    }

    /** @link https://docs.stripe.com/api/v2/core/persons/create */
    private function create(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = $this->read($request, $version, 'POST '.self::PATH, $id);
        $account = $this->accounts->find($id, $request, true);
        $person = null;
        $this->accounts->follow($account, function () use ($account, $given, &$person): void {
            $person = $this->add($account, $given);
        });
        $this->tokens->use($request, 'person_token', AccountTokens::OF_PERSON);

        return new Response(200, $person instanceof Record ? $person->toArray($version) : []);
    }

    /** @param  array<array-key, mixed>  $given */
    private function add(Record $account, array $given): Record
    {
        $now = JsonInput::moment(Clock::now());
        $person = $this->library->add(new Record(self::KIND, Id::make('person'), $account->id, self::changed([
            'account' => $account->id, 'additional_addresses' => [], 'created' => $now, 'id_numbers' => [], 'metadata' => [], 'nationalities' => [], 'updated' => $now,
        ], $given)));
        $this->tell($person, 'created');
        $this->accounts->sharePerson($account, $person);

        return $person;
    }

    /** @link https://docs.stripe.com/api/v2/core/persons/update */
    private function update(RecordedRequest $request, ApiVersion $version, string $id, string $personId): Response
    {
        $given = Tree::merge($this->read($request, $version, 'POST '.self::PATH.'/{id}', $id), Tree::nulls($request->params));
        $account = $this->accounts->find($id, $request, true);
        $person = $this->find($account, $personId);
        $this->accounts->follow($account, fn () => $this->change($account, $person, $given));
        $this->tokens->use($request, 'person_token', AccountTokens::OF_PERSON);

        return new Response(200, $person->toArray($version));
    }

    /** @param  array<array-key, mixed>  $given */
    private function change(Record $account, Record $person, array $given): void
    {
        $person->values = ['updated' => JsonInput::moment(Clock::now())] + self::changed($person->values, $given);
        $this->tell($person, 'updated');
        $this->accounts->sharePerson($account, $person);
    }

    /** @link https://docs.stripe.com/api/v2/core/persons/delete */
    private function delete(RecordedRequest $request, ApiVersion $version, string $id, string $personId): Response
    {
        JsonInput::read($request, $version, 'DELETE '.self::PATH.'/{id}');
        $account = $this->accounts->find($id, $request, true);
        $person = $this->find($account, $personId);
        if ($person === $this->representative($account)) {
            throw StripeError::representativeNeeded();
        }
        $this->accounts->follow($account, fn () => $this->remove($account, $person));

        return new Response(200, ['id' => $person->id, 'object' => self::KIND, 'deleted' => true]);
    }

    private function remove(Record $account, Record $person): void
    {
        $this->library->forget($person);
        $this->tell($person, 'deleted');
        $this->accounts->sharePerson($account, $person, true);
    }

    /**
     * What a request to /v1 says about a person, who has another ID there. Checked in Stripe test mode on 2026-12-30.
     *
     * @param  Record  $other  The person of /v1.
     */
    public function share(Record $account, Record $other, bool $isGone): void
    {
        $person = array_values(array_filter($this->library->records(self::KIND, $account->id), fn (Record $one): bool => $one->text('id_in_v1') === $other->id))[0] ?? null;
        if ($isGone) {
            $person === null ? null : $this->remove($account, $person);

            return;
        }
        $country = Tree::get($account->values, 'identity.country');
        $given = SharedAccounts::personBelowV2($other->values, is_string($country) ? $country : null);
        $person === null ? $this->add($account, ['id_in_v1' => $other->id] + $given) : $this->change($account, $person, $given);
    }

    /**
     * The person whom an account of an individual stands for.
     *
     * @param  array<array-key, mixed>  $given
     */
    public function represent(Record $account, array $given): void
    {
        $person = $this->representative($account);
        $person === null ? $this->add($account, Tree::set($given, 'relationship.representative', true)) : $this->change($account, $person, $given);
    }

    public function representative(Record $account): ?Record
    {
        return self::representativeOf($this->library, $account);
    }

    public static function representativeOf(Library $library, Record $account): ?Record
    {
        foreach ($library->records(self::KIND, $account->id) as $person) {
            if (($person->map('relationship')['representative'] ?? null) === true) {
                return $person;
            }
        }

        return null;
    }

    public static function ensureEmail(mixed $email, string $param): void
    {
        if (is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw StripeError::toldBelowV2('email_invalid', 'Invalid email.', ['param' => $param]);
        }
    }

    /** Stripe never gives the number of a document back. */
    public static function withoutValue(mixed $number): mixed
    {
        return is_array($number) ? array_diff_key($number, ['value' => 1]) : $number;
    }

    /** @return array<array-key, mixed> */
    private function read(RecordedRequest $request, ApiVersion $version, string $endpoint, string $account): array
    {
        $given = $this->tokens->spend(JsonInput::read($request, $version, $endpoint), 'person_token', AccountTokens::OF_PERSON, $request, $account);
        self::ensureEmail($given['email'] ?? null, 'email');
        $known = $this->library->onAnyAccount(CoreAccounts::KIND, $account);
        $isBusiness = $known !== null && array_intersect(['merchant', 'recipient'], CoreAccounts::applied($known)) !== [];
        (new AccountDocuments($this->library))->ensureValid(Tree::map($given, 'documents'), 'documents', $known, $isBusiness);

        return $given;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<array-key, mixed>  $given
     * @return array<string, mixed>
     */
    private static function changed(array $values, array $given): array
    {
        if (is_array($given['id_numbers'] ?? null)) {
            $given['id_numbers'] = array_map(self::withoutValue(...), $given['id_numbers']);
        }
        if (array_key_exists('metadata', $given) && $given['metadata'] === null) {
            $values['metadata'] = [];
        }
        $new = Tree::merge($values, $given);
        $new['metadata'] = array_filter(Tree::map($new, 'metadata'), fn (mixed $value): bool => $value !== null);

        return Library::named($new);
    }

    private function tell(Record $person, string $what): void
    {
        $this->events->record(self::KIND.".{$what}", [
            'id' => $person->id, 'type' => self::KIND, 'url' => "/v2/core/accounts/{$person->account}/persons/{$person->id}",
        ], null, ['account_id' => $person->account], null, false);
    }

    private function find(Record $account, string $id): Record
    {
        return $this->library->record(self::KIND, $id, $account->id) ?? throw StripeError::unknownIdBelowV2();
    }
}
