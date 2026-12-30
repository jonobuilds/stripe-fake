---
description: Test orders of carbon removal with Stripe Climate, and what happens to them years later.
---

# Climate orders

## Introduction <Badge type="info" text="Since 0.12.0" />

With [Stripe Climate Orders](https://docs.stripe.com/climate/orders), your application buys carbon removal by the ton. The money comes from your Stripe balance, and the delivery can take years. In a test, the `climateOrder` method makes it happen now:

```php
$order = $client->climate->orders->create([
    'product' => 'climsku_vaulted_2026',
    'metric_tons' => '1.5',
    'currency' => 'usd',
]);

$event = $stripe->climateOrder($order->id)->isDelivered();

$event->type; // climate.order.delivered
```

Orders need stripe-php 13 or later.

## Products and prices

The fake has the products that Stripe test mode had in December 2026: `climsku_charm_industrial_2025`, `climsku_frontier_offtake_portfolio_2027`, `climsku_reverion_2027` and `climsku_vaulted_2026`.

::: warning Prices change
Stripe sets its prices every day. The fake keeps those of one day, so read a price from the product instead of writing it in your test.
:::

Order by weight with `metric_tons`, or by money with `amount`. The fees of Stripe are in `amount_fees`, and the whole price is in `amount_total`.

## What happens to an order

```php
$stripe->climateOrder($order->id)->isDelayed(years: 2);
$stripe->climateOrder($order->id)->isSubstituted('climsku_reverion_2027'); // another product takes its place
$stripe->climateOrder($order->id)->isCanceled();                           // Stripe gives the money back
```

Your application can cancel an order too, within 24 hours. After that Stripe refuses it. Move past that with `timePasses`:

```php
$stripe->timePasses('1 day');

$client->climate->orders->cancel($order->id); // throws an InvalidRequestException
```

Placing and cancelling orders was compared with Stripe test mode. What becomes of them later follows the documentation only.

## Products that change <Badge type="info" text="Since 0.14.0" />

An order takes its tons from `metric_tons_available`, and a cancelled one gives them back. That was compared with Stripe test mode. To let a product sell out:

```php
$stripe->climateProduct('climsku_vaulted_2026')->isSoldOut();
$stripe->climateProduct('climsku_vaulted_2026')->hasLeft('2.5');
```

An order for more than that throws an `InvalidRequestException` with the code `amount_too_large`.

Stripe also tells your application about new prices and new products:

```php
$stripe->climateProduct('climsku_vaulted_2026')->costs(['usd' => 50000]);  // climate.product.pricing_updated
$stripe->addClimateProduct('Ocean 2030', 2030, ['usd' => 60000]);          // climate.product.created
```
