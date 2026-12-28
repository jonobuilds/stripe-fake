<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\LiveKeyRefused;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use ReflectionProperty;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\StreamingClientInterface;
use Stripe\Stripe;

/** Answers every stripe-php call made in this process, without a network. */
final class StripeFake
{
    private static ?self $installed = null;

    private function __construct(
        private readonly FakeHttpClient $client,
        private readonly PaymentIntents $paymentIntents,
        private readonly Refunds $refunds,
        private readonly SetupIntents $setupIntents,
        private readonly Billing $billing,
        private readonly Renewals $renewals,
        private readonly Events $events,
        private readonly OutcomeQueue $requestFailures,
        private readonly ?ClientInterface $previousClient,
        private readonly ?StreamingClientInterface $previousStreamingClient,
    ) {}

    public static function install(): self
    {
        if (self::$installed !== null) {
            self::finish();

            throw new StripeFakeException(
                'A Stripe fake is already installed. Call StripeFake::install() once per test. If you did, an earlier test '
                .'did not clean up: add the JonoBuilds\StripeFake\PHPUnit\CleansUpStripeFake trait to its test case.'
            );
        }

        $key = ApiKey::from((string) Stripe::getApiKey());
        if ($key->isLive) {
            throw LiveKeyRefused::key($key->redacted);
        }

        $previous = self::currentClient('httpClient', '_httpClient');
        $previousStreaming = self::currentClient('streamingHttpClient', '_streamingHttpClient');

        $events = new Events;
        $vault = new Vault($events);
        $billing = new Billing($vault, $events);
        $paymentIntents = new PaymentIntents($vault, $events, $billing);
        $setupIntents = new SetupIntents($vault, $events, $billing);
        $refunds = new Refunds($paymentIntents, $events);
        $catalogue = new Catalogue;
        $requestFailures = new OutcomeQueue;
        $client = new FakeHttpClient(
            $paymentIntents,
            $refunds,
            new Customers($vault, $events, $billing),
            new PaymentMethods($vault, $events, $billing),
            $setupIntents,
            new Products($catalogue, $events),
            new Prices($catalogue, $events),
            new Subscriptions($vault, $catalogue, $billing, $paymentIntents, $setupIntents, $events),
            new Invoices($vault, $billing),
            new Expansion($vault, $paymentIntents, $setupIntents, $catalogue, $billing),
            $events,
            $requestFailures,
        );
        ApiRequestor::setHttpClient($client);
        ApiRequestor::setStreamingHttpClient($client);

        return self::$installed = new self(
            $client,
            $paymentIntents,
            $refunds,
            $setupIntents,
            $billing,
            new Renewals($vault, $catalogue, $billing, $paymentIntents, $setupIntents, $events),
            $events,
            $requestFailures,
            $previous instanceof ClientInterface ? $previous : null,
            $previousStreaming instanceof StreamingClientInterface ? $previousStreaming : null,
        );
    }

    /**
     * Puts the previous client back, clears all state and returns the problems the test should fail on.
     * The Pest plugin and the PHPUnit trait call this after every test.
     *
     * @return list<string>
     */
    public static function finish(): array
    {
        $fake = self::$installed;
        if ($fake === null) {
            return [];
        }

        self::$installed = null;
        // @phpstan-ignore argument.type (null makes stripe-php create its normal curl client on the next request)
        ApiRequestor::setHttpClient($fake->previousClient);
        // @phpstan-ignore argument.type
        ApiRequestor::setStreamingHttpClient($fake->previousStreamingClient);
        // Otherwise the next real request would report one of the fake's request IDs to Stripe.
        ApiRequestor::resetTelemetry();

        return [
            ...$fake->client->problems,
            ...$fake->requestFailures->unused(),
            ...$fake->paymentIntents->confirmations->unused(),
            ...$fake->paymentIntents->captures->unused(),
            ...$fake->refunds->outcomes->unused(),
            ...$fake->setupIntents->outcomes->unused(),
        ];
    }

    /** The next request of any kind, when it should fail before Stripe does anything. */
    public function nextRequest(): NextRequest
    {
        return new NextRequest($this->requestFailures);
    }

    public function nextConfirmation(): NextConfirmation
    {
        return new NextConfirmation($this->paymentIntents->confirmations);
    }

    /** What the customer does with a payment in the browser, where your application makes no request. */
    public function browser(string $paymentIntent): Browser
    {
        return new Browser($this->paymentIntents, $paymentIntent);
    }

    public function nextSetup(): NextSetup
    {
        return new NextSetup($this->setupIntents->outcomes);
    }

    /** What the customer does in the browser to save a card, where your application makes no request. */
    public function browserSetup(string $setupIntent): BrowserSetup
    {
        return new BrowserSetup($this->setupIntents, $setupIntent);
    }

    /** The payment that was attempted last, by your application or in the browser. */
    public function lastPayment(): LastPayment
    {
        return new LastPayment($this->paymentIntents, $this->events);
    }

    public function nextCapture(): NextCapture
    {
        return new NextCapture($this->paymentIntents->captures);
    }

    public function nextRefund(): NextRefund
    {
        return new NextRefund($this->refunds->outcomes);
    }

    /** What happens later to the refund that your application made last. */
    public function lastRefund(): LastRefund
    {
        return new LastRefund($this->refunds, $this->events);
    }

    /** What happens to a subscription as time passes: renewals, retries, and the end of a period or trial. */
    public function subscription(string $id): SubscriptionTimes
    {
        return new SubscriptionTimes($this->billing, $this->renewals, $this->events, $id);
    }

    /**
     * The last event of one type that Stripe would have sent to your webhook endpoint. Nothing is delivered: sign
     * the event and send it to your application yourself.
     *
     * @link https://docs.stripe.com/api/events/types
     *
     * @param  string  $type  Such as 'payment_intent.succeeded'.
     */
    public function lastEvent(string $type): WebhookEvent
    {
        return $this->events->last($type);
    }

    /** @return list<WebhookEvent> Every event so far, in order. Stripe does not promise to deliver them in order. */
    public function events(): array
    {
        return $this->events->sent;
    }

    /**
     * An event that the fake does not build, with the object that you describe.
     *
     * @param  array<array-key, mixed>  $object
     * @param  string|null  $account  A connected account. Your own account when null.
     */
    public function customEvent(string $type, array $object, ?string $account = null): WebhookEvent
    {
        return $this->events->custom($type, $object, $account);
    }

    /**
     * Answers an endpoint that the fake does not support. It also takes priority over one that it does.
     *
     * @param  array<array-key, mixed>  $body
     */
    public function respondTo(string $method, string $path, array $body, int $status = 200): void
    {
        if (preg_match('#^/[^?\s]+$#', $path) !== 1) {
            throw new StripeFakeException("'{$path}' would never match. Give the path alone, such as '/v1/coupons', without a host or query string.");
        }

        $this->client->respondTo($method, $path, new Response($status, $body));
    }

    /** @return list<RecordedRequest> */
    public function requests(): array
    {
        return $this->client->requests;
    }

    /** @return list<Capture> Every time money was taken on any account, including automatic captures. */
    public function captures(): array
    {
        return $this->paymentIntents->captured;
    }

    /** @param  string|null  $account  A connected account. Your own account when null. */
    public function timesCaptured(?string $account = null): int
    {
        return count($this->of($this->captures(), $account));
    }

    /**
     * The total captured in one currency, in its smallest unit.
     *
     * @param  string|null  $account  A connected account. Your own account when null.
     */
    public function captured(string $currency, ?string $account = null): int
    {
        return $this->total($this->of($this->captures(), $account), $currency);
    }

    /** @return list<RefundRecord> Every refund on any account, including those that are pending or have failed. */
    public function refunds(): array
    {
        return $this->refunds->records();
    }

    /**
     * How many refunds have succeeded and not failed since.
     *
     * @param  string|null  $account  A connected account. Your own account when null.
     */
    public function timesRefunded(?string $account = null): int
    {
        return count($this->of($this->succeededRefunds(), $account));
    }

    /**
     * The total refunded in one currency, in its smallest unit. Pending and failed refunds do not count.
     *
     * @param  string|null  $account  A connected account. Your own account when null.
     */
    public function refunded(string $currency, ?string $account = null): int
    {
        return $this->total($this->of($this->succeededRefunds(), $account), $currency);
    }

    /** @return list<RefundRecord> */
    private function succeededRefunds(): array
    {
        return array_values(array_filter($this->refunds(), fn (RefundRecord $refund): bool => $refund->status === 'succeeded'));
    }

    /**
     * @template T of Capture|RefundRecord
     *
     * @param  list<T>  $movements
     * @return list<T>
     */
    private function of(array $movements, ?string $account): array
    {
        return array_values(array_filter($movements, fn (Capture|RefundRecord $movement): bool => $movement->account === $account));
    }

    /** @param  list<Capture|RefundRecord>  $movements */
    private function total(array $movements, string $currency): int
    {
        if (preg_match('/^[a-z]{3}$/', $currency) !== 1) {
            throw new StripeFakeException("'{$currency}' is not a currency as Stripe writes it. Use lowercase, such as 'gbp'.");
        }

        return array_sum(array_map(
            fn (Capture|RefundRecord $movement): int => $movement->currency === $currency ? $movement->amount : 0,
            $movements,
        ));
    }

    /**
     * stripe-php has a public getter from version 16. Before that the client is a private property of a
     * release line that no longer changes, so reading it by reflection is safe. It is never written that way.
     */
    private static function currentClient(string $getter, string $property): mixed
    {
        return is_callable([ApiRequestor::class, $getter])
            ? ApiRequestor::{$getter}()
            : (new ReflectionProperty(ApiRequestor::class, $property))->getValue();
    }
}
