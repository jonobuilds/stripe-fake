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
    /** The rule of the block lists that every account has. */
    public const BLOCKLIST = 'block_if_in_blocklist';

    /**
     * @param  string|null  $action  What the rule that matched does: allow, block or review.
     * @param  string|null  $rule  Its ID.
     * @param  int|null  $score  From 0 to 100, when the test gave one.
     * @param  bool  $isAfterBank  Whether the bank had agreed already.
     * @param  bool  $isOverriding  Whether the payment was allowed although something else would have blocked it.
     * @param  bool  $isByScore  Whether Stripe's own rules about scores blocked it.
     */
    public function __construct(
        public ?string $action = null,
        public ?string $rule = null,
        public ?int $score = null,
        public ?string $level = null,
        public bool $isAfterBank = false,
        public bool $isOverriding = false,
        public bool $isByScore = false,
    ) {}

    public function isBlocked(): bool
    {
        return $this->action === 'block';
    }

    /** What the answer to the payment says. Checked in Stripe test mode on 2026-12-30. */
    public function declineCode(): string
    {
        return $this->rule === self::BLOCKLIST ? 'generic_decline' : 'fraudulent';
    }

    /** The same after a decline of the bank, which leaves nothing to do for a rule. */
    public function withoutRule(): self
    {
        return new self(null, null, $this->score, $this->level);
    }
}
