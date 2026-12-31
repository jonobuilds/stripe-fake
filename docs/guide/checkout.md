---
description: Act for the customer on a Checkout page or payment link, and test sessions that are paid, declined or expire.
---

# Checkout

## Introduction

With Stripe Checkout, your code creates a session and the customer pays on Stripe's page. No customer opens it in a test, so the `checkout` method acts for them. Pass it the ID of the session:

```php
$session = $client->checkout->sessions->create([
    'mode' => 'payment',
    'line_items' => [['price' => $price->id, 'quantity' => 1]],
    'success_url' => 'https://shop.example/thanks',
]);

$stripe->checkout($session->id)->completes();

$client->checkout->sessions->retrieve($session->id)->payment_status; // paid
```

The `completes` method pays, starts the subscription or saves the card, whichever the session is for.

To click through the page yourself, or with a browser test, run the [local server](/guide/local-server#pages-in-a-browser). It has a page at the session's `url`.

## Choosing how the customer pays

By default the customer pays with a Visa card. Pass another [test card](https://docs.stripe.com/testing#cards), or another payment method that the page offers:

```php
$stripe->checkout($session->id)->completes('pm_card_mastercard');
$stripe->checkout($session->id)->completes('klarna');
$stripe->checkout($session->id)->completes('pm_bacsDebit_success');
```

After a direct debit the session is `complete` but `unpaid`. Finish it with [`lastPayment()->settles()`](/guide/payment-methods#direct-debits).

### Options for each payment method <Badge type="info" text="Since 0.15.0" /> {#options-for-each-payment-method}

The page follows `payment_method_options`, `excluded_payment_method_types` and `payment_method_configuration` of the session. A card that `restrictions` block, or a type that the session leaves out, stops the test:

```php
$session = $client->checkout->sessions->create([
    // ...
    'payment_method_options' => ['card' => ['restrictions' => ['brands_blocked' => ['american_express']]]],
]);

$stripe->checkout($session->id)->completes('pm_card_amex'); // stops the test
```

## Sessions that are not paid

Use the `declines` method when the bank turns the card down. The page stays open, so the customer can try again:

```php
$stripe->checkout($session->id)->declines('insufficient_funds');
$stripe->checkout($session->id)->completes();
```

Use the `expires` method when nobody pays in time:

```php
$stripe->checkout($session->id)->expires();
```

## Filling in the page

Before the customer pays, they can enter a promotion code and make the choices that the page offers:

```php
$stripe->checkout($session->id)->entersPromotionCode('SPRING25'); // needs allow_promotion_codes
$stripe->checkout($session->id)->choosesShipping('Courier');      // the name or ID of a shipping option
$stripe->checkout($session->id)->choosesAmount(2500);             // for a price with custom_unit_amount
```

They can also change what they buy, or pay in another currency: <Badge type="info" text="Since 0.14.0" />

```php
$line = $client->checkout->sessions->allLineItems($session->id)->data[0];

$stripe->checkout($session->id)->choosesQuantity($line->id, 3);  // needs adjustable_quantity
$stripe->checkout($session->id)->addsOptionalItem($sticker->id); // the price of one of the optional_items
$stripe->checkout($session->id)->choosesCurrency('eur');         // needs currency_options on every price
```

Pass everything else that they type to `completes`:

```php
$stripe->checkout($session->id)->completes(details: [
    'email' => 'alex@example.com',
    'shipping' => [
        'name' => 'Alex',
        'address' => ['line1' => '1 High Street', 'country' => 'GB'],
    ],
]);
```

The [API reference](/reference/api/customers#checkout-completes) lists every detail. A code, an address or an amount that Stripe would refuse stops the test and says why.

### Requiring a shipping address

When the page asks for a shipping address and your test gives none, `completes` goes on without it. To make that fail the test instead, call this first:

```php
$stripe->requiresShippingAddress();
```

## Changing an open session <Badge type="info" text="Since 0.15.0" /> {#changing-an-open-session}

Your application can change a session while the customer looks at it. The fake checks each change as Stripe does, and the customer then pays the new total:

```php
$client->checkout->sessions->update($session->id, [
    'shipping_options' => [['shipping_rate' => $express->id]],
]);

$stripe->checkout($session->id)->completes();
```

| Change | Which sessions |
| --- | --- |
| `shipping_options` | all with `mode=payment` |
| `line_items` | those for your own page, with `ui_mode=elements`. The request gives the whole new list, and a line that is not in it is gone |
| `payment_intent_data` | the same, with `mode=payment` |
| `collected_information` | those with `permissions[update_shipping_details]=server_only` and `shipping_address_collection` |
| `metadata` | all, also after the session is complete or expired |

## Subscriptions with a trial

Give the trial a length with `trial_period_days`, or a last day with `trial_end`:

```php
'subscription_data' => ['trial_end' => strtotime('+14 days')],
```

As at Stripe, `trial_end` must be at least two days and at most 730 days away. An earlier or later one is refused with a 400.

## Subscriptions with a billing date

A subscription can be billed on a day of your choice. The customer pays for the time until then, or nothing when `proration_behavior` is `none`:

```php
$session = $client->checkout->sessions->create([
    'mode' => 'subscription',
    'line_items' => [['price' => $price->id, 'quantity' => 1]],
    'subscription_data' => [
        'billing_cycle_anchor' => strtotime('+10 days'),
        'proration_behavior' => 'none',
    ],
    'success_url' => 'https://shop.example/thanks',
]);

$stripe->checkout($session->id)->completes();
```

Here `payment_status` is `no_payment_required`, and the page still asks for a card.

- From stripe-php 20.3, `billing_cycle_anchor_config` names a day of the month instead.
- As at Stripe, a coupon with `amount_off` works with such a date only when nothing is paid until then.
- Completing a session after its date stops the test.

## Payment links

The `openPaymentLink` method opens a payment link as a customer would. It returns a new page, which has the same methods as above:

```php
$link = $client->paymentLinks->create([
    'line_items' => [['price' => $price->id, 'quantity' => 1]],
]);

$stripe->openPaymentLink($link->id)->completes();
```

A link with a limit in `restrictions` counts the sessions that customers complete. It is no longer `active` after the last one, and opening it then stops the test.

## The customer portal

Your code creates a session of the customer portal, and sends the customer to its `url`:

```php
$session = $client->billingPortal->sessions->create([
    'customer' => $customer->id,
    'return_url' => 'https://shop.example/account',
]);
```

In a PHP test there is no page behind it. To test what happens after a customer uses the portal, make their change through stripe-php.

The [local server](/guide/local-server#pages-in-a-browser) does have the page, so there you can open the session's `url` and use the portal as a customer.
