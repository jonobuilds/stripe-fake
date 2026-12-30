<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * Bank accounts that customers connect, to share their balance, their name or their transactions.
 *
 * Sessions were checked in Stripe test mode on 2026-12-29. The accounts follow the documentation, because only a person on Stripe's page can connect one.
 *
 * @internal
 *
 * @link https://docs.stripe.com/financial-connections
 */
final readonly class FinancialConnections implements Deadlines, Endpoints
{
    public const ACCOUNT = 'financial_connections.account';

    private const TRANSACTION = 'financial_connections.transaction';

    private const OWNER = 'financial_connections.account_owner';

    private const OWNERSHIP = 'financial_connections.account_ownership';

    private const SESSION = 'financial_connections.session';

    private const PATH = '/v1/financial_connections';

    /** Which permission of the customer each refresh needs. */
    private const PERMISSIONS = ['balance' => 'balances', 'ownership' => 'ownership', 'transactions' => 'transactions'];

    /** The field that says how the last refresh went. */
    private const REFRESHES = ['balance' => 'balance_refresh', 'ownership' => 'ownership_refresh', 'transactions' => 'transaction_refresh'];

    /** Stripe warns this long before a bank account or its number stops working. */
    private const WARNED_BEFORE = 30 * 86400;

    /** @link https://docs.stripe.com/financial-connections/tokenized-account-numbers#external-bank-accounts */
    public const ENDED = 'tokenized_account_number_deactivated';

    public function __construct(private Library $library, private Events $events, private Vault $vault)
    {
        $vault->connected = $this->paymentMethod(...);
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            ...(new Resource(
                $this->library, $this->events, self::SESSION, self::PATH.'/sessions', 'fcsess', 'session',
                create: $this->session(...), called: 'session', handled: ['return_url'],
            ))->routes(),
            ...(new Resource(
                $this->library, $this->events, self::ACCOUNT, self::PATH.'/accounts', 'fca', 'account',
                create: fn (array $given): array => $given, without: ['create', 'list'], called: 'account',
            ))->routes(),
            ...(new Resource(
                $this->library, $this->events, self::TRANSACTION, self::PATH.'/transactions', 'fctxn', 'transaction',
                create: fn (array $given): array => $given, without: ['create', 'list'], called: 'transaction',
            ))->routes(),
            'GET '.self::PATH.'/accounts' => $this->accounts(...),
            'GET '.self::PATH.'/transactions' => $this->transactions(...),
            'GET '.self::PATH.'/accounts/{id}/owners' => $this->owners(...),
            'POST '.self::PATH.'/accounts/{id}/disconnect' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                Input::read($request, $version, 'POST '.self::PATH.'/accounts/{id}/disconnect');
                $account = $this->account($id, $request->account());
                if ($account->text('status') !== 'disconnected') {
                    $this->disconnect($account);
                }

                return new Response(200, $account->toArray($version));
            },
            'POST '.self::PATH.'/accounts/{id}/refresh' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->change($request, $version, $id, 'refresh', $this->startAll(...)),
            'POST '.self::PATH.'/accounts/{id}/subscribe' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->change($request, $version, $id, 'subscribe', function (Record $account, array $features): void {
                $this->startAll($account, $features);
                $account->values['subscriptions'] = self::sorted([...$account->map('subscriptions'), ...$features]);
            }),
            'POST '.self::PATH.'/accounts/{id}/unsubscribe' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->change($request, $version, $id, 'unsubscribe', function (Record $account, array $features): void {
                $left = array_values(array_diff(self::sorted($account->map('subscriptions')), $features));
                $account->values['subscriptions'] = $left === [] ? null : $left;
            }),
        ];
    }

    public function sessionNamed(string $id): ?Record
    {
        return $this->library->onAnyAccount(self::SESSION, $id);
    }

    public function named(string $id): ?Record
    {
        return $this->library->onAnyAccount(self::ACCOUNT, $id);
    }

    /**
     * A customer connected a bank account on Stripe's page.
     *
     * @param  array<string, mixed>  $details
     */
    public function connect(Record $session, array $details): Record
    {
        $account = $this->library->add(new Record(self::ACCOUNT, Id::make('fca'), $session->account, [
            'category' => 'cash',
            'display_name' => 'Sample Checking Account',
            'institution_name' => 'StripeBank',
            'last4' => '6789',
            'subcategory' => 'checking',
            'supported_payment_method_types' => ['us_bank_account'],
            ...$details,
            'account_holder' => $session->values['account_holder'],
            'permissions' => $session->map('permissions'),
            'status' => 'active',
            '_session' => $session->id,
        ]));
        foreach (array_keys(array_intersect(self::PERMISSIONS, self::sorted($session->map('prefetch')))) as $feature) {
            $this->startRefresh($account, $feature);
        }
        $this->events->afterwards(function () use ($account): void {
            $this->events->record(self::ACCOUNT.'.created', $account);
        });

        return $account;
    }

    /**
     * The bank answered a refresh, or did not.
     *
     * @param  'balance'|'ownership'|'transactions'  $feature
     * @param  array<string, mixed>|null  $values  What changes in the account. Null when the refresh failed.
     */
    public function endRefresh(Record $account, string $feature, ?array $values): void
    {
        $before = clone $account;
        $field = self::REFRESHES[$feature];
        $refresh = [...$account->map($field), 'status' => $values === null ? 'failed' : 'succeeded', 'next_refresh_available_at' => Clock::now()];
        $account->values = [...$account->values, ...$values ?? [], $field => $refresh];
        $history = $account->map('_history');
        foreach (array_reverse(array_keys($history)) as $place) {
            if (is_array($history[$place]) && $history[$place]['type'] === ($feature === 'balance' ? 'balances' : $feature)) {
                $history[$place] = ['status' => $refresh['status'], 'completed_at' => Clock::now(), 'next_refresh_available_at' => Clock::now()] + $history[$place];
                break;
            }
        }
        $account->values['_history'] = $history;
        $this->events->afterwards(fn () => $this->events->changed(self::ACCOUNT.".refreshed_{$feature}", $before, $account));
    }

    /** @param  'active'|'inactive'  $status */
    public function turn(Record $account, string $status): void
    {
        $before = clone $account;
        $account->values['status'] = $status;
        $account->values['status_details'] = null;
        $account->values['_isWarned'] = false;
        $this->events->afterwards(fn () => $this->events->changed(self::ACCOUNT.($status === 'active' ? '.reactivated' : '.deactivated'), $before, $account));
    }

    /** The warnings about bank accounts and their numbers, and the moment itself. */
    public function deadlines(): array
    {
        $deadlines = [];
        foreach ($this->library->everywhere(self::ACCOUNT) as $account) {
            if ($account->text('status') !== 'active') {
                continue;
            }
            $end = $this->lossOf($account);
            if ($end !== null) {
                $deadlines[] = $account->is('_isWarned')
                    ? [$end, fn () => $this->turn($account, 'inactive')]
                    : [max($end - self::WARNED_BEFORE, Clock::now()), fn () => $this->warn($account, '_isWarned', 'upcoming_deactivation')];
            }
            $number = self::numberOf($account);
            $end = $number['expected_expiry_date'];
            if ($end !== null && in_array($number['status'], ['pending', 'transactable'], true)) {
                $deadlines[] = $account->is('_isNumberWarned')
                    ? [$end, fn () => $this->changeNumber($account, ['status' => 'expired'])]
                    : [max($end - self::WARNED_BEFORE, Clock::now()), fn () => $this->warn($account, '_isNumberWarned', 'upcoming_account_number_expiry')];
            }
        }

        return $deadlines;
    }

    /** When the bank will end the connection, as far as Stripe knows. */
    private function lossOf(Record $account): ?int
    {
        $active = $account->map('status_details')['active'] ?? null;

        return is_array($active) && is_int($active['expected_deactivation_date'] ?? null) ? $active['expected_deactivation_date'] : null;
    }

    /** @return array{status: string|null, expected_expiry_date: int|null} The status is null when a test said nothing about the number. */
    public static function numberOf(Record $account): array
    {
        $number = $account->map('account_numbers')[0] ?? null;
        $number = is_array($number) ? $number : [];
        [$status, $end] = [$number['status'] ?? null, $number['expected_expiry_date'] ?? null];

        return ['status' => is_string($status) ? $status : null, 'expected_expiry_date' => is_int($end) ? $end : null];
    }

    private function warn(Record $account, string $flag, string $event): void
    {
        $account->values[$flag] = true;
        $this->events->afterwards(function () use ($account, $event): void {
            $this->events->record(self::ACCOUNT.".{$event}", $account);
        });
    }

    /**
     * Stripe learns when the connection to the bank will end, or that it will not.
     *
     * @link https://docs.stripe.com/financial-connections/webhooks
     */
    public function expectLoss(Record $account, ?int $at, string $cause): void
    {
        $before = clone $account;
        $account->values['status_details'] = $at === null ? null : ['active' => ['action' => 'relink_required', 'cause' => $cause, 'expected_deactivation_date' => $at]];
        $account->values['_isWarned'] = false;
        $this->events->afterwards(fn () => $this->events->changed(self::ACCOUNT.'.expected_deactivation_date_updated', $before, $account));
        if ($at !== null && $at - self::WARNED_BEFORE <= Clock::now()) {
            $this->warn($account, '_isWarned', 'upcoming_deactivation');
        }
    }

    /**
     * The bank gave a number that stands for the real one, and can end.
     *
     * @link https://docs.stripe.com/financial-connections/tokenized-account-numbers
     *
     * @param  array{status?: string, expected_expiry_date?: int|null}  $values
     */
    public function changeNumber(Record $account, array $values): void
    {
        $before = clone $account;
        $old = self::numberOf($account);
        $number = [...$old, 'status' => $old['status'] ?? 'transactable', ...$values, 'identifier_type' => 'tokenized_account_number', 'supported_networks' => ['ach']];
        $account->values['account_numbers'] = [$number];
        if (array_key_exists('expected_expiry_date', $values)) {
            $account->values['_isNumberWarned'] = false;
        }
        $this->events->afterwards(fn () => $this->events->changed(self::ACCOUNT.'.account_numbers_updated', $before, $account));
        $isBlocked = in_array($number['status'], ['deactivated', 'expired'], true);
        foreach ($this->vault->cards($account->account) as $method) {
            if ($method->connected?->id === $account->id && $method->isBlocked !== $isBlocked) {
                $before = clone $method;
                $method->isBlocked = $isBlocked;
                $this->events->afterwards(fn () => $this->events->changed('payment_method.automatically_updated', $before, $method));
            }
        }
        foreach ($this->library->everywhere('bank_account') as $bank) {
            $status = $isBlocked ? self::ENDED : 'new';
            if ($bank->text('_connected') === $account->id && $bank->text('status') !== $status) {
                $before = clone $bank;
                $bank->values['status'] = $status;
                $this->events->afterwards(fn () => $this->events->changed('account.external_account.updated', $before, $bank));
            }
        }
        $end = $number['expected_expiry_date'];
        if (! $isBlocked && $end !== null && ! $account->is('_isNumberWarned') && $end - self::WARNED_BEFORE <= Clock::now()) {
            $this->warn($account, '_isNumberWarned', 'upcoming_account_number_expiry');
        }
    }

    /**
     * A payment method of a bank account that a customer connected. The errors about the account and the name were checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/payment_methods/create#create_payment_method-us_bank_account-financial_connections_account
     */
    public function paymentMethod(string $id, BillingDetails $owner, ?string $account): PaymentMethod
    {
        if (! $owner->has('name')) {
            throw StripeError::missingParameter('billing_details[name]');
        }
        $bank = $this->library->record(self::ACCOUNT, $id, $account) ?? throw StripeError::noSuch(400, 'Financial Connections Account', $id, null);
        if (! in_array('payment_method', $bank->map('permissions'), true) || ! in_array('us_bank_account', $bank->map('supported_payment_method_types'), true)) {
            throw StripeError::rule("The Financial Connections Account {$id} cannot pay. The customer has to give the permission payment_method, and the bank has to support us_bank_account.");
        }
        $method = $this->vault->makeCard(TestBankAccounts::SUCCESS[PaymentTypes::BANK_ACCOUNT], $account);
        $method->billingDetails = $owner;
        $method->connected = $bank;
        $method->isBlocked = in_array(self::numberOf($bank)['status'], ['deactivated', 'expired'], true);

        return $method;
    }

    /**
     * A token for the account, which a connected account can add as an external account.
     *
     * @link https://docs.stripe.com/js/financial_connections/collect_bank_account_token
     */
    public function token(Record $account): Record
    {
        return $this->library->add(new Record('token', Id::make('btok'), $account->account, [
            'bank_account' => ['id' => Id::make('ba'), 'object' => 'bank_account', 'account_type' => $account->text('subcategory') === 'savings' ? 'savings' : 'checking', 'last4' => $account->text('last4'), 'bank_name' => $account->text('institution_name'), 'fingerprint' => ExternalAccounts::fingerprint($account->id),
                'status' => in_array(self::numberOf($account)['status'], ['deactivated', 'expired'], true) ? self::ENDED : 'new', '_connected' => $account->id] + ExternalAccounts::testBank(),
            'client_ip' => null,
            'type' => 'bank_account',
            'used' => false,
        ]));
    }

    /** What was known about the account cannot be read any more. */
    public function disconnect(Record $account): void
    {
        $before = clone $account;
        $account->values = [...$account->values, 'status' => 'disconnected', 'balance' => null, 'ownership' => null, 'subscriptions' => null];
        $this->events->changed(self::ACCOUNT.'.disconnected', $before, $account);
    }

    /**
     * @param  list<array{name: string, email?: string|null, phone?: string|null, raw_address?: string|null}>  $owners
     */
    public function own(Record $account, array $owners): string
    {
        $id = Id::make('fcaowns');
        $all = [];
        foreach ($owners as $owner) {
            $all[] = $this->library->add(new Record(self::OWNER, Id::make('fcaown'), $account->account, [...$owner, 'ownership' => $id, 'refreshed_at' => Clock::now()]));
        }
        $this->library->add(new Record(self::OWNERSHIP, $id, $account->account, [
            'owners' => new Contents(fn (): array => $all, self::PATH."/accounts/{$account->id}/owners?ownership={$id}", hasTotal: false),
            '_account' => $account->id,
        ]));

        return $id;
    }

    /** @param  array<string, mixed>  $given  With the ID of an earlier transaction, that one changes. */
    public function addTransaction(Record $account, array $given): void
    {
        $id = is_string($given['id'] ?? null) ? $given['id'] : Id::make('fctxn');
        unset($given['id']);
        $old = $this->library->record(self::TRANSACTION, $id, $account->account);
        $values = [...$old->values ?? ['currency' => 'usd', 'description' => 'Rocket Rides', 'status' => 'posted', 'transacted_at' => Clock::now()], ...$given];
        $transitions = $old?->map('status_transitions') ?? ['posted_at' => null, 'void_at' => null];
        $field = match ($values['status']) {
            'posted' => 'posted_at',
            'void' => 'void_at',
            default => null,
        };
        if ($field !== null) {
            $transitions[$field] ??= Clock::now();
        }
        $this->library->add(new Record(self::TRANSACTION, $id, $account->account, [
            ...$values,
            'account' => $account->id,
            'status_transitions' => $transitions,
            'transaction_refresh' => $account->map('transaction_refresh')['id'] ?? '',
            'updated' => Clock::now(),
        ]));
    }

    /**
     * Nothing happens while the bank did not answer the last one yet.
     *
     * @param  'balance'|'ownership'|'transactions'  $feature
     */
    public function startRefresh(Record $account, string $feature): void
    {
        $field = self::REFRESHES[$feature];
        $last = $account->map($field);
        if (($last['status'] ?? null) === 'pending') {
            return;
        }
        $before = $account->map('_refreshes');
        $new = ['last_attempted_at' => Clock::now(), 'next_refresh_available_at' => null, 'status' => 'pending'];
        if ($feature === 'transactions') {
            $new = ['id' => Id::make('fctxnref')] + $new;
            $account->values['_refreshes'] = [...$before, $new['id']]; // In their order, for lists of what came after one.
        }
        $account->values[$field] = $new;
        $account->values['_history'] = [...$account->map('_history'), ['id' => $new['id'] ?? Id::make('fcref'), 'type' => $feature === 'balance' ? 'balances' : $feature, 'created' => Clock::now(), 'status' => 'pending'] + $new];
    }

    /** @param  list<'balance'|'ownership'|'transactions'>  $features */
    private function startAll(Record $account, array $features): void
    {
        foreach ($features as $feature) {
            $this->startRefresh($account, $feature);
        }
    }

    public static function isAsked(Record $account, string $feature): bool
    {
        return ($account->map(self::REFRESHES[$feature] ?? '')['status'] ?? null) === 'pending';
    }

    /**
     * @link https://docs.stripe.com/api/financial_connections/sessions/create
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function session(array $given, RecordedRequest $request): array
    {
        $holder = is_array($given['account_holder'] ?? null) ? $given['account_holder'] : [];
        $type = is_string($holder['type'] ?? null) ? $holder['type'] : 'customer';
        $owner = $holder[$type] ?? null;
        if (is_string($owner)) {
            $this->ensureHolder($type, $owner, $request->account());
        } elseif (is_string($holder['customer_account'] ?? null)) {
            CoreAccounts::ensureCustomer($this->library, $holder['customer_account'], 'account_holder[customer_account]');
        } else {
            throw StripeError::missingParameter("account_holder[{$type}]");
        }
        $permissions = self::sorted($given['permissions'] ?? []);
        if ($permissions === []) {
            throw StripeError::missingParameter('permissions');
        }
        $prefetch = self::sorted($given['prefetch'] ?? []);
        if (array_diff($prefetch, $permissions) !== []) {
            throw StripeError::rule('A session can only prefetch what its permissions allow.');
        }
        $wanted = array_filter(is_array($given['filters'] ?? null) ? $given['filters'] : [], fn (mixed $value): bool => $value !== null);
        $filters = $wanted + ['account_subcategories' => null, 'countries' => ['US'], 'country' => 'US', 'require_payment_method_support' => 'none'];
        $countries = $filters['country'] === 'US' ? $filters['countries'] : [$filters['country']]; // A list before 2026-09-30.
        if (array_diff(self::sorted($countries), ['CA', 'US']) !== []) {
            throw StripeError::rule('Financial Connections works with banks in CA and US.', isset($wanted['countries']) ? 'countries' : 'country');
        }
        $manual = is_array($given['manual_entry'] ?? null) ? $given['manual_entry'] : [];
        if (($manual['mode'] ?? null) === 'automatic' && $filters['require_payment_method_support'] === 'none') {
            throw StripeError::rule('Manual entry only goes with filters[require_payment_method_support].', 'manual_entry');
        }
        if (is_array($given['limits'] ?? null) && ($given['limits']['accounts'] ?? 1) < 1) {
            throw StripeError::rule('limits[accounts] has to be 1 or more.', 'limits[accounts]', 'parameter_invalid_integer');
        }
        StripeError::ensureReturnUrl($given['return_url'] ?? null, needsHttps: true);
        unset($given['return_url']);
        $id = Id::make('fcsess');

        return [
            ...$given,
            'id' => $id,
            'accounts' => new Contents(fn (): array => $this->of($id), self::PATH."/accounts?session={$id}"),
            'client_secret' => Id::make('fcsess_client_secret'),
            'filters' => $filters,
            'permissions' => $permissions,
            'prefetch' => $prefetch,
        ];
    }

    /** @param  Closure(Record, list<'balance'|'ownership'|'transactions'>): void  $change */
    private function change(RecordedRequest $request, ApiVersion $version, string $id, string $action, Closure $change): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH."/accounts/{id}/{$action}");
        $account = $this->account($id, $request->account());
        $features = [];
        foreach (is_array($given['features'] ?? null) ? $given['features'] : [] as $feature) {
            if ($feature === 'balance' || $feature === 'ownership' || $feature === 'transactions') {
                $features[] = $feature;
            }
        }
        if ($features === []) {
            throw StripeError::missingParameter('features');
        }
        if ($action !== 'unsubscribe') {
            $status = $account->text('status');
            if ($status !== 'active') {
                throw StripeError::rule("This account is {$status}. The customer has to connect it again first.", 'account');
            }
            foreach ($features as $feature) {
                if (! in_array(self::PERMISSIONS[$feature], $account->map('permissions'), true)) {
                    throw StripeError::rule('The customer did not give the permission '.self::PERMISSIONS[$feature].' for this account.', 'features');
                }
            }
        }
        $change($account, $features);

        return new Response(200, $account->toArray($version));
    }

    private function accounts(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'GET '.self::PATH.'/accounts');
        $session = $given['session'] ?? null;
        if (is_string($session) && $this->library->record(self::SESSION, $session, $request->account()) === null) {
            throw StripeError::noSuch(400, 'session', $session, 'session');
        }
        $holder = is_array($given['account_holder'] ?? null) ? $given['account_holder'] : [];
        foreach (['customer', 'account'] as $type) {
            if (is_string($holder[$type] ?? null)) {
                $this->ensureHolder($type, $holder[$type], $request->account());
            }
        }

        return (new Lists($this->library))->list(
            $request, $version, 'GET '.self::PATH.'/accounts', self::ACCOUNT, ['account_holder' => 'account_holder', 'session' => ''],
            fn (array $shown): bool => ! is_string($session) || array_key_exists(is_string($shown['id']) ? $shown['id'] : '', $this->of($session)),
        );
    }

    private function transactions(RecordedRequest $request, ApiVersion $version): Response
    {
        $endpoint = 'GET '.self::PATH.'/transactions';
        $given = Input::read($request, $version, $endpoint);
        $id = is_string($given['account'] ?? null) ? $given['account'] : '';
        $account = $this->library->record(self::ACCOUNT, $id, $request->account()) ?? throw StripeError::noSuch(400, 'account', $id, 'account');
        $refreshes = $account->map('_refreshes');
        $after = is_array($given['transaction_refresh'] ?? null) ? $given['transaction_refresh']['after'] ?? null : null;
        $new = is_string($after) ? array_slice($refreshes, (int) array_search($after, $refreshes, true) + 1) : $refreshes;

        return (new Lists($this->library))->list(
            $request, $version, $endpoint, self::TRANSACTION, ['account' => 'account', 'transacted_at' => '', 'transaction_refresh' => ''],
            fn (array $shown): bool => Lists::isWithin($given['transacted_at'] ?? null, $shown['transacted_at']) && in_array($shown['transaction_refresh'], $new, true),
        );
    }

    private function owners(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $endpoint = 'GET '.self::PATH.'/accounts/{id}/owners';
        $given = Input::read($request, $version, $endpoint);
        $this->account($id, $request->account());
        $ownership = is_string($given['ownership'] ?? null) ? $given['ownership'] : '';
        if ($this->library->record(self::OWNERSHIP, $ownership, $request->account())?->text('_account') !== $id) {
            throw StripeError::noSuch(400, 'ownership', $ownership, 'ownership');
        }

        return (new Lists($this->library))->list($request, $version, $endpoint, self::OWNER, ['ownership' => 'ownership']);
    }

    private function account(string $id, ?string $account): Record
    {
        return $this->library->record(self::ACCOUNT, $id, $account) ?? throw StripeError::noSuch(404, 'account', $id, 'account');
    }

    private function ensureHolder(string $type, string $id, ?string $account): void
    {
        if ($type === 'customer' && $this->library->find('customer', $id, $account) === null) {
            throw StripeError::noSuchCustomer($id, 400, 'account_holder[customer]');
        }
        if ($type === 'account' && $this->library->onAnyAccount('account', $id) === null) {
            throw StripeError::rule("Your key has no access to the account {$id}, or there is none.", 'account_holder[account]', 'account_invalid');
        }
    }

    /** @return array<string, Record> The accounts of a session. */
    private function of(string $session): array
    {
        return array_filter($this->library->everywhere(self::ACCOUNT), fn (Record $account): bool => $account->text('_session') === $session);
    }

    /** @return list<string> */
    private static function sorted(mixed $names): array
    {
        $names = array_values(array_unique(array_filter(is_array($names) ? $names : [], is_string(...))));
        sort($names);

        return $names;
    }
}
