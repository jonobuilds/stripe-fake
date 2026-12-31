---
description: Pay other people from a financial account, and test payouts that are sent, fail or come back.
---

# Global Payouts

## Introduction

Global Payouts send money from a financial account to people who need no Stripe Dashboard. They are part of Stripe's v2 API, and need stripe-php 22.1 or later.

A test has four steps: open a financial account, create a recipient, add their bank account, then send the money.

## Sending a payout

At Stripe you open a financial account in the Dashboard. In a test, the `hasFinancialAccount` method opens one with the balance that you give it, and returns its ID:

```php
$from = $stripe->hasFinancialAccount(['usd' => 50000]);
```

Next, create the recipient. Stripe checks people in the US first, so finish their onboarding:

```php
$recipient = $client->v2->core->accounts->create([
    'contact_email' => 'jenny@example.com',
    'identity' => [
        'country' => 'us',
        'entity_type' => 'individual',
        'individual' => [
            'given_name' => 'Jenny',
            'surname' => 'Rosen',
            'address' => [
                'country' => 'us',
                'line1' => '27 Fredrick Ave',
                'city' => 'Brothers',
                'state' => 'OR',
                'postal_code' => '97712',
            ],
        ],
    ],
    'configuration' => [
        'recipient' => ['capabilities' => ['bank_accounts' => ['ach' => ['requested' => true]]]],
    ],
]);

$stripe->connectedAccount($recipient->id)->finishesOnboarding();
```

Then add the bank account that the money goes to:

```php
$setup = $client->v2->moneyManagement->outboundSetupIntents->create([
    'payout_method_data' => [
        'type' => 'bank_account',
        'bank_account' => [
            'country' => 'US',
            'currency' => 'usd',
            'account_number' => '000123456789',
            'routing_number' => '110000000',
        ],
    ],
], ['stripe_context' => $recipient->id]);
```

Now your code can create the payout intent:

```php
$payout = $client->v2->moneyManagement->payoutIntents->create([
    'amount' => ['value' => 1000, 'currency' => 'usd'],
    'from' => ['financial_account' => $from, 'currency' => 'usd'],
    'to' => [
        'recipient' => $recipient->id,
        'payout_method' => $setup->payout_method->id,
        'currency' => 'usd',
    ],
]);
```

## Following the payout

The `payoutIntent` method says what Stripe and the bank do with it:

```php
$stripe->payoutIntent($payout->id)->starts();     // processing. The money leaves the available balance
$stripe->payoutIntent($payout->id)->posts();      // posted
$stripe->payoutIntent($payout->id)->isReturned(); // the bank sends it back, and the payout requires action

$stripe->lastEvent('v2.money_management.payout_intent.requires_action');
```

To test a payout that never leaves, call `fails` instead of `posts`.

A payout in pounds from an account in Great Britain needs a check of the recipient's name first. Stripe's test numbers for that check work.

### Letting time pass <Badge type="info" text="Since 0.14.0" /> {#letting-time-pass}

[`timePasses`](/guide/time) does the same by itself, as [Stripe's test accounts](https://docs.stripe.com/global-payouts/testing) say. A payout to `000123456789` arrives, one to `000111111113` comes back, and one to `006923456784` is reviewed for a day first:

```php
$stripe->timePasses('2 days');

$client->v2->moneyManagement->payoutIntents->retrieve($payout->id)->status; // posted
```

A payout with `schedule_options` starts at nine in the morning on its day.

## Paying people in other countries <Badge type="info" text="Since 0.14.0" /> {#other-countries}

A payout can go to 112 countries. Use the test account that Stripe has for each of them, such as this one in Germany:

```php
'bank_account' => [
    'country' => 'DE',
    'currency' => 'eur',
    'account_number' => 'DE89370400440532013000',
],
```

To find out which fields a country needs, your application can ask `/v2/money_management/payout_methods_bank_account_spec`. <Badge type="info" text="Since 0.15.0" />

The recipient needs the capability `bank_accounts.local`, or `bank_accounts.swift` for a country that Stripe reaches by wire.

Stripe's exchange rates change all the time, so give the one for your test:

```php
$stripe->hasExchangeRate('usd', 'eur', '0.9200');
```

The payout intent then shows it in `fx_quote` for five minutes, and what the recipient gets in `to.credited`. A payout from Great Britain to another country waits until your application confirms it.

## Fees and arrival <Badge type="info" text="Since 0.14.0" /> {#fees-and-arrival}

An outbound payment has an `expected_arrival_date`, until it fails. Stripe's fees depend on your contract, so give those that your test needs:

```php
$stripe->hasPayoutFee(150);
$stripe->hasPayoutFee(300, 'usd', 'cross_border_fee');
```

A payout intent shows those that fit in `estimated_fees`.

## Outbound payments and inbound transfers

If your code creates outbound payments itself, use `outboundPayment`. For money that comes into the financial account, use `inboundTransfer`:

```php
$stripe->outboundPayment($outboundPayment->id)->posts(); // or isReviewed(), fails() or isReturned()
$stripe->inboundTransfer($transfer->id)->succeeds();     // or fails() or isReturned()
```

An inbound transfer also arrives by itself, five days later, when [time passes](/guide/time).

## Product catalogue files <Badge type="info" text="Since 0.15.0" /> {#product-catalogue-files}

Stripe takes products, prices, stock and promotions for AI agents as [files with comma-separated values](https://docs.stripe.com/agentic-commerce/product-catalog). Your code creates an import and uploads the file to the address that Stripe gives. Your test hands the same file to the fake:

```php
$stripe->catalogueImport($import->id)->uploads($csv);
```

The fake reads each row as Stripe does. A good file makes the import `succeeded`. When some rows are wrong, it is `succeeded_with_errors`, with the same messages as at Stripe:

```php
$errors = $stripe->catalogueImport($import->id)->errorFile();
// row,stripe_error_message,id,price
// 3,"price: price must be 'amount CCC', e.g. '15.00 USD'",mug,12
```

To see which products your files left behind, use `catalogueProducts`:

```php
expect($stripe->catalogueProducts()['mug']['price'])->toBe('12.00 USD');
```

With the [local server](/guide/local-server), your code uploads the file and downloads the errors itself, because the addresses in the answers lead to the server.

Two things are different from Stripe. An import ends at once, where Stripe takes a minute or so. In the file with errors, the columns keep the order of your file.

## Other v2 endpoints

The fake also covers claimable sandboxes and account signals:

```php
$stripe->claimableSandbox($sandbox->id)->isClaimed();
$stripe->claimableSandbox($sandbox->id)->finishesOnboarding();
$stripe->claimableSandbox($sandbox->id)->installsApp();

$stripe->accountEvaluation($evaluation->id)->finds('user_multi_accounting', 'highest', score: 85);
$stripe->hasAccountSignal($account->id, 'fraudulent_merchant', 'elevated');
```

The [API reference](/reference/api/v2) describes each of them.
