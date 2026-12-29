<?php

declare(strict_types=1);

// PHP calls these in place of its own functions inside the namespaces of the fake and of the stories.

namespace JonoBuilds\StripeFake\Tests {
    final class Time
    {
        /** The time of every test that needs the same answers on every day. Null is the real time. */
        public static ?int $frozenAt = null;

        /** Whether a second passes each time that the fake looks at the clock, as it can on a slow computer. */
        public static bool $isTicking = false;

        /** Seconds that a test adds to the real time, for a clock that runs. */
        public static float $skipped = 0.0;
    }
}

namespace JonoBuilds\StripeFake {
    use JonoBuilds\StripeFake\Tests\Time;

    function time(): int
    {
        return Time::$isTicking && Time::$frozenAt !== null ? Time::$frozenAt++ : Time::$frozenAt ?? \time();
    }

    function microtime(bool $asFloat): float
    {
        return \microtime(true) + Time::$skipped;
    }

    function date(string $format, ?int $timestamp = null): string
    {
        return \date($format, $timestamp ?? time());
    }
}

namespace JonoBuilds\StripeFake\Tests\Contract {
    use JonoBuilds\StripeFake\Tests\Time;

    function time(): int
    {
        return Time::$frozenAt ?? \time();
    }
}
