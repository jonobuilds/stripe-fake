<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Examples;

// #region code
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

final readonly class WarehouseCheckout
{
    public function __construct(private StripeClient $stripe) {}

    /** Holds the money on the customer's card. Nothing is taken yet. */
    public function place(Order $order, string $card): void
    {
        $payment = $this->stripe->paymentIntents->create([
            'amount' => $order->total,
            'currency' => 'gbp',
            'payment_method' => $card,
            'capture_method' => 'manual',
            'confirm' => true,
            'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'],
        ]);

        $order->paymentId = $payment->id;
        $order->status = $payment->status === 'requires_capture' ? 'placed' : 'not paid';
    }

    /** Takes the money for what was sent. Stripe releases the rest. */
    public function ship(Order $order, int $amount): void
    {
        try {
            $this->stripe->paymentIntents->capture((string) $order->paymentId, ['amount_to_capture' => $amount]);
            $order->status = 'shipped';
        } catch (InvalidRequestException) {
            $order->status = 'payment failed';
        }
    }

    public function cancel(Order $order): void
    {
        $this->stripe->paymentIntents->cancel((string) $order->paymentId);
        $order->status = 'canceled';
    }
}
// #endregion code
