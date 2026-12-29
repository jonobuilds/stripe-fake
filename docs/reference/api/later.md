---
description: What happens after a request, such as a payment that settles, a refund that fails, a dispute or a payout.
outline: deep
pageClass: api-reference
---

# What happens later

What a bank, a cardholder or Stripe does after your code has made its request. Time does not pass in a test, so you say when it happens.

A method that does not fit the state of the object **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception) that says why.

## Payments that take days

### lastPayment() {#last-payment}

```php
public function lastPayment(?string $paymentIntent = null): LastPayment
```

The payment that was attempted last, by your application, in the browser or by Stripe itself. With several payments on their way, `$paymentIntent` is the ID of the one you mean, from 0.9.0 on. It has to be `processing`. `LastPayment` has the two methods below.

### settles() {#last-payment-settles}

```php
public function settles(): WebhookEvent
```

The money arrives, and counts as captured from now on. An invoice that waits for it is paid, and its subscription is `active`.

A test account whose debits always fail, such as `pm_bacsDebit_insufficientFunds`, **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception).

**Returns** the event `payment_intent.succeeded`.

### failsToSettle() {#last-payment-fails-to-settle}

```php
public function failsToSettle(): WebhookEvent
```

No money arrives, and the payment needs a new payment method. The reason is that of the test account. For one whose debits go through, it is `insufficient_funds`. A subscription that waits for the money is `past_due`.

**Returns** the event `payment_intent.payment_failed`.

## Refunds

### lastRefund() {#last-refund}

```php
public function lastRefund(): LastRefund
```

The refund that your application made last. `LastRefund` has the two methods below.

### fails() {#last-refund-fails}

```php
public function fails(string $reason = 'unknown'): WebhookEvent
```

The bank sends the money back, even if the refund had [succeeded](https://docs.stripe.com/refunds#failed-refunds). The customer has not been refunded.

`$reason` is `charge_for_pending_refund_disputed`, `declined`, `expired_or_canceled_card`, `insufficient_funds`, `lost_or_stolen_card`, `merchant_request` or `unknown`.

**Returns** the event `refund.failed`, or `charge.refund.updated` before API version 2024-10-28.acacia.

```php
$event = $stripe->lastRefund()->fails('lost_or_stolen_card');
```

### succeeds() {#last-refund-succeeds}

```php
public function succeeds(): WebhookEvent
```

A pending refund goes through.

**Returns** the event `refund.updated`, or `charge.refund.updated` before API version 2024-10-28.acacia.

## Disputes, warnings and reviews

These work for card payments that have taken money.

### disputePayment() <Badge type="info" text="Since 0.5.0" /> {#dispute-payment}

```php
public function disputePayment(string $payment, string $reason = 'fraudulent', bool $isInquiry = false): DisputeTimes
```

A cardholder disputes a payment. Stripe takes the money back at once, and sends `charge.dispute.created` and `charge.dispute.funds_withdrawn`.

| Parameter | Meaning |
| --- | --- |
| `$payment` | The ID of the payment or of its charge. |
| `$reason` | One of the reasons below. |
| `$isInquiry` | True when the bank only [asks a question](https://docs.stripe.com/disputes/how-disputes-work#inquiries) first, and takes no money. |

The reasons are `bank_cannot_process`, `check_returned`, `credit_not_processed`, `customer_initiated`, `debit_not_authorized`, `duplicate`, `fraudulent`, `general`, `incorrect_account_details`, `insufficient_funds`, `product_not_received`, `product_unacceptable`, `subscription_canceled` and `unrecognized`.

**Returns** a `DisputeTimes`, with the methods [`isWon()`](#dispute-is-won) and [`isLost()`](#dispute-is-lost) and the ID of the dispute in its read-only property `$id`.

```php
$dispute = $stripe->disputePayment($payment->id, 'product_not_received');
$dispute->isWon();
```

### dispute() <Badge type="info" text="Since 0.5.0" /> {#dispute}

```php
public function dispute(string $id): DisputeTimes
```

A dispute that exists already, such as one from the test card `pm_card_createDispute`. `$id` is the ID of the dispute.

### isWon() <Badge type="info" text="Since 0.5.0" /> {#dispute-is-won}

```php
public function isWon(): void
```

The bank agrees with you, and the money comes back. Stripe sends `charge.dispute.closed` and `charge.dispute.funds_reinstated`. An inquiry ends without a chargeback.

### isLost() <Badge type="info" text="Since 0.5.0" /> {#dispute-is-lost}

```php
public function isLost(): void
```

The cardholder keeps the money, and Stripe sends `charge.dispute.closed`. An inquiry becomes a chargeback, which can still be won.

### warnOfFraud() <Badge type="info" text="Since 0.5.0" /> {#warn-of-fraud}

```php
public function warnOfFraud(string $payment): WebhookEvent
```

The bank warns that a payment is [probably fraud](https://docs.stripe.com/disputes/prevention/fraud-indicators#early-fraud-warnings), which often comes before a dispute. `$payment` is the ID of the payment or of its charge.

**Returns** the event `radar.early_fraud_warning.created`.

### openReview() <Badge type="info" text="Since 0.5.0" /> {#open-review}

```php
public function openReview(string $payment): WebhookEvent
```

A payment waits for somebody to [look at it](https://docs.stripe.com/radar/reviews). Approve it through stripe-php, or refund it. `$payment` is the ID of the payment or of its charge.

**Returns** the event `review.opened`.

## Balance, payouts and top-ups

### fundsBecomeAvailable() <Badge type="info" text="Since 0.5.0" /> {#funds-become-available}

```php
public function fundsBecomeAvailable(?string $account = null): void
```

The [days pass](https://docs.stripe.com/payouts#standard-payout-timing) after which Stripe lets an account use the money of its payments. Until then a transfer or payout fails with `balance_insufficient`. Stripe sends `balance.available`.

`$account` is a connected account. Null is your own.

### payout() <Badge type="info" text="Since 0.5.0" /> {#payout}

```php
public function payout(string $id): PayoutTimes
```

A payout from a Stripe balance to a bank account. `$id` is the ID of the payout. `PayoutTimes` has the two methods below. For payouts from a financial account, see [`outboundPayment()`](./v2#outbound-payment).

### arrives() <Badge type="info" text="Since 0.5.0" /> {#payout-arrives}

```php
public function arrives(): void
```

The money is in the bank account. Stripe sends `payout.updated` and `payout.paid`.

### fails() <Badge type="info" text="Since 0.5.0" /> {#payout-fails}

```php
public function fails(string $code = 'no_account'): void
```

The bank sends the money back, which can also happen some days after the payout was paid. `$code` is one of the [failure codes](#bank-failure-codes). Stripe sends `payout.failed`, and for a connected account `account.external_account.updated`.

### topUp() <Badge type="info" text="Since 0.5.0" /> {#top-up}

```php
public function topUp(string $id): TopUpTimes
```

A [top-up](https://docs.stripe.com/connect/top-ups) of your Stripe balance. `$id` is the ID of the top-up. `TopUpTimes` has the two methods below.

### succeeds() <Badge type="info" text="Since 0.5.0" /> {#top-up-succeeds}

```php
public function succeeds(): void
```

The money is in your Stripe balance. Stripe sends `topup.succeeded`.

### fails() <Badge type="info" text="Since 0.5.0" /> {#top-up-fails}

```php
public function fails(string $code = 'insufficient_funds'): void
```

The bank refuses the top-up. `$code` is one of the [failure codes](#bank-failure-codes). Stripe sends `topup.failed`.

### Bank failure codes

Payouts and top-ups fail with `account_closed`, `account_frozen`, `bank_account_restricted`, `bank_ownership_changed`, `could_not_process`, `debit_not_authorized`, `declined`, `expired_card`, `incorrect_account_holder_name`, `insufficient_funds`, `invalid_account_number`, `invalid_currency`, `no_account` or `unsupported_card`.
