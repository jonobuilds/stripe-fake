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
final class Accounts implements Deadlines, Endpoints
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

    private const NOTHING_NEEDED = [
        'alternatives' => [], 'current_deadline' => null, 'currently_due' => [], 'disabled_reason' => null,
        'errors' => [], 'eventually_due' => [], 'past_due' => [], 'pending_verification' => [],
    ];

    public const EURO = ['AT', 'BE', 'BG', 'CY', 'DE', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PT', 'SI', 'SK'];

    /** How many seconds Stripe took to look at a new account in test mode on 2026-12-30, about. */
    private const LOOKS_FOR = 60;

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

    /** @var array<string, true> The accounts that your platform cannot use any more, by ID. */
    private array $lost = [];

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
            'GET '.self::PATH.'/{id}/capabilities' => $this->capabilities(...),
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
        unset($this->lost[$account->id]);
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
     * Whose name is on an invoice: an account that exists, when a request says that it is one.
     *
     * @param  array<array-key, mixed>  $issuer
     */
    public function ensureIssuer(array $issuer, string $param): void
    {
        if (($issuer['type'] ?? null) === 'account') {
            $account = $issuer['account'] ?? null;
            $this->ensureExists(is_string($account) ? $account : throw StripeError::refusedValue('Must provide `account` if you provide `type=account`', "{$param}[account]"), 'account', "{$param}[account]");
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

        $account = $this->library->onAnyAccount('account', $id);

        return $account !== null && (! $account->is('charges_enabled') || $this->getsOnlyTransfers($account));
    }

    /** Whether an account never asked for payments of its own. A standard one needs not ask. Checked in Stripe test mode on 2026-12-31. */
    private function getsOnlyTransfers(Record $account): bool
    {
        return $account->text('type') !== 'standard' && array_filter($this->library->records('capability', $account->id),
            fn (Record $capability): bool => str_ends_with((string) $capability->text('id'), '_payments') && $capability->text('status') === 'active') === [];
    }

    /**
     * Why Stripe refuses a payment for an account that takes none.
     *
     * @param  bool  $isDirect  Whether the account asks for the payment itself, or your platform on behalf of it.
     * @return array{type: string, message: string}
     */
    public function refusal(?string $id, bool $isDirect): array
    {
        $account = $id === null ? null : $this->library->onAnyAccount('account', $id);

        return ! $isDirect && $account !== null && $this->getsTransfers($account->id) && $this->getsOnlyTransfers($account) ? StripeError::onlyTransfersError() : StripeError::chargesDisabledError();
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
        if (isset($this->lost[$id])) { // Checked in Stripe test mode on 2026-12-31.
            throw StripeError::noAccessTo($id);
        }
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
        AccountRules::ensureNew($given);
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
            $this->library->whole($account, fn () => $this->change($account, $given, $bank, $request, $version));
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
        $this->lost[$account->id] = true;
        $this->events->begin();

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

    /** Great Britain and the European Economic Area. */
    public static function isInEurope(string $country): bool
    {
        return in_array($country, [...self::EURO, 'CZ', 'DK', 'GB', 'HU', 'IS', 'LI', 'NO', 'PL', 'RO', 'SE'], true);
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
        $given = Input::read($request->without('external_account')->without('bank_account'), $version, $endpoint);
        if (isset($given['bank_account'])) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'the bank_account parameter');
        }

        return [DetailTokens::spend($this->library, 'account', $given, $request), $request->params['external_account'] ?? $request->params['bank_account'] ?? null];
    }

    /** @param  array<string, mixed>  $given */
    public function make(array $given, ?string $id = null, ?string $owner = null): Record
    {
        $country = is_string($given['country'] ?? null) ? $given['country'] : 'US';
        $type = is_string($given['type'] ?? null) ? $given['type'] : (isset($given['controller']) ? 'none' : 'standard');
        $account = new Record('account', $id ?? 'acct_'.substr(Id::make(''), 1, 16), $owner);
        $account->values = $this->fields($country, $type === 'none' && Tree::get($given, 'controller.requirement_collection') === 'application' ? 'custom' : $type);
        $account->values['type'] = $type;
        $account->values['metadata'] = [];
        $account->values['has_no_country'] = ! isset($given['country']);
        $account->values['external_accounts'] = new Contents(fn (): array => ExternalAccounts::listed($this->library, $account->id), self::PATH."/{$account->id}/external_accounts");
        $controller = is_array($given['controller'] ?? null) ? $given['controller'] : [];
        $account->values['controller'] = [
            ...(self::CONTROLLERS[$type] ?? array_replace(self::CONTROLLERS['standard'], $controller)),
            'is_controller' => true,
            'type' => 'application',
        ];
        if (is_string($given['business_type'] ?? null)) {
            $account->values['company'] = AccountDefaults::company($country, $given['business_type'] === 'individual');
        }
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
            'settings' => AccountDefaults::settings($country, $type),
            'tos_acceptance' => ['date' => null],
            'type' => $type,
        ];
    }

    /** @param  array<string, mixed>  $given */
    private function change(Record $account, array $given, mixed $bank, RecordedRequest $request, ApiVersion $version): void
    {
        AccountRules::ensureFits($account, $given, $version);
        // First, because a wrong file leaves everything as it was.
        foreach (['individual', 'company'] as $of) {
            if (is_array($given[$of] ?? null)) {
                $given[$of] = $this->documents->place($account, $given[$of], $of, $request, $of === 'company' ? null : $this->persons->representative($account));
            }
        }
        $this->documents->place($account, array_intersect_key($given, ['documents' => 1]), '', $request);
        unset($given['documents']);
        $this->ensureCapabilities($account, Tree::map($given, 'capabilities'), is_string($given['business_type'] ?? null) ? $given['business_type'] : $account->text('business_type'));
        $given = self::withPhones($given, (string) $account->text('country'));
        foreach (is_array($given['capabilities'] ?? null) ? $given['capabilities'] : [] as $name => $wanted) {
            $this->ask($account, (string) $name, is_array($wanted) && ($wanted['requested'] ?? null) === true);
        }
        foreach (['payments.statement_descriptor', 'card_payments.statement_descriptor_prefix', 'dashboard.display_name'] as $path) {
            if (Tree::get($given, "settings.{$path}") !== null) {
                $account->values['is_named'] = [...$account->map('is_named'), $path];
            }
        }
        if (is_array($given['settings'] ?? null)) {
            foreach ($given['settings'] as $name => $settings) {
                $all = $account->map('settings');
                $old = is_array($all[$name] ?? null) ? $all[$name] : [];
                $new = is_array($settings) ? array_replace_recursive($old, $settings) : $settings;
                if ($name === 'payouts' && is_array($settings) && is_array($settings['schedule'] ?? null)) {
                    $new['schedule'] = PayoutSchedule::changed(Tree::map($old, 'schedule'), $settings['schedule'], AccountDefaults::delay((string) $account->text('country')));
                }
                $all[$name] = $new;
                $account->values['settings'] = $all;
            }
            $this->library->forgetSettings($account->id); // They follow the account again from here on.
        }
        $account->values = Input::merge($account->values, array_diff_key($given, ['capabilities' => 1, 'company' => 1, 'controller' => 1, 'country' => 1, 'individual' => 1, 'settings' => 1, 'type' => 1]));
        $this->describe($account, Tree::map($given, 'individual'), Tree::map($given, 'company'), $version->isBefore(ApiVersion::October2023));
        if ($bank !== null && $bank !== '') {
            $this->banks->replaceDefault($account, $bank, $request);
        }
        $this->refresh($account);
    }

    /**
     * What the account has asked for, with what the request adds and takes away.
     *
     * @param  array<array-key, mixed>  $given
     */
    private function ensureCapabilities(Record $account, array $given, ?string $business): void
    {
        $now = $this->asks($account)->capabilities;
        $wanted = $left = [];
        foreach ($given as $name => $one) {
            $isRequested = is_array($one) ? ($one['requested'] ?? null) : null;
            $isRequested === true && $wanted[] = (string) $name;
            $isRequested === false && $left[] = (string) $name;
        }
        $all = array_values(array_diff([...$now, ...$wanted], $left));
        CapabilityRules::ensureTogether($account, $wanted, $all, $business);
        if (in_array('transfers', $left, true) && in_array('transfers', $now, true)) {
            CapabilityRules::ensureEnough(false, in_array('card_payments', $all, true));
        }
    }

    /**
     * The phone numbers of the request as Stripe keeps them.
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private static function withPhones(array $given, string $country): array
    {
        foreach (['business_profile.support_phone', 'company.phone', 'individual.phone'] as $path) {
            $number = Tree::get($given, $path);
            $isKept = $path === 'company.phone' && $number === '0000000000'; // Stripe's test number stays as it is for a business.
            if (is_string($number) && $number !== '' && ! $isKept) {
                $given = Library::named(Tree::set($given, $path, AccountDefaults::phone($number, str_replace('.', '[', $path).']', $country)));
            }
        }

        return $given;
    }

    /**
     * Who is behind an account, and what Stripe writes down about the business because of it.
     *
     * @param  array<array-key, mixed>  $person
     * @param  array<array-key, mixed>  $company
     */
    private function describe(Record $account, array $person, array $company, bool $isOld = false): void
    {
        $business = $account->text('business_type');
        $representative = $person === [] ? $this->persons->representative($account) : $this->persons->represent($account, $person);
        unset($account->values['individual']);
        if ($business !== null) {
            $known = $account->map('company') + AccountDefaults::company((string) $account->text('country'), false);
            if ($business === 'individual' && $representative !== null) {
                $account->values['individual'] = $representative;
                $address = array_filter($representative->map('address'), is_string(...));
                $known = array_replace($known, ['phone' => $representative->values['phone'] ?? $known['phone']], $address === [] ? [] : ['address' => array_replace(Tree::map($known, 'address'), $address)]);
            }
            $account->values['company'] = $this->company($known, $company);
        }
        $account->values = AccountDefaults::named($account->values, $representative, $isOld);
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

        return array_replace_recursive($company, $given, ['verification' => $verification]);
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
     * What an account can do follows from what Stripe knows about it.
     */
    public function refresh(Record $account): void
    {
        $capabilities = $this->library->records('capability', $account->id);
        foreach ($this->library->records('person', $account->id) as $person) {
            foreach (['directors' => 'director', 'executives' => 'executive', 'owners' => 'owner'] as $all => $role) {
                if (($person->map('relationship')[$role] ?? null) === true && $account->map('company') !== []) { // Stripe takes those that it knows for all of them.
                    $account->values['company'] = ["{$all}_provided" => true] + $account->map('company');
                }
            }
        }
        $asks = $this->asks($account);
        $names = $asks->capabilities;
        $said = $this->said($account);
        $need = $said ?? $asks->ofAccount();
        $isSimple = $names !== [] && array_filter($names, fn (string $name): bool => ! $asks->isSimple($name) && ! $asks->isTaxForm($name)) === [];
        if ($said === null) {
            $this->look($account, $need['due'] === [] && $names !== [], $isSimple);
        }
        $isReady = $need['due'] === [] && $account->is($said === null ? 'is_checked' : 'is_ready');
        $rejection = $account->text('is_rejected');
        $all = $said ?? $asks->ofEverything();
        $requirements = $this->requirements($account, $all, $rejection ?? match (true) {
            $isReady => null,
            array_diff($need['due'], Tree::words($account->values, 'is_checking')) !== [] => 'requirements.past_due',
            default => 'requirements.pending_verification',
        });
        $account->values['requirements'] = $requirements;
        $account->values['details_submitted'] = $account->is('details_submitted') || ($said === null && $names !== [] && AccountRequirements::isSubmitted($need['due']));
        $account->values['charges_enabled'] = $isReady && $rejection === null;
        $account->values['payouts_enabled'] = $isReady && ($rejection === null || $account->is('is_still_paid'));
        $statuses = [];
        foreach ($capabilities as $capability) {
            $this->assess($account, $capability, $asks);
            if ($capability->is('requested')) {
                $statuses[(string) $capability->text('id')] = $capability->values['status'];
            }
        }
        ksort($statuses);
        $account->values['capabilities'] = $statuses === [] ? (object) [] : $statuses;
        $this->persons->ask($account, $requirements, $said === null ? $account->is('is_checked') : null);
    }

    private function asks(Record $account): AccountRequirements
    {
        $requested = array_filter($this->library->records('capability', $account->id), fn (Record $capability): bool => $capability->is('requested'));
        $names = array_values(array_map(fn (Record $capability): string => (string) $capability->text('id'), $requested));

        return new AccountRequirements($account, $this->library->records('person', $account->id), ExternalAccounts::all($this->library, $account->id) !== [], $names);
    }

    /** What a capability still needs, and whether the account has it. */
    private function assess(Record $account, Record $capability, AccountRequirements $asks): void
    {
        $name = (string) $capability->text('id');
        $said = $this->said($account);
        $need = $said ?? $asks->ofCapability($name);
        $rejection = $account->text('is_rejected');
        $isReady = $account->is($said === null ? 'is_checked' : 'is_ready');
        $isTaxForm = $asks->isTaxForm($name);
        $worksAtOnce = $isTaxForm || ($said === null && $asks->isSimple($name));
        $reason = $rejection ?? match (true) {
            $isTaxForm => null,
            $need['due'] !== [] => 'requirements.fields_needed',
            $isReady, ! $capability->is('requested'), $worksAtOnce => null,
            default => 'requirements.pending_verification',
        };
        $capability->values['requirements'] = $said !== null && ! $capability->is('requested') ? self::NOTHING_NEEDED : $this->requirements($account, $need, $reason);
        $capability->values['status'] = match (true) {
            ! $capability->is('requested') => 'unrequested',
            $rejection !== null, $need['due'] !== [] && ! $isTaxForm => 'inactive',
            $isReady, $worksAtOnce => 'active',
            default => 'pending',
        };
    }

    /**
     * What an account needs when that does not follow from what it gave: a test, an account below /v2 or the pages of Stripe say it.
     *
     * @return array{due: list<string>, later: list<string>, alternatives: list<array<string, list<string>>>}|null
     */
    private function said(Record $account): ?array
    {
        $missing = array_values(array_filter($account->map('is_missing'), is_string(...)));
        $needed = match (true) {
            $missing !== [] => $missing,
            $account->is('is_ready'), $account->is('is_sent') => [], // Or Stripe looks at what the owner sent.
            default => $this->needs === null ? null : ($this->needs)($account),
        };

        return $needed === null ? null : ['due' => $needed, 'later' => $needed] + AccountRequirements::NOTHING;
    }

    /** Stripe takes about a minute to look at an account that has given everything. */
    private function look(Record $account, bool $hasAll, bool $isSimple): void
    {
        if (! $hasAll) {
            unset($account->values['is_checked'], $account->values['looks_until']);
        } elseif ($isSimple) {
            $account->values['is_checked'] = true;
        } elseif (! $account->is('is_checked')) {
            $account->values['looks_until'] ??= Clock::now() + self::LOOKS_FOR;
        }
    }

    /** @return list<array{int, Closure(): mixed}> */
    public function deadlines(): array
    {
        $all = [];
        foreach ($this->library->everywhere('account') as $account) {
            if (! $account->is('is_checked') && $account->number('looks_until') > 0) {
                $all[] = [$account->number('looks_until'), fn () => $this->follow($account, function () use ($account): void {
                    $account->values['is_checked'] = true;
                })];
            }
        }

        return $all;
    }

    /**
     * @param  array{due: list<string>, later: list<string>, alternatives: list<array<string, list<string>>>}  $need
     * @return array<string, mixed>
     */
    private function requirements(Record $account, array $need, ?string $reason): array
    {
        $checking = array_values(array_intersect($need['due'], Tree::words($account->values, 'is_checking')));
        $due = array_values(array_diff($need['due'], $checking));

        return [
            ...self::NOTHING_NEEDED,
            'alternatives' => $need['alternatives'],
            'current_deadline' => $due === [] ? null : AccountRequirements::deadline($account),
            'currently_due' => $due,
            'disabled_reason' => $reason,
            'errors' => array_values(array_filter($account->map('is_refused'), fn (mixed $error): bool => is_array($error) && in_array($error['requirement'] ?? null, $due, true))),
            'eventually_due' => array_values(array_diff($need['later'], $checking)),
            'past_due' => $due,
            'pending_verification' => $checking,
        ];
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
            'available_payout_methods' => ExternalAccounts::methodsOf((string) $account->text('country')),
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
                $account->values = ['is_ready' => $isStillReady, 'is_missing' => [], 'is_sent' => true, 'details_submitted' => true] + $account->values;
            }
        });
    }

    /**
     * @param  array<string, mixed>  $given  Named as in Onboarding.
     */
    public function fill(Record $account, array $given): void
    {
        $account->values = Input::merge($account->values, array_diff_key($given, ['company' => 1, 'person' => 1]));
        $this->describe($account, Tree::map($given, 'person'), Tree::map($given, 'company'));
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
        $isOld = ($request->params['reason'] ?? null) === 'fraud' && ! $version->isBefore(ApiVersion::September2026);
        $given = Input::read($isOld ? $request->without('reason') : $request, $version, 'POST '.self::PATH.'/{id}/reject');
        if ($isOld) { // Checked in Stripe test mode on 2027-01-01.
            throw StripeError::refusedValue('The rejection reason must be one of fraud_payment_method_casher, fraud_payment_method_tester, fraud_no_intent_to_fulfill, fraud_other, terms_of_service, credit, other. Received `fraud`.', 'reason');
        }
        $account = $this->find($id, $request);
        $reason = is_string($given['reason'] ?? null) ? $given['reason'] : 'other';
        if ($account->text('is_rejected') !== null) {
            throw StripeError::rule('This account was rejected already.');
        }
        $known = ['fraud', 'fraud_payment_method_casher', 'fraud_payment_method_tester', 'fraud_no_intent_to_fulfill', 'fraud_other', 'credit', 'terms_of_service', 'other'];
        if (! in_array($reason, $known, true)) { // The older specifications take any. Checked in Stripe test mode on 2026-12-31.
            throw StripeError::refusedValue('Invalid reason: must be one of '.implode(', ', array_slice($known, 1)).'.', 'reason');
        }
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
        $account->values['details_submitted'] = true; // As Stripe says it of every rejected account.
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

        if (! $account->is('details_submitted')) {
            throw StripeError::rule('Cannot create a login link for an account that has not completed onboarding.');
        }

        $name = Id::make('link');
        $url = "https://connect.stripe.com/express/{$account->id}/{$name}";
        $this->library->add(new Record('login_link', $name, null, ['account' => $account->id, 'expires_at' => Clock::now() + 300]));

        return new Response(200, Specification::complete('login_link', ['object' => 'login_link', 'created' => Clock::now(), 'url' => $url], $version));
    }

    /** Those that somebody asked for, by name and all at once. Stripe also lists those that nobody asked for. */
    private function capabilities(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'GET '.self::PATH.'/{id}/capabilities');
        $account = $this->find($id, $request);
        $all = $this->library->records('capability', $account->id);
        ksort($all);

        return new Response(200, [
            'object' => 'list',
            'data' => array_values(array_map(fn (Record $one): array => $this->capability($account, (string) $one->text('id'), $version)->toArray($version), $all)),
            'has_more' => false,
            'url' => self::PATH."/{$account->id}/capabilities",
        ]);
    }

    /** The capability that a path names. Each one can be asked for, so it exists before that. */
    private function capability(Record $account, string $name, ApiVersion $version): Record
    {
        if (! array_key_exists($name, Specification::inside('account', 'capabilities', $version))) {
            throw StripeError::noSuchCapability($name);
        }

        $capability = $this->library->record('capability', "{$account->id}/{$name}", $account->id) ?? $this->unrequested($account, $name);
        $this->assess($account, $capability, $this->asks($account));

        return $capability;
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
            if ($given['requested'] === true) {
                CapabilityRules::ensureInCountry($name, (string) $account->text('country'), 'capability');
            }
            $this->ensureCapabilities($account, [$name => $given], $account->text('business_type'));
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
        foreach (['return_url', 'refresh_url'] as $name) {
            $given[$name] ?? throw StripeError::missingParameter($name);
        }
        if (($given['type'] ?? null) === 'account_update' && Tree::get($this->library->onAnyAccount('account', $id)->values ?? [], 'controller.requirement_collection') === 'stripe') {
            throw StripeError::rule('The owner of this account changes it in their dashboard. It only takes links of the type account_onboarding.', 'type');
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
        foreach ($off as $name => $component) { // What a component can do unless the request says otherwise. Checked in Stripe test mode on 2027-01-01.
            $component = is_array($component) ? $component : [];
            $isOn = (Tree::map($components, $name)['enabled'] ?? null) === true;
            $features = [];
            foreach (array_keys(Tree::map($component, 'features')) as $feature) {
                $features[$feature] = in_array($feature, ['capture_payments', 'dispute_management', 'refund_management', 'smart_disputes_management'], true)
                    || ($feature === 'external_account_collection' && ($isOn || ! in_array($name, ['balances', 'financial_account', 'payouts'], true)));
            }
            $off[$name] = ($features === [] ? [] : ['features' => $features]) + $component;
        }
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
