<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The trial offer that an item of a subscription is in: it has the price of the offer for some periods, and another one after them.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/product_catalog/trial_offers
 */
final readonly class OfferedTrial
{
    public int $end;

    /** @param  Price  $next  What the item costs once the trial is over. */
    public function __construct(public string $offer, private Price $price, public Price $next, public int $start, int $periods)
    {
        $this->end = $price->periodEnd($start, $periods);
    }

    /**
     * The period of the item at a time. They count from the start of the trial, whatever the subscription does.
     *
     * @return array{start: int, end: int, length: int}
     */
    public function periodAt(int $time): array
    {
        for ($number = 1; $this->price->periodEnd($this->start, $number) <= $time; $number++);
        $start = $number === 1 ? $this->start : $this->price->periodEnd($this->start, $number - 1);
        $end = $this->price->periodEnd($this->start, $number);

        return ['start' => $start, 'end' => $end, 'length' => $end - $start];
    }

    /** @return array{start_date: int, end_date: int, trial_offer: string} */
    public function toArray(): array
    {
        return ['start_date' => $this->start, 'end_date' => $this->end, 'trial_offer' => $this->offer];
    }
}
