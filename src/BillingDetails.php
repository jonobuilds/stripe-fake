<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Whom a card belongs to. A request changes only the parts that it names.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/payment_methods/update#update_payment_method-billing_details
 */
final readonly class BillingDetails
{
    private const ADDRESS = ['city', 'country', 'line1', 'line2', 'postal_code', 'state'];

    private const CONTACT = ['email', 'name', 'phone', 'tax_id'];

    /**
     * @param  array<string, string>  $contact
     * @param  array<string, string>  $address
     */
    public function __construct(private array $contact = [], private array $address = []) {}

    /** Some of Stripe's test cards come with an address, because the check of it does not pass. */
    public static function ofTestCard(string $name): self
    {
        return new self([], TestCards::address($name));
    }

    /** @param  bool  $hasTaxId  Whether the type of the payment method takes a tax_id, which Stripe otherwise refuses. */
    public function with(Parameters $params, bool $hasTaxId = false): self
    {
        if (! $params->has('billing_details')) {
            return $this;
        }
        $given = $params->nested('billing_details', [...self::CONTACT, 'address']);
        if (! $hasTaxId && $given->has('tax_id')) {
            throw StripeError::rule('This type of payment method does not need a tax_id, so it takes none.', code: 'tax_id_prohibited'); // Checked in Stripe test mode on 2026-12-30.
        }
        $email = $given->string('email');
        if ($email !== null && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw StripeError::invalidEmail($email, $given->name('email'));
        }
        // An empty address removes every line.
        $address = $given->isEmpty('address') ? [] : $this->merge($this->address, self::ADDRESS, $given->nested('address', self::ADDRESS));

        return new self($this->merge($this->contact, self::CONTACT, $given), $address);
    }

    public function email(): ?string
    {
        return ($this->contact['email'] ?? '') === '' ? null : $this->contact['email'];
    }

    public function name(): ?string
    {
        return ($this->contact['name'] ?? '') === '' ? null : $this->contact['name'];
    }

    public function taxId(): ?string
    {
        return $this->contact['tax_id'] ?? null;
    }

    public function withTaxId(string $taxId): self
    {
        return new self(['tax_id' => $taxId] + $this->contact, $this->address);
    }

    /** Stripe shows only the digits for Pix. Checked in Stripe test mode on 2026-12-30. */
    public function withDigits(): self
    {
        $taxId = $this->taxId();

        return $taxId === null ? $this : new self(['tax_id' => (string) preg_replace('/\D/', '', $taxId)] + $this->contact, $this->address);
    }

    /** Whether it has this part, such as name or address. */
    public function has(string $name): bool
    {
        return $name === 'address' ? $this->address !== [] : ($this->contact[$name] ?? '') !== '';
    }

    /**
     * With made-up values for the parts that are missing.
     *
     * @param  list<string>  $names
     */
    public function filled(array $names): self
    {
        $made = ['email' => 'customer@example.com', 'name' => 'Jenny Rosen', 'phone' => '+351911111111', 'tax_id' => '000.000.000-00'];

        return new self(
            $this->contact + array_intersect_key($made, array_flip($names)),
            $this->address === [] && in_array('address', $names, true) ? ['city' => 'City', 'country' => 'GB', 'line1' => 'Test line1', 'postal_code' => 'AB12 3CD'] : $this->address,
        );
    }

    public function ownedBy(string $name): self
    {
        return new self(['name' => $name] + $this->contact, $this->address);
    }

    /** @return array<string, string> */
    public function address(): array
    {
        return $this->address;
    }

    /** @return array<string, mixed> */
    public function toArray(ApiVersion $version): array
    {
        return [
            'address' => $this->address + array_fill_keys(self::ADDRESS, null),
            ...$this->contact + array_fill_keys(self::CONTACT, null),
        ];
    }

    /**
     * What the bank says about the address. It only checks the lines that it was given. Checked in Stripe test mode on 2026-12-28.
     *
     * @return array{address_line1_check: string|null, address_postal_code_check: string|null}
     */
    public function checks(string $result): array
    {
        return [
            'address_line1_check' => isset($this->address['line1']) ? $result : null,
            'address_postal_code_check' => isset($this->address['postal_code']) ? $result : null,
        ];
    }

    /**
     * @param  array<string, string>  $current
     * @param  list<string>  $names
     * @return array<string, string>
     */
    private function merge(array $current, array $names, Parameters $given): array
    {
        foreach ($names as $name) {
            $value = $given->string($name) ?? $current[$name] ?? '';
            if ($name === 'country' && $value !== '') {
                $this->ensureCountry($value, $given);
                $value = strtoupper($value); // Checked in Stripe test mode on 2026-12-30.
            }
            $current[$name] = $value;
        }

        return array_filter($current, fn (string $value): bool => $value !== '');
    }

    private function ensureCountry(string $country, Parameters $given): void
    {
        if (preg_match('/^[a-z]{2}$/i', $country) !== 1) {
            throw StripeError::refusedValue("The country '{$country}' is unknown. Use a two-letter code, such as GB.", $given->name('country'));
        }
    }
}
