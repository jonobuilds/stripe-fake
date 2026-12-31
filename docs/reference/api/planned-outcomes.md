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

[Payments](/guide/payments) explains when each of them happens at Stripe.

## Payments

### nextConfirmation() {#next-confirmation}

The `nextConfirmation` method chooses how the next confirmation of a payment ends, whichever test card is used. Call one of the four methods below on what it returns:

```php
$stripe->nextConfirmation()->declines('insufficient_funds');
```

```php [Signature]
public function nextConfirmation(): NextConfirmation
```

### nextConfirmation()->declines() {#next-confirmation-declines}

The `declines` method makes the bank decline the payment. Stripe answers 402, and stripe-php throws a `CardException`:

```php
$stripe->nextConfirmation()->declines('insufficient_funds');
```

```php [Signature]
public function declines(string $declineCode = 'generic_decline'): void
```

`$declineCode` is one of the [decline codes](./planned-outcomes#decline-codes).

### nextConfirmation()->requiresAction() {#next-confirmation-requires-action}

The `requiresAction` method makes the bank ask for [authentication](https://docs.stripe.com/payments/3d-secure/authentication-flow). Stripe answers 200 with the status `requires_action`, so nothing is thrown:

```php
$stripe->nextConfirmation()->requiresAction();
```

```php [Signature]
public function requiresAction(): void
```

With `off_session` set, Stripe answers 402 with `authentication_required` instead.

Continue with [`browser()`](./customers#browser), as the customer does.

### nextConfirmation()->staysProcessing() {#next-confirmation-stays-processing}

The `staysProcessing` method makes a payment take days, like a bank debit. Stripe answers 200 with the status `processing`. Nothing is thrown, and no money has arrived:

```php
$stripe->nextConfirmation()->staysProcessing();
```

```php [Signature]
public function staysProcessing(): void
```

Finish the payment with [`lastPayment`](./later#last-payment).

### nextConfirmation()->succeedsButLosesResponse() {#next-confirmation-succeeds-but-loses-response}

The `succeedsButLosesResponse` method confirms the payment, but the answer never arrives. The money is taken unless capture is manual, and stripe-php throws an `ApiConnectionException`:

```php
$stripe->nextConfirmation()->succeedsButLosesResponse();
```

```php [Signature]
public function succeedsButLosesResponse(int $times = 1): void
```

`$times` <Badge type="info" text="Since 0.17.0" /> is how many answers get lost, for an application that [tries again by itself](/guide/connection-problems#automatic-retries).

## Saving a card

### nextSetup() {#next-setup}

The `nextSetup` method chooses how the next confirmation of a SetupIntent ends, whichever test card is used. Call one of the three methods below on what it returns:

```php
$stripe->nextSetup()->requiresAction();
```

```php [Signature]
public function nextSetup(): NextSetup
```

### nextSetup()->declines() {#next-setup-declines}

The `declines` method makes the bank decline the card. Stripe answers 402, and stripe-php throws a `CardException`:

```php
$stripe->nextSetup()->declines('insufficient_funds');
```

```php [Signature]
public function declines(string $declineCode = 'generic_decline'): void
```

`$declineCode` is one of the [decline codes](./planned-outcomes#decline-codes).

### nextSetup()->requiresAction() {#next-setup-requires-action}

The `requiresAction` method makes the bank ask for authentication. Stripe answers 200 with the status `requires_action`, so nothing is thrown, and the card is not saved yet:

```php
$stripe->nextSetup()->requiresAction();
```

```php [Signature]
public function requiresAction(): void
```

Continue with [`browserSetup`](./customers#browser-setup).

### nextSetup()->succeedsButLosesResponse() {#next-setup-succeeds-but-loses-response}

The `succeedsButLosesResponse` method saves the card, but the answer never arrives. stripe-php throws an `ApiConnectionException`:

```php
$stripe->nextSetup()->succeedsButLosesResponse();
```

```php [Signature]
public function succeedsButLosesResponse(int $times = 1): void
```

`$times` <Badge type="info" text="Since 0.17.0" /> is how many answers get lost, for an application that [tries again by itself](/guide/connection-problems#automatic-retries).

## Captures

### nextCapture() {#next-capture}

The `nextCapture` method chooses how the next capture request ends. Automatic captures are not affected. Call one of the two methods below on what it returns:

```php
$stripe->nextCapture()->isRejected();
```

```php [Signature]
public function nextCapture(): NextCapture
```

### nextCapture()->isRejected() {#next-capture-is-rejected}

The `isRejected` method makes a capture come too late, after the [authorisation has expired](https://docs.stripe.com/payments/place-a-hold-on-a-payment-method). No money is taken, and stripe-php throws an `InvalidRequestException`:

```php
$stripe->nextCapture()->isRejected();
```

```php [Signature]
public function isRejected(): void
```

The payment becomes `canceled`, so trying again fails too.

### nextCapture()->succeedsButLosesResponse() {#next-capture-succeeds-but-loses-response}

The `succeedsButLosesResponse` method takes the money, but the answer never arrives. stripe-php throws an `ApiConnectionException`:

```php
$stripe->nextCapture()->succeedsButLosesResponse();
```

```php [Signature]
public function succeedsButLosesResponse(int $times = 1): void
```

`$times` <Badge type="info" text="Since 0.17.0" /> is how many answers get lost, for an application that [tries again by itself](/guide/connection-problems#automatic-retries).

## Refunds

### nextRefund() {#next-refund}

The `nextRefund` method chooses how the next refund request ends. Call one of the three methods below on what it returns:

```php
$stripe->nextRefund()->staysPending();
```

```php [Signature]
public function nextRefund(): NextRefund
```

For what happens to a refund afterwards, see [`lastRefund`](./later#last-refund).

### nextRefund()->isRejected() {#next-refund-is-rejected}

The `isRejected` method makes Stripe refuse the refund, as when somebody has already refunded the payment in the Dashboard. No money moves, and stripe-php throws an `InvalidRequestException`:

```php
$stripe->nextRefund()->isRejected('charge_already_refunded');
```

```php [Signature]
public function isRejected(string $code = 'charge_already_refunded'): void
```

Refunding the same payment again fails in the same way.

`$code` is `charge_already_refunded`, `charge_disputed` or `refund_disputed_payment`. Any other **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception).

### nextRefund()->staysPending() {#next-refund-stays-pending}

The `staysPending` method makes Stripe accept the refund with the status `pending`. No money has moved yet:

```php
$stripe->nextRefund()->staysPending();
```

```php [Signature]
public function staysPending(): void
```

Finish it with [`lastRefund`](./later#last-refund).

### nextRefund()->succeedsButLosesResponse() {#next-refund-succeeds-but-loses-response}

The `succeedsButLosesResponse` method makes the refund, but the answer never arrives. stripe-php throws an `ApiConnectionException`:

```php
$stripe->nextRefund()->succeedsButLosesResponse();
```

```php [Signature]
public function succeedsButLosesResponse(int $times = 1): void
```

`$times` <Badge type="info" text="Since 0.17.0" /> is how many answers get lost, for an application that [tries again by itself](/guide/connection-problems#automatic-retries).

## Any request

### nextRequest() {#next-request}

The `nextRequest` method makes the next request of any kind fail, including one that only reads. Call one of the three methods below on what it returns:

```php
$stripe->nextRequest()->isRateLimited();
```

```php [Signature]
public function nextRequest(): NextRequest
```

### nextRequest()->losesConnectionBeforeSending() {#next-request-loses-connection-before-sending}

The `losesConnectionBeforeSending` method makes the connection fail before the request reaches Stripe. stripe-php throws an `ApiConnectionException`:

```php
$stripe->nextRequest()->losesConnectionBeforeSending();
```

```php [Signature]
public function losesConnectionBeforeSending(int $times = 1): void
```

It is the same exception as when only the response is lost, so your code cannot tell the two apart.

`$times` is how many attempts fail in a row, from 0.14.0 on. stripe-php tries again by itself when your application sets `max_network_retries`.

### nextRequest()->isRateLimited() {#next-request-is-rate-limited}

The `isRateLimited` method makes Stripe answer 429, because there were [too many requests](https://docs.stripe.com/rate-limits). stripe-php throws a `RateLimitException`:

```php
$stripe->nextRequest()->isRateLimited();
```

```php [Signature]
public function isRateLimited(): void
```

### nextRequest()->hasServerError() <Badge type="info" text="Since 0.14.0" /> {#next-request-has-server-error}

The `hasServerError` method makes something go wrong [at Stripe](https://docs.stripe.com/error-low-level#server-errors). stripe-php throws an `ApiErrorException`:

```php
$stripe->nextRequest()->hasServerError();
$stripe->nextRequest()->hasServerError(503, afterTheWork: true);
```

```php [Signature]
public function hasServerError(int $status = 500, bool $afterTheWork = false): void
```

| Parameter | Meaning |
| --- | --- |
| `$status` | From 500 to 599. |
| `$afterTheWork` | Stripe did what the request asks for, and failed after that. Your code cannot tell. |

Stripe repeats the error for the same idempotency key.

## Decline codes

Every `$declineCode` on these pages is one of [Stripe's decline codes](https://docs.stripe.com/declines/codes). Any other **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception).

These have an error code of their own: `authentication_required`, `expired_card`, `incorrect_cvc` and `processing_error`.

With all others, the error code is `card_declined`, and the code below is in `decline_code`:

`approve_with_id`, `call_issuer`, `card_not_supported`, `card_velocity_exceeded`, `currency_not_supported`, `do_not_honor`, `duplicate_transaction`, `fraudulent`, `generic_decline`, `incorrect_pin`, `insufficient_funds`, `invalid_account`, `invalid_amount`, `invalid_pin`, `issuer_not_available`, `lost_card`, `merchant_blacklist`, `mobile_device_authentication_required`, `new_account_information_available`, `no_action_taken`, `not_permitted`, `offline_pin_required`, `online_or_offline_pin_required`, `pickup_card`, `pin_try_exceeded`, `reenter_transaction`, `restricted_card`, `revocation_of_all_authorizations`, `revocation_of_authorization`, `security_violation`, `service_not_allowed`, `stolen_card`, `stop_payment_order`, `testmode_decline`, `transaction_not_allowed` and `withdrawal_count_limit_exceeded`.
