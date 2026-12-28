<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a customer does on the page of a Checkout Session, where a test has no browser.
 *
 * @link https://docs.stripe.com/payments/checkout/how-checkout-works
 */
final readonly class CheckoutPage
{
    /** @internal Use StripeFake::checkout(). */
    public function __construct(private Checkout $checkout, public string $id) {}

    /**
     * The customer fills in the page and pays, starts the subscription or saves the card. Authentication succeeds.
     *
     * @param  string|null  $card  The name of a test card, or null when the page asks for none, such as for a free trial with
     *                             payment_method_collection=if_required.
     * @param  array{email?: string, name?: string, phone?: string, address?: array<string, string>, custom_fields?: array<string, string>}  $details  What they fill in.
     *
     * @link https://docs.stripe.com/testing#cards
     */
    public function completes(?string $card = 'pm_card_visa', array $details = []): void
    {
        $this->checkout->complete($this->id, $card, $details);
    }

    /**
     * The bank turns the card down. The page stays open, so the customer can try again with completes().
     *
     * @link https://docs.stripe.com/declines/codes
     */
    public function declines(string $declineCode = 'generic_decline'): void
    {
        CardDecline::ensureSupported($declineCode);

        $this->checkout->decline($this->id, $declineCode);
    }

    /** Nobody paid in time. */
    public function expires(): void
    {
        $this->checkout->runOut($this->id);
    }
}
