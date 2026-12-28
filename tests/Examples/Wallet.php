<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Examples;

// #region code
use DomainException;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

final class Wallet
{
    public function __construct(private readonly StripeClient $stripe, private readonly string $customerId) {}

    /** @return array<string, string> What the account page shows, by card ID, newest first. */
    public function cards(): array
    {
        $cards = [];
        foreach ($this->stripe->customers->allPaymentMethods($this->customerId, ['type' => 'card'])->autoPagingIterator() as $card) {
            $cards[$card->id] = "{$card->card->brand} ending {$card->card->last4}";
        }

        return $cards;
    }

    /** The bank sent the same card with a new date. */
    public function renew(string $cardId, int $month, int $year): ?string
    {
        $this->ensureOwn($cardId);
        try {
            $this->stripe->paymentMethods->update($cardId, ['card' => ['exp_month' => $month, 'exp_year' => $year]]);
        } catch (CardException) {
            return 'Please check the expiry date.';
        }

        return null;
    }

    public function remove(string $cardId): void
    {
        $this->ensureOwn($cardId);
        $this->stripe->paymentMethods->detach($cardId);
    }

    /** The card ID comes from the browser, so it could be anyone's. */
    private function ensureOwn(string $cardId): void
    {
        try {
            $this->stripe->customers->retrievePaymentMethod($this->customerId, $cardId);
        } catch (InvalidRequestException) {
            throw new DomainException('This is not your card.');
        }
    }
}
// #endregion code
