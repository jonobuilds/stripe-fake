<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * The PaymentMethod endpoints and the rules that Stripe documents for them.
 *
 * @internal
 */
final readonly class PaymentMethods implements Endpoints
{
    /** Whether a page may show it to the customer again. */
    private const REDISPLAY = ['always', 'limited', 'unspecified'];

    private const RETRIEVE = 'GET /v1/payment_methods/{payment_method}';

    private const CREATE = 'POST /v1/payment_methods';

    private const UPDATE = 'POST /v1/payment_methods/{payment_method}';

    private const LIST = 'GET /v1/payment_methods';

    private const LIST_OF_CUSTOMER = 'GET /v1/customers/{customer}/payment_methods';

    private const ATTACH = 'POST /v1/payment_methods/{payment_method}/attach';

    private const DETACH = 'POST /v1/payment_methods/{payment_method}/detach';

    public function __construct(private Vault $vault, private Events $events, private Billing $billing, private FinancialConnections $connections) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET /v1/customers/{id}/payment_methods' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->listOfCustomer($request, $id, $version),
            'GET /v1/customers/{id}/payment_methods/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id, string $innerId): Response => $this->retrieveOfCustomer($request, $id, $innerId, $version),
            'GET /v1/payment_methods' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->list($request, $version),
            'POST /v1/payment_methods' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->create($request, $version),
            'POST /v1/payment_methods/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->update($request, $id, $version),
            'GET /v1/payment_methods/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $id, $version),
            'POST /v1/payment_methods/{id}/attach' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->attach($request, $id, $version),
            'POST /v1/payment_methods/{id}/detach' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->detach($request, $id, $version),
        ];
    }

    /** @link https://docs.stripe.com/api/payment_methods/create */
    public function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::CREATE, ['allow_redisplay', 'billing_details', 'card', 'customer', 'metadata', 'type', 'us_bank_account']);
        $params->required('type');
        if ($params->string('type') === PaymentTypes::BANK_ACCOUNT && $params->has('us_bank_account')) {
            return new Response(200, $this->makeConnected($request, $params)->toArray($version));
        }
        $type = $params->oneOf('type', [PaymentTypes::CARD, ...RedirectMethods::types()]) ?? PaymentTypes::CARD;
        if ($params->has('customer')) {
            throw StripeError::customerOfNewCard();
        }
        if ($type !== PaymentTypes::CARD) {
            return new Response(200, $this->makeRedirect($type, $request, $params, $version)->toArray($version));
        }
        if (! $params->has('card')) {
            throw StripeError::missingParameter('card');
        }
        if (array_key_exists('number', $params->map('card'))) {
            throw $params->unsupported('a card number. Use a test token, such as tok_visa,');
        }
        $token = $params->nested('card', ['token'])->required('token');
        $testCard = TestCards::fromToken($token) ?? throw $params->unsupported("the token '{$token}'");
        $billingDetails = (new BillingDetails)->with($params);
        $redisplay = $params->oneOf('allow_redisplay', self::REDISPLAY);
        $metadata = $params->map('metadata');

        $card = $this->vault->makeCard($testCard, $request->account());
        $card->billingDetails = $billingDetails;
        $card->allowRedisplay = $redisplay ?? $card->allowRedisplay;
        $card->metadata = Metadata::merge([], $metadata);

        return new Response(200, $card->toArray($version));
    }

    /** From a bank account that the customer connected with Financial Connections. */
    private function makeConnected(RecordedRequest $request, Parameters $params): PaymentMethod
    {
        if ($params->has('customer')) {
            throw StripeError::customerOfNewCard();
        }
        $id = $params->nested('us_bank_account', ['financial_connections_account'])->required('financial_connections_account');
        $redisplay = $params->oneOf('allow_redisplay', self::REDISPLAY);
        $metadata = Metadata::merge([], $params->map('metadata'));
        $method = $this->connections->paymentMethod($id, (new BillingDetails)->with($params), $request->account());
        $method->allowRedisplay = $redisplay ?? $method->allowRedisplay;
        $method->metadata = $metadata;

        return $method;
    }

    /** A payment method that has no details of its own before the customer uses it. */
    private function makeRedirect(string $type, RecordedRequest $request, Parameters $params, ApiVersion $version): PaymentMethod
    {
        if ($params->has('card')) {
            throw $params->unsupported("the card parameter for a payment method of type {$type}");
        }
        $method = $this->vault->makeRedirect($type, $request->account(), $params, $version);
        $method->allowRedisplay = $params->oneOf('allow_redisplay', self::REDISPLAY) ?? $method->allowRedisplay;
        $method->metadata = Metadata::merge([], $params->map('metadata'));

        return $method;
    }

    /** @link https://docs.stripe.com/api/payment_methods/update */
    public function update(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::UPDATE, ['allow_redisplay', 'billing_details', 'card', 'metadata']);
        $card = $this->vault->find($id, $request->account(), $params, isInPath: true);
        if ($card->customer === null) {
            throw StripeError::cardNotSaved($id);
        }
        if ($card->type() !== PaymentTypes::CARD && $params->has('card')) {
            throw $params->unsupported("the card parameter for a payment method of type {$card->type()}");
        }
        // Everything is read before anything changes, so that a refused update leaves the card as it was.
        [$month, $year] = $this->expiry($card, $params->nested('card', ['exp_month', 'exp_year']));
        $billingDetails = $card->billingDetails->with($params);
        $redisplay = $params->oneOf('allow_redisplay', self::REDISPLAY) ?? $card->allowRedisplay;
        $metadata = $params->metadata();

        $before = clone $card;
        $card->expiryMonth = $month;
        $card->expiryYear = $year;
        $card->billingDetails = $billingDetails;
        $card->allowRedisplay = $redisplay;
        $card->metadata = Metadata::merge($card->metadata, $metadata);
        $this->events->changed('payment_method.updated', $before, $card);

        return new Response(200, $card->toArray($version));
    }

    /** @link https://docs.stripe.com/api/payment_methods/list */
    public function list(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::LIST, [...Page::PARAMETERS, 'allow_redisplay', 'customer', 'type']);
        $customer = $this->vault->customerFrom($params, $request->account()) ?? throw $params->unsupported('a list of payment methods without a customer');

        return $this->cardsOf($customer, $request, $params, $version);
    }

    /** @link https://docs.stripe.com/api/payment_methods/customer_list */
    public function listOfCustomer(RecordedRequest $request, string $customer, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::LIST_OF_CUSTOMER, [...Page::PARAMETERS, 'allow_redisplay', 'type']);
        $this->ensureCustomer($customer, $request);

        return $this->cardsOf($customer, $request, $params, $version);
    }

    /** @link https://docs.stripe.com/api/payment_methods/customer */
    public function retrieveOfCustomer(RecordedRequest $request, string $customer, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);
        $this->ensureCustomer($customer, $request);
        $card = $this->vault->find($id, $request->account(), Parameters::read($request, $version, self::RETRIEVE, []), isInPath: true);

        return $card->customer === $customer ? new Response(200, $card->toArray($version)) : throw StripeError::notACardOf($customer, $id);
    }

    /** @link https://docs.stripe.com/api/payment_methods/retrieve */
    public function retrieve(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);
        $params = Parameters::read($request, $version, self::RETRIEVE, []);

        return new Response(200, $this->vault->find($id, $request->account(), $params, isInPath: true)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/payment_methods/attach */
    public function attach(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::ATTACH, ['customer']);
        $customer = $this->vault->customerFrom($params, $request->account()) ?? throw StripeError::missingCustomerToAttach();
        $card = $this->vault->find($id, $request->account(), $params, isInPath: true);
        $this->vault->attach($card, $customer, $params);

        return new Response(200, $card->toArray($version));
    }

    /** @link https://docs.stripe.com/api/payment_methods/detach */
    public function detach(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::DETACH, []);
        $card = $this->vault->find($id, $request->account(), $params, isInPath: true);
        if ($card->customer === null && ! $card->isOwn) {
            throw StripeError::notAttached($id);
        }
        $this->vault->detach($card);
        $this->billing->cardDetached($card);

        return new Response(200, $card->toArray($version));
    }

    private function cardsOf(string $customer, RecordedRequest $request, Parameters $params, ApiVersion $version): Response
    {
        $type = $params->oneOf('type', array_values(array_diff(PaymentTypes::known(), [PaymentTypes::CASH])));
        $redisplay = $params->oneOf('allow_redisplay', self::REDISPLAY);

        return Page::of(
            $this->vault->cards($request->account()),
            fn (PaymentMethod $card): bool => $card->customer === $customer && ($type === null || $card->type() === $type) && ($redisplay === null || $card->allowRedisplay === $redisplay),
            $params,
            $request->path,
            StripeError::noSuchCardInList(...),
            $version,
        );
    }

    private function ensureCustomer(string $id, RecordedRequest $request): void
    {
        $customer = $this->vault->customer($id, $request->account());
        if ($customer === null || $customer->isDeleted) {
            throw StripeError::noSuchCustomer($id);
        }
    }

    /**
     * The month and year that the card has from now on. The codes come from Stripe test mode, checked on 2026-12-28.
     *
     * @return array{int, int}
     */
    private function expiry(PaymentMethod $card, Parameters $params): array
    {
        $month = $params->string('exp_month') ?? (string) $card->expiryMonth;
        $year = $params->string('exp_year') ?? (string) $card->expiryYear;
        foreach (['exp_month' => $month, 'exp_year' => $year] as $name => $value) {
            if (preg_match('/^[0-9]{1,4}$/', $value) !== 1) {
                throw $params->unsupported("the {$name} '{$value}'");
            }
        }
        $year = (int) $year < 100 ? 2000 + (int) $year : (int) $year;
        [$thisYear, $thisMonth] = [(int) date('Y', Clock::now()), (int) date('n', Clock::now())];
        if ($year > $thisYear + 20) {
            throw $params->unsupported("the exp_year {$year}, which is so far away that Stripe may refuse it");
        }
        if ($year < $thisYear) {
            throw StripeError::invalidExpiry('year');
        }
        if ((int) $month < 1 || (int) $month > 12 || ($year === $thisYear && (int) $month < $thisMonth)) {
            throw StripeError::invalidExpiry('month');
        }

        return [(int) $month, $year];
    }
}
