<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * Financial accounts, and the book of what moved in and out of them.
 *
 * All of it follows the documentation, because Stripe test mode only has it for accounts with Treasury.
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

    private Resource $accounts;

    public function __construct(private Library $library, private Events $events)
    {
        $this->accounts = new Resource(
            $library, $events, self::ACCOUNT, self::ACCOUNTS, 'fa', 'financial_account',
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
            isListed: function (array $shown, array $given): bool {
                $posted = is_array($given['status_transitions'] ?? null) ? $given['status_transitions']['posted_at'] ?? null : null;

                return Lists::isWithin($posted, is_array($shown['status_transitions']) ? $shown['status_transitions']['posted_at'] ?? 0 : 0);
            },
        );
        $entries = new Resource(
            $this->library, $this->events, self::ENTRY, self::PATH.'/transaction_entries', 'trxne', 'id',
            create: fn (array $given): array => $given, without: ['create'], called: 'treasury transaction entry',
            filters: ['financial_account' => 'financial_account', 'transaction' => 'transaction', 'effective_at' => '', 'order_by' => ''],
            isListed: fn (array $shown, array $given): bool => Lists::isWithin($given['effective_at'] ?? null, $shown['effective_at']),
        );

        return [
            ...$this->accounts->routes(),
            ...$transactions->routes(),
            ...$entries->routes(),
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
                $this->request($account, $given);
                $response = $this->features($account, $version);
                $this->activate($account);

                return $response;
            },
        ];
    }

    public function account(string $id, ?string $owner, int $status = 400): Record
    {
        return $this->library->record(self::ACCOUNT, $id, $owner) ?? throw StripeError::noSuch($status, 'financial account', $id, 'financial_account');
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

    public function ensureFeature(Record $account, string $feature): void
    {
        if (($account->map('_features')[$feature] ?? null) !== 'active') {
            throw StripeError::rule("The financial account {$account->id} needs the feature {$feature} for this. Ask for it in its features.", 'financial_account');
        }
    }

    public function hasFeature(Record $account, string $feature): bool
    {
        return ($account->map('_features')[$feature] ?? null) === 'active';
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
    private function enter(string $id, Record $account, string $type, array $impact): void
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
        if (($given['supported_currencies'] ?? null) !== ['usd']) {
            throw StripeError::rule('A financial account only holds usd.', 'supported_currencies');
        }
        $features = is_array($given['features'] ?? null) ? Library::named($given['features']) : [];
        unset($given['features']);
        $account = $this->library->add(new Record(self::ACCOUNT, Id::make('fa'), $request->account(), [
            ...self::checked($given, $request),
            'active_features' => [], 'pending_features' => [], 'restricted_features' => [],
            'balance' => ['cash' => ['usd' => 0], 'inbound_pending' => ['usd' => 0], 'outbound_pending' => ['usd' => 0]],
            'country' => 'US',
            'financial_addresses' => [],
            'metadata' => $given['metadata'] ?? [],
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
        $account->values = Input::merge($account->values, self::checked($given, $request));
        $this->request($account, $features);
        $response = new Response(200, $account->toArray($version));
        $this->activate($account);

        return $response;
    }

    /** @link https://docs.stripe.com/api/treasury/financial_accounts/close */
    private function close(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        self::checked(Input::read($request, $version, 'POST '.self::ACCOUNTS.'/{id}/close'), $request);
        $account = $this->openAccount($this->account($id, $request->account(), 404)->id, $request->account());
        if (array_filter(self::parts($account)) !== []) {
            throw StripeError::rule('The balance of a financial account has to be zero before you close it.', 'financial_account');
        }
        foreach ($this->library->records('treasury.inbound_transfer', $account->account) as $transfer) {
            if ($transfer->text('financial_account') === $id && $transfer->text('status') === 'processing') {
                throw StripeError::rule("The inbound transfer {$transfer->id} is still on its way.", 'financial_account');
            }
        }
        foreach ($this->library->records(Issuing::CARD, $account->account) as $card) {
            if ($card->text('financial_account') === $id && $card->text('status') !== 'canceled') {
                throw StripeError::rule("The issued card {$card->id} still uses this financial account.", 'financial_account');
            }
        }
        $before = clone $account;
        $account->values = [...$account->values, 'status' => 'closed', 'status_details' => ['closed' => ['reasons' => ['closed_by_platform']]]];
        $this->events->changed(self::ACCOUNT.'.closed', $before, $account);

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
                $features[$feature] = 'pending';
            } elseif ($wanted === false) {
                unset($features[$feature]);
            }
        }
        $this->show($account, $features);
    }

    /** Stripe does this a moment later, and tells about it. */
    private function activate(Record $account): void
    {
        $features = $account->map('_features');
        if (! in_array('pending', $features, true)) {
            return;
        }
        $this->events->afterwards(function () use ($account, $features): void {
            $before = clone $account;
            $this->show($account, array_fill_keys(array_keys($features), 'active'));
            if (isset($features['financial_addresses.aba']) && $account->map('financial_addresses') === []) {
                $number = '00'.random_int(1000000000, 9999999999);
                $account->values['financial_addresses'] = [[
                    'aba' => ['account_holder_name' => 'Jenny Rosen', 'account_number_last4' => substr($number, -4), 'bank_name' => 'STRIPE TEST BANK', 'routing_number' => '0000000001'],
                    'supported_networks' => ['ach', 'us_domestic_wire'],
                    'type' => 'aba',
                ]];
                $account->values['financial_addresses.aba.account_number'] = $number;
            }
            $this->events->changed(self::ACCOUNT.'.features_status_updated', $before, $account);
        });
    }

    /** @param  array<array-key, mixed>  $features */
    private function show(Record $account, array $features): void
    {
        $in = fn (string $status): array => array_values(array_filter(self::ALL_FEATURES, fn (string $feature): bool => ($features[$feature] ?? null) === $status));
        $account->values = [
            ...$account->values,
            '_features' => $features,
            'active_features' => $in('active'),
            'features' => self::tree($features),
            'pending_features' => $in('pending'),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $features
     * @return array<string, mixed>
     */
    private static function tree(array $features): array
    {
        $tree = ['object' => self::FEATURES];
        foreach (self::ALL_FEATURES as $feature) {
            if (! isset($features[$feature])) {
                continue;
            }
            $one = ['requested' => true, 'status' => $features[$feature], 'status_details' => $features[$feature] === 'pending' ? [['code' => 'activating']] : []];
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
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private static function checked(array $given, RecordedRequest $request): array
    {
        if (isset($given['forwarding_settings'])) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'the forwarding_settings parameter');
        }

        return $given;
    }

    /** @return array{cash: int, inbound_pending: int, outbound_pending: int} */
    private static function parts(Record $account): array
    {
        $balance = $account->map('balance');
        $of = fn (string $part): int => is_array($balance[$part] ?? null) && is_int($balance[$part]['usd'] ?? null) ? $balance[$part]['usd'] : 0;

        return ['cash' => $of('cash'), 'inbound_pending' => $of('inbound_pending'), 'outbound_pending' => $of('outbound_pending')];
    }
}
