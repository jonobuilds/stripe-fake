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

The `browser` method acts for a customer who pays with Stripe.js. Pass it the ID of the payment, and call one of the six methods below on what it returns:

```php
$stripe->browser($payment->id)->pays();
```

```php [Signature]
public function browser(string $paymentIntent): Browser
```

The customer pays by card, unless the payment has another payment method already or you name one. The names of other payment methods are new in 0.9.0.

### browser()->pays() {#browser-pays}

The `pays` method makes the payment go through, including any authentication. With manual capture the money is only held:

```php
$stripe->browser($payment->id)->pays();
$stripe->browser($payment->id)->pays('klarna'); // or by another method
```

```php [Signature]
public function pays(?string $method = null): void
```

`$method` is the name of a [test card](https://docs.stripe.com/testing#cards), or a [type that opens another page](/guide/payment-methods#all-the-types), such as `klarna`. When null, the customer pays with what the payment has, or else with a Visa card.

### browser()->declines() {#browser-declines}

The `declines` method makes the bank decline the card. The payment goes back to `requires_payment_method`, with the reason in `last_payment_error`:

```php
$stripe->browser($payment->id)->declines('insufficient_funds');
```

```php [Signature]
public function declines(string $declineCode = 'generic_decline'): void
```

`$declineCode` is one of the [decline codes](./planned-outcomes#decline-codes).

### browser()->leaves() {#browser-leaves}

The `leaves` method makes the bank ask for authentication, and the customer close the page. The payment stays at `requires_action`:

```php
$stripe->browser($payment->id)->leaves();
```

```php [Signature]
public function leaves(?string $method = null): void
```

`$method` is the same as for [`pays`](#browser-pays).

### browser()->staysProcessing() {#browser-stays-processing}

The `staysProcessing` method makes the customer pay by a method that takes days, such as a direct debit. The status is `processing`:

```php
$stripe->browser($payment->id)->staysProcessing('pm_bacsDebit_success');
```

```php [Signature]
public function staysProcessing(?string $account = null): void
```

Finish the payment with [`lastPayment`](./later#last-payment). Manual capture is not supported.

`$account` is one of Stripe's test accounts, such as `pm_bacsDebit_success`, `pm_sepaDebit_success_de` or `pm_usBankAccount_success`. When null, it is one that fits a payment which takes a single kind of direct debit, or else a card.

### browser()->completesAuthentication() {#browser-completes-authentication}

The `completesAuthentication` method makes the customer approve a payment at `requires_action`:

```php
$stripe->browser($payment->id)->completesAuthentication();
```

```php [Signature]
public function completesAuthentication(): void
```

With `confirmation_method=manual` the payment goes back to `requires_confirmation`, and your server has to confirm it again.

### browser()->failsAuthentication() {#browser-fails-authentication}

The `failsAuthentication` method makes the customer fail the authentication of a payment at `requires_action`:

```php
$stripe->browser($payment->id)->failsAuthentication();
```

```php [Signature]
public function failsAuthentication(): void
```

The payment goes back to `requires_payment_method`, with the error code `payment_intent_authentication_failure`.

## Saving a card in the browser

### browserSetup() {#browser-setup}

The `browserSetup` method acts for a customer who saves a card with Stripe.js. Pass it the ID of the SetupIntent, and call one of the seven methods below on what it returns:

```php
$stripe->browserSetup($setup->id)->savesCard();
```

```php [Signature]
public function browserSetup(string $setupIntent): BrowserSetup
```

### browserSetup()->savesCard() {#browser-setup-saves-card}

The `savesCard` method saves the card, including any authentication:

```php
$stripe->browserSetup($setup->id)->savesCard();
```

```php [Signature]
public function savesCard(): void
```

### browserSetup()->savesBankAccount() <Badge type="info" text="Since 0.9.0" /> {#browser-setup-saves-bank-account}

The `savesBankAccount` method makes the customer enter a bank account and agree to the mandate for direct debits:

```php
$stripe->browserSetup($setup->id)->savesBankAccount('pm_bacsDebit_success');
```

```php [Signature]
public function savesBankAccount(string $account): void
```

`$account` is one of Stripe's test accounts, such as `pm_bacsDebit_success`. For Bacs only a page of Stripe can do this, so your server cannot confirm such a setup itself.

### browserSetup()->saves() <Badge type="info" text="Since 0.13.0" /> {#browser-setup-saves}

The `saves` method makes the customer save another payment method, and approve that on its page:

```php
$stripe->browserSetup($setup->id)->saves('paypal');
```

```php [Signature]
public function saves(string $method): void
```

`$method` is a [type that can be saved](/guide/payment-methods#saving-paypal-klarna-and-others), such as `paypal` or `klarna`. For `ideal` and `bancontact`, Stripe saves the bank account behind it.

### browserSetup()->declines() {#browser-setup-declines}

The `declines` method makes the bank decline the card, and it is not saved:

```php
$stripe->browserSetup($setup->id)->declines('insufficient_funds');
```

```php [Signature]
public function declines(string $declineCode = 'generic_decline'): void
```

`$declineCode` is one of the [decline codes](./planned-outcomes#decline-codes).

### browserSetup()->leaves() {#browser-setup-leaves}

The `leaves` method makes the bank ask for authentication, and the customer close the page. The setup stays at `requires_action`:

```php
$stripe->browserSetup($setup->id)->leaves();
```

```php [Signature]
public function leaves(?string $method = null): void
```

`$method` is new in 0.13.0, and the same as for [`saves`](#browser-setup-saves). When null, it is a card.

### browserSetup()->completesAuthentication() {#browser-setup-completes-authentication}

The `completesAuthentication` method makes the customer approve a setup at `requires_action`, and the card is saved:

```php
$stripe->browserSetup($setup->id)->completesAuthentication();
```

```php [Signature]
public function completesAuthentication(): void
```

### browserSetup()->failsAuthentication() {#browser-setup-fails-authentication}

The `failsAuthentication` method makes the customer fail the authentication of a setup at `requires_action`:

```php
$stripe->browserSetup($setup->id)->failsAuthentication();
```

```php [Signature]
public function failsAuthentication(): void
```

The error code is `setup_intent_authentication_failure`. For a payment method that opens a page it can be another one, such as `payment_method_customer_decline` for iDEAL.

## 3D Secure without a payment

### browserAuthentication() <Badge type="info" text="Since 0.15.0" /> {#browser-authentication}

The `browserAuthentication` method acts for a customer whose bank asks them something, for an authentication made with `three_d_secure/authentications`. Pass it the ID of an authentication at `requires_challenge`, and call one of the two methods below on what it returns:

```php
$stripe->browserAuthentication($authentication->id)->completes();
```

```php [Signature]
public function browserAuthentication(string $authentication): BrowserAuthentication
```

The guide shows [a whole test](/guide/payments#3d-secure-without-a-payment).

### browserAuthentication()->completes() <Badge type="info" text="Since 0.15.0" /> {#browser-authentication-completes}

The `completes` method makes the customer pass. The status becomes `succeeded` and the outcome `authenticated`:

```php
$stripe->browserAuthentication($authentication->id)->completes();
```

```php [Signature]
public function completes(): void
```

### browserAuthentication()->fails() <Badge type="info" text="Since 0.15.0" /> {#browser-authentication-fails}

The `fails` method makes the customer not pass. The status becomes `failed` and the outcome `denied`:

```php
$stripe->browserAuthentication($authentication->id)->fails();
```

```php [Signature]
public function fails(): void
```

## Checkout and payment links

### checkout() <Badge type="info" text="Since 0.5.0" /> {#checkout}

The `checkout` method acts for a customer on the page of a Checkout Session. Pass it the ID of the session or, from 0.14.0 on, the address that your application sends the customer to. Then call one of the six methods below on what it returns:

```php
$stripe->checkout($session->id)->completes();
```

```php [Signature]
public function checkout(string $session): CheckoutPage
```

The page has the ID of the session in its read-only property `$id`.

### openPaymentLink() <Badge type="info" text="Since 0.5.0" /> {#open-payment-link}

The `openPaymentLink` method makes a customer open a payment link. It returns a page with the same methods as [`checkout`](#checkout):

```php
$page = $stripe->openPaymentLink($link->id);
$page->completes();

$client->checkout->sessions->retrieve($page->id)->payment_status; // paid
```

```php [Signature]
public function openPaymentLink(string $link): CheckoutPage
```

`$link` is the ID of the link, or its address from 0.14.0 on. Each call makes a new Checkout Session, whose ID is in `$id` of the page.

### checkout()->entersPromotionCode() <Badge type="info" text="Since 0.6.0" /> {#checkout-enters-promotion-code}

The `entersPromotionCode` method makes the customer enter a promotion code. Call it before `completes` or `declines`:

```php
$stripe->checkout($session->id)->entersPromotionCode('SPRING25');
```

```php [Signature]
public function entersPromotionCode(string $code): void
```

`$code` is what the customer types, such as `SPRING25`, and not the ID of the promotion code. It replaces an earlier one.

The session needs `allow_promotion_codes`. A code that Stripe would refuse **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception), because your application would never hear of it.

### checkout()->choosesShipping() <Badge type="info" text="Since 0.6.0" /> {#checkout-chooses-shipping}

The `choosesShipping` method makes the customer choose one of the `shipping_options`. Without this call it is the first option:

```php
$stripe->checkout($session->id)->choosesShipping('Courier');
```

```php [Signature]
public function choosesShipping(string $rate): void
```

`$rate` is the ID of its shipping rate, or its display name.

### checkout()->choosesAmount() <Badge type="info" text="Since 0.6.0" /> {#checkout-chooses-amount}

The `choosesAmount` method makes the customer choose what to pay, for a price with `custom_unit_amount`. Without this call it is the preset amount of the price:

```php
$stripe->checkout($session->id)->choosesAmount(2500);
```

```php [Signature]
public function choosesAmount(int $amount): void
```

`$amount` is in the smallest unit of the currency.

### checkout()->choosesQuantity() <Badge type="info" text="Since 0.14.0" /> {#checkout-chooses-quantity}

The `choosesQuantity` method makes the customer change how many they buy:

```php
$line = $client->checkout->sessions->allLineItems($session->id)->data[0];

$stripe->checkout($session->id)->choosesQuantity($line->id, 3);
```

```php [Signature]
public function choosesQuantity(string $lineItem, int $quantity): void
```

`$lineItem` is the ID of a line item with `adjustable_quantity`. A quantity outside its `minimum` and `maximum` **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception).

### checkout()->addsOptionalItem() <Badge type="info" text="Since 0.14.0" /> {#checkout-adds-optional-item}

The `addsOptionalItem` method makes the customer add one of the `optional_items`:

```php
$stripe->checkout($session->id)->addsOptionalItem('price_mug');
```

```php [Signature]
public function addsOptionalItem(string $price, ?int $quantity = null): void
```

`$price` is the ID of its price. Without `$quantity` it is the one that the session offers.

### checkout()->choosesCurrency() <Badge type="info" text="Since 0.14.0" /> {#checkout-chooses-currency}

The `choosesCurrency` method makes the customer pay in another currency. Every price of the session needs it in its `currency_options`:

```php
$stripe->checkout($session->id)->choosesCurrency('eur');
```

```php [Signature]
public function choosesCurrency(string $currency): void
```

On the pages of the local server, an email address such as `ada+location_FR@example.com` chooses the currency of that country, as in Stripe's test mode.

### checkout()->completes() <Badge type="info" text="Since 0.5.0" /> {#checkout-completes}

The `completes` method makes the customer fill in the page and pay, start the subscription or save the card. Any authentication succeeds:

```php
$stripe->checkout($session->id)->completes('pm_card_mastercard', [
    'email' => 'sam@example.com',
    'shipping' => ['name' => 'Sam', 'address' => ['line1' => '1 High Street', 'country' => 'GB']],
]);
```

```php [Signature]
public function completes(?string $card = 'pm_card_visa', array $details = []): void
```

| Parameter | Meaning |
| --- | --- |
| `$card` | The name of a [test card](https://docs.stripe.com/testing#cards), or from 0.9.0 on a test account such as `pm_bacsDebit_success`, or a type that opens another page, such as `klarna`. The page has to offer it. Null when the page asks for none, such as for a free trial with `payment_method_collection=if_required`. From 0.14.0 also the ID of a card that the customer saved. |
| `$details` | What the customer fills in, all optional. See below. |

| Key of `$details` | Meaning |
| --- | --- |
| `email` | `customer@example.com` when the session has none either. |
| `name`, `phone` | Text. |
| `address` | The billing address, with `line1`, `line2`, `city`, `state`, `postal_code` and `country`. |
| `shipping` | A `name` and an `address`, which needs a `country`. The session needs `shipping_address_collection`. |
| `custom_fields` | The answers, by the `key` of each field. |
| `individual_name`, `business_name` | From 0.14.0. The names that `name_collection` or `tax_id_collection` asks for. |
| `tax_id` | From 0.14.0. A `type` and a `value`. The session needs `tax_id_collection`. |

A test card that banks always decline **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception). Use `declines()` instead.

By direct debit the session is `complete` but `unpaid`. [`lastPayment()`](./later#last-payment) then sends `checkout.session.async_payment_succeeded` or `checkout.session.async_payment_failed`.

### checkout()->declines() <Badge type="info" text="Since 0.5.0" /> {#checkout-declines}

The `declines` method makes the bank decline the card. The page stays open, so the customer can try again with `completes`:

```php
$stripe->checkout($session->id)->declines('insufficient_funds');
```

```php [Signature]
public function declines(string $declineCode = 'generic_decline'): void
```

`$declineCode` is one of the [decline codes](./planned-outcomes#decline-codes). A session that takes no payment is not supported.

### checkout()->expires() <Badge type="info" text="Since 0.5.0" /> {#checkout-expires}

The `expires` method makes a session run out because nobody paid in time. The session is `expired`, and Stripe sends `checkout.session.expired`:

```php
$stripe->checkout($session->id)->expires();
```

```php [Signature]
public function expires(): void
```
