<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** @internal */
final readonly class PlannedOutcome
{
    /**
     * @param  string|null  $code  The decline code of a card, or the error code of a refused refund.
     * @param  string  $plannedBy  The call in the test, so that an unused outcome can be named.
     * @param  bool  $isAgain  Whether it goes on with the one before it, so that the saved answer to the same request gets lost too.
     */
    public function __construct(
        public Outcome $outcome,
        public ?string $code = null,
        public string $plannedBy = '',
        public bool $isAgain = false,
    ) {}
}
