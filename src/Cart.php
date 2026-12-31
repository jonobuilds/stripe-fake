<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What the fake remembers about a Checkout Session until the customer has paid.
 *
 * @internal
 */
final class Cart
{
    /** The payment of an earlier attempt, which the next one goes on with. */
    public ?PaymentIntent $payment = null;

    public ?Subscription $subscription = null;

    /** @var array{name: string, address: array<string, string>}|null Where the customer wants it sent. */
    public ?array $sentTo = null;

    /** @var array<string, string|null>|null The address of the customer that automatic tax used, which Stripe then shows instead of the entered one. */
    public ?array $taxedAt = null;

    /** @var array<string, string> The lines of the optional items that the customer added, by price. */
    public array $optional = [];

    /** Whether the page was open, and showed the currency for where the customer is. */
    public bool $isSeen = false;

    /** The automatic tax before the customer said where they are. */
    public readonly ?AutomaticTax $tax;

    /**
     * @param  array<string, mixed>  $given  The parameters that made the session.
     * @param  ApiVersion  $version  Of the request that made it.
     * @param  array{request_three_d_secure?: string, setup_future_usage?: string}  $card  How it wants a card to be used.
     */
    public function __construct(public readonly array $given, public Basket $basket, public readonly ApiVersion $version, public readonly array $card = [])
    {
        $this->tax = $basket->automaticTax;
    }

    /** The billing mode of the subscription that it starts. */
    public function mode(): BillingMode
    {
        return BillingMode::shown($this->data('subscription_data')) ?? BillingMode::usual($this->version);
    }

    /** @return array<string, mixed> */
    public function data(string $name): array
    {
        $data = $this->given[$name] ?? null;

        return is_array($data) ? Library::named($data) : [];
    }
}
