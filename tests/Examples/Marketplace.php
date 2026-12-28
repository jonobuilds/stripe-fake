<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Examples;

// #region code
use Stripe\StripeClient;

final readonly class Marketplace
{
    public function __construct(private StripeClient $stripe) {}

    /** Takes a deposit straight into the host's own Stripe account. */
    public function book(string $hostAccount, int $deposit, string $card): string
    {
        return $this->stripe->paymentIntents->create([
            'amount' => $deposit,
            'currency' => 'gbp',
            'payment_method' => $card,
            'confirm' => true,
            'return_url' => 'https://stays.example/booked',
        ], ['stripe_account' => $hostAccount])->id;
    }

    public function cancel(string $hostAccount, string $paymentId): void
    {
        $this->stripe->refunds->create(['payment_intent' => $paymentId], ['stripe_account' => $hostAccount]);
    }
}
// #endregion code
