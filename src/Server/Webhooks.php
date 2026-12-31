<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Server;

use JonoBuilds\StripeFake\Clock;
use JonoBuilds\StripeFake\Deadlines;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Outbox;
use SensitiveParameter;

/**
 * The webhooks of one key. Each address gets them one by one and in order, so that a test runs the same way every time.
 *
 * @internal
 */
final class Webhooks implements Deadlines
{
    /** "Stripe retries event deliveries created in a sandbox three times over the course of a few hours." When exactly is not documented. */
    private const RETRIES_AFTER = [1 => 30 * 60, 60 * 60, 2 * 60 * 60];

    /** @var list<Delivery> Those that failed since noteFailures(). */
    private array $failed = [];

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
            $this->tryAgain($delivery);
        }
    }

    /** Sends one again, also when it arrived, as Stripe may do too. */
    public function sendAgain(int $number): void
    {
        $delivery = $this->all[$number] ?? null;
        if ($delivery === null || ! $delivery->isOver || $delivery->isQuestion()) {
            throw new StripeFakeException('This webhook cannot be sent again now.');
        }
        if ($delivery->endpoint !== null && ! $this->outbox->stillTakes($delivery->endpoint)) {
            throw new StripeFakeException('The endpoint of this webhook is disabled or deleted.');
        }
        $delivery->again();
        $this->queue($delivery);
    }

    /** @return list<Delivery> */
    public function deliveries(): array
    {
        return $this->all;
    }

    /** @return list<string> The addresses that get every event. */
    public function addresses(): array
    {
        return array_map(strval(...), array_keys($this->forwards));
    }

    private function tryAgain(Delivery $delivery): void
    {
        $delivery->retryAt = null;
        if ($delivery->isOver && ! $delivery->isDelivered() && ! $delivery->isQuestion() && ($delivery->endpoint === null || $this->outbox->stillTakes($delivery->endpoint))) {
            $delivery->again();
            $this->queue($delivery);
        }
    }

    /** Whether noteFailures() has something to do. */
    public function haveFailed(): bool
    {
        return $this->failed !== [];
    }

    /** From now on Stripe waits before it tries those again. */
    public function noteFailures(): void
    {
        foreach ($this->failed as $delivery) {
            $wait = self::RETRIES_AFTER[$delivery->attempts] ?? null;
            $delivery->retryAt = $wait === null || ! $delivery->isOver ? null : Clock::now() + $wait;
        }
        $this->failed = [];
    }

    /** @link https://docs.stripe.com/webhooks#automatic-retries */
    public function deadlines(): array
    {
        $all = [];
        foreach ($this->all as $delivery) {
            if ($delivery->retryAt !== null) {
                $all[] = [$delivery->retryAt, fn () => $this->tryAgain($delivery)];
            }
        }

        return $all;
    }

    /** @return list<Delivery> The ones to send now. */
    public function due(): array
    {
        $due = [];
        foreach ($this->lines as $name => $line) {
            while ($line !== [] && $line[0]->isOver) {
                $over = array_shift($line);
                if (! $over->isDelivered() && ! $over->isQuestion()) {
                    $this->failed[] = $over;
                }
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

    /**
     * What the application said about a purchase, or null while it may still say something.
     *
     * @return array{array<array-key, mixed>|null, string}|null
     */
    public function answerAbout(string $authorization): ?array
    {
        $answer = [null, 'webhook_timeout']; // Also when no endpoint takes the event.
        $event = null;
        foreach (array_reverse($this->all) as $delivery) {
            $about = $delivery->isQuestion() ? $delivery->event->decoded() : null;
            $object = is_object($about->data ?? null) ? $about->data->object ?? null : null;
            if ($about === null || ! is_object($object) || ($object->id ?? null) !== $authorization || ($event !== null && $about->id !== $event)) {
                continue;
            }
            $event = $about->id;
            if (! $delivery->isOver) {
                return null;
            }
            $said = $delivery->said();
            $answer = $said[0] !== null || $answer[0] === null && $said[1] === 'webhook_error' ? $said : $answer;
        }

        return $answer;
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
        $this->all = $this->lines = $this->failed = [];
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
