<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * A rule as a charge shows it when "outcome.rule" is expanded.
 *
 * @internal
 */
final readonly class MatchedRule
{
    public function __construct(public string $id, private string $action, private string $predicate) {}

    /** @return array<string, string> */
    public function toArray(): array
    {
        return ['id' => $this->id, 'action' => $this->action, 'predicate' => $this->predicate];
    }
}
