<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Examples;

// #region code
use Stripe\Exception\CardException;
use Stripe\PaymentIntent;
use Stripe\StripeClient;

final readonly class CardPayment
{
    public function __construct(private StripeClient $stripe) {}

    public function pay(Order $order, string $card): void
    {
        try {
            $payment = $this->stripe->paymentIntents->create([
                'amount' => $order->total,
                'currency' => 'gbp',
                'payment_method' => $card,
                'confirm' => true,
                'return_url' => 'https://shop.example/orders/'.$order->number,
            ]);
        } catch (CardException $e) {
            $order->status = 'not paid';
            $order->message = $this->explain($e->getDeclineCode());

            return;
        }

        $order->paymentId = $payment->id;
        $this->update($order, $payment);
    }

    /** The customer is back from their bank. What happened there is only known to Stripe. */
    public function customerReturned(Order $order): void
    {
        $this->update($order, $this->stripe->paymentIntents->retrieve((string) $order->paymentId));
    }

    private function update(Order $order, PaymentIntent $payment): void
    {
        $order->status = match ($payment->status) {
            'succeeded' => 'paid',
            'processing' => 'waiting for the bank',
            'requires_action' => 'needs authentication',
            default => 'not paid',
        };
    }

    private function explain(?string $declineCode): string
    {
        return match ($declineCode) {
            'insufficient_funds' => 'Your card has insufficient funds. Try another card.',
            'expired_card' => 'Your card has expired. Try another card.',
            default => 'Your bank declined the payment. Try another card.',
        };
    }
}
// #endregion code
