---
description: Read what was captured and refunded, and every request that your code made.
outline: deep
pageClass: api-reference
---

# Money and requests

What happened during the test, for your own assertions. In Pest, the [expectations](/reference/expectations) check the same numbers.

Totals and counts are for your own Stripe account unless you name a connected one. The lists hold every account.

## Totals

### captured() {#captured}

The `captured` method returns the total captured in one currency, in its smallest unit. Automatic captures count, and refunds are not taken off:

```php
$this->assertSame(10000, $stripe->captured('gbp'));
```

```php [Signature]
public function captured(string $currency, ?string $account = null): int
```

| Parameter | Meaning |
| --- | --- |
| `$currency` | In lowercase, as Stripe writes it, such as `'gbp'`. |
| `$account` | A connected account, such as `'acct_123'`. Your own account when null. |

**Throws** [`StripeFakeException`](./exceptions#stripe-fake-exception) when the currency is not three lowercase letters.

### timesCaptured() {#times-captured}

The `timesCaptured` method returns how many times money was captured, in any currency:

```php
$this->assertSame(1, $stripe->timesCaptured());
```

```php [Signature]
public function timesCaptured(?string $account = null): int
```

### refunded() {#refunded}

The `refunded` method returns the total refunded in one currency, in its smallest unit. Pending and failed refunds do not count:

```php
$this->assertSame(2500, $stripe->refunded('gbp'));
```

```php [Signature]
public function refunded(string $currency, ?string $account = null): int
```

The parameters are those of [`captured`](#captured).

### timesRefunded() {#times-refunded}

The `timesRefunded` method returns how many refunds have succeeded and not failed since, in any currency:

```php
$this->assertSame(1, $stripe->timesRefunded());
```

```php [Signature]
public function timesRefunded(?string $account = null): int
```

## Lists

### captures() {#captures}

The `captures` method returns a list of [`Capture`](#capture) objects, one for every time that money was taken, on every account:

```php
$stripe->captures()[0]->amount; // 10000
```

```php [Signature]
public function captures(): array
```

### refunds() {#refunds}

The `refunds` method returns a list of [`RefundRecord`](#refund-record) objects, one for every refund on every account. Those that are pending or have failed are there too:

```php
$stripe->refunds()[0]->status; // succeeded
```

```php [Signature]
public function refunds(): array
```

### requests() {#requests}

The `requests` method returns a list of [`RecordedRequest`](#recorded-request) objects, one for every request that your code made, in order:

```php
$request = $stripe->requests()[0];

$request->method;           // POST
$request->path;             // /v1/payment_intents
$request->params['amount']; // '10000', a string as it is sent
$request->idempotencyKey;   // order-1001
```

```php [Signature]
public function requests(): array
```

Requests that lost their connection or were refused are there too.

## Capture {#capture}

Money that was taken, by a capture request or by automatic capture. Read-only.

| Property | Type | Meaning |
| --- | --- | --- |
| `$paymentIntent` | `string` | The ID of the payment. |
| `$amount` | `int` | In the smallest unit of the currency. |
| `$currency` | `string` | Such as `gbp`. |
| `$account` | `?string` | The connected account, or null for your own. |

## RefundRecord {#refund-record}

A refund, with the status it has at the moment of the call to `refunds()`. Read-only.

| Property | Type | Meaning |
| --- | --- | --- |
| `$id` | `string` | The ID of the refund. |
| `$paymentIntent` | `?string` | The ID of the payment. Null for money that a customer had [left with you](/guide/refunds#money-left-with-you). |
| `$amount` | `int` | In the smallest unit of the currency. |
| `$currency` | `string` | Such as `gbp`. |
| `$status` | `string` | `succeeded`, `pending` or `failed`. |
| `$account` | `?string` | The connected account, or null for your own. |

## RecordedRequest {#recorded-request}

One request, as Stripe would have received it. The API key is hidden. Read-only.

| Property | Type | Meaning |
| --- | --- | --- |
| `$method` | `string` | In capitals, such as `POST`. |
| `$path` | `string` | Without the host and the query string. |
| `$params` | `array` | The parameters of the body and of the query string. Values are strings, as they are sent. A POST below `/v2` is JSON, so it keeps its types. |
| `$headers` | `array<string, string>` | By name. See also [`header()`](#recorded-request-header). |
| `$idempotencyKey` | `?string` | The key that your code gave. |
| `$configuredRetries` | `int` | How many retries stripe-php was set to make. The fake makes them too, from 0.14.0 on, and each attempt is a request of its own. |
| `$wouldHaveAutomaticIdempotencyKey` | `bool` | True when stripe-php adds a key of its own, because it may have to try again. |
| `$uploads` | `array` | The name and size of each uploaded file, by parameter. |

### header() {#recorded-request-header}

The `header` method returns the value of a header, or null. Capitals in the name make no difference:

```php
$stripe->requests()[0]->header('Stripe-Version');
```

```php [Signature]
public function header(string $name): ?string
```

### account() {#recorded-request-account}

The `account` method returns the connected account that the request was made for, or null for your own:

```php
$stripe->requests()[0]->account(); // acct_123
```

```php [Signature]
public function account(): ?string
```
