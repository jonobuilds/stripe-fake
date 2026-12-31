<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Outcomes that the test chose, used in order. Those for payments, captures, refunds and setups are used only by an
 * attempt that passes Stripe's checks.
 *
 * @internal
 */
final class OutcomeQueue
{
    /** @var list<PlannedOutcome> */
    private array $planned = [];

    public function add(PlannedOutcome $outcome): void
    {
        $this->planned[] = $outcome;
    }

    /** Stripe does the work, and the answer gets lost this many times. A repeated request with the same idempotency key counts too. */
    public function lose(int $times, string $plannedBy): void
    {
        if ($times < 1) {
            throw new StripeFakeException('At least one answer has to get lost.');
        }
        for ($lost = 0; $lost < $times; $lost++) {
            $this->add(new PlannedOutcome(Outcome::SucceedsButLosesResponse, plannedBy: $plannedBy, isAgain: $lost > 0));
        }
    }

    /** Whether the next attempt fails for the same reason as the last one. */
    public function goesOn(): bool
    {
        return ($this->planned[0] ?? null)?->isAgain === true;
    }

    public function take(): ?PlannedOutcome
    {
        return array_shift($this->planned);
    }

    /**
     * Something that the application did not ask for ends in one way, and leaves alone what the test planned.
     *
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    public function instead(PlannedOutcome $outcome, callable $do): mixed
    {
        $planned = $this->planned;
        $this->planned = [$outcome];
        try {
            return $do();
        } finally {
            $this->planned = $planned;
        }
    }

    /** @return list<PlannedOutcome> */
    public function planned(): array
    {
        return $this->planned;
    }

    public function forget(): void
    {
        $this->planned = [];
    }

    /** @return list<string> */
    public function unused(): array
    {
        return array_map(
            fn (PlannedOutcome $outcome): string => "\$stripe->{$outcome->plannedBy} was never used: the application made no such attempt, or made fewer than the test planned.",
            $this->planned,
        );
    }
}
