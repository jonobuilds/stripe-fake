<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What one line of an invoice says about a quantity of a price. A tiered price has a part for the units of each tier, and
 * another one for what a tier costs once.
 *
 * @internal
 */
final readonly class PricePart
{
    /**
     * @param  string|null  $unit  What one unit costs. Null for what a tier costs once.
     * @param  string  $name  Which tier it is, or nothing.
     */
    public function __construct(public int $quantity, public ?string $unit, public int $amount, public string $name = '') {}
}
