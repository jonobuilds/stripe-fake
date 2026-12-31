<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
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

    /** @var list<array{Deadlines, AccountSettings}> */
    private array $all = [];

    /** @var list<Closure(int, int): void> What has to look before the time goes on, from one moment to another. */
    private array $before = [];

    public function __construct(public readonly Clock $clock) {}

    /** @param  Closure(int, int): void  $look */
    public function beforeEachStep(Closure $look): void
    {
        $this->before[] = $look;
    }

    /**
     * @param  list<Deadlines>  $more  Several accounts share the time of a test.
     * @param  AccountSettings  $settings  Those of the account that it happens to.
     */
    public function watch(array $more, AccountSettings $settings): void
    {
        foreach ($more as $one) {
            $this->all[] = [$one, $settings];
        }
    }

    /** @param  string  $time  Such as '31 days'. */
    public function pass(string $time): void
    {
        self::after(0, $time);
        if ($this->clock->isFollowing()) {
            throw new StripeFakeException('The time follows the clock of your application. Move that one instead of calling timePasses().');
        }
        $this->catchUp();
        $this->clock->moveTo($this->clock->read()); // It stands still from here, so that a tick of the real clock takes nothing off the time that passes.
        $this->goTo(self::after($this->clock->read(), $time));
    }

    /** For a clock that nobody else moves. */
    public function goUntil(int $time): void
    {
        $this->catchUp();
        $this->goTo(max($time, $this->clock->read()));
    }

    /** The moment that is a length of time later. */
    public static function after(int $from, string $time): int
    {
        if (preg_match('/^[1-9]\d{0,5} (second|minute|hour|day|week|month|year)s?$/', $time) !== 1) {
            throw new StripeFakeException("'{$time}' is not a length of time. Write a number and a unit, such as '31 days', '2 hours' or '1 month'.");
        }

        return (new DateTimeImmutable("@{$from}"))->modify("+{$time}")->getTimestamp();
    }

    private function step(int $time): void
    {
        foreach ($this->before as $look) {
            $look($this->clock->read(), $time);
        }
        $this->clock->moveTo($time);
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
                $this->step($next[0]);
                $next[1]();
            }
            $this->step($until);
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
        foreach ($this->all as [$some, $settings]) {
            foreach ($some->deadlines() as $one) {
                $first = $first === null || $one[0] < $first[0] ? [...$one, $settings] : $first;
            }
        }
        if ($first === null) {
            return null;
        }
        [$time, $happens, $of] = $first;

        return [$time, fn (): mixed => $of->during($happens(...))];
    }
}
