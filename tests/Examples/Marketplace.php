<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Examples;

// #region code
use Stripe\StripeClient;

final readonly class Marketplace
{
    public function __construct(private StripeClient $stripe) {}

    /** Whether Stripe knows enough about the host to take payments for them. */
    public function canTakeBookings(string $hostAccount): bool
    {
        return $this->stripe->accounts->retrieve($hostAccount)->charges_enabled;
    }

    /** Takes a deposit straight into the host's own Stripe account, and keeps a tenth of it. */
    public function book(string $hostAccount, int $deposit, string $card): string
    {
        return $this->stripe->paymentIntents->create([
            'amount' => $deposit,
            'currency' => 'gbp',
            'payment_method' => $card,
            'confirm' => true,
            'return_url' => 'https://stays.example/booked',
            'application_fee_amount' => intdiv($deposit, 10),
        ], ['stripe_account' => $hostAccount])->id;
    }

    /** Gives the guest everything back, and the host our share. */
    public function cancel(string $hostAccount, string $paymentId): void
    {
        $this->stripe->refunds->create(['payment_intent' => $paymentId, 'refund_application_fee' => true], ['stripe_account' => $hostAccount]);
    }
}
// #endregion code
