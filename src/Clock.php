<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Which time it is in a fake. That is the real time, until a test lets time pass or run.
 *
 * Every object of the fake asks for it, so the one in use is kept for the whole process. The server changes it with each key.
 *
 * @internal
 */
final class Clock
{
    private static ?self $current = null;

    /** How many seconds this clock is ahead of the real time while it does not run. */
    private int $ahead = 0;

    /** Where it stands while time passes, and between two looks at a clock that runs. */
    private ?int $standsAt = null;

    /** How many seconds pass in a real one. Null when it does not run. */
    private ?float $speed = null;

    /** When it began to run at this speed, in its own time. */
    private int $from = 0;

    /** The same in real time. */
    private float $since = 0.0;

    /** Makes a clock the one in use, and gives back the one that was. */
    public static function use(?self $clock): ?self
    {
        [$before, self::$current] = [self::$current, $clock];

        return $before;
    }

    public static function now(): int
    {
        return self::$current?->read() ?? time();
    }

    public function read(): int
    {
        return $this->standsAt ?? time() + $this->ahead;
    }

    /** Time never goes back. */
    public function moveTo(int $time): void
    {
        $this->standsAt = max($this->read(), $time);
    }

    /** Time has passed, and goes on from here. */
    public function goOn(): void
    {
        if ($this->speed !== null) {
            $this->run($this->speed);
        } else {
            $this->ahead = $this->read() - time();
            $this->standsAt = null;
        }
    }

    public function run(float $speed): void
    {
        [$this->standsAt, $this->speed, $this->since] = [$this->read(), $speed, microtime(true)];
        $this->from = $this->standsAt;
    }

    public function stop(): void
    {
        $this->speed = null;
        $this->goOn();
    }

    public function isRunning(): bool
    {
        return $this->speed !== null;
    }

    /** How far a clock that runs should be by now. */
    public function target(): int
    {
        return $this->from + (int) ((microtime(true) - $this->since) * (float) $this->speed);
    }

    /** How many real seconds a clock that runs needs to get to a time. */
    public function secondsUntil(int $time): float
    {
        return $this->speed === null ? INF : max(0.0, $this->since + ($time - $this->from) / $this->speed - microtime(true));
    }
}
