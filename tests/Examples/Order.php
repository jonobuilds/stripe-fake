<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Examples;

// #region code
/** Stands in for the order in your own application, such as an Eloquent model. */
final class Order
{
    public string $status = 'new';

    public ?string $paymentId = null;

    public ?string $message = null;

    public int $receiptsSent = 0;

    public function __construct(public readonly string $number, public readonly int $total) {}
}
// #endregion code
