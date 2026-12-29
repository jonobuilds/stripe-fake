<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * Something that Stripe does by itself when its time has come.
 *
 * @internal
 */
interface Deadlines
{
    /**
     * What is going to happen if nobody does anything, and when. Doing it has to take it off the list.
     *
     * @return list<array{int, Closure(): mixed}>
     */
    public function deadlines(): array;
}
