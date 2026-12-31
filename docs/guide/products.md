---
description: Create products and prices, use several currencies, list and search objects, and expand them.
---

# Products, lists and search

## Introduction

Stripe's objects start out empty in every test. Create what your code needs first, then let your code find it:

```php
$price = $client->prices->create([
    'currency' => 'gbp',
    'unit_amount' => 1200,
    'lookup_key' => 'mug',
    'product_data' => ['name' => 'Blue mug'],
]);

$client->prices->all(['lookup_keys' => ['mug']])->data[0]->id === $price->id; // true
```

## Products and prices

Stripe's rules apply:

- The amount of a price cannot change.
- A lookup key belongs to one price.
- A product that has a price cannot be deleted.

## Several currencies

Prices, coupons and shipping rates can have `currency_options`. The `currency` of a Checkout session, payment link, subscription or preview chooses among them:

```php
$price = $client->prices->create([
    'currency' => 'gbp',
    'unit_amount' => 1500,
    'currency_options' => ['eur' => ['unit_amount' => 1800]],
    'recurring' => ['interval' => 'month'],
    'product_data' => ['name' => 'Video plan'],
]);

$client->subscriptions->create([
    'customer' => $customer->id,
    'currency' => 'eur',
    'items' => [['price' => $price->id]],
]);

expect($stripe)->toHaveCaptured(1800, 'eur');
```

Two rules of Stripe apply:

- **A subscription in Checkout** is in the currency of its customer when they have one. Stripe refuses prices without it.
- **An invoice item** takes its currency from the request, then from its invoice, then from its customer when the price has that currency.

## Lists

Lists take the same filters as at Stripe. They return the newest first, ten at a time, so a test shows whether your code reads every page. `autoPagingIterator` works:

```php
foreach ($client->customers->all(['limit' => 100])->autoPagingIterator() as $customer) {
    // ...
}
```

## Search

Search understands Stripe's query language for charges, customers, invoices, payments, prices, products and subscriptions:

```php
$client->paymentIntents->search([
    'query' => "status:'succeeded' AND metadata['order']:'1001'",
]);
```

Search finds a new object at once, while Stripe can take a minute.

## Expanding objects

Use `expand` to get a whole object in the place of its ID, up to four levels deep. It works on every supported endpoint that returns an object or a list:

```php
$payment = $client->paymentIntents->retrieve($payment->id, [
    'expand' => ['latest_charge', 'customer'],
]);

$payment->latest_charge->payment_method_details->card->last4; // 4242
```

A name that cannot be expanded gets Stripe's error, and then no money is taken. Asking for an object that the fake does not have, such as `mandate`, fails the test.
