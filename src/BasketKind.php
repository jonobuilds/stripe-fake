<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What line_items are sent for. Each has rules of its own for the quantity.
 *
 * @internal
 */
enum BasketKind
{
    case Checkout;
    case PaymentLink;
    case Quote;
}
