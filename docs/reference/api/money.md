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

```php
public function captured(string $currency, ?string $account = null): int
```

**Returns** the total captured in one currency, in its smallest unit. Automatic captures count, and refunds are not taken off.

| Parameter | Meaning |
| --- | --- |
| `$currency` | In lowercase, as Stripe writes it, such as `'gbp'`. |
| `$account` | A connected account, such as `'acct_123'`. Your own account when null. |

```php
self::assertSame(10000, $stripe->captured('gbp'));
```

**Throws** [`StripeFakeException`](./exceptions#stripe-fake-exception) when the currency is not three lowercase letters.

### timesCaptured() {#times-captured}

```php
public function timesCaptured(?string $account = null): int
```

**Returns** how many times money was captured, in any currency.

### refunded() {#refunded}

```php
public function refunded(string $currency, ?string $account = null): int
```

**Returns** the total refunded in one currency, in its smallest unit. Pending and failed refunds do not count. The parameters are those of [`captured()`](#captured).

### timesRefunded() {#times-refunded}

```php
public function timesRefunded(?string $account = null): int
```

**Returns** how many refunds have succeeded and not failed since, in any currency.

## Lists

### captures() {#captures}

```php
public function captures(): array
```

**Returns** a list of [`Capture`](#capture), one for every time that money was taken, on every account.

### refunds() {#refunds}

```php
public function refunds(): array
```

**Returns** a list of [`RefundRecord`](#refund-record), one for every refund on every account, including those that are pending or have failed.

### requests() {#requests}

```php
public function requests(): array
```

**Returns** a list of [`RecordedRequest`](#recorded-request), one for every request that your code made, in order. Requests that lost their connection or were refused are there too.

```php
$request = $stripe->requests()[0];

$request->method;           // POST
$request->path;             // /v1/payment_intents
$request->params['amount']; // '10000', a string as it is sent
$request->idempotencyKey;   // order-1001
```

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
| `$paymentIntent` | `string` | The ID of the payment. |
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
| `$configuredRetries` | `int` | How many retries stripe-php was set to make. The fake makes none. |
| `$wouldHaveAutomaticIdempotencyKey` | `bool` | True when stripe-php would have added a key of its own. The fake does not add one. |
| `$uploads` | `array` | The name and size of each uploaded file, by parameter. |

### header() {#recorded-request-header}

```php
public function header(string $name): ?string
```

**Returns** the value of a header, or null. Capitals in the name make no difference.

### account() {#recorded-request-account}

```php
public function account(): ?string
```

**Returns** the connected account that the request was made for, or null for your own.
