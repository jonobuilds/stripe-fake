<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * Connected accounts, what they can do, and the pages where their owners give Stripe information.
 *
 * Follows Stripe's documentation, except where a source below says that it was checked in Stripe test mode, where only accounts below /v2 can be made.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/accounts
 */
final class Accounts implements Endpoints
{
    private const PATH = '/v1/accounts';

    /** The application of your platform, which made what your platform does on a connected account. */
    public const APPLICATION = 'ca_StripeFake';

    /** @link https://docs.stripe.com/connect/migrate-to-controller-properties */
    private const CONTROLLERS = [
        'standard' => ['fees' => ['payer' => 'account'], 'losses' => ['payments' => 'stripe'], 'requirement_collection' => 'stripe', 'stripe_dashboard' => ['type' => 'full']],
        'express' => ['fees' => ['payer' => 'application_express'], 'losses' => ['payments' => 'application'], 'requirement_collection' => 'stripe', 'stripe_dashboard' => ['type' => 'express']],
        'custom' => ['fees' => ['payer' => 'application_custom'], 'losses' => ['payments' => 'application'], 'requirement_collection' => 'application', 'stripe_dashboard' => ['type' => 'none']],
    ];

    /** What Stripe asks a new account for in the example on its API page. The real list depends on the country and the capabilities. */
    private const NEEDED = [
        'business_profile.mcc', 'business_profile.url', 'business_type', 'external_account',
        'representative.first_name', 'representative.last_name', 'tos_acceptance.date', 'tos_acceptance.ip',
    ];

    private const NOTHING_NEEDED = [
        'alternatives' => [], 'current_deadline' => null, 'currently_due' => [], 'disabled_reason' => null,
        'errors' => [], 'eventually_due' => [], 'past_due' => [], 'pending_verification' => [],
    ];

    /** @var array<string, string>|null */
    private static ?array $currencies = null;

    /** @var (Closure(Record, Closure(): void): void)|null */
    private ?Closure $around = null;

    /** @var (Closure(Record): (list<string>|null))|null */
    private ?Closure $needs = null;

    /** @var (Closure(Record): void)|null */
    private ?Closure $gone = null;

    /** @var (Closure(Record, bool): void)|null Makes an account of /v1 one below /v2 too. */
    private ?Closure $share = null;

    /** @var (Closure(Record, bool): void)|null Hears of a person of /v1 who was made, changed or deleted. */
    public ?Closure $sharePerson = null;

    /** @var (Closure(Record): void)|null Closes an account below /v2 that /v1 deletes. */
    public ?Closure $end = null;

    /** @var Closure(string): bool|null Whether an account only gets payouts, which has then been checked. */
    public ?Closure $approve = null;

    private readonly ExternalAccounts $banks;

    private readonly Persons $persons;

    private readonly IdentityDocuments $documents;

    public function __construct(private readonly Library $library, private readonly Events $events, Files $files)
    {
        $this->documents = new IdentityDocuments($library, $files);
        $this->banks = new ExternalAccounts($library, $events, $this);
        $this->persons = new Persons($library, $events, $this, $this->documents);
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            ...$this->banks->routes(),
            ...$this->persons->routes(),
            'POST '.self::PATH => $this->create(...),
            'GET '.self::PATH => fn (RecordedRequest $request, ApiVersion $version): Response => (new Lists($this->library))->list($request, $version, 'GET '.self::PATH, 'account', []),
            'GET /v1/account' => $this->own(...),
            'GET '.self::PATH.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->show($this->find($id, $request), $request, $version, 'GET '.self::PATH.'/{id}'),
            'POST '.self::PATH.'/{id}' => $this->update(...),
            'DELETE '.self::PATH.'/{id}' => $this->delete(...),
            'POST '.self::PATH.'/{id}/reject' => $this->reject(...),
            'POST '.self::PATH.'/{id}/unreject' => $this->unreject(...),
            'POST '.self::PATH.'/{id}/login_links' => $this->loginLink(...),
            'GET '.self::PATH.'/{id}/capabilities' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => (new Lists($this->library))->list(
                $request, $version, 'GET '.self::PATH.'/{id}/capabilities', 'capability', [], owner: $this->find($id, $request)->id,
            ),
            'GET '.self::PATH.'/{id}/capabilities/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id, string $name): Response => new Response(200, $this->capability($this->find($id, $request), $name, $version)->toArray($version)),
            'POST '.self::PATH.'/{id}/capabilities/{id}' => $this->updateCapability(...),
            'POST /v1/account_links' => $this->accountLink(...),
            'POST /v1/account_sessions' => $this->session(...),
        ];
    }

    /** An account that exists already and can take payments, as if your platform had made it before the test. */
    public function connect(?string $id, string $country, string $type = 'express', ?string $email = null): Record
    {
        if ($id !== null && preg_match('/^acct_\w+$/', $id) !== 1) {
            throw new StripeFakeException("'{$id}' is not the ID of a connected account. It has to begin with acct_.");
        }
        if ($id !== null && $this->library->onAnyAccount('account', $id) !== null) {
            throw new StripeFakeException("The connected account {$id} exists already.");
        }
        $account = $this->make(['type' => $type, 'country' => $country], $id);
        $account->values['email'] = $email;
        foreach (['card_payments', 'transfers'] as $name) {
            $this->library->add($this->unrequested($account, $name))->values = ['requested' => true, 'requested_at' => Clock::now()] + $this->unrequested($account, $name)->values;
        }
        $this->addTestBank($account);
        $this->haveEverything($account);
        $this->refresh($account);
        $this->share($account, false);

        return $account;
    }

    /** The connected account in a parameter, such as the destination of a transfer. The status and name come from Stripe test mode, checked on 2026-12-28. */
    public function ensureExists(string $id, string $kind, string $param): void
    {
        if ($this->library->onAnyAccount('account', $id) === null) {
            throw StripeError::noSuch(400, $kind, $id, $param);
        }
        if ($kind === 'destination' && ! $this->getsTransfers($id)) {
            throw StripeError::transfersDisabled();
        }
    }

    /**
     * The three capabilities come from the error of Stripe. A standard account is asked for none of them here, so a ready one gets transfers.
     *
     * @link https://docs.stripe.com/connect/account-capabilities
     */
    private function getsTransfers(string $id): bool
    {
        $account = $this->library->onAnyAccount('account', $id);
        $isActive = fn (string $name): bool => $this->library->record('capability', "{$id}/{$name}", $id)?->text('status') === 'active';

        return $isActive('transfers') || $isActive('crypto_transfers') || $isActive('legacy_payments')
            || ($account?->text('type') === 'standard' && $account->is('charges_enabled'));
    }

    /** Whether Stripe refuses payments for an account, because it still needs information about it. */
    public function takesNoPayments(?string $id): bool
    {
        if ($id === null) {
            return false;
        }
        if ($this->belowV2($id) !== null) {
            return $this->library->record('capability', "{$id}/card_payments", $id)?->text('status') !== 'active';
        }

        return $this->library->onAnyAccount('account', $id)?->is('charges_enabled') === false;
    }

    /** Stripe has checked an account below /v2 that you only send payouts to. False for any other account. */
    public function approveRecipient(string $id): bool
    {
        return $this->approve !== null && ($this->approve)($id);
    }

    /** An account below /v2 whose payout methods a request is about. */
    public function ensureOpen(string $id): void
    {
        $account = $this->library->onAnyAccount(CoreAccounts::KIND, $id);
        if ($account === null ? $this->library->onAnyAccount('account', $id) === null : $account->is('closed')) {
            throw StripeError::forbiddenBelowV2($id);
        }
    }

    /** An account that is closed, or only a customer, makes no requests. Checked in Stripe test mode on 2026-12-29. */
    public function ensureUsable(string $id): void
    {
        if ($this->library->onAnyAccount(CoreAccounts::KIND, $id) !== null) {
            $this->find($id);
        }
    }

    /** An account that your platform can use, or the one that a request is made for. The error comes from Stripe test mode, checked on 2026-12-28. */
    public function find(string $id, ?RecordedRequest $request = null): Record
    {
        $account = $this->library->onAnyAccount('account', $id);
        $belowV2 = $this->belowV2($id);
        if ($belowV2 !== null && ! $belowV2->is('closed') && (PayoutCapabilities::isWanted($belowV2) || array_intersect(['merchant', 'recipient'], CoreAccounts::applied($belowV2)) === [])) {
            throw StripeError::missingConfiguration();
        }

        return $account !== null && ($request?->account() ?? $id) === $id ? $account : throw StripeError::noAccessTo($id);
    }

    /** An account that was made below /v2. */
    private function belowV2(string $id): ?Record
    {
        $account = $this->library->onAnyAccount(CoreAccounts::KIND, $id);

        return $account?->is(SharedAccounts::FROM_V1) === true ? null : $account;
    }

    /** Stripe makes an account of /v1 one below /v2 too, within ten minutes. Here that takes no time. */
    private function share(Record $account, bool $isNew = true): void
    {
        if ($this->share !== null) {
            ($this->share)($account, $isNew);
        }
    }

    /** @link https://docs.stripe.com/api/accounts/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        [$given, $bank] = $this->read($request, $version, 'POST '.self::PATH);
        if (isset($given['type'], $given['controller'])) {
            throw StripeError::rule('An account takes type or controller, not both.', 'type');
        }
        $account = $this->make($given);
        try {
            $this->change($account, $given, $bank, $request, $version);
        } catch (StripeError $refusal) {
            $this->library->forget($account);

            throw $refusal;
        }
        $this->authorized($account);
        $this->share($account);

        return new Response(200, $account->toArray($version));
    }

    /**
     * Stripe says it of every account that your platform makes or connects. Checked in Stripe test mode on 2026-12-30.
     *
     * @param  string|null  $client  The one that a link to connect the account named.
     */
    private function authorized(Record $account, ?string $client = null): void
    {
        if ($client !== null) {
            $account->values['client'] = $client;
        }
        $this->events->record('account.application.authorized', self::application($account));
    }

    private static function application(Record $account, ?string $client = null): Record
    {
        return new Record('application', $client ?? $account->text('client') ?? self::APPLICATION, $account->id, ['name' => null]);
    }

    /**
     * The owner of an account that exists already lets your platform use it.
     *
     * @param  Record  $code  With what they agreed to.
     * @return string The ID of the account.
     */
    public function agree(Record $code): string
    {
        $id = $code->text('account');
        $account = $id === null ? null : $this->library->onAnyAccount('account', $id);
        if ($account !== null) {
            return $account->id; // It is connected already.
        }
        $account = $this->connect($id, $code->text('country') ?? 'US', $code->text('type') ?? 'standard', $code->text('email'));
        $this->authorized($account, $code->text('client_id'));

        return $account->id;
    }

    /** @link https://docs.stripe.com/api/accounts/update */
    private function update(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        [$given, $bank] = $this->read($request, $version, 'POST '.self::PATH.'/{id}');
        $account = $this->find($id, $request);
        $this->around($account, function () use ($account, $given, $bank, $request, $version): void {
            $before = clone $account;
            $this->change($account, $given, $bank, $request, $version);
            $this->events->changed('account.updated', $before, $account);
        });

        return new Response(200, $account->toArray($version));
    }

    /** @link https://docs.stripe.com/api/accounts/delete */
    private function delete(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'DELETE '.self::PATH.'/{id}');
        $account = $this->find($id, $request);
        $belowV2 = $this->library->onAnyAccount(CoreAccounts::KIND, $id);
        if ($belowV2 !== null && (in_array('customer', CoreAccounts::applied($belowV2), true) || PayoutCapabilities::isWanted($belowV2))) {
            throw StripeError::onlyClosedBelowV2(); // Checked in Stripe test mode on 2026-12-30.
        }
        if ($belowV2 !== null && $this->end !== null) {
            ($this->end)($belowV2);
        }
        $this->disconnect($account);
        $gone = clone $account;
        $gone->isDeleted = true;

        return new Response(200, $gone->toArray($version));
    }

    /** Your platform cannot use the account any more. */
    public function disconnect(Record $account, ?string $client = null): WebhookEvent
    {
        $belowV2 = $this->library->onAnyAccount(CoreAccounts::KIND, $account->id);
        if ($belowV2 !== null && ! $belowV2->is('closed')) {
            $this->library->forget($belowV2);
            if ($this->gone !== null) {
                ($this->gone)($belowV2);
            }
        }
        $this->library->forget($account);

        return $this->events->record('account.application.deauthorized', self::application($account, $client));
    }

    /** @link https://docs.stripe.com/api/accounts/retrieve Your own account, or the one that the request is made for. */
    private function own(RecordedRequest $request, ApiVersion $version): Response
    {
        $id = $request->account();
        $account = $id === null ? $this->platform() : $this->find($id, $request);

        return $this->show($account, $request, $version, 'GET '.self::PATH.'/{id}');
    }

    private function show(Record $account, RecordedRequest $request, ApiVersion $version, string $endpoint): Response
    {
        Input::read($request, $version, $endpoint);

        return new Response(200, $account->toArray($version));
    }

    /** The ID of your own account. */
    public function ownId(): string
    {
        return (string) $this->ownRecord()->text('account');
    }

    private function ownRecord(): Record
    {
        return $this->library->onAnyAccount('platform', 'platform') ?? $this->library->add(new Record('platform', 'platform', null, ['account' => 'acct_'.substr(Id::make(''), 1, 16)]));
    }

    /** Where an account is. Your own one is in the United States. */
    public function countryOf(?string $account): string
    {
        return $account === null ? 'US' : $this->library->onAnyAccount('account', $account)?->text('country') ?? 'US';
    }

    /** Your own account. It leaves out what only your platform sees of a connected one. Checked in Stripe test mode on 2026-12-28. */
    private function platform(): Record
    {
        $account = $this->ownRecord();

        return new Record('account', (string) $account->text('account'), null, array_diff_key([
            ...$this->fields('US', 'standard'),
            'charges_enabled' => true,
            'details_submitted' => true,
            'payouts_enabled' => true,
        ], ['external_accounts' => 1, 'future_requirements' => 1, 'metadata' => 1, 'requirements' => 1, 'tos_acceptance' => 1]), $account->created);
    }

    /**
     * @return array{array<string, mixed>, mixed} The parameters, and the external account, which can be a token or a whole bank account.
     */
    private function read(RecordedRequest $request, ApiVersion $version, string $endpoint): array
    {
        $given = Input::read($request->without('external_account'), $version, $endpoint);
        if (isset($given['bank_account'])) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'the bank_account parameter');
        }

        return [DetailTokens::spend($this->library, 'account', $given, $request), $request->params['external_account'] ?? null];
    }

    /** @param  array<string, mixed>  $given */
    public function make(array $given, ?string $id = null, ?string $owner = null): Record
    {
        $country = is_string($given['country'] ?? null) ? $given['country'] : 'US';
        $type = is_string($given['type'] ?? null) ? $given['type'] : 'none';
        $account = new Record('account', $id ?? 'acct_'.substr(Id::make(''), 1, 16), $owner);
        $account->values = $this->fields($country, $type);
        $account->values['metadata'] = [];
        $account->values['has_no_country'] = ! isset($given['country']);
        $account->values['external_accounts'] = new Contents(fn (): array => ExternalAccounts::listed($this->library, $account->id), self::PATH."/{$account->id}/external_accounts");
        $controller = is_array($given['controller'] ?? null) ? $given['controller'] : [];
        $account->values['controller'] = [
            ...(self::CONTROLLERS[$type] ?? array_replace(self::CONTROLLERS['standard'], $controller)),
            'is_controller' => true,
            'type' => 'application',
        ];
        $this->library->add($account);
        $this->refresh($account);

        return $account;
    }

    /** @return array<string, mixed> */
    private function fields(string $country, string $type): array
    {
        return [
            'business_profile' => ['mcc' => null],
            'business_type' => null,
            'capabilities' => [],
            'charges_enabled' => false,
            'controller' => ['type' => 'account'],
            'country' => $country,
            'default_currency' => self::currencyOf($country) ?? throw StripeError::unsupportedCountry($country),
            'details_submitted' => false,
            'email' => null,
            'future_requirements' => self::NOTHING_NEEDED,
            'payouts_enabled' => false,
            'requirements' => self::NOTHING_NEEDED,
            'settings' => [
                'bacs_debit_payments' => ['display_name' => null],
                'branding' => ['icon' => null],
                'card_issuing' => ['tos_acceptance' => ['date' => null]],
                'card_payments' => ['decline_on' => ['avs_failure' => false, 'cvc_failure' => false]],
                'dashboard' => ['display_name' => null, 'timezone' => 'Etc/UTC'],
                'invoices' => ['default_account_tax_ids' => null],
                'payments' => ['statement_descriptor' => null],
                'payouts' => ['debit_negative_balances' => $type !== 'custom', 'schedule' => ['delay_days' => 2, 'interval' => 'daily'], 'statement_descriptor' => null],
                'sepa_debit_payments' => (object) [],
            ],
            'tos_acceptance' => ['date' => null],
            'type' => $type,
        ];
    }

    /** @param  array<string, mixed>  $given */
    private function change(Record $account, array $given, mixed $bank, RecordedRequest $request, ApiVersion $version): void
    {
        foreach (array_keys(array_intersect_key($given, ['individual' => 1, 'company' => 1])) as $of) {
            if (! isset($given['business_type']) && $account->text('business_type') === null) { // Checked in Stripe test mode on 2026-12-30.
                throw StripeError::rule('Send the business_type together with individual or company, because the account has none yet.', $of);
            }
        }
        // First, because a wrong file leaves everything as it was.
        foreach (['individual', 'company'] as $of) {
            if (is_array($given[$of] ?? null)) {
                $given[$of] = $this->documents->place($account, $given[$of], $of, $request, $of === 'company' ? null : $this->persons->representative($account));
            }
        }
        $this->documents->place($account, array_intersect_key($given, ['documents' => 1]), '', $request);
        unset($given['documents']);
        foreach (is_array($given['capabilities'] ?? null) ? $given['capabilities'] : [] as $name => $wanted) {
            $this->ask($account, (string) $name, is_array($wanted) && ($wanted['requested'] ?? null) === true);
        }
        if (is_array($given['individual'] ?? null)) {
            $account->values['individual'] = $this->persons->represent($account, $given['individual']);
        }
        if (is_array($given['company'] ?? null)) {
            $account->values['company'] = $this->company($account->map('company'), $given['company']);
        }
        if (is_array($given['settings'] ?? null)) {
            foreach ($given['settings'] as $name => $settings) {
                $all = $account->map('settings');
                $old = is_array($all[$name] ?? null) ? $all[$name] : [];
                $all[$name] = is_array($settings) ? array_replace_recursive($old, $settings) : $settings;
                $account->values['settings'] = $all;
            }
        }
        $account->values = Input::merge($account->values, array_diff_key($given, ['capabilities' => 1, 'company' => 1, 'controller' => 1, 'country' => 1, 'individual' => 1, 'settings' => 1, 'type' => 1]));
        if ($bank !== null && $bank !== '') {
            $this->banks->replaceDefault($account, $bank, $request);
        }
        $this->refresh($account);
    }

    /**
     * Stripe never gives a tax number back, and only says that it has one.
     *
     * @param  array<array-key, mixed>  $company
     * @param  array<array-key, mixed>  $given
     * @return array<array-key, mixed>
     */
    private function company(array $company, array $given): array
    {
        foreach (['tax_id', 'vat_id'] as $name) {
            if (isset($given[$name])) {
                $company["{$name}_provided"] = true;
            }
            unset($given[$name]);
        }

        $verification = IdentityDocuments::merge(Tree::map($company, 'verification') + ['document' => ['back' => null]], Tree::map($given, 'verification'));

        return array_replace(['tax_id_provided' => false], $company, $given, ['verification' => $verification]);
    }

    /**
     * The capabilities of an account below /v2, which has events of its own for them.
     *
     * @param  list<string>  $names
     */
    public function allow(Record $account, array $names): void
    {
        foreach ($this->library->records('capability', $account->id) as $capability) {
            $capability->values['requested'] = in_array($capability->text('id'), $names, true);
        }
        foreach ($names as $name) {
            $capability = $this->library->record('capability', "{$account->id}/{$name}", $account->id) ?? $this->library->add($this->unrequested($account, $name));
            $capability->values = ['requested' => true, 'requested_at' => $capability->values['requested_at'] ?? Clock::now()] + $capability->values;
        }
        $this->refresh($account);
    }

    private function ask(Record $account, string $name, bool $isRequested): void
    {
        $capability = $this->library->record('capability', "{$account->id}/{$name}", $account->id);
        if ($capability === null && ! $isRequested) {
            return;
        }
        $capability ??= $this->library->add($this->unrequested($account, $name));
        if ($isRequested !== $capability->is('requested')) {
            $before = clone $capability;
            $capability->values['requested'] = $isRequested;
            $capability->values['requested_at'] = $isRequested ? Clock::now() : null;
            $this->refresh($account);
            $this->events->changed('capability.updated', $before, $capability);
        }
    }

    /**
     * What an account can do follows from what Stripe knows about it. Without everything that Stripe needs, it can do nothing.
     */
    public function refresh(Record $account): void
    {
        $isReady = $account->is('is_ready');
        // An account below /v2 says itself what it needs.
        $needed = match (true) {
            $isReady, $account->is('details_submitted') => [], // Or Stripe looks at what the owner sent.
            default => ($this->needs === null ? null : ($this->needs)($account)) ?? array_values(array_filter(self::NEEDED, fn (string $name): bool => ! $this->has($account, $name))),
        };
        $missing = array_filter($account->map('is_missing'), is_string(...));
        $needed = $missing === [] ? $needed : array_values($missing);
        $isReady = $isReady && $needed === [];
        $rejection = $account->text('is_rejected');
        $checking = array_values(array_intersect($needed, Tree::words($account->values, 'is_checking')));
        $needed = array_values(array_diff($needed, $checking));
        $requirements = [
            ...self::NOTHING_NEEDED,
            'currently_due' => $needed,
            'disabled_reason' => $rejection ?? match (true) {
                $isReady => null,
                $needed !== [] => 'requirements.past_due',
                default => 'requirements.pending_verification',
            },
            'errors' => array_values(array_filter($account->map('is_refused'), fn (mixed $error): bool => is_array($error) && in_array($error['requirement'] ?? null, $needed, true))),
            'eventually_due' => $needed,
            'past_due' => $needed,
            'pending_verification' => $checking,
        ];
        $account->values['requirements'] = $requirements;
        $account->values['charges_enabled'] = $isReady && $rejection === null;
        $account->values['payouts_enabled'] = $isReady && ($rejection === null || $account->is('is_still_paid'));
        $capabilities = [];
        foreach ($this->library->records('capability', $account->id) as $capability) {
            $isRequested = $capability->is('requested');
            $capability->values['requirements'] = $isRequested ? $requirements : self::NOTHING_NEEDED;
            $capability->values['status'] = $isRequested ? ($account->is('charges_enabled') ? 'active' : 'inactive') : 'unrequested';
            if ($isRequested) {
                $capabilities[(string) $capability->text('id')] = $capability->values['status'];
            }
        }
        ksort($capabilities);
        $account->values['capabilities'] = $capabilities === [] ? (object) [] : $capabilities;
    }

    private function has(Record $account, string $name): bool
    {
        if ($name === 'external_account') {
            return ExternalAccounts::all($this->library, $account->id) !== [];
        }
        [$first, $second] = explode('.', $name) + [1 => ''];
        if ($first === 'representative') {
            return $this->persons->representative($account)?->text($second) !== null;
        }

        return ($second === '' ? $account->values[$first] ?? null : $account->map($first)[$second] ?? null) !== null;
    }

    /** Stripe has everything that it needs, and has checked it. */
    public function complete(Record $account): void
    {
        $this->follow($account, function () use ($account): void {
            $this->haveEverything($account);
            foreach ($this->persons->waiting($account) as $person) {
                $this->persons->judge($person, null);
            }
        });
    }

    /**
     * Stripe looks at a document and finds something wrong, so it asks for another one.
     *
     * @param  string|null  $person  Whose it is, 'company', or null for the representative.
     */
    public function refuseDocument(Record $account, string $code, ?string $person): void
    {
        $words = VerificationErrors::message($code);
        $short = substr($code, strlen('verification_')); // As the document itself has it.
        $representative = $this->persons->representative($account);
        if ($person === 'company') {
            $one = null;
            $front = Tree::get($account->values, 'company.verification.document.front');
        } else {
            $one = $person === null ? $representative : $this->library->record('person', $person, $account->id);
            $front = $one === null ? null : Tree::get($one->values, 'verification.document.front');
        }
        if ($front === null) {
            throw new StripeFakeException(($person === null ? "The representative of {$account->id}" : "'{$person}'").' has sent no document. Your application sends one with verification[document][front].');
        }
        $who = match (true) {
            $one === null => 'company',
            $one === $representative && $account->text('business_type') === 'individual' => 'individual',
            default => $one->id,
        };
        $requirement = "{$who}.verification.document";
        $this->follow($account, function () use ($account, $one, $code, $short, $words, $requirement): void {
            if ($one !== null) {
                $this->persons->judge($one, [$short, $words]);
            } else {
                $account->values = Library::named(Tree::set(Tree::set($account->values, 'company.verification.document.details', $words), 'company.verification.document.details_code', $short));
            }
            $account->values['is_missing'] = [$requirement];
            $account->values['is_checking'] = [];
            $account->values['is_refused'] = [['code' => $code, 'reason' => $words, 'requirement' => $requirement]];
        });
    }

    private function haveEverything(Record $account): void
    {
        $account->values = ['is_ready' => true, 'is_missing' => [], 'is_checking' => [], 'is_refused' => [], 'details_submitted' => true, 'business_type' => $account->text('business_type') ?? 'individual'] + $account->values;
    }

    private function addTestBank(Record $account): Record
    {
        return $this->library->add(new Record('bank_account', Id::make('ba'), $account->id, [
            ...ExternalAccounts::testBank((string) $account->text('country'), (string) $account->text('default_currency')),
            'account' => $account->id,
            'available_payout_methods' => ['standard'],
            'default_for_currency' => true,
            'metadata' => [],
        ] + ExternalAccounts::NEEDS_NOTHING));
    }

    /** @param  list<string>  $missing  What Stripe asks for. */
    public function restrict(Record $account, array $missing): void
    {
        $this->follow($account, function () use ($account, $missing): void {
            $account->values = ['is_missing' => $missing, 'is_checking' => [], 'is_refused' => []] + $account->values;
        });
    }

    /**
     * @param  Closure(Record, Closure(): void): void  $around  Sees every change that a test or Stripe makes to an account.
     * @param  Closure(Record): (list<string>|null)  $needs  What an account that was made below /v2 still needs. Null for others.
     * @param  Closure(Record): void  $gone  Hears of an account below /v2 that its owner disconnects.
     * @param  Closure(Record, bool): void  $share  Makes an account of /v1 one below /v2 too, which is new when a request made it.
     */
    public function watch(Closure $around, Closure $needs, Closure $gone, Closure $share): void
    {
        $this->share = $share;
        $this->gone = $gone;
        $this->around = $around;
        $this->needs = $needs;
    }

    /**
     * Something that Stripe hears about an account, such as its bank account, for which /v1 sends no event about the account here.
     *
     * @param  Closure(): void  $change
     */
    public function around(Record $account, Closure $change): void
    {
        $this->around === null ? $change() : ($this->around)($account, $change);
    }

    /**
     * Changes an account, and tells about it and about its capabilities.
     *
     * @param  Closure(): void  $change
     */
    private function follow(Record $account, Closure $change): void
    {
        $this->around($account, fn () => $this->tell($account, $change));
    }

    /**
     * With the events of /v1.
     *
     * @param  Closure(): void  $change
     */
    public function tell(Record $account, Closure $change): void
    {
        $before = clone $account;
        $capabilities = array_map(fn (Record $capability): Record => clone $capability, $this->library->records('capability', $account->id));
        $change();
        $this->refresh($account);
        if (! $this->events->isListening()) {
            return;
        }
        foreach ($this->library->records('capability', $account->id) as $id => $capability) {
            $this->events->changed('capability.updated', $capabilities[$id] ?? $capability, $capability);
        }
        $this->events->changed('account.updated', $before, $account);
    }

    /** What the owner of an account does on the page of an account link. */
    public function onboard(Record $account): void
    {
        $this->ensureBank($account);
        $this->complete($account);
    }

    private function ensureBank(Record $account): void
    {
        if (ExternalAccounts::all($this->library, $account->id) === []) {
            $bank = $this->addTestBank($account);
            if ($this->events->isListening()) {
                $this->events->record('account.external_account.created', $bank);
            }
        }
    }

    /**
     * The owner gives Stripe information. Once that is everything, Stripe looks at it, and complete() or restrict() says what it finds.
     *
     * @param  Closure(): void  $fill  Writes down what they gave.
     */
    public function give(Record $account, Closure $fill, bool $isEverything): void
    {
        if ($isEverything) {
            $this->ensureBank($account);
        }
        $this->follow($account, function () use ($account, $fill, $isEverything): void {
            $fill();
            if ($isEverything) {
                $isStillReady = $account->is('is_ready') && $account->map('is_missing') === [];
                $account->values = ['is_ready' => $isStillReady, 'is_missing' => [], 'details_submitted' => true] + $account->values;
            }
        });
    }

    /**
     * @param  array<string, mixed>  $given  Named as in Onboarding.
     */
    public function fill(Record $account, array $given): void
    {
        $account->values = Input::merge($account->values, array_diff_key($given, ['company' => 1, 'person' => 1]));
        $person = Tree::map($given, 'person');
        if ($person !== []) {
            $representative = $this->persons->represent($account, $person);
            if ($account->text('business_type') === 'individual') {
                $account->values['individual'] = $representative;
            } else {
                unset($account->values['individual']);
            }
        }
        if (Tree::map($given, 'company') !== []) {
            $account->values['company'] = $this->company($account->map('company'), Tree::map($given, 'company'));
        }
    }

    /** A person below /v2 who was made, changed or deleted, which /v1 knows by another ID. */
    public function sharePerson(Record $account, Record $person, bool $isGone): void
    {
        $this->persons->share($account, $person, $isGone);
    }

    /** What shows the person whom an account of an individual stands for. */
    public function showIndividual(Record $account): void
    {
        $person = $account->text('business_type') === 'individual' ? $this->persons->representative($account) : null;
        if ($person === null) {
            unset($account->values['individual']);
        } else {
            $account->values['individual'] = $person;
        }
    }

    /** @param  array<array-key, mixed>  $given */
    public function tellOfPerson(Record $person, array $given): void
    {
        $this->persons->change($person, $given);
    }

    /** The owner may choose the country of an account that was made without one. Its currency follows. */
    public function move(Record $account, string $country): void
    {
        $this->around($account, function () use ($account, $country): void {
            $account->values = array_intersect_key($this->fields($country, (string) $account->text('type')), ['country' => 1, 'default_currency' => 1]) + $account->values;
        });
    }

    /** @return list<string> Those whose currency the fake knows. */
    public static function countries(): array
    {
        $countries = array_keys(self::currencies());
        sort($countries);

        return $countries;
    }

    /** @return array<string, mixed> What is known of an account, named as in Onboarding. */
    public function given(Record $account): array
    {
        $person = $this->persons->representative($account);

        return [
            'person' => $person === null ? [] : ['id' => $person->id] + $person->values,
        ] + array_intersect_key($account->values, ['business_profile' => 1, 'business_type' => 1, 'company' => 1, 'country' => 1, 'email' => 1, 'tos_acceptance' => 1]);
    }

    /** @link https://docs.stripe.com/api/account/reject */
    private function reject(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}/reject');
        $account = $this->find($id, $request);
        $reason = is_string($given['reason'] ?? null) ? $given['reason'] : 'other';
        $isOlder = $version->isBefore(ApiVersion::September2026);
        // https://docs.stripe.com/changelog/dahlia/2026-07-29/reject-connected-accounts-with-non-zero-balances
        if ($version->isBefore(ApiVersion::July2026) && array_sum(array_map(fn (Record $one): int => is_int($one->values['net'] ?? null) ? $one->values['net'] : 0, $this->library->records('balance_transaction', $id))) !== 0) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'rejecting an account that has a balance, which is an error before API version 2026-07-29.dahlia,');
        }
        $isStillPaid = ($given['payouts_action'] ?? 'pause') === 'none';
        $this->follow($account, fn () => self::turnDown($account, $reason, $isStillPaid, $isOlder));

        return new Response(200, $account->toArray($version));
    }

    private static function turnDown(Record $account, string $reason, bool $isStillPaid, bool $isOlder): void
    {
        $account->values['is_still_paid'] = $isStillPaid;
        $account->values['rejection_reason'] = $reason === 'fraud' ? 'fraud_other' : $reason;
        $account->values['is_rejected'] = ($isOlder ? 'rejected.' : 'rejected.platform_').match (true) {
            str_starts_with($reason, 'fraud') => 'fraud',
            $reason === 'terms_of_service' => 'terms_of_service',
            default => 'other',
        };
    }

    /** What a rejection below /v2, or the end of one, means here. */
    public function refuse(Record $account, ?string $reason, bool $isStillPaid): void
    {
        if ($reason === null) {
            unset($account->values['is_rejected']);
        } else {
            self::turnDown($account, $reason, $isStillPaid, false);
        }
        $this->refresh($account);
    }

    /** @return array<string, string> */
    private static function currencies(): array
    {
        if (self::$currencies === null) {
            /** @var array<string, string> $currencies */
            $currencies = require __DIR__.'/account-countries.php';
            self::$currencies = $currencies;
        }

        return self::$currencies;
    }

    public static function currencyOf(string $country): ?string
    {
        return self::currencies()[$country] ?? null;
    }

    public static function knowsCountry(string $country): bool
    {
        return isset(self::currencies()[$country]);
    }

    /** @link https://docs.stripe.com/api/accounts/unreject */
    private function unreject(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'POST '.self::PATH.'/{id}/unreject');
        $account = $this->find($id, $request);
        if ($account->text('is_rejected') === null) {
            throw StripeError::rule('This account was not rejected.');
        }
        $this->follow($account, function () use ($account): void {
            unset($account->values['is_rejected']);
        });

        return new Response(200, $account->toArray($version));
    }

    /** @link https://docs.stripe.com/api/accounts/login_link/create "only [...] for accounts that use the Express Dashboard" */
    private function loginLink(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'POST '.self::PATH.'/{id}/login_links');
        $account = $this->find($id, $request);
        $dashboard = $account->map('controller')['stripe_dashboard'] ?? null;
        if (! is_array($dashboard) || ($dashboard['type'] ?? null) !== 'express') {
            throw StripeError::rule('Only an account with the Express Dashboard has a login link.');
        }

        $name = Id::make('link');
        $url = "https://connect.stripe.com/express/{$account->id}/{$name}";
        $this->library->add(new Record('login_link', $name, null, ['account' => $account->id, 'expires_at' => Clock::now() + 300]));

        return new Response(200, Specification::complete('login_link', ['object' => 'login_link', 'created' => Clock::now(), 'url' => $url], $version));
    }

    /** The capability that a path names. Each one can be asked for, so it exists before that. */
    private function capability(Record $account, string $name, ApiVersion $version): Record
    {
        if (! array_key_exists($name, Specification::inside('account', 'capabilities', $version))) {
            throw StripeError::noSuch(404, 'capability', $name, 'capability');
        }

        return $this->library->record('capability', "{$account->id}/{$name}", $account->id) ?? $this->unrequested($account, $name);
    }

    private function unrequested(Record $account, string $name): Record
    {
        return new Record('capability', "{$account->id}/{$name}", $account->id, [
            'id' => $name, 'account' => $account->id, 'future_requirements' => self::NOTHING_NEEDED, 'requested' => false,
            'requested_at' => null, 'requirements' => self::NOTHING_NEEDED, 'status' => 'unrequested',
        ]);
    }

    /** @link https://docs.stripe.com/api/capabilities/update */
    private function updateCapability(RecordedRequest $request, ApiVersion $version, string $id, string $name): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}/capabilities/{id}');
        $account = $this->find($id, $request);
        $this->capability($account, $name, $version);
        if (array_key_exists('requested', $given)) {
            $this->around($account, function () use ($account, $name, $given): void {
                $before = clone $account;
                $this->ask($account, $name, $given['requested'] === true);
                $this->events->changed('account.updated', $before, $account);
            });
        }

        return new Response(200, $this->capability($account, $name, $version)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/account_links/create */
    private function accountLink(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST /v1/account_links');
        $id = is_string($given['account'] ?? null) ? $given['account'] : '';
        $this->ensureExists($id, 'account', 'account');
        foreach (['refresh_url', 'return_url'] as $name) {
            $given[$name] ?? throw StripeError::missingParameter($name);
        }
        $link = $this->addLink($id, $given, is_string($given['type'] ?? null) ? $given['type'] : '');

        return new Response(200, Specification::complete('account_link', [
            'object' => 'account_link', 'created' => $link->created, 'expires_at' => $link->number('expires_at'), 'url' => $link->text('url'),
        ], $version));
    }

    /**
     * The page of an account link opens once, and within a few minutes. The local server shows it.
     *
     * @link https://docs.stripe.com/connect/hosted-onboarding#refresh-url
     *
     * @param  array<array-key, mixed>  $given  With return_url and refresh_url.
     */
    public function addLink(string $id, array $given, string $type): Record
    {
        $name = substr(Id::make(''), 1, 12);

        return $this->library->add(new Record('account_link', $name, null, [
            'account' => $id, 'expires_at' => Clock::now() + 300, 'type' => $type, 'url' => "https://connect.stripe.com/setup/c/{$id}/{$name}",
            'refresh_url' => $given['refresh_url'] ?? null, 'return_url' => $given['return_url'] ?? null,
        ]));
    }

    /** @link https://docs.stripe.com/api/account_sessions/create */
    private function session(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST /v1/account_sessions');
        $id = is_string($given['account'] ?? null) ? $given['account'] : '';
        $this->ensureExists($id, 'account', 'account');
        $off = Specification::switches('account_session', 'components', $version);
        $components = is_array($given['components'] ?? null) ? array_intersect_key($given['components'], $off) : [];

        $secret = Id::make('accs_secret_');
        $components = array_replace_recursive($off, $components);
        $this->library->add(new Record('account_session', $secret, null, ['account' => $id, 'components' => json_decode((string) json_encode($components), true), 'expires_at' => Clock::now() + 60 * 60]));

        return new Response(200, Specification::complete('account_session', [
            'object' => 'account_session',
            'account' => $id,
            'client_secret' => $secret,
            'components' => $components,
            'expires_at' => Clock::now() + 60 * 60,
        ], $version));
    }
}
