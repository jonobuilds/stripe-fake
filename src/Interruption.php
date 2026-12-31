<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\Interrupted;

/**
 * Stops an application at one of the points that it passes while it handles a webhook, such as a request to Stripe.
 *
 * @internal
 */
final class Interruption
{
    /** At which point the application stops, or null when it does not. */
    private ?int $at = null;

    private int $passed = 0;

    private bool $hasStopped = false;

    public function stopAt(int $point): void
    {
        [$this->at, $this->passed, $this->hasStopped] = [$point, 0, false];
    }

    /** @return bool Whether the application got as far as that point. */
    public function end(): bool
    {
        $hasStopped = $this->hasStopped;
        [$this->at, $this->passed, $this->hasStopped] = [null, 0, false];

        return $hasStopped;
    }

    /** An application that has stopped does nothing any more, even when it caught the error. */
    public function refuseIfStopped(): void
    {
        if ($this->hasStopped) {
            throw Interrupted::here();
        }
    }

    public function pass(): void
    {
        $this->refuseIfStopped();
        if ($this->at !== null && ++$this->passed === $this->at) {
            $this->hasStopped = true;
            throw Interrupted::here();
        }
    }
}
