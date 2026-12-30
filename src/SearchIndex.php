<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a search looks through when Stripe is behind: the objects as they were some time ago.
 *
 * Nothing changes while the clock stands still. So every time that it moves, this keeps what there was until then.
 *
 * @internal
 *
 * @link https://docs.stripe.com/search#data-freshness
 */
final class SearchIndex
{
    /** @var list<array{since: int, objects: array<string, array<string, array<string, mixed>>>}> The oldest first, by kind and then by ID. */
    private array $states = [];

    /** @param  list<string>  $kinds */
    public function __construct(private readonly Library $library, private readonly Events $events, private readonly Delays $delays, private readonly array $kinds) {}

    /** What is there already can be found at once. */
    public function begin(): void
    {
        $this->states = [['since' => 0, 'objects' => $this->look()]];
    }

    /** The time is about to go on. */
    public function keep(int $now, int $next): void
    {
        if (! $this->delays->isOn() || $next <= $now) {
            return;
        }
        $this->states[] = ['since' => $now, 'objects' => $this->look()];
        while (isset($this->states[1]) && $this->states[1]['since'] <= $next - $this->delays->seconds()) {
            array_shift($this->states);
        }
    }

    /** @return array<string, array<string, array<string, mixed>>> */
    private function look(): array
    {
        $version = $this->events->latestVersion() ?? ApiVersion::newest();
        $accounts = [null, ...array_keys($this->library->everywhere('account'))];
        $all = [];
        foreach ($this->kinds as $kind) {
            foreach ($accounts as $account) {
                foreach ($this->library->all($kind, $account) as $id => $object) {
                    $all[$kind][$id] = Search::read($object, $version);
                }
            }
        }

        return $all;
    }

    /**
     * What a search finds of an object, or null when it does not know it yet.
     *
     * @param  array<string, mixed>  $shown  What the object is now.
     * @return array<string, mixed>|null
     */
    public function find(string $kind, array $shown): ?array
    {
        if (! $this->delays->isOn()) {
            return $shown;
        }
        $found = null;
        foreach ($this->states as $state) {
            if ($state['since'] <= $this->delays->until()) {
                $found = $state['objects'][$kind][is_string($shown['id'] ?? null) ? $shown['id'] : ''] ?? null;
            }
        }

        return $found;
    }
}
