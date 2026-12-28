<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Examples;

// #region code
use Stripe\Exception\CardException;
use Stripe\StripeClient;

final class Membership
{
    /** @var list<string> */
    public array $emails = [];

    public string $customerId = '';

    public string $cardId = '';

    public function __construct(private readonly StripeClient $stripe) {}

    /** Saves the card and takes no money. */
    public function join(string $email, string $card): void
    {
        $this->customerId = $this->stripe->customers->create(['email' => $email])->id;

        $setup = $this->stripe->setupIntents->create([
            'customer' => $this->customerId,
            'payment_method' => $card,
            'confirm' => true,
            'return_url' => 'https://gym.example/welcome',
        ]);
        $this->cardId = (string) $setup->payment_method;
    }

    /** Runs every month. The member is not there to answer their bank. */
    public function charge(string $month): void
    {
        try {
            $this->stripe->paymentIntents->create([
                'amount' => 2900,
                'currency' => 'gbp',
                'customer' => $this->customerId,
                'payment_method' => $this->cardId,
                'off_session' => true,
                'confirm' => true,
            ], ['idempotency_key' => "membership-{$this->customerId}-{$month}"]);
        } catch (CardException $e) {
            $this->emails[] = $e->getDeclineCode() === 'authentication_required'
                ? 'Your bank wants you to confirm this payment.'
                : 'Your payment failed. Please update your card.';
        }
    }
}
// #endregion code
