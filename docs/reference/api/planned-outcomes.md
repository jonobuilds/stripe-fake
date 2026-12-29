---
description: Every method that decides how the next payment, setup, capture, refund or request ends.
outline: deep
pageClass: api-reference
---

# Planned outcomes

Everything succeeds unless you plan otherwise. Call these before your code makes the request.

- Several plans for the same kind of request are used in order, one each.
- A plan for a payment, setup, capture or refund waits for an attempt that passes Stripe's checks. A request that Stripe refuses for another reason does not use it up.
- A plan that is never used fails the test.

[Outcomes you can choose](/reference/outcomes) explains when each of them happens at Stripe.

## Payments

### nextConfirmation() {#next-confirmation}

```php
public function nextConfirmation(): NextConfirmation
```

Chooses how the next confirmation of a payment ends, whichever test card is used. `NextConfirmation` has the four methods below.

### declines() {#next-confirmation-declines}

```php
public function declines(string $declineCode = 'generic_decline'): void
```

Stripe answers 402, and stripe-php throws a `CardException`. `$declineCode` is one of the [decline codes](#decline-codes).

```php
$stripe->nextConfirmation()->declines('insufficient_funds');
```

### requiresAction() {#next-confirmation-requires-action}

```php
public function requiresAction(): void
```

The bank asks for [authentication](https://docs.stripe.com/payments/3d-secure/authentication-flow). Stripe answers 200 with the status `requires_action`, so nothing is thrown. With `off_session` set, it answers 402 with `authentication_required` instead.

Continue with [`browser()`](./customers#browser), as the customer does.

### staysProcessing() {#next-confirmation-stays-processing}

```php
public function staysProcessing(): void
```

Stripe answers 200 with the status `processing`, as for bank debits. Nothing is thrown, and no money has arrived. Finish the payment with [`lastPayment()`](./later#last-payment).

### succeedsButLosesResponse() {#next-confirmation-succeeds-but-loses-response}

```php
public function succeedsButLosesResponse(): void
```

Stripe confirms the payment, and takes the money unless capture is manual, but the answer never arrives. stripe-php throws an `ApiConnectionException`.

## Saving a card

### nextSetup() {#next-setup}

```php
public function nextSetup(): NextSetup
```

Chooses how the next confirmation of a SetupIntent ends, whichever test card is used. `NextSetup` has the three methods below.

### declines() {#next-setup-declines}

```php
public function declines(string $declineCode = 'generic_decline'): void
```

Stripe answers 402, and stripe-php throws a `CardException`. `$declineCode` is one of the [decline codes](#decline-codes).

### requiresAction() {#next-setup-requires-action}

```php
public function requiresAction(): void
```

Stripe answers 200 with the status `requires_action`, so nothing is thrown, and the card is not saved yet. Continue with [`browserSetup()`](./customers#browser-setup).

### succeedsButLosesResponse() {#next-setup-succeeds-but-loses-response}

```php
public function succeedsButLosesResponse(): void
```

Stripe saves the card, but the answer never arrives. stripe-php throws an `ApiConnectionException`.

## Captures

### nextCapture() {#next-capture}

```php
public function nextCapture(): NextCapture
```

Chooses how the next capture request ends. Automatic captures are not affected. `NextCapture` has the two methods below.

### isRejected() {#next-capture-is-rejected}

```php
public function isRejected(): void
```

The [authorisation has expired](https://docs.stripe.com/payments/place-a-hold-on-a-payment-method), so no money is taken. stripe-php throws an `InvalidRequestException`. The payment becomes `canceled`, so trying again fails too.

### succeedsButLosesResponse() {#next-capture-succeeds-but-loses-response}

```php
public function succeedsButLosesResponse(): void
```

Stripe takes the money, but the answer never arrives. stripe-php throws an `ApiConnectionException`.

## Refunds

### nextRefund() {#next-refund}

```php
public function nextRefund(): NextRefund
```

Chooses how the next refund request ends. `NextRefund` has the three methods below. For what happens to a refund afterwards, see [`lastRefund()`](./later#last-refund).

### isRejected() {#next-refund-is-rejected}

```php
public function isRejected(string $code = 'charge_already_refunded'): void
```

Stripe refuses the refund, as when somebody has refunded the payment in the Dashboard already. No money moves, and stripe-php throws an `InvalidRequestException`. Refunding the same payment again fails in the same way.

`$code` is `charge_already_refunded`, `charge_disputed` or `refund_disputed_payment`. Any other **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception).

### staysPending() {#next-refund-stays-pending}

```php
public function staysPending(): void
```

Stripe accepts the refund with the status `pending`, and no money has moved yet. Finish it with [`lastRefund()`](./later#last-refund).

### succeedsButLosesResponse() {#next-refund-succeeds-but-loses-response}

```php
public function succeedsButLosesResponse(): void
```

Stripe makes the refund, but the answer never arrives. stripe-php throws an `ApiConnectionException`.

## Any request

### nextRequest() {#next-request}

```php
public function nextRequest(): NextRequest
```

Makes the next request of any kind fail before Stripe does anything, including one that only reads. Your code can send the same request again. `NextRequest` has the two methods below.

### losesConnectionBeforeSending() {#next-request-loses-connection-before-sending}

```php
public function losesConnectionBeforeSending(): void
```

The connection fails before the request reaches Stripe. stripe-php throws an `ApiConnectionException`. It is the same exception as when only the response is lost, so your code cannot tell the two apart.

### isRateLimited() {#next-request-is-rate-limited}

```php
public function isRateLimited(): void
```

Stripe answers 429 because there were [too many requests](https://docs.stripe.com/rate-limits), and stripe-php throws a `RateLimitException`.

## Decline codes

Every `$declineCode` on these pages is one of [Stripe's decline codes](https://docs.stripe.com/declines/codes). Any other **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception).

These have an error code of their own: `authentication_required`, `expired_card`, `incorrect_cvc` and `processing_error`.

With all others, the error code is `card_declined`, and the code below is in `decline_code`:

`approve_with_id`, `call_issuer`, `card_not_supported`, `card_velocity_exceeded`, `currency_not_supported`, `do_not_honor`, `duplicate_transaction`, `fraudulent`, `generic_decline`, `incorrect_pin`, `insufficient_funds`, `invalid_account`, `invalid_amount`, `invalid_pin`, `issuer_not_available`, `lost_card`, `merchant_blacklist`, `mobile_device_authentication_required`, `new_account_information_available`, `no_action_taken`, `not_permitted`, `offline_pin_required`, `online_or_offline_pin_required`, `pickup_card`, `pin_try_exceeded`, `reenter_transaction`, `restricted_card`, `revocation_of_all_authorizations`, `revocation_of_authorization`, `security_violation`, `service_not_allowed`, `stolen_card`, `stop_payment_order`, `testmode_decline`, `transaction_not_allowed` and `withdrawal_count_limit_exceeded`.
