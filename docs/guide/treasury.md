---
description: Test Stripe Treasury, with financial accounts that hold money, pay other people and receive transfers.
---

# Financial accounts

## Introduction <Badge type="info" text="Since 0.12.0" />

With [Stripe Treasury](https://docs.stripe.com/treasury), your application opens financial accounts that hold money and move it to and from banks in the US. The fake needs hardly any methods of its own for this. You use stripe-php, and Stripe's test helpers decide what the bank does:

```php
$payment = $client->treasury->outboundPayments->create([
    'financial_account' => $account->id,
    'amount' => 2000,
    'currency' => 'usd',
    'customer' => $customer->id,
    'destination_payment_method' => 'pm_usBankAccount',
]);

$client->testHelpers->treasury->outboundPayments->post($payment->id);
```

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
| `returnOutboundPayment()`, `returnOutboundTransfer()` | `returned` | comes back, once it was posted |

Each step sends its event, such as `treasury.outbound_payment.posted`, and adds to the transactions of the account.

To send money to another financial account, name it in `destination_payment_method_data`. Use an outbound transfer for an account of the same owner and an outbound payment for one of somebody else, because Stripe refuses the other way round.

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

The balance does not change until the transfer succeeds:

```php
$client->testHelpers->treasury->inboundTransfers->succeed($transfer->id); // or fail() or returnInboundTransfer()
```

A bank account of your own needs no customer. Save it with `attach_to_self`, and it can be used again and again.

## Giving money back

A `creditReversal` gives back what others sent by ACH, and a `debitReversal` takes back what others took. Both are possible for 36 hours. They finish a few seconds later, so let [time pass](/guide/time):

```php
$client->treasury->creditReversals->create(['received_credit' => $credit->id]);

$stripe->timePasses('10 seconds');
```

## Payouts and top-ups <Badge type="info" text="Since 0.14.0" />

The `banksWith` method makes a financial account the bank account of your Stripe account, which Stripe only has in the Dashboard. Payouts arrive there as a received credit, and top-ups leave it as a received debit:

```php
$stripe->banksWith($account->id);

$payout = $client->payouts->create(['amount' => 500, 'currency' => 'usd']);
$stripe->payout($payout->id)->arrives();
```

When a payout is reversed, the money leaves the financial account again as a received debit.

For a connected account, create an external account with the account number of its financial account. An [issued card](/guide/issuing) with a `financial_account` spends from it too.

## Restrictions <Badge type="info" text="Since 0.14.0" />

With `platform_restrictions`, your application stops money that comes in or goes out. The features that need it become `restricted`, and requests that use them are refused:

```php
$client->treasury->financialAccounts->update($account->id, [
    'platform_restrictions' => ['outbound_flows' => 'restricted'],
]);
```

Money that others send by ACH fails with `account_frozen`, and an outbound payment to such an account comes back. A wire still arrives, because nobody can refuse one.

### Accounts that were closed <Badge type="info" text="Since 0.14.0" />

An account has to be empty before you close it. If any money moved in the last 75 days, Stripe also wants to know with `forwarding_settings` where later money goes. Its issued cards are cancelled:

```php
$client->treasury->financialAccounts->close($account->id, [
    'forwarding_settings' => ['type' => 'financial_account', 'financial_account' => $other->id],
]);
```

Payouts and transfers for a closed account then go to the other account. Without the settings they fail with `account_closed`, and so does the money of Stripe's test helpers in any case.

## Letting time pass

Without a test helper, the bank account decides when [time passes](/guide/time). `pm_usBankAccount` succeeds, and [Stripe's other test accounts](https://docs.stripe.com/treasury/account-management/working-with-bankaccounts#test-bank-accounts) fail or return the money:

```php
$stripe->timePasses('10 seconds');
```

As in Stripe's test mode, that takes a few seconds and not days. Use `pm_usBankAccount_processing` for a payment that waits until a test helper decides.

## What is not supported

- ACH on the same day. It is a private preview, and Stripe refuses its parameters without access.
- What forwarded money looks like in its objects. The documentation does not say, and Stripe's test helpers do not forward any.
- The older names of the events, such as `outbound_payment.posted` without `treasury.` in front. Stripe sends them as well, and does not document them.
