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

## Billing credits

Give a customer credits, and their next invoices use them up. Credits need stripe-php 16 or later:

```php
$client->billing->creditGrants->create([
    'customer' => $customer->id,
    'category' => 'paid',
    'amount' => ['type' => 'monetary', 'monetary' => ['currency' => 'gbp', 'value' => 1000]],
    'applicability_config' => ['scope' => ['price_type' => 'metered']],
]);

$stripe->subscription($subscription->id)->renews(); // the first £10 of usage is free
```

As at Stripe, credits only pay for usage that a meter counts, on invoices of a subscription. They come off after discounts and before taxes. The `subtotal` of the invoice stays the same, and its `total` falls.

- The credits are used when the invoice becomes final. A preview or a draft shows them in `total_pretax_credit_amounts` and leaves the balance alone.
- Voiding the invoice gives the credits back. A credit note does not.
- A grant that was used cannot be voided any more, but it can expire.

## Usage records

stripe-php releases before 17 can also report usage records.

## Tiered prices

Graduated and volume prices, flat amounts and `transform_quantity` are charged as Stripe does. The invoice has a line for each tier and for each flat amount.

Two rules of Stripe are easy to miss:

- `tiers` is only there when you expand it.
- A metered price takes no quantity in Checkout.
