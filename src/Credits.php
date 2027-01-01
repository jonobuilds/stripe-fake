<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * Billing credits: what a customer can use before they pay for metered use. Newer API versions have them.
 *
 * Checked in Stripe test mode on 2026-12-28, and on 2026-12-30 with invoices of test clocks. In which order an invoice shows several credits of
 * one line after it is final changes there from one invoice to the next. Here it is the order in which they are used.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/subscriptions/usage-based/billing-credits
 */
final readonly class Credits implements Deadlines, Endpoints
{
    private const PATH = '/v1/billing/credit_grants';

    private const MOVEMENTS = '/v1/billing/credit_balance_transactions';

    /** "Customers can have up to 100 unused credit grants at a time." */
    private const MOST_UNUSED = 100;

    private const SUMMARY = 'GET /v1/billing/credit_balance_summary';

    public function __construct(private Library $library, private Events $events, private Vault $vault) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        $grants = (new Resource(
            $this->library, $this->events, 'billing.credit_grant', self::PATH, 'credgr_test', 'credit_grant_id',
            create: fn (): array => [],
            filters: ['customer' => 'customer'],
            without: ['create', 'retrieve', 'update'],
        ))->routes();

        return [
            ...$grants,
            'POST '.self::PATH => $this->create(...),
            'GET '.self::PATH.'/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                Input::read($request, $version, 'GET '.self::PATH.'/{id}');

                return new Response(200, $this->find($id, $request)->toArray($version));
            },
            'POST '.self::PATH.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->change($request, $version, $id, '', fn (Record $grant, array $given): array => Input::merge($grant->values, $given)),
            'POST '.self::PATH.'/{id}/expire' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->change($request, $version, $id, '/expire', function (Record $grant): array {
                $this->takeRest($grant, 'credits_expired');

                return ['expires_at' => $this->now($grant)] + $grant->values;
            }),
            'POST '.self::PATH.'/{id}/void' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->change($request, $version, $id, '/void', function (Record $grant): array {
                if ($this->isUsed($grant)) {
                    throw StripeError::usedCredits($grant->id);
                }
                $this->takeRest($grant, 'credits_voided');

                return ['voided_at' => $this->now($grant)] + $grant->values;
            }),
            'GET '.self::MOVEMENTS => function (RecordedRequest $request, ApiVersion $version): Response {
                array_map(fn (Customer $customer) => $this->settle($customer), array_values($this->vault->customers($request->account())));

                return (new Lists($this->library))->list(
                    $request, $version, 'GET '.self::MOVEMENTS, 'billing.credit_balance_transaction', ['credit_grant' => 'credit_grant', 'customer' => ''],
                    fn (array $one, array $given): bool => ! isset($given['customer']) || $this->grantOf($one, $request)?->text('customer') === $given['customer'],
                );
            },
            'GET '.self::MOVEMENTS.'/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                Input::read($request, $version, 'GET '.self::MOVEMENTS.'/{id}');
                $found = $this->library->record('billing.credit_balance_transaction', $id, $request->account()) ?? throw StripeError::noSuch(404, 'credit balance transaction', $id, 'id');

                return new Response(200, $found->toArray($version));
            },
            self::SUMMARY => $this->summary(...),
        ];
    }

    /**
     * How the credits of a customer pay for the lines of an invoice, one line after the other. Null when there is nothing to use.
     *
     * @link https://docs.stripe.com/billing/subscriptions/usage-based/billing-credits#apply-credit-grants
     *
     * @return (Closure(InvoiceLine, int): list<array{grant: Record, amount: int, transaction: string|null}>)|null
     */
    public function sharing(Invoice $invoice): ?Closure
    {
        $grants = $invoice->subscription === null || $invoice->reason === 'manual' ? [] : $this->usable($invoice);
        if ($grants === []) {
            return null;
        }
        $left = array_map($this->rest(...), $grants);

        return function (InvoiceLine $line, int $sum) use ($grants, &$left): array {
            $used = [];
            foreach ($grants as $place => $grant) {
                $amount = self::isFor($grant, $line->item->price) ? min($left[$place], $sum) : 0;
                if ($amount > 0) {
                    $used[] = ['grant' => $grant, 'amount' => $amount, 'transaction' => null];
                    $left[$place] -= $amount;
                    $sum -= $amount;
                }
            }

            return $used;
        };
    }

    /**
     * An invoice becomes final and uses the credits.
     *
     * @return array<string, list<array{grant: Record, amount: int, transaction: string|null}>> By line.
     */
    public function apply(Invoice $invoice, int $now): array
    {
        $used = $invoice->sums()->credits;
        $since = $invoice->subscription?->isClassic() === true ? $invoice->created : $now; // Checked with test clocks in both billing modes on 2026-12-30.
        foreach ($used as $line => $all) {
            foreach ($all as $place => $one) {
                $this->grantIfDue($one['grant'], PHP_INT_MAX, $now);
                $all[$place] = ['transaction' => $this->move($one['grant'], 'debit', 'credits_applied', $one['amount'], $now, ['invoice' => $invoice->id, 'invoice_line_item' => $line], $since)->id] + $one;
            }
            $used[$line] = $all;
        }

        return $used;
    }

    /**
     * What a void invoice had used is there again, unless it has expired since.
     *
     * @link https://docs.stripe.com/billing/subscriptions/usage-based/billing-credits#void-invoices-and-issue-credit-notes
     */
    public function giveBack(Invoice $invoice): void
    {
        foreach ($invoice->isDraft() ? [] : $invoice->sums()->credits as $line => $all) {
            foreach ($all as $one) {
                $this->move($one['grant'], 'credit', 'credits_application_invoice_voided', $one['amount'], $invoice->now(), ['invoice' => $invoice->id, 'invoice_line_item' => $line]);
            }
        }
    }

    /** Credits that begin later are only granted then. */
    public function settle(Customer $customer, ?int $now = null): void
    {
        foreach ($this->grants($customer->id, $customer->account) as $grant) {
            $this->grantIfDue($grant, $now ?? $customer->now(), $now ?? $customer->now());
        }
    }

    public function deadlines(): array
    {
        $all = [];
        foreach ($this->library->everywhere('billing.credit_grant') as $grant) {
            $customer = $this->vault->customer((string) $grant->text('customer'), $grant->account);
            if ($customer !== null && $customer->clock === null && $grant->values['voided_at'] === null && ! $this->isGranted($grant)) {
                $all[] = [$grant->number('effective_at'), fn () => $this->settle($customer)];
            }
        }

        return $all;
    }

    /**
     * How an invoice or one of its lines shows them. A preview or a draft has no transaction yet.
     *
     * @param  list<array{grant: Record, amount: int, transaction: string|null}>  $used
     * @return list<array{amount: int, credit_balance_transaction: string|null, type: string}>
     */
    public static function show(array $used): array
    {
        return array_map(fn (array $one): array => ['amount' => $one['amount'], 'credit_balance_transaction' => $one['transaction'], 'type' => 'credit_balance_transaction'], $used);
    }

    /** @link https://docs.stripe.com/api/billing/credit-grant/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH);
        $customer = is_string($given['customer'] ?? null) ? $given['customer'] : throw StripeError::missingParameter('customer');
        $owner = $this->customer($customer, $request);
        $now = $owner->now();
        $amount = is_array($given['amount'] ?? null) ? $given['amount'] : [];
        if (Tree::get($given, 'applicability_config.scope.price_type') !== null && Tree::get($given, 'applicability_config.scope.prices') !== null) { // Checked in Stripe test mode on 2027-01-01.
            throw StripeError::refusedValue('You may only specify one of these parameters: price_type, prices.', 'applicability_config[scope][price_type]');
        }
        $money = is_array($amount['monetary'] ?? null) ? $amount['monetary'] : throw StripeError::missingParameter('amount[monetary]');
        if (! is_int($money['value'] ?? null) || $money['value'] < 1) {
            throw StripeError::rule('The amount of a credit grant has to be at least 1.', 'amount[monetary][value]', 'parameter_invalid_integer');
        }
        if (count(array_filter($this->grants($customer, $request->account()), $this->isUnused(...))) >= self::MOST_UNUSED) {
            throw StripeError::rule('A customer can have '.self::MOST_UNUSED.' unused credit grants at most.');
        }
        $grant = $this->library->add(new Record('billing.credit_grant', Id::make('credgr_test'), $request->account(), [
            'category' => 'paid', 'effective_at' => $now, 'expires_at' => null, 'metadata' => [], 'name' => '', 'priority' => 50,
            ...$given,
            'updated' => $now, 'voided_at' => null, 'test_clock' => $owner->clock?->id,
        ], $now));
        $this->events->record('billing.credit_grant.created', $grant);
        $this->grantIfDue($grant, $now, $now);

        return new Response(200, $grant->toArray($version));
    }

    /** @param  Closure(Record, array<string, mixed>): array<string, mixed>  $change */
    private function change(RecordedRequest $request, ApiVersion $version, string $id, string $action, Closure $change): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}'.$action);
        $grant = $this->find($id, $request);
        if ($action !== '' && $grant->values['voided_at'] !== null) {
            throw StripeError::rule("The credit grant {$id} was voided already.");
        }
        $before = clone $grant;
        $grant->values = ['updated' => $this->now($grant)] + $change($grant, $given);
        $this->events->changed('billing.credit_grant.updated', $before, $grant);

        return new Response(200, $grant->toArray($version));
    }

    /** @link https://docs.stripe.com/api/billing/credit-balance-summary/retrieve */
    private function summary(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, self::SUMMARY);
        $customer = is_string($given['customer'] ?? null) ? $given['customer'] : throw StripeError::missingParameter('customer');
        $this->settle($this->customer($customer, $request));
        $filter = is_array($given['filter'] ?? null) ? $given['filter'] : [];
        $scope = is_array($filter['applicability_scope'] ?? null) ? $filter['applicability_scope'] : null;
        $available = $ledger = [];
        foreach ($this->grants($customer, $request->account()) as $grant) {
            if (isset($filter['credit_grant']) ? $filter['credit_grant'] !== $grant->id : $scope !== null && ($grant->values['voided_at'] !== null || ! self::hasScope($grant, $scope))) {
                continue;
            }
            $currency = self::currency($grant);
            $rest = $this->isGranted($grant) ? $this->rest($grant) : 0;
            $ledger[$currency] = ($ledger[$currency] ?? 0) + $rest;
            $available[$currency] = ($available[$currency] ?? 0) + ($this->isAvailable($grant) ? $rest : 0);
        }
        $amount = fn (string $currency, int $value): array => ['monetary' => ['currency' => $currency, 'value' => $value], 'type' => 'monetary'];

        return new Response(200, Specification::complete('billing.credit_balance_summary', [
            'object' => 'billing.credit_balance_summary',
            'balances' => array_map(fn (string $currency): array => ['available_balance' => $amount($currency, $available[$currency]), 'ledger_balance' => $amount($currency, $ledger[$currency])], array_keys($ledger)),
            'customer' => $customer,
        ], $version));
    }

    /** @return list<Record> */
    private function grants(string $customer, ?string $account): array
    {
        return array_values(array_filter($this->library->records('billing.credit_grant', $account), fn (Record $grant): bool => $grant->text('customer') === $customer));
    }

    private function isAvailable(Record $grant): bool
    {
        $end = $grant->values['expires_at'] ?? null;
        $now = $this->now($grant);

        return ($grant->values['voided_at'] ?? null) === null && $grant->number('effective_at') <= $now && ($end === null || $end > $now);
    }

    /**
     * What an invoice can use, in the order in which it does.
     *
     * @link https://docs.stripe.com/billing/subscriptions/usage-based/billing-credits#credit-grant-eligibility
     *
     * @return list<Record>
     */
    private function usable(Invoice $invoice): array
    {
        $end = $invoice->period()['end'];
        $grants = array_values(array_filter($this->grants($invoice->customer->id, $invoice->account), fn (Record $grant): bool => $grant->values['voided_at'] === null
            && self::currency($grant) === $invoice->currency
            && $grant->number('effective_at') <= $end
            && ($grant->values['expires_at'] === null || $grant->number('expires_at') > $end)
            && $this->rest($grant) > 0));
        $order = fn (Record $grant): array => [$grant->number('priority'), $grant->values['expires_at'] ?? PHP_INT_MAX, $grant->text('category') === 'promotional' ? 0 : 1, $grant->number('effective_at'), $grant->created];
        usort($grants, fn (Record $one, Record $other): int => $order($one) <=> $order($other));

        return $grants;
    }

    /** Only what a meter counts, and not what usage records report. */
    private static function isFor(Record $grant, Price $price): bool
    {
        $prices = self::scope($grant)['prices'] ?? null;

        return $price->isMetered() && $price->meter !== null && (! is_array($prices) || $prices === [] || in_array($price->id, array_column($prices, 'id'), true));
    }

    /** @param  array<array-key, mixed>  $wanted */
    private static function hasScope(Record $grant, array $wanted): bool
    {
        $scope = self::scope($grant);
        $prices = fn (mixed $given): array => is_array($given) ? array_filter(array_column($given, 'id'), is_string(...)) : [];

        return isset($wanted['prices']) ? array_intersect($prices($wanted['prices']), $prices($scope['prices'] ?? null)) !== [] : ($scope['price_type'] ?? null) === ($wanted['price_type'] ?? null);
    }

    /** @return array<array-key, mixed> */
    private static function scope(Record $grant): array
    {
        $scope = $grant->map('applicability_config')['scope'] ?? null;

        return is_array($scope) ? $scope : [];
    }

    private static function currency(Record $grant): string
    {
        $money = $grant->map('amount')['monetary'] ?? null;

        return is_array($money) && is_string($money['currency'] ?? null) ? $money['currency'] : '';
    }

    /** What is left of a grant, whether it has expired or not. */
    private function rest(Record $grant): int
    {
        $money = $grant->map('amount')['monetary'] ?? null;
        $rest = $this->isGranted($grant) || ! is_array($money) || ! is_int($money['value'] ?? null) ? 0 : $money['value'];
        foreach ($this->movements($grant) as $movement) {
            $isDebit = $movement->text('type') === 'debit';
            $moved = $movement->map($isDebit ? 'debit' : 'credit')['amount'] ?? null;
            $value = is_array($moved) && is_array($moved['monetary'] ?? null) ? $moved['monetary']['value'] ?? 0 : 0;
            $rest += is_int($value) ? ($isDebit ? -$value : $value) : 0;
        }

        return $rest;
    }

    /** @return list<Record> */
    private function movements(Record $grant): array
    {
        return array_values(array_filter($this->library->records('billing.credit_balance_transaction', $grant->account), fn (Record $movement): bool => $movement->text('credit_grant') === $grant->id));
    }

    private function isGranted(Record $grant): bool
    {
        return $this->movements($grant) !== [];
    }

    private function isUsed(Record $grant): bool
    {
        return array_filter($this->movements($grant), fn (Record $movement): bool => ($movement->map('debit')['type'] ?? null) === 'credits_applied') !== [];
    }

    private function isUnused(Record $grant): bool
    {
        $end = $grant->values['expires_at'];

        return $grant->values['voided_at'] === null && ($end === null || $end > $this->now($grant)) && $this->rest($grant) > 0;
    }

    /** @param  int  $until  Whether credits that begin by then are granted. */
    private function grantIfDue(Record $grant, int $until, int $now): void
    {
        if ($grant->values['voided_at'] === null && $grant->number('effective_at') <= $until && ! $this->isGranted($grant)) {
            $this->move($grant, 'credit', 'credits_granted', $this->rest($grant), $now, effectiveAt: $grant->number('effective_at'));
        }
    }

    /** Nothing moves when nothing is left, or was there yet. */
    private function takeRest(Record $grant, string $type): void
    {
        if ($this->isGranted($grant) && $this->rest($grant) > 0) {
            $this->move($grant, 'debit', $type, $this->rest($grant), $this->now($grant));
        }
    }

    /**
     * @param  'credit'|'debit'  $side
     * @param  array{invoice: string, invoice_line_item: string}|null  $for
     */
    private function move(Record $grant, string $side, string $type, int $amount, int $now, ?array $for = null, ?int $effectiveAt = null): Record
    {
        $detail = $side === 'debit' ? 'credits_applied' : 'credits_application_invoice_voided';
        $movement = $this->library->add(new Record('billing.credit_balance_transaction', Id::make('cbtxn_test'), $grant->account, [
            $side === 'debit' ? 'credit' : 'debit' => null,
            $side => ['amount' => ['monetary' => ['currency' => self::currency($grant), 'value' => $amount], 'type' => 'monetary'], $detail => $for, 'type' => $type],
            'credit_grant' => $grant->id,
            'effective_at' => $effectiveAt ?? $now,
            'test_clock' => $grant->text('test_clock'),
            'type' => $side,
        ], $now));
        $this->events->record('billing.credit_balance_transaction.created', $movement);

        return $movement;
    }

    /** @param  array<string, mixed>  $movement */
    private function grantOf(array $movement, RecordedRequest $request): ?Record
    {
        return is_string($movement['credit_grant'] ?? null) ? $this->library->record('billing.credit_grant', $movement['credit_grant'], $request->account()) : null;
    }

    private function customer(string $id, RecordedRequest $request): Customer
    {
        $customer = $this->vault->customer($id, $request->account());

        return $customer === null || $customer->isDeleted ? throw StripeError::noSuchCustomer($id, 400, 'customer') : $customer;
    }

    private function now(Record $grant): int
    {
        return $this->vault->customer((string) $grant->text('customer'), $grant->account)?->now() ?? Clock::now();
    }

    /** Stripe answers with the status 400 and without a code. */
    private function find(string $id, RecordedRequest $request): Record
    {
        return $this->library->record('billing.credit_grant', $id, $request->account()) ?? throw StripeError::rule("There is no credit grant {$id}.", 'credit_grant_id');
    }
}
