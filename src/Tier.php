<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * One tier of a price whose cost changes with the quantity.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/prices/object#price_object-tiers
 */
final readonly class Tier
{
    /**
     * @param  int|null  $upTo  The last unit in it. Null for the last tier, which has no end.
     * @param  string|null  $unit  What each unit costs, with decimals when it has a fraction of the smallest unit of the currency.
     * @param  int|null  $flat  What the tier costs once.
     */
    public function __construct(public ?int $upTo, public ?string $unit, public ?int $flat) {}

    /** @return array<string, int|string|null> */
    public function toArray(): array
    {
        return [
            'flat_amount' => $this->flat,
            'flat_amount_decimal' => $this->flat === null ? null : (string) $this->flat,
            'unit_amount' => Price::whole($this->unit),
            'unit_amount_decimal' => $this->unit,
            'up_to' => $this->upTo,
        ];
    }
}
