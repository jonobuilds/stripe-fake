<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * Money on its way in or out of a financial account: transfers, payments, what others send or take, and what goes back.
 *
 * Compared with Stripe test mode in tests/Contract/TreasuryStories.php. Stripe's own test helpers say what becomes of a transfer. When a test lets time pass, the bank account decides.
 *
 * @internal
 *
 * @link https://docs.stripe.com/treasury/connect/legacy/v1/moving-money
 */
final readonly class TreasuryFlows implements Deadlines, Endpoints
{
    private const PATH = '/v1/treasury';

    private const HELPERS = '/v1/test_helpers/treasury';

    private const INBOUND = 'inbound_transfer';

    private const PAYMENT = 'outbound_payment';

    private const TRANSFER = 'outbound_transfer';

    private const CREDIT = 'received_credit';

    private const DEBIT = 'received_debit';

    private const CREDIT_REVERSAL = 'credit_reversal';

    private const DEBIT_REVERSAL = 'debit_reversal';

    /** The start of the IDs. */
    private const IDS = [self::INBOUND => 'ibt', self::PAYMENT => 'obp', self::TRANSFER => 'obt', self::CREDIT => 'rc', self::DEBIT => 'rd', self::CREDIT_REVERSAL => 'credrev', self::DEBIT_REVERSAL => 'debrev'];

    /** The bank accounts of Stripe's test payment methods, by the end of their names: the number, and what happens. */
    private const BANKS = [
        '' => ['000123456789', null],
        'success' => ['000123456789', null],
        'processing' => ['000000000009', 'processing'],
        'internalFailure' => ['000000000234', 'other'],
        'canceledByUser' => ['000000000123', 'canceled'],
        'expectedArrivalDateUpdated' => ['000123457890', 'later'],
        'accountClosed' => ['000111111113', 'account_closed'],
        'noAccount' => ['000111111116', 'no_account'],
        'invalidAccountNumber' => ['000111111119', 'invalid_account_number'],
        'insufficientFunds' => ['000222222227', 'insufficient_funds'],
        'debitNotAuthorized' => ['000333333335', 'debit_not_authorized'],
        'dispute' => ['000555555559', 'dispute'],
    ];

    /** After how many seconds test mode decides about money on its way, about. Checked on 2026-12-31. */
    private const SOON = 5;

    private const DAY = 86400;

    /** For how long money that came or went by ACH can go back. Checked in Stripe test mode on 2026-12-31. */
    private const REVERSIBLE = 129600;

    private const FROM_PAYMENTS = ['balance' => 'payments', 'billing_details' => ['address' => self::NO_ADDRESS, 'email' => null, 'name' => null], 'type' => 'balance'];

    public const NO_ADDRESS = ['city' => null, 'country' => null, 'line1' => null, 'line2' => null, 'postal_code' => null, 'state' => null];

    public function __construct(private Library $library, private Events $events, private Treasury $treasury) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        $routes = [];
        foreach (self::IDS as $flow => $prefix) {
            $routes += (new Resource(
                $this->library, $this->events, "treasury.{$flow}", self::PATH."/{$flow}s", $prefix, 'id',
                create: fn (array $given): array => $given, without: ['create'], called: str_replace('_', ' ', $flow),
                filters: ['financial_account' => 'financial_account', 'status' => 'status', 'customer' => 'customer', 'linked_flows' => 'linked_flows', 'received_credit' => 'received_credit', 'received_debit' => 'received_debit', 'resolution' => ''],
                isListed: fn (array $shown, array $given): bool => ! isset($given['resolution'])
                    || (is_array($shown['linked_flows'] ?? null) && isset($shown['linked_flows']['issuing_dispute']) && $shown['status'] === ($given['resolution'] === 'won' ? 'succeeded' : 'failed')),
            ))->routes();
        }
        $routes = $this->treasury->checked($routes);
        $on = fn (string $flow, string $path, string $endpoint, Closure $do): array => ["POST {$path}/{$flow}s/{id}{$endpoint}" => function (RecordedRequest $request, ApiVersion $version, string $id) use ($flow, $path, $endpoint, $do): Response {
            $given = Input::read($request, $version, "POST {$path}/{$flow}s/{id}{$endpoint}");
            TreasuryRules::ensureOneNetwork($request);
            $record = $this->library->record("treasury.{$flow}", $id, $request->account()) ?? throw StripeError::noSuch(404, str_replace('_', ' ', $flow), $id, 'id');
            $do($record, $given);

            return new Response(200, $record->toArray($version));
        }];
        foreach ([self::PAYMENT, self::TRANSFER] as $flow) {
            $routes = [
                ...$routes,
                "POST /v1/treasury/{$flow}s" => fn (RecordedRequest $request, ApiVersion $version): Response => $this->send($request, $version, $flow),
                ...$on($flow, self::PATH, '/cancel', fn (Record $out) => $this->stop($out, 'canceled')),
                ...$on($flow, self::HELPERS, '/fail', fn (Record $out) => $this->stop($out, 'failed')),
                ...$on($flow, self::HELPERS, '/post', fn (Record $out) => $this->post($out)),
                ...$on($flow, self::HELPERS, '/return', fn (Record $out, array $given) => $this->giveBack($out, self::code($given['returned_details'] ?? null) ?? 'no_account')),
                ...$on($flow, self::HELPERS, '', fn (Record $out, array $given) => $this->track($out, $given['tracking_details'] ?? null)),
            ];
        }

        return [
            ...$routes,
            'POST '.self::PATH.'/inbound_transfers' => $this->pull(...),
            ...$on(self::INBOUND, self::PATH, '/cancel', fn (Record $in) => $this->finish($in, 'canceled')),
            ...$on(self::INBOUND, self::HELPERS, '/fail', fn (Record $in, array $given) => $this->finish($in, 'failed', self::code($given['failure_details'] ?? null) ?? 'insufficient_funds')),
            ...$on(self::INBOUND, self::HELPERS, '/succeed', fn (Record $in) => $this->finish($in, 'succeeded')),
            ...$on(self::INBOUND, self::HELPERS, '/return', fn (Record $in) => $this->pullBack($in)),
            'POST '.self::HELPERS.'/received_credits' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->receive($request, $version, self::CREDIT),
            'POST '.self::HELPERS.'/received_debits' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->receive($request, $version, self::DEBIT),
            'POST '.self::PATH.'/credit_reversals' => $this->reverseCredit(...),
            'POST '.self::PATH.'/debit_reversals' => $this->reverseDebit(...),
        ];
    }

    /** What the bank accounts and the networks do by themselves. */
    public function deadlines(): array
    {
        $deadlines = [];
        foreach ([self::PAYMENT, self::TRANSFER, self::INBOUND, self::CREDIT_REVERSAL, self::DEBIT_REVERSAL] as $flow) {
            foreach ($this->library->everywhere("treasury.{$flow}") as $record) {
                $time = $record->values['_due'] ?? null;
                if (is_int($time)) {
                    $deadlines[] = [$time, function () use ($record, $flow): void {
                        unset($record->values['_due']);
                        $this->events->afterwards(fn () => match ($flow) {
                            self::INBOUND => $this->arrive($record),
                            self::CREDIT_REVERSAL => $this->endReversal($record, 'posted'),
                            self::DEBIT_REVERSAL => $this->endReversal($record, 'succeeded'),
                            default => $this->leave($record),
                        });
                    }];
                }
            }
        }

        return $deadlines;
    }

    /**
     * Money goes to a bank account, or at once to another financial account.
     *
     * @link https://docs.stripe.com/api/treasury/outbound_payments/create
     * @link https://docs.stripe.com/api/treasury/outbound_transfers/create
     */
    private function send(RecordedRequest $request, ApiVersion $version, string $flow): Response
    {
        TreasuryRules::ensureOneDestination($request, $flow === self::PAYMENT);
        $given = Input::read($request, $version, 'POST '.self::PATH."/{$flow}s");
        if (is_string($given['customer'] ?? null) && $this->library->find('customer', $given['customer'], $request->account()) === null) {
            throw StripeError::noSuchCustomer($given['customer'], 400, 'customer');
        }
        [$account, $amount] = $this->start($given, $request);
        TreasuryRules::ensureDestination($given, $flow === self::PAYMENT);
        $data = is_array($given['destination_payment_method_data'] ?? null) ? $given['destination_payment_method_data'] : null;
        $method = is_string($given['destination_payment_method'] ?? null) ? $given['destination_payment_method'] : null;
        $options = is_array($given['destination_payment_method_options'] ?? null) ? $given['destination_payment_method_options'] : [];
        $network = is_array($options['us_bank_account'] ?? null) && is_string($options['us_bank_account']['network'] ?? null) ? $options['us_bank_account']['network'] : 'ach';
        $target = null;
        if (is_string($data['financial_account'] ?? null)) {
            $target = $this->library->onAnyAccount(Treasury::ACCOUNT, $data['financial_account']);
            if ($target === null || ($flow === self::TRANSFER && $target->account !== $account->account)) {
                throw $flow === self::PAYMENT
                    ? StripeError::noSuch(400, 'destination', $data['financial_account'], 'destination_payment_method_data[financial_account]')
                    : StripeError::rule('The destination financial account was not found on the connected account. If you are attempting to transfer funds between accounts, use Outbound Payments.');
            }
            if ($target === $account) {
                throw StripeError::rule("The destination FinancialAccount ({$target->id}) must be different from the source FinancialAccount ({$account->id}).");
            }
            if ($flow === self::PAYMENT && $target->account === $account->account) {
                throw StripeError::rule('The destination FinancialAccount is not owned by a third party. Use an OutboundTransfer to send funds to that FinancialAccount instead.');
            }
            $network = 'stripe';
            $details = ['billing_details' => self::billing($data['billing_details'] ?? []), 'financial_account' => ['id' => $target->id, 'network' => 'stripe'], 'type' => 'financial_account'];
            $result = null;
        } else {
            if ($flow === self::PAYMENT && $method !== null && str_starts_with($method, 'pm_usBankAccount') && ! isset($given['customer'])) {
                throw StripeError::rule('You must provide a Customer when passing in a PaymentMethod token in test mode.');
            }
            $saved = $method === null ? null : $this->library->find('payment_method', $method, $request->account());
            if ($saved instanceof PaymentMethod && $saved->customer !== null && $saved->customer !== ($given['customer'] ?? null)) {
                throw StripeError::rule("The payment method {$saved->id} belongs to the customer {$saved->customer}.", 'destination_payment_method');
            }
            [$details, $result] = $data === null ? $this->method((string) $method, $request->account(), $network, 'destination_payment_method') : $this->bank($data, $network);
        }
        if ($target !== null && $flow === self::TRANSFER && $target->text('status') === 'open' && ! isset($target->map('_features')['intra_stripe_flows'])) {
            $this->treasury->ensureFeature($target, 'intra_stripe_flows');
        }
        $this->treasury->ensureFeature($account, $target === null ? "{$flow}s.{$network}" : 'intra_stripe_flows', 'outbound_flows');
        if ($amount > $this->treasury->cash($account)) {
            $asked = '$'.number_format($amount / 100, 2).' usd';
            throw $flow === self::PAYMENT
                ? StripeError::rule("Insufficient available balance to create an OutboundPayment of this amount {$asked}.", 'amount')
                : StripeError::rule("Insufficient available balance to create an OutboundTransfer of this amount ({$asked}).");
        }
        if ($network === 'ach' && is_string($given['statement_descriptor'] ?? null) && strlen($given['statement_descriptor']) > 10) {
            throw StripeError::rule('Statement descriptor must be at most 10 characters long for `ach`.', 'statement_descriptor');
        }
        if (is_array($user = $given['end_user_details'] ?? null) && ($user['present'] ?? false) === true && ! isset($user['ip_address'])) {
            throw StripeError::rule("You must provide the end user's IP address when making requests on behalf of them.", 'end_user_details[ip_address]', 'parameter_missing');
        }

        $id = Id::make(self::IDS[$flow]);
        $descriptor = is_string($given['statement_descriptor'] ?? null) ? $given['statement_descriptor'] : ($flow === self::PAYMENT ? 'payment' : 'transfer');
        $transaction = $this->treasury->begin($account, $flow, $id, -$amount, $this->describe($details, $flow, $descriptor), 'open', ['cash' => -$amount, 'outbound_pending' => $amount]);
        unset($given['destination_payment_method_data'], $given['destination_payment_method_options']);
        $out = $this->library->add(new Record("treasury.{$flow}", $id, $request->account(), [
            ...$given,
            'currency' => 'usd',
            'cancelable' => $target === null,
            'destination_payment_method_details' => $details,
            'end_user_details' => $flow === self::PAYMENT ? $given['end_user_details'] ?? ['ip_address' => null, 'present' => false] : null,
            'expected_arrival_date' => self::today() + self::DAY,
            'hosted_regulatory_receipt_url' => self::receipt($id),
            'metadata' => $given['metadata'] ?? [],
            'statement_descriptor' => $descriptor,
            'status' => 'processing',
            'status_transitions' => ['canceled_at' => null, 'failed_at' => null, 'posted_at' => null, 'returned_at' => null],
            'transaction' => $transaction,
            '_result' => $result,
        ] + ($result === 'processing' ? [] : ['_due' => Clock::now() + self::SOON])));
        $this->treasury->attach($transaction, $out);
        $this->events->record("treasury.{$flow}.created", $out);
        $response = new Response(200, $out->toArray($version));
        if ($target !== null) { // Within Stripe it does not take any time.
            unset($out->values['_due']);
            $this->events->afterwards(function () use ($out, $target, $account, $flow): void {
                $this->post($out);
                $from = ['billing_details' => self::billing([]), 'financial_account' => ['id' => $account->id, 'network' => 'stripe'], 'type' => 'financial_account'];
                $credit = $this->credit($target, $out->number('amount'), (string) $out->text('statement_descriptor'), 'stripe', $from, ['source_flow' => $out->id, 'source_flow_type' => $flow, 'source_flow_details' => ['type' => $flow, $flow => $out]], Treasury::isRestricted($target, 'inbound_flows'));
                if ($credit->text('status') === 'failed') {
                    $this->giveBack($out, (string) $credit->text('failure_code'));
                }
            });
        }

        return $response;
    }

    /** What the bank account of a test makes of a payment, once it should arrive. */
    private function leave(Record $out): void
    {
        $result = $out->text('_result');
        if ($out->text('status') === 'posted') {
            $this->giveBack($out, (string) $result);
        } elseif ($result === 'canceled') {
            $this->stop($out, 'canceled');
        } elseif ($result === 'other') {
            $this->stop($out, 'failed');
        } elseif ($result === 'later') {
            $out->values = [...$out->values, '_result' => null, '_due' => $out->number('expected_arrival_date') + self::DAY];
            $this->alter($out, ['expected_arrival_date' => $out->number('expected_arrival_date') + self::DAY], 'expected_arrival_date_updated');
        } else {
            $this->post($out);
            if ($result !== null) {
                $out->values['_due'] = Clock::now() + 1;
            }
        }
    }

    /** @link https://docs.stripe.com/api/treasury/outbound_payments/test_mode_update */
    private function track(Record $out, mixed $details): void
    {
        if (! in_array($out->text('status'), ['posted', 'returned'], true)) {
            $called = self::called($out);
            throw StripeError::rule("Cannot update tracking details on an {$called} in the `{$out->text('status')}` state. Tracking details can only be updated when an {$called} is in the following states: "
                .'`pending` (when the `cancelable` parameter is `false`), `posted`, or `returned`.');
        }
        $method = $out->map('destination_payment_method_details');
        $network = is_array($method['us_bank_account'] ?? null) ? $method['us_bank_account']['network'] ?? null : null;
        if (! is_array($details) || $details['type'] !== $network) {
            $type = is_array($details) && is_string($details['type'] ?? null) ? $details['type'] : '';
            throw StripeError::rule("Tracking details type `{$type}` must match the transaction's bank account network `".(is_string($network) ? $network : 'stripe').'`.');
        }
        $this->alter($out, ['tracking_details' => $details], 'tracking_details_updated');
    }

    private function post(Record $out): void
    {
        self::ensure($out, 'processing', 'posted');
        unset($out->values['_due']); // It has arrived.
        $amount = $out->number('amount');
        $this->treasury->end((string) $out->text('transaction'), self::flow($out).'_posting', 'posted', ['outbound_pending' => -$amount], $this->accountOf($out));
        $this->alter($out, ['cancelable' => false, 'status' => 'posted'] + (self::flow($out) === self::PAYMENT ? ['expected_arrival_date' => self::today()] : []) + self::at($out, 'posted_at'), 'posted');
    }

    /** @param  'canceled'|'failed'  $status */
    private function stop(Record $out, string $status): void
    {
        if ($status === 'canceled' && ! $out->is('cancelable')) {
            if ($out->text('status') === 'canceled') { // Once more does nothing. Checked in Stripe test mode on 2026-12-31.
                return;
            }
            throw StripeError::rule('The '.self::called($out).' is not cancelable. Only '.self::called($out).'s with `cancelable=true` may be canceled.');
        }
        self::ensure($out, 'processing', $status);
        $amount = $out->number('amount');
        unset($out->values['_due']);
        $this->treasury->adjust((string) $out->text('transaction'), $amount);
        $this->treasury->end((string) $out->text('transaction'), $status === 'canceled' && self::flow($out) === self::TRANSFER ? self::TRANSFER.'_cancellation' : self::flow($out).'_failure', 'void', ['cash' => $amount, 'outbound_pending' => -$amount], $this->accountOf($out));
        $this->alter($out, ['cancelable' => false, 'status' => $status] + self::at($out, "{$status}_at"), $status);
    }

    /** The other bank did not take the money, so it comes back with a transaction of its own. */
    private function giveBack(Record $out, string $code): void
    {
        self::ensure($out, 'posted', 'returned');
        unset($out->values['_due']);
        $flow = self::flow($out);
        $transaction = $this->treasury->begin($this->accountOf($out), $flow, $out->id, $out->number('amount'), $this->describe($out->map('destination_payment_method_details'), "{$flow}_reversal", (string) $out->text('statement_descriptor')), 'posted', ['cash' => $out->number('amount')], "{$flow}_return");
        $this->treasury->attach($transaction, $out);
        $this->alter($out, ['status' => 'returned', 'returned_details' => ['code' => $code, 'transaction' => $transaction]] + self::at($out, 'returned_at'), 'returned');
    }

    /**
     * Money comes from a bank account of the same owner.
     *
     * @link https://docs.stripe.com/api/treasury/inbound_transfers/create
     */
    private function pull(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/inbound_transfers');
        [$account] = $this->start($given, $request);
        $method = is_string($given['origin_payment_method'] ?? null) ? $given['origin_payment_method'] : '';
        $saved = $this->library->find('payment_method', $method, $request->account());
        if ($saved instanceof PaymentMethod && $saved->isUnverified()) { // Checked in Stripe test mode on 2026-12-31.
            throw StripeError::rule('Only verified bank accounts can be used as a `payment_method`. Please create a new verified PaymentMethod and try again.', code: 'resource_missing');
        }
        [$details, $result] = $this->method($method, $request->account(), 'ach', 'origin_payment_method');
        $this->treasury->ensureFeature($account, 'inbound_transfers.ach', 'inbound_flows');
        $id = Id::make(self::IDS[self::INBOUND]);
        $in = $this->library->add(new Record('treasury.inbound_transfer', $id, $request->account(), [
            ...$given,
            'currency' => 'usd',
            'cancelable' => true,
            'hosted_regulatory_receipt_url' => self::receipt($id),
            'linked_flows' => ['received_debit' => null],
            'metadata' => $given['metadata'] ?? [],
            'origin_payment_method_details' => $details,
            'returned' => false,
            'statement_descriptor' => $given['statement_descriptor'] ?? 'transfer',
            'status' => 'processing',
            'status_transitions' => ['canceled_at' => null, 'failed_at' => null, 'succeeded_at' => null],
            '_result' => $result,
        ] + ($result === 'processing' ? [] : ['_due' => Clock::now() + self::SOON])));
        $this->events->record('treasury.inbound_transfer.created', $in);

        return new Response(200, $in->toArray($version));
    }

    /** What the bank account of a test makes of a transfer, once it should arrive. */
    private function arrive(Record $in): void
    {
        $result = $in->text('_result');
        if ($in->text('status') === 'succeeded') {
            $this->pullBack($in);
        } elseif ($result === null || $result === 'later' || $result === 'dispute') {
            $this->finish($in, 'succeeded');
            if ($result === 'dispute') {
                $in->values['_due'] = Clock::now() + 1;
            }
        } elseif ($result === 'canceled') {
            $this->finish($in, 'canceled');
        } else {
            $this->finish($in, 'failed', $result);
        }
    }

    /** @param  'canceled'|'failed'|'succeeded'  $status */
    private function finish(Record $in, string $status, ?string $code = null): void
    {
        if ($status === 'canceled' && ! $in->is('cancelable')) {
            if ($in->text('status') === 'canceled') {
                return;
            }
            throw StripeError::rule('The InboundTransfer is not cancelable. Only InboundTransfers with `cancelable=true` may be canceled.');
        }
        self::ensure($in, 'processing', $status);
        unset($in->values['_due']);
        $transaction = null;
        if ($status === 'succeeded') {
            $amount = $in->number('amount');
            $transaction = $this->treasury->begin($this->accountOf($in), self::INBOUND, $in->id, $amount, $this->describe($in->map('origin_payment_method_details'), self::INBOUND, $in->text('description') ?? "Inbound Transfer {$in->id}"), 'posted', ['cash' => $amount]);
            $this->treasury->attach($transaction, $in);
        }
        $this->alter($in, ['cancelable' => false, 'failure_details' => $code === null ? null : ['code' => $code], 'status' => $status, 'transaction' => $transaction] + self::at($in, "{$status}_at"), $status);
    }

    /** The bank takes the money of a transfer back. Stripe tells about the debit only. */
    private function pullBack(Record $in): void
    {
        if ($in->text('status') === 'processing') { // Checked in Stripe test mode on 2026-12-31.
            $this->finish($in, 'succeeded');
        }
        self::ensure($in, 'succeeded', 'returned');
        if ($in->is('returned')) {
            throw StripeError::rule('A returned InboundTransfer cannot be returned.');
        }
        unset($in->values['_due']);
        $details = $in->map('origin_payment_method_details');
        $bank = is_array($details['us_bank_account'] ?? null) ? array_intersect_key($details['us_bank_account'], ['bank_name' => 1, 'last4' => 1, 'routing_number' => 1]) : [];
        $debit = $this->debit($this->accountOf($in), $in->number('amount'), "Reversal for InboundTransfer {$in->id}", 'ach', ['billing_details' => self::billing(['name' => is_array($details['billing_details'] ?? null) ? $details['billing_details']['name'] ?? null : null]), 'type' => 'us_bank_account', 'us_bank_account' => $bank], ['inbound_transfer' => $in->id], 'inbound_transfer_return');
        $in->values = [...$in->values, 'returned' => true, 'linked_flows' => ['received_debit' => $debit->id]];
    }

    /**
     * Someone sends money to the account number, or takes it from there.
     *
     * @link https://docs.stripe.com/api/treasury/received_credits/test_mode_create
     */
    private function receive(RecordedRequest $request, ApiVersion $version, string $flow): Response
    {
        $given = Input::read($request, $version, 'POST '.self::HELPERS."/{$flow}s");
        if (is_string($given['currency'] ?? null)) {
            Currencies::ensure($given['currency'], 'currency');
        }
        $from = $given['initiating_payment_method_details'] ?? null;
        if (is_array($from) && ! isset($from['us_bank_account'])) {
            throw StripeError::rule("You must provide a value for 'initiating_payment_method_details[us_bank_account]'.");
        }
        if (is_string($given['currency'] ?? null) && strtolower($given['currency']) !== 'usd') {
            throw StripeError::rule("{$given['currency']} is not a valid currency here. USD is the only currently-supported currency.", 'currency');
        }
        $amount = self::amount($given);
        $account = $this->treasury->account(is_string($given['financial_account'] ?? null) ? $given['financial_account'] : '', $request->account());
        $network = is_string($given['network'] ?? null) ? $given['network'] : 'ach';
        // "Restricting inbound flows for the financial_addresses.aba feature doesn't block inbound wires."
        $isFrozen = $network !== 'us_domestic_wire' && Treasury::isRestricted($account, $flow === self::CREDIT ? 'inbound_flows' : 'outbound_flows');
        if ($account->text('status') === 'open') {
            $this->treasury->ensureFeature($account, 'financial_addresses.aba');
        }
        $from = is_array($given['initiating_payment_method_details'] ?? null) && is_array($given['initiating_payment_method_details']['us_bank_account'] ?? null) ? $given['initiating_payment_method_details']['us_bank_account'] : [];
        $details = [
            'billing_details' => self::billing(['name' => $from['account_holder_name'] ?? 'Jenny Rosen']),
            'type' => 'us_bank_account',
            'us_bank_account' => ['bank_name' => null, 'last4' => substr(is_string($from['account_number'] ?? null) ? $from['account_number'] : '000000000000', -4), 'routing_number' => $from['routing_number'] ?? '000000000'],
        ];
        $description = is_string($given['description'] ?? null) ? $given['description'] : ($flow === self::CREDIT ? 'TestCredit' : 'PAYMENT');
        $record = $flow === self::CREDIT ? $this->credit($account, $amount, $description, $network, $details, [], $isFrozen, isForwarded: false) : $this->debit($account, $amount, $description, $network, $details, [], isFrozen: $isFrozen, isForwarded: false);

        return new Response(200, $record->toArray($version));
    }

    /**
     * "A ReceivedCredit might fail because the receiving FinancialAccount is closed or frozen." A closed account sends it on when your application
     * said where to. Stripe does not document what that looks like in its objects.
     *
     * @link https://docs.stripe.com/treasury/connect/legacy/v1/account-management/financial-accounts#handle-transactions-on-closed-accounts
     *
     * @param  array<string, mixed>  $details
     * @param  array<string, mixed>  $linked
     * @param  bool  $isFrozen  Whether the platform_restrictions of the account keep it out.
     * @param  string|null  $says  What the transaction says, when it is not about a bank account.
     * @param  bool  $isForwarded  Whether a closed account sends it on. The test helpers of Stripe don't. Checked on 2026-12-31.
     */
    public function credit(Record $account, int $amount, string $description, string $network, array $details, array $linked, bool $isFrozen = false, ?string $says = null, bool $isForwarded = true): Record
    {
        $forwarding = $isForwarded ? $this->treasury->forwarding($account) : null;
        if ($forwarding instanceof Record) {
            return $this->credit($forwarding, $amount, $description, $network, $details, $linked, $isFrozen);
        }
        $id = Id::make(self::IDS[self::CREDIT]);
        $isOpen = ! $isFrozen && ($isForwarded ? $this->treasury->isReachable($account) : $account->text('status') === 'open');
        $transaction = $isOpen ? $this->treasury->begin($account, self::CREDIT, $id, $amount, $says ?? $this->describe($details, self::CREDIT, $description), 'posted', ['cash' => $amount]) : null;
        $source = $linked['source_flow_type'] ?? null;
        $sourceDetails = $linked['source_flow_details'] ?? null;
        unset($linked['source_flow_details']);
        $credit = $this->library->add(new Record('treasury.received_credit', $id, $account->account, [
            'amount' => $amount,
            'currency' => 'usd',
            'description' => $description,
            'failure_code' => match (true) {
                $isOpen => null,
                $isFrozen => 'account_frozen',
                default => 'account_closed',
            },
            'financial_account' => $account->id,
            'hosted_regulatory_receipt_url' => self::receipt($id),
            'initiating_payment_method_details' => $details,
            'linked_flows' => $linked + ['credit_reversal' => null, 'issuing_authorization' => null, 'issuing_transaction' => null, 'source_flow' => null, 'source_flow_type' => null],
            'network' => $network,
            'reversal_details' => match (true) {
                $network === 'ach' => ['deadline' => Clock::now() + self::REVERSIBLE, 'restricted_reason' => $isOpen ? null : 'deadline_passed'],
                $network === 'card' => ['deadline' => null, 'restricted_reason' => null],
                $network !== 'stripe' => ['deadline' => null, 'restricted_reason' => 'network_restricted'],
                default => ['deadline' => null, 'restricted_reason' => 'source_flow_restricted'],
            },
            'status' => $isOpen ? 'succeeded' : 'failed',
            'transaction' => $transaction,
            'linked_flows.source_flow_details' => $sourceDetails, // Shown when a request expands it.
        ]));
        if ($transaction !== null) {
            $this->treasury->attach($transaction, $credit);
        }
        $this->events->record('treasury.received_credit.created', $credit); // Nothing says succeeded or failed. Checked in Stripe test mode on 2026-12-31.
        if ($isOpen && $forwarding !== null) {
            $this->treasury->begin($account, 'other', $id, -$amount, "Forwarded to {$forwarding}", 'posted', ['cash' => -$amount]);
        }

        return $credit;
    }

    /**
     * It fails when there is not enough money, except for a transfer that goes back. A closed account takes it from where your application said.
     *
     * @param  array<string, mixed>  $details
     * @param  array<string, mixed>  $linked
     */
    public function debit(Record $account, int $amount, string $description, string $network, array $details, array $linked, string $entry = self::DEBIT, bool $isFrozen = false, ?string $says = null, bool $isForwarded = true): Record
    {
        $forwarding = $isForwarded ? $this->treasury->forwarding($account) : null;
        if ($forwarding instanceof Record) {
            return $this->debit($forwarding, $amount, $description, $network, $details, $linked, $entry, $isFrozen);
        }
        $id = Id::make(self::IDS[self::DEBIT]);
        $isPaid = $linked !== [] || (! $isFrozen && ($forwarding !== null || ($account->text('status') === 'open' && $amount <= $this->treasury->cash($account))));
        if ($isPaid && $forwarding !== null) {
            $this->treasury->begin($account, 'other', $id, $amount, "Taken from {$forwarding}", 'posted', ['cash' => $amount]);
        }
        $transaction = $isPaid ? $this->treasury->begin($account, self::DEBIT, $id, -$amount, $says ?? $this->describe($details, self::DEBIT, $description), 'posted', ['cash' => -$amount], $entry) : null;
        $debit = $this->library->add(new Record('treasury.received_debit', $id, $account->account, [
            'amount' => $amount,
            'currency' => 'usd',
            'description' => $description,
            'failure_code' => match (true) {
                $isPaid => null,
                $isFrozen => 'account_frozen',
                $account->text('status') !== 'open' => 'account_closed',
                default => 'insufficient_funds',
            },
            'financial_account' => $account->id,
            'hosted_regulatory_receipt_url' => self::receipt($id),
            'initiating_payment_method_details' => $details,
            'linked_flows' => $linked + ['debit_reversal' => null, 'inbound_transfer' => null, 'issuing_authorization' => null, 'issuing_transaction' => null, 'payout' => null, 'topup' => null],
            'network' => $network,
            'reversal_details' => match (true) {
                $linked === [] => ['deadline' => $isPaid ? Clock::now() + self::REVERSIBLE : null, 'restricted_reason' => null],
                $network === 'card' => ['deadline' => null, 'restricted_reason' => null],
                default => ['deadline' => null, 'restricted_reason' => 'source_flow_restricted'],
            },
            'status' => $isPaid ? 'succeeded' : 'failed',
            'transaction' => $transaction,
        ]));
        if ($transaction !== null) {
            $this->treasury->attach($transaction, $debit);
        }
        $this->events->record('treasury.received_debit.created', $debit);

        return $debit;
    }

    /** A payout of the payments balance arrives. @link https://docs.stripe.com/treasury/connect/legacy/v1/moving-money/payouts */
    public function takePayout(Record $account, Record $payout): void
    {
        $this->credit($account, $payout->number('amount'), $payout->text('statement_descriptor') ?? 'STRIPE PAYOUT', 'stripe', self::FROM_PAYMENTS, [
            'source_flow' => $payout->id, 'source_flow_type' => 'payout', 'source_flow_details' => ['type' => 'payout', 'payout' => $payout],
        ]);
    }

    /** A payout that is reversed takes its money back: "Set if the ReceivedDebit was created due to a Payout object." */
    public function returnPayout(Record $account, Record $reversing): void
    {
        $this->debit($account, -$reversing->number('amount'), $reversing->text('statement_descriptor') ?? 'STRIPE PAYOUT', 'stripe', self::FROM_PAYMENTS, ['payout' => $reversing->id]);
    }

    /** A top-up takes its money. */
    public function payTopUp(Record $account, Record $topUp): void
    {
        $this->debit($account, $topUp->number('amount'), $topUp->text('statement_descriptor') ?? 'STRIPE TOP-UP', 'stripe', self::FROM_PAYMENTS, ['topup' => $topUp->id]);
    }

    /** @link https://docs.stripe.com/api/treasury/credit_reversals/create */
    private function reverseCredit(RecordedRequest $request, ApiVersion $version): Response
    {
        [$credit, $account, $given] = $this->reversed($request, $version, self::CREDIT);
        $amount = $credit->number('amount');
        if ($amount > $this->treasury->cash($account)) {
            throw StripeError::rule("The financial account {$account->id} does not have this much money any more.", 'received_credit', 'insufficient_funds');
        }
        $reversal = $this->reversal($credit, $account, self::CREDIT_REVERSAL, $given, -$amount, ['cash' => -$amount, 'outbound_pending' => $amount], ['posted_at' => null]);

        return new Response(200, $reversal->toArray($version));
    }

    /** @link https://docs.stripe.com/api/treasury/debit_reversals/create */
    private function reverseDebit(RecordedRequest $request, ApiVersion $version): Response
    {
        [$debit, $account, $given] = $this->reversed($request, $version, self::DEBIT);
        $amount = $debit->number('amount');
        $reversal = $this->reversal($debit, $account, self::DEBIT_REVERSAL, $given, $amount, null, ['completed_at' => null]);

        return new Response(200, $reversal->toArray($version));
    }

    /**
     * What a reversal is about. It has to be possible still.
     *
     * @return array{Record, Record, array<string, mixed>}
     */
    private function reversed(RecordedRequest $request, ApiVersion $version, string $flow): array
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.($flow === self::CREDIT ? '/credit_reversals' : '/debit_reversals'));
        $id = is_string($given[$flow] ?? null) ? $given[$flow] : '';
        $record = $this->library->record("treasury.{$flow}", $id, $request->account())
            ?? throw ($flow === self::DEBIT ? StripeError::rule("This received_debit {$id} does not exist.") : StripeError::noSuch(404, $flow, $id, null));
        $details = $record->map('reversal_details');
        $deadline = $details['deadline'] ?? null;
        $reason = is_int($deadline) && $deadline <= Clock::now() ? 'deadline_passed' : $details['restricted_reason'] ?? null;
        if ($record->text('status') !== 'succeeded' || is_string($reason)) {
            throw StripeError::rule('This '.str_replace('_', ' ', $flow).' cannot be reversed: '.(is_string($reason) ? $reason : 'it failed').'.');
        }

        return [$record, $this->accountOf($record), $given];
    }

    /**
     * @param  array<string, mixed>  $given
     * @param  array{cash?: int, inbound_pending?: int, outbound_pending?: int}|null  $impact  None when the money only moves at the end.
     * @param  array<string, null>  $transitions
     */
    private function reversal(Record $of, Record $account, string $flow, array $given, int $amount, ?array $impact, array $transitions): Record
    {
        $id = Id::make(self::IDS[$flow]);
        $transaction = $impact === null ? null : $this->treasury->begin($account, $flow, $id, $amount, $this->describeReversal($of, $flow), 'open', $impact);
        $reversal = $this->library->add(new Record("treasury.{$flow}", $id, $of->account, [
            ...$given,
            'amount' => abs($amount),
            'currency' => 'usd',
            'financial_account' => $account->id,
            'hosted_regulatory_receipt_url' => self::receipt($id),
            'metadata' => $given['metadata'] ?? [],
            'network' => $of->text('network'),
            'status' => 'processing',
            'status_transitions' => $transitions,
            'transaction' => $transaction,
            '_due' => Clock::now() + self::SOON,
        ]));
        $this->treasury->attach((string) $transaction, $reversal);
        $of->values['linked_flows'] = [...$of->map('linked_flows'), $flow => $id];
        $of->values['reversal_details'] = [...$of->map('reversal_details'), 'restricted_reason' => 'already_reversed'];
        $this->events->record("treasury.{$flow}.created", $reversal);

        return $reversal;
    }

    /** The purchase with an issued card that an application disputes. No money moves yet. Checked in Stripe test mode on 2026-12-31. */
    public function disputes(Record $debit, Record $dispute): Record
    {
        $reversal = $this->library->add(new Record('treasury.'.self::DEBIT_REVERSAL, $id = Id::make(self::IDS[self::DEBIT_REVERSAL]), $debit->account, [
            'amount' => $dispute->number('amount'),
            'currency' => 'usd',
            'financial_account' => $debit->text('financial_account'),
            'hosted_regulatory_receipt_url' => self::receipt($id),
            'linked_flows' => ['issuing_dispute' => $dispute->id],
            'metadata' => [],
            'network' => 'card',
            'received_debit' => $debit->id,
            'status' => 'processing',
            'status_transitions' => ['completed_at' => Clock::now()], // Stripe always shows the time of the answer here.
            'transaction' => null,
        ]));
        $this->events->record('treasury.debit_reversal.created', $reversal);

        return $reversal;
    }

    /** The money of a disputed purchase comes back when the dispute was won. Checked in Stripe test mode on 2026-12-31. */
    public function decides(Record $reversal, bool $isWon, string $says): void
    {
        $reversal->values['status'] = $isWon ? 'succeeded' : 'failed';
        if ($isWon) {
            $amount = $reversal->number('amount');
            $transaction = $this->treasury->begin($this->accountOf($reversal), self::DEBIT_REVERSAL, $reversal->id, $amount, $says, 'posted', ['cash' => $amount]);
            $reversal->values['transaction'] = $transaction;
            $this->treasury->attach($transaction, $reversal);
        }
        $this->events->record('treasury.debit_reversal.completed', $reversal);
    }

    /** @param  'posted'|'succeeded'  $status */
    private function endReversal(Record $reversal, string $status): void
    {
        $amount = $reversal->number('amount');
        $isCredit = $status === 'posted';
        $transaction = $reversal->text('transaction');
        if ($isCredit) {
            $this->treasury->end((string) $transaction, 'credit_reversal_posting', 'posted', ['outbound_pending' => -$amount], $this->accountOf($reversal));
        } else {
            $debit = $this->library->record('treasury.received_debit', (string) $reversal->text('received_debit'), $reversal->account);
            $transaction = $this->treasury->begin($this->accountOf($reversal), self::DEBIT_REVERSAL, $reversal->id, $amount, $debit === null ? '' : $this->describeReversal($debit, self::DEBIT_REVERSAL), 'posted', ['cash' => $amount]);
            $this->treasury->attach($transaction, $reversal);
        }
        $this->alter($reversal, ['status' => $status, 'transaction' => $transaction] + self::at($reversal, $isCredit ? 'posted_at' : 'completed_at'), $isCredit ? 'posted' : 'completed');
    }

    /** @param  array<string, mixed>  $values */
    private function alter(Record $record, array $values, string $event): void
    {
        $record->values = [...$record->values, ...$values];
        $this->events->record("{$record->kind}.{$event}", $record); // Without what it was before. Checked in Stripe test mode on 2026-12-31.
    }

    private function accountOf(Record $flow): Record
    {
        return $this->treasury->account((string) $flow->text('financial_account'), $flow->account);
    }

    /**
     * What every flow of money needs.
     *
     * @param  array<string, mixed>  $given
     * @return array{Record, int}
     */
    private function start(array $given, RecordedRequest $request): array
    {
        $amount = self::amount($given);

        return [$this->treasury->openAccount($given['financial_account'] ?? null, $request->account()), $amount];
    }

    /** @param  array<string, mixed>  $given */
    private static function amount(array $given): int
    {
        $amount = is_int($given['amount'] ?? null) ? $given['amount'] : 0;
        if ($amount < 1) {
            throw StripeError::rule('You must provide an amount greater than 0.', 'amount');
        }
        $currency = is_string($given['currency'] ?? null) ? $given['currency'] : '';
        Currencies::ensure($currency, 'currency');
        if (strtolower($currency) !== 'usd') {
            throw StripeError::rule("Currently the {$currency} currency is not supported. Only usd for `us_bank_account` payment method type is supported.");
        }

        return $amount;
    }

    /**
     * A saved bank account, or one of the test payment methods of Stripe.
     *
     * @return array{array<string, mixed>, string|null} What to show, and what is going to happen.
     */
    private function method(string $id, ?string $account, string $network, string $param): array
    {
        $method = $this->library->find('payment_method', $id, $account);
        $name = $method instanceof PaymentMethod ? $method->testCard : $id;
        $bank = preg_match('/^pm_usBankAccount(?:_(\w+))?$/', $name, $match) === 1 ? self::BANKS[$match[1] ?? ''] ?? null : null;
        if ($bank === null) {
            throw $method === null ? StripeError::noSuchPaymentMethod($id, param: $param) : StripeError::rule('Treasury moves money to and from US bank accounts only.', $param);
        }
        $billing = $method instanceof PaymentMethod ? (array) $method->billingDetails->toArray($this->events->version()) : ['address' => ['city' => 'city', 'country' => 'US', 'line1' => 'Test line1', 'postal_code' => '12345', 'state' => 'CA'], 'email' => ($match[1] ?? 'success').'@example.com', 'name' => "Created from {$id}"];

        return [self::details($bank[0], '110000000', self::billing($billing), $network), $bank[1]];
    }

    /**
     * A bank account that the request describes.
     *
     * @param  array<array-key, mixed>  $data
     * @return array{array<string, mixed>, string|null}
     */
    private function bank(array $data, string $network): array
    {
        $bank = is_array($data['us_bank_account'] ?? null) ? $data['us_bank_account'] : [];
        $billing = self::billing($data['billing_details'] ?? []);
        if ($network === 'us_domestic_wire') {
            TreasuryRules::ensureWireAddress($billing);
        }
        $result = null;
        foreach (self::BANKS as [$number, $what]) {
            $result = $number === $bank['account_number'] ? $what : $result;
        }

        $words = array_filter($bank, is_string(...));

        return [self::details($words['account_number'] ?? '', $words['routing_number'] ?? '', $billing, $network, $bank), $result];
    }

    /**
     * @param  array<string, mixed>  $billing
     * @param  array<array-key, mixed>  $given
     * @return array<string, mixed>
     */
    private static function details(string $number, string $routing, array $billing, string $network, array $given = []): array
    {
        return ['billing_details' => $billing, 'type' => 'us_bank_account', 'us_bank_account' => [
            'account_holder_type' => $given['account_holder_type'] ?? 'individual',
            'account_type' => $given['account_type'] ?? 'checking',
            'bank_name' => 'STRIPE TEST BANK',
            'fingerprint' => substr(hash('sha256', $routing.$number), 0, 16),
            'last4' => substr($number, -4),
            'network' => $network,
            'routing_number' => $routing,
        ]];
    }

    /** @return array{address: array<array-key, mixed>, email: mixed, name: mixed} */
    private static function billing(mixed $given): array
    {
        $given = is_array($given) ? $given : [];

        return ['address' => is_array($given['address'] ?? null) ? $given['address'] + self::NO_ADDRESS : self::NO_ADDRESS, 'email' => $given['email'] ?? null, 'name' => $given['name'] ?? null];
    }

    /** @param  array<array-key, mixed>  $details */
    private function describe(array $details, string $flow, string $descriptor): string
    {
        if (is_array($other = $details['financial_account'] ?? null)) { // Only money that leaves names the number. Checked in Stripe test mode on 2026-12-31.
            $number = $flow === self::CREDIT ? null : $this->library->onAnyAccount(Treasury::ACCOUNT, is_string($other['id'] ?? null) ? $other['id'] : '')?->text('financial_addresses.aba.account_number');

            return Treasury::HOLDER.($number === null ? '' : ' ('.substr($number, -4).')').' | '.ucfirst(str_replace('_', ' ', $flow))." | {$descriptor}";
        }
        $name = is_array($details['billing_details'] ?? null) && is_string($details['billing_details']['name'] ?? null) ? $details['billing_details']['name'] : Treasury::HOLDER;
        $last4 = is_array($details['us_bank_account'] ?? null) && is_string($details['us_bank_account']['last4'] ?? null) ? " ({$details['us_bank_account']['last4']})" : '';

        return "{$name}{$last4} | ".ucfirst(str_replace('_', ' ', $flow))." | {$descriptor}";
    }

    /** Such as "Jenny Rosen (0000) | Debit reversal | Debit reversal for rd_123". */
    private function describeReversal(Record $of, string $flow): string
    {
        return $this->describe($of->map('initiating_payment_method_details'), $flow, ucfirst(str_replace('_', ' ', $flow))." for {$of->id}");
    }

    /** The start of the day at which Stripe says that money arrives. */
    private static function today(): int
    {
        return Clock::now() - Clock::now() % self::DAY;
    }

    private static function code(mixed $details): ?string
    {
        return is_array($details) && is_string($details['code'] ?? null) ? $details['code'] : null;
    }

    private static function flow(Record $record): string
    {
        return substr($record->kind, strlen('treasury.'));
    }

    private static function receipt(string $id): string
    {
        return "https://payments.stripe.com/regulatory-receipt/{$id}";
    }

    /** @return array{status_transitions: array<array-key, mixed>} */
    private static function at(Record $record, string $moment): array
    {
        return ['status_transitions' => [...$record->map('status_transitions'), $moment => Clock::now()]];
    }

    private static function ensure(Record $record, string $status, string $next): void
    {
        $now = $record->text('status');
        if ($now !== $status) {
            $called = self::called($record);
            throw StripeError::rule("A {$now} {$called} cannot be {$next}. Please see the {$called} states documentation for allowed {$called} transitions.");
        }
    }

    /** Such as OutboundPayment. */
    private static function called(Record $record): string
    {
        return str_replace('_', '', ucwords(self::flow($record), '_'));
    }
}
