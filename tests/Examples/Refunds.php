<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Examples;

// #region code
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

final readonly class Refunds
{
    public function __construct(private StripeClient $stripe) {}

    /** Returns the refund's ID, or null when Stripe refuses. */
    public function refund(Order $order, int $amount): ?string
    {
        try {
            $refund = $this->stripe->refunds->create(['payment_intent' => $order->paymentId, 'amount' => $amount]);
        } catch (InvalidRequestException) {
            $order->message = 'This refund is not possible. Check the payment in Stripe.';

            return null;
        }

        $order->status = $refund->status === 'succeeded' ? 'refunded' : 'refund on its way';

        return $refund->id;
    }

    /** Run this every day for recent refunds, or call it from a webhook. */
    public function check(Order $order, string $refundId): void
    {
        $refund = $this->stripe->refunds->retrieve($refundId);

        if ($refund->status === 'failed') {
            $order->status = 'refund failed';
            $order->message = 'The money came back. Pay the customer in another way.';
        }
    }
}
// #endregion code
