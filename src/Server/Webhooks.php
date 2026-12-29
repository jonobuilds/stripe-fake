<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Server;

use JonoBuilds\StripeFake\Outbox;
use SensitiveParameter;

/**
 * The webhooks of one key. Each address gets them one by one and in order, so that a test runs the same way every time.
 *
 * @internal
 */
final class Webhooks
{
    /** @var list<Delivery> */
    private array $all = [];

    /** @var array<string, list<Delivery>> Those that have not ended, by where they go. */
    private array $lines = [];

    /** @param  array<string, string>  $forwards  Addresses that get every event, with the secret to sign with. */
    public function __construct(private readonly Outbox $outbox, #[SensitiveParameter] private array $forwards) {}

    public function forward(string $url, #[SensitiveParameter] string $secret): void
    {
        $this->forwards[$url] = $secret;
    }

    /** Takes over what has happened since the last time. */
    public function gather(): void
    {
        foreach ($this->outbox->take($this->forwards) as ['event' => $event, 'url' => $url, 'secret' => $secret, 'endpoint' => $endpoint]) {
            $this->queue($this->all[] = new Delivery($event, $url, $secret, $endpoint));
        }
    }

    /** Sends those that failed once more, as Stripe does by itself some hours later. */
    public function retry(): void
    {
        foreach ($this->all as $delivery) {
            if ($delivery->isOver && ! $delivery->isDelivered() && ($delivery->endpoint === null || $this->outbox->stillTakes($delivery->endpoint))) {
                $delivery->again();
                $this->queue($delivery);
            }
        }
    }

    /** @return list<Delivery> The ones to send now. */
    public function due(): array
    {
        $due = [];
        foreach ($this->lines as $name => $line) {
            while ($line !== [] && $line[0]->isOver) {
                array_shift($line);
            }
            $this->lines[$name] = $line;
            if ($line === []) {
                unset($this->lines[$name]);
            } elseif (! $line[0]->isStarted) {
                $due[] = $line[0];
            }
        }

        return $due;
    }

    public function areOver(): bool
    {
        $this->due();

        return $this->lines === [];
    }

    /** Stops those on their way too. */
    public function forget(): void
    {
        foreach (array_merge(...array_values($this->lines)) as $delivery) {
            $delivery->end(null, 'the test is over');
        }
        $this->all = $this->lines = [];
    }

    /** @return list<array<string, mixed>> */
    public function toArray(): array
    {
        return array_map(fn (Delivery $delivery): array => $delivery->toArray(), $this->all);
    }

    private function queue(Delivery $delivery): void
    {
        $this->lines["{$delivery->endpoint} {$delivery->url}"][] = $delivery;
    }
}
