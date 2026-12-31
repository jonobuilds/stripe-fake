<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * In which order and how often webhooks arrive. Stripe promises neither that they come in order nor that each comes once.
 *
 * @internal
 *
 * @link https://docs.stripe.com/webhooks#event-ordering
 * @link https://docs.stripe.com/webhooks#handle-duplicate-events
 */
final class Arrivals
{
    /** Two webhooks at the same moment need an application that runs on its own, so only the server can send them. */
    public const AT_ONCE = 'at_once';

    public const INTERRUPTED = 'interrupted';

    /** An application that stops at more points than this in one webhook never gets to the end of it. */
    public const MOST_POINTS = 1000;

    private string $how = 'in_order';

    private int $seed = 1;

    private Randomizer $dice;

    public function __construct(public readonly Interruption $interruption)
    {
        $this->dice = new Randomizer(new Mt19937(1));
    }

    public function change(string $how, int $seed): void
    {
        $all = [...StripeFake::WEBHOOK_ARRIVALS, self::AT_ONCE];
        if (! in_array($how, $all, true)) {
            throw new StripeFakeException("Webhooks cannot arrive as '{$how}'. Choose one of these: ".implode(', ', $all).'.');
        }
        $this->how = $how;
        $this->seed = $seed;
        $this->dice = new Randomizer(new Mt19937($seed));
    }

    /** For another account of the same application. */
    public function follow(self $first): void
    {
        $this->change($first->how, $first->seed);
    }

    public function are(string $how): bool
    {
        return $this->how === $how;
    }

    /**
     * Whether the server keeps events until the test asks for them: the order depends on what else happens, and an interruption must not
     * break a request that the test itself makes.
     */
    public function needAll(): bool
    {
        return in_array($this->how, ['repeated_later', 'reversed', 'shuffled', self::INTERRUPTED], true);
    }

    /**
     * @template T
     *
     * @param  list<T>  $all  What happened, in order.
     * @return list<T> What to deliver, in order.
     */
    public function arrange(array $all): array
    {
        return match ($this->how) {
            'repeated', self::AT_ONCE => array_merge(...array_map(fn (mixed $one): array => [$one, $one], $all)),
            'repeated_later' => [...$all, ...$all],
            'reversed' => array_reverse($all),
            'shuffled' => $this->dice->shuffleArray($all),
            default => $all,
        };
    }
}
