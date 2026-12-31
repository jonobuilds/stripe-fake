---
description: Every method that moves a subscription or a schedule on in time, such as renewals, retries and the end of a trial.
outline: deep
pageClass: api-reference
---

# Subscriptions

What happens to a subscription as time passes. The clock of your test does not move, but the times on the subscription and its invoices do. Stripe's events are recorded for each step.

A method that does not fit the state of the subscription **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception) that names the one to use.

## Moving on in time

### subscription() <Badge type="info" text="Since 0.3.0" /> {#subscription}

The `subscription` method moves a subscription on in time. Pass it the ID of a subscription that was created in this test, and call any of the methods below on what it returns:

```php
$subscription = $stripe->subscription($id);

$subscription->failsToRenew('insufficient_funds'); // past_due
$subscription->retries();                          // active again, if the card works now
```

```php [Signature]
public function subscription(string $id): SubscriptionTimes
```

## Renewals

### subscription()->renews() <Badge type="info" text="Since 0.4.0" /> {#renews}

The `renews` method ends the period and starts the next one. Stripe makes an invoice and charges the customer's card:

```php
$stripe->subscription($subscription->id)->renews();
```

```php [Signature]
public function renews(): void
```

The card decides how that ends: the subscription is `active`, or `past_due` when the card is declined. For a trial, use [`trialEnds`](#trial-ends).

### subscription()->failsToRenew() <Badge type="info" text="Since 0.4.0" /> {#fails-to-renew}

The `failsToRenew` method ends the period or trial, and the card is declined. The subscription is `past_due`, and Stripe will try again:

```php
$stripe->subscription($subscription->id)->failsToRenew('insufficient_funds');
```

```php [Signature]
public function failsToRenew(string $declineCode = 'generic_decline'): void
```

`$declineCode` is one of the [decline codes](./planned-outcomes#decline-codes).

### subscription()->renewalRequiresAction() <Badge type="info" text="Since 0.4.0" /> {#renewal-requires-action}

The `renewalRequiresAction` method ends the period or trial, and the bank asks the customer to authenticate the payment. The subscription is `past_due` until they do:

```php
$stripe->subscription($subscription->id)->renewalRequiresAction();
```

```php [Signature]
public function renewalRequiresAction(): void
```

Act for the customer with [`browser`](./customers#browser).

### subscription()->willRenew() <Badge type="info" text="Since 0.6.0" /> {#will-renew}

The `willRenew` method makes Stripe announce the renewal, some days before it. The subscription does not change:

```php
$event = $stripe->subscription($subscription->id)->willRenew();
```

```php [Signature]
public function willRenew(): WebhookEvent
```

**Returns** the event `invoice.upcoming`. Stripe sends none for `collection_method=send_invoice`, so then it throws.

### subscription()->daysPass() <Badge type="info" text="Since 0.5.0" /> {#days-pass}

The `daysPass` method lets some days of the current period go by. What your application then changes is prorated from that moment:

```php
$stripe->subscription($subscription->id)->daysPass(10);
```

```php [Signature]
public function daysPass(int $days): void
```

`$days` is at least 1, and has to end before the period does.

## Failed payments

### subscription()->retries() <Badge type="info" text="Since 0.4.0" /> {#retries}

The `retries` method makes Stripe try the latest invoice again, with the card that the customer has now:

```php
$stripe->subscription($subscription->id)->retries();
```

```php [Signature]
public function retries(): void
```

The subscription is `active` when that works, and still `past_due` when it does not.

### subscription()->retryFails() <Badge type="info" text="Since 0.4.0" /> {#retry-fails}

The `retryFails` method makes Stripe try the latest invoice again, and the card is declined:

```php
$stripe->subscription($subscription->id)->retryFails('lost_card');
```

```php [Signature]
public function retryFails(string $declineCode = 'generic_decline'): void
```

`$declineCode` is one of the [decline codes](./planned-outcomes#decline-codes).

### subscription()->stopsRetrying() <Badge type="info" text="Since 0.4.0" /> {#stops-retrying}

The `stopsRetrying` method makes the last retry fail too, and Stripe stops trying:

```php
$stripe->subscription($subscription->id)->stopsRetrying('canceled');
```

```php [Signature]
public function stopsRetrying(string $status): void
```

`$status` is what the settings of your Stripe account do then: `canceled`, `unpaid` or `past_due`.

### retriesPayments() <Badge type="info" text="Since 0.13.0" /> {#retries-payments}

The `retriesPayments` method says how often your Stripe account retries a failed payment of a subscription, for [`timePasses`](./later#time-passes), [`timeRuns`](./later#time-runs) and test clocks:

```php
$stripe->retriesPayments(4, withinDays: 7);
```

```php [Signature]
public function retriesPayments(int $times, int $withinDays): void
```

`$times` is a number from 1 to 8, without the first attempt. The retries are spread evenly over `$withinDays`. Without this call there are eight within 14 days.

### retriesPaymentsAfter() <Badge type="info" text="Since 0.13.0" /> {#retries-payments-after}

The `retriesPaymentsAfter` method is for a Stripe account with a custom retry schedule:

```php
$stripe->retriesPaymentsAfter(3, 5, 7);
```

```php [Signature]
public function retriesPaymentsAfter(int ...$days): void
```

`$days` are one to three numbers: how many days after the attempt before it each retry comes.

### afterLastRetry() <Badge type="info" text="Since 0.12.0" /> {#after-last-retry}

The `afterLastRetry` method says what your Stripe account does with a subscription when the last retry fails too, for [`timePasses`](./later#time-passes), [`timeRuns`](./later#time-runs) and test clocks:

```php
$stripe->afterLastRetry('unpaid');
```

```php [Signature]
public function afterLastRetry(string $status): void
```

`$status` is `canceled`, `unpaid` or `past_due`. Without this call the subscription is cancelled, except with a test clock, which stops the test.

### announcesRenewals() <Badge type="info" text="Since 0.14.0" /> {#announces-renewals}

The `announcesRenewals` method says how many days before a renewal your Stripe account sends `invoice.upcoming`, for [`timePasses`](./later#time-passes), [`timeRuns`](./later#time-runs) and test clocks. It is the setting "Upcoming renewal events" of your account:

```php
$stripe->announcesRenewals(3);
```

```php [Signature]
public function announcesRenewals(int $daysBefore): void
```

`$daysBefore` is at least 1. Without this call it is seven days. Call it before the test creates a subscription.

## Trials and endings

### subscription()->trialWillEnd() <Badge type="info" text="Since 0.3.0" /> {#trial-will-end}

The `trialWillEnd` method makes Stripe announce the end of a trial, three days before it, or at once when the trial is shorter. The subscription does not change:

```php
$event = $stripe->subscription($subscription->id)->trialWillEnd();
```

```php [Signature]
public function trialWillEnd(): WebhookEvent
```

**Returns** the event `customer.subscription.trial_will_end`.

### subscription()->trialEnds() <Badge type="info" text="Since 0.4.0" /> {#trial-ends}

The `trialEnds` method ends the trial. Stripe charges the card:

```php
$stripe->subscription($subscription->id)->trialEnds();
```

```php [Signature]
public function trialEnds(): void
```

Without a card, Stripe does what `trial_settings` says. The status is `active`, `past_due`, `paused` or `canceled`.

### subscription()->expires() <Badge type="info" text="Since 0.4.0" /> {#expires}

The `expires` method lets the 23 hours pass in which the first payment had to be made. The subscription is `incomplete_expired`:

```php
$stripe->subscription($subscription->id)->expires();
```

```php [Signature]
public function expires(): void
```

When a payment for a change of plan was not made in that time, the change is given up and the subscription stays as it was.

### subscription()->ends() <Badge type="info" text="Since 0.3.0" /> {#ends}

The `ends` method takes a subscription to the day on which it was set to end, with `cancel_at_period_end` or `cancel_at`. It is then `canceled`:

```php
$event = $stripe->subscription($subscription->id)->ends();
```

```php [Signature]
public function ends(): WebhookEvent
```

**Returns** the event `customer.subscription.deleted`.

## Access

[Who still has access](/guide/access) shows how to use these.

### checkAccess() <Badge type="info" text="Since 0.16.0" /> {#check-access}

The `checkAccess` method takes customers through trials, failed renewals, cancellations, refunds and disputes. It fails the test when your application lets in somebody who should be out, or the other way round:

```php
$stripe->checkAccess(
    subscribe: fn () => $shop->subscribe('pm_card_visa'),
    hasAccess: fn (string $customer) => $shop->letsIn($customer),
    deliver: fn () => $stripe->deliverWebhooks($shop->handleWebhook(...)),
    pastDue: false,
);
```

```php [Signature]
public function checkAccess(Closure $subscribe, Closure $hasAccess, ?Closure $deliver = null, ?Closure $travel = null, ?bool $pastDue = null, ?bool $refunded = null, ?bool $disputed = null, ?array $stories = null): array
```

| Parameter | Meaning |
| --- | --- |
| `$subscribe` | Has a new customer subscribe in your application, and returns the ID of the subscription. |
| `$hasAccess` | Gets the IDs of the customer and the subscription. Returns whether your application lets them in. |
| `$deliver` | Sends your application its webhooks, after each step. |
| `$travel` | Gets a `DateTimeInterface`, and moves the clock of your application there. |
| `$pastDue` | Whether a customer keeps access while Stripe retries a failed payment. Not checked when null. |
| `$refunded` | Whether they keep it after a full refund, until the next renewal. Not checked when null. |
| `$disputed` | Whether they keep it during a dispute and after one that you lost, until the next renewal. Not checked when null. |
| `$stories` | Only [these stories](/guide/access#the-stories), such as `['failed_renewal']`. All that fit the subscription when null. |

**Returns** a list with an [`AccessStep`](#access-step) for each step. A closure that returns something else, or a subscription that the check cannot use, **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception).

### accessStory() <Badge type="info" text="Since 0.16.0" /> {#access-story}

The `accessStory` method tells one of those stories a step at a time, for a test that asks the application itself. Call it again with the same arguments to go on with the same story:

```php
while ($stripe->accessStory($subscription->id, 'refund')->goesOn()) {
    $step = $stripe->accessStory($subscription->id, 'refund')->expects();
}
```

```php [Signature]
public function accessStory(string $subscription, string $story): AccessStory
```

`$story` is one of `trial`, `cancelled_trial`, `unpaid_trial`, `renewal`, `failed_renewal`, `cancellation`, `refund` and `dispute`. The subscription has to be new. Its name is in the property `$name` of what this returns.

### accessStory()->goesOn() <Badge type="info" text="Since 0.16.0" /> {#access-story-goes-on}

The `goesOn` method makes the next step happen. The first one is that the customer has subscribed:

```php
$stripe->accessStory($subscription->id, 'refund')->goesOn();
```

```php [Signature]
public function goesOn(): bool
```

**Returns** false when the story is over.

### accessStory()->expects() <Badge type="info" text="Since 0.16.0" /> {#access-story-expects}

The `expects` method says who should have access now. Call it once your application has had its webhooks, because it may do something at Stripe when it gets them:

```php
$step = $stripe->accessStory($subscription->id, 'refund')->expects();
```

```php [Signature]
public function expects(): AccessStep
```

Before the first step and after the last, it **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception).

### AccessStep {#access-step}

One moment in a story. Read-only.

| Property | Type | Meaning |
| --- | --- | --- |
| `$story` | `string` | Such as `failed_renewal`. |
| `$happened` | `string` | What has just happened, such as `the last retry fails`. The words can change in any release. |
| `$status` | `string` | The status of the subscription. |
| `$access` | `?bool` | Whether the customer should have access. Null when you have not decided it. |
| `$choice` | `?string` | What you decide then: `pastDue`, `refunded` or `disputed`. Null when Stripe says it. |
| `$hasAccess` | `?bool` | What your application said. Null with `accessStory`, which does not ask it. |

## Schedules

### subscriptionSchedule() <Badge type="info" text="Since 0.5.0" /> {#subscription-schedule}

The `subscriptionSchedule` method moves a [subscription schedule](https://docs.stripe.com/billing/subscriptions/subscription-schedules) on in time. Pass it the ID of the schedule, and call one of the methods below on what it returns:

```php
$stripe->subscriptionSchedule($schedule->id)->phaseEnds();
```

```php [Signature]
public function subscriptionSchedule(string $id): ScheduleTimes
```

### subscriptionSchedule()->starts() <Badge type="info" text="Since 0.5.0" /> {#schedule-starts}

The `starts` method takes the schedule to the `start_date` of its first phase. The subscription begins, and Stripe charges the card:

```php
$stripe->subscriptionSchedule($schedule->id)->starts();
```

```php [Signature]
public function starts(): void
```

### subscriptionSchedule()->pauses() <Badge type="info" text="Since 0.14.0" /> {#schedule-pauses}

The `pauses` method goes to the `pause_at` in the [`pause_schedules`](/guide/subscriptions#pausing) of the schedule. The subscription is `paused`:

```php
$stripe->subscriptionSchedule($schedule->id)->pauses();
```

```php [Signature]
public function pauses(): void
```

**Throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception) when no pause is next.

### subscriptionSchedule()->resumes() <Badge type="info" text="Since 0.14.0" /> {#schedule-resumes}

The `resumes` method goes to the `resume_at`. Stripe charges the card, and the subscription goes on:

```php
$stripe->subscriptionSchedule($schedule->id)->resumes();
```

```php [Signature]
public function resumes(): void
```

When the card is declined, the subscription stays `paused` until its invoice is paid. With `payment_behavior=resume_on_payment_attempt`, your application has to pay that invoice itself.

**Throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception) when no resume is next.

### subscriptionSchedule()->phaseEnds() <Badge type="info" text="Since 0.5.0" /> {#schedule-phase-ends}

The `phaseEnds` method ends the current phase, with every renewal in it. The next phase begins:

```php
$stripe->subscriptionSchedule($schedule->id)->phaseEnds();
```

```php [Signature]
public function phaseEnds(): void
```

After the last phase, the schedule does what its `end_behavior` says: it lets the subscription go on by itself, or cancels it.

## Invoices

### invoice() <Badge type="info" text="Since 0.15.0" /> {#invoice}

The `invoice` method says what Stripe tells your application about an invoice, at a time that the settings of your account choose. Pass it the ID of the invoice, and call one of the methods below on what it returns:

```php
$stripe->invoice($invoice->id)->becomesOverdue();
```

```php [Signature]
public function invoice(string $id): InvoiceTimes
```

### invoice()->willBeDue() <Badge type="info" text="Since 0.15.0" /> {#invoice-will-be-due}

The `willBeDue` method says that the day on which the invoice has to be paid is near:

```php
$stripe->invoice($invoice->id)->willBeDue();
```

```php [Signature]
public function willBeDue(): WebhookEvent
```

**Returns** the event `invoice.will_be_due`.

**Throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception) when the invoice is not `open`, or has no due date.

### invoice()->becomesOverdue() <Badge type="info" text="Since 0.15.0" /> {#invoice-becomes-overdue}

The `becomesOverdue` method says that the day on which the invoice had to be paid is over. The invoice stays `open`:

```php
$stripe->invoice($invoice->id)->becomesOverdue();
```

```php [Signature]
public function becomesOverdue(): WebhookEvent
```

**Returns** the event `invoice.overdue`.

**Throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception) when the invoice is not `open`, or has no due date.

### invoice()->isOverpaid() <Badge type="info" text="Since 0.15.0" /> {#invoice-is-overpaid}

The `isOverpaid` method says that the customer paid more than the invoice costs. What is too much goes to the balance of the customer:

```php
$stripe->invoice($invoice->id)->isOverpaid(500);
```

```php [Signature]
public function isOverpaid(int $amount): WebhookEvent
```

`$amount` is how much too much, in the smallest unit of the currency.

**Returns** the event `invoice.overpaid`.

**Throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception) when the invoice is not `paid` yet.
