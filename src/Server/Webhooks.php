<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Server;

use JonoBuilds\StripeFake\Arrivals;
use JonoBuilds\StripeFake\Clock;
use JonoBuilds\StripeFake\Deadlines;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Outbox;
use SensitiveParameter;

/**
 * The webhooks of one key. Each address gets them one by one and in order, so that a test runs the same way every time, unless the test asks for something else.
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

    /** @var list<Delivery> Those that wait until the test asks. */
    private array $held = [];

    /** How many had failed when they were last sent again, or null when none were. */
    private ?int $stillFailing = null;

    /** The one that the application is interrupted in. */
    private ?Delivery $interrupted = null;

    /** @param  array<string, string>  $forwards  Addresses that get every event, with the secret to sign with. */
    public function __construct(private readonly Outbox $outbox, #[SensitiveParameter] private array $forwards, private readonly Arrivals $arrivals) {}

    public function forward(string $url, #[SensitiveParameter] string $secret): void
    {
        $this->forwards[$url] = $secret;
    }

    /** Takes over what has happened since the last time. */
    public function gather(): void
    {
        $new = array_map(fn (array $one): Delivery => new Delivery($one['event'], $one['url'], $one['secret'], $one['endpoint']), $this->outbox->take($this->forwards));
        $this->stillFailing = $new === [] ? $this->stillFailing : null;
        foreach ($new as $delivery) {
            if ($delivery->isQuestion()) {
                $this->queue($this->all[] = $delivery); // Stripe waits for the answer.
            } elseif ($this->arrivals->needAll()) {
                $this->held[] = $delivery;
            } else {
                $this->arrange([$delivery]);
            }
        }
    }

    /** @param  list<Delivery>  $deliveries */
    private function arrange(array $deliveries): void
    {
        $seen = [];
        foreach ($this->arrivals->arrange($deliveries) as $delivery) {
            $isRepeated = in_array($delivery, $seen, true);
            $seen[] = $delivery;
            $delivery = $isRepeated ? new Delivery($delivery->event, $delivery->url, $delivery->secret, $delivery->endpoint) : $delivery;
            $delivery->isTwin = $isRepeated && $this->arrivals->are(Arrivals::AT_ONCE);
            $delivery->stopsAt = $this->arrivals->are(Arrivals::INTERRUPTED) ? 1 : null;
            $this->queue($this->all[] = $delivery);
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
        $this->goOnAfterInterruption();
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
                if (($line[1] ?? null)?->isTwin === true) {
                    $due[] = $line[1];
                }
            }
        }

        return $this->oneInterruption($due);
    }

    /** Sends a webhook again that the application was interrupted in, so that it gets one step further. */
    private function goOnAfterInterruption(): void
    {
        $delivery = $this->interrupted;
        if ($delivery === null || ! $delivery->isOver) {
            return;
        }
        $hasStopped = $this->arrivals->interruption->end();
        if ($hasStopped && $delivery->stopsAt !== null && $delivery->stopsAt < Arrivals::MOST_POINTS) {
            $this->arrivals->interruption->stopAt(++$delivery->stopsAt);
            $delivery->again();
        } elseif ($delivery->stopsAt !== null && $delivery->isDelivered()) {
            $delivery->stopsAt = null; // Once more: the application was done, but Stripe did not hear it.
            $delivery->again();
        } else {
            $this->interrupted = null;
        }
    }

    /**
     * The server only knows which webhook a request belongs to while there is just one.
     *
     * @param  list<Delivery>  $due
     * @return list<Delivery>
     */
    private function oneInterruption(array $due): array
    {
        $isUnderWay = $this->interrupted !== null;
        foreach ($due as $at => $delivery) {
            if ($delivery->stopsAt === null) {
                continue;
            }
            if ($isUnderWay && $delivery !== $this->interrupted) {
                unset($due[$at]);

                continue;
            }
            if (! $isUnderWay) {
                $this->interrupted = $delivery;
                $this->arrivals->interruption->stopAt($delivery->stopsAt);
                $isUnderWay = true;
            }
        }

        return array_values($due);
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
        if ($this->lines === [] && $this->held !== []) {
            [$held, $this->held] = [$this->held, []];
            $this->arrange($held);
        } elseif ($this->lines === [] && ! $this->arrivals->are('in_order')) {
            $this->tryFailedAgain();
        }

        return $this->lines === [];
    }

    /** An application can refuse a webhook until it has got another. Goes on as long as that helps. */
    private function tryFailedAgain(): void
    {
        $failed = array_filter($this->all, fn (Delivery $delivery): bool => ! $delivery->isDelivered() && ! $delivery->isQuestion());
        if ($failed !== [] && ($this->stillFailing === null || count($failed) < $this->stillFailing)) {
            $this->stillFailing = count($failed);
            array_walk($failed, $this->tryAgain(...));
        }
    }

    /** Stops those on their way too. */
    public function forget(): void
    {
        foreach (array_merge(...array_values($this->lines)) as $delivery) {
            $delivery->end(null, 'the test is over');
        }
        $this->all = $this->lines = $this->failed = $this->held = [];
        $this->interrupted = null;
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
