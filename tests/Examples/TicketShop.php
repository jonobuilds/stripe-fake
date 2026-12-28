<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Examples;

// #region code
use Stripe\StripeClient;

final readonly class TicketShop
{
    public function __construct(private StripeClient $stripe) {}

    /** Returns the ID of the session. Send the customer to its url. */
    public function sell(Order $order, int $tickets): string
    {
        return $this->stripe->checkout->sessions->create([
            'mode' => 'payment',
            'client_reference_id' => $order->number,
            'line_items' => [[
                'price_data' => ['currency' => 'gbp', 'unit_amount' => $order->total, 'product_data' => ['name' => 'Ticket']],
                'quantity' => $tickets,
            ]],
            'success_url' => 'https://tickets.example/thanks?session={CHECKOUT_SESSION_ID}',
        ])->id;
    }

    /** Runs when the customer comes back, and again for the webhook. */
    public function fulfil(Order $order, string $sessionId): void
    {
        $session = $this->stripe->checkout->sessions->retrieve($sessionId);

        if ($session->client_reference_id === $order->number && $session->payment_status === 'paid' && $order->status !== 'paid') {
            $order->status = 'paid';
            $order->receiptsSent++;
        }
    }
}
// #endregion code
