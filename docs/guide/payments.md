---
description: Test declined cards, bank authentication, payments in the browser, payments that take days, and captures.
---

# Payments

## Introduction

This page covers payments by card. By default every payment succeeds, so a test of the happy path needs no planning:

```php
use JonoBuilds\StripeFake\StripeFake;
use Stripe\StripeClient;

$stripe = StripeFake::install();
$client = new StripeClient('sk_test_example');

$payment = $client->paymentIntents->create([
    'amount' => 2000,
    'currency' => 'gbp',
    'payment_method' => 'pm_card_visa',
    'confirm' => true,
    'return_url' => 'https://shop.example/thanks',
]);

$payment->status; // succeeded

expect($stripe)->toHaveCaptured(2000, 'gbp');
```

`pm_card_visa` is Stripe's name for its test card 4242 4242 4242 4242, which always pays. See [Test cards](/guide/test-cards) for all of them.

To test anything else, call `nextConfirmation` before your code runs. It decides how the next payment ends:

| To test | Plan | What your code gets |
| --- | --- | --- |
| [A declined card](#declined-cards) | `declines()` | A `CardException` |
| [A bank that wants to check](#authentication) | `requiresAction()` | The status `requires_action` |
| [A payment that takes days](#payments-that-take-days) | `staysProcessing()` | The status `processing` |
| [A lost response](/guide/connection-problems#lost-responses) | `succeedsButLosesResponse()` | An `ApiConnectionException`, although the money was taken |

For direct debits, Klarna and bank transfers, see [Other payment methods](/guide/payment-methods).

## Declined cards

Use the `declines` method to decline the next payment. It takes one of [Stripe's decline codes](/reference/api/planned-outcomes#decline-codes):

```php
$stripe->nextConfirmation()->declines('insufficient_funds');
```

Stripe answers with a 402, and stripe-php throws a `CardException`.

Stripe's own test cards work too. This payment is declined without any plan:

```php
$client->paymentIntents->create([
    'amount' => 2000,
    'currency' => 'gbp',
    'payment_method' => 'pm_card_visa_chargeDeclined',
    'confirm' => true,
    'return_url' => 'https://shop.example/thanks',
]);
```

There is a card for [each kind of decline](/guide/test-cards#cards-that-are-declined). The [cards by country](/guide/test-cards#cards-by-country), such as `pm_card_br`, succeed and show their country.

## Authentication

A bank can ask the customer to approve a payment, for example in their banking app. Use the `requiresAction` method to test this:

```php
$stripe->nextConfirmation()->requiresAction();
```

Stripe answers with a normal 200 response and the status `requires_action`. **Nothing is thrown**, so your code has to look at the status before it treats the order as paid.

Then act for the customer, who either approves the payment or doesn't:

```php
$stripe->browser($payment->id)->completesAuthentication(); // succeeded
$stripe->browser($payment->id)->failsAuthentication();     // requires_payment_method
```

::: info When the customer is not there
With `off_session` set to `true`, `one_off` or `recurring`, nobody can approve the payment. Stripe then answers with a 402 and the code `authentication_required`, so stripe-php throws a `CardException`. The fake does the same.
:::

### Asking for 3D Secure <Badge type="info" text="Since 0.15.0" /> {#asking-for-3d-secure}

Your application can ask for authentication itself, with `request_three_d_secure` set to `any` or `challenge`:

```php
$payment = $client->paymentIntents->create([
    'amount' => 2000,
    'currency' => 'gbp',
    'payment_method' => 'pm_card_visa',
    'payment_method_options' => ['card' => ['request_three_d_secure' => 'any']],
    'confirm' => true,
    'return_url' => 'https://shop.example/thanks',
]);

$payment->status; // requires_action

$stripe->browser($payment->id)->completesAuthentication(); // succeeded
```

The payment waits for every card that can be authenticated, `pm_card_visa` too. The option also works on setups, subscriptions, invoices and Checkout Sessions.

When another provider authenticated the customer, send the result in `payment_method_options[card][three_d_secure]`. The payment then asks nobody.

### 3D Secure without a payment <Badge type="info" text="Since 0.15.0" /> {#3d-secure-without-a-payment}

With `three_d_secure/authentications` you authenticate a customer on Stripe and charge the card somewhere else. The outcome depends on the test card, as at Stripe. When the bank wants to ask the customer, act for them:

```php
$authentication = $client->threeDSecure->authentications->create([
    'amount' => 2000,
    'currency' => 'eur',
    'message_category' => 'payment_authentication',
    'payment_method' => 'pm_card_threeDSecure2Required',
    'channel' => ['type' => 'browser', 'browser' => [
        'accept_header' => 'text/html',
        'ip_address' => '192.0.2.1',
        'javascript_enabled' => false,
        'language' => 'en',
        'user_agent' => 'Mozilla/5.0',
    ]],
]);
$client->threeDSecure->authentications->submit($authentication->id); // requires_challenge

$stripe->browserAuthentication($authentication->id)->completes(); // succeeded
$stripe->browserAuthentication($authentication->id)->fails();     // or failed
```

Stripe sends an event for each step, such as `three_d_secure.authentication.succeeded`. On the [local server](/guide/local-server#pages-in-a-browser), `challenge_url` opens a page where you choose the answer.

## Payments in the browser

With Stripe.js, the customer pays in their browser and your application makes no request. It learns the result by looking the payment up, or from a [webhook](/guide/webhooks).

To click through the form itself in a browser test, use [the local server](/guide/card-forms). In a PHP test, the `browser` method acts for that customer. Pass it the ID of the payment:

```php
$payment = $client->paymentIntents->create(['amount' => 2000, 'currency' => 'gbp']);

$stripe->browser($payment->id)->pays();

$client->paymentIntents->retrieve($payment->id)->status; // succeeded
```

The customer can also do any of these:

```php
$stripe->browser($payment->id)->declines('insufficient_funds'); // the card is declined
$stripe->browser($payment->id)->leaves();                       // they close the page during authentication
$stripe->browser($payment->id)->completesAuthentication();      // they approve a payment at requires_action
$stripe->browser($payment->id)->failsAuthentication();          // or they fail to
$stripe->browser($payment->id)->staysProcessing();              // they pay by a method that takes days
```

Looking up a payment never throws because its card was declined. The payment has the status `requires_payment_method`, with the reason in `last_payment_error`.

## Payments that take days

Some payments are accepted at first, and the money arrives days later. Use the `staysProcessing` method to test one:

```php
$stripe->nextConfirmation()->staysProcessing();
```

Stripe answers with a normal 200 response and the status `processing`. Once your code has seen that the payment is not complete, decide how it ends:

```php
$stripe->lastPayment()->settles();       // the money arrives
$stripe->lastPayment()->failsToSettle(); // or it doesn't
```

`lastPayment` is the payment that was attempted last. The money counts as captured only once it settles. When several payments are on their way, name the one you mean with `lastPayment($payment->id)`.

## Authorising now, capturing later

With `capture_method` set to `manual`, a payment only holds the money. You take it later, such as when the order ships:

```php
$payment = $client->paymentIntents->create([
    'amount' => 10000,
    'currency' => 'gbp',
    'payment_method' => 'pm_card_visa',
    'capture_method' => 'manual',
    'confirm' => true,
    'return_url' => 'https://shop.example/thanks',
]);

expect($stripe)->toHaveCapturedTimes(0);

$client->paymentIntents->capture($payment->id);

expect($stripe)->toHaveCaptured(10000, 'gbp');
```

### Capturing more, or several times

With `request_multicapture` you capture a payment in parts:

```php
$payment = $client->paymentIntents->create([
    'amount' => 10000,
    'currency' => 'gbp',
    'payment_method' => 'pm_card_visa',
    'payment_method_options' => ['card' => ['request_multicapture' => 'if_available']],
    'capture_method' => 'manual',
    'confirm' => true,
    'return_url' => 'https://shop.example/thanks',
]);

$client->paymentIntents->capture($payment->id, ['amount_to_capture' => 7000, 'final_capture' => false]);
$client->paymentIntents->capture($payment->id, ['amount_to_capture' => 1000]);
```

The last part has `final_capture=true`, which is the default. If no part does, the rest of the hold expires.

Each part can pay a connected account, with its own `application_fee_amount` and `transfer_data[amount]`. <Badge type="info" text="Since 0.14.0" />

With `request_overcapture` you capture more than the card holds, such as for a tip. How much more is part of your agreement with Stripe, so the test names it: <Badge type="info" text="Since 0.14.0" />

```php
$stripe->allowsOvercapture(15); // 15% more
```

### Refused captures

A hold on a card expires after some days. Use `nextCapture` to test a capture that comes too late:

```php
$stripe->nextCapture()->isRejected();
```

stripe-php throws an `InvalidRequestException` and no money is taken. The payment becomes `canceled`, and Stripe sends the events `charge.expired` and `payment_intent.canceled`.

## Order details <Badge type="info" text="Since 0.15.0" /> {#order-details}

Card networks charge some businesses less when they know what was sold. Send the lines, tax and shipping in `amount_details`, and your references in `payment_details`:

```php
$payment = $client->paymentIntents->create([
    'amount' => 2400,
    'currency' => 'gbp',
    'payment_method' => 'pm_card_visa',
    'amount_details' => ['line_items' => [
        ['product_name' => 'Mug', 'quantity' => 2, 'unit_cost' => 1000, 'tax' => ['total_tax_amount' => 400]],
    ]],
    'payment_details' => ['order_reference' => 'order-1001'],
    'confirm' => true,
    'return_url' => 'https://shop.example/thanks',
]);

$client->paymentIntents->allAmountDetailsLineItems($payment->id)->data[0]->product_name; // Mug
```

A capture takes them too. As at Stripe, a payment is refused when the parts do not add up to its amount.

## Tax of a payment <Badge type="info" text="Since 0.15.0" /> {#tax-of-a-payment}

Give a payment a tax calculation in `hooks`, and Stripe records the tax once the payment succeeds. A refund takes its share back:

```php
$stripe->chargesTax(20);
$calculation = $client->tax->calculations->create([/* ... */]);

$payment = $client->paymentIntents->create([
    'amount' => $calculation->amount_total,
    'hooks' => ['inputs' => ['tax' => ['calculation' => $calculation->id]]],
    // ...
]);

$client->tax->associations->find(['payment_intent' => $payment->id])->tax_transaction_attempts;
```

A calculation that expired, or that another payment used, gives an attempt with the status `errored` and the reason.

## Minimum amounts

Stripe refuses to charge less than a minimum, such as 30 pence, 50 US cents or 50 euro cents. So does the fake, with a 400 and the code `amount_too_small`.

When the amount does not matter to a test, turn the minimum off for the rest of it:

```php
$stripe->acceptsSmallAmounts();
```

Real Stripe still refuses these amounts.

Stripe compares a payment with the minimum in the currency of your account. The fake does so too once the test names that with [`settlesIn`](/reference/api/setup#settles-in).

An invoice below the minimum is not charged. Its amount goes onto the customer's balance, and the next invoice takes it.
