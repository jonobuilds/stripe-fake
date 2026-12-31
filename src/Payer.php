<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What Stripe charges for an invoice or a subscription. At each place a default payment method goes before a default source, and the more
 * particular place goes first.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/payment-methods/migrate-from-legacy-cards-sources
 */
final readonly class Payer
{
    /** @param  bool  $isSource  Whether default_source named it. Stripe then pays in the way from before payment methods. */
    private function __construct(public ?string $id, public bool $isSource) {}

    public static function of(?Customer $customer, ?Subscription $subscription = null, ?Invoice $invoice = null): self
    {
        foreach ([$invoice, $subscription, $customer] as $place) {
            if ($place?->defaultPaymentMethod !== null) {
                return new self($place->defaultPaymentMethod, false);
            }
            if ($place?->defaultSource !== null) {
                return new self($place->defaultSource, true);
            }
        }

        return new self(null, false);
    }

    public static function ofInvoice(Invoice $invoice): self
    {
        return self::of($invoice->customer, $invoice->subscription, $invoice);
    }
}
