<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * A card or a bank account that a customer has as a source, which is the way from before payment methods. The same object is a payment method
 * too, with the same ID. This is how the older endpoints show it.
 *
 * What bank accounts look like was checked in Stripe test mode on 2026-12-30. Cards follow the documentation and Stripe's own test tokens,
 * because Stripe no longer saves a card this way.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/payment-methods/transitioning
 */
final class Source
{
    public const CARD = 'card';

    public const BANK_ACCOUNT = 'bank_account';

    /** How the ID of each kind begins. */
    private const PREFIXES = [self::CARD => 'card', self::BANK_ACCOUNT => 'ba'];

    private const BRANDS = [
        'amex' => 'American Express', 'diners' => 'Diners Club', 'discover' => 'Discover', 'jcb' => 'JCB', 'mastercard' => 'MasterCard', 'unionpay' => 'UnionPay', 'visa' => 'Visa',
    ];

    public readonly string $id;

    public readonly ?string $account;

    /** How often the amounts of the microdeposits were wrong. */
    public int $wrongAttempts = 0;

    /** @param  string  $status  Of a bank account: new, verified or verification_failed. */
    public function __construct(private readonly PaymentMethod $method, public string $status)
    {
        $this->id = $method->id;
        $this->account = $method->account;
    }

    /** The last month that Stripe said the card expires in, such as '2027-05'. */
    public ?string $announced = null;

    /** @var array<array-key, mixed> The payment method has its own. Checked in Stripe test mode on 2026-12-30. */
    public array $metadata = [];

    public static function prefix(string $kind): string
    {
        return self::PREFIXES[$kind];
    }

    /** What the older endpoints call it. */
    public function kind(): string
    {
        return $this->method->type() === PaymentTypes::CARD ? self::CARD : self::BANK_ACCOUNT;
    }

    public function isBankAccount(): bool
    {
        return $this->kind() === self::BANK_ACCOUNT;
    }

    /** @return array<string, mixed> */
    public function toArray(ApiVersion $version): array
    {
        $shown = $this->isBankAccount() ? $this->bankAccount($version) : $this->card($version);

        return array_intersect_key(Specification::only($this->kind(), $shown, $version), $shown) + ['customer' => $this->method->customer]; // A card that is part of a token does not show it.
    }

    /**
     * @link https://docs.stripe.com/api/customer_bank_accounts/object
     *
     * @return array<string, mixed>
     */
    private function bankAccount(ApiVersion $version): array
    {
        $details = TestBankAccounts::method($this->method);

        return [
            'id' => $this->id,
            'object' => self::BANK_ACCOUNT,
            'account_holder_name' => $this->method->billingDetails->toArray($version)['name'],
            'account_holder_type' => $details['account_holder_type'] ?? null,
            'account_type' => null,
            'bank_name' => $details['bank_name'] ?? null,
            'country' => 'US',
            'currency' => 'usd',
            'customer' => $this->method->customer,
            'fingerprint' => $this->method->fingerprint(),
            'last4' => $details['last4'] ?? null,
            'metadata' => (object) $this->metadata,
            'routing_number' => $details['routing_number'] ?? null,
            'status' => $this->status,
        ];
    }

    /**
     * @link https://docs.stripe.com/api/cards/object
     *
     * @return array<string, mixed>
     */
    private function card(ApiVersion $version): array
    {
        [$brand, $last4, $funding, $country] = TestCards::details($this->method->testCard);
        $address = $this->method->billingDetails->address();
        $checks = $this->method->checks('pass', 'pass');
        $line = fn (string $name): ?string => ($address[$name] ?? '') === '' ? null : $address[$name];

        return [
            'id' => $this->id,
            'object' => self::CARD,
            'address_city' => $line('city'),
            'address_country' => $line('country'),
            'address_line1' => $line('line1'),
            'address_line1_check' => $checks['address_line1_check'],
            'address_line2' => $line('line2'),
            'address_state' => $line('state'),
            'address_zip' => $line('postal_code'),
            'address_zip_check' => $checks['address_postal_code_check'],
            'brand' => self::BRANDS[$brand] ?? $brand,
            'country' => $country,
            'cvc_check' => $checks['cvc_check'],
            'dynamic_last4' => null,
            'exp_month' => $this->method->expiryMonth,
            'exp_year' => $this->method->expiryYear,
            'fingerprint' => $this->method->fingerprint(),
            'funding' => $funding,
            'last4' => $this->method->renewedAs ?? $last4,
            'metadata' => (object) $this->metadata,
            'name' => $this->method->billingDetails->toArray($version)['name'],
            'regulated_status' => 'unregulated',
            'tokenization_method' => null,
            'wallet' => null,
        ];
    }
}
