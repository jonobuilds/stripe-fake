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
     * The customer enters a promotion code, before completes() or declines(). It takes the place of an earlier one.
     *
     * The page tells the customer when a code cannot be used, and your application never hears of it. Here the test stops and says why.
     *
     * @link https://docs.stripe.com/payments/checkout/discounts#customer-facing-codes
     *
     * @param  string  $code  What the customer types, such as SPRING25, and not the ID of the promotion code.
     */
    public function entersPromotionCode(string $code): void
    {
        $this->checkout->enterPromotionCode($this->id, $code);
    }

    /**
     * The customer chooses one of the shipping_options. Without this it is the first one.
     *
     * @link https://docs.stripe.com/payments/during-payment/charge-shipping
     *
     * @param  string  $rate  The ID of its shipping rate, or its display name.
     */
    public function choosesShipping(string $rate): void
    {
        $this->checkout->chooseShipping($this->id, $rate);
    }

    /**
     * The customer chooses what to pay for a price with custom_unit_amount. Without this it is the preset amount of the price.
     *
     * @link https://docs.stripe.com/payments/checkout/pay-what-you-want
     *
     * @param  int  $amount  In the smallest unit of the currency, such as 2500 for £25.
     */
    public function choosesAmount(int $amount): void
    {
        $this->checkout->chooseAmount($this->id, $amount);
    }

    /**
     * The customer fills in the page and pays, starts the subscription or saves the card. Authentication succeeds.
     *
     * @param  string|null  $card  The name of a test card or of a test bank account, such as pm_bacsDebit_success, a type that opens another page,
     *                             such as klarna, or null when the page asks for none, such as for a free trial with
     *                             payment_method_collection=if_required.
     * @param  array{email?: string, name?: string, phone?: string, address?: array<string, string>, shipping?: array{name?: string, address: array<string, string>}, custom_fields?: array<string, string>}  $details  What they fill in.
     *                                                                                                                                                                                                                  Only a session with shipping_address_collection takes the shipping address.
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
