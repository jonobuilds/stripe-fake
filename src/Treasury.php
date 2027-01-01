<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Financial accounts, and the book of what moved in and out of them.
 *
 * Compared with Stripe test mode in tests/Contract/TreasuryStories.php, except for what a closed account forwards.
 *
 * @internal
 *
 * @link https://docs.stripe.com/treasury/connect/legacy/v1
 */
final readonly class Treasury implements Endpoints
{
    public const ACCOUNT = 'treasury.financial_account';

    public const TRANSACTION = 'treasury.transaction';

    private const ENTRY = 'treasury.transaction_entry';

    private const FEATURES = 'treasury.financial_account_features';

    private const PATH = '/v1/treasury';

    private const ACCOUNTS = '/v1/treasury/financial_accounts';

    /** The features in the order of the documentation. */
    private const ALL_FEATURES = [
        'card_issuing', 'deposit_insurance', 'financial_addresses.aba', 'inbound_transfers.ach', 'intra_stripe_flows',
        'outbound_payments.ach', 'outbound_payments.us_domestic_wire', 'outbound_transfers.ach', 'outbound_transfers.us_domestic_wire',
    ];

    /** The features that each platform restriction switches off, in whole or in part. @link https://docs.stripe.com/treasury/connect/legacy/v1/account-management/financial-account-features#restricted-features */
    private const RESTRICTIONS = [
        'inbound_flows' => ['financial_addresses.aba', 'inbound_transfers.ach', 'intra_stripe_flows'],
        'outbound_flows' => ['financial_addresses.aba', 'intra_stripe_flows', 'outbound_payments.ach', 'outbound_payments.us_domestic_wire', 'outbound_transfers.ach', 'outbound_transfers.us_domestic_wire'],
    ];

    /** An account without anything in this many days closes without saying where later money goes. Checked in Stripe test mode on 2026-12-31. */
    private const QUIET = 75;

    public const HOLDER = 'Jenny Rosen';

    private const ROUTING_NUMBER = '0000000001';

    private Resource $accounts;

    public function __construct(private Library $library, private Events $events)
    {
        $this->accounts = new Resource(
            $library, $events, self::ACCOUNT, self::ACCOUNTS, 'fa', 'id',
            create: fn (array $given): array => $given, without: ['create', 'update'], called: 'financial account', filters: ['status' => 'status'],
        );
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        $transactions = new Resource(
            $this->library, $this->events, self::TRANSACTION, self::PATH.'/transactions', 'trxn', 'id',
            create: fn (array $given): array => $given, without: ['create'], called: 'treasury transaction',
            filters: ['financial_account' => 'financial_account', 'status' => 'status', 'status_transitions' => '', 'order_by' => ''],
            order: fn (array $shown, array $given): mixed => ($given['order_by'] ?? null) === 'posted_at' && is_array($shown['status_transitions']) ? $shown['status_transitions']['posted_at'] : $shown['created'],
            isListed: function (array $shown, array $given): bool {
                $posted = is_array($given['status_transitions'] ?? null) ? $given['status_transitions']['posted_at'] ?? null : null;

                return Lists::isWithin($posted, is_array($shown['status_transitions']) ? $shown['status_transitions']['posted_at'] ?? 0 : 0);
            },
        );
        $entries = new Resource(
            $this->library, $this->events, self::ENTRY, self::PATH.'/transaction_entries', 'trxne', 'id',
            create: fn (array $given): array => $given, without: ['create'], called: 'treasury transaction entry',
            filters: ['financial_account' => 'financial_account', 'transaction' => 'transaction', 'effective_at' => '', 'order_by' => ''],
            order: fn (array $shown, array $given): mixed => $shown[($given['order_by'] ?? null) === 'effective_at' ? 'effective_at' : 'created'],
            isListed: fn (array $shown, array $given): bool => Lists::isWithin($given['effective_at'] ?? null, $shown['effective_at']),
        );

        return [
            ...$this->accounts->routes(),
            ...$this->checked([...$transactions->routes(), ...$entries->routes()]),
            'POST '.self::ACCOUNTS => $this->open(...),
            'POST '.self::ACCOUNTS.'/{id}' => $this->update(...),
            'POST '.self::ACCOUNTS.'/{id}/close' => $this->close(...),
            'GET '.self::ACCOUNTS.'/{id}/features' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                Input::read($request, $version, 'GET '.self::ACCOUNTS.'/{id}/features');

                return $this->features($this->account($id, $request->account(), 404), $version);
            },
            'POST '.self::ACCOUNTS.'/{id}/features' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                $given = Input::read($request, $version, 'POST '.self::ACCOUNTS.'/{id}/features');
                $account = $this->account($id, $request->account(), 404);
                $before = clone $account;
                $this->request($account, $given);
                $this->tellFeatures($before, $account);
                $response = $this->features($account, $version);
                $this->activate($account);

                return $response;
            },
        ];
    }

    /**
     * Lists that only take what there is. Checked in Stripe test mode on 2027-01-01.
     *
     * @param  array<string, Closure(RecordedRequest, ApiVersion, string, string): Response>  $routes
     * @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response>
     */
    public function checked(array $routes): array
    {
        foreach ($routes as $endpoint => $answer) {
            if (str_starts_with($endpoint, 'GET ') && ! str_contains($endpoint, '{')) {
                $routes[$endpoint] = function (RecordedRequest $request, ApiVersion $version, string $id = '', string $other = '') use ($endpoint, $answer): Response {
                    $given = Input::read($request, $version, $endpoint);
                    if (isset($given['financial_account'])) {
                        $this->account(is_string($given['financial_account']) ? $given['financial_account'] : '', $request->account());
                    }
                    if (is_string($given['transaction'] ?? null) && $this->library->record(self::TRANSACTION, $given['transaction'], $request->account()) === null) {
                        throw StripeError::noSuch(400, 'transaction', $given['transaction'], 'transaction');
                    }
                    $params = Parameters::ofPage($request);
                    Lists::range($params, 'effective_at');
                    if (is_array($request->params['status_transitions'] ?? null)) {
                        Lists::range($params->nested('status_transitions', null), 'posted_at');
                    }
                    TreasuryRules::ensureOrder($given);

                    return $answer($request, $version, $id, $other);
                };
            }
        }

        return $routes;
    }

    public function account(string $id, ?string $owner, int $status = 400): Record
    {
        return $this->library->record(self::ACCOUNT, $id, $owner) ?? throw StripeError::noSuch($status, 'financial_account', $id, $status === 404 ? 'id' : 'financial_account');
    }

    /** The account of a flow, which has to be open. */
    public function openAccount(mixed $id, ?string $owner): Record
    {
        $account = $this->account(is_string($id) ? $id : '', $owner);
        if ($account->text('status') !== 'open') {
            throw StripeError::rule("The financial account {$account->id} is closed.", 'financial_account');
        }

        return $account;
    }

    /** @param  'inbound_flows'|'outbound_flows'|null  $direction  Which way the money goes. */
    public function ensureFeature(Record $account, string $feature, ?string $direction = null): void
    {
        if (($account->map('_features')[$feature] ?? null) !== 'active') {
            $part = explode('.', $feature)[0];
            throw StripeError::rule("The FinancialAccount ({$account->id}) has not requested access to `{$feature}`. Request the {$part} feature through /v1/treasury/financial_accounts/{$account->id}/features and try again.", 'financial_account');
        }
        if ($direction !== null && self::isRestricted($account, $direction) && in_array($feature, self::RESTRICTIONS[$direction], true)) {
            throw StripeError::rule("The platform_restrictions of the financial account {$account->id} have {$direction} restricted, so it has no {$feature}.", 'financial_account');
        }
    }

    /** @param  'inbound_flows'|'outbound_flows'  $direction */
    public static function isRestricted(Record $account, string $direction): bool
    {
        return ($account->map('platform_restrictions')[$direction] ?? null) === 'restricted';
    }

    /** The financial account that a bank account of payouts and top-ups is, or null when it is at another bank. */
    public function behind(Record $bank): ?Record
    {
        foreach ($this->library->everywhere(self::ACCOUNT) as $account) {
            $number = $account->text('financial_addresses.aba.account_number');
            if ($number !== null && ExternalAccounts::fingerprint(self::ROUTING_NUMBER." {$number}") === $bank->text('fingerprint')) {
                return $account;
            }
        }

        return null;
    }

    /** @return array<string, mixed> The bank account that a financial account is for payouts and top-ups. */
    public function asBank(Record $account): array
    {
        $number = $account->text('financial_addresses.aba.account_number') ?? throw new StripeFakeException("The financial account {$account->id} has no account number. Give it the feature financial_addresses.aba first.");

        return [...ExternalAccounts::testBank(), 'fingerprint' => ExternalAccounts::fingerprint(self::ROUTING_NUMBER." {$number}"), 'last4' => substr($number, -4), 'routing_number' => self::ROUTING_NUMBER];
    }

    public function named(string $id): ?Record
    {
        return $this->library->onAnyAccount(self::ACCOUNT, $id);
    }

    public function cash(Record $account): int
    {
        return self::parts($account)['cash'];
    }

    /**
     * What a flow does to the balance. The numbers say how much cash and money on its way there is more or less.
     *
     * @param  array{cash?: int, inbound_pending?: int, outbound_pending?: int}  $impact
     * @param  'open'|'posted'  $status
     */
    public function begin(Record $account, string $flowType, string $flow, int $amount, string $description, string $status, array $impact, ?string $entry = null): string
    {
        $id = Id::make('trxn');
        $this->library->add(new Record(self::TRANSACTION, $id, $account->account, [
            'amount' => $amount,
            'balance_impact' => ['cash' => 0, 'inbound_pending' => 0, 'outbound_pending' => 0],
            'currency' => 'usd',
            'description' => $description,
            'entries' => new Contents(fn (): array => array_filter($this->library->records(self::ENTRY, $account->account), fn (Record $one): bool => $one->text('transaction') === $id), self::PATH."/transaction_entries?transaction={$id}", hasTotal: false),
            'financial_account' => $account->id,
            'flow' => $flow,
            'flow_type' => $flowType,
            'status' => $status,
            'status_transitions' => ['posted_at' => $status === 'posted' ? Clock::now() : null, 'void_at' => null],
        ]));
        $this->enter($id, $account, $entry ?? $flowType, $impact);

        return $id;
    }

    /** A transaction that is still open is about more or less money. */
    public function adjust(string $id, int $amount): void
    {
        $transaction = $this->library->onAnyAccount(self::TRANSACTION, $id);
        if ($transaction !== null) {
            $transaction->values['amount'] = $transaction->number('amount') + $amount;
        }
    }

    /**
     * The next thing that happens to money on its way.
     *
     * @param  array{cash?: int, inbound_pending?: int, outbound_pending?: int}  $impact
     * @param  'posted'|'void'  $status
     */
    public function end(string $id, string $entry, string $status, array $impact, Record $account): void
    {
        $transaction = $this->library->onAnyAccount(self::TRANSACTION, $id);
        if ($transaction === null) {
            return;
        }
        $transaction->values['status'] = $status;
        $transaction->values['status_transitions'] = [...$transaction->map('status_transitions'), $status === 'posted' ? 'posted_at' : 'void_at' => Clock::now()];
        $this->enter($id, $account, $entry, $impact);
    }

    /** The flow of a transaction shows in its details when a request expands them. */
    public function attach(string $id, Record $flow): void
    {
        $transaction = $this->library->onAnyAccount(self::TRANSACTION, $id);
        if ($transaction === null) {
            return;
        }
        $type = (string) $transaction->text('flow_type');
        $transaction->values['flow_details'] = ['type' => $type, $type => $flow];
        foreach ($this->library->records(self::ENTRY, $transaction->account) as $entry) {
            if ($entry->text('transaction') === $id) {
                $entry->values['flow_details'] = $transaction->values['flow_details'];
            }
        }
    }

    /** @param  array{cash?: int, inbound_pending?: int, outbound_pending?: int}  $impact */
    public function enter(string $id, Record $account, string $type, array $impact): void
    {
        $transaction = $this->library->onAnyAccount(self::TRANSACTION, $id);
        if ($transaction === null) {
            return;
        }
        $impact += ['cash' => 0, 'inbound_pending' => 0, 'outbound_pending' => 0];
        $this->library->add(new Record(self::ENTRY, Id::make('trxne'), $account->account, [
            'balance_impact' => $impact,
            'currency' => 'usd',
            'effective_at' => Clock::now(),
            'financial_account' => $account->id,
            'flow' => $transaction->text('flow'),
            'flow_details' => $transaction->values['flow_details'] ?? null,
            'flow_type' => $transaction->text('flow_type'),
            'transaction' => $id,
            'type' => $type,
        ]));
        $parts = self::parts($account);
        $sum = $transaction->map('balance_impact');
        $balance = [];
        foreach ($parts as $part => $amount) {
            $balance[$part] = ['usd' => $amount + $impact[$part]];
            $sum[$part] = (is_int($sum[$part] ?? null) ? $sum[$part] : 0) + $impact[$part];
        }
        $account->values['balance'] = $balance;
        $transaction->values['balance_impact'] = $sum;
    }

    /** @link https://docs.stripe.com/api/treasury/financial_accounts/create */
    private function open(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::ACCOUNTS);
        foreach (is_array($given['supported_currencies'] ?? null) ? $given['supported_currencies'] : [] as $place => $currency) {
            $currency = is_string($currency) ? $currency : '';
            Currencies::ensure($currency, "supported_currencies[{$place}]", Currencies::isKnown($currency) ? null : 'usd');
            if (strtolower($currency) !== 'usd') {
                throw StripeError::rule("{$currency} is not yet supported on financial accounts. Please try again with one of the following currencies which financial accounts currently support: usd.", 'supported_currencies');
            }
        }
        $features = is_array($given['features'] ?? null) ? Library::named($given['features']) : [];
        unset($given['features']);
        $account = $this->library->add(new Record(self::ACCOUNT, Id::make('fa'), $request->account(), [
            ...$given,
            'active_features' => [], 'pending_features' => [], 'restricted_features' => [],
            'balance' => ['cash' => ['usd' => 0], 'inbound_pending' => ['usd' => 0], 'outbound_pending' => ['usd' => 0]],
            'country' => 'US',
            'financial_addresses' => [],
            'metadata' => $given['metadata'] ?? [],
            'platform_restrictions' => (is_array($given['platform_restrictions'] ?? null) ? $given['platform_restrictions'] : []) + ['inbound_flows' => 'unrestricted', 'outbound_flows' => 'unrestricted'],
            'status' => 'open',
            'status_details' => ['closed' => null],
        ]));
        $this->request($account, $features);
        $this->events->record(self::ACCOUNT.'.created', $account);
        $response = new Response(200, $account->toArray($version));
        $this->activate($account);

        return $response;
    }

    /** @link https://docs.stripe.com/api/treasury/financial_accounts/update */
    private function update(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::ACCOUNTS.'/{id}');
        $account = $this->account($id, $request->account(), 404);
        $features = is_array($given['features'] ?? null) ? Library::named($given['features']) : [];
        unset($given['features']);
        if (isset($given['forwarding_settings']) && $account->text('status') !== 'closed') {
            throw StripeError::rule('You can update `forwarding_settings` only after the FinancialAccount is closed.');
        }
        $this->forward($given, $account);
        unset($given['forwarding_settings']);
        $addresses = is_array($features['financial_addresses'] ?? null) ? $features['financial_addresses']['aba'] ?? null : null;
        if (is_array($addresses) && ($addresses['requested'] ?? null) === false && ($account->map('_features')['financial_addresses.aba'] ?? null) === 'active') {
            throw StripeError::rule('The financial_addresses.aba feature cannot be unrequested once it has been activated.');
        }
        $before = clone $account;
        $account->values = Input::merge($account->values, $given);
        $this->request($account, $features);
        $this->tellFeatures($before, $account);
        $response = new Response(200, $account->toArray($version));
        $this->activate($account);

        return $response;
    }

    /** @link https://docs.stripe.com/api/treasury/financial_accounts/close */
    private function close(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::ACCOUNTS.'/{id}/close');
        $account = $this->account($id, $request->account(), 404);
        if ($account->text('status') !== 'open') { // Once more does nothing. Checked in Stripe test mode on 2026-12-31.
            return new Response(200, $account->toArray($version));
        }
        $isUsed = array_filter($this->library->records(self::TRANSACTION, $account->account), fn (Record $one): bool => $one->text('financial_account') === $id && $one->created > Clock::now() - self::QUIET * 86400) !== [];
        if ($isUsed && ! is_array($given['forwarding_settings'] ?? null) && $account->map('_forwards') === []) {
            throw StripeError::rule('You cannot close an account that has activity in the past '.self::QUIET.' days without providing forwarding_settings.');
        }
        if (array_filter(self::parts($account)) !== []) {
            throw StripeError::rule('The balance of a financial account has to be zero before you close it.');
        }
        foreach ($this->library->records('treasury.inbound_transfer', $account->account) as $transfer) {
            if ($transfer->text('financial_account') === $id && $transfer->text('status') === 'processing') {
                throw StripeError::rule("The inbound transfer {$transfer->id} is still on its way.");
            }
        }
        $this->forward($given, $account);
        $before = clone $account;
        $this->show($account, []);
        $account->values = [
            ...$account->values,
            'restricted_features' => [...$before->map('active_features'), ...$before->map('restricted_features')],
            'status' => 'closed',
            'status_details' => ['closed' => ['reasons' => ['closed_by_platform']]],
        ];
        $this->events->record(self::ACCOUNT.'.closed', $account);
        $this->tellFeatures($before, $account);
        foreach ($this->library->records(Issuing::CARD, $account->account) as $card) { // Checked in Stripe test mode on 2026-12-31.
            if ($card->text('financial_account') === $id && $card->text('status') !== 'canceled') {
                $old = clone $card;
                $card->values['status'] = 'canceled';
                $this->events->afterwards(fn () => $this->events->changed('issuing_card.updated', $old, $card));
            }
        }

        return new Response(200, $account->toArray($version));
    }

    /**
     * What an application asks for has to be activated by Stripe first.
     *
     * @param  array<string, mixed>  $given
     */
    private function request(Record $account, array $given): void
    {
        $features = $account->map('_features');
        foreach (self::ALL_FEATURES as $feature) {
            [$group, $name] = [...explode('.', $feature), null];
            $one = $given[$group] ?? null;
            $one = $name === null || ! is_array($one) ? $one : $one[$name] ?? null;
            $wanted = is_array($one) ? $one['requested'] ?? null : null;
            if ($wanted === true && ($features[$feature] ?? null) !== 'active') {
                $features[$feature] = $feature === 'intra_stripe_flows' ? 'active' : 'pending'; // It needs nobody but Stripe. Checked in Stripe test mode on 2026-12-31.
            } elseif ($wanted === false) {
                unset($features[$feature]);
            }
        }
        $this->show($account, $features);
    }

    /** Tells which features became active, pending or restricted, and nothing else. Checked in Stripe test mode on 2026-12-31. */
    private function tellFeatures(Record $before, Record $account): void
    {
        $old = clone $account;
        $old->values = [...$old->values, ...array_intersect_key($before->values, ['active_features' => 1, 'pending_features' => 1, 'restricted_features' => 1])];
        if ($before->map('active_features') !== $account->map('active_features') || $before->map('restricted_features') !== $account->map('restricted_features')) {
            $this->events->changed(self::ACCOUNT.'.features_status_updated', $old, $account);
        }
    }

    /** Stripe does this a moment later, and tells about it. */
    private function activate(Record $account): void
    {
        $features = $account->map('_features');
        if (! in_array('pending', $features, true) && ! $this->needsNumber($account)) {
            return;
        }
        $this->events->afterwards(function () use ($account, $features): void {
            $before = clone $account;
            $this->show($account, array_fill_keys(array_keys($features), 'active'));
            if ($this->needsNumber($account)) {
                $number = '00'.random_int(1000000000, 9999999999);
                $account->values['financial_addresses'] = [[
                    'aba' => ['account_holder_name' => self::HOLDER, 'account_number_last4' => substr($number, -4), 'bank_name' => 'STRIPE TEST BANK', 'routing_number' => self::ROUTING_NUMBER],
                    'supported_networks' => ['ach', 'us_domestic_wire', 'rtp'],
                    'type' => 'aba',
                ]];
                $account->values['financial_addresses.aba.account_number'] = $number;
            }
            $this->tellFeatures($before, $account);
        });
    }

    /** "If the financial_address.aba feature is restricted during financial account creation, no financial address is created until the restriction is lifted." */
    private function needsNumber(Record $account): bool
    {
        return isset($account->map('_features')['financial_addresses.aba']) && $account->map('financial_addresses') === []
            && ! self::isRestricted($account, 'inbound_flows') && ! self::isRestricted($account, 'outbound_flows');
    }

    /** @param  array<array-key, mixed>  $features */
    private function show(Record $account, array $features): void
    {
        if ($account->text('status') === 'closed') { // It keeps what it was closed with.
            return;
        }
        $restrictions = [];
        foreach (self::RESTRICTIONS as $direction => $restricted) {
            foreach (self::isRestricted($account, $direction) ? $restricted : [] as $feature) {
                $restrictions[$feature][] = ['code' => 'restricted_by_platform', 'resolution' => 'remove_restriction', 'restriction' => $direction];
            }
        }
        $shown = [];
        foreach ($features as $feature => $status) {
            $shown[$feature] = isset($restrictions[$feature]) ? 'restricted' : $status;
        }
        $in = fn (string $status): array => array_values(array_filter(self::ALL_FEATURES, fn (string $feature): bool => ($shown[$feature] ?? null) === $status));
        $account->values = [
            ...$account->values,
            '_features' => $features,
            'active_features' => $in('active'),
            'features' => self::tree($shown, $restrictions),
            'pending_features' => $in('pending'),
            'restricted_features' => $in('restricted'),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $features
     * @param  array<string, list<array<string, string>>>  $restrictions
     * @return array<string, mixed>
     */
    private static function tree(array $features, array $restrictions): array
    {
        $tree = ['object' => self::FEATURES];
        foreach (self::ALL_FEATURES as $feature) {
            if (! isset($features[$feature])) {
                continue;
            }
            $one = ['requested' => true, 'status' => $features[$feature], 'status_details' => $restrictions[$feature] ?? ($features[$feature] === 'pending' ? [['code' => 'activating']] : [])];
            [$group, $name] = [...explode('.', $feature), null];
            if ($name === null) {
                $tree[$group] = $one;
            } else {
                $tree[$group] = [...is_array($tree[$group] ?? null) ? $tree[$group] : [], $name => $one];
            }
        }

        return $tree;
    }

    private function features(Record $account, ApiVersion $version): Response
    {
        return new Response(200, Specification::complete(self::FEATURES, $account->map('features'), $version));
    }

    /**
     * Where Stripe sends what reaches the account after it closed.
     *
     * @link https://docs.stripe.com/treasury/connect/legacy/v1/account-management/financial-accounts#handle-transactions-on-closed-accounts
     *
     * @param  array<string, mixed>  $given
     */
    private function forward(array $given, Record $account): void
    {
        $settings = $given['forwarding_settings'] ?? null;
        if (! is_array($settings)) {
            return;
        }
        $type = $settings['type'] === 'financial_account' ? 'financial_account' : 'payment_method';
        $id = is_string($settings[$type] ?? null) ? $settings[$type] : throw StripeError::missingParameter("forwarding_settings[{$type}]");
        if ($type === 'financial_account') {
            $this->named($id) ?? throw StripeError::noSuch(400, 'financial account', $id, 'forwarding_settings[financial_account]');
        } elseif (! str_starts_with($id, 'pm_usBankAccount') && $this->library->find('payment_method', $id, $account->account) === null) {
            throw StripeError::noSuch(400, 'PaymentMethod', $id, 'forwarding_settings[payment_method]');
        }
        $account->values['_forwards'] = [$type => $id];
    }

    /**
     * Where money goes that reaches a closed account.
     *
     * @return Record|string|null Another financial account, the ID of a payment method, or nothing.
     */
    public function forwarding(Record $account): Record|string|null
    {
        $settings = $account->map('_forwards');
        $id = $settings['financial_account'] ?? $settings['payment_method'] ?? null;

        return ! is_string($id) || $account->text('status') === 'open' ? null : (isset($settings['financial_account']) ? $this->named($id) : $id);
    }

    /** Whether money can reach the account, or go on from there. */
    public function isReachable(Record $account): bool
    {
        return $account->text('status') === 'open' || $this->forwarding($account) !== null;
    }

    /** @return array{cash: int, inbound_pending: int, outbound_pending: int} */
    private static function parts(Record $account): array
    {
        $balance = $account->map('balance');
        $of = fn (string $part): int => is_array($balance[$part] ?? null) && is_int($balance[$part]['usd'] ?? null) ? $balance[$part]['usd'] : 0;

        return ['cash' => $of('cash'), 'inbound_pending' => $of('inbound_pending'), 'outbound_pending' => $of('outbound_pending')];
    }
}
