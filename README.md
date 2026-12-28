# stripe-fake

Test your Stripe code in Pest or PHPUnit through the real `stripe/stripe-php` library, with no network, no Stripe account and no extra server.

Your application keeps using `StripeClient`. The fake replaces only stripe-php's HTTP client, so stripe-php still builds its own objects and throws its own exceptions.

> **This does not replace a check in Stripe test mode before you release.** The fake follows Stripe's documentation. It is not Stripe.
>
> PaymentIntents, refunds, customers, saved cards, SetupIntents and their webhook events were compared with Stripe test mode on 28 December 2026, and the fake was then corrected to match. Browser payments, the `processing` status, connected accounts, expired authorisations, failed connections and rate limits were not compared.
>
> **Status: early.** Names and behaviour may still change before version 1.0. A stripe-php version is listed as supported only once the full suite passes on it in GitHub Actions.

This is an unofficial package. It is not affiliated with or endorsed by Stripe or Pest.

## Installation

You need PHP 8.3 or later and one of the [stripe-php versions below](#versions).

```bash
composer require --dev jonobuilds/stripe-fake
```

If Composer cannot find the package, it is not on Packagist yet. Add the repository first:

```bash
composer config repositories.stripe-fake vcs https://github.com/jonobuilds/stripe-fake
composer require --dev jonobuilds/stripe-fake
```

Pest finds the plugin by itself, and Laravel needs no setup. PHPUnit needs one trait, which the next section describes.

## Quick start

```php
use JonoBuilds\StripeFake\StripeFake;

it('takes the money when the order ships', function () {
    $stripe = StripeFake::install();

    $payment = app(Checkout::class)->authorise(10000, 'gbp', 'pm_card_visa');
    app(Checkout::class)->ship($payment);

    expect($stripe)
        ->toHaveCaptured(10000, 'gbp')
        ->toHaveCapturedTimes(1);
});
```

Everything resets after each test. In PHPUnit, add the `JonoBuilds\StripeFake\PHPUnit\CleansUpStripeFake` trait to your test case and use `$stripe->captured('gbp')`, `$stripe->timesCaptured()`, `$stripe->refunded('gbp')` and `$stripe->timesRefunded()`. Pest tests kept outside the main tests directory need the trait too.

## Laravel Boost

The package includes a guideline and a skill for [Laravel Boost](https://laravel.com/docs/boost), so that AI assistants test with the fake and do not mock `StripeClient`. `php artisan boost:install` offers them, and so does `php artisan boost:update` if you already use Boost.

## Scenarios

Stripe reports problems in two ways, and your code has to handle both: an error response, which stripe-php throws, and a normal response whose `status` says the payment is not complete.

<!-- #region outcomes -->

### A declined card (402, throws `CardException`)

```php
$stripe->nextConfirmation()->declines('insufficient_funds');
```

Stripe's own test cards, such as `pm_card_visa_chargeDeclined`, work too.

### Authentication needed (200, status `requires_action`)

```php
$stripe->nextConfirmation()->requiresAction();
```

Nothing is thrown, so check the status. With `off_session` set, Stripe answers with a 402 and `authentication_required` instead, and so does the fake.

### The customer pays in the browser

With Stripe.js your application makes no request, and learns the result by looking the payment up.

```php
$stripe->browser($id)->pays();
$stripe->browser($id)->declines('insufficient_funds');
$stripe->browser($id)->leaves();                  // during authentication: requires_action
$stripe->browser($id)->completesAuthentication(); // after requires_action
$stripe->browser($id)->failsAuthentication();     // after requires_action
$stripe->browser($id)->staysProcessing();
```

A lookup never throws because a payment was declined. It returns `requires_payment_method`, with the reason in `last_payment_error`.

### A payment that takes days (200, status `processing`)

```php
$stripe->nextConfirmation()->staysProcessing();

// Later, once your code has seen that the payment is not complete:
$stripe->lastPayment()->settles();
$stripe->lastPayment()->failsToSettle();
```

The money counts as captured only once it settles. `lastPayment()` is the payment attempted last.

### A refused capture

```php
$stripe->nextCapture()->isRejected();
```

The authorisation has expired. No money is taken and the payment becomes `canceled`.

### Refunds

Refunds work without any planning. Stripe's rules apply: several partial refunds are allowed, but never more than was captured.

```php
$stripe->nextRefund()->isRejected('charge_already_refunded'); // 400, throws InvalidRequestException
$stripe->nextRefund()->staysPending();                        // 200, status pending
```

### A refund that fails later

Stripe can report a refund as `succeeded` and still mark it as `failed` days afterwards. Nothing is thrown, so your code learns of it from a webhook or by looking the refund up.

```php
$stripe->lastRefund()->fails('lost_or_stolen_card');
$stripe->lastRefund()->succeeds(); // only for a pending refund
```

A pending or failed refund does not count as refunded. `pm_card_pendingRefund` and `pm_card_refundFail` work too, but time does not pass in a test, so call `succeeds()` or `fails()` yourself.

### Saving a card and charging it later

Customers and cards are remembered, so your code can save a card in one step and charge it in another. This needs no planning.

```php
$customer = $client->customers->create(['email' => 'sam@example.com']);
$card = $client->paymentMethods->attach('pm_card_visa', ['customer' => $customer->id]);

$client->paymentIntents->create([
    'amount' => 2500, 'currency' => 'gbp', 'customer' => $customer->id,
    'payment_method' => $card->id, 'off_session' => true, 'confirm' => true,
]);
```

Here `$client` is your own `StripeClient`. A card can also be saved with a SetupIntent, or by a payment with `setup_future_usage`. Either way it is attached only once that succeeds.

A card that belongs to another customer, or that was detached, is never charged. stripe-php throws `InvalidRequestException`. A card used without a customer cannot be used a second time.

### Setting up a card with a SetupIntent

```php
$stripe->nextSetup()->declines('insufficient_funds'); // 402, throws CardException
$stripe->nextSetup()->requiresAction();               // 200, status requires_action
$stripe->nextSetup()->succeedsButLosesResponse();     // the card is saved, but your code never hears of it
```

When the customer saves the card in the browser, your code learns of it by looking the SetupIntent up:

```php
$stripe->browserSetup($id)->savesCard();
$stripe->browserSetup($id)->declines('insufficient_funds');
$stripe->browserSetup($id)->leaves();                  // during authentication: requires_action
$stripe->browserSetup($id)->completesAuthentication(); // after requires_action
$stripe->browserSetup($id)->failsAuthentication();     // after requires_action
```

### Test cards for saved cards

| Test card | What it does |
| --- | --- |
| `pm_card_chargeCustomerFail` | can be attached, but every charge is declined |
| `pm_card_authenticationRequired` | always asks for authentication, so off-session charges fail with `authentication_required` |
| `pm_card_authenticationRequiredOnSetup` | the same, until it has been set up for off-session use |
| `pm_card_authenticationRequiredSetupForOffSession` | off-session charges succeed, and on-session ones ask for authentication |

<!-- #endregion outcomes -->

### Webhooks

<!-- #region webhooks -->

The fake keeps the events that Stripe would have sent. It delivers nothing, so sign an event and send it to your own webhook route:

```php
$webhook = $stripe->lastEvent('payment_intent.succeeded')->signedWith('whsec_test');

$webhook->payload;   // the request body, to send unchanged
$webhook->signature; // the Stripe-Signature header
```

The secret must be the one that your application checks with. The result passes `Stripe\Webhook::constructEvent()`. In a Laravel test, for example:

```php
$this->call('POST', '/stripe/webhook', server: [
    'HTTP_STRIPE_SIGNATURE' => $webhook->signature,
    'CONTENT_TYPE' => 'application/json',
], content: $webhook->payload)->assertOk();
```

What happens later returns its event directly:

```php
$stripe->lastRefund()->fails('lost_or_stolen_card'); // refund.failed
$stripe->lastRefund()->succeeds();                   // refund.updated
$stripe->lastPayment()->settles();                   // payment_intent.succeeded
$stripe->lastPayment()->failsToSettle();             // payment_intent.payment_failed
```

On stripe-php 12.8.1 both refund events are `charge.refund.updated`, because its API version has no `refund.*` events for card refunds.

- **Order and repeats:** Stripe may send events twice or in another order. `$stripe->events()` lists them all, so a test can do the same.
- **Old signatures:** `signedWith('whsec_test', time() - 600)` is refused by stripe-php as too old.
- **Later changes:** an event keeps the object as it was at that moment.

These events are built:

| Object | Events |
| --- | --- |
| PaymentIntent | `created`, `succeeded`, `payment_failed`, `requires_action`, `processing`, `amount_capturable_updated`, `canceled` |
| SetupIntent | `created`, `succeeded`, `setup_failed`, `requires_action` |
| Customer | `created`, `updated`, `deleted` |
| PaymentMethod | `attached`, `detached` |
| Refund | `created`, `updated`, `failed`, and `charge.refund.updated` |

Asking for any other type fails with an explanation. Describe the event yourself if you need one:

```php
$stripe->customEvent('invoice.paid', ['id' => 'in_123', 'object' => 'invoice', 'total' => 500]);
```

<!-- #endregion webhooks -->

<!-- #region more-outcomes -->

### Connected accounts

Each account that you name with `stripe_account` has its own payments, refunds, customers, cards and idempotency keys. Expectations check your own account unless you name another, so money taken on the wrong account fails the test.

```php
expect($stripe)->toHaveCaptured(10000, 'gbp', account: 'acct_123');
```

The fake accepts any account ID. It does not check that the account exists or is connected to you.

### Stripe did the work, but the response was lost

```php
$stripe->nextConfirmation()->succeedsButLosesResponse();
$stripe->nextCapture()->succeedsButLosesResponse();
$stripe->nextRefund()->succeedsButLosesResponse();
```

stripe-php throws `ApiConnectionException`, although the money has moved. Repeating the call with the same idempotency key returns the saved answer. Repeating a payment without a key charges twice, and `toHaveCapturedTimes(1)` fails. A partial refund is repeated in the same way.

### Stripe never received the request, or refused it as one too many

```php
$stripe->nextRequest()->losesConnectionBeforeSending(); // throws ApiConnectionException
$stripe->nextRequest()->isRateLimited();                // 429, throws RateLimitException
```

This applies to the next request of any kind, including one that only reads. Nothing happens at Stripe, and nothing is saved for the idempotency key, so your code can send the same request again.

A connection that fails before sending and a lost response throw the same exception, because your code cannot know which of the two happened. Test both: the first must be tried again, and the second must not charge twice.

### An endpoint the fake does not support

The test fails, even if your code catches the exception. Register a response if you need one:

```php
$stripe->respondTo('POST', '/v1/products', ['id' => 'prod_1', 'object' => 'product'], status: 200);
```

<!-- #endregion more-outcomes -->

## Expectations

<!-- #region expectations -->

| Expectation | Passes when |
| --- | --- |
| `toHaveCaptured(10000, 'gbp')` | exactly this total was captured in this currency |
| `toHaveCapturedTimes(1)` | money was captured this many times, in any currency |
| `toHaveRefunded(2500, 'gbp')` | exactly this total was refunded in this currency |
| `toHaveRefundedTimes(1)` | this many refunds succeeded, in any currency |
| `toHaveSentNothing()` | your code made no request to Stripe |

Automatic captures count. Amounts are in the smallest currency unit. `$stripe->requests()` returns every request that your code made, including those that never reached Stripe, with the API key hidden, and `$stripe->captures()` and `$stripe->refunds()` return every capture and refund, on every account.

Planned outcomes are used in order. One that is never used fails the test.

<!-- #endregion expectations -->

## Supported endpoints

<!-- #region supported-endpoints -->

| Endpoint | Notes |
| --- | --- |
| `POST /v1/payment_intents` | with or without `confirm` |
| `GET /v1/payment_intents/{id}` | without parameters |
| `POST /v1/payment_intents/{id}` | amount, currency, capture method, payment method, customer, `setup_future_usage` and descriptive fields. After an attempt, only `metadata` and `description` |
| `POST /v1/payment_intents/{id}/cancel` | not while `processing`, because that depends on the payment method |
| `POST /v1/payment_intents/{id}/confirm` | `payment_method`, `off_session`, `return_url`, `setup_future_usage` |
| `POST /v1/payment_intents/{id}/capture` | `amount_to_capture`, `metadata` |
| `POST /v1/refunds` | `payment_intent` or `charge`, `amount`, `reason`, `metadata` |
| `GET /v1/refunds/{id}` | without parameters |
| `POST /v1/refunds/{id}` | `metadata` |
| `POST /v1/refunds/{id}/cancel` | always an error, because Stripe cancels card refunds only in the Dashboard |
| `POST /v1/customers` | `address`, `description`, `email`, `invoice_settings[default_payment_method]`, `metadata`, `name`, `payment_method`, `phone` |
| `GET /v1/customers/{id}` | without parameters. A deleted customer is returned with `deleted: true` |
| `POST /v1/customers/{id}` | the same fields as create, except `payment_method` |
| `DELETE /v1/customers/{id}` | the customer's cards can no longer be used |
| `GET /v1/payment_methods/{id}` | without parameters. The name of a test card returns a new card |
| `POST /v1/payment_methods/{id}/attach` | `customer` |
| `POST /v1/payment_methods/{id}/detach` | permanent, as in Stripe |
| `POST /v1/setup_intents` | with or without `confirm` |
| `GET /v1/setup_intents/{id}` | without parameters |
| `POST /v1/setup_intents/{id}/confirm` | `payment_method`, `return_url` |

A parameter that Stripe does not know gets Stripe's error. One that Stripe knows but the fake does not support fails the test.

<!-- #endregion supported-endpoints -->

## Versions

<!-- #region versions -->

| stripe-php | Stripe API version | Status |
| --- | --- | --- |
| 12.8.1 | 2023-08-16 | supported |
| 24.0.0 | 2026-12-16.endive | supported |
| 17.4 to 23 | | planned |

GitHub Actions runs the full suite on both, with the network blocked: Pest 3 on PHP 8.3, Pest 4 on PHP 8.4 and Pest 5 on PHP 8.5.

<!-- #endregion versions -->

## Where Stripe differs from its documentation

<!-- #region differences -->

The fake follows what Stripe test mode did, not the documentation, in these cases:

| Situation | What Stripe does |
| --- | --- |
| `payment_method_types` on 2026-12-16.endive | 400 without the documented code |
| Declines for `expired_card`, `incorrect_cvc` and `processing_error` | a decline code as well as the error code |
| Changing `metadata` or `description` on a canceled payment | allowed |
| Changing the amount while authentication waits | allowed, and the payment goes back to `requires_confirmation` |
| A payment whose card was detached before it was confirmed | 400 `payment_method_unexpected_state`, and the payment loses its card |
| A card of another customer | 400 without a code. A payment without any customer gets `parameter_missing` for `source` |
| A card whose customer was deleted | still returned, with the customer's ID. It can be detached, but not attached or charged: 400 without a code |
| A payment whose customer was deleted before it was confirmed | 400 without a code, even with a new card, and the payment stays as it was |
| A SetupIntent whose customer was deleted | 400 without a code for a saved card, but a new card succeeds |
| A card that has paid or was declined, and is not attached to a customer | it cannot be used again, even for the same payment: 400 without a code |
| A card that was set up without a customer | it can only be attached to one: 400 without a code for anything else |
| Choosing a default card that is not attached | 400 without a code |
| Deleting a customer twice | 404, although updating a deleted customer is 400 |
| Setting up `pm_card_chargeCustomerFail` | succeeds, although every payment is then declined |
| Last four digits of `pm_card_amex`, `pm_card_discover` and `pm_card_jcb` | not those of the card numbers it lists |
| `payment_intent.created` | never shows the payment method, even when the payment was created with one or confirmed at once |
| `setup_intent.created` | shows the result of the attempt when the setup was confirmed at once |
| Fields of a Customer | no `next_invoice_sequence` |
| Fields of a PaymentIntent | a few more than its OpenAPI specification lists. The fake leaves them out |

<!-- #endregion differences -->

## Not confirmed against Stripe

<!-- #region unconfirmed -->

| Situation | What the fake answers | Why it is uncertain |
| --- | --- | --- |
| Capturing after the authorisation expired | 400 `charge_expired_for_capture`, with no `cancellation_reason` | `capture_charge_authorization_expired` is also documented. The error message says it is unconfirmed |
| Failed authentication, or a payment that fails to settle | `last_payment_error` has the documented code and the type `invalid_request_error` | the type is not documented |
| Changing other fields after a payment attempt, except the amount of an authorised or paid payment, which is an error | the test fails | the documentation does not say which fields can still change |
| Refunding money again after its refund failed | the test fails | the documentation does not say whether that is possible |
| Using a card again while another payment or setup with it is unfinished, or after its authentication failed | the test fails | not documented. A saved card can be used again |
| Confirming with a card that Stripe refuses | the error describes the payment | seen in test mode only for the card of another customer, one that has paid and one that was declined |
| The `type` of a rate limit error | `invalid_request_error` | the code and the header are documented, the type is not |
| Events of browser payments and setups | their `request` is empty | Stripe.js makes a request of its own, which the fake does not have |
| Paying on session with `pm_card_authenticationRequiredOnSetup` after setup | the test fails | Stripe's two tables of test cards disagree |

Most error messages are the fake's own wording.

<!-- #endregion unconfirmed -->

## What it does not test

<!-- #region limits -->

- **Retries.** stripe-php's own HTTP client makes them, and the fake replaces it. The fake makes one attempt and adds no automatic idempotency key. Each recorded request shows how many retries were configured.
- Minimum and maximum amounts, multicapture, overcapture and `expand`.
- Listing or searching, including the cards of a customer.
- Updating or cancelling a SetupIntent, and creating or updating a PaymentMethod.
- Subscriptions, invoices, sources and a customer's balance, shipping and tax details.
- Application fees, transfers, `on_behalf_of` and the `Stripe-Context` header.
- Delivering webhooks, or sending them again when your application does not answer.
- Events of a charge, such as `charge.succeeded` and `charge.refunded`, which Stripe sends as well. Use `customEvent()`.
- The refund that Stripe creates when an authorised payment is canceled, and its events.
- The `refund.updated` events that Stripe sends when it adds a reference number to a refund.
- The `context` of an event. The `api_version` is that of stripe-php, while a real endpoint may be set to another.
- Bank debit test payment methods, such as `pm_usBankAccount_success`. Use `staysProcessing()`.
- Details inside objects, such as the card in `last_payment_error`, or a refund's `destination_details`.
- Streaming requests, which are refused.

If a test fails for its own reason and also had a hidden Stripe problem, the problem is printed below the failure. Parallel runs do not show that note, so run the test on its own to see it.

Live keys are refused, and no full key is ever printed.

<!-- #endregion limits -->

## Development

```bash
composer check
```

This runs the formatter check, static analysis and the tests. Responses are checked against trimmed copies of Stripe's OpenAPI specification in `tests/Fixtures/openapi`, which `php tools/build-openapi-fixtures.php` rebuilds.

### Contract tests

These run the same scenarios against Stripe test mode and the fake, and fail where the two differ. They are not part of the normal suite.

They read a test key from the `STRIPE_CONTRACT_TEST_KEY` environment variable. Without it they are skipped, and anything but an `sk_test_` or `rk_test_` key is refused. They create small test payments, test customers and SetupIntents in that account, and do not remove them.

To enter the key without leaving it in your shell history (zsh):

```bash
read -rs "STRIPE_CONTRACT_TEST_KEY?Stripe test key: " && export STRIPE_CONTRACT_TEST_KEY
```

```bash
composer test:contract
```

Events are read from Stripe's Events API, so no public webhook address is needed. A key with restricted access also needs to be able to read events.

They do not check connected accounts, a refund that fails later, browser payments, the `processing` status, an expired authorisation, which takes days, a failed connection or a rate limit.

## Licence

MIT. See [LICENSE](LICENSE).
