<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What Stripe does with a product of Climate: it sells out, or gets another price.
 *
 * @link https://docs.stripe.com/climate/orders
 */
final readonly class ClimateProductTimes
{
    /** The ID of the product, which starts with climsku_. */
    public string $id;

    /** @internal */
    public function __construct(private Climate $climate, private Events $events, Record $product)
    {
        $this->id = $product->id;
    }

    /** Nothing is left, so your application cannot order it. Stripe sends no event about this. */
    public function isSoldOut(): void
    {
        $this->climate->setLeft($this->id, '0');
    }

    /** Only this much is left. Orders make it less, and canceled orders more. Stripe sends no event about this. */
    public function hasLeft(string $metricTons): void
    {
        $this->climate->setLeft($this->id, $metricTons);
    }

    /**
     * The price changes. Orders that exist keep theirs.
     *
     * @param  array<string, int>  $pricePerTon  In the smallest unit of each currency, such as ['usd' => 60000]. Currencies that you leave out keep their price. The fee of 3% is added to it.
     */
    public function costs(array $pricePerTon): WebhookEvent
    {
        $this->climate->setPrices($this->id, $pricePerTon);

        return $this->events->last('climate.product.pricing_updated');
    }
}
