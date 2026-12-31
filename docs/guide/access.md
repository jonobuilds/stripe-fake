---
description: Take customers through trials, failed renewals, cancellations, refunds and disputes in one call, and find out who still gets into your application.
---

# Who still has access

## Introduction <Badge type="info" text="Since 0.16.0" />

Your application decides who gets in from what it has stored about a subscription. When it misses something that happened at Stripe, a customer who cancelled keeps their access, or one who paid is locked out. The first kind rarely complains, so nobody finds out.

The `checkAccess` method tests that in one call. You say how a customer subscribes, and how your application decides. Stripe's side of the story follows by itself:

```php
it('gives access to whoever has paid', function () {
    $this->stripe->checkAccess(
        subscribe: fn () => User::factory()->create()
            ->newSubscription('default', monthlyPrice(1500))
            ->create('pm_card_visa')->stripe_id,
        hasAccess: fn (string $customer) => User::firstWhere('stripe_id', $customer)->subscribed('default'),
        deliver: deliverStripeWebhooks(...),
        travel: $this->travelTo(...),
    );
});
```

This one is for Laravel Cashier, with the helpers from [its guide](/guide/cashier#setting-up-your-tests). Nothing in it needs Cashier or Laravel, though: each argument is a closure of your own.

When the two disagree at any step, the test fails and shows where:

```text
Your application and Stripe disagree about who has access.

  cancellation
  ✓ the customer subscribes (active): has access
  ✓ the customer cancels, for the end of the period (active): has access
  ✓ the customer wants to stay after all (active): has access
  ✓ the renewal is paid (active): has access
  ✓ the customer cancels, for the end of the period (active): has access
  ✗ the period ends (canceled): still has access, and should not
```

## What you give it

| Argument | What it does |
| --- | --- |
| `subscribe` | Has a **new** customer subscribe through your application, and returns the ID of the subscription. It is called once for each story. |
| `hasAccess` | Returns whether your application lets the customer in, as `true` or `false`. It gets the ID of the customer, and that of the subscription. |
| `deliver` | Sends your application its webhooks. It is called after each step. Leave it out if your application asks Stripe every time. |
| `travel` | Moves the clock of your application to the date that it is given. |

Ask in `hasAccess` what your application really asks, such as a policy or a middleware, and load the customer again each time.

### Sending the webhooks

`deliver` is where you call [`deliverWebhooks`](/guide/webhooks#sending-every-event), with your own route and secret:

```php
deliver: fn () => $stripe->deliverWebhooks(fn ($webhook) => $this->call('POST', '/stripe/webhook', server: [
    'HTTP_STRIPE_SIGNATURE' => $webhook->signature,
    'CONTENT_TYPE' => 'application/json',
], content: $webhook->payload)->assertOk()),
```

If your real endpoint listens to a few types only, name those with `types`. A type that is missing in the Dashboard is a common reason for customers who keep their access.

### Moving the clock

The check takes several months for each story. Pass `travel` if your application compares dates, for example with the end of a trial or of the paid period. Cashier does. In Laravel that is `$this->travelTo(...)`, and it also works with [`timeFollows`](/guide/time#the-clock-of-your-test).

Without `travel`, the clock of your application stays where it is.

## The stories

Every story has a customer of its own, and ends when the subscription does:

| Story | What happens |
| --- | --- |
| `trial` | The trial ends, and the card is charged. |
| `cancelled_trial` | The customer cancels during the trial, and the trial ends. |
| `unpaid_trial` | The trial ends, the card is declined, and so is every retry. |
| `renewal` | The subscription renews, and is cancelled at once. |
| `failed_renewal` | A renewal is declined, and a retry is paid. The next renewal is declined, and so is every retry. |
| `cancellation` | The customer cancels for the end of the period, changes their mind, and cancels again a month later. |
| `refund` | You refund the payment in full, and the subscription renews. |
| `dispute` | The customer disputes a payment, and you win. They dispute the next one, and you lose. |

The first three only take place when `subscribe` starts a trial. The others then begin after that trial. If you sell with and without a trial, write a test for each.

The customer, the bank and you in the Dashboard do all this without your application, so it only knows from its webhooks. When your application acts itself, such as by cancelling the subscription of somebody who disputes a payment, the check goes by what is then at Stripe.

To run only some of them, name them:

```php
$this->stripe->checkAccess($subscribe, $hasAccess, $deliver, stories: ['failed_renewal']);
```

## Who should have access

Stripe [says it](https://docs.stripe.com/billing/subscriptions/webhooks) for most moments:

| Subscription | Access |
| --- | --- |
| `trialing` or `active` | Yes |
| `unpaid`, `canceled` or `paused` | No |
| `past_due`, while Stripe retries the payment | You decide |
| `active`, but the payment was refunded or disputed | You decide |

What you decide is not checked until you say it. Tell the check what your application should do, with `true` for a customer who keeps their access:

```php
$this->stripe->checkAccess(
    $subscribe,
    $hasAccess,
    $deliver,
    pastDue: false, // out as soon as a renewal fails
    refunded: true, // may stay until the period ends
    disputed: false,
);
```

`refunded` and `disputed` count until the next renewal is paid. From then on the customer has paid again, and should have access. If your application shuts somebody out for good, cancel their subscription too, or Stripe goes on charging them.

### The last retry

When every retry has failed, the settings of your Stripe account decide whether the subscription is cancelled. The fake cancels it, unless you say otherwise before the check:

```php
$stripe->afterLastRetry('unpaid'); // or 'past_due'
```

[How often a payment is retried](/guide/time#how-often-a-payment-is-retried) counts here as well.

## In other languages {#other-languages}

A test for the [local server](/guide/local-server) goes through a story itself, a step at a time. `goesOn` makes the next thing happen, and answers `false` when the story is over. `expects` says who should have access then:

```bash
curl http://127.0.0.1:12111/_fake -u sk_test_anything: \
    -d '[["accessStory", "sub_123", "cancellation"], ["goesOn"]]'

curl http://127.0.0.1:12111/_fake -u sk_test_anything: \
    -d '[["accessStory", "sub_123", "cancellation"], ["expects"]]'
```

In JavaScript, with the `fake` from [its guide](/guide/javascript):

```js
const choices = { pastDue: false, refunded: true, disputed: true };

test.each(['renewal', 'failed_renewal', 'cancellation', 'refund', 'dispute'])('access during a %s', async (story) => {
  const subscription = await subscribe(); // through your own application

  while (await fake.call(['accessStory', subscription.id, story], ['goesOn'])) {
    await fake.webhooks(); // Wait until the application has handled them.

    const step = await fake.call(['accessStory', subscription.id, story], ['expects']);
    expect(await hasAccess(subscription.customer), step.happened).toBe(step.access ?? choices[step.choice]);
  }
});
```

`access` is `null` when you decide, and `choice` then names what about. For a subscription with a trial, add the stories `trial`, `cancelled_trial` and `unpaid_trial`. Begin each story with a new key, or at least a new customer.

This needs a version of the npm package that comes with stripe-fake 0.16.0 or later.

## What it needs

- A new subscription that is `active` or `trialing`, costs something, and has a card that can be charged later, such as `pm_card_visa`. Subscriptions whose invoices are sent, and customers with a [test clock](/guide/subscriptions#test-clocks), don't work.
- A test of its own. The check takes money, sends many events and lets months pass for everything else in that test.

It does not cover a first payment that is never made, a change of plan or a pause. For those, use [the `subscription` method](/guide/subscriptions#moving-through-time) and ask your application yourself.
