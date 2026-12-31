<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use LogicException;

/**
 * The cards and bank accounts of a customer from before payment methods.
 *
 * Checked in Stripe test mode on 2026-12-30, except for cards: Stripe refused every card token in six accounts and in every API version from
 * 2023-08-16. So the fake refuses them too, unless the test says that the account still takes them.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/cards
 * @link https://docs.stripe.com/api/customer_bank_accounts
 */
final readonly class CustomerSources implements Endpoints
{
    /** The two older paths do the same, for one kind. */
    /** Of the parameter source. */
    public const OLDER_NAMES = ['card', 'bank_account', 'alipay_account'];

    private const KINDS = ['sources' => null, 'cards' => Source::CARD, 'bank_accounts' => Source::BANK_ACCOUNT];

    private const FOR_CARD = ['address_city', 'address_country', 'address_line1', 'address_line2', 'address_state', 'address_zip', 'exp_month', 'exp_year', 'metadata', 'name'];

    private const FOR_BANK_ACCOUNT = ['account_holder_name', 'account_holder_type', 'metadata'];

    /** What the microdeposits are in test mode. @link https://docs.stripe.com/ach-deprecated#testing-ach */
    private const AMOUNTS = [32, 45];

    private const MOST_ATTEMPTS = 3;

    public function __construct(private Vault $vault, private Events $events, private Billing $billing) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        $routes = [];
        foreach (self::KINDS as $name => $kind) {
            $path = "/v1/customers/{id}/{$name}";
            $routes += [
                "POST {$path}" => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->create($request, $version, $id, "POST {$path}"),
                "GET {$path}" => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->list($request, $version, $id, "GET {$path}", $kind),
                "GET {$path}/{id}" => fn (RecordedRequest $request, ApiVersion $version, string $id, string $source): Response => new Response(200, $this->find($id, $source, $request, $kind)[1]->toArray($version)),
                "POST {$path}/{id}" => fn (RecordedRequest $request, ApiVersion $version, string $id, string $source): Response => $this->update($request, $version, $id, $source, "POST {$path}/{id}"),
                "DELETE {$path}/{id}" => fn (RecordedRequest $request, ApiVersion $version, string $id, string $source): Response => $this->delete($request, $id, $source),
            ];
            if ($kind !== Source::CARD) {
                $routes["POST {$path}/{id}/verify"] = fn (RecordedRequest $request, ApiVersion $version, string $id, string $source): Response => $this->verify($request, $version, $id, $source, "POST {$path}/{id}/verify");
            }
        }

        return $routes;
    }

    /** @link https://docs.stripe.com/api/cards/create */
    private function create(RecordedRequest $request, ApiVersion $version, string $id, string $endpoint): Response
    {
        $name = array_values(array_intersect(['source', ...self::OLDER_NAMES], array_keys($request->params)))[0] ?? 'source';
        $token = $request->params[$name] ?? null;
        if ($token === '') {
            throw StripeError::refusedValue('source cannot be empty.', 'source');
        }
        self::ensureToken($token, $request);
        $given = Input::read($request, $version, $endpoint);
        $customer = $this->customer($id, $request, 400);
        $method = $this->ofToken($token ?? throw StripeError::missingParameter('source'), $request, $name);
        foreach ($method->type() === PaymentTypes::CARD ? [] : $this->vault->sources($customer) as $other) {
            if ($other->fingerprint() === $method->fingerprint()) {
                throw StripeError::sourceExists();
            }
        }
        $source = self::sourceOf($method);
        $source->metadata = Metadata::merge([], is_array($given['metadata'] ?? null) ? $given['metadata'] : []);
        $before = clone $customer;
        $this->vault->addSource($method, $customer);
        $this->events->record('customer.source.created', $source);
        $this->events->afterwards(fn () => $this->events->changed('customer.updated', $before, $customer));

        return new Response(200, $source->toArray($version));
    }

    /**
     * What a token stands for, before a customer has it.
     *
     * @param  mixed  $token  A test token, such as btok_us_verified or tok_visa.
     * @param  string  $param  Which one of the request it came in.
     */
    public function ofToken(mixed $token, RecordedRequest $request, string $param = 'source'): PaymentMethod
    {
        $token = (string) self::ensureToken($token, $request);
        $testCard = TestCards::fromToken($token);
        if ($testCard !== null) {
            if (! AccountSettings::current()->takesCardTokens) {
                throw StripeError::cardTokensEnded();
            }
            $code = TestCards::declineAttached($testCard);

            return $code === null ? $this->vault->makeSource($testCard, $request->account(), Source::CARD, 'verified') : throw StripeError::cannotAttach($code);
        }
        if ($token === 'btok_gb') {
            throw StripeError::refusedValue('This kind of bank account cannot be a source of a customer.', $param);
        }
        [$name, $status] = TestBankAccounts::fromToken($token) ?? throw StripeError::noSuch(400, 'token', $token, $param);

        return $this->vault->makeSource($name, $request->account(), Source::BANK_ACCOUNT, $status);
    }

    private static function ensureToken(mixed $token, RecordedRequest $request): ?string
    {
        return $token === null || is_string($token) ? $token : throw UnsupportedRequest::detail($request->method, $request->path, 'the details of a card or a bank account as a source (use one of Stripe\'s test tokens, such as btok_us_verified)');
    }

    /** @link https://docs.stripe.com/api/cards/list */
    private function list(RecordedRequest $request, ApiVersion $version, string $id, string $endpoint, ?string $kind): Response
    {
        $given = Input::read($request, $version, $endpoint);
        $kind ??= is_string($given['object'] ?? null) ? $given['object'] : null;
        $sources = array_map(self::sourceOf(...), $this->vault->sources($this->customer($id, $request, 404)));

        return Page::inOrder(
            $sources,
            fn (Source $source): bool => $kind === null || $source->kind() === $kind,
            fn (Source $source): array => $source->toArray($version),
            Parameters::ofPage($request),
            $request->path,
            fn (string $missing, string $param): StripeError => StripeError::noSuch(400, 'source', $missing, $param),
        );
    }

    /**
     * The event about it never says what changed.
     *
     * @link https://docs.stripe.com/api/cards/update
     */
    private function update(RecordedRequest $request, ApiVersion $version, string $id, string $sourceId, string $endpoint): Response
    {
        [$method, $source] = $this->find($id, $sourceId, $request);
        foreach (array_diff(array_map(strval(...), array_keys($request->params)), $source->isBankAccount() ? self::FOR_BANK_ACCOUNT : self::FOR_CARD, ['expand']) as $name) {
            throw StripeError::unknownParameter($name);
        }
        if (($request->params['account_holder_name'] ?? null) === '') {
            throw StripeError::emptyParameter('account_holder_name');
        }
        $given = Input::read($request, $version, $endpoint);
        [$month, $year] = $method->expiry(Parameters::ofPage($request));
        $details = [];
        foreach (['city', 'country', 'line1', 'line2', 'state', 'postal_code' => 'zip'] as $line => $name) {
            if (array_key_exists("address_{$name}", $given)) {
                $details['address'][is_string($line) ? $line : $name] = is_string($given["address_{$name}"]) ? $given["address_{$name}"] : '';
            }
        }
        foreach (['name', 'account_holder_name'] as $name) {
            if (array_key_exists($name, $given)) {
                $details['name'] = is_string($given[$name]) ? $given[$name] : '';
            }
        }
        $billingDetails = $method->billingDetails->with(Parameters::ofPage(RecordedRequest::fromStripePhp($request->method, $request->path, $request->headers, $details === [] ? [] : ['billing_details' => $details], 0)));

        $method->billingDetails = $billingDetails;
        [$method->expiryMonth, $method->expiryYear] = [$month, $year];
        if (is_string($given['account_holder_type'] ?? null)) {
            $method->holder = ['account_holder_type' => $given['account_holder_type']] + ($method->holder ?? []);
        }
        if (array_key_exists('metadata', $given)) {
            $source->metadata = Metadata::merge($source->metadata, is_array($given['metadata']) ? $given['metadata'] : '');
        }
        $this->events->record('customer.source.updated', $source);

        return new Response(200, $source->toArray($version));
    }

    /** @link https://docs.stripe.com/api/customer_bank_accounts/verify */
    private function verify(RecordedRequest $request, ApiVersion $version, string $id, string $sourceId, string $endpoint): Response
    {
        $given = Input::read($request, $version, $endpoint);
        [, $source] = $this->find($id, $sourceId, $request);
        if (! $source->isBankAccount()) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'the verification of a card');
        }
        $amounts = is_array($given['amounts'] ?? null) ? array_values($given['amounts']) : [];
        if (count($amounts) !== 2) {
            throw StripeError::refusedValue('Send the amounts of both microdeposits.');
        }
        if ($source->status === 'verified') {
            throw StripeError::refusedValue('This bank account is verified already.');
        }
        sort($amounts);
        if ($source->status === 'verification_failed' || $amounts !== self::AMOUNTS) {
            $source->status = ++$source->wrongAttempts >= self::MOST_ATTEMPTS ? 'verification_failed' : $source->status;

            throw StripeError::wrongMicrodeposits();
        }
        $source->status = 'verified';
        $this->events->record('customer.source.updated', $source, ['status' => 'new']);

        return new Response(200, $source->toArray($version));
    }

    /** @link https://docs.stripe.com/api/cards/delete */
    private function delete(RecordedRequest $request, string $id, string $sourceId): Response
    {
        Parameters::refuseAll($request);
        [$method, $source] = $this->find($id, $sourceId, $request);
        $this->vault->detach($method);
        $this->billing->cardDetached($method);

        return new Response(200, ['id' => $source->id, 'object' => $source->kind(), 'deleted' => true]);
    }

    /**
     * @param  string|null  $kind  When only one kind is asked for.
     * @return array{PaymentMethod, Source}
     */
    private function find(string $customer, string $id, RecordedRequest $request, ?string $kind = null): array
    {
        $method = $this->vault->source($id, $this->customer($customer, $request, 404)) ?? throw StripeError::noSuch(404, 'source', $id, 'id');
        $source = self::sourceOf($method);

        return $kind === null || $source->kind() === $kind ? [$method, $source] : throw StripeError::noSuch(404, $kind, $id, $kind);
    }

    private static function sourceOf(PaymentMethod $method): Source
    {
        return $method->source ?? throw new LogicException('Only a source is among the sources of a customer.');
    }

    /** @param  int  $status  A request that would change something gets a 400, as with an update of the customer. */
    private function customer(string $id, RecordedRequest $request, int $status): Customer
    {
        $customer = $this->vault->customer($id, $request->account());

        return $customer === null || $customer->isDeleted ? throw StripeError::noSuchCustomer($id, $status, 'customer') : $customer;
    }
}
