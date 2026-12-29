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

```php
public function subscription(string $id): SubscriptionTimes
```

`$id` is the ID of a subscription that was created in this test. `SubscriptionTimes` has all the methods below, up to the schedules.

```php
$subscription = $stripe->subscription($id);

$subscription->failsToRenew('insufficient_funds'); // past_due
$subscription->retries();                          // active again, if the card works now
```

## Renewals

### renews() <Badge type="info" text="Since 0.4.0" /> {#renews}

```php
public function renews(): void
```

The period is over and the next one starts. Stripe makes an invoice and charges the card, which decides how that ends: `active`, or `past_due` when the card is declined. For a trial, use [`trialEnds()`](#trial-ends).

### failsToRenew() <Badge type="info" text="Since 0.4.0" /> {#fails-to-renew}

```php
public function failsToRenew(string $declineCode = 'generic_decline'): void
```

The period or trial is over, and the card is declined. The subscription is `past_due`, and Stripe will try again. `$declineCode` is one of the [decline codes](./planned-outcomes#decline-codes).

### renewalRequiresAction() <Badge type="info" text="Since 0.4.0" /> {#renewal-requires-action}

```php
public function renewalRequiresAction(): void
```

The period or trial is over, and the bank asks the customer to authenticate the payment. The subscription is `past_due` until they do, with [`browser()`](./customers#browser).

### willRenew() <Badge type="info" text="Since 0.6.0" /> {#will-renew}

```php
public function willRenew(): WebhookEvent
```

Stripe announces the renewal some days before it. The subscription does not change.

**Returns** the event `invoice.upcoming`. Stripe sends none for `collection_method=send_invoice`, so then it throws.

### daysPass() <Badge type="info" text="Since 0.5.0" /> {#days-pass}

```php
public function daysPass(int $days): void
```

Some days of the current period go by. What your application then changes is prorated from that moment. `$days` is at least 1, and has to end before the period does.

## Failed payments

### retries() <Badge type="info" text="Since 0.4.0" /> {#retries}

```php
public function retries(): void
```

Stripe tries the latest invoice again, with the card that the customer has now. The subscription is `active` when that works, and still `past_due` when it does not.

### retryFails() <Badge type="info" text="Since 0.4.0" /> {#retry-fails}

```php
public function retryFails(string $declineCode = 'generic_decline'): void
```

Stripe tries the latest invoice again, and the card is declined. `$declineCode` is one of the [decline codes](./planned-outcomes#decline-codes).

### stopsRetrying() <Badge type="info" text="Since 0.4.0" /> {#stops-retrying}

```php
public function stopsRetrying(string $status): void
```

The last retry fails too, and Stripe stops trying. `$status` is what the settings of your Stripe account do then: `canceled`, `unpaid` or `past_due`.

## Trials and endings

### trialWillEnd() <Badge type="info" text="Since 0.3.0" /> {#trial-will-end}

```php
public function trialWillEnd(): WebhookEvent
```

Stripe announces the end of a trial three days before, or at once when the trial is shorter. The subscription does not change.

**Returns** the event `customer.subscription.trial_will_end`.

### trialEnds() <Badge type="info" text="Since 0.4.0" /> {#trial-ends}

```php
public function trialEnds(): void
```

The trial is over. Stripe charges the card. Without one, it does what `trial_settings` says. The status is `active`, `past_due`, `paused` or `canceled`.

### expires() <Badge type="info" text="Since 0.4.0" /> {#expires}

```php
public function expires(): void
```

The first payment was not made within 23 hours, so the subscription is `incomplete_expired`. When a payment for a change of plan was not made in that time, the change is given up and the subscription stays as it was.

### ends() <Badge type="info" text="Since 0.3.0" /> {#ends}

```php
public function ends(): WebhookEvent
```

The period or trial is over, and with it a subscription that was set to end then, with `cancel_at_period_end` or `cancel_at`.

**Returns** the event `customer.subscription.deleted`.

## Schedules

### subscriptionSchedule() <Badge type="info" text="Since 0.5.0" /> {#subscription-schedule}

```php
public function subscriptionSchedule(string $id): ScheduleTimes
```

What happens to a [subscription schedule](https://docs.stripe.com/billing/subscriptions/subscription-schedules) as time passes. `$id` is the ID of the schedule. `ScheduleTimes` has the two methods below.

### starts() <Badge type="info" text="Since 0.5.0" /> {#schedule-starts}

```php
public function starts(): void
```

The `start_date` of the first phase has come. The subscription begins, and Stripe charges the card.

### phaseEnds() <Badge type="info" text="Since 0.5.0" /> {#schedule-phase-ends}

```php
public function phaseEnds(): void
```

The current phase is over, with every renewal in it. The next phase begins. After the last one, the schedule does what its `end_behavior` says: it lets the subscription go on by itself, or cancels it.
