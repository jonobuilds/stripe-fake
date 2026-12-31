<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** A field that your webhooks no longer have in another API version. */
final readonly class LostField
{
    /** @internal */
    public function __construct(
        /** Where it was in the event, such as 'data.object.current_period_end'. Every entry of a list is []. */
        public string $path,
        /** @var list<string> The types of the events that had it. */
        public array $events,
        /** What it was in one of these events. Null when it was empty in all of them. */
        public mixed $value,
        /** Where the other version has the same value, or null when it is nowhere else. */
        public ?string $nowIn,
        /** The API version that took it away, or null when Stripe's specification does not say. */
        public ?string $since,
    ) {}
}
