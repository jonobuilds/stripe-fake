<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * Financial accounts, which hold the money that payouts to other people come from, with every movement on them.
 *
 * It follows the documentation. The errors for unknown IDs were checked in Stripe test mode on 2026-12-29.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/v2/money-management/financial-accounts
 * @link https://docs.stripe.com/treasury/connect/transactions/working-with-transactions
 */
final readonly class MoneyAccounts implements Endpoints
{
    private const PATH = '/v2/money_management';

    private const ACCOUNT = MoneyObjects::MONEY.'financial_account';

    private const ADDRESS = MoneyObjects::MONEY.'financial_address';

    private const CREDIT = MoneyObjects::MONEY.'received_credit';

    private const TRANSACTION = MoneyObjects::MONEY.'transaction';

    private const ENTRY = MoneyObjects::MONEY.'transaction_entry';

    /** Each currency has one country and one kind of bank details: https://docs.stripe.com/treasury/add-funds */
    private const ADDRESSES = ['usd' => ['US', 'aba'], 'gbp' => ['GB', 'sort_code'], 'eur' => ['DE', 'iban']];

    /** @link https://docs.stripe.com/api/v2/money-management/financial-addresses/credit */
    private const NETWORKS = ['usd' => ['ach', 'fedwire', 'rtp'], 'gbp' => ['chaps', 'fps'], 'eur' => ['sepa']];

    /** How long the address of a receipt works. The documentation does not say. */
    private const RECEIPT_LASTS = 3600;

    private const PARTS = ['available', 'inbound_pending', 'outbound_pending'];

    public function __construct(private MoneyObjects $objects) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        $list = fn (string $kind, string $name, ?Closure $isWanted = null, bool $hasReceipt = false): Closure => fn (RecordedRequest $request, ApiVersion $version): Response => $this->objects->list($kind, 'GET '.self::PATH."/{$name}", $request, $version, $isWanted, $hasReceipt ? fn (Record $one): array => $this->withReceipt($one, $version) : null);
        $retrieve = fn (string $kind, string $name): Closure => function (RecordedRequest $request, ApiVersion $version, string $id) use ($kind, $name): Response {
            JsonInput::read($request, $version, 'GET '.self::PATH."/{$name}/{id}");

            return new Response(200, $this->objects->find($kind, $id, $request->account())->toArray($version));
        };

        return [
            'GET '.self::PATH.'/financial_accounts' => function (RecordedRequest $request, ApiVersion $version): Response {
                // "Valid range: 1-20."
                if (is_numeric($request->params['limit'] ?? null) && (int) $request->params['limit'] > 20) {
                    throw UnsupportedRequest::detail($request->method, $request->path, 'a limit above 20');
                }

                return $this->objects->list(
                    self::ACCOUNT, 'GET '.self::PATH.'/financial_accounts', $request, $version,
                    // "If omitted, closed FinancialAccounts are not returned."
                    fn (Record $one, array $given): bool => in_array($one->text('status'), Tree::words($given, 'statuses') ?: ['open', 'pending'], true),
                    fn (Record $one): array => $this->shown($one, $request, $version),
                );
            },
            'GET '.self::PATH.'/financial_accounts/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                JsonInput::read($request, $version, 'GET '.self::PATH.'/financial_accounts/{id}');

                return new Response(200, $this->shown($this->account($id, $request), $request, $version));
            },
            'POST '.self::PATH.'/financial_accounts/{id}' => $this->update(...),
            'GET '.self::PATH.'/financial_addresses' => $list(self::ADDRESS, 'financial_addresses', fn (Record $one, array $given): bool => in_array($given['financial_account'] ?? null, [null, $one->text('financial_account')], true)),
            'GET '.self::PATH.'/financial_addresses/{id}' => $retrieve(self::ADDRESS, 'financial_addresses'),
            'POST '.self::PATH.'/financial_addresses' => $this->address(...),
            'POST '.self::PATH.'/test_helpers/financial_addresses/{id}/credit' => $this->credit(...),
            'GET '.self::PATH.'/received_credits' => $list(self::CREDIT, 'received_credits'),
            'GET '.self::PATH.'/received_credits/{id}' => $retrieve(self::CREDIT, 'received_credits'),
            // Stripe makes these to correct its own mistakes, so there are none here.
            'GET '.self::PATH.'/adjustments' => $list(MoneyObjects::MONEY.'adjustment', 'adjustments'),
            'GET '.self::PATH.'/adjustments/{id}' => $retrieve(MoneyObjects::MONEY.'adjustment', 'adjustments'),
            'GET '.self::PATH.'/transactions' => $list(self::TRANSACTION, 'transactions', fn (Record $one, array $given): bool => in_array($given['financial_account'] ?? null, [null, $one->text('financial_account')], true)
                && (! isset($given['flow']) || in_array($given['flow'], array_diff_key($one->map('flow'), ['type' => 1]), true)), true),
            'GET '.self::PATH.'/transactions/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                JsonInput::read($request, $version, 'GET '.self::PATH.'/transactions/{id}');

                return new Response(200, $this->withReceipt($this->transaction($id, $request), $version));
            },
            'POST '.self::PATH.'/transactions/{id}/refresh_regulatory_receipt' => $this->receipt(...),
            'POST '.self::PATH.'/transactions/{id}' => $this->describe(...),
            'GET '.self::PATH.'/transaction_entries' => $list(self::ENTRY, 'transaction_entries', fn (Record $one, array $given): bool => in_array($given['transaction'] ?? null, [null, $one->text('transaction')], true)),
            'GET '.self::PATH.'/transaction_entries/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                JsonInput::read($request, $version, 'GET '.self::PATH.'/transaction_entries/{id}');

                return new Response(200, ($this->objects->library->record(self::ENTRY, $id, $request->account()) ?? throw StripeError::invalidFields(['id' => 'The TransactionEntry id is invalid.']))->toArray($version));
            },
        ];
    }

    /**
     * There is no endpoint that opens one: https://docs.stripe.com/api/v2/money-management/financial-accounts
     *
     * @param  array<string, int>  $balance  In minor units, by currency.
     */
    public function open(array $balance, string $country, ?string $account): Record
    {
        $opening = [];
        foreach ($balance as $currency => $value) {
            $opening[$currency = strtolower($currency)] = $value;
            if (! isset(self::ADDRESSES[$currency]) || $value < 0) {
                throw new StripeFakeException("A financial account of the fake holds usd, gbp or eur, and no less than nothing. The test gave {$value} {$currency}.");
            }
        }
        if ($opening === []) {
            throw new StripeFakeException('A financial account needs at least one currency, such as [\'usd\' => 10000].');
        }
        $opened = $this->objects->add(self::ACCOUNT, 'fa', $account, [
            'country' => strtoupper($country), 'display_name' => null, 'metadata' => [], 'status' => 'open',
            'storage' => ['deposit_insurance_eligibility' => null, 'holds_currencies' => array_keys($opening)], 'type' => 'storage', 'opening' => $opening,
        ]);

        return $opened;
    }

    public function known(string $id, ?string $account): ?Record
    {
        return $this->objects->library->record(self::ACCOUNT, $id, $account);
    }

    public static function holds(Record $account, string $currency): bool
    {
        return in_array($currency, Tree::words($account->values, 'storage.holds_currencies'), true);
    }

    /** "Error returned when there is no active financial address required for GB and EU OBPs or OBTs." */
    public function hasAddress(Record $account, string $currency): bool
    {
        foreach ($this->objects->library->records(self::ADDRESS, $account->account) as $address) {
            if ($address->text('financial_account') === $account->id && $address->text('settlement_currency') === $currency && $address->text('status') === 'active') {
                return true;
            }
        }

        return false;
    }

    public function available(Record $account, string $currency): int
    {
        return $this->balance($account)['available'][$currency]['value'] ?? 0;
    }

    /**
     * What a flow does to the balance. It adds the first entry of the transaction.
     *
     * @param  string  $flow  Such as outbound_payment.
     * @param  array<string, int>  $impact  By part of the balance.
     */
    public function move(Record $about, string $financialAccount, string $flow, string $category, int $value, string $currency, array $impact, bool $isAsked = true): Record
    {
        $zero = MoneyObjects::amount(0, $currency);
        $transaction = $this->objects->add(self::TRANSACTION, 'trxn', $about->account, [
            'amount' => MoneyObjects::amount($value, $currency), 'balance_impact' => array_fill_keys(self::PARTS, $zero), 'category' => $category, 'counterparty' => null,
            // "When applicable, the description is copied from the flow object when the Transaction is created."
            'description' => $about->text('description'), 'financial_account' => $financialAccount, 'flow' => ['type' => $flow, $flow => $about->id], 'metadata' => [],
            'regulatory_receipt' => ['status' => 'not_applicable', 'url' => null, 'url_expires_at' => null], 'status' => 'pending', 'status_transitions' => ['posted_at' => null, 'void_at' => null],
        ]);
        $this->enter($transaction, $impact);
        $this->objects->tell($transaction, 'created', self::PATH.'/transactions', isAsked: $isAsked);

        return $transaction;
    }

    /**
     * Another entry of the pending transaction of a flow.
     *
     * @param  array<string, int>  $impact
     * @return string|null The ID of the transaction.
     */
    public function settle(Record $about, array $impact): ?string
    {
        $id = null;
        foreach ($this->objects->library->records(self::TRANSACTION, $about->account) as $transaction) {
            if (in_array($about->id, $transaction->map('flow'), true) && $transaction->text('status') === 'pending') {
                $id = $transaction->id;
                $this->enter($transaction, $impact);
                $this->objects->tell($transaction, 'updated', self::PATH.'/transactions', isAsked: false);
            }
        }

        return $id;
    }

    /** @param  array<string, int>  $impact */
    private function enter(Record $transaction, array $impact): void
    {
        $sum = $transaction->map('balance_impact');
        $change = [];
        foreach (self::PARTS as $part) {
            $before = is_array($sum[$part] ?? null) ? $sum[$part] : [];
            $currency = is_string($before['currency'] ?? null) ? $before['currency'] : '';
            $change[$part] = MoneyObjects::amount($impact[$part] ?? 0, $currency);
            $sum[$part] = MoneyObjects::amount((is_int($before['value'] ?? null) ? $before['value'] : 0) + ($impact[$part] ?? 0), $currency);
        }
        $now = JsonInput::moment(Clock::now());
        // "Only `available` is non-zero" is posted, and all zero is void.
        $status = match (true) {
            $sum['inbound_pending']['value'] !== 0 || $sum['outbound_pending']['value'] !== 0 => 'pending',
            $sum['available']['value'] !== 0 => 'posted',
            default => 'void',
        };
        $transaction->values = ['balance_impact' => $sum, 'status' => $status] + ($status === 'pending' ? [] : ['status_transitions' => [
            'posted_at' => $status === 'posted' ? $now : null, 'void_at' => $status === 'void' ? $now : null,
        ]]) + $transaction->values;
        $this->objects->add(self::ENTRY, 'trxne', $transaction->account, ['balance_impact' => $change, 'effective_at' => $now, 'transaction' => $transaction->id, 'transaction_details' => [
            'category' => $transaction->text('category'), 'financial_account' => $transaction->text('financial_account'), 'flow' => $transaction->map('flow'),
        ]]);
    }

    /** @return array<string, array<string, array{value: int, currency: string}>> */
    private function balance(Record $account): array
    {
        $opening = $account->map('opening');
        $sum = [];
        foreach (Tree::words($account->values, 'storage.holds_currencies') as $currency) {
            foreach (self::PARTS as $part) {
                $value = $part === 'available' && is_int($opening[$currency] ?? null) ? $opening[$currency] : 0;
                foreach ($this->objects->library->records(self::TRANSACTION, $account->account) as $transaction) {
                    $impact = Tree::map($transaction->values, "balance_impact.{$part}");
                    if ($transaction->text('financial_account') === $account->id && ($impact['currency'] ?? null) === $currency) {
                        $value += is_int($impact['value'] ?? null) ? $impact['value'] : 0;
                    }
                }
                $sum[$part][$currency] = MoneyObjects::amount($value, $currency);
            }
        }

        return $sum;
    }

    /** @return array<string, mixed> */
    private function shown(Record $account, RecordedRequest $request, ApiVersion $version): array
    {
        $storage = $account->map('storage');
        if (in_array('storage.deposit_insurance_eligibility', Tree::words($request->params, 'include'), true)) {
            // Only dollars in the United States are at a bank with deposit insurance: https://docs.stripe.com/treasury/connect/account-management/financial-accounts
            $storage['deposit_insurance_eligibility'] = $account->text('country') === 'US' && self::holds($account, 'usd') ? [['bank_name' => 'fifth_third', 'currencies' => ['usd'], 'type' => 'fdic_passthrough']] : [];
        }
        $shown = new Record(self::ACCOUNT, $account->id, null, ['balance' => $this->balance($account), 'storage' => $storage] + $account->values);

        return $shown->toArray($version);
    }

    private function account(string $id, RecordedRequest $request): Record
    {
        return $this->known($id, $request->account()) ?? throw StripeError::invalidFields(['id' => 'The FinancialAccount id is invalid.']);
    }

    private function transaction(string $id, RecordedRequest $request): Record
    {
        return $this->objects->library->record(self::TRANSACTION, $id, $request->account()) ?? throw StripeError::invalidFields(['id' => 'The Transaction id is invalid.']);
    }

    /** @link https://docs.stripe.com/api/v2/money-management/financial-accounts/update */
    private function update(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = JsonInput::read($request, $version, 'POST '.self::PATH.'/financial_accounts/{id}');
        $account = $this->account($id, $request);
        $this->ensureLength($request, $given['display_name'] ?? null, 50, 'display_name');
        $account->values = ['metadata' => MoneyObjects::metadata($given, $account)] + array_intersect_key($request->params, ['display_name' => 1]) + $account->values;
        $this->objects->tell($account, 'updated', self::PATH.'/financial_accounts');

        return new Response(200, $this->shown($account, $request, $version));
    }

    /** @link https://docs.stripe.com/api/v2/money-management/transactions/update */
    private function describe(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = JsonInput::read($request, $version, 'POST '.self::PATH.'/transactions/{id}');
        $transaction = $this->transaction($id, $request);
        $this->ensureLength($request, $given['description'] ?? null, 100, 'description');
        $transaction->values = ['metadata' => MoneyObjects::metadata($given, $transaction)] + array_intersect_key($request->params, ['description' => 1]) + $transaction->values;
        $this->objects->tell($transaction, 'updated', self::PATH.'/transactions');

        return new Response(200, $this->withReceipt($transaction, $version));
    }

    /**
     * "No URL will be provided unless you opt in by calling `/refresh_regulatory_receipt`."
     *
     * @link https://docs.stripe.com/api/v2/money-management/transactions/refresh_regulatory_receipt
     */
    private function receipt(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        JsonInput::read($request, $version, 'POST '.self::PATH.'/transactions/{id}/refresh_regulatory_receipt');
        $transaction = $this->transaction($id, $request);
        $transaction->values = ['receipt' => ['url' => 'https://payments.stripe.com/regulatory-receipts/'.Id::make('rcpt'), 'until' => Clock::now() + self::RECEIPT_LASTS]] + $transaction->values;

        return new Response(200, $this->withReceipt($transaction, $version));
    }

    /** @return array<string, mixed> */
    private function withReceipt(Record $transaction, ApiVersion $version): array
    {
        $receipt = $transaction->map('receipt');
        $until = is_int($receipt['until'] ?? null) ? $receipt['until'] : null;
        if ($until === null) {
            return $transaction->toArray($version);
        }
        $status = match (true) {
            $transaction->text('status') === 'pending' => 'pending',
            $until <= Clock::now() => 'url_expired',
            default => 'available',
        };
        $shown = new Record(self::TRANSACTION, $transaction->id, $transaction->account, ['regulatory_receipt' => [
            'status' => $status, 'url' => $status === 'available' ? $receipt['url'] : null, 'url_expires_at' => $status === 'available' ? JsonInput::moment($until) : null,
        ]] + $transaction->values, $transaction->created);

        return $shown->toArray($version);
    }

    private function ensureLength(RecordedRequest $request, mixed $text, int $most, string $name): void
    {
        if (is_string($text) && mb_strlen($text) > $most) {
            throw UnsupportedRequest::detail($request->method, $request->path, "a {$name} of more than {$most} characters");
        }
    }

    /** @link https://docs.stripe.com/api/v2/money-management/financial-addresses/create */
    private function address(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = JsonInput::read($request, $version, 'POST '.self::PATH.'/financial_addresses');
        $account = $this->known(is_string($given['financial_account'] ?? null) ? $given['financial_account'] : '', $request->account()) ?? throw StripeError::invalidFields(['financial_account' => 'Invalid FinancialAccount ID']);
        $currency = Tree::get($given, 'bank_account.currency');
        if (! is_string($currency) || ! isset(self::ADDRESSES[$currency])) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'a financial address without bank_account');
        }
        [$country, $type] = self::ADDRESSES[$currency];
        $wanted = Tree::get($given, 'bank_account.country');
        if (! self::holds($account, $currency)) {
            throw StripeError::documentedBelowV2('financial_account_unsupported_currency', 'Returned when a Financial Account cannot hold the requested settlement currency.');
        }
        if (is_string($wanted) && strtoupper($wanted) !== $country) {
            throw StripeError::documentedBelowV2('unsupported_country_for_bank_account_financial_address', 'Returned when the country is not supported for a bank_account Financial Address with the requested currency.');
        }
        // "By default, each financial account can have one active financial address per currency."
        foreach ($this->objects->library->records(self::ADDRESS, $request->account()) as $other) {
            if ($other->text('financial_account') === $account->id && $other->text('settlement_currency') === $currency) {
                throw StripeError::documentedBelowV2('financial_addresses_creation_limit_exceeded', 'The financial account already has a financial address in this currency.');
            }
        }
        $details = fn (string $number): array => match ($type) {
            'aba' => ['account_holder_name' => '', 'account_number' => $number, 'address' => null, 'bank_name' => '', 'routing_number' => $number === '' ? '' : '110000000'],
            'iban' => ['account_holder_name' => '', 'bank_name' => '', 'iban' => $number === '' ? '' : "DE{$number}"],
            default => ['account_holder_name' => '', 'account_number' => $number, 'sort_code' => $number === '' ? '' : '108800'],
        };
        $address = $this->objects->add(self::ADDRESS, 'finaddr', $request->account(), [
            'bank_account' => ['country' => $country, 'currency' => $currency, 'type' => $type, $type => $details('')],
            'financial_account' => $account->id, 'settlement_currency' => $currency, 'status' => 'pending', 'type' => 'bank_account',
        ]);
        $answer = $address->toArray($version);
        // "A new financial address has a `pending` status while Stripe sets up the bank account." Here that takes no time.
        $number = substr((string) hexdec(substr(hash('sha256', $address->id), 0, 12)).'00000000', 0, 8);
        $address->values = ['status' => 'active', 'bank_account' => [$type => $details($number)] + $address->map('bank_account')] + $address->values;
        $this->objects->tell($address, 'activated', self::PATH.'/financial_addresses', isAsked: false);

        return new Response(200, $answer);
    }

    /** @link https://docs.stripe.com/api/v2/money-management/financial-addresses/credit */
    private function credit(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = JsonInput::read($request, $version, 'POST '.self::PATH.'/test_helpers/financial_addresses/{id}/credit');
        $address = $this->objects->find(self::ADDRESS, $id, $request->account());
        [$value, $currency] = self::asked($given, $request);
        if ($currency !== $address->text('settlement_currency')) {
            throw StripeError::documentedBelowV2('unsupported_currency', 'The currency is not supported for Financial Accounts.');
        }
        $network = is_string($given['network'] ?? null) ? $given['network'] : '';
        if (! in_array($network, self::NETWORKS[$currency] ?? [], true)) {
            throw UnsupportedRequest::detail($request->method, $request->path, "the network {$network} for {$currency}");
        }
        $type = self::ADDRESSES[$currency][1];
        $descriptor = $given['statement_descriptor'] ?? null;
        $credit = $this->objects->add(self::CREDIT, 'rc', $request->account(), [
            'amount' => MoneyObjects::amount($value, $currency), 'amount_received' => MoneyObjects::amount($value, $currency),
            'bank_transfer' => ['financial_address' => $address->id, 'network' => $network, 'originating_bank_account' => ['type' => $type, $type => ['account_holder_name' => null, 'bank_name' => null] + ($type === 'iban' ? ['iban' => null] : ['last4' => null])], 'statement_descriptor' => $descriptor],
            'description' => $descriptor, 'financial_account' => $address->text('financial_account'), 'status' => 'succeeded', 'type' => 'bank_transfer',
            'status_transitions' => ['failed_at' => null, 'returned_at' => null, 'succeeded_at' => JsonInput::moment(Clock::now())],
        ]);
        $transaction = $this->move($credit, (string) $address->text('financial_account'), 'received_credit', 'received_credit', $value, $currency, ['available' => $value], false);
        $this->objects->tell($credit, 'succeeded', self::PATH.'/received_credits', isAsked: false);
        $this->objects->tell($credit, 'available', self::PATH.'/received_credits', ['transaction_id' => $transaction->id], false);

        return new Response(200, Specification::complete(MoneyObjects::MONEY.'financial_address_credit_simulation', ['object' => MoneyObjects::MONEY.'financial_address_credit_simulation', 'status' => 'accepted'], $version));
    }

    /**
     * The amount of a request.
     *
     * @param  array<string, mixed>  $given
     * @return array{int, string}
     */
    public static function asked(array $given, RecordedRequest $request): array
    {
        $value = Tree::get($given, 'amount.value');
        $currency = Tree::get($given, 'amount.currency');
        if (! is_int($value) || ! is_string($currency) || $value < 1) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'an amount without a currency or a value above 0');
        }

        return [$value, strtolower($currency)];
    }
}
