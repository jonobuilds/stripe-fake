<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Requests that Stripe sends on to another payment processor, with the card in them. Nothing leaves the test: it says what the other side
 * answers. Stripe opens this to accounts that ask for it, so what an open account sees follows the documentation only.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/forwarding
 */
final class Forwarding implements Endpoints
{
    private const PATH = '/v1/forwarding/requests';

    private const HIDDEN = '[REDACTED]';

    /** @var array<string, array{status: int, body: string, headers: array<string, string>}> By URL. */
    private array $answers = [];

    public function __construct(private readonly Library $library, private readonly Events $events, private readonly Vault $vault) {}

    /** @param  array<string, string>  $headers */
    public function answer(string $url, string $body, int $status, array $headers): void
    {
        $this->answers[$url] = ['status' => $status, 'body' => $body, 'headers' => $headers];
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return (new Resource(
            $this->library, $this->events, 'forwarding.request', self::PATH, 'fwdreq', null, $this->forward(...),
            handled: ['request'], without: ['update', 'delete'], called: 'ForwardingRequest',
        ))->routes();
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function forward(array $given, RecordedRequest $request): array
    {
        if (! is_array($given['request'] ?? null)) { // Checked in Stripe test mode on 2026-12-31, like the error about access.
            throw StripeError::missingParameter('request');
        }
        if ($this->answers === []) {
            throw StripeError::rule('Your account may not forward requests. Ask Stripe for access, and call forwardsRequests() in the test.', code: 'forwarding_api_inactive');
        }
        $id = is_string($given['payment_method'] ?? null) ? $given['payment_method'] : '';
        $method = $this->vault->find($id, $request->account(), Parameters::ofPage($request));
        if ($method->type() !== PaymentTypes::CARD) {
            throw StripeError::refusedValue('Only a card can be forwarded.', 'payment_method');
        }
        $url = is_string($given['url'] ?? null) ? $given['url'] : '';
        $answer = $this->answers[$url] ?? throw new StripeFakeException("The fake does not know what {$url} answers. Say so first with \$stripe->forwardsRequests('{$url}').");
        $headers = array_filter(is_array($given['request']['headers'] ?? null) ? $given['request']['headers'] : [], is_array(...));

        return [
            'metadata' => $given['metadata'] ?? [],
            'replacements' => $given['replacements'] ?? [],
            'url' => $url,
            'payment_method' => $method->id,
            'config' => $given['config'] ?? null, // Only before 2024-04-10.
            'request_context' => ['destination_duration' => 0, 'destination_ip_address' => '192.0.2.1'],
            'request_details' => [
                'body' => is_string($given['request']['body'] ?? null) ? $given['request']['body'] : '',
                'headers' => array_map(fn (array $header): array => [
                    'name' => $header['name'] ?? '',
                    'value' => strtolower(is_string($header['name'] ?? null) ? $header['name'] : '') === 'authorization' ? self::HIDDEN : $header['value'] ?? '',
                ], array_values($headers)),
                'http_method' => 'POST',
            ],
            'response_details' => [
                'body' => $answer['body'],
                'headers' => array_map(fn (string $name, string $value): array => ['name' => $name, 'value' => $value], array_keys($answer['headers']), array_values($answer['headers'])),
                'status' => $answer['status'],
            ],
        ];
    }
}
