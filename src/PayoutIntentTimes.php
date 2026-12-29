<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What Stripe does with a pending payout intent. Each step starts the payout first, if it has not started yet.
 *
 * @link https://docs.stripe.com/global-payouts/send-money#handle-payouts-that-require-action
 */
final readonly class PayoutIntentTimes
{
    /** @internal */
    public function __construct(private PayoutIntents $intents, private OutboundPayments $payments, public string $id) {}

    /** Stripe makes the payout. Without enough money, the payout intent requires action. */
    public function starts(): void
    {
        $this->intents->start($this->intents->named($this->id));
    }

    /** The money leaves the financial account. */
    public function posts(): void
    {
        $this->payments->post($this->intents->started($this->intents->named($this->id)));
    }

    /** The payout does not leave, and the payout intent requires action. */
    public function fails(string $reason = 'payout_method_declined'): void
    {
        $this->payments->fail($this->intents->started($this->intents->named($this->id)), $reason);
    }

    /** The bank sends the money of a posted payout back, and the payout intent requires action. */
    public function isReturned(string $reason = 'payout_method_does_not_exist'): void
    {
        $this->payments->return($this->intents->started($this->intents->named($this->id)), $reason);
    }
}
