<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Examples;

// #region code
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\RateLimitException;
use Stripe\StripeClient;

final readonly class PayOrderJob
{
    public function __construct(private StripeClient $stripe) {}

    /** Returns false when the queue should run the job again. */
    public function handle(Order $order, string $card): bool
    {
        try {
            $this->stripe->paymentIntents->create([
                'amount' => $order->total,
                'currency' => 'gbp',
                'payment_method' => $card,
                'confirm' => true,
                'return_url' => 'https://shop.example/orders/'.$order->number,
            ], ['idempotency_key' => "order-{$order->number}"]);
        } catch (ApiConnectionException|RateLimitException) {
            return false; // The money may or may not have moved. The key makes it safe to ask again.
        }
        $order->status = 'paid';

        return true;
    }
}
// #endregion code
