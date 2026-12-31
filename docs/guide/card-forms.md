---
description: Click through your own card form in a browser test, with Stripe Elements or embedded Checkout and no Stripe account.
---

# Card forms in a browser <Badge type="info" text="Since 0.13.0" />

## Introduction

A card form made with Stripe Elements, or Checkout embedded in your page, needs Stripe's own script from `js.stripe.com`. That script only talks to Stripe, so it does not work with a fake.

The [local server](/guide/local-server) has a script to use in its place. Your application calls the same functions and gets the same kind of answers, and a browser test can type a card, press your button and see what your customer sees. Nothing leaves your computer.

This needs version 0.4.0 or later of the npm package. What says 0.14.0 on this page needs version 0.5.0 or later.

::: warning Only for tests
The script is written for stripe-fake and is not made by Stripe. It accepts [test cards](/guide/test-cards) only. Never load it in production.
:::

## Loading the script

First [start the server](/guide/local-server#starting-the-server), and let your application's server use its address in place of `https://api.stripe.com`. Then give the browser the script, in one of two ways.

### In a browser test

Leave your application as it is. When the page asks for `js.stripe.com`, let the test answer with the script of the server. This is how it looks in Playwright:

```js [checkout.spec.js]
import { test, expect } from '@playwright/test'

const server = 'http://127.0.0.1:12111'

test.beforeEach(async ({ page }) => {
  await page.route('https://js.stripe.com/**', async (route) => {
    const { pathname } = new URL(route.request().url())
    await route.fulfill({ response: await route.fetch({ url: server + pathname }) })
  })
})

test('a customer pays', async ({ page }) => {
  await page.goto('http://localhost:3000/checkout')

  const form = page.frameLocator('iframe[title="Secure payment input frame"]')
  await form.getByLabel('Card number').fill('4242424242424242')
  await form.getByLabel('Expiration date').fill('12 / 34')
  await form.getByLabel('Security code').fill('123')
  await form.getByLabel('ZIP code').fill('12345')
  await page.getByRole('button', { name: 'Pay' }).click()

  await expect(page.getByText('Thank you')).toBeVisible()
})
```

This works with `loadStripe` from `@stripe/stripe-js`, with `@stripe/react-stripe-js`, and with a script tag.

### In your application

To click through the form by hand, change the address of the script while you develop:

```html
<script src="http://127.0.0.1:12111/endive/stripe.js"></script>
```

The path is the one that Stripe uses, so `/v3/` works too. If your application calls `loadStripe`, put this tag before your own code. `loadStripe` uses a script that is already there.

If your application sends a `Content-Security-Policy`, allow the address of the server in `script-src`, `connect-src` and `frame-src`.

## Choosing the keys

The page has a publishable key and your server a secret key. Give both the same ending, so that the server knows that they belong together:

| Where | Key |
| --- | --- |
| Your server | `sk_test_shop` |
| The page | `pk_test_shop` |

When each test has [a key of its own](/guide/local-server#one-key-for-each-test), its page needs the publishable key that goes with it. With a client secret, any publishable test key works. The two test keys of a real Stripe account also find each other.

## Testing what can go wrong

The number of the card decides what happens, as in Stripe's test mode:

| Card number | What happens |
| --- | --- |
| `4242 4242 4242 4242` | The payment succeeds. |
| `4000 0000 0000 9995` | It is declined with `insufficient_funds`. |
| `4000 0027 6000 3184` | The bank asks the customer to authenticate. |

When you click through the form by hand, "Fill in a test card" below it has more of them.

A test can also plan the outcome on the server, and then type any test card. This declines the next payment:

```js
await fetch('http://127.0.0.1:12111/_fake', {
  method: 'POST',
  headers: { Authorization: 'Bearer sk_test_shop' },
  body: JSON.stringify([['nextConfirmation'], ['declines', 'lost_card']]),
})
```

### Bank authentication

A window opens over your page, with a button for each answer. It is in a frame inside a frame:

```js
const bank = page
  .frameLocator('body > div > iframe[name^="__privateStripeFrame"]')
  .frameLocator('#challengeFrame')

await bank.getByRole('button', { name: 'Complete' }).click() // or 'Fail'
```

Klarna, iDEAL and other methods with a page of their own go to a page of the server, and then back to your `return_url`.

## Stripe Elements

These elements work, in every way that Stripe has for loading them:

| Element | What it takes |
| --- | --- |
| `payment` | Cards, saved cards, direct debits, and methods with a page of their own, such as Klarna. As tabs or as an accordion. |
| `card`, or `cardNumber`, `cardExpiry` and `cardCvc` | A card. |
| `iban` | A bank account for SEPA Direct Debit. |
| `address`, `linkAuthentication` | An address, or an email address. |
| `expressCheckout`, `paymentRequestButton` | [Wallets](#wallets), Link, PayPal, Klarna and Amazon Pay. |
| `idealBank`, `epsBank`, `p24Bank`, `fpxBank`, `auBankAccount` <Badge type="info" text="Since 0.14.0" /> | A bank, or an Australian bank account. |
| `taxId`, `shippingAddress`, `terms`, `linkSignup`, `currencySelector`, `checkoutForm` <Badge type="info" text="Since 0.14.0" /> | The parts of Checkout with elements. |
| `issuingCardNumberDisplay`, `issuingCardExpiryDisplay`, `issuingCardCvcDisplay`, `issuingCardCopyButton` <Badge type="info" text="Since 0.14.0" /> | Nothing. They show a virtual card that you issued. |

You can pass a `clientSecret`, or a `mode`, `amount` and `currency` when you create the payment later. `confirmPayment`, `confirmSetup`, `confirmCardPayment`, `createPaymentMethod`, `createConfirmationToken`, `createToken` and `handleNextAction` answer as Stripe's do, and your server gets the same webhooks.

When you create the payment later, it has to be like the elements: the same `currency`, `captureMethod`, `setupFutureUsage` and payment methods. Otherwise the confirmation fails with Stripe's message, such as "The provided currency (eur) does not match the expected currency (usd)." Stripe lets another `amount` through, and so does the fake.

The colours, fonts and rules in `appearance` are applied, but the elements are plain and don't look like Stripe's. Don't compare screenshots of them with the real ones.

### Languages <Badge type="info" text="Since 0.14.0" /> {#languages}

The elements speak the languages of Stripe.js. Name one when you load the script or make the elements:

```js
const stripe = Stripe('pk_test_shop', { locale: 'de' })
```

Without a `locale`, or with `auto`, they follow the browser. The labels, the amounts and the errors for customers change, and Arabic and Hebrew run from right to left. Two groups of elements on one page share a language.

In English the labels and errors are Stripe's. In the other languages the words are stripe-fake's own, so find a field in a test by its name, such as `input[name="number"]`.

### Payment methods

The Payment Element shows cards only, unless your payment names other types. The fake does not know which methods you have switched on in your Dashboard:

```bash
curl http://127.0.0.1:12111/v1/payment_intents -u sk_test_shop: \
    -d amount=5000 -d currency=eur \
    -d "allowed_payment_method_types[]=card" -d "allowed_payment_method_types[]=klarna"
```

The parameter is `payment_method_types` in versions of the API that have no `allowed_payment_method_types`.

In the page, Stripe.js `endive` calls it `allowedPaymentMethodTypes`, and refuses the older `paymentMethodTypes`. The script does too. <Badge type="info" text="Since 0.14.0" />

When you name types there and pay with a confirmation token, name them for the payment on your server as well. Stripe refuses the token otherwise.

Without a card in front, the accordion starts closed, so a test clicks the payment method first.

It has [every type that the fake knows](/guide/payment-methods), with the fields that each one needs. A voucher or a QR code opens in a window, where a button pays it at once.

### Wallets <Badge type="info" text="Since 0.14.0" /> {#wallets}

A browser in a test has no Apple Pay or Google Pay. Say that it has them before your page loads, for example in Playwright:

```js
await page.addInitScript(() => {
  window.stripeFake = { wallets: ['applePay', 'googlePay'] }
})
```

If you load the script yourself, you can add `?wallets=apple_pay,google_pay` to its address instead.

The wallet opens in a window like the one for [bank authentication](#bank-authentication). Choose a test card there and press "Pay", or "Cancel". When you ask for a shipping address, the window has one, and your page gets the events `shippingaddresschange` and `shippingratechange`. Without this setting the elements say that the customer has no wallet. Link needs no setting.

### Bank accounts and identity <Badge type="info" text="Since 0.14.0" /> {#bank-accounts-and-identity}

`collectBankAccountForPayment`, `collectBankAccountForSetup` and `collectFinancialConnectionsAccounts` open a window with a bank to connect. `verifyMicrodepositsForPayment` and `verifyMicrodepositsForSetup` take the amounts `32` and `45`, as in Stripe's test mode. `verifyIdentity` opens a window that asks what the check should find.

`createToken('account', …)` and `createToken('person', …)` keep what a seller types away from your server. Send the token as `account_token` or `person_token` when you make or change an account or a person.

### Saved cards

Pass the client secret of a customer session, as at Stripe. The element shows the cards of that customer whose `allow_redisplay` is `always`.

## Checkout in your own page

### Embedded Checkout

A session with the `ui_mode` `embedded_page`, or `embedded` in older versions of the API, opens inside your page with `createEmbeddedCheckoutPage` or `initEmbeddedCheckout`. It is the same page as [the one that Checkout sends customers to](/guide/local-server#pages-in-a-browser), in a frame with the name `embedded-checkout`:

```js
const checkout = page.frameLocator('iframe[name="embedded-checkout"]')
await checkout.getByLabel('Email').fill('ada@example.com')
```

Afterwards it goes to your `return_url`, or calls `onComplete` when `redirect_on_completion` says so.

### Checkout with elements

A session with the `ui_mode` `elements`, or `custom` in older versions, works with `initCheckoutElementsSdk` and `initCheckout`, and with `CheckoutElementsProvider` in React. Your page can show the order, use promotion codes, choose a shipping option, and confirm.

The customer can also change quantities, add optional items, choose a currency, give a tax ID and pay with a saved card. <Badge type="info" text="Since 0.14.0" /> Automatic tax appears as soon as your page has an address.

Every payment method asks the customer in a window here, also those that have a page of their own at Stripe.

## Embedded components of Connect <Badge type="info" text="Since 0.14.0" /> {#connect-components}

Stripe's embedded components have a script of their own. The server has one in its place at `/v1.0/connect.js`:

```html
<script src="http://127.0.0.1:12111/v1.0/connect.js"></script>
```

Put this tag before your own code. `loadConnectAndInitialize` from `@stripe/connect-js` uses a script that is already there. In Playwright, answer the requests to `https://connect-js.stripe.com` as [above](#in-a-browser-test).

Make an account session on your server, as at Stripe. Each component is then a frame with the data of that account:

| Component | What it does |
| --- | --- |
| `account-onboarding`, `account-management`, `notification-banner` | Shows [the onboarding page](/guide/local-server#connect-onboarding), the details of the account, and what Stripe still needs. |
| `balances`, `payouts`, `payouts-list`, `payout-details` | Shows the balance and the payouts, and pays out. |
| `payments`, `payment-details` | Lists the payments, refunds and captures them. |
| `disputes-list`, `payment-disputes` | Lists the disputes, sends evidence and accepts them. |
| `instant-payouts-promotion` | Offers an instant payout when there is money for it, and shows nothing otherwise. |
| `balance-report`, `payout-reconciliation-report` | Adds up the balance transactions of a period, with the same numbers as CSV files. The second one needs automatic payouts. |
| `reporting-chart` | Draws the gross or net volume by day, week or month. |
| `documents` | Lists a tax invoice for each past month in which Stripe took fees. |
| `payment-method-settings` | Switches payment methods on and off in a payment method configuration, and asks for the capabilities they need. |
| `tax-settings`, `tax-registrations` | Saves the head office, the usual tax code and the registrations. |
| `issuing-cards-list`, `issuing-card` | Creates, freezes and cancels cards, sets spending limits, disputes payments, and shows the number with `setFetchEphemeralKey`. |
| `financial-account`, `financial-account-transactions` | Shows the money of a financial account, sends it, and disputes what its cards paid. |
| `terminal-hardware-shop`, `terminal-hardware-orders` | Orders card readers, and follows the orders. |

The `features` of the account session decide which buttons there are. The listeners call your page back, such as `setOnExit`, `setOnNotificationsChange`, `setOnAfterTaxRegistrationAdded` and `setOnCheckoutFinished`.

The components speak the `locale` that you give to `initialize`, or else the language of the browser. `update({ locale: 'de' })` changes it on the page.

Some of what the components show is the fake's own:

- The products, prices and delivery days of the Terminal shop. An order is on its way after one day and delivered after four, so move the time to see it.
- The ID that `setOnTaxSettingsUpdated` gives, because the API has none for tax settings.
- The chart leaves out payments in another currency, unless your test gave a rate with `hasExchangeRate()`. Stripe converts them.
- The fake takes no fees for payments, so there are few tax invoices. It has no US tax forms.
- `setDefaultFilters` of `payments` takes amounts in the smallest unit, such as cents. Stripe does not say which it means.
- `setIssuingProgram` is accepted and changes nothing, because the API shows no programs.

## What is missing

- The PIN of an issued card (`issuingCardPinDisplay`), which is encrypted for Stripe alone, and adding a card to the wallet of a phone (`issuingAddToWalletButton`).
- What Stripe has withdrawn or replaced: giropay and Sofort, sources, and orders. Also `initializePricing`, because the fake has no pricing policies.
- Tokens from an `iban` element with `createToken`. Payouts in the fake go to Stripe's test accounts for the United States and the United Kingdom.
- The look of Stripe. The elements are plain, unless you give them an `appearance`.
- `dynamic_last4` of a wallet, which is null, and the number of a physical card that you issued.

The script never guesses. When your page uses something that it does not have, it throws an `IntegrationError` that names it, and you see it in the console of the browser.

::: info Compared with Stripe
Payments and setups by card, the older card elements, IBANs, saved cards, confirmation tokens and Checkout with elements were compared with Stripe.js `endive` in test mode, on 30 December 2026. The rest follows Stripe's documentation and the types of its npm packages: wallets, Link, bank connections, most other payment methods, and the components of Connect. Try your form once in Stripe's test mode before you release it.

A token from the script keeps the name of Stripe's own test token, such as `tok_visa`, where Stripe makes a new ID.
:::
