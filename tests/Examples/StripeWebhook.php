<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Examples;

// #region code
use Stripe\Exception\SignatureVerificationException;
use Stripe\PaymentIntent;
use Stripe\Webhook;

final class StripeWebhook
{
    /** @param  array<string, Order>  $orders  By payment ID. In your application, a database query. */
    public function __construct(private readonly string $secret, private array $orders) {}

    /** Returns the HTTP status to answer with. */
    public function handle(string $payload, string $signature): int
    {
        try {
            $event = Webhook::constructEvent($payload, $signature, $this->secret);
        } catch (SignatureVerificationException) {
            return 400;
        }

        $payment = $event->data->object;
        $order = $payment instanceof PaymentIntent ? $this->orders[$payment->id] ?? null : null;

        // Stripe can send an event twice, and in any order. Once paid, an order stays paid.
        if ($order === null || $order->status === 'paid') {
            return 200;
        }

        if ($event->type === 'payment_intent.succeeded') {
            $order->status = 'paid';
            $order->receiptsSent++;
        }
        if ($event->type === 'payment_intent.payment_failed') {
            $order->status = 'not paid';
        }

        return 200;
    }
}
// #endregion code
