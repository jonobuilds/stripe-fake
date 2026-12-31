<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use LogicException;

/**
 * Paths from before an object had one of its own, such as /v1/customers/{id}/subscriptions. Stripe still answers them, so a request to one is
 * read as the request that takes its place. Checked in Stripe test mode on 2026-12-31.
 *
 * @internal
 */
final readonly class OlderPaths implements Endpoints
{
    /** What takes the place of a path, when only the path differs. */
    private const MOVED = [
        '#^/v1/accounts/([^/]+)/bank_accounts(/[^/]+)?$#' => '/v1/accounts/$1/external_accounts$2',
        '#^/v1/balance/history(/[^/]+)?$#' => '/v1/balance_transactions$1',
        '#^/v1/link_account_sessions(/[^/]+)?$#' => '/v1/financial_connections/sessions$1',
        '#^/v1/linked_accounts(/.+)$#' => '/v1/financial_connections/accounts$1',
    ];

    private const REDIRECTED = [
        'POST /v1/accounts/{id}/bank_accounts', 'GET /v1/accounts/{id}/bank_accounts', 'GET /v1/accounts/{id}/bank_accounts/{id}', 'POST /v1/accounts/{id}/bank_accounts/{id}', 'DELETE /v1/accounts/{id}/bank_accounts/{id}',
        'GET /v1/balance/history', 'GET /v1/balance/history/{id}',
        'POST /v1/link_account_sessions', 'GET /v1/link_account_sessions/{id}',
        'GET /v1/linked_accounts/{id}', 'GET /v1/linked_accounts/{id}/owners', 'POST /v1/linked_accounts/{id}/disconnect', 'POST /v1/linked_accounts/{id}/refresh',
        'GET /v1/charges/{id}/dispute', 'POST /v1/charges/{id}/dispute', 'POST /v1/charges/{id}/dispute/close',
        'POST /v1/charges/{id}/refunds', 'GET /v1/charges/{id}/refunds/{id}', 'POST /v1/charges/{id}/refunds/{id}',
        'GET /v1/customers/{id}/subscriptions', 'POST /v1/customers/{id}/subscriptions',
        'GET /v1/customers/{id}/subscriptions/{id}', 'POST /v1/customers/{id}/subscriptions/{id}', 'DELETE /v1/customers/{id}/subscriptions/{id}', 'DELETE /v1/customers/{id}/subscriptions/{id}/discount',
    ];

    /** Stripe's specification still lists these, but Stripe does not know them. */
    private const GONE = [
        'GET /v1/accounts/{id}/people', 'POST /v1/accounts/{id}/people', 'GET /v1/accounts/{id}/people/{id}', 'POST /v1/accounts/{id}/people/{id}', 'DELETE /v1/accounts/{id}/people/{id}',
        'GET /v1/linked_accounts', 'GET /v1/fabric/service/integration_config', 'POST /v1/fabric/service/subscribe',
    ];

    /** @link https://docs.stripe.com/sources Every one of these needs a source, which nobody can make any more. */
    private const OF_SOURCES = [
        'POST /v1/sources/{id}', 'POST /v1/sources/{id}/verify', 'GET /v1/sources/{id}/source_transactions', 'GET /v1/sources/{id}/source_transactions/{id}', 'GET /v1/sources/{id}/mandate_notifications/{id}',
    ];

    /** What a source could be. */
    private const SOURCES = [
        'ach_credit_transfer', 'ach_debit', 'acss_debit', 'alipay', 'au_becs_debit', 'bancontact', 'card', 'card_present', 'eps', 'giropay', 'ideal', 'multibanco', 'p24', 'sepa_debit', 'sofort',
        'three_d_secure', 'wechat',
    ];

    public function __construct(private Library $library, private Vault $vault, private Billing $billing, private Disputes $disputes, private Refunds $refunds) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            ...array_fill_keys(self::REDIRECTED, fn (): Response => throw new LogicException('This request should have been read as another one.')),
            ...array_fill_keys(self::GONE, fn (RecordedRequest $request): Response => throw StripeError::unknownUrl($request->method, $request->path)),
            ...array_fill_keys(self::OF_SOURCES, fn (RecordedRequest $request, ApiVersion $version, string $id): Response => throw StripeError::noSuch(404, 'source', $id, 'source')),
            'GET /v1/sources/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => throw StripeError::noSuch(400, 'source', $id, ''),
            'POST /v1/sources' => fn (RecordedRequest $request): Response => throw self::sourceRefused($request),
            'POST /v1/external_accounts/{id}' => fn (RecordedRequest $request): Response => throw StripeError::morePermissionsNeeded(),
            'POST /v1/charges/{id}/refund' => $this->refundCharge(...),
            'GET /v1/customers/{id}/subscriptions/{id}/discount' => $this->discountOf(...),
        ];
    }

    /** The request that takes the place of an older one. Any other request stays as it is. */
    public function translate(RecordedRequest $request): RecordedRequest
    {
        foreach (self::MOVED as $pattern => $path) {
            if (preg_match($pattern, $request->path) === 1) {
                return $request->translated((string) preg_replace($pattern, $path, $request->path), $request->params);
            }
        }
        if (preg_match('#^/v1/charges/([^/]+)/(dispute|refunds)(?:/([^/]+))?$#', $request->path, $match) === 1) {
            return $this->ofCharge($request, urldecode($match[1]), $match[2], urldecode($match[3] ?? ''));
        }
        if (preg_match('#^/v1/customers/([^/]+)/subscriptions(?:/([^/]+)(/discount)?)?$#', $request->path, $match) === 1) {
            return $this->ofCustomer($request, urldecode($match[1]), urldecode($match[2] ?? ''), $match[3] ?? '');
        }

        return $request;
    }

    /** A list keeps the path that the request asked for, unless only the path has changed since. */
    public function finished(Response $response, RecordedRequest $asked): Response
    {
        return preg_match('#^/v1/customers/[^/]+/subscriptions$#', $asked->path) === 1 && ($response->body['object'] ?? null) === 'list'
            ? $response->withBody(['url' => $asked->path] + $response->body)
            : $response;
    }

    private function ofCharge(RecordedRequest $request, string $id, string $what, string $rest): RecordedRequest
    {
        if ($what === 'refunds' && $rest === '') {
            if ($request->method === 'GET') {
                return $request; // This one has not moved.
            }
            self::ensureOnce($request, 'charge');
            $this->charge($id, $request, 'id');

            return $request->translated('/v1/refunds', ['charge' => $id] + $request->params);
        }
        $charge = $this->charge($id, $request, 'charge');
        if ($what === 'refunds') {
            $refund = $this->library->find('refund', $rest, $request->account());

            return $refund instanceof Refund && ($refund->toArray(ApiVersion::newest())['charge'] ?? null) === $id ? $request->translated("/v1/refunds/{$rest}", $request->params) : throw StripeError::noSuch(404, 'refund', $rest, 'refund');
        }
        $dispute = $this->disputes->ofCharge($charge) ?? throw StripeError::refusedValue("Nobody disputes the charge {$id}.");

        return $request->translated("/v1/disputes/{$dispute->id}".($rest === '' ? '' : "/{$rest}"), $request->params);
    }

    private function ofCustomer(RecordedRequest $request, string $id, string $subscription, string $rest): RecordedRequest
    {
        self::ensureOnce($request, 'customer');
        if ($subscription === '') {
            $this->ensureCustomer($id, $request, 'customer');
            foreach ($request->method === 'GET' ? array_diff(array_map(strval(...), array_keys($request->params)), ['expand', ...Page::PARAMETERS]) : [] as $name) {
                throw StripeError::unknownParameter($name);
            }

            return $request->translated('/v1/subscriptions', ['customer' => $id] + $request->params);
        }
        $this->subscription($id, $subscription, $request);

        return $request->translated("/v1/subscriptions/{$subscription}{$rest}", $request->params);
    }

    /** It answers with the charge, and not with the refund. */
    private function refundCharge(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        self::ensureOnce($request, 'charge');
        $charge = $this->charge($id, $request, 'charge');
        $this->refunds->create($request->translated('/v1/refunds', ['charge' => $id] + $request->params), $version);

        return new Response(200, $charge->toArray($version));
    }

    private function discountOf(RecordedRequest $request, ApiVersion $version, string $customer, string $id): Response
    {
        Parameters::refuseAll($request);
        $subscription = $this->subscription($customer, $id, $request);
        $discount = $subscription->discounts[0] ?? throw StripeError::refusedValue("The subscription {$id} has no discount.");

        return new Response(200, $discount->toArray($version));
    }

    private function charge(string $id, RecordedRequest $request, string $param): Charge
    {
        $charge = $this->library->find('charge', $id, $request->account());

        return $charge instanceof Charge ? $charge : throw StripeError::noSuch(404, 'charge', $id, $param);
    }

    private function ensureCustomer(string $id, RecordedRequest $request, string $param): void
    {
        if ($this->vault->customer($id, $request->account()) === null) {
            throw StripeError::noSuch(404, 'customer', $id, $param);
        }
    }

    private function subscription(string $customer, string $id, RecordedRequest $request): Subscription
    {
        $this->ensureCustomer($customer, $request, 'id');
        $subscription = $this->billing->subscription($id, $request->account());

        return $subscription?->customer === $customer ? $subscription : throw StripeError::noSubscriptionOf($customer, $id, $request->method === 'POST' ? 400 : 404);
    }

    private static function ensureOnce(RecordedRequest $request, string $name): void
    {
        if (array_key_exists($name, $request->params)) {
            throw StripeError::refusedValue("The path of the request says the {$name} already.", $name);
        }
    }

    /**
     * Nobody can make a source any more.
     *
     * @link https://docs.stripe.com/payments/payment-methods/migrate-from-legacy-cards-sources
     */
    private static function sourceRefused(RecordedRequest $request): StripeError
    {
        $type = is_string($request->params['type'] ?? null) ? $request->params['type'] : throw StripeError::missingParameter('type');

        return match (true) {
            $type === 'card' && ! isset($request->params['card']) && ! isset($request->params['token']) => StripeError::missingParameter('card'),
            $type === 'three_d_secure' && ! isset($request->params['redirect']) => StripeError::missingParameter('redirect'),
            $type === 'klarna' => StripeError::refusedValue('A source of the type klarna no longer exists. Use a PaymentIntent.'),
            in_array($type, self::SOURCES, true) => StripeError::refusedValue('The Sources API has reached end of life. Use PaymentIntents and PaymentMethods.'),
            default => StripeError::refusedValue("There is no source of the type {$type}.", 'type'),
        };
    }
}
