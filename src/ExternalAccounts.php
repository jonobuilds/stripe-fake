<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * The bank accounts and debit cards that connected accounts are paid out to.
 *
 * Bank accounts were compared with Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/external_accounts
 */
final readonly class ExternalAccounts implements Endpoints
{
    private const PATH = '/v1/accounts/{id}/external_accounts';

    /** Countries whose banks take Instant Payouts. */
    private const WITH_INSTANT = ['AE', 'AT', 'AU', 'BE', 'CA', 'CY', 'DE', 'EE', 'ES', 'FI', 'FR', 'GB', 'GR', 'HR', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'MY', 'NL', 'NO', 'NZ', 'PT', 'SG', 'SI', 'SK', 'US'];

    /** Test tokens for bank accounts. https://docs.stripe.com/connect/testing */
    private const TOKENS = [
        'btok_us', 'btok_us_verified', 'btok_us_verified_noAccount', 'btok_us_verified_accountClosed', 'btok_us_verified_insufficientFunds',
        'btok_us_verified_debitNotAuthorized', 'btok_us_verified_invalidCurrency', 'btok_gb',
    ];

    /** What Stripe wants to know about a bank account. Checked in Stripe test mode on 2026-12-30. */
    public const NEEDS_NOTHING = [
        'future_requirements' => ['currently_due' => [], 'errors' => [], 'past_due' => [], 'pending_verification' => []],
        'requirements' => ['currently_due' => [], 'errors' => [], 'past_due' => [], 'pending_verification' => []],
    ];

    /** What an update can change. */
    private const CHANGES = [
        'bank_account' => ['account_holder_name', 'account_holder_type', 'account_type', 'default_for_currency', 'metadata'],
        'card' => ['address_city', 'address_country', 'address_line1', 'address_line2', 'address_state', 'address_zip', 'default_for_currency', 'exp_month', 'exp_year', 'metadata', 'name'],
    ];

    public function __construct(private Library $library, private Events $events, private Accounts $accounts)
    {
        $library->shelve('external_account', fn (?string $account): array => self::listed($library, $account));
    }

    /**
     * As the list has them from its end: the default ones first, and then the newest. Checked in Stripe test mode on 2026-12-30.
     *
     * @return array<string, Record>
     */
    public static function listed(Library $library, ?string $account): array
    {
        $all = self::all($library, $account);

        return array_filter($all, fn (Record $one): bool => ! $one->is('default_for_currency')) + $all;
    }

    /** @return array<string, Record> The bank accounts and debit cards of an account, oldest first. */
    public static function all(Library $library, ?string $account): array
    {
        $all = $library->records('bank_account', $account) + $library->records('card', $account);
        uasort($all, fn (Record $one, Record $other): int => $one->madeAt <=> $other->madeAt);

        return $all;
    }

    public static function one(Library $library, string $id, ?string $account): ?Record
    {
        return $library->record('bank_account', $id, $account) ?? $library->record('card', $id, $account);
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'POST '.self::PATH => $this->create(...),
            'GET '.self::PATH => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => (new Lists($this->library))->list(
                $request, $version, 'GET '.self::PATH, 'external_account', ['object' => 'object'], owner: $this->accounts->find($id, $request)->id,
            ),
            'GET '.self::PATH.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id, string $bank): Response => new Response(200, $this->find($id, $bank, $request)->toArray($version)),
            'POST '.self::PATH.'/{id}' => $this->update(...),
            'DELETE '.self::PATH.'/{id}' => $this->delete(...),
        ];
    }

    /** @link https://docs.stripe.com/api/external_account_bank_accounts/create */
    private function create(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $details = $request->params['external_account'] ?? $request->params['bank_account'] ?? throw StripeError::missingParameter('external_account');
        $given = Input::read($request->without('external_account')->without('bank_account'), $version, 'POST '.self::PATH);
        $account = $this->accounts->find($id, $request);
        $bank = null;
        $this->accounts->around($account, function () use ($account, $details, $request, $given, &$bank): void {
            $bank = $this->add($account, $details, $request, ($given['default_for_currency'] ?? false) === true, is_array($given['metadata'] ?? null) ? $given['metadata'] : []);
        });
        $this->accounts->refresh($account);

        return new Response(200, $bank instanceof Record ? $bank->toArray($version) : []);
    }

    /**
     * The first one of a currency is the one that payouts in it go to.
     *
     * @param  mixed  $details  A test token, or the details of a bank account.
     * @param  array<array-key, mixed>  $metadata
     */
    public function add(Record $account, mixed $details, RecordedRequest $request, bool $isDefault, array $metadata = []): Record
    {
        $values = match (true) {
            is_string($details) => $this->ofToken($details, $account),
            is_array($details) => self::ofDetails($details, $request),
            default => throw StripeError::missingParameter('external_account'),
        };
        $others = array_filter(self::all($this->library, $account->id), fn (Record $other): bool => $other->text('currency') === $values['currency']);
        $isDefault = $isDefault || $others === [];
        foreach ($isDefault ? $others : [] as $other) {
            $other->values['default_for_currency'] = false;
        }
        [$kind, $prefix] = isset($values['brand']) ? ['card', 'card'] : ['bank_account', 'ba'];
        $bank = $this->library->add(new Record($kind, Id::make($prefix), $account->id, [
            'available_payout_methods' => $kind === 'bank_account' ? self::methodsOf((string) (is_string($values['country'] ?? null) ? $values['country'] : '')) : ['standard'],
            ...$values,
            'account' => $account->id,
            'default_for_currency' => $isDefault,
            'metadata' => Metadata::merge([], $metadata),
        ] + ($kind === 'bank_account' ? self::NEEDS_NOTHING : [])));
        $this->events->record('account.external_account.created', $bank);

        return $bank;
    }

    /** "providing an external account sets it as the new default external account for its currency, and deletes the old default" */
    public function replaceDefault(Record $account, mixed $details, RecordedRequest $request): void
    {
        $old = self::all($this->library, $account->id);
        $new = $this->add($account, $details, $request, false);
        foreach ($old as $bank) {
            if ($bank->is('default_for_currency') && $bank->text('currency') === $new->text('currency')) {
                $this->remove($bank);
                $new->values['default_for_currency'] = true;
            }
        }
    }

    /** @link https://docs.stripe.com/api/external_account_bank_accounts/update */
    private function update(RecordedRequest $request, ApiVersion $version, string $id, string $bankId): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}');
        $bank = $this->find($id, $bankId, $request);
        foreach (array_keys($given) as $name) {
            in_array($name, self::CHANGES[$bank->kind], true) || throw StripeError::unknownParameter($name); // Checked in Stripe test mode on 2026-12-30.
        }
        if (($given['default_for_currency'] ?? null) === false && $bank->is('default_for_currency')) {
            throw StripeError::rule('Make another external account the default for this currency instead.', 'default_for_currency');
        }
        $before = clone $bank;
        $bank->values = $bank->kind === 'card' ? PayoutCards::change($bank, $given) : Input::merge($bank->values, $given);
        foreach ($bank->is('default_for_currency') ? self::all($this->library, $bank->account) : [] as $other) {
            if ($other !== $bank && $other->text('currency') === $bank->text('currency')) {
                $other->values['default_for_currency'] = false;
            }
        }
        $this->events->changed('account.external_account.updated', $before, $bank);

        return new Response(200, $bank->toArray($version));
    }

    /** @link https://docs.stripe.com/api/external_account_bank_accounts/delete */
    private function delete(RecordedRequest $request, ApiVersion $version, string $id, string $bankId): Response
    {
        Input::read($request, $version, 'DELETE '.self::PATH.'/{id}');
        $account = $this->accounts->find($id, $request);
        $bank = $this->find($id, $bankId, $request);
        $others = array_filter(self::all($this->library, $account->id), fn (Record $other): bool => $other !== $bank && $other->text('currency') === $bank->text('currency'));
        if ($bank->is('default_for_currency') && ($others !== [] || $bank->text('currency') === $account->text('default_currency'))) {
            throw StripeError::rule('This is the default external account for its currency. Make another one the default before you delete it.');
        }
        $this->accounts->around($account, fn () => $this->remove($bank));
        $this->accounts->refresh($account);
        $gone = clone $bank;
        $gone->isDeleted = true;

        return new Response(200, $gone->toArray($version));
    }

    private function remove(Record $bank): void
    {
        $this->events->record('account.external_account.deleted', $bank);
        $this->library->forget($bank);
    }

    private function find(string $account, string $id, RecordedRequest $request): Record
    {
        return self::one($this->library, $id, $this->accounts->find($account, $request)->id) ?? throw StripeError::noSuch(404, 'external account', $id, 'id');
    }

    /** @return array<string, mixed> */
    private function ofToken(string $token, Record $account): array
    {
        $made = $this->library->onAnyAccount('token', $token);
        if ($made !== null && $made->map('bank_account') !== []) {
            if ($made->is('used')) {
                throw StripeError::rule("The token {$token} was used before, and works only once.", 'external_account', 'token_already_used');
            }
            $made->values['used'] = true;

            return array_diff_key(Library::named($made->map('bank_account')), ['id' => 1, 'object' => 1]);
        }
        if (! in_array($token, self::TOKENS, true)) {
            return PayoutCards::ofToken($token, $account) ?? throw StripeError::noSuch(400, 'token', $token, 'external_account');
        }

        return self::ofTestToken($token);
    }

    public static function isTestToken(string $token): bool
    {
        return in_array($token, self::TOKENS, true);
    }

    /** @return array<string, mixed> */
    public static function ofTestToken(string $token): array
    {
        // Checked in Stripe test mode on 2026-12-29, and what a payout to it comes back with on 2026-12-30.
        $failure = [
            'noAccount' => ['no_account', '1116'], 'accountClosed' => ['account_closed', '1113'], 'insufficientFunds' => ['insufficient_funds', '2227'],
            'debitNotAuthorized' => ['debit_not_authorized', '3335'], 'invalidCurrency' => ['invalid_currency', '4440'],
        ][substr($token, strlen('btok_us_verified_'))] ?? null;

        return ($failure === null ? [] : ['_failure' => $failure[0], 'last4' => $failure[1]]) + match (true) {
            $token === 'btok_gb' => ['available_payout_methods' => ['standard', 'instant'], 'last4' => '5432', 'routing_number' => '10-88-00', 'status' => 'new'] + self::testBank('GB', 'gbp'),
            str_starts_with($token, 'btok_us_verified') => ['available_payout_methods' => ['standard', 'instant']] + self::testBank(), // On 2026-12-30.
            default => self::testBank(),
        };
    }

    /**
     * Checked in Stripe test mode on 2026-12-31 for the United States. The other countries come from Stripe's documentation.
     *
     * @link https://docs.stripe.com/payouts/instant-payouts
     *
     * @return list<string>
     */
    public static function methodsOf(string $country): array
    {
        return in_array($country, self::WITH_INSTANT, true) ? ['standard', 'instant'] : ['standard'];
    }

    /**
     * What Stripe test mode gives for its token btok_us_verified. Checked on 2026-12-28.
     *
     * @return array<string, mixed>
     */
    public static function testBank(string $country = 'US', string $currency = 'usd'): array
    {
        return [
            'account_holder_name' => 'Jenny Rosen',
            'account_holder_type' => 'individual',
            'bank_name' => 'STRIPE TEST BANK',
            'country' => $country,
            'currency' => $currency,
            'fingerprint' => self::fingerprint('110000000 000123456789'),
            'last4' => '6789',
            'routing_number' => '110000000',
            'status' => 'verified',
        ];
    }

    /**
     * @param  array<array-key, mixed>  $details
     * @param  string  $of  The parameter that they are in.
     * @return array<string, mixed>
     */
    public static function ofDetails(array $details, RecordedRequest $request, string $of = 'external_account'): array
    {
        $text = fn (string $name): ?string => is_string($details[$name] ?? null) && $details[$name] !== '' ? $details[$name] : null;
        if (($text('object') ?? 'bank_account') !== 'bank_account') {
            throw UnsupportedRequest::detail($request->method, $request->path, 'the number of a card as an external account (use a test token, such as tok_visa_debit)');
        }
        foreach (['country', 'currency', 'account_number'] as $name) {
            $text($name) ?? throw StripeError::missingParameter("{$of}[{$name}]");
        }

        return [
            'account_holder_name' => $text('account_holder_name'),
            'account_holder_type' => $text('account_holder_type'),
            'account_type' => $text('account_type'),
            'bank_name' => 'STRIPE TEST BANK',
            'country' => $text('country'),
            'currency' => strtolower((string) $text('currency')),
            'fingerprint' => self::fingerprint($text('routing_number').' '.$text('account_number')),
            'last4' => substr((string) $text('account_number'), -4),
            'routing_number' => $text('routing_number'),
            'status' => 'new',
        ];
    }

    /** The same for the same bank account, as with Stripe. */
    public static function fingerprint(string $number): string
    {
        return substr(hash('sha256', $number), 0, 16);
    }
}
