<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Automatic tax that is switched on for an invoice, a subscription or a Checkout Session, and where the customer is.
 *
 * Its states and reasons were checked in Stripe test mode on 2026-12-29.
 *
 * @internal
 *
 * @link https://docs.stripe.com/tax/customer-locations
 */
final readonly class AutomaticTax
{
    /**
     * @param  array{country: string, state: string|null, city: string|null, source: string}|null  $place  Null when Stripe cannot tell where the customer is.
     * @param  string  $exempt  The tax_exempt of the customer.
     * @param  bool  $hasCountry  Whether Stripe at least knows the country.
     * @param  string|null  $liable  The connected account that owes the tax. Your own account when null.
     */
    public function __construct(private Tax $tax, private ?array $place = null, private string $exempt = 'none', private bool $hasCountry = false, private ?string $liable = null) {}

    /** @param  string|null  $card  What pays for it. The default card of the customer when null. */
    public function at(Customer $customer, ?string $card = null): self
    {
        return new self($this->tax, $this->tax->locate($customer, $card), $customer->taxExempt, $this->tax->hasCountry($customer, $card), $this->liable);
    }

    /**
     * For what a customer enters on the page of Checkout, where the card does not count.
     *
     * @param  array<array-key, mixed>|null  $shipping
     * @param  array<array-key, mixed>|null  $billing
     */
    public function entered(?array $shipping, ?array $billing, string $exempt = 'none'): self
    {
        return new self($this->tax, $this->tax->place($shipping, 'shipping_destination') ?? $this->tax->place($billing, 'billing_address'), $exempt, liable: $this->liable);
    }

    /** @param  string|null  $account  Your own account when null. */
    public function isOwedBy(?string $account): bool
    {
        return $this->liable === $account;
    }

    /** @param  string|null  $liable  The connected account that owes the tax from now on. */
    public function owedBy(?string $liable): self
    {
        return new self($this->tax, $this->place, $this->exempt, $this->hasCountry, $liable);
    }

    public function isLocated(): bool
    {
        return $this->place !== null;
    }

    public function ensureLocated(): void
    {
        if ($this->place === null) {
            throw StripeError::unknownTaxLocation();
        }
    }

    /**
     * Refuses what Stripe cannot work out a tax for.
     *
     * @param  iterable<InvoiceItem|SubscriptionItem>  $items
     * @param  list<Record>  $rates  The default tax rates.
     */
    public function ensureFits(iterable $items, array $rates): void
    {
        if ($rates !== []) {
            throw self::noOwnRates();
        }
        foreach ($items as $item) {
            if ($item instanceof InvoiceItem && $item->taxAmounts !== []) {
                throw self::noOwnAmounts();
            }
            $this->ensureFitsPrice($item->price, $item->taxRates !== []);
        }
    }

    /** @param  bool  $hasRates  Whether it has tax rates of its own. */
    public function ensureFitsPrice(Price $price, bool $hasRates): void
    {
        if ($hasRates) {
            throw self::noOwnRates();
        }
        if ($this->tax->behaviour($price->taxBehaviour, $price->currency, $price->account) === null) {
            throw StripeError::billingRule("The price {$price->id} has no tax_behavior, which automatic tax needs. Set it to exclusive or inclusive, or give the tax settings a default.");
        }
    }

    /** @param  list<Record>  $options  The shipping rates to choose from. */
    public function ensureFitsShipping(array $options, string $currency): void
    {
        foreach ($options as $place => $rate) {
            if ($this->tax->behaviour($rate->text('tax_behavior') ?? 'unspecified', $currency, $rate->account) === null) {
                throw StripeError::refusedValue("The shipping rate {$rate->id} has no tax_behavior, which automatic tax needs. Set it to exclusive or inclusive.", "shipping_options[{$place}]");
            }
        }
    }

    public static function noOwnAmounts(): StripeError
    {
        return StripeError::refusedValue('Automatic tax and tax_amounts do not go together.'); // Checked in Stripe test mode on 2026-12-31.
    }

    private static function noOwnRates(): StripeError
    {
        return StripeError::billingRule('Automatic tax and tax rates do not go together. Leave out the tax rates, or switch automatic tax off.');
    }

    /** @return non-empty-list<array{rate: Record, reason: string}>|null Null while nobody knows where the customer is. */
    public function on(Price $price): ?array
    {
        return $this->rate($price->taxBehaviour, $this->tax->codeOfProduct($price->product, $price->account), $price->currency, $price->account, "The price {$price->id}");
    }

    /**
     * The tax on what sending something costs.
     *
     * @return non-empty-list<array{rate: Record, reason: string}>|null
     */
    public function onShipping(Record $rate, string $currency): ?array
    {
        return $this->rate($rate->text('tax_behavior') ?? 'unspecified', $rate->text('tax_code'), $currency, $rate->account, "The shipping rate {$rate->id}");
    }

    /** @return non-empty-list<array{rate: Record, reason: string}>|null */
    private function rate(string $behaviour, ?string $code, string $currency, ?string $account, string $what): ?array
    {
        if ($this->place === null) {
            return null;
        }
        $behaviour = $this->tax->behaviour($behaviour, $currency, $account)
            ?? throw new StripeFakeException("{$what} has no tax_behavior, and is on something with automatic tax. stripe-fake does not support that.");

        return $this->tax->on($this->place, $behaviour === 'inclusive', $code, $this->exempt, $account);
    }

    /**
     * How an object shows whether it is on. An API version takes from this what it has.
     *
     * @param  string|null  $stoppedFor  Why Stripe switched it off by itself.
     * @param  bool  $isEmpty  Whether there is nothing to tax yet, for which Stripe needs only the country. Checked in Stripe test mode on 2026-12-29.
     * @return array{enabled: bool, status: string|null, disabled_reason: string|null, liability: array{type: string, account?: string}|null, provider: string|null}
     */
    public static function show(?self $tax, ?string $stoppedFor = null, bool $isEmpty = false): array
    {
        return [
            'enabled' => $tax !== null,
            'status' => $tax === null ? null : ($tax->isLocated() || ($isEmpty && $tax->hasCountry) ? 'complete' : 'requires_location_inputs'),
            'disabled_reason' => $tax === null ? $stoppedFor : null,
            'liability' => $tax === null ? null : ($tax->liable === null ? ['type' => 'self'] : ['account' => $tax->liable, 'type' => 'account']),
            'provider' => $tax === null ? null : 'stripe',
        ];
    }
}
