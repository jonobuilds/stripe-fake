---
description: Test direct debits, Klarna, iDEAL, PayPal and other payment methods that open a page, and bank transfers.
---

# Other payment methods

## Introduction

Besides cards, the fake supports three kinds of payment:

| Kind | Payment methods | How a payment goes |
| --- | --- | --- |
| [Direct debits](#direct-debits) | `bacs_debit`, `sepa_debit`, `us_bank_account` | It is `processing` for days, then it succeeds or fails. |
| [Methods that open a page](#klarna-ideal-and-others-that-open-a-page) | `klarna`, `ideal`, `paypal` and seven others | It waits at `requires_action` until the customer comes back. |
| [Bank transfers](#bank-transfers) | `customer_balance` | It waits until the customer sends the money. |

For any other method, plan a payment that takes days with [`nextConfirmation()->staysProcessing()`](/guide/payments#payments-that-take-days).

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

Stripe can ask a customer to confirm two small amounts before it debits a US bank account. The test account `pm_usBankAccount_failMicrodeposits` does this. Confirm them through stripe-php, by the amounts or by the code on the bank statement:

```php
$client->paymentIntents->verifyMicrodeposits($payment->id, ['amounts' => [32, 45]]);
$client->paymentIntents->verifyMicrodeposits($payment->id, ['descriptor_code' => 'SM11AA']); // or this
```

The payment is then `processing`, and you finish it with `lastPayment()->settles()`. An account that waits for microdeposits has to be verified before it can be attached to a customer or pay an invoice.

## Klarna, iDEAL and others that open a page

These methods send the customer to a page of the provider: `amazon_pay`, `bancontact`, `eps`, `ideal`, `klarna`, `p24`, `pay_by_bank`, `paypal`, `revolut_pay` and `twint`.

The payment waits with the status `requires_action`, and `next_action` has the address of the page:

```php
$payment = $client->paymentIntents->create([
    'amount' => 2000,
    'currency' => 'gbp',
    'payment_method_data' => ['type' => 'klarna'],
    'allowed_payment_method_types' => ['klarna'],
    'confirm' => true,
    'return_url' => 'https://shop.example/thanks',
]);

$payment->status; // requires_action
```

Then act for the customer on that page:

```php
$stripe->browser($payment->id)->completesAuthentication(); // they approve the payment
$stripe->browser($payment->id)->failsAuthentication();     // or they don't
```

When a page of your own application confirms the payment, one call does all of it:

```php
$stripe->browser($payment->id)->pays('klarna');
```

## Bank transfers

A payment with `customer_balance` waits for the customer to send the money. Make the transfer with Stripe's own test helper:

```php
$client->testHelpers->customers->fundCashBalance($customer->id, [
    'amount' => 2000,
    'currency' => 'gbp',
]);
```

Stripe uses the money for the payment that waits. When the customer's `reconciliation_mode` is `manual`, it is kept until your code calls `paymentIntents->applyCustomerBalance()`.

There are three limits:

- Bank transfers do not pay invoices or subscriptions in the fake.
- They cannot be refunded.
- When a cancelled payment gives money back and several payments wait for it, the fake does not choose one. The test stops.
