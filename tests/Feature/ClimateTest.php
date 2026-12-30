<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Climate\Order;
use Stripe\Exception\InvalidRequestException;

/*
 * Orders of carbon removal: https://docs.stripe.com/climate/orders
 * The stories compare what an application sends with Stripe. What Stripe does to an order follows the documentation.
 */

if (Version::isBefore('2023-10-16')) {
    return;
}

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** @param  array<string, mixed>  $params */
function carbon(array $params = []): Order
{
    return stripe()->climate->orders->create($params + (isset($params['amount']) ? [] : ['metric_tons' => '1.5']) + ['product' => 'climsku_vaulted_2026', 'currency' => 'usd']);
}

it('orders carbon removal and pays for it', function () {
    $order = carbon();

    expect($order->status)->toBe('confirmed')
        ->and($order->metric_tons)->toBe('1.5')
        ->and([$order->amount_subtotal, $order->amount_fees, $order->amount_total])->toBe([66750, 2003, 68753])
        ->and($order->expected_delivery_year)->toBe(2026)
        ->and($order->currency)->toBe('usd');

    $money = stripe()->balanceTransactions->all(['type' => 'climate_order_purchase'])->data[0];
    expect([$money->amount, $money->fee, $money->net, $money->source])->toBe([-66750, 2003, -68753, null])
        ->and($money->fee_details[0]->type)->toBe('stripe_fee')
        ->and($money->description)->toContain($order->id);
});

it('gives the money back for a day', function () {
    $order = carbon();
    expect(stripe()->climate->orders->cancel($order->id)->cancellation_reason)->toBe('requested')
        ->and(stripe()->balanceTransactions->all(['type' => 'climate_order_refund'])->data[0]->amount)->toBe(66750)
        ->and($this->fake->lastEvent('climate.order.canceled')->decoded()->data->previous_attributes->status)->toBe('confirmed');

    $late = carbon();
    $this->fake->timePasses('1 day');
    expect(fn () => stripe()->climate->orders->cancel($late->id))->toThrow(InvalidRequestException::class, '24 hours');
});

it('delivers an order', function () {
    $order = carbon(['product' => 'climsku_frontier_offtake_portfolio_2027']);

    $event = $this->fake->climateOrder($order->id)->isDelivered();

    $order = stripe()->climate->orders->retrieve($order->id);
    expect($event->type)->toBe('climate.order.delivered')
        ->and($order->status)->toBe('delivered')
        ->and($order->delivery_details[0]->supplier->id)->toBe('climsup_charm_industrial')
        ->and($order->delivery_details[0]->location->city)->toBe('San Francisco')
        ->and($order->delivery_details[0]->metric_tons)->toBe('1.5')
        ->and($order->certificate)->toBeString();
});

it('delays, replaces and cancels an order as Stripe does', function () {
    $order = carbon();
    $times = $this->fake->climateOrder($order->id);

    expect($times->isDelayed()->decoded()->data->object->expected_delivery_year)->toBe(2027)
        ->and($times->isSubstituted('climsku_charm_industrial_2025')->decoded()->data->previous_attributes->product)->toBe('climsku_vaulted_2026')
        ->and($times->isCanceled()->decoded()->data->object->cancellation_reason)->toBe('product_unavailable')
        ->and(stripe()->balanceTransactions->all(['type' => 'climate_order_refund'])->data)->toHaveCount(1);
});

it('has a few products and their suppliers', function () {
    expect(stripe()->climate->products->all()->data)->toHaveCount(4)
        ->and(stripe()->climate->products->retrieve('climsku_vaulted_2026')->suppliers[0]->name)->toBe('Vaulted Deep')
        ->and(stripe()->climate->suppliers->all()->data)->toHaveCount(4)
        ->and(carbon(['product' => 'climsku_reverion_2027', 'amount' => 200000])->metric_tons)->toBe('2');
});

it('refuses what cannot happen to an order', function (Closure $do, string $problem) {
    $order = carbon();

    expect(fn () => $do($this->fake, $order->id))->toThrow(StripeFakeException::class, $problem);
})->with([
    'an unknown order' => [fn (StripeFake $fake) => $fake->climateOrder('climorder_nope'), 'no Climate order'],
    'an unknown product' => [fn (StripeFake $fake, string $id) => $fake->climateOrder($id)->isSubstituted('nope'), 'no Climate product nope'],
    'no delay' => [fn (StripeFake $fake, string $id) => $fake->climateOrder($id)->isDelayed(0), 'at least one year'],
    'after the delivery' => [function (StripeFake $fake, string $id) {
        $fake->climateOrder($id)->isDelivered();
        $fake->climateOrder($id)->isDelayed();
    }, 'status delivered'],
]);

it('sells out', function () {
    $fake = $this->fake;
    $left = fn () => stripe()->climate->products->retrieve('climsku_vaulted_2026')->metric_tons_available;
    $order = fn (string $tons) => stripe()->climate->orders->create(['product' => 'climsku_vaulted_2026', 'metric_tons' => $tons]);
    $fake->climateProduct('climsku_vaulted_2026')->hasLeft('2.5');

    $first = $order('1.5');
    expect($left())->toBe('1')
        ->and(thrownBy(fn () => $order('1.5'))->getStripeCode())->toBe('amount_too_large');

    stripe()->climate->orders->cancel($first->id);
    expect($left())->toBe('2.5');
    $fake->climateProduct('climsku_vaulted_2026')->isSoldOut();
    expect(thrownBy(fn () => $order('0.001'))->getStripeCode())->toBe('amount_too_large')
        ->and(fn () => $fake->climateProduct('climsku_nope'))->toThrow(StripeFakeException::class, 'climsku_nope')
        ->and(fn () => $fake->climateProduct('climsku_vaulted_2026')->hasLeft('lots'))->toThrow(StripeFakeException::class, 'not a number');
});

it('changes what Stripe sells', function () {
    $fake = $this->fake;
    $product = $fake->addClimateProduct('Ocean 2030', 2030, ['usd' => 60000]);
    expect($fake->lastEvent('climate.product.created')->decoded()->data->object->id)->toBe($product->id);

    $event = $product->costs(['usd' => 50000, 'eur' => 45000]);

    $order = stripe()->climate->orders->create(['product' => $product->id, 'metric_tons' => '2', 'currency' => 'usd']);
    expect($event->type)->toBe('climate.product.pricing_updated')
        ->and($event->decoded()->data->previous_attributes->current_prices_per_metric_ton->usd->amount_subtotal)->toBe(60000)
        ->and($order->amount_subtotal)->toBe(100000)
        ->and($order->amount_fees)->toBe(3000)
        ->and($order->expected_delivery_year)->toBe(2030)
        ->and(stripe()->climate->products->all()->data)->toHaveCount(5)
        ->and(stripe()->climate->products->retrieve($product->id)->metric_tons_available)->toBe('998');
});
