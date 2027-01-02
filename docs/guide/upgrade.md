---
description: Update your tests from stripe-fake 0.17 to 0.18, with the changes that are likely to matter first.
---

# Upgrade guide

This page is about the step from 0.17 to 0.18. It begins with the changes that most tests can meet. Coming from an older version? Also read the steps to [0.17](#upgrade-0-17), [0.16](#upgrade-0-16) and [0.15](#upgrade-0-15) below. Before that, read "Answers that are different" of each release since yours in the [changelog](/reference/changelog).

Your application needs no change, because it talks to Stripe and not to the fake. Only tests can need one, where the fake now answers as Stripe does and did not before. If a test fails after the update, look at your application first: this release finds requests that Stripe would refuse.

## High impact changes

- [Updating the package](#updating-the-package)

## Medium impact changes

- [Connected accounts with made-up details](#connected-accounts-with-made-up-details)
- [The words on an invoice](#words-on-an-invoice)
- [The words of an error](#words-of-an-error)

## Low impact changes

- [Settings that do not fit together](#settings-that-do-not-fit)
- [Cards past their expiry date](#cards-past-their-expiry-date), from 0.18.1 on
- [Tax IDs of existing customers in Checkout](#tax-ids-in-checkout)
- [Evidence of a dispute](#evidence-of-a-dispute)
- [Everything else](#everything-else)

## Upgrading to 0.18 from 0.17 {#upgrade-0-18}

### Updating the package

**Likelihood of impact: high**

Until 1.0, Composer does not go from 0.17 to 0.18 by itself. Ask for the new version, then run your tests:

```bash
composer require --dev jonobuilds/stripe-fake:^0.18
```

If you use the [local server](/guide/local-server) from npm, version 0.9.1 is the one with all of these changes. The [Docker image](/guide/docker) has the same version:

```bash
npm install --save-dev stripe-fake@^0.9.1
```

The Rust crate and the helpers for Python, Ruby and Go have not changed. They work with the new server.

### Connected accounts with made-up details {#connected-accounts-with-made-up-details}

**Likelihood of impact: medium** if you create connected accounts with their details

The details of an account and its people are checked as at Stripe, and so is whether a capability exists in the country of the account. An account without the full Stripe Dashboard has to request `transfers`:

```php
$stripe->accounts->create([
    'type' => 'custom',
    'capabilities' => ['card_payments' => ['requested' => true]], // [!code --]
    'capabilities' => ['card_payments' => ['requested' => true], 'transfers' => ['requested' => true]], // [!code ++]
]);
```

For a made-up phone number, use one that could exist, such as `+14155552671`. Stripe returns it in this form, whichever way you write it.

### The words on an invoice {#words-on-an-invoice}

**Likelihood of impact: medium** if you check the lines of invoices

A line says what one unit costs, as at Stripe:

```php
expect($line->description)->toBe('1 × Gold'); // [!code --]
expect($line->description)->toBe('1 × Gold (at $20.00 / month)'); // [!code ++]
```

### The words of an error {#words-of-an-error}

**Likelihood of impact: medium** if you compare whole error messages

Many errors have Stripe's own words, and those about something unknown no longer end with a full stop. Compare the code of an error instead, such as `resource_missing`, because Stripe can change its words.

### Settings that do not fit together {#settings-that-do-not-fit}

**Likelihood of impact: low**

Checkout Sessions, payment links, configurations of the customer portal, schedules and invoices refuse what Stripe refuses. If a test fails with such an error, your application would have failed at Stripe. Correct the request. The [changelog](/reference/changelog#v0-18-0) names the most likely ones.

### Cards past their expiry date {#cards-past-their-expiry-date}

**Likelihood of impact: low**, and only from 0.18.1 on

A saved card is declined with `expired_card` once the time of the fake is past its last month. Cards made from Stripe's test cards expire in December of the next year, so this only concerns tests that let more than a year pass, with `timePasses()`, `timeFollows()` or a local server whose time runs. If the decline is not what you test, give the card a later date first:

```php
$client->paymentMethods->update($card->id, ['card' => ['exp_month' => 12, 'exp_year' => 2034]]); // [!code ++]

$stripe->timePasses('2 years');
```

`renews()` and test clocks don't make a card expire. [More about expired cards](/guide/saved-cards#expired-cards).

### Tax IDs of existing customers in Checkout {#tax-ids-in-checkout}

**Likelihood of impact: low**

To collect a tax ID from a customer that exists already, a Checkout Session has to be allowed to save the name, and the address when the customer has none:

```php
$client->checkout->sessions->create([
    'customer' => $customer->id,
    'tax_id_collection' => ['enabled' => true],
    'customer_update' => ['name' => 'auto', 'address' => 'auto'], // [!code ++]
    // ...
]);
```

### Evidence of a dispute {#evidence-of-a-dispute}

**Likelihood of impact: low**

A new dispute already has what Stripe knows about the payment in its `evidence`. A test that expects it to be empty needs a change.

### Everything else

**Likelihood of impact: low**

The rest concerns details that few tests read, or requests that Stripe refuses. The changelog lists [every answer that is different](/reference/changelog#v0-18-0), by area.

## Upgrading to 0.17 from 0.16 {#upgrade-0-17}

### Updating to 0.17

**Likelihood of impact: high**

Until 1.0, Composer does not go from 0.16 to 0.17 by itself. Ask for the new version, then run your tests:

```bash
composer require --dev jonobuilds/stripe-fake:^0.17
```

If you use the [local server](/guide/local-server) from npm, version 0.8.0 is the one with these changes. The [Docker image](/guide/docker) has the same version:

```bash
npm install --save-dev stripe-fake@^0.8
```

Update a helper of another language together with the server: the Rust crate to 0.4.0, and those for Python, Ruby and Go to 0.2.0. The [changelog](/reference/changelog#v0-17-0) says what is new in them.

### Webhooks of connected accounts

**Likelihood of impact: high** if you use Connect

`deliverWebhooks` sends only the events of your own account, as an endpoint at Stripe does. Send the events of connected accounts to the endpoint that listens to them:

```php
$stripe->deliverWebhooks($toYourEndpoint);
$stripe->deliverWebhooks($toYourConnectEndpoint, secret: 'whsec_connect', connect: true); // [!code ++]
```

If one address with one secret takes both, use `connect: null`. [Read more](/guide/connect#webhooks-of-connected-accounts).

### Retries left on by another test {#retries-left-on}

**Likelihood of impact: medium** if you use Laravel Cashier or `Stripe::setMaxNetworkRetries()`

The fake puts the settings of the `Stripe` class back after each test, and the retries also after each webhook that `deliverWebhooks` sends. If `toHaveCapturedOnce` fails now, retries from somewhere else hid that the customer can pay twice. Give the payment an idempotency key.

If your application sets its key or retries only once for all tests, do that before you install the fake. [Read more](/guide/connection-problems#retries-that-another-part-of-your-application-turns-on).

### Tests that could never fail

**Likelihood of impact: medium**

A mistake in a test now stops it at once: a mistyped event type, currency, account or path. Such a test checked nothing. Correct the name:

```php
$stripe->deliverWebhooks($deliver, types: ['invoice.payed']); // [!code --]
$stripe->deliverWebhooks($deliver, types: ['invoice.paid']); // [!code ++]
```

`toHaveSentNothing` counts requests with every key, and an answer from `respondTo` that was never used fails the test if your application asked for nearly the same path.

### Answers that get lost

**Likelihood of impact: medium** if you use the local server

After `succeedsButLosesResponse()`, JavaScript, Ruby and Go applications now see the lost connection. Before, their Stripe library sent the request again unseen, and a test of a double charge passed for the wrong reason. If your application tries again by itself, say how many answers get lost. [Read more](/guide/connection-problems#retries-in-other-languages).

### Cards that Stripe always declines {#cards-that-stripe-always-declines}

**Likelihood of impact: medium**

A customer cannot pay on a page with a card such as `pm_card_chargeDeclined`. Say what happens instead:

```php
$stripe->checkout($session->id)->completes('pm_card_chargeDeclined'); // [!code --]
$stripe->checkout($session->id)->declines('generic_decline'); // [!code ++]
```

### Made-up tax IDs, email addresses and page addresses {#made-up-values}

**Likelihood of impact: medium**

Stripe refuses a tax ID that does not look like one of its country, an email address without a domain, a page address without `https://` or `http://`, and metadata that is too long. So does the fake. Use values that Stripe would take, such as `GB123456789` and `ada@example.com`.

### Keys that are not secret {#keys-that-are-not-secret}

**Likelihood of impact: medium**

A client with a publishable key, or a key that does not begin as Stripe's do, is refused. If your tests use a made-up key, let it begin with `sk_test_`.

### Repeating a request after a day {#repeating-a-request-after-a-day}

**Likelihood of impact: low**

An idempotency key is forgotten after 24 hours. If a test lets a day pass and repeats a payment with the same key, the customer pays again, as can happen at Stripe.

### Amounts and time limits of payment methods {#amounts-and-time-limits}

**Likelihood of impact: low**

Methods such as Klarna and Affirm have a smallest and a largest amount, and some can only be refunded for a while. Amounts in ISK and UGX have to be whole.

### The available balance after a refund {#the-available-balance}

**Likelihood of impact: low**

A refund or dispute of settled money lowers `available` of the balance. It lowered `pending` before, so a payout could take money that was gone.

### Card forms and the customer portal {#card-forms-and-the-portal}

**Likelihood of impact: low**

- A payment has to be like the [elements](/guide/card-forms#stripe-elements) that the page made for it, except for its amount.
- A portal session closes after 5 minutes if nobody opens it, and an hour after it was last used. Make a new one after `timePasses`.

### JSON sent to the local server {#json-sent-to-the-local-server}

**Likelihood of impact: low**

Paths below `/v1` take a form, and refuse JSON as Stripe does. This is only about requests that you write by hand. Paths below `/v2` still take JSON.

### Everything else in 0.17

**Likelihood of impact: low**

The rest concerns details that few tests read. The changelog lists [every answer that is different](/reference/changelog#v0-17-0), by area.

## Upgrading to 0.16 from 0.15 {#upgrade-0-16}

### Updating to 0.16

**Likelihood of impact: high**

Until 1.0, Composer does not go from 0.15 to 0.16 by itself. Ask for the new version, then run your tests:

```bash
composer require --dev jonobuilds/stripe-fake:^0.16
```

If you use the [local server](/guide/local-server) from npm, version 0.7.0 is the one with these changes:

```bash
npm install --save-dev stripe-fake@^0.7
```

The Rust crate has not changed.

### Invoices with more than ten lines

**Likelihood of impact: medium**

As at Stripe, a list inside an object has ten entries at most, and `has_more` is true when there are others. The fake used to give all of them. Ask for the lines themselves to get the rest:

```php
$invoice = $client->invoices->retrieve($invoice->id);

expect($invoice->lines->data)->toHaveCount(12); // [!code --]

$lines = $client->invoices->allLines($invoice->id, ['limit' => 100]); // [!code ++]

expect($lines->data)->toHaveCount(12); // [!code ++]
```

If your application reads `lines->data` and expects every line, this is a mistake that it also has with Stripe. Use `allLines()` with `autoPagingIterator()` there.

### Tests that compare a whole object

**Likelihood of impact: low**

Payments, setups, Checkout Sessions and invoice payments have more of the fields that Stripe gives, such as `managed_payments`. A snapshot of a whole object changes. Compare the fields that your test is about, or make the snapshot again.

### Customers with more than five tax IDs

**Likelihood of impact: low**

Stripe allows five tax IDs for a customer. The sixth is now refused, also in `tax_id_data` when the customer is created.

### Older cards that expire

**Likelihood of impact: low**

When time passes the start of the month in which a card expires, Stripe sends `customer.source.expiring`. That is only for [cards that a customer has as a source](/guide/saved-cards#older-cards-and-bank-accounts), not for payment methods. A test that counts all events over several years sees one more.

### Splash screens in Terminal

**Likelihood of impact: low**

The `splashscreen` of a configuration has to be a file that exists. Upload one first, with the purpose `terminal_reader_splashscreen`.

### The address of the local server

**Likelihood of impact: low**

`GET /` without a key opens the [control panel](/guide/control-panel). It answered 401 before. To see whether the server runs, ask for `/_fake/health`.

The `url` of a file begins with the name that your program used for the server, such as `http://localhost:12111`. It was always `http://127.0.0.1:12111`.

### Everything else in 0.16

**Likelihood of impact: low**

The rest concerns details that few tests read, such as the text of single errors. The changelog lists [every answer that is different](/reference/changelog#v0-16-0), by area.

## Upgrading to 0.15 from 0.14 {#upgrade-0-15}

### Updating to 0.15

**Likelihood of impact: high**

Until 1.0, Composer does not go from 0.14 to 0.15 by itself. Ask for the new version, then run your tests:

```bash
composer require --dev jonobuilds/stripe-fake:^0.15
```

If you use the [local server](/guide/local-server) from npm, version 0.6.0 is the one with these changes:

```bash
npm install --save-dev stripe-fake@^0.6
```

The Rust crate has not changed.

### Refunds for fraud block the card

**Likelihood of impact: high**

A refund with the reason `fraudulent` puts the card on Stripe's block list. A later payment with the same test card, in the same test, is now declined:

```php
$client->refunds->create(['payment_intent' => $payment->id, 'reason' => 'fraudulent']);

$client->paymentIntents->create([
    'amount' => 2000,
    'currency' => 'gbp',
    'payment_method' => 'pm_card_visa', // [!code --]
    'payment_method' => 'pm_card_mastercard', // [!code ++]
    'confirm' => true,
    'return_url' => 'https://shop.example/thanks',
]);
```

Pay with another test card if your test is not about that. [Allow and block lists](/guide/disputes#allow-and-block-lists) has more.

### Tests that count all events

**Likelihood of impact: high**

Stripe sends more events than the fake did, such as `invoice_payment.paid` for every paid invoice and `file.created` for every file. Count the type that your test is about, not all of them:

```php
expect($stripe->events())->toHaveCount(12); // [!code --]

$paid = array_filter($stripe->events(), fn ($event) => $event->type === 'invoice.paid'); // [!code ++]

expect($paid)->toHaveCount(1); // [!code ++]
```

With `deliverWebhooks`, name the events that your endpoint listens to in [`types`](/guide/webhooks#sending-every-event).

### Connected accounts that your application makes

**Likelihood of impact: medium**

An account from `accounts->create()` now has the `requirements` that Stripe lists for its country, type and capabilities. Three things can stop a test:

- A login link is refused until the owner has finished onboarding.
- An account made without a `type` is a standard one, and one without a dashboard has to ask for a capability.
- In some countries, such as the United Kingdom, `transfers` alone is refused. Ask for `card_payments` as well.

If your test is not about onboarding, finish it before you go on:

```php
$account = $client->accounts->create(['type' => 'express', 'country' => 'GB']);

$stripe->connectedAccount($account->id)->finishesOnboarding(); // [!code ++]

$client->accounts->createLoginLink($account->id);
```

When your application fills in everything itself, `charges_enabled` is true a minute later. Call `timePasses('1 minute')` first. See [Onboarding](/guide/connect#onboarding).

### Cards from India

**Likelihood of impact: medium**

`pm_card_in` follows India's rules. A payment waits for the customer, and a subscription begins as `incomplete`:

```php
$payment = $client->paymentIntents->create([
    'amount' => 2000,
    'currency' => 'gbp',
    'payment_method' => 'pm_card_in',
    'confirm' => true,
    'return_url' => 'https://shop.example/thanks',
]);

$stripe->browser($payment->id)->completesAuthentication(); // [!code ++]
```

[Cards from India](/guide/saved-cards#cards-from-india) explains what happens to renewals.

### Lists leave out customers with a test clock

**Likelihood of impact: medium**

As at Stripe, a list of subscriptions, invoices and the like leaves out what belongs to a customer with a [test clock](/guide/subscriptions#test-clocks). Filter by the customer or by the clock to get it:

```php
$client->subscriptions->all(); // [!code --]
$client->subscriptions->all(['test_clock' => $clock->id]); // [!code ++]
```

### PayTo needs a test PayID

**Likelihood of impact: medium**

A payment by PayTo needs the name of the customer, and one of Stripe's test PayIDs or accounts. Any other is refused:

```php
$client->paymentIntents->create([
    'amount' => 2000,
    'currency' => 'aud',
    'allowed_payment_method_types' => ['payto'],
    'payment_method_data' => [
        'type' => 'payto',
        'payto' => ['pay_id' => 'ada@example.com'], // [!code --]
        'payto' => ['pay_id' => 'ada+succeed@example.com'], // [!code ++]
        'billing_details' => ['name' => 'Ada Lovelace'],
    ],
    'confirm' => true,
]);
```

See [PayTo](/guide/payment-methods#payto).

### Purchases and disputes in Issuing

**Likelihood of impact: medium**

A purchase that a spending control stops has the reason `authorization_controls`. It was `spending_controls`.

A dispute needs a reason in its evidence from the start:

```php
$client->issuing->disputes->create([
    'transaction' => $transaction->id,
    'evidence' => ['reason' => 'fraudulent'], // [!code ++]
]);
```

### Outbound payments in Treasury

**Likelihood of impact: medium**

The test bank account `pm_usBankAccount` needs a `customer`:

```php
$client->treasury->outboundPayments->create([
    'financial_account' => $account->id,
    'amount' => 1000,
    'currency' => 'usd',
    'customer' => $customer->id, // [!code ++]
    'destination_payment_method' => 'pm_usBankAccount',
]);
```

Test money also moves within seconds and not days, as in Stripe's test mode.

### Card tokens for customers

**Likelihood of impact: low**

`source=tok_visa` on a customer stopped the test before. Now it gets the error that Stripe gives to newer accounts. If your account still saves cards from tokens, say so:

```php
$stripe->acceptsCardTokens(); // [!code ++]

$client->customers->create(['source' => 'tok_visa']);
```

### Statement descriptors

**Likelihood of impact: low**

A statement descriptor that Stripe refuses is refused, such as an empty one. Leave the parameter out when you have no text for it.

### Everything else in 0.15

**Likelihood of impact: low**

The rest concerns details that few tests read, such as error codes of single payment methods or the settings of Checkout. The changelog lists [every answer that is different](/reference/changelog#v0-15-0), by area.
