---
description: Test Stripe Treasury, with financial accounts that hold money, pay other people and receive transfers.
---

# Financial accounts

## Introduction <Badge type="info" text="Since 0.12.0" />

With [Stripe Treasury](https://docs.stripe.com/treasury), your application opens financial accounts that hold money and move it to and from banks in the US. The fake needs no methods of its own for this. You use stripe-php, and Stripe's test helpers decide what the bank does:

```php
$payment = $client->treasury->outboundPayments->create([
    'financial_account' => $account->id,
    'amount' => 2000,
    'currency' => 'usd',
    'destination_payment_method' => 'pm_usBankAccount',
]);

$client->testHelpers->treasury->outboundPayments->post($payment->id);
```

::: warning Not compared with Stripe
Treasury follows Stripe's documentation only. The account used for comparing the fake with Stripe does not have it.
:::

This page is about `/v1/treasury`. For the newer accounts below `/v2`, see [Paying other people](/guide/global-payouts).

## Opening an account

Ask for the features that you need. They are pending in the answer, and active the next time that you look:

```php
$account = $client->treasury->financialAccounts->create([
    'supported_currencies' => ['usd'],
    'features' => [
        'financial_addresses' => ['aba' => ['requested' => true]],
        'outbound_payments' => ['ach' => ['requested' => true]],
        'inbound_transfers' => ['ach' => ['requested' => true]],
    ],
]);
```

A new account is empty. Let someone send money to it:

```php
$client->testHelpers->treasury->receivedCredits->create([
    'financial_account' => $account->id,
    'amount' => 5000,
    'currency' => 'usd',
    'network' => 'ach',
]);

$client->treasury->financialAccounts->retrieve($account->id)->balance->cash->usd; // 5000
```

## Paying from an account

Outbound payments go to other people, and outbound transfers to an account of your own. Both begin as `processing`, and the money leaves `balance.cash` at once. Then choose what the bank does:

| Test helper | Status | Money |
| --- | --- | --- |
| `post()` | `posted` | has arrived |
| `fail()` | `failed` | comes back |
| `returnOutboundPayment()`, `returnOutboundTransfer()` | `returned` | comes back, also after it was posted |

Each step sends its event, such as `treasury.outbound_payment.posted`, and adds to the transactions of the account.

## Moving money in

An inbound transfer takes money from a bank account. Save the account with a SetupIntent first, and say with `flow_directions` that money will come from it:

```php
$setup = $client->setupIntents->create([
    'customer' => $customer->id,
    'allowed_payment_method_types' => ['us_bank_account'],
    'flow_directions' => ['inbound'],
    'payment_method' => 'pm_usBankAccount_success',
    'confirm' => true,
    'mandate_data' => ['customer_acceptance' => ['type' => 'offline']],
]);

$transfer = $client->treasury->inboundTransfers->create([
    'financial_account' => $account->id,
    'amount' => 1000,
    'currency' => 'usd',
    'origin_payment_method' => $setup->payment_method,
]);
```

The money is in `balance.inbound_pending` until the transfer succeeds:

```php
$client->testHelpers->treasury->inboundTransfers->succeed($transfer->id); // or fail() or returnInboundTransfer()
```

## Letting time pass

Without a test helper, the bank account decides when [time passes](/guide/time). `pm_usBankAccount` succeeds, and [Stripe's other test accounts](https://docs.stripe.com/treasury/account-management/working-with-bankaccounts#test-bank-accounts) fail or return the money:

```php
$stripe->timePasses('5 days');
```

ACH takes two days in the fake, a wire an hour, and a payment to another financial account no time at all.

## What is not supported

- `attach_to_self` when you save a bank account, `forwarding_settings`, `platform_restrictions` and the order of a list with `order_by`.
- Payouts and top-ups that use a financial account, and [issued cards](/guide/issuing) that spend from it.
- Stripe's own wording of errors, which the documentation does not give.
