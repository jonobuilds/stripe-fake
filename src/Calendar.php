<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use DateTimeImmutable;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Does everything that Stripe does by itself, one after the other, while the time of a fake passes.
 *
 * Customers with a test clock stay where their clock is.
 *
 * @internal
 */
final class Calendar
{
    /** More than this at one moment means that something happens again and again. */
    private const MOST_AT_ONCE = 100_000;

    private bool $isBusy = false;

    /** @var list<Deadlines> */
    private array $all = [];

    public function __construct(public readonly Clock $clock) {}

    /** @param  list<Deadlines>  $more  Several accounts share the time of a test. */
    public function watch(array $more): void
    {
        array_push($this->all, ...$more);
    }

    /** @param  string  $time  Such as '31 days'. */
    public function pass(string $time): void
    {
        if (preg_match('/^[1-9]\d{0,5} (second|minute|hour|day|week|month|year)s?$/', $time) !== 1) {
            throw new StripeFakeException("'{$time}' is not a length of time. Write a number and a unit, such as '31 days', '2 hours' or '1 month'.");
        }
        if ($this->clock->isFollowing()) {
            throw new StripeFakeException('The time follows the clock of your application. Move that one instead of calling timePasses().');
        }
        $this->catchUp();
        $this->goTo((new DateTimeImmutable('@'.$this->clock->read()))->modify("+{$time}")->getTimestamp());
    }

    /** A clock that runs is looked at only now and then. This does what should have happened since. */
    public function catchUp(): void
    {
        if ($this->clock->isRunning() && ! $this->isBusy) {
            $this->goTo($this->clock->target(), keepsPace: true);
        }
    }

    /** How many seconds until something happens by itself. Null when nothing will. */
    public function secondsUntilNext(): ?float
    {
        $next = $this->clock->isRunning() ? $this->next() : null;

        return $next === null ? null : $this->clock->secondsUntil($next[0]);
    }

    private function goTo(int $until, bool $keepsPace = false): void
    {
        $this->isBusy = true;
        $atOnce = 0;
        try {
            while (($next = $this->next()) !== null && $next[0] <= $until) {
                $atOnce = $next[0] > $this->clock->read() ? 0 : $atOnce + 1;
                if ($atOnce > self::MOST_AT_ONCE) {
                    throw new StripeFakeException('The time does not go on, because the same thing happens again and again. Please report this as a bug of stripe-fake.');
                }
                $this->clock->moveTo($next[0]);
                $next[1]();
            }
            $this->clock->moveTo($until);
        } finally {
            $this->isBusy = false;
            if (! $keepsPace) {
                $this->clock->goOn();
            }
        }
    }

    /** @return array{int, callable(): mixed}|null */
    private function next(): ?array
    {
        $first = null;
        foreach ($this->all as $some) {
            foreach ($some->deadlines() as $one) {
                $first = $first === null || $one[0] < $first[0] ? $one : $first;
            }
        }

        return $first;
    }
}
