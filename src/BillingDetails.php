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

    private const CONTACT = ['email', 'name', 'phone'];

    /**
     * @param  array<string, string>  $contact
     * @param  array<string, string>  $address
     */
    public function __construct(private array $contact = [], private array $address = []) {}

    public function with(Parameters $params): self
    {
        if (! $params->has('billing_details')) {
            return $this;
        }
        $given = $params->nested('billing_details', [...self::CONTACT, 'address']);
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
            'tax_id' => null,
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
        if (strtoupper($country) !== $country) {
            throw $given->unsupported("the country '{$country}' in lowercase");
        }
    }
}
