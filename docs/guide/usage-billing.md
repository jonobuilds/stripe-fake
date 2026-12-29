---
description: Report usage with meters or usage records, bill it, and use tiered prices.
---

# Usage-based billing

## Introduction

With usage-based billing, your application reports what a customer used and the next invoice charges for it. Report the usage through stripe-php, then renew the subscription:

```php
$client->billing->meterEvents->create([
    'event_name' => 'api_calls',
    'payload' => ['stripe_customer_id' => $customer->id, 'value' => '25'],
]);

$stripe->subscription($subscription->id)->renews(); // bills 25 calls
```

Stripe takes some minutes to count meter events. The fake counts them at once.

## Meters

Meters need stripe-php 13.16 or later. Create a meter, then a price that uses it:

```php
$meter = $client->billing->meters->create([
    'display_name' => 'API calls',
    'event_name' => 'api_calls',
    'default_aggregation' => ['formula' => 'sum'],
]);

$price = $client->prices->create([
    'currency' => 'gbp',
    'unit_amount' => 10,
    'recurring' => ['interval' => 'month', 'usage_type' => 'metered', 'meter' => $meter->id],
    'product_data' => ['name' => 'API calls'],
]);
```

### The v2 API

From stripe-php 16, `$client->v2->billing->meterEvents` and `meterEventStream` report usage for the same meters. A stream needs the token of a `meterEventSession` as its API key.

Stripe accepts a stream before it looks up the meters and customers, and silently drops the events that are wrong. The fake fails the test for them, so that you find out.

## Usage records

stripe-php releases before 17 can also report usage records.

## Tiered prices

Graduated and volume prices, flat amounts and `transform_quantity` are charged as Stripe does. The invoice has a line for each tier and for each flat amount.

Two rules of Stripe are easy to miss:

- `tiers` is only there when you expand it.
- A metered price takes no quantity in Checkout.
