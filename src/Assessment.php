<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What Radar said about one attempt to pay.
 *
 * @internal
 */
final readonly class Assessment
{
    /**
     * @param  string|null  $action  What the rule that matched does: allow, block or review.
     * @param  string|null  $rule  Its ID.
     * @param  int|null  $score  From 0 to 100, when the test gave one.
     * @param  bool  $isAfterBank  Whether the bank had agreed already.
     */
    public function __construct(
        public ?string $action = null,
        public ?string $rule = null,
        public ?int $score = null,
        public ?string $level = null,
        public bool $isAfterBank = false,
    ) {}

    public function isBlocked(): bool
    {
        return $this->action === 'block';
    }

    /** The same after a decline of the bank, which leaves nothing to do for a rule. */
    public function withoutRule(): self
    {
        return new self(null, null, $this->score, $this->level);
    }
}
