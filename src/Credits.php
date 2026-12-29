<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * Billing credits: what a customer can use before they pay for metered use. Newer API versions have them.
 *
 * Checked in Stripe test mode on 2026-12-28. The fake does not take credits off an invoice, and Usage stops a test that needs it.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/subscriptions/usage-based/billing-credits
 */
final readonly class Credits implements Endpoints
{
    private const PATH = '/v1/billing/credit_grants';

    private const MOVEMENTS = '/v1/billing/credit_balance_transactions';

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
            'POST '.self::PATH.'/{id}/expire' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->change($request, $version, $id, '/expire', fn (Record $grant): array => ['expires_at' => $this->now($grant)] + $grant->values),
            'POST '.self::PATH.'/{id}/void' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->change($request, $version, $id, '/void', fn (Record $grant): array => ['voided_at' => $this->now($grant)] + $grant->values),
            'GET '.self::MOVEMENTS => fn (RecordedRequest $request, ApiVersion $version): Response => (new Lists($this->library))->list(
                $request, $version, 'GET '.self::MOVEMENTS, 'billing.credit_balance_transaction', ['credit_grant' => 'credit_grant', 'customer' => ''],
                fn (array $one, array $given): bool => ! isset($given['customer']) || $this->grantOf($one, $request)?->text('customer') === $given['customer'],
            ),
            'GET '.self::MOVEMENTS.'/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                Input::read($request, $version, 'GET '.self::MOVEMENTS.'/{id}');
                $found = $this->library->record('billing.credit_balance_transaction', $id, $request->account()) ?? throw StripeError::noSuch(404, 'credit balance transaction', $id, 'id');

                return new Response(200, $found->toArray($version));
            },
            self::SUMMARY => $this->summary(...),
        ];
    }

    /** Whether a customer has credit that Stripe would take off an invoice for metered use. */
    public function has(string $customer, ?string $account): bool
    {
        return array_filter($this->grants($customer, $account), $this->isAvailable(...)) !== [];
    }

    /** @link https://docs.stripe.com/api/billing/credit-grant/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH);
        $customer = is_string($given['customer'] ?? null) ? $given['customer'] : throw StripeError::missingParameter('customer');
        $now = $this->customer($customer, $request)->now();
        $amount = is_array($given['amount'] ?? null) ? $given['amount'] : [];
        $money = is_array($amount['monetary'] ?? null) ? $amount['monetary'] : throw StripeError::missingParameter('amount[monetary]');
        if (! is_int($money['value'] ?? null) || $money['value'] < 1) {
            throw StripeError::rule('The amount of a credit grant has to be at least 1.', 'amount[monetary][value]', 'parameter_invalid_integer');
        }
        $grant = $this->library->add(new Record('billing.credit_grant', Id::make('credgr_test'), $request->account(), [
            'category' => 'paid', 'effective_at' => $now, 'expires_at' => null, 'metadata' => [], 'name' => null, 'priority' => 50,
            ...$given,
            'updated' => $now, 'voided_at' => null,
        ], $now));
        $this->events->record('billing.credit_grant.created', $grant);
        if ($grant->number('effective_at') <= $now) {
            $this->events->record('billing.credit_balance_transaction.created', $this->library->add(new Record('billing.credit_balance_transaction', Id::make('cbtxn_test'), $request->account(), [
                'credit' => ['amount' => $amount, 'credits_application_invoice_voided' => null, 'type' => 'credits_granted'],
                'credit_grant' => $grant->id,
                'debit' => null,
                'effective_at' => $grant->number('effective_at'),
                'type' => 'credit',
            ])));
        }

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
        $this->customer($customer, $request);
        $filter = is_array($given['filter'] ?? null) ? $given['filter'] : [];
        $available = [];
        foreach ($this->grants($customer, $request->account()) as $grant) {
            if (isset($filter['credit_grant']) && $filter['credit_grant'] !== $grant->id) {
                continue;
            }
            $money = $grant->map('amount')['monetary'] ?? null;
            $money = is_array($money) ? $money : [];
            $currency = is_string($money['currency'] ?? null) ? $money['currency'] : '';
            $value = is_int($money['value'] ?? null) ? $money['value'] : 0;
            $available[$currency] = ($available[$currency] ?? 0) + ($this->isAvailable($grant) ? $value : 0);
        }
        $amount = fn (string $currency, int $value): array => ['monetary' => ['currency' => $currency, 'value' => $value], 'type' => 'monetary'];

        return new Response(200, Specification::complete('billing.credit_balance_summary', [
            'object' => 'billing.credit_balance_summary',
            'balances' => array_map(fn (string $currency, int $value): array => ['available_balance' => $amount($currency, $value), 'ledger_balance' => $amount($currency, $value)], array_keys($available), array_values($available)),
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
