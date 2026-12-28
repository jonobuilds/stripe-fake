<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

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

    public function take(): ?PlannedOutcome
    {
        return array_shift($this->planned);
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
