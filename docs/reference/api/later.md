---
description: What happens after a request, such as a payment that settles, a refund that fails, a dispute or a payout.
outline: deep
pageClass: api-reference
---

# What happens later

What a bank, a cardholder or Stripe does after your code has made its request. You say when it happens, or [let time pass](#time-passes).

A method that does not fit the state of the object **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception) that says why.

## Time

### timePasses() <Badge type="info" text="Since 0.12.0" /> {#time-passes}

The `timePasses` method lets time go by for everything in the fake. Stripe then [does what it does by itself](/guide/time#what-happens-by-itself), such as renewing subscriptions and trying failed payments again:

```php
$stripe->timePasses('32 days');
```

```php [Signature]
public function timePasses(string $time): void
```

`$time` is a number and a unit: `seconds`, `minutes`, `hours`, `days`, `weeks`, `months` or `years`. Anything else **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception). The clock of your test does not move.

Stripe charges the card for a renewal an hour after the period ends, so go a little further than the renewal itself.

### hasDelays() <Badge type="info" text="Since 0.14.0" /> {#has-delays}

The `hasDelays` method makes the fake finish some things [in the background](/guide/time#what-stripe-does-in-the-background), as Stripe does, instead of at once:

```php
$stripe->hasDelays();
```

```php [Signature]
public function hasDelays(string $time = '1 minute'): void
```

`$time` is how long that takes, written as for [`timePasses`](#time-passes). What was there before the call can be found at once.

### timeRuns() <Badge type="info" text="Since 0.12.0" /> {#time-runs}

The `timeRuns` method makes time pass by itself from now on. The fake catches up at every request, and when you ask for events or money:

```php
$stripe->timeRuns(86400); // a day every second
```

```php [Signature]
public function timeRuns(float $speed = 1.0): void
```

`$speed` is how many seconds pass in one real second. It has to be more than 0.

### timeStops() <Badge type="info" text="Since 0.12.0" /> {#time-stops}

The `timeStops` method ends [`timeRuns`](#time-runs) and [`timeFollows`](#time-follows). The fake stays at the time that it has got to, and nothing happens by itself any more:

```php
$stripe->timeStops();
```

```php [Signature]
public function timeStops(): void
```

### timeStartsAt() <Badge type="info" text="Since 0.14.0" /> {#time-starts-at}

The `timeStartsAt` method chooses the day on which the test takes place. Call it before your application asks anything of Stripe:

```php
$stripe->timeStartsAt('2027-01-31 09:00');
```

```php [Signature]
public function timeStartsAt(DateTimeInterface|string $time): void
```

`$time` is a date, or a text that PHP understands as one. After the first request it **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception).

### timeFollows() <Badge type="info" text="Since 0.14.0" /> {#time-follows}

The `timeFollows` method gives the fake the clock of your application. When your test moves that one, Stripe does everything that was due by then:

```php
$stripe->timeFollows(now(...)); // Laravel

$this->travel(1)->month();
```

```php [Signature]
public function timeFollows(callable $now): void
```

`$now` returns a `DateTimeInterface`. The fake looks at it at the next request, and when you ask for events or money. It never goes back in time. Until [`timeStops`](#time-stops), `timePasses` **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception).

## Payments that take days

### lastPayment() {#last-payment}

The `lastPayment` method finds the payment that was attempted last, by your application, in the browser or by Stripe itself. Call one of the two methods below to finish it:

```php
$stripe->lastPayment()->settles();
$stripe->lastPayment($payment->id)->settles(); // when several are on their way
```

```php [Signature]
public function lastPayment(?string $paymentIntent = null): LastPayment
```

The payment has to be `processing`. With several payments on their way, `$paymentIntent` is the ID of the one you mean, from 0.9.0 on.

### lastPayment()->settles() {#last-payment-settles}

The `settles` method makes the money arrive. It counts as captured from now on:

```php
$event = $stripe->lastPayment()->settles();
```

```php [Signature]
public function settles(): WebhookEvent
```

An invoice that waits for the money is paid, and its subscription is `active`.

A test account whose debits always fail, such as `pm_bacsDebit_insufficientFunds`, **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception).

**Returns** the event `payment_intent.succeeded`.

### lastPayment()->failsToSettle() {#last-payment-fails-to-settle}

The `failsToSettle` method makes the money never arrive. The payment needs a new payment method:

```php
$event = $stripe->lastPayment()->failsToSettle();
```

```php [Signature]
public function failsToSettle(): WebhookEvent
```

The reason is that of the test account. For one whose debits go through, it is `insufficient_funds`. A subscription that waits for the money is `past_due`.

**Returns** the event `payment_intent.payment_failed`.

## Payments from AI agents

### sharedPaymentToken() <Badge type="info" text="Since 0.10.0" /> {#shared-payment-token}

The `sharedPaymentToken` method finds a [shared payment token](/guide/shared-payments) of an AI agent. Pass it the ID of the token, and call the method below on what it returns:

```php
$stripe->sharedPaymentToken($token->id)->expires();
```

```php [Signature]
public function sharedPaymentToken(string $id): SharedPaymentTokenTimes
```

These tokens are a preview of Stripe, which can still change.

### sharedPaymentToken()->expires() <Badge type="info" text="Since 0.10.0" /> {#shared-payment-token-expires}

The `expires` method ends the time in which the token can be used. Payments with it are refused from now on, but one that is on hold can still be captured:

```php
$event = $stripe->sharedPaymentToken($token->id)->expires();
```

```php [Signature]
public function expires(): WebhookEvent
```

A token that was used up or revoked, or that has expired already, **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception).

**Returns** the event `shared_payment.granted_token.deactivated`.

## Refunds

### lastRefund() {#last-refund}

The `lastRefund` method finds the refund that your application made last. Call one of the four methods below on what it returns:

```php
$stripe->lastRefund()->succeeds();
```

```php [Signature]
public function lastRefund(): LastRefund
```

### lastRefund()->fails() {#last-refund-fails}

The `fails` method makes the bank send the money back, even if the refund had [succeeded](https://docs.stripe.com/refunds#failed-refunds). The customer has not been refunded:

```php
$event = $stripe->lastRefund()->fails('lost_or_stolen_card');
```

```php [Signature]
public function fails(string $reason = 'unknown'): WebhookEvent
```

`$reason` is `charge_for_pending_refund_disputed`, `declined`, `expired_or_canceled_card`, `insufficient_funds`, `lost_or_stolen_card`, `merchant_request` or `unknown`.

**Returns** the event `refund.failed`, or `charge.refund.updated` before API version 2024-10-28.acacia.

### lastRefund()->succeeds() {#last-refund-succeeds}

The `succeeds` method makes a pending refund go through:

```php
$event = $stripe->lastRefund()->succeeds();
```

```php [Signature]
public function succeeds(): WebhookEvent
```

**Returns** the event `refund.updated`, or `charge.refund.updated` before API version 2024-10-28.acacia.

### lastRefund()->getsBankDetails() <Badge type="info" text="Since 0.14.0" /> {#last-refund-gets-bank-details}

The `getsBankDetails` method acts for a customer whom Stripe [asks by email](https://docs.stripe.com/refunds#refunds-requiring-action) where the money should go. That happens for `customer_balance`, `boleto`, `konbini` and `promptpay`, whose refunds wait at `requires_action`. The refund is `pending` then:

```php
$event = $stripe->lastRefund()->getsBankDetails();
```

```php [Signature]
public function getsBankDetails(): WebhookEvent
```

Any other refund **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception).

**Returns** the event `refund.updated`, or `charge.refund.updated` before API version 2024-10-28.acacia.

### lastRefund()->getsReference() <Badge type="info" text="Since 0.14.0" /> {#last-refund-gets-reference}

The `getsReference` method makes the bank give the refund of a card its [reference number](https://docs.stripe.com/refunds#tracing-refunds), by which the customer can ask for the money. It is in `destination_details`:

```php
$event = $stripe->lastRefund()->getsReference();
```

```php [Signature]
public function getsReference(): WebhookEvent
```

A refund that is not to a card, or has its number already, **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception).

**Returns** the event `refund.updated`, or `charge.refund.updated` before API version 2024-10-28.acacia.

## Saved cards

### renewCard() <Badge type="info" text="Since 0.14.0" /> {#renew-card}

The `renewCard` method gives a customer a new card, of which the bank told Stripe. Stripe [updates the saved card](https://docs.stripe.com/payments/cards/overview#automatic-card-updates) without a request of your application:

```php
$event = $stripe->renewCard($card->id, expMonth: 4, expYear: 2031, last4: '1881');
```

```php [Signature]
public function renewCard(string $paymentMethod, int $expMonth, int $expYear, ?string $last4 = null): WebhookEvent
```

| Parameter | Meaning |
| --- | --- |
| `$paymentMethod` | The ID of a card that is attached to a customer. |
| `$expMonth`, `$expYear` | When the new card expires. |
| `$last4` | The end of its number. The number stays the same when null. |

**Returns** the event `payment_method.automatically_updated`.

## Tax IDs

### verifyTaxId() <Badge type="info" text="Since 0.16.0" /> {#verify-tax-id}

The `verifyTaxId` method says what a government answered when Stripe [asked it about a tax ID](https://docs.stripe.com/billing/customer/tax-ids#validation). Stripe sends `customer.tax_id.updated` for the tax ID of a customer:

```php
$stripe->verifyTaxId($taxId->id, 'verified', name: 'Ada GmbH', address: 'Berlin');
```

```php [Signature]
public function verifyTaxId(string $id, string $status = 'verified', ?string $name = null, ?string $address = null): void
```

| Parameter | Meaning |
| --- | --- |
| `$id` | The ID of a tax ID of the type `au_abn`, `eu_vat` or `gb_vat`. Stripe does not check the others. |
| `$status` | `verified`, `unverified`, `unavailable` or `pending`. |
| `$name`, `$address` | What the government has on record. |

Without it, the status stays `pending`, as in Stripe's test mode.

## Disputes, warnings and reviews

These work for card payments that have taken money. From 0.14.0 on, `disputePayment` works for direct debits too.

### disputePayment() <Badge type="info" text="Since 0.5.0" /> {#dispute-payment}

The `disputePayment` method makes a cardholder dispute a payment. Stripe takes the money back at once, and sends `charge.dispute.created` and `charge.dispute.funds_withdrawn`:

```php
$dispute = $stripe->disputePayment($payment->id, 'product_not_received');

$dispute->isWon();
```

```php [Signature]
public function disputePayment(string $payment, ?string $reason = null, bool $isInquiry = false): DisputeTimes
```

| Parameter | Meaning |
| --- | --- |
| `$payment` | The ID of the payment or of its charge. |
| `$reason` | One of the reasons below. When null, it is `fraudulent` for a card, and what Stripe's test account says for a direct debit. |
| `$isInquiry` | True when the bank only [asks a question](https://docs.stripe.com/disputes/how-disputes-work#inquiries) first, and takes no money. |

The reasons are `bank_cannot_process`, `check_returned`, `credit_not_processed`, `customer_initiated`, `debit_not_authorized`, `duplicate`, `fraudulent`, `general`, `incorrect_account_details`, `insufficient_funds`, `noncompliant`, `product_not_received`, `product_unacceptable`, `subscription_canceled` and `unrecognized`.

A dispute about a direct debit is `lost` at once, because the banks decide without you.

**Returns** a `DisputeTimes`, with the methods [`isWon()`](#dispute-is-won) and [`isLost()`](#dispute-is-lost) and the ID of the dispute in its read-only property `$id`.

### dispute() <Badge type="info" text="Since 0.5.0" /> {#dispute}

The `dispute` method finds a dispute that exists already, such as one from the test card `pm_card_createDispute`. Pass it the ID of the dispute:

```php
$stripe->dispute($id)->isLost();
```

```php [Signature]
public function dispute(string $id): DisputeTimes
```

### disputePayment()->isWon() <Badge type="info" text="Since 0.5.0" /> {#dispute-is-won}

The `isWon` method makes the bank agree with you, and the money comes back. Stripe sends `charge.dispute.closed` and `charge.dispute.funds_reinstated`:

```php
$stripe->disputePayment($payment->id)->isWon();
```

```php [Signature]
public function isWon(): void
```

An inquiry ends without a chargeback.

### disputePayment()->isLost() <Badge type="info" text="Since 0.5.0" /> {#dispute-is-lost}

The `isLost` method lets the cardholder keep the money. Stripe sends `charge.dispute.closed`:

```php
$stripe->disputePayment($payment->id)->isLost();
```

```php [Signature]
public function isLost(): void
```

An inquiry becomes a chargeback, which can still be won.

### warnOfFraud() <Badge type="info" text="Since 0.5.0" /> {#warn-of-fraud}

The `warnOfFraud` method makes the bank warn that a payment is [probably fraud](https://docs.stripe.com/disputes/prevention/fraud-indicators#early-fraud-warnings), which often comes before a dispute:

```php
$event = $stripe->warnOfFraud($payment->id);
```

```php [Signature]
public function warnOfFraud(string $payment): WebhookEvent
```

`$payment` is the ID of the payment or of its charge.

**Returns** the event `radar.early_fraud_warning.created`.

### openReview() <Badge type="info" text="Since 0.5.0" /> {#open-review}

The `openReview` method makes a payment wait for somebody to [look at it](https://docs.stripe.com/radar/reviews). Approve it through stripe-php, or refund it:

```php
$event = $stripe->openReview($payment->id);
```

```php [Signature]
public function openReview(string $payment): WebhookEvent
```

`$payment` is the ID of the payment or of its charge.

**Returns** the event `review.opened`.

## Balance, payouts and top-ups

### fundsBecomeAvailable() <Badge type="info" text="Since 0.5.0" /> {#funds-become-available}

The `fundsBecomeAvailable` method lets the [days pass](https://docs.stripe.com/payouts#standard-payout-timing) after which Stripe lets an account use the money of its payments. Stripe sends `balance.available`:

```php
$stripe->fundsBecomeAvailable();
$stripe->fundsBecomeAvailable('acct_123'); // for a connected account
```

```php [Signature]
public function fundsBecomeAvailable(?string $account = null): void
```

Until then a transfer or payout fails with `balance_insufficient`.

`$account` is a connected account. Null is your own.

### paysOutAutomatically() <Badge type="info" text="Since 0.14.0" /> {#pays-out-automatically}

The `paysOutAutomatically` method makes Stripe pay out what is available while time passes, on the days of the [payout schedule](https://docs.stripe.com/payouts#payout-schedule). Without it, the money stays until your application makes a payout:

```php
$stripe->paysOutAutomatically();

$stripe->timePasses('1 week');
```

```php [Signature]
public function paysOutAutomatically(?string $account = null): void
```

`$account` is a connected account, or your own when null. The schedule is every weekday, unless your application changes it.

### payout() <Badge type="info" text="Since 0.5.0" /> {#payout}

The `payout` method finds a payout from a Stripe balance to a bank account. Pass it the ID of the payout, and call one of the two methods below on what it returns:

```php
$stripe->payout($payout->id)->arrives();
```

```php [Signature]
public function payout(string $id): PayoutTimes
```

For payouts from a financial account, see [`outboundPayment`](./v2#outbound-payment).

### payout()->arrives() <Badge type="info" text="Since 0.5.0" /> {#payout-arrives}

The `arrives` method puts the money in the bank account. Stripe sends `payout.updated` and `payout.paid`:

```php
$stripe->payout($payout->id)->arrives();
```

```php [Signature]
public function arrives(): void
```

### payout()->fails() <Badge type="info" text="Since 0.5.0" /> {#payout-fails}

The `fails` method makes the bank send the money back, which can also happen some days after the payout was paid:

```php
$stripe->payout($payout->id)->fails('account_closed');
```

```php [Signature]
public function fails(string $code = 'no_account'): void
```

`$code` is one of the [failure codes](#bank-failure-codes). Stripe sends `payout.failed`, and for a connected account `account.external_account.updated`.

### topUp() <Badge type="info" text="Since 0.5.0" /> {#top-up}

The `topUp` method finds a [top-up](https://docs.stripe.com/connect/top-ups) of your Stripe balance. Pass it the ID of the top-up, and call one of the two methods below on what it returns:

```php
$stripe->topUp($topUp->id)->succeeds();
```

```php [Signature]
public function topUp(string $id): TopUpTimes
```

### topUp()->succeeds() <Badge type="info" text="Since 0.5.0" /> {#top-up-succeeds}

The `succeeds` method puts the money in your Stripe balance. Stripe sends `topup.succeeded`:

```php
$stripe->topUp($topUp->id)->succeeds();
```

```php [Signature]
public function succeeds(): void
```

### topUp()->fails() <Badge type="info" text="Since 0.5.0" /> {#top-up-fails}

The `fails` method makes the bank refuse the top-up. Stripe sends `topup.failed`:

```php
$stripe->topUp($topUp->id)->fails('insufficient_funds');
```

```php [Signature]
public function fails(string $code = 'insufficient_funds'): void
```

`$code` is one of the [failure codes](#bank-failure-codes).

### topUp()->reverses() <Badge type="info" text="Since 0.16.0" /> {#top-up-reverses}

The `reverses` method takes back a top-up that succeeded, for example because your bank account did not allow the debit. The money leaves your Stripe balance, and Stripe sends `topup.reversed`:

```php
$stripe->topUp($topUp->id)->reverses();
```

```php [Signature]
public function reverses(): void
```

### Bank failure codes

Payouts and top-ups fail with `account_closed`, `account_frozen`, `bank_account_restricted`, `bank_ownership_changed`, `could_not_process`, `debit_not_authorized`, `declined`, `expired_card`, `incorrect_account_holder_name`, `insufficient_funds`, `invalid_account_number`, `invalid_currency`, `no_account` or `unsupported_card`.
