<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Examples;

// #region code
use InvalidArgumentException;
use Stripe\Price;
use Stripe\StripeClient;

final class PriceList
{
    public function __construct(private readonly StripeClient $stripe) {}

    /** Adds something to sell. The key stays the same when the price changes. */
    public function add(string $key, string $name, int $amount): void
    {
        $this->stripe->prices->create([
            'currency' => 'gbp',
            'unit_amount' => $amount,
            'lookup_key' => $key,
            'product_data' => ['name' => $name],
        ]);
    }

    /** Stripe never lets the amount of a price change, so this makes a new one and moves the key to it. */
    public function change(string $key, int $amount): void
    {
        $old = $this->find($key);

        $this->stripe->prices->create([
            'currency' => 'gbp',
            'unit_amount' => $amount,
            'lookup_key' => $key,
            'transfer_lookup_key' => true,
            'product' => $old->product->id,
        ]);
    }

    /** Charges what Stripe says it costs, never an amount from the browser. */
    public function buy(string $key, string $card): string
    {
        $price = $this->find($key);

        $payment = $this->stripe->paymentIntents->create([
            'amount' => $price->unit_amount,
            'currency' => $price->currency,
            'payment_method' => $card,
            'confirm' => true,
            'return_url' => 'https://shop.example/thanks',
            'expand' => ['latest_charge'],
        ]);
        if ($payment->status !== 'succeeded') {
            return 'Your bank needs you to confirm this payment.';
        }

        $paidWith = $payment->latest_charge->payment_method_details->card;

        return "{$price->product->name}, paid with {$paidWith->brand} ending {$paidWith->last4}";
    }

    private function find(string $key): Price
    {
        $prices = $this->stripe->prices->all(['lookup_keys' => [$key], 'expand' => ['data.product']]);

        return $prices->data[0] ?? throw new InvalidArgumentException("There is no price for {$key}.");
    }
}
// #endregion code
