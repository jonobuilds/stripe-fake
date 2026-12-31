---
description: Let days, months or a whole year go by in a test, so that renewals, retries, trials and expiries happen as they do at Stripe.
---

# Passing time

## Introduction <Badge type="info" text="Since 0.12.0" />

Stripe does a lot when nobody asks it to. It renews subscriptions, tries failed payments again, ends trials and lets Checkout pages expire. The `timePasses` method lets that time go by:

```php
$stripe->timePasses('32 days');

expect($stripe)->toHaveCapturedTimes(2); // the first payment, and the renewal
```

Everything that is due happens in order, each at its own time, with the events that Stripe would send. Objects that your code makes afterwards are 32 days younger.

::: tip Go a little past the renewal
Stripe charges the card an hour after a period ends. After exactly `'1 month'` the subscription has renewed, but its invoice is still a draft.
:::

Without this, no time passes in the fake and nothing happens by itself. To choose what happens to a single subscription, use the [`subscription` method](/guide/subscriptions#moving-through-time) instead.

## Letting time pass

Give a number and a unit: `seconds`, `minutes`, `hours`, `days`, `weeks`, `months` or `years`.

```php
$stripe->timePasses('2 hours');
$stripe->timePasses('31 days');
$stripe->timePasses('1 year');
```

The card of the customer decides how each renewal goes. To see one fail, give them a card that declines:

```php
$card = $client->paymentMethods->attach('pm_card_chargeCustomerFail', ['customer' => $customer->id]);
$client->customers->update($customer->id, [
    'invoice_settings' => ['default_payment_method' => $card->id],
]);

$stripe->timePasses('32 days');

$client->subscriptions->retrieve($subscription->id)->status; // past_due
```

### The clock of your test

With `timePasses`, only the fake moves on. The clock of your application stays where it is. When your code compares dates, let the fake follow that clock instead, and move it as you always do. In Laravel, with [`timeFollows`](/reference/api/later#time-follows) <Badge type="info" text="Since 0.14.0" />:

```php
$stripe->timeFollows(now(...));

$this->travel(31)->days(); // Stripe does everything that is due by then
```

The fake catches up at the next request, and when you look at its events or money.

### A test on a fixed day <Badge type="info" text="Since 0.14.0" /> {#a-fixed-day}

Use the `timeStartsAt` method for a test that depends on the date, such as a subscription that begins on the last day of a month. Call it before anything else:

```php
$stripe->timeStartsAt('2027-01-31 09:00');
```

Webhooks that you sign with `signedWith` still carry the real time, so your application accepts them.

## What happens by itself

| What | When |
| --- | --- |
| A subscription renews, or ends if it was set to | at the end of its period. The card is charged an hour later |
| `invoice.upcoming` | seven days before a renewal, or before a schedule's next phase if that starts a new period. You can [change that](/reference/api/subscriptions#announces-renewals) |
| A trial ends | on its day. `customer.subscription.trial_will_end` comes three days before |
| A failed renewal is tried again | every 42 hours, eight times. You can [change that](#how-often-a-payment-is-retried) |
| A subscription that was never paid expires | after 23 hours |
| A schedule starts, and its phases end | on their dates |
| An invoice with `auto_advance` is collected | an hour after it was made |
| A subscription with an unpaid invoice that was sent is `past_due` | on the due date |
| A Checkout Session expires | at its `expires_at`, normally after 24 hours |
| A payment that is on hold is cancelled, or ends with the part that was captured | after seven days |
| A refund of a card gets its reference number, and a pending refund succeeds or fails | after seconds or minutes, as in Stripe test mode. A refund that waits for money in your balance fails after 45 days |
| Stripe pays out by itself, if you call [`paysOutAutomatically`](/guide/balance#payouts) | on the days of the payout schedule |
| [Global Payouts](/guide/global-payouts) start, are reviewed and arrive, fail or come back, as their test account says | an instant payout after a minute, any other after a day. A planned one starts at 09:00 on its day |
| The local server sends a failed webhook again | after half an hour, one hour and two hours |
| An idempotency key is forgotten, so the same request does its work again | 24 hours after it was first used. Stripe keeps a key for at least that long |
| A quote is cancelled, and a [shared payment token](/guide/shared-payments) expires | at its `expires_at` |
| A direct debit is paid or fails, as its [test account](/guide/payment-methods#direct-debits) says | after five days |
| A dispute without an answer is lost | after its deadline |
| A purchase with an [issued card](/guide/issuing) that nobody captured expires | after seven days |
| A [financial report](/guide/reports) is ready | after a minute |
| Transfers of [Treasury](/guide/treasury) arrive or fail, as their test account says | after two days by ACH, an hour by wire |
| A payment with `automatic_async` gets its balance transaction, with a `charge.updated` event | after a minute |
| A transfer into a [financial account](/guide/global-payouts) arrives or fails, as its test account says | after five days |
| A claimable sandbox that nobody claims expires | after 60 days, with a reminder seven days before |
| Money becomes available, and payouts and top-ups arrive | on the date that they show |

Whatever a customer or a bank decides is still up to your test, such as authenticating a payment. Customers with a [test clock](/guide/subscriptions#test-clocks) follow that clock only.

### How often a payment is retried

Stripe retries a failed payment of a subscription up to eight times within two weeks, and chooses the times itself. The fake spreads the retries evenly. If your account has another policy, say how many retries it makes and within how many days:

```php
$stripe->retriesPayments(4, withinDays: 7);
```

If your account has a custom retry schedule, give the days between one attempt and the next:

```php
$stripe->retriesPaymentsAfter(3, 5, 7); // 3, 8 and 15 days after the renewal
```

When invoices of several periods are unpaid, each one is retried on its own days.

After a hard decline, such as `lost_card`, Stripe does not charge the same card again. The retries are counted, and the next one after the customer has another card charges that one.

### After the last retry

When every retry has failed, the settings of your Stripe account decide what becomes of the subscription. The fake cancels it. If your account does something else, say so:

```php
$stripe->afterLastRetry('unpaid'); // or 'past_due'
```

This also applies to test clocks, which otherwise stop the test at that point.

## What Stripe does in the background <Badge type="info" text="Since 0.14.0" /> {#what-stripe-does-in-the-background}

The fake is up to date at once. Stripe is not always: [new data can be searched](https://docs.stripe.com/search#data-freshness) up to a minute later. To find out whether your application can handle that, call `hasDelays`:

```php
$stripe->hasDelays();

$client->customers->search(['query' => "email:'sam@example.com'"]); // does not find a new customer yet

$stripe->timePasses('1 minute');
```

Until that time has passed:

- a search does not find what is new, and finds what has changed by its old values
- the summaries of a [meter](/guide/usage-billing) and the preview of an invoice lack the newest usage
- a payment with [`automatic_async`](https://docs.stripe.com/payments/payment-intents/asynchronous-capture) has no `transfer` and no `application_fee` on its charge. The `charge.updated` event brings them

## Time that runs

With `timeRuns`, time passes without another call. Give it the number of seconds that pass in one real second:

```php
$stripe->timeRuns();      // as at Stripe
$stripe->timeRuns(86400); // a day every second

$stripe->timeStops();     // nothing happens by itself any more
```

This is meant for the [local server](/guide/local-server#letting-time-run), where your application keeps running and receives the webhooks. In a PHP test nothing runs in the background, so the fake catches up at the next request, or when you look at its events or money. Use `timePasses` there, which gives the same result every time.
