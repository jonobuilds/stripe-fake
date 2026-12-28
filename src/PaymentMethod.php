<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use stdClass;

/** @internal */
final class PaymentMethod
{
    public readonly string $id;

    public readonly int $created;

    public ?string $customer = null;

    public bool $isDetached = false;

    /** A payment or a setup has used it, whether or not that succeeded. */
    public bool $isUsed = false;

    public bool $hasPaid = false;

    /** The payment that it was last declined for. */
    public ?string $declinedPayment = null;

    /** Stripe test mode checks the security code when the card is attached, pays or is set up. Checked on 2026-12-28. */
    public bool $isChecked = false;

    /** Its customer was deleted. It still names that customer, but it can only be detached. */
    public bool $isOrphaned = false;

    /** The usage it was set up for: off_session, on_session, or null when it was not set up. */
    public ?string $setUpFor = null;

    public function __construct(public readonly string $testCard, public readonly ?string $account)
    {
        $this->id = Id::make('pm');
        $this->created = time();
    }

    /** @link https://docs.stripe.com/api/payment_methods/detach It is permanent. */
    public function detach(): void
    {
        $this->customer = null;
        $this->isDetached = true;
        $this->isOrphaned = false;
    }

    /**
     * @link https://docs.stripe.com/api/payment_methods/object
     *
     * @return array<string, mixed>
     */
    public function toArray(ApiVersion $version): array
    {
        [$brand, $last4, $funding, $country] = TestCards::details($this->testCard);

        return [
            'id' => $this->id,
            'object' => 'payment_method',
            'billing_details' => [
                'address' => ['city' => null, 'country' => null, 'line1' => null, 'line2' => null, 'postal_code' => null, 'state' => null],
                'email' => null,
                'name' => null,
                'phone' => null,
                ...$version->ownBillingDetails(),
            ],
            'card' => [
                'brand' => $brand,
                'checks' => ['address_line1_check' => null, 'address_postal_code_check' => null, 'cvc_check' => $this->isChecked ? 'pass' : 'unchecked'],
                'country' => $country,
                'exp_month' => 12,
                'exp_year' => (int) date('Y', $this->created) + 1,
                // The same card always has the same fingerprint.
                'fingerprint' => substr(hash('sha256', $this->testCard), 0, 16),
                'funding' => $funding,
                'generated_from' => null,
                'last4' => $last4,
                'networks' => ['available' => [$brand], 'preferred' => null],
                'three_d_secure_usage' => ['supported' => true],
                'wallet' => null,
                ...$version->ownCardFields($brand),
            ],
            'created' => $this->created,
            'customer' => $this->customer,
            'livemode' => false,
            'metadata' => new stdClass,
            'type' => 'card',
            ...$version->ownPaymentMethodFields(),
        ];
    }
}
