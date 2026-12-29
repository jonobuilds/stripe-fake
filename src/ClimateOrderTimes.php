<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * What happens to an order of carbon removal after your application placed it, which can take years.
 *
 * Each method returns the event that Stripe sends about it.
 *
 * @link https://docs.stripe.com/climate/orders
 */
final readonly class ClimateOrderTimes
{
    /** @internal */
    public function __construct(private Climate $climate, private Events $events, private Record $order) {}

    /** The carbon was removed. The order gets a certificate, and a delivery of the supplier. */
    public function isDelivered(): WebhookEvent
    {
        $this->ensureIsOpen();
        $product = $this->climate->product((string) $this->order->text('product'), $this->order->account);
        $supplier = $product?->map('suppliers')[0] ?? null;

        return $this->climate->happen($this->order, [
            'status' => 'delivered',
            'delivered_at' => Clock::now(),
            'certificate' => "https://frontierclimate.com/orders/certificate/{$this->order->id}",
            'delivery_details' => [[
                'delivered_at' => Clock::now(),
                'location' => $supplier instanceof Record ? $supplier->map('locations')[0] ?? null : null,
                'metric_tons' => $this->order->text('metric_tons'),
                'registry_url' => null,
                'supplier' => $supplier,
            ]],
        ], 'delivered');
    }

    /** The supplier needs longer, so the order is expected in a later year. */
    public function isDelayed(int $years = 1): WebhookEvent
    {
        $this->ensureIsOpen();
        if ($years < 1) {
            throw new StripeFakeException('A delay takes at least one year.');
        }

        return $this->climate->happen($this->order, ['delayed_at' => Clock::now(), 'expected_delivery_year' => $this->order->number('expected_delivery_year') + $years], 'delayed');
    }

    /** Stripe takes the carbon removal from another product, such as 'climsku_vaulted_2026', because this one cannot deliver. */
    public function isSubstituted(string $product): WebhookEvent
    {
        $this->ensureIsOpen();
        $new = $this->climate->product($product, $this->order->account) ?? throw new StripeFakeException("There is no Climate product {$product} in this fake.");

        return $this->climate->happen($this->order, ['product' => $new->id, 'product_substituted_at' => Clock::now(), 'expected_delivery_year' => $new->number('delivery_year')], 'product_substituted');
    }

    /** Stripe cancels the order and gives the money back, because no product can deliver. */
    public function isCanceled(): WebhookEvent
    {
        $this->ensureIsOpen();
        $this->events->afterwards(fn () => $this->climate->end($this->order, 'product_unavailable'));

        return $this->events->last('climate.order.canceled');
    }

    private function ensureIsOpen(): void
    {
        $status = $this->order->text('status');
        if ($status !== 'confirmed') {
            throw new StripeFakeException("The order {$this->order->id} has the status {$status}, so nothing else can happen to it.");
        }
    }
}
