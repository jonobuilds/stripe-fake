<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** Who should have access at one moment in the life of a customer. */
final readonly class AccessStep
{
    /** @internal */
    public function __construct(
        /** The story that it belongs to, such as 'failed_renewal'. */
        public string $story,
        /** What has just happened, such as 'the last retry fails'. */
        public string $happened,
        /** The status of the subscription. */
        public string $status,
        /** Whether the customer should have access. Null when Stripe leaves that to you. */
        public ?bool $access,
        /** What you decide then: 'pastDue', 'refunded' or 'disputed'. Null when Stripe says it. */
        public ?string $choice,
        /** What your application said. Null when nobody has asked it, as with accessStory(). */
        public ?bool $hasAccess = null,
    ) {}

    /** @internal */
    public function isWrong(): bool
    {
        return $this->access !== null && $this->hasAccess !== null && $this->access !== $this->hasAccess;
    }
}
