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

    /**
     * @param  array<string, mixed>  $given  The parameters that made the session.
     * @param  ApiVersion  $version  Of the request that made it.
     */
    public function __construct(public readonly array $given, public Basket $basket, public readonly ApiVersion $version) {}

    /** @return array<string, mixed> */
    public function data(string $name): array
    {
        $data = $this->given[$name] ?? null;

        return is_array($data) ? Library::named($data) : [];
    }
}
