<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * The money of an account, and everything that changed it. Stripe's fees depend on the account, so the test has to say them.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/balance_transactions
 */
final readonly class Balance implements Deadlines, Endpoints
{
    /** What Stripe calls each type in its reports, when that is another word. */
    private const REPORTED_AS = ['payment' => 'charge', 'adjustment' => 'dispute', 'payout_cancel' => 'payout_reversal', 'payout_failure' => 'payout_reversal'];

    private const DAYS_UNTIL_AVAILABLE = 7;

    public const PAYMENTS = 'payments';

    /** The money of issued cards, which an account has apart from the rest. */
    public const ISSUING = 'issuing';

    public function __construct(private Library $library, private Events $events, public Settlement $settlement = new Settlement) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET /v1/balance' => $this->retrieve(...),
            'GET /v1/balance_transactions/{id}' => $this->transaction(...),
        ];
    }

    /**
     * @param  string|null  $source  The ID of the charge, refund or other object that moved the money.
     * @param  string|null  $reported  What Stripe calls it in its reports, when that does not follow from the type.
     * @param  int  $fee  What your platform keeps of the money of a connected account, or what Stripe keeps.
     * @param  'application_fee'|'stripe_fee'  $feeType
     * @param  string  $balance  Which balance it is in: self::PAYMENTS or self::ISSUING.
     */
    public function add(string $id, string $type, ?string $source, int $amount, string $currency, ?string $description, ?string $account, bool $isAvailable = false, int $fee = 0, ?string $reported = null, string $feeType = 'application_fee', string $balance = self::PAYMENTS): Record
    {
        $isOwn = $feeType === 'application_fee';

        return $this->library->add(new Record('balance_transaction', $id, $account, [
            'amount' => $amount,
            'available_on' => $isAvailable ? Clock::now() : intdiv(Clock::now(), 86400) * 86400 + self::DAYS_UNTIL_AVAILABLE * 86400,
            'balance_type' => $balance,
            'currency' => $currency,
            'description' => $description,
            'fee' => $fee,
            'fee_details' => $fee === 0 ? [] : [['amount' => $fee, 'application' => $isOwn ? Accounts::APPLICATION : null, 'currency' => $currency, 'description' => $isOwn ? 'Application fee' : 'Stripe processing fees', 'type' => $feeType]],
            'net' => $amount - $fee,
            'reporting_category' => $reported ?? self::REPORTED_AS[$type] ?? $type,
            'source' => $source,
            'status' => $isAvailable ? 'available' : 'pending',
            'type' => $type,
        ]));
    }

    /**
     * Money of a customer that comes or goes back. On your own account Stripe converts it and takes its fees. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/currencies/conversions
     *
     * @param  'dispute'|'failure'|'payment'|'refund'|'release'|'return'  $what
     * @param  int  $amount  In the currency of the payment.
     * @param  int  $earlier  What has moved of the same payment in this direction before, so that all parts together come to the whole.
     * @param  string|null  $undoes  The ID of the transaction that it takes back.
     * @param  int  $applicationFee  What your platform keeps on a connected account.
     * @param  string|null  $settles  The currency that it is converted to, when that is not the one of your account.
     */
    public function move(string $what, string $id, string $type, string $source, int $amount, string $currency, ?string $description, ?string $account, bool $isAvailable = false, ?string $reported = null, int $earlier = 0, ?string $undoes = null, int $applicationFee = 0, ?string $settles = null): void
    {
        if ($account !== null) { // Its currency and its fees are its own.
            $this->add($id, $type, $source, $amount, $currency, $description, $account, $isAvailable, $applicationFee, $reported);

            return;
        }
        $undone = $undoes === null ? null : $this->library->record('balance_transaction', $undoes, null);
        $given = $settles === null ? $this->settlement->rate($currency) : $this->settlement->between($currency, $settles);
        $rate = $undone === null ? $given : $undone->values['exchange_rate'] ?? null;
        $into = $undone?->text('currency') ?? $settles ?? ($rate === null ? $currency : $this->settlement->currency());
        $converted = $undone === null
            ? ($amount <=> 0) * ((int) round(($earlier + abs($amount)) * ($given ?? 1)) - (int) round($earlier * ($given ?? 1)))
            : -$undone->number('amount');
        $fees = match ($what) {
            'payment' => $this->settlement->ofPayment($converted, $rate !== null),
            'release' => $this->settlement->ofRelease(-$converted),
            'dispute' => $this->settlement->ofDispute(),
            'failure' => [...$this->feesOf($undone), ...$this->settlement->ofFailure()],
            default => [],
        };
        $this->add($id, $type, $source, $converted, $into, $description, null, $isAvailable, 0, $reported);
        $transaction = $this->library->record('balance_transaction', $id, null);
        if ($transaction !== null) {
            $fee = array_sum(array_column($fees, 0));
            $transaction->values = [
                'exchange_rate' => in_array($what, ['dispute', 'return'], true) ? null : $rate,
                'fee' => $fee,
                'fee_details' => array_map(fn (array $one): array => ['amount' => $one[0], 'application' => null, 'currency' => $into, 'description' => $one[1], 'type' => 'stripe_fee'], $fees),
                'net' => $converted - $fee,
            ] + $transaction->values;
        }
    }

    /** @return list<array{int, string}> The fees that Stripe gives back when a bank debit fails. */
    private function feesOf(?Record $transaction): array
    {
        $fees = [];
        foreach ($transaction?->map('fee_details') ?? [] as $fee) {
            if (is_array($fee) && is_int($fee['amount'] ?? null) && is_string($fee['description'] ?? null)) {
                $fees[] = [-$fee['amount'], $fee['description']];
            }
        }

        return $fees;
    }

    /**
     * The days have passed after which Stripe lets an account use its money. It sends balance.available.
     *
     * @param  int|null  $until  Only the money that is available by then. All of it when null.
     */
    public function settle(?string $account, ?int $until = null): void
    {
        foreach ($this->library->records('balance_transaction', $account) as $transaction) {
            if ($transaction->values['status'] === 'pending' && ($until === null || $transaction->number('available_on') <= $until)) {
                $transaction->values['status'] = 'available';
                $transaction->values['available_on'] = min(Clock::now(), $transaction->number('available_on'));
            }
        }

        if ($this->events->isListening()) {
            $this->events->record('balance.available', new Record('balance', '', $account, $this->amounts($account)));
        }
    }

    /** Whether the money of a charge can be used, so that a refund or a dispute takes it from there. */
    public function hasSettled(Charge $charge): bool
    {
        return $this->library->record('balance_transaction', $charge->balanceTransaction, $charge->payment->account)?->values['status'] === 'available';
    }

    /** @param  'available'|'pending'  $status */
    public function in(string $currency, string $status, ?string $account, string $balance = self::PAYMENTS): int
    {
        return array_sum(array_map(
            fn (Record $transaction): int => $transaction->values['balance_type'] === $balance && $transaction->values['currency'] === $currency && $transaction->values['status'] === $status ? $transaction->number('net') : 0,
            $this->library->records('balance_transaction', $account),
        ));
    }

    /** Whether there ever was any money in a balance. */
    public function isKept(string $balance, ?string $account): bool
    {
        return $this->currencies($balance, $account) !== [];
    }

    /** @return list<string> */
    private function currencies(string $balance, ?string $account): array
    {
        $currencies = [];
        foreach ($this->library->records('balance_transaction', $account) as $transaction) {
            if ($transaction->text('balance_type') === $balance) {
                $currencies[] = (string) $transaction->text('currency');
            }
        }

        return array_values(array_unique($currencies));
    }

    /** @link https://docs.stripe.com/api/balance/balance_retrieve */
    private function retrieve(RecordedRequest $request, ApiVersion $version): Response
    {
        Input::read($request, $version, 'GET /v1/balance');

        return new Response(200, Specification::complete('balance', ['object' => 'balance', ...$this->amounts($request->account())], $version));
    }

    /** @return array<string, mixed> */
    private function amounts(?string $account): array
    {
        $currencies = $this->currencies(self::PAYMENTS, $account);
        $issuing = $this->currencies(self::ISSUING, $account);
        $amounts = fn (string $status): array => array_map(function (string $currency) use ($status, $account): array {
            $amount = $status === 'none' ? 0 : $this->in($currency, $status === 'pending' ? 'pending' : 'available', $account);

            return ['amount' => $amount, 'currency' => $currency, ...($status === 'none' ? [] : ['source_types' => ['card' => $amount]])];
        }, $currencies === [] ? [$this->settlement->currency()] : $currencies);

        return [
            'available' => $amounts('available'),
            ...($issuing === [] ? [] : ['issuing' => ['available' => array_map(fn (string $currency): array => ['amount' => $this->in($currency, 'available', $account, self::ISSUING), 'currency' => $currency], $issuing)]]),
            'pending' => $amounts('pending'),
            'refund_and_dispute_prefunding' => ['available' => $amounts('none'), 'pending' => $amounts('none')],
        ];
    }

    /** @link https://docs.stripe.com/api/balance_transactions/retrieve */
    private function transaction(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'GET /v1/balance_transactions/{id}');
        $transaction = $this->library->record('balance_transaction', $id, $request->account()) ?? throw StripeError::noSuch(404, 'balance transaction', $id, 'id');

        return new Response(200, $transaction->toArray($version));
    }

    public function deadlines(): array
    {
        $first = [];
        foreach ($this->library->everywhere('balance_transaction') as $transaction) {
            if ($transaction->text('status') === 'pending') {
                $first[(string) $transaction->account] = min($first[(string) $transaction->account] ?? PHP_INT_MAX, $transaction->number('available_on'));
            }
        }

        return array_map(
            fn (int $time, string $account): array => [$time, fn () => $this->settle($account === '' ? null : $account, $time)],
            array_values($first),
            array_map(strval(...), array_keys($first)),
        );
    }
}
