<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Server;

use JonoBuilds\StripeFake\WebhookEvent;
use SensitiveParameter;

/**
 * One event on its way to one address.
 *
 * @internal
 */
final class Delivery
{
    /** How many answers are remembered, and how much of each. */
    private const MOST_TRIES = 20;

    private const MOST_LETTERS = 5000;

    public int $attempts = 0;

    /** @var list<array{at: float, why: string, status: int|null, error: string|null, body: string}> How each attempt ended, for the control panel. */
    public array $tries = [];

    /** Why the next attempt is made. */
    public string $why = 'First time';

    private ?string $id = null;

    public bool $isStarted = false;

    /** Whether the last attempt has ended, well or not. */
    public bool $isOver = false;

    /** When Stripe tries again by itself after a failure, if time gets there. */
    public ?int $retryAt = null;

    /** Whether it goes out together with the one before it. */
    public bool $isTwin = false;

    /** At which point the application stops, for webhooks that arrive as interrupted. Null when it does not any more. */
    public ?int $stopsAt = null;

    /** What the application answered. */
    private ?int $status = null;

    private ?string $error = null;

    /** The whole response, for an event that Stripe reads the answer of. */
    private string $response = '';

    /** @param  string|null  $endpoint  The ID of the endpoint that asked for it, or null when the server was told to forward everything. */
    public function __construct(
        public readonly WebhookEvent $event,
        public readonly string $url,
        #[SensitiveParameter] public readonly string $secret,
        public readonly ?string $endpoint = null,
    ) {}

    public function start(): void
    {
        $this->isStarted = true;
        $this->attempts++;
    }

    public function end(?int $status, ?string $error = null, string $response = ''): void
    {
        [$this->isOver, $this->status, $this->error, $this->response] = [true, $status, $error, $response];
        $body = $this->body();
        $try = ['at' => microtime(true), 'why' => $this->why, 'status' => $status, 'error' => $error, 'body' => mb_strlen($body, 'UTF-8') > self::MOST_LETTERS ? mb_substr($body, 0, self::MOST_LETTERS, 'UTF-8')."\n…" : $body];
        $this->tries = [...array_slice($this->tries, 1 - self::MOST_TRIES), $try];
    }

    public function again(string $why = 'Tried again, as Stripe does'): void
    {
        $this->why = $why;
        $this->isStarted = $this->isOver = $this->isTwin = false;
        $this->retryAt = null;
    }

    /** Stripe takes a redirect for a failure too: https://docs.stripe.com/webhooks#fix-http-status-codes */
    public function isDelivered(): bool
    {
        return $this->status !== null && $this->status >= 200 && $this->status < 300;
    }

    /** Whether Stripe waits for the answer, for which an application has 2 seconds. @link https://docs.stripe.com/issuing/controls/real-time-authorizations */
    public function isQuestion(): bool
    {
        return $this->event->type === 'issuing_authorization.request';
    }

    /**
     * What the application said, or why Stripe cannot use it.
     *
     * @return array{array<array-key, mixed>|null, string}
     */
    public function said(): array
    {
        if ($this->status !== 200) {
            return [null, 'webhook_timeout'];
        }
        $head = explode("\r\n\r\n", $this->response, 2)[0];
        $said = json_decode($this->body(), true);

        // "Stripe-Version: required"
        return [is_array($said) && preg_match('/^stripe-version:\s*\d{4}-\d\d-\d\d(\.\w+)?\s*$/im', $head) === 1 ? $said : null, 'webhook_error'];
    }

    /** What the application wrote. */
    public function body(): string
    {
        [$head, $body] = explode("\r\n\r\n", $this->response, 2) + ['', ''];
        if (preg_match('/^transfer-encoding:.*chunked/im', $head) === 1) {
            [$rest, $body] = [$body, ''];
            while (preg_match('/^([0-9a-f]+)[^\r\n]*\r\n/i', $rest, $match) === 1 && ($size = (int) hexdec($match[1])) > 0) {
                $body .= substr($rest, strlen($match[0]), $size);
                $rest = substr($rest, strlen($match[0]) + $size + 2);
            }
        }

        return $body;
    }

    public function eventId(): string
    {
        $id = $this->id ?? $this->event->decoded()->id ?? null;

        return $this->id = is_string($id) ? $id : '';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'event' => $this->event->decoded()->id ?? null,
            'type' => $this->event->type,
            'endpoint' => $this->endpoint,
            'url' => $this->url,
            'delivered' => $this->isDelivered(),
            'status' => $this->status,
            'error' => $this->error,
            'attempts' => $this->attempts,
        ];
    }

    public function describe(): string
    {
        return "{$this->event->type} -> {$this->url} [".($this->error ?? $this->status ?? 'not sent').']';
    }
}
