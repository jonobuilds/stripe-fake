<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * The endpoints for the balance of a customer. A negative amount is a credit for their next invoice.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/customer/balance
 */
final readonly class CustomerBalanceTransactions implements Endpoints
{
    private const CREATE = 'POST /v1/customers/{customer}/balance_transactions';

    private const UPDATE = 'POST /v1/customers/{customer}/balance_transactions/{transaction}';

    private const LIST = 'GET /v1/customers/{customer}/balance_transactions';

    public function __construct(private Vault $vault, private Events $events) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET /v1/customers/{id}/balance_transactions' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->list($request, $id, $version),
            'POST /v1/customers/{id}/balance_transactions' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->create($request, $id, $version),
            'GET /v1/customers/{id}/balance_transactions/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id, string $innerId): Response => $this->retrieve($request, $id, $innerId, $version),
            'POST /v1/customers/{id}/balance_transactions/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id, string $innerId): Response => $this->update($request, $id, $innerId, $version),
        ];
    }

    /** @link https://docs.stripe.com/api/customer_balance_transactions/create */
    public function create(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::CREATE, ['amount', 'currency', 'description', 'metadata']);
        $customer = $this->customer($id, $request);
        $amount = $params->required('amount');
        if (preg_match('/^-?[0-9]{1,12}$/', $amount) !== 1) {
            throw StripeError::notAnInteger('amount');
        }
        if ((int) $amount === 0) {
            throw StripeError::billingRule('The amount of a balance transaction cannot be zero.');
        }
        $currency = strtolower($params->required('currency'));
        $description = $params->string('description');
        $metadata = Metadata::merge([], $params->metadata());

        $before = clone $customer;
        $transaction = $customer->addToBalance((int) $amount, $currency, 'adjustment');
        $transaction->description = $description === '' ? null : $description;
        $transaction->metadata = $metadata;
        $this->events->changed('customer.updated', $before, $customer);

        return new Response(200, $transaction->toArray($version));
    }

    /** @link https://docs.stripe.com/api/customer_balance_transactions/retrieve */
    public function retrieve(RecordedRequest $request, string $id, string $transaction, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);

        return new Response(200, $this->find($id, $transaction, $request)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/customer_balance_transactions/update */
    public function update(RecordedRequest $request, string $id, string $transaction, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::UPDATE, ['description', 'metadata']);
        $transaction = $this->find($id, $transaction, $request);
        $metadata = Metadata::merge($transaction->metadata, $params->metadata());
        if ($params->has('description')) {
            $transaction->description = $params->isEmpty('description') ? null : $params->string('description');
        }
        $transaction->metadata = $metadata;

        return new Response(200, $transaction->toArray($version));
    }

    /** @link https://docs.stripe.com/api/customer_balance_transactions/list */
    public function list(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::LIST, [...Page::PARAMETERS, 'created', 'invoice']);
        $created = Lists::range($params, 'created');
        $invoice = $params->notEmpty('invoice');

        return Page::of($this->customer($id, $request)->balanceTransactions, fn (CustomerBalanceTransaction $one): bool => Lists::isWithin($created, $one->created) && ($invoice === null || $one->invoice === $invoice), $params, $request->path, StripeError::noSuchBalanceTransaction(...), $version);
    }

    private function customer(string $id, RecordedRequest $request): Customer
    {
        $customer = $this->vault->customer($id, $request->account());

        return $customer === null || $customer->isDeleted ? throw StripeError::noSuchCustomer($id, 404, 'customer') : $customer;
    }

    private function find(string $customer, string $id, RecordedRequest $request): CustomerBalanceTransaction
    {
        return $this->customer($customer, $request)->balanceTransactions[$id] ?? throw StripeError::noSuchBalanceTransaction($id);
    }
}
