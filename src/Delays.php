<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * How long Stripe takes to finish what it does in the background. A test decides whether it notices that.
 *
 * @internal
 *
 * @link https://docs.stripe.com/search#data-freshness
 * @link https://docs.stripe.com/payments/payment-intents/asynchronous-capture
 */
final class Delays
{
    /** "Under normal operating conditions, data is searchable in under 1 minute." */
    private int $seconds = 60;

    private bool $isOn = false;

    private bool $isLookingAhead = false;

    public function set(string $time): void
    {
        $this->seconds = Calendar::after(0, $time);
        $this->isOn = true;
    }

    public function isOn(): bool
    {
        return $this->isOn;
    }

    public function seconds(): int
    {
        return $this->seconds;
    }

    /**
     * What a preview shows does not have the newest usage.
     *
     * @template T
     *
     * @param  Closure(): T  $look
     * @return T
     */
    public function lookingAhead(Closure $look): mixed
    {
        $this->isLookingAhead = true;
        try {
            return $look();
        } finally {
            $this->isLookingAhead = false;
        }
    }

    public function isLookingAhead(): bool
    {
        return $this->isLookingAhead;
    }

    /** The latest moment that Stripe has caught up with. */
    public function until(): int
    {
        return Clock::now() - ($this->isOn ? $this->seconds : 0);
    }
}
