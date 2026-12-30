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
    public int $attempts = 0;

    public bool $isStarted = false;

    /** Whether the last attempt has ended, well or not. */
    public bool $isOver = false;

    /** When Stripe tries again by itself after a failure, if time gets there. */
    public ?int $retryAt = null;

    /** What the application answered. */
    private ?int $status = null;

    private ?string $error = null;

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

    public function end(?int $status, ?string $error = null): void
    {
        [$this->isOver, $this->status, $this->error] = [true, $status, $error];
    }

    public function again(): void
    {
        $this->isStarted = $this->isOver = false;
        $this->retryAt = null;
    }

    /** Stripe takes a redirect for a failure too: https://docs.stripe.com/webhooks#fix-http-status-codes */
    public function isDelivered(): bool
    {
        return $this->status !== null && $this->status >= 200 && $this->status < 300;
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
