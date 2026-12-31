<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** A field of your webhooks that says something else in another API version. */
final readonly class ChangedField
{
    /** @internal */
    public function __construct(
        /** Where it is in the event, such as 'data.object.billing_reason'. Every entry of a list is []. */
        public string $path,
        /** @var list<string> The types of the events in which it differs. */
        public array $events,
        /** What it is in one of these events now. */
        public mixed $before,
        /** What it is in the same event in the other version. */
        public mixed $after,
    ) {}
}
