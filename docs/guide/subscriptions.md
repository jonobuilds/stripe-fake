---
description: Create subscriptions, change their plans, and test trials, renewals and failed payments without waiting.
---

# Subscriptions

## Introduction

A subscription takes its first payment, or starts a trial, just as it does at Stripe:

```php
$price = $client->prices->create([
    'currency' => 'gbp',
    'unit_amount' => 1500,
    'recurring' => ['interval' => 'month'],
    'product_data' => ['name' => 'Video plan'],
]);

$customer = $client->customers->create([
    'payment_method' => 'pm_card_visa',
    'invoice_settings' => ['default_payment_method' => 'pm_card_visa'],
]);

$subscription = $client->subscriptions->create([
    'customer' => $customer->id,
    'items' => [['price' => $price->id]],
]);

$subscription->status; // active

expect($stripe)->toHaveCaptured(1500, 'gbp');
```

No time passes in a test until you say so. To renew the subscription, end its trial or let a payment fail, use the [`subscription` method](#moving-through-time), or [let a month go by](/guide/time).

## The first payment

A plan with [`nextConfirmation`](/guide/payments), or a test card, decides how the first payment goes:

| First payment | Status | Invoice |
| --- | --- | --- |
| It succeeds. | `active` | `paid` |
| It is declined, or needs authentication. | `incomplete` | `open` |
| It is left to the customer, with `default_incomplete`. | `incomplete` | `open` |
| It fails, with `error_if_incomplete`. | none, because stripe-php throws a `CardException` | none |
| It is not due yet, because of a trial. | `trialing` | `paid`, with a total of 0 |

Note that a declined first payment is not an exception by default. Your code has to look at the status.

Invoice items that wait for the customer go on this first invoice, also during a trial. A subscription that starts from Checkout or a quote leaves them for its next invoice.

### Letting the customer pay

With `payment_behavior` set to `default_incomplete`, the customer makes the first payment in their browser:

```php
$subscription = $client->subscriptions->create([
    'customer' => $customer->id,
    'items' => [['price' => $price->id]],
    'payment_behavior' => 'default_incomplete',
    'expand' => ['latest_invoice.confirmation_secret'],
]);

$subscription->status; // incomplete
```

The ID of the payment is the part of `client_secret` before `_secret_`. Pass it to `browser` to pay:

```php
$secret = $subscription->latest_invoice->confirmation_secret->client_secret;
[$paymentId] = explode('_secret_', $secret);

$stripe->browser($paymentId)->pays();

$client->subscriptions->retrieve($subscription->id)->status; // active
```

## Moving through time

The `subscription` method does in one call what would otherwise take weeks. It changes the subscription and its invoices, and records the events that Stripe would send:

```php
$stripe->subscription($subscription->id)->renews();
```

The clock of your test does not move, but the dates on the subscription do.

### Renewals

The `renews` method ends the period and starts the next one. Stripe makes a new invoice and charges the customer's card. If that card declines, the subscription is `past_due`.

To make a renewal fail whatever the card is, use one of these:

```php
$stripe->subscription($subscription->id)->failsToRenew('insufficient_funds'); // the card is declined
$stripe->subscription($subscription->id)->renewalRequiresAction();            // the bank asks for authentication
```

Stripe announces a renewal some days before it. `willRenew` returns that event, `invoice.upcoming`, and changes nothing:

```php
$event = $stripe->subscription($subscription->id)->willRenew();
```

### Failed payments

After a failed renewal, Stripe tries the payment again. Use `retries` to charge the card that the customer has now, or `retryFails` to have it declined again:

```php
$stripe->subscription($subscription->id)->retries();               // active again, if the card works now
$stripe->subscription($subscription->id)->retryFails('lost_card'); // still past_due
```

In the end Stripe stops trying. The settings of your Stripe account decide what happens then, so your test names it: `canceled`, `unpaid` or `past_due`.

```php
$stripe->subscription($subscription->id)->stopsRetrying('canceled');
```

The customer can also pay the open invoice, through your application or with `$stripe->browser($paymentId)->pays()`. The subscription is `active` again once its latest invoice is paid.

### Trials

```php
$stripe->subscription($subscription->id)->trialWillEnd(); // three days before. Returns the event
$stripe->subscription($subscription->id)->trialEnds();    // Stripe charges the card
```

Without a card, `trialEnds` does what `trial_settings` says.

### Endings

A subscription with `cancel_at_period_end` or `cancel_at` goes on until that day. The `ends` method takes it there:

```php
$client->subscriptions->update($subscription->id, ['cancel_at_period_end' => true]);

$stripe->subscription($subscription->id)->ends(); // canceled
```

What was used, and prorations that waited, are billed on a last invoice.

### Who still has access <Badge type="info" text="Since 0.16.0" /> {#who-still-has-access}

To test in one call that your application lets the right customers in through all of this, use [`checkAccess`](/guide/access).

### The dates of events

The webhook events of these methods carry the day on which they happen, like the invoices they are about. After `renews()`, `created` of `invoice.paid` is a month later than today. Events about customers with a [test clock](#test-clocks) carry the real time, as at Stripe.

### Every step

| Method | What happens | Status after it |
| --- | --- | --- |
| `renews()` | The period is over, and Stripe charges the card. | `active`, or `past_due` when that fails |
| `failsToRenew()` | The period or trial is over, and the card is declined. | `past_due` |
| `renewalRequiresAction()` | The period or trial is over, and the bank asks for authentication. | `past_due`, until the customer completes it |
| `retries()` | Stripe tries the latest invoice again. | `active`, or still `past_due` |
| `retryFails()` | Stripe tries again, and the card is declined. | `past_due` |
| `stopsRetrying()` | The last retry fails. | the one that you name |
| `trialEnds()` | The trial is over. | `active`, `past_due`, `paused` or `canceled` |
| `trialWillEnd()` | The trial ends in three days. | `trialing` |
| `willRenew()` | The renewal is some days away. | the same |
| `daysPass()` | Some days of the current period go by. | the same |
| `expires()` | The first payment, or the one for a change of plan, was not made within 23 hours. | `incomplete_expired`, or the same as before the change |
| `ends()` | The day on which the subscription was set to end has come. | `canceled` |

::: info Drafts
Stripe makes the invoice of a renewal as a draft, and charges the card an hour later. The fake does both at once, so your code never finds the draft. The event `invoice.created` still shows it. To test the hour in between, use a [test clock](#test-clocks).
:::

## Changing a plan

Changes of price, quantity, items, trial and billing date are prorated to the second, as Stripe does. A subscription that has only just started has nothing to prorate, so let some days go by first:

```php
$stripe->subscription($subscription->id)->daysPass(10);

$client->subscriptions->update($subscription->id, [
    'items' => [['id' => $subscription->items->data[0]->id, 'price' => $dearer->id]],
    'proration_behavior' => 'always_invoice',
    'payment_behavior' => 'pending_if_incomplete',
]);
```

With `pending_if_incomplete`, a payment that fails leaves the old plan in place. The same goes for a discount, metadata, the end of a trial or `cancel_at_period_end` in that update, and `pending_update` shows what waits. The customer has 23 hours to pay the invoice. To let that time run out, use `$stripe->subscription($subscription->id)->expires()`.

To find out beforehand what a change will cost, use `invoices->createPreview()`, or `invoices->upcoming()` before stripe-php 17. A preview can also show what it costs to end the subscription, with `cancel_at`, `cancel_at_period_end` or `cancel_now`. To preview a change that is planned for later, see [Schedules](#schedules).

You can also [pause and resume](#pausing) subscriptions, set them to end on a date, add discounts and tax rates, and send their invoices by email.

### Billing something once <Badge type="info" text="Since 0.15.0" /> {#billing-something-once}

An update can bill something once, next to a change or without one:

```php
$client->subscriptions->update($subscription->id, [
    'items' => [['id' => $subscription->items->data[0]->id, 'price' => $dearer->id]],
    'add_invoice_items' => [['price' => $setupFee->id]],
    'proration_behavior' => 'always_invoice',
]);
```

Without `always_invoice` it waits for the next invoice. With the billing mode `flexible` it also waits when nothing else changes, as at Stripe.

What waits for the next invoice can also be billed more often than the subscription. With `pending_invoice_item_interval`, an invoice for it is made each week, for example, when [time passes](/guide/time).

### Reasons for cancelling <Badge type="info" text="Since 0.15.0" /> {#reasons-for-cancelling}

Besides Stripe's own list, `cancellation_details` takes a reason that you made. This needs API version 2026-08-26.dahlia or later:

```php
$reason = $client->billing->feedbackOptions->create(['description' => 'Moved to another country']);

$client->subscriptions->cancel($subscription->id, [
    'cancellation_details' => ['feedback_option' => $reason->id],
]);
```

## Prices with different intervals

With the [flexible billing mode](https://docs.stripe.com/billing/subscriptions/mixed-interval), one subscription can bill some items more often than others, such as a monthly plan with a yearly add-on. This works from stripe-php 17.4 on:

```php
$subscription = $client->subscriptions->create([
    'customer' => $customer->id,
    'items' => [['price' => $monthly->id], ['price' => $yearly->id]],
    'billing_mode' => ['type' => 'flexible'],
]);

$stripe->subscription($subscription->id)->renews(); // bills the monthly price only
```

Each item has its own `current_period_end`, and `renews()` goes to the first of them. As at Stripe, every interval has to be a multiple of the shortest one, so weeks and months do not go together. Checkout and payment links take prices with one interval only.

## Trial offers <Badge type="info" text="Since 0.15.0" /> {#trial-offers}

A [trial offer](https://docs.stripe.com/billing/subscriptions/trials) gives one item of a subscription another price for a while, or no price at all. When it is over, the item moves on to its normal price:

```php
$offer = $client->productCatalog->trialOffers->create([
    'price' => $introductory->id,
    'duration' => ['type' => 'relative', 'relative' => ['iterations' => 2]],
    'end_behavior' => ['transition' => ['price' => $normal->id]],
]);

$subscription = $client->subscriptions->create([
    'customer' => $customer->id,
    'items' => [['current_trial' => ['trial_offer' => $offer->id]]],
]);

$stripe->subscription($subscription->id)->renews(); // the second period of the offer
$stripe->subscription($subscription->id)->renews(); // the normal price
```

The subscription is `active` during an offer that costs something, and `trialing` when all of its items are free. Trial offers need API version 2026-09-30.endive or later, and the billing mode `flexible`.

## Billing ahead <Badge type="info" text="Since 0.15.0" /> {#billing-ahead}

With `billing_schedules`, one invoice covers several periods. The subscription still renews each period, without an invoice while the time is paid for. After that, each period is billed by itself again:

```php
$subscription = $client->subscriptions->create([
    'customer' => $customer->id,
    'items' => [['price' => $monthly->id]],
    'billing_schedules' => [[
        'bill_until' => ['type' => 'duration', 'duration' => ['interval' => 'month', 'interval_count' => 2]],
    ]],
]); // the invoice has two months

$stripe->subscription($subscription->id)->renews(); // no invoice
$stripe->subscription($subscription->id)->renews(); // an invoice for the third month
```

This needs API version 2026-05-27.dahlia or later, and the billing mode `flexible`.

## Schedules

A subscription schedule changes a subscription in phases. This one moves the customer to a dearer price when the current period ends:

```php
$schedule = $client->subscriptionSchedules->create(['from_subscription' => $subscription->id]);
$current = $schedule->phases[0];

$client->subscriptionSchedules->update($schedule->id, [
    'phases' => [
        ['items' => [['price' => $price->id]], 'start_date' => $current->start_date, 'end_date' => $current->end_date],
        ['items' => [['price' => $dearer->id]]],
    ],
]);

$stripe->subscriptionSchedule($schedule->id)->phaseEnds(); // charges the new price
```

Use the `subscriptionSchedule` method to end the current phase, or to start a schedule whose `start_date` is in the future:

```php
$stripe->subscriptionSchedule($schedule->id)->starts();
$stripe->subscriptionSchedule($schedule->id)->phaseEnds();
```

Phases and `default_settings` can also set `application_fee_percent`, `transfer_data`, `on_behalf_of` and `billing_thresholds`. <Badge type="info" text="Since 0.15.0" />

To find out what the customer will pay next, preview the schedule. When its next phase begins before or with the next invoice, the preview includes what that phase changes:

```php
$preview = $client->invoices->createPreview(['schedule' => $schedule->id]);

$preview->total; // the price of the next phase
```

A preview of the subscription itself gives the same answer. A schedule that has not started yet previews its first invoice. With `schedule_details` you can preview other phases, or a schedule that does not exist yet.

`preview_mode=recurring` shows what a subscription costs every time, without prorations, trials and discounts for one invoice.

## Pausing

Your application can pause a subscription at once, and bring it back:

```php
$client->subscriptions->pause($subscription->id, ['type' => 'subscription'])->status; // paused
$client->subscriptions->resume($subscription->id)->status;                            // active
```

To plan both, give the schedule of the subscription `pause_schedules`:

```php
$schedule = $client->subscriptionSchedules->create([
    'from_subscription' => $subscription->id,
    'pause_schedules' => [[
        'pause' => ['pause_at' => ['type' => 'timestamp', 'timestamp' => $periodEnd]],
        'resume' => ['resume_at' => ['type' => 'duration', 'duration' => ['interval' => 'month', 'interval_count' => 1]]],
    ]],
]);

$stripe->subscriptionSchedule($schedule->id)->pauses();
$stripe->subscriptionSchedule($schedule->id)->resumes();
```

`pauses()` goes to the day of the pause, and `resumes()` to the day on which the subscription is to go on. Stripe then charges the card. When that fails, the subscription stays `paused` until its invoice is paid.

Pausing needs API version 2026-09-30.endive or later, and in a schedule 2026-10-28.endive. The subscription needs the billing mode `flexible`.

## Billing modes

Stripe prorates and bills in two ways, called `classic` and `flexible`, and so does the fake. Choose one with `billing_mode` on a subscription, schedule, quote, Checkout session or preview.

Without it, the default of your API version applies: `flexible` from 2025-09-30.clover, and `classic` before. `$client->subscriptions->migrate()` moves a subscription to `flexible`.

## Test clocks

If your tests already use Stripe's test clocks, they work too. Advancing one renews, retries, expires and ends everything that its customers have, in order of time:

```php
$clock = $client->testHelpers->testClocks->create(['frozen_time' => time()]);
$customer = $client->customers->create(['test_clock' => $clock->id]);

// Subscribe the customer...

$client->testHelpers->testClocks->advance($clock->id, ['frozen_time' => strtotime('+32 days')]);
```

A few things differ from the `subscription` method:

- The invoice of a renewal stays a draft for an hour, as at Stripe.
- `invoice.upcoming` is sent seven days before a renewal, or as many as you give to [`announcesRenewals()`](/reference/api/subscriptions#announces-renewals).
- The clock is `ready` when you next look at it.
- How often Stripe retries a declined card is a setting of your account. The test therefore stops at the last retry, and asks you to decide with `stopsRetrying`. You can also decide beforehand with [`afterLastRetry`](/guide/time#after-the-last-retry), and change [how often a payment is retried](/guide/time#how-often-a-payment-is-retried).
