---
description: Create products and prices, copy your own from a Stripe sandbox, use several currencies, list and search objects, and expand them.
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

## Your own products and prices <Badge type="info" text="Since 0.16.0" /> {#your-own-products-and-prices}

Many applications have the IDs of their prices in their settings. Copy your products and prices from a Stripe sandbox once, and those IDs work in your tests as they are.

### Copying them

Only this step needs a real key, the secret one of your sandbox. The command reads it from the environment, so that it is not in your shell history:

```bash
read -rs STRIPE_SECRET_KEY && export STRIPE_SECRET_KEY
vendor/bin/stripe-fake copy-catalogue tests/stripe-catalogue.json
```

It only reads from Stripe and changes nothing there. A [restricted key](https://docs.stripe.com/keys/restricted-api-keys) that can read products, prices and billing meters is enough, and live keys are refused. `STRIPE_API_KEY` and `STRIPE_SECRET` work as well.

Commit the file, so that your tests need neither the key nor the network. Look through it first, because it has the metadata of your products too. When your prices change, run the command again.

### Using them in a test

Give the fake the file, and your code finds everything under its real ID:

```php
$stripe = StripeFake::install();
$stripe->hasCatalogue(__DIR__.'/stripe-catalogue.json');

$client->subscriptions->create([
    'customer' => $customer->id,
    'items' => [['price' => 'price_1MoBy5LkdIwHu7ixZhnattbh']],
]);
```

They are there as if you had made them long ago: with their own dates, and without webhooks. Call it in `beforeEach` when every test needs them.

### What is in the file

- **Products and prices** that are active, with tiers, other currencies, lookup keys and metadata. `--with-archived` copies the archived ones too, for customers who still have an old price.
- **Meters** that these prices use.

Coupons, promotion codes, tax rates and the features of products are not copied. Create those in your test.

The objects are as Stripe shows them, so you can remove what you don't need, or write a file yourself. A price needs its `id`, `product`, `currency` and amount, and a product its `id` and `name`:

```json
{
  "products": [{ "id": "prod_pro", "name": "Pro" }],
  "prices": [
    {
      "id": "price_pro_monthly",
      "product": "prod_pro",
      "currency": "gbp",
      "unit_amount": 1500,
      "recurring": { "interval": "month" }
    }
  ]
}
```

In other languages, start the [local server](/guide/local-server#your-own-products-and-prices) with the file.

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
