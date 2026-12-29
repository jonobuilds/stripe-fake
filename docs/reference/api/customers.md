---
description: What a customer does in the browser, on a Checkout page or with a payment link, where your code makes no request.
outline: deep
pageClass: api-reference
---

# What the customer does

These act for the customer. Your application makes no request, and learns the result by looking the object up or from a [webhook event](./events).

The IDs work whichever account they belong to. A method that does not fit the state of the object **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception) that says why, such as when the customer pays a payment that has succeeded already.

## Paying in the browser

### browser() {#browser}

```php
public function browser(string $paymentIntent): Browser
```

What the customer does with a payment through Stripe.js. `$paymentIntent` is the ID of the payment. `Browser` has the six methods below. The customer pays by card, unless the payment has another payment method already or you name one.

The names of other payment methods are new in 0.9.0.

```php
$stripe->browser($paymentId)->pays();
```

### pays() {#browser-pays}

```php
public function pays(?string $method = null): void
```

The payment goes through, including any authentication. With manual capture the money is only held.

`$method` is the name of a [test card](https://docs.stripe.com/testing#cards), or a type that opens another page: `amazon_pay`, `bancontact`, `eps`, `ideal`, `klarna`, `p24`, `pay_by_bank`, `paypal`, `revolut_pay` or `twint`. When null, the customer pays with what the payment has, or else with a Visa card.

```php
$stripe->browser($paymentId)->pays('klarna');
```

### declines() {#browser-declines}

```php
public function declines(string $declineCode = 'generic_decline'): void
```

The bank declines the card. The payment goes back to `requires_payment_method`, with the reason in `last_payment_error`. `$declineCode` is one of the [decline codes](./planned-outcomes#decline-codes).

### leaves() {#browser-leaves}

```php
public function leaves(?string $method = null): void
```

The bank asks for authentication, and the customer closes the page. The payment stays at `requires_action`. `$method` is the same as for [`pays()`](#browser-pays).

### staysProcessing() {#browser-stays-processing}

```php
public function staysProcessing(?string $account = null): void
```

The customer pays by a method that takes days, such as a direct debit, and the status is `processing`. Finish the payment with [`lastPayment()`](./later#last-payment). Manual capture is not supported.

`$account` is one of Stripe's test accounts, such as `pm_bacsDebit_success`, `pm_sepaDebit_success_de` or `pm_usBankAccount_success`. When null, it is one that fits a payment which takes a single kind of direct debit, or else a card.

### completesAuthentication() {#browser-completes-authentication}

```php
public function completesAuthentication(): void
```

The customer passes the authentication of a payment at `requires_action`. With `confirmation_method=manual` the payment goes back to `requires_confirmation`, and your server has to confirm it again.

### failsAuthentication() {#browser-fails-authentication}

```php
public function failsAuthentication(): void
```

The customer fails the authentication of a payment at `requires_action`. The payment goes back to `requires_payment_method`, with the error code `payment_intent_authentication_failure`.

## Saving a card in the browser

### browserSetup() {#browser-setup}

```php
public function browserSetup(string $setupIntent): BrowserSetup
```

What the customer does to save a card through Stripe.js. `$setupIntent` is the ID of the SetupIntent. `BrowserSetup` has the six methods below.

### savesCard() {#browser-setup-saves-card}

```php
public function savesCard(): void
```

The card is saved, including any authentication.

### savesBankAccount() <Badge type="info" text="Since 0.9.0" /> {#browser-setup-saves-bank-account}

```php
public function savesBankAccount(string $account): void
```

The customer enters a bank account and agrees to the mandate for direct debits. `$account` is one of Stripe's test accounts, such as `pm_bacsDebit_success`. For Bacs only a page of Stripe can do this, so your server cannot confirm such a setup itself.

### declines() {#browser-setup-declines}

```php
public function declines(string $declineCode = 'generic_decline'): void
```

The bank declines the card, and it is not saved. `$declineCode` is one of the [decline codes](./planned-outcomes#decline-codes).

### leaves() {#browser-setup-leaves}

```php
public function leaves(): void
```

The bank asks for authentication, and the customer closes the page. The setup stays at `requires_action`.

### completesAuthentication() {#browser-setup-completes-authentication}

```php
public function completesAuthentication(): void
```

The customer passes the authentication of a setup at `requires_action`, and the card is saved.

### failsAuthentication() {#browser-setup-fails-authentication}

```php
public function failsAuthentication(): void
```

The customer fails the authentication of a setup at `requires_action`. The error code is `setup_intent_authentication_failure`.

## Checkout and payment links

### checkout() <Badge type="info" text="Since 0.5.0" /> {#checkout}

```php
public function checkout(string $session): CheckoutPage
```

The page of a Checkout Session. `$session` is its ID. `CheckoutPage` has the six methods below, and the ID of the session in its read-only property `$id`.

```php
$stripe->checkout($session->id)->completes();
```

### openPaymentLink() <Badge type="info" text="Since 0.5.0" /> {#open-payment-link}

```php
public function openPaymentLink(string $link): CheckoutPage
```

A customer opens a payment link. `$link` is its ID. Each call makes a new Checkout Session, whose ID is in `$id` of the page.

```php
$page = $stripe->openPaymentLink($link->id);
$page->completes();

$client->checkout->sessions->retrieve($page->id)->payment_status; // paid
```

### entersPromotionCode() <Badge type="info" text="Since 0.6.0" /> {#checkout-enters-promotion-code}

```php
public function entersPromotionCode(string $code): void
```

The customer enters a promotion code, before `completes()` or `declines()`. It replaces an earlier one. `$code` is what the customer types, such as `SPRING25`, and not the ID of the promotion code.

The session needs `allow_promotion_codes`. A code that Stripe would refuse **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception), because your application would never hear of it.

### choosesShipping() <Badge type="info" text="Since 0.6.0" /> {#checkout-chooses-shipping}

```php
public function choosesShipping(string $rate): void
```

The customer chooses one of the `shipping_options`. `$rate` is the ID of its shipping rate, or its display name. Without this call it is the first option.

### choosesAmount() <Badge type="info" text="Since 0.6.0" /> {#checkout-chooses-amount}

```php
public function choosesAmount(int $amount): void
```

The customer chooses what to pay for a price with `custom_unit_amount`. `$amount` is in the smallest unit of the currency. Without this call it is the preset amount of the price.

### completes() <Badge type="info" text="Since 0.5.0" /> {#checkout-completes}

```php
public function completes(?string $card = 'pm_card_visa', array $details = []): void
```

The customer fills in the page and pays, starts the subscription or saves the card. Any authentication succeeds.

| Parameter | Meaning |
| --- | --- |
| `$card` | The name of a [test card](https://docs.stripe.com/testing#cards), or from 0.9.0 on a test account such as `pm_bacsDebit_success`, or a type that opens another page, such as `klarna`. The page has to offer it. Null when the page asks for none, such as for a free trial with `payment_method_collection=if_required`. |
| `$details` | What the customer fills in, all optional. See below. |

| Key of `$details` | Meaning |
| --- | --- |
| `email` | `customer@example.com` when the session has none either. |
| `name`, `phone` | Text. |
| `address` | The billing address, with `line1`, `line2`, `city`, `state`, `postal_code` and `country`. |
| `shipping` | A `name` and an `address`, which needs a `country`. The session needs `shipping_address_collection`. |
| `custom_fields` | The answers, by the `key` of each field. |

```php
$stripe->checkout($session->id)->completes('pm_card_mastercard', [
    'email' => 'sam@example.com',
    'shipping' => ['name' => 'Sam', 'address' => ['line1' => '1 High Street', 'country' => 'GB']],
]);
```

A test card that banks always decline **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception). Use `declines()` instead.

By direct debit the session is `complete` but `unpaid`. [`lastPayment()`](./later#last-payment) then sends `checkout.session.async_payment_succeeded` or `checkout.session.async_payment_failed`.

### declines() <Badge type="info" text="Since 0.5.0" /> {#checkout-declines}

```php
public function declines(string $declineCode = 'generic_decline'): void
```

The bank declines the card. The page stays open, so the customer can try again with `completes()`. `$declineCode` is one of the [decline codes](./planned-outcomes#decline-codes). A session that takes no payment is not supported.

### expires() <Badge type="info" text="Since 0.5.0" /> {#checkout-expires}

```php
public function expires(): void
```

Nobody paid in time. The session is `expired`, and Stripe sends `checkout.session.expired`.
