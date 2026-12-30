---
description: Test one-off invoices, credit notes, quotes and automatic tax.
---

# Invoices and tax

## Introduction

You can draft, finalise, send, pay, void and credit an invoice, as at Stripe. Discounts, tax rates and the customer's balance are taken into account:

```php
$invoice = $client->invoices->create(['customer' => $customer->id, 'currency' => 'gbp']);

$client->invoiceItems->create([
    'customer' => $customer->id,
    'invoice' => $invoice->id,
    'amount' => 5000,
    'currency' => 'gbp',
]);

$client->invoices->pay($invoice->id)->status; // paid
```

The customer needs a default card for the last step. An invoice below [Stripe's minimum amount](/guide/payments#minimum-amounts) is not charged.

Invoices of a subscription are made for you. [Subscriptions](/guide/subscriptions) shows how to renew one.

A customer can also pay in several parts, or [without Stripe](/guide/payment-records).

## Quotes

A quote becomes an invoice, a subscription or a schedule when it is accepted. Finalise and accept it through stripe-php:

```php
$client->quotes->finalizeQuote($quote->id);
$client->quotes->accept($quote->id);
```

## Automatic tax

The fake knows no tax rates. Before your code makes a request with `automatic_tax`, say what Stripe charges:

```php
$stripe->chargesTax(20);

$invoice = $client->invoices->create([
    'customer' => $customer->id,
    'automatic_tax' => ['enabled' => true],
]);
```

This works on invoices, subscriptions, Checkout sessions, payment links, quotes and previews. It also decides what `tax->calculations` answers. Tax rates that your code creates itself need no planning.

To charge tax in one country only, name it. Customers in countries that you do not name then pay none:

```php
$stripe->chargesTax(20, country: 'GB');
```

A state, a city or a [tax code](https://docs.stripe.com/tax/tax-codes) can have its own percentage. For a city, give the whole one:

```php
$stripe->chargesTax(6.5, 'sales_tax', 'US', state: 'WA');
$stripe->chargesTax(10.35, 'sales_tax', 'US', state: 'WA', city: 'Seattle');
$stripe->chargesTax(0, country: 'GB', taxCode: 'txcd_35010000'); // books
```

In the United States, a state, a county, a city and districts can share a sales tax. Name them when your code reads `tax_breakdown` of a tax calculation, or when only some of them tax a product:

```php
$stripe->chargesSalesTax('NY', 4, county: ['Nassau' => 4.25], districts: ['Commuter District' => 0.375], in: 'Garden City');
$stripe->chargesSalesTax('NY', 0, taxCode: 'txcd_30011000'); // clothes, which only the state exempts
```

An invoice shows their sum as one tax of 8.625%, as with Stripe. See [`chargesSalesTax()`](/reference/api/setup#charges-sales-tax).

### Where the customer is

As at Stripe, the tax depends on where the customer is. Stripe looks at their shipping address, then their billing address, then their card. An address in the United States needs a postal code.

A customer without an address can have an IP address in `tax[ip_address]`. The fake cannot look it up, so say where it is:

```php
$stripe->locatesIpAddress('8.8.8.8', 'US', 'CA');
```

A Checkout page asks for the address, so give it one:

```php
$stripe->checkout($session->id)->completes(details: [
    'address' => ['country' => 'GB', 'postal_code' => 'LS1 1AA'],
]);
```

When Stripe cannot tell where the customer is:

- an invoice stays a draft, with the status `requires_location_inputs`
- a new subscription is refused, with the code `customer_tax_location_invalid`
- a renewal is billed without tax, and switches automatic tax off

### Subscription schedules

In a subscription schedule, `default_settings[automatic_tax]` applies to every phase that does not have its own `automatic_tax`. When a phase begins, automatic tax is switched on or off for the subscription. Stripe checks the prices of all phases, and where the customer is, when you create the schedule, and so does the fake.

### Prices

A price needs a `tax_behavior`, unless your tax settings have a default.
