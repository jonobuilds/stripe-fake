<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * When Stripe tries a failed invoice again, which is a setting of the account.
 *
 * Eight times within two weeks is what Stripe recommends. In Stripe test mode on 2026-12-30 the attempts of one invoice came 41 to 45 hours
 * after each other. The fake spreads them evenly, so they are 42 hours apart.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/revenue-recovery/smart-retries
 */
final class Retries
{
    private const DAY = 24 * 60 * 60;

    private const MOST = 8;

    private const MOST_CUSTOM = 3;

    /**
     * What the settings of the account do after the last retry. Null when the test has not said so.
     *
     * @var 'canceled'|'past_due'|'unpaid'|null
     */
    public ?string $afterLast = null;

    /** @var non-empty-list<int> The seconds before each of them. */
    private array $gaps;

    public function __construct()
    {
        $this->spread(self::MOST, 14);
    }

    public function spread(int $times, int $days): void
    {
        if ($times < 1 || $times > self::MOST || $days < 1) {
            throw new StripeFakeException('Stripe retries a payment 1 to '.self::MOST." times, within at least a day, not {$times} times within {$days} days.");
        }
        $this->gaps = array_fill(0, $times, intdiv($days * self::DAY, $times));
    }

    /** @param  array<array-key, int>  $days  After the attempt before it. */
    public function follow(array $days): void
    {
        if ($days === [] || count($days) > self::MOST_CUSTOM || min($days) < 1) {
            throw new StripeFakeException('A retry schedule of your own has 1 to '.self::MOST_CUSTOM.' retries, each at least a day after the attempt before it.');
        }
        $this->gaps = array_map(fn (int $after): int => $after * self::DAY, array_values($days));
    }

    /** The first attempt does not count. */
    public function count(): int
    {
        return count($this->gaps);
    }

    /** @param  int  $attempts  How often it was tried already. */
    public function gapAfter(int $attempts): int
    {
        return $this->gaps[max(0, min($attempts, count($this->gaps)) - 1)] ?? $this->gaps[0];
    }
}
