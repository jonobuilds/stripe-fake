<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * Money that you take from your own bank account into a financial account.
 *
 * It follows the documentation. The errors for unknown IDs were checked in Stripe test mode on 2026-12-29.
 *
 * @internal
 *
 * @link https://docs.stripe.com/treasury/add-funds#pull-funds-into-your-financial-account-balance
 * @link https://docs.stripe.com/api/v2/money-management/inbound-transfers
 */
final readonly class InboundTransfers implements Deadlines, Endpoints
{
    private const KIND = MoneyObjects::MONEY.'inbound_transfer';

    private const PATH = '/v2/money_management/inbound_transfers';

    private const REASONS = ['bank_account_closed', 'bank_account_not_found', 'bank_debit_could_not_be_processed', 'bank_debit_not_authorized', 'insufficient_funds'];

    /** "Pull funds from your external bank account: 3–5 business days" https://docs.stripe.com/treasury/add-funds */
    private const DAYS = 5;

    public function __construct(private MoneyObjects $objects, private MoneyAccounts $money, private PayoutMethods $methods) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET '.self::PATH => fn (RecordedRequest $request, ApiVersion $version): Response => $this->objects->list(self::KIND, 'GET '.self::PATH, $request, $version),
            'GET '.self::PATH.'/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                JsonInput::read($request, $version, 'GET '.self::PATH.'/{id}');

                return new Response(200, $this->objects->find(self::KIND, $id, $request->account())->toArray($version));
            },
            'POST '.self::PATH => $this->create(...),
        ];
    }

    /** @link https://docs.stripe.com/api/v2/money-management/inbound-transfers/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = JsonInput::read($request, $version, 'POST '.self::PATH);
        $to = Tree::get($given, 'to.financial_account');
        $from = Tree::get($given, 'from.payment_method');
        $target = $this->money->known(is_string($to) ? $to : '', $request->account());
        $method = $this->methods->known(is_string($from) ? $from : '', $request->account());
        $problems = ($target === null ? ['to.financial_account' => 'The FinancialAccount ID is invalid.'] : []) + ($method === null ? ['from.payment_method' => 'The Payment Method ID is invalid.'] : []);
        if ($target === null || $method === null) {
            throw StripeError::invalidFields($problems ?: ['to.financial_account' => 'The FinancialAccount ID is invalid.']);
        }
        if ($method->text('country') !== 'US') {
            throw StripeError::documentedBelowV2('inbound_transfer_from_payment_method_type_unsupported', 'Returned when a valid, but unsupported PaymentMethod for InboundTransfers is provided.');
        }
        if ($method->is('archived')) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'an archived bank account');
        }
        if (($method->map('verification')['status'] ?? null) !== 'verified') {
            throw StripeError::documentedBelowV2('inbound_transfer_from_payment_method_unverified', 'Returned when a PaymentMethod that has not been verified, is provided.');
        }
        [$value, $currency] = MoneyAccounts::asked($given, $request);
        $others = array_filter([Tree::get($given, 'to.currency'), Tree::get($given, 'from.currency')], fn (mixed $other): bool => $other !== null && $other !== $currency);
        if ($others !== [] || $currency !== $method->text('currency') || ! MoneyAccounts::holds($target, $currency)) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'a transfer that changes the currency, or in one that the financial account does not hold');
        }
        $transfer = $this->objects->add(self::KIND, 'ibt', $request->account(), [
            'amount' => MoneyObjects::amount($value, $currency), 'description' => $given['description'] ?? '',
            'from' => ['debited' => MoneyObjects::amount($value, $currency), 'payment_method' => ['type' => 'payment_methods.us_bank_account', 'us_bank_account' => $method->id]],
            'metadata' => MoneyObjects::metadata($given), 'to' => ['credited' => MoneyObjects::amount($value, $currency), 'financial_account' => $target->id], 'transfer_history' => [],
        ]);
        $this->enter($transfer, 'bank_debit_queued', isAsked: true);
        $this->money->move($transfer, $target->id, 'inbound_transfer', 'inbound_transfer', $value, $currency, ['inbound_pending' => $value]);

        return new Response(200, $transfer->toArray($version));
    }

    /** The one that a test names. */
    public function named(string $id): Record
    {
        return $this->objects->library->onAnyAccount(self::KIND, $id) ?? throw new StripeFakeException("There is no inbound transfer {$id}.");
    }

    /** @link https://docs.stripe.com/treasury/add-funds#transfer-lifecycle */
    public function succeed(Record $transfer): void
    {
        $this->ensure($transfer, 'bank_debit_queued');
        $this->enter($transfer, 'bank_debit_processing');
        $this->enter($transfer, 'bank_debit_succeeded');
        $transaction = $this->money->settle($transfer, ['available' => $this->value($transfer), 'inbound_pending' => -$this->value($transfer)]);
        $this->objects->tell($transfer, 'available', self::PATH, ['transaction_id' => $transaction], false);
    }

    public function fail(Record $transfer, string $reason): void
    {
        $this->ensure($transfer, 'bank_debit_queued');
        self::ensureReason($reason);
        $this->enter($transfer, 'bank_debit_processing');
        $this->enter($transfer, 'bank_debit_failed', ['failure_reason' => $reason]);
        $this->money->settle($transfer, ['inbound_pending' => -$this->value($transfer)]);
    }

    /**
     * What happens to a transfer once the bank has had its time. The numbers of accounts that fail or send a payout back do so here too.
     *
     * @link https://docs.stripe.com/global-payouts/testing#test-bank-account-numbers
     */
    public function deadlines(): array
    {
        $all = [];
        foreach ($this->objects->library->everywhere(self::KIND) as $transfer) {
            $id = Tree::get($transfer->values, 'from.payment_method.us_bank_account');
            $method = $this->objects->library->onAnyAccount(PayoutMethods::KIND, is_string($id) ? $id : '');
            $outcome = $method === null ? 'succeeds' : PayoutCountries::outcome($method);
            $end = $transfer->created + self::DAYS * 86400;
            if ($this->last($transfer) === 'bank_debit_queued') {
                $all[] = [$end, fn () => $outcome === 'failed' ? $this->fail($transfer, 'bank_debit_could_not_be_processed') : $this->succeed($transfer)];
            } elseif ($this->last($transfer) === 'bank_debit_succeeded' && $outcome === 'returned') {
                $all[] = [$end + 86400, fn () => $this->return($transfer, 'bank_debit_could_not_be_processed')];
            }
        }

        return $all;
    }

    /** "The original transaction has been reversed." */
    public function return(Record $transfer, string $reason): void
    {
        $this->ensure($transfer, 'bank_debit_succeeded');
        self::ensureReason($reason);
        $this->enter($transfer, 'bank_debit_returned', ['return_reason' => $reason]);
        $currency = Tree::get($transfer->values, 'amount.currency');
        $target = $transfer->map('to')['financial_account'] ?? '';
        $value = -$this->value($transfer);
        $this->money->move($transfer, is_string($target) ? $target : '', 'inbound_transfer', 'inbound_transfer_reversal', $value, is_string($currency) ? $currency : '', ['available' => $value], false);
    }

    private function value(Record $transfer): int
    {
        $value = $transfer->map('amount')['value'] ?? 0;

        return is_int($value) ? $value : 0;
    }

    /** @param  array<string, string>  $details */
    private function enter(Record $transfer, string $type, array $details = [], bool $isAsked = false): void
    {
        $now = JsonInput::moment(Clock::now());
        // The documentation shows no ID of an entry, so its prefix is made up.
        $transfer->values = ['transfer_history' => [...$transfer->map('transfer_history'), ['id' => Id::make('ibthe_test'), 'created' => $now, 'effective_at' => $now, 'type' => $type, $type => $details === [] ? (object) [] : $details]]] + $transfer->values;
        $this->objects->tell($transfer, $type, self::PATH, isAsked: $isAsked);
    }

    private function last(Record $transfer): string
    {
        $history = $transfer->map('transfer_history');
        $entry = end($history);

        return is_array($entry) && is_string($entry['type'] ?? null) ? $entry['type'] : 'nothing';
    }

    private function ensure(Record $transfer, string $last): void
    {
        if ($this->last($transfer) !== $last) {
            throw new StripeFakeException("The inbound transfer {$transfer->id} is at {$this->last($transfer)}, and this only happens after {$last}.");
        }
    }

    private static function ensureReason(string $reason): void
    {
        if (! in_array($reason, self::REASONS, true)) {
            throw new StripeFakeException("Stripe has no reason {$reason} for this. It has ".implode(', ', self::REASONS).'.');
        }
    }
}
