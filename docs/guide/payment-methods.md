---
description: Test direct debits, Klarna, iDEAL, PayPal and other payment methods that open a page, and bank transfers.
---

# Other payment methods

## Introduction

Besides cards, the fake supports three kinds of payment:

| Kind | Payment methods | How a payment goes |
| --- | --- | --- |
| [Direct debits](#direct-debits) | `bacs_debit`, `sepa_debit`, `us_bank_account`, `acss_debit`, `au_becs_debit`, `nz_bank_account` | It is `processing` for days, then it succeeds or fails. |
| [Methods that open a page](#klarna-ideal-and-others-that-open-a-page) | `klarna`, `paypal`, `link`, `cashapp`, `ideal`, `alipay` and [more than 40 others](#all-the-types) | It waits at `requires_action` until the customer comes back. |
| [Bank transfers](#bank-transfers) | `customer_balance` | It waits until the customer sends the money. |

::: info Older versions of stripe-php
The examples use `allowed_payment_method_types`, the name since API version 2026-09-30.endive (stripe-php 22). Before that it is `payment_method_types`.
:::

## Direct debits

Pay with one of [Stripe's test accounts](https://docs.stripe.com/payments/bacs-debit/accept-a-payment#test-integration), such as `pm_bacsDebit_success`, `pm_sepaDebit_success_de` or `pm_usBankAccount_success`. The payment is `processing` at once:

```php
$payment = $client->paymentIntents->create([
    'amount' => 2000,
    'currency' => 'gbp',
    'payment_method' => 'pm_bacsDebit_success',
    'allowed_payment_method_types' => ['bacs_debit'],
    'confirm' => true,
]);

$payment->status; // processing
```

The money arrives days later. Say when that happens, or [let some days pass](/guide/time):

```php
$stripe->lastPayment()->settles();
```

To test a debit that fails, call `failsToSettle` instead. The reason is that of the test account, such as `pm_bacsDebit_insufficientFunds`:

```php
$stripe->lastPayment()->failsToSettle();
```

When several payments are on their way, name the one you mean with `lastPayment($payment->id)`.

### Account numbers <Badge type="info" text="Since 0.14.0" /> {#account-numbers}

Your code can also send an account number or an IBAN, as in `payment_method_data`. The fake takes those of [Stripe's test accounts](https://docs.stripe.com/testing#non-card-payments), and does with them what Stripe does:

```php
$account = $client->paymentMethods->create([
    'type' => 'sepa_debit',
    'sepa_debit' => ['iban' => 'DE89370400440532013000'],
    'billing_details' => ['name' => 'Sam Example', 'email' => 'sam@example.com'],
]);
```

Any other number fails the test, so that no real account ends up in one. An account in the United States or Canada has to be [verified](#microdeposits) first.

### Canada, Australia and New Zealand <Badge type="info" text="Since 0.13.0" /> {#canada-australia-and-new-zealand}

The test accounts of `acss_debit`, `au_becs_debit` and `nz_bank_account` work in the same way, such as `pm_acssDebit_success` and `pm_auBecsDebit_success`.

In Canada the customer agrees to a mandate first. Send it with the payment, as you do to Stripe:

```php
$payment = $client->paymentIntents->create([
    'amount' => 2000,
    'currency' => 'cad',
    'payment_method' => 'pm_acssDebit_success',
    'allowed_payment_method_types' => ['acss_debit'],
    'payment_method_options' => ['acss_debit' => ['mandate_options' => [
        'payment_schedule' => 'sporadic',
        'transaction_type' => 'personal',
    ]]],
    'mandate_data' => ['customer_acceptance' => [
        'type' => 'online',
        'online' => ['ip_address' => '127.0.0.1', 'user_agent' => 'Browser'],
    ]],
    'confirm' => true,
]);
```

An invoice needs the ID of the mandate. Send it as `mandate` when your code pays the invoice.

A subscription needs a first payment that the customer confirms, and is `incomplete` until then. Save the account for it with `default_for`:

```php
$setup = $client->setupIntents->create([
    'customer' => $customer->id,
    'payment_method' => 'pm_acssDebit_success',
    'allowed_payment_method_types' => ['acss_debit'],
    'payment_method_options' => ['acss_debit' => ['currency' => 'cad', 'mandate_options' => [
        'default_for' => ['invoice', 'subscription'],
        'transaction_type' => 'personal',
    ]]],
    'mandate_data' => $mandate,
    'confirm' => true,
]);

$client->paymentIntents->confirm($firstPayment, [
    'payment_method' => $setup->payment_method,
    'mandate' => $setup->mandate,
]);
```

The subscription then renews by itself. <Badge type="info" text="Since 0.14.0" />

### Direct debits in the browser

A customer can also pay from a bank account, or save one, in their browser:

```php
$stripe->browser($payment->id)->staysProcessing('pm_bacsDebit_success');
$stripe->browserSetup($setup->id)->savesBankAccount('pm_bacsDebit_success');
```

To save an account for Bacs, use the second of these or [Checkout](/guide/checkout). Only a page of Stripe can ask the customer for the mandate, so your server cannot do it.

### Subscriptions paid by direct debit

Direct debits pay invoices and subscriptions too. A subscription is `active` while its first payment is on its way, and its invoice is `open`. If the money does not come, it is `past_due`:

```php
$client->customers->update($customer->id, [
    'invoice_settings' => ['default_payment_method' => $account->id],
]);

$subscription = $client->subscriptions->create([
    'customer' => $customer->id,
    'items' => [['price' => $price->id]],
]);

$subscription->status; // active

$stripe->lastPayment()->failsToSettle(); // past_due, and Stripe sends invoice.payment_failed
```

### Microdeposits

Stripe can ask a customer to confirm two small amounts before it debits a bank account in the United States or Canada. The test account `pm_usBankAccount_failMicrodeposits` does this. Confirm them through stripe-php, by the amounts or by the code on the bank statement:

```php
$client->paymentIntents->verifyMicrodeposits($payment->id, ['amounts' => [32, 45]]);
$client->paymentIntents->verifyMicrodeposits($payment->id, ['descriptor_code' => 'SM11AA']); // or this
```

In Canada there are only amounts, and the customer has three attempts. On the [local server](/guide/local-server#pages-in-a-browser) <Badge type="info" text="Since 0.14.0" /> the customer can type them on the page at `hosted_verification_url`. The payment is then `processing`, and you finish it with `lastPayment()->settles()`. An account that waits for microdeposits has to be verified before it can be attached to a customer or pay an invoice.

## Klarna, iDEAL and others that open a page

These methods send the customer to a page or an app of the provider, or give them a code to pay with.

The payment waits with the status `requires_action`, and `next_action` says where the customer goes:

```php
$payment = $client->paymentIntents->create([
    'amount' => 2000,
    'currency' => 'gbp',
    'payment_method_data' => ['type' => 'klarna'],
    'allowed_payment_method_types' => ['klarna'],
    'confirm' => true,
    'return_url' => 'https://shop.example/thanks',
]);

$payment->status;            // requires_action
$payment->next_action->type; // redirect_to_url
```

Then act for the customer:

```php
$stripe->browser($payment->id)->completesAuthentication(); // they approve the payment
$stripe->browser($payment->id)->failsAuthentication();     // or they don't
```

When a page of your own application confirms the payment, one call does all of it:

```php
$stripe->browser($payment->id)->pays('klarna');
```

Link is only for such a page or [Checkout](/guide/checkout), because Stripe does not let a server choose it.

### All the types

| Where the customer goes | Types |
| --- | --- |
| A page or an app | `affirm`, `afterpay_clearpay`, `alipay`, `alma`, `amazon_pay`, `bancontact`, `billie`, `cashapp`, `crypto`, `eps`, `fpx`, `grabpay`, `ideal`, `kakao_pay`, `klarna`, `kr_card`, `link`, `mobilepay`, `naver_pay`, `p24`, `pay_by_bank`, `payco`, `paypal`, `paypay`, `revolut_pay`, `samsung_pay`, `satispay`, `scalapay`, `sequra`, `sunbit`, `twint`, `wero`, `zip` |
| A code to scan or to type | `blik`, `paynow`, `pix`, `promptpay`, `swish`, `upi`, `wechat_pay` |
| Their phone or bank, without a page | `bizum`, `mb_way`, `payto` |
| A voucher to pay later | `boleto`, `konbini`, `multibanco`, `oxxo` |

Before 0.13.0 only `amazon_pay`, `bancontact`, `eps`, `ideal`, `klarna`, `p24`, `pay_by_bank`, `paypal`, `revolut_pay` and `twint` work.

The fake checks what Stripe checks: the currency, the details of the customer that a type needs, such as the `email` for Multibanco, and whether it takes `capture_method=manual`. It takes every type until the test [switches some off](/reference/api/setup#switches-off), as in your Dashboard:

```php
$stripe->switchesOff('klarna', 'affirm');
```

### Vouchers that are never paid

A voucher expires at the end of a day in its own country, five days later for OXXO and three for Boleto and Konbini. `payment_method_options[oxxo][expires_after_days]` changes that. [Let the time pass](/guide/time), or call `failsAuthentication`. The payment then goes back to `requires_payment_method`, with the code `payment_intent_payment_attempt_expired`:

```php
$stripe->timePasses('8 days');
```

Some methods have rules of their own, which the fake follows:

- Payments by `boleto` and `oxxo` cannot be refunded.
- A payment by `konbini` takes 120 to 300,000 JPY. Its voucher ends after 1 to 60 days, or at a time that `expires_at` names.
- A payment that waits for an OXXO voucher cannot be cancelled, and its amount cannot change.
- Of a payment by `affirm`, `kr_card` or `sunbit` on hold, only the whole amount can be captured.

## Saving PayPal, Klarna and others <Badge type="info" text="Since 0.13.0" /> {#saving-paypal-klarna-and-others}

Some of these methods can be saved and charged later without the customer: `amazon_pay`, `cashapp`, `kakao_pay`, `klarna`, `kr_card`, `link`, `naver_pay`, `paypal`, `revolut_pay`, `satispay` and `twint`. So can [`blik`, `pix` and `upi`](#blik-pix-and-upi), and `boleto`, `crypto` and `payto`. <Badge type="info" text="Since 0.14.0" />

Save one with a SetupIntent. The customer approves it on the page of the provider:

```php
$setup = $client->setupIntents->create([
    'customer' => $customer->id,
    'payment_method_data' => ['type' => 'paypal'],
    'allowed_payment_method_types' => ['paypal'],
    'mandate_data' => ['customer_acceptance' => ['type' => 'offline']],
    'confirm' => true,
    'return_url' => 'https://shop.example/account',
]);

$stripe->browserSetup($setup->id)->completesAuthentication();
```

When a page of your own application confirms the setup, use the `saves` method:

```php
$stripe->browserSetup($setup->id)->saves('paypal');
```

Then charge it, with `off_session`:

```php
$payment = $client->paymentIntents->create([
    'amount' => 2000,
    'currency' => 'gbp',
    'customer' => $customer->id,
    'payment_method' => $client->setupIntents->retrieve($setup->id)->payment_method,
    'allowed_payment_method_types' => ['paypal'],
    'off_session' => true,
    'confirm' => true,
]);

$payment->status; // succeeded
```

While the customer is there, some of them ask again:

| Saved method | A payment without `off_session` |
| --- | --- |
| `kakao_pay`, `kr_card`, `naver_pay`, `twint` | succeeds at once |
| `paypal` | succeeds at once, but needs `payment_method_options[paypal][risk_correlation_id]` |
| the others | waits at `requires_action` until the customer approves it |

To test a payment that the provider turns down, call [`nextConfirmation()->declines()`](/guide/payments#declined-cards) first.

You can also save one during a payment with `setup_future_usage`, or on a page of [Checkout](/guide/checkout). Stripe needs `mandate_data` in every request that saves one, except for Klarna. Klarna needs `payment_method_options[klarna][currency]` in a setup. Without them the fake answers with the same error as Stripe.

### Subscriptions by PayPal and others

A saved payment method pays invoices and subscriptions like a card. Make it the default, and the subscription renews with it:

```php
$client->customers->update($customer->id, [
    'invoice_settings' => ['default_payment_method' => $paypal->id],
]);

$subscription = $client->subscriptions->create([
    'customer' => $customer->id,
    'items' => [['price' => $price->id]],
]);

$stripe->subscription($subscription->id)->renews();
$stripe->subscription($subscription->id)->failsToRenew(); // or PayPal turns it down
```

If the customer never agreed to later payments, the subscription is `incomplete` instead, and its first payment waits for them. The first payment by `amazon_pay`, `revolut_pay` or `satispay` also waits for them, unless you create the subscription with `off_session`. Renewals do not wait.

### BLIK, Pix and UPI <Badge type="info" text="Since 0.14.0" /> {#blik-pix-and-upi}

These three have a mandate with a limit or an end, which your code sends as `mandate_options`, for example in `payment_method_options[pix]`. A later payment is not there at once. It is `processing` for a minute (BLIK), three days (Pix) or a day (UPI), so finish it like a direct debit:

```php
$stripe->lastPayment()->settles();
```

A subscription is `active` while that payment is on its way.

### PayTo <Badge type="info" text="Since 0.15.0" /> {#payto}

The PayID of the customer says what happens, as in Stripe test mode. Use one such as `ada+succeed@example.com`, `ada+decline@example.com`, `ada+expire@example.com` or `ada+insufficient_funds@example.com`. Any other is refused:

```php
$payment = $client->paymentIntents->create([
    'amount' => 2000,
    'currency' => 'aud',
    'allowed_payment_method_types' => ['payto'],
    'payment_method_data' => [
        'type' => 'payto',
        'payto' => ['pay_id' => 'ada+insufficient_funds@example.com'],
        'billing_details' => ['name' => 'Ada'],
    ],
    'confirm' => true,
]);

$stripe->browser($payment->id)->failsAuthentication();

$client->paymentIntents->retrieve($payment->id)->last_payment_error->code; // insufficient_funds
```

You still choose between `completesAuthentication` and `failsAuthentication`, and the PayID gives the error its code. Once the customer has answered, Stripe also sends `mandate.updated`.

A saved PayTo mandate has a limit, which is 25,000 AUD unless `mandate_options` names an `amount`. A later payment is `processing` for a minute, so finish it with `lastPayment()->settles()` or `failsToSettle()`. When a renewal takes more than the mandate allows, Stripe does not try it, and cancels the subscription.

With `ada+revoke@example.com` the customer agrees, and then ends the mandate at their bank. Let a minute pass to see what your code does then:

```php
$stripe->browserSetup($setup->id)->completesAuthentication();
$stripe->timePasses('1 minute'); // sends mandate.updated

$client->mandates->retrieve($setup->mandate)->status; // inactive
```

Stripe then refuses a payment without the customer, and a renewal ends the subscription.

### iDEAL and Bancontact

Stripe does not save these two themselves. It saves the bank account behind them, for direct debits by SEPA:

```php
$setup = $client->setupIntents->retrieve($setup->id, ['expand' => ['latest_attempt']]);

$setup->latest_attempt->payment_method_details->ideal->generated_sepa_debit; // pm_...
```

Stripe needs the customer's name and email address in `billing_details` to do so.

## Bank transfers

A payment with `customer_balance` waits for the customer to send the money. Make the transfer with Stripe's own test helper:

```php
$client->testHelpers->customers->fundCashBalance($customer->id, [
    'amount' => 2000,
    'currency' => 'gbp',
]);
```

Stripe uses the money for the payment that waits. When the customer's `reconciliation_mode` is `manual`, it is kept until your code calls `paymentIntents->applyCustomerBalance()`.

### Invoices and subscriptions by bank transfer <Badge type="info" text="Since 0.14.0" /> {#invoices-and-subscriptions-by-bank-transfer}

An invoice that you send can be paid by bank transfer, and so can the invoices of a subscription with `collection_method=send_invoice`:

```php
$subscription = $client->subscriptions->create([
    'customer' => $customer->id,
    'items' => [['price' => $price->id]],
    'collection_method' => 'send_invoice',
    'days_until_due' => 14,
    'payment_settings' => [
        'payment_method_types' => ['customer_balance'],
        'payment_method_options' => ['customer_balance' => [
            'funding_type' => 'bank_transfer',
            'bank_transfer' => ['type' => 'gb_bank_transfer'],
        ]],
    ],
]);
```

Stripe pays the invoice as soon as the customer has sent enough. A [refund](/guide/refunds#refunds-that-need-the-customer) asks the customer for a bank account.

### Several payments that wait <Badge type="info" text="Since 0.14.0" /> {#several-payments-that-wait}

One bank transfer can pay several invoices and payments of a customer. The fake chooses them [as Stripe does](https://docs.stripe.com/payments/customer-balance/reconciliation#automatic-cash-reconciliation):

1. The one that the `reference` of the transfer names.
2. The one that needs exactly this amount, or several that need it together. Invoices come first.
3. The invoices in the order in which they are due, if the money covers all of one, and then the payments from the oldest on. A payment can also take a part.

What is left stays in the balance of the customer.
