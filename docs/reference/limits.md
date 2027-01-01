---
description: What the fake does not support, and what was never compared with Stripe.
---

# What it does not cover

Read this page before you rely on a passing test. It has two parts: what the fake does not support, and what it supports without a comparison with Stripe.

## Not supported

[Supported endpoints](/reference/endpoints) lists everything that works.

The fake fails the test when your code uses an endpoint or parameter that it does not support. The lists below name the known gaps inside the areas that it does support. They don't name every parameter: when the fake lacks one, the failed test names it.

### Payments

- Raising the hold after a part of it was captured, and `request_incremental_authorization` or `request_overcapture` without `capture_method=manual`. Stripe does not say what happens then.
- Multicapture or a raised hold for a [shared payment token](/guide/shared-payments) of an AI agent, for the same reason.
- Bank accounts and cards other than [Stripe's test ones](https://docs.stripe.com/testing), so that no real number ends up in a test.
- `payment_method_options[card][moto]` for payments by phone or post, and a card saved with `usage=single_use`. Stripe refuses both unless it has allowed them for your account.
- 3D Secure without a payment that ends as `abandoned` or `informational`. Stripe does not document when that happens, and no test card does it.
- An active mandate for a [card from India](/guide/saved-cards#cards-from-india), which lets your application charge the card without the customer. Stripe's test card for India only gets a mandate that stays `pending`, so nothing shows what an active one does.
- Saving `crypto` with `usage=on_session`. Stripe does not document it.
- What Klarna makes of `on_demand` and `subscriptions`. Stripe does not show it.
- A charge to a [card that a customer has as a source](/guide/saved-cards#older-cards-and-bank-accounts), with `$client->charges->create()`. Stripe says that card tokens for charges have reached the end of their life, and refused them in every account used for the comparison. No account could show what it does with an older card. A PaymentIntent, a subscription and an invoice take such a card.
- Resolving a shared payment token for another payment processor, which gets the number of a real card, and Link Agent Wallet.
- The parameter `amount_to_confirm`, which Stripe refuses unless it has allowed it for your account.
- The status of deliveries: `delivery_success` in a list of events, once there is a webhook endpoint.
- [Rules of Radar](/guide/disputes#rules) for anything but a payment by card, because Stripe does not say how each of them takes part in the others. Attributes that only Stripe knows, such as a risk score, until your test gives them with `radarSees()`.

### Checkout and pages

- Checkout converting a price to a currency that it has no `currency_options` for, as Adaptive Pricing does. The rates are Stripe's own.
- Pages and files, such as Checkout, the customer portal, hosted invoices and PDFs, in a PHP test. Their addresses open on the [local server](/guide/local-server#pages-in-a-browser) only, and look different from Stripe's.
- What only you can change, such as a setting of the portal that is missing, stays in English on the pages in [other languages](/guide/local-server#languages). So do errors of the API, as at Stripe.
- A subscription in Checkout by a bank account that waits for microdeposits. Stripe does not say how the subscription begins. A payment and a saved account work.
- With the [stand-in for Stripe.js](/guide/card-forms#what-is-missing): some elements and methods, which are listed there. The script stops with an `IntegrationError` that names what is missing.
- On the onboarding page of the local server: numbers that Stripe has no name for below `/v2`, such as the one of a person in Australia. The page takes them, and an account made with `/v2/core/accounts` does not show them.
- The full Stripe Dashboard. A dashboard link opens the smaller one that Express accounts have, and its parts are there as [embedded components](/guide/card-forms#connect-components).
- On the PDFs of the local server: letters of a few alphabets, such as Cherokee, Syriac and traditional Mongolian. They become question marks. The others are in [the list of alphabets](/guide/local-server#alphabets).
- What is in a file in a PHP test, and in one that Stripe makes. The local server keeps what your application uploads.

### Subscriptions and invoices

- Usage or an invoice that costs more than Stripe counts, 99,999,999,999,999 in the smallest unit of the currency. The test stops where Stripe does not document what happens then.
- Changing `billing_schedules` while the subscription is in a trial. Stripe does not document what it costs then. The test stops.

### Tax

- The rates of any country, state or city, and which products are exempt. Your test says so with [`chargesTax()`](/reference/api/setup#charges-tax), or with [`chargesSalesTax()`](/reference/api/setup#charges-sales-tax) for each state, county, city and district.
- `tax_breakdown` of a line where your test did not name the places, or where you collect no tax. The test stops.
- The state or city of an address in the United States, from its postal code alone. The test stops when a rate depends on it.
- The place of a public IP address, until your test gives it with [`locatesIpAddress()`](/reference/api/setup#locates-ip-address).

### Payments in person

- `terminal/refunds`, which only the session key of Stripe's own SDK may use. Saving a card of Interac or eftpos alone with a SetupIntent, which Stripe does not document.
- An address in Japan in only one of kana and kanji, because Stripe writes the other one. Whether a postal code exists.
- Readers that you connect with one of Stripe's SDKs, which happens outside your code.

### Issuing

- How risky a cardholder or a purchase is, which only Stripe knows. Your test says so with `issuedCardholder()`, or with `risk_assessment`.
- Exchange rates. A purchase in another currency needs both amounts or `hasExchangeRate()`, and without them the test stops.
- Fraud challenges by email, which are a private preview.

### Treasury

- ACH on the same day, which is a private preview. Stripe refuses its parameters without access.

### Identity, bank connections, reports and Climate

- `options` together with `verification_flow` in Identity, which Stripe does not document.
- Rows for the reports whose columns Stripe does not explain: exports, the balance of financial accounts, pay-ins, the product catalogue and `tax.transactions.summarized`. Your test can give them.
- 54 of the 256 tables of Sigma, which are about products or data that the fake does not have, such as Capital and revenue recognition. In a query, `TABLESAMPLE`, `IGNORE NULLS`, `nan()` and `word_stem()`.
- The reports and queries of `/v2/data`, which Stripe has only in a preview version of the API.

### Connected accounts and payouts

- What Stripe allows an account when your platform is outside the United States: which capabilities it can request, and whether it can have `transfers` without `card_payments`. The fake answers as Stripe answers a platform in the United States.
- The web address `https://example.com` for an account. Stripe refuses it, and the fake takes it, because so many tests use it.
- `v1.customer.address_changed`, `v1.charge.disputed`, `v1.payment_intent.requires_capture` and the thin events for the status of a SetupIntent. Stripe documents them, and did not send them when they were compared. There are no thin events for sources, payment records, reserves, the PIN of an issued card or Smart Disputes either.
- Claimable sandboxes without `prefill.name`, because Stripe does not document the name that they get.
- Payouts below `/v2` to an account of your own, to crypto wallets and by Pix, and the `receipt_url` of a payout. Stripe has them only in its preview versions of the API, which the released stripe-php does not send.
- Which hours and time zones Stripe allows as the `start_of_day` of the balance settings. That depends on the country of your account, and accounts in some countries can't set it at all. The fake takes any.
- Payouts to bank accounts in other countries that are not [Stripe's test accounts](https://docs.stripe.com/global-payouts/testing), in another currency than that of the country, or below its minimum, and outbound payments from Great Britain to another country. Stripe does not document how it refuses them, so the test stops. For the last one, use a payout intent.
- Links and pages of the Stripe App Marketplace on the local server. A test follows an install link with [`agreeToConnect()`](/reference/api/connect#agree-to-connect).

### Time and delays

- When [time passes](/guide/time), the test still decides what a person, a bank or a supplier does: card payments that stay `processing`, purchases of an issued card, checks of Identity, orders of Climate and account signals. Each has a method of its own.

### Requests

- The fake makes the retries of stripe-php at once, without the wait between them, so that your tests stay fast.
- The PDF of a quote is a short one of the fake, and not the design of Stripe. `request_log_url` has the address that Stripe uses, but there is no log behind it.

### Webhooks

- Events in an API version before 2017-04-06. Stripe called payouts transfers then.
- `reserve.*` and `source.*` events, because the API has no request that makes a reserve, and the Sources API has ended. Describe one with [`customEvent()`](/reference/api/events#custom-event).
- [Two separate events for the same change](https://docs.stripe.com/webhooks#handle-duplicate-events), which Stripe sends in some cases. `webhooksArrive('repeated')` sends the same event twice.

## Never compared with Stripe

Most of the fake was compared with Stripe test mode, on every [API version that the full suite runs on](/reference/versions). These follow the documentation only:

- the stand-in for Connect's embedded components, and the parts of the one for Stripe.js that are [not compared yet](/guide/card-forms#what-is-missing), such as wallets and Link
- payments that stay `processing`, except direct debits
- [cards that customers have as sources](/guide/saved-cards#older-cards-and-bank-accounts), because Stripe refused them in every account used for the comparison
- what the pages of the local server do, beyond the methods of the fake that they use: Connect onboarding, the dashboard of a connected account, and in the customer portal everything but cancelling and changing a plan
- [payment methods that open a page](/guide/payment-methods#klarna-ideal-and-others-that-open-a-page) after the customer has gone there, for [some of them](/reference/unconfirmed#payment-methods-that-open-a-page)
- `boleto`, `promptpay`, `sequra` and `swish`, direct debits in New Zealand and bank transfers in Mexican pesos, because Stripe refused them in every account used for the comparison
- refunds of payments by `konbini` and of bank transfers in yen, because Stripe asks the customer by email and does not send such emails from a sandbox
- refunds that expire, and the tax that a payment with a calculation records, because Stripe calculates only a few taxes a day in a sandbox
- refunds that fail later, for other payments than by card, and refunds of money that a customer left with you
- connecting an account that exists already, after its owner agreed, and installing Stripe Apps
- what Stripe finds in the identity document of a custom account
- the events about invoices that are due, late or overpaid, because the settings of an account decide when Stripe sends them
- reviews, which no test card opens
- [rules of Radar](/guide/disputes#rules) that you write yourself, which only the Dashboard can make, payment evaluations and the list of exchange rates, which the accounts used for the comparison cannot open. Stripe's own rules, its lists and [payment records](/guide/payment-records) were compared
- forwarding a card to another processor, which Stripe opens to an account only when it asks, and custom payment methods
- what a government says about a tax ID, top-ups that are reversed and cards of customers that are about to expire, because test mode does not send these events
- cancelling a payout, because Stripe's test mode pays them within seconds, and top-ups that fail
- authorisations that expired
- failed connections and rate limits
- parts of Issuing: its balance, settlements, PINs, cards in phone wallets, fraud challenges, and purchases that ask your application. The cards were compared with money from a financial account, which is how Stripe set up the account in the United States. Cards, designs, purchases and disputes were compared
- the platform restrictions of a financial account when money arrives, and money that a closed one forwards, because Stripe's test helpers do not forward any. The rest of Treasury was compared
- the scheduled queries of Sigma, because the accounts used for the comparison do not have them
- readers that are offline or lose their connection, and customers who cancel at a reader
- the results of an identity check, bank accounts after a customer connected them, and what Stripe does with a Climate order later

[Not confirmed against Stripe](/reference/unconfirmed) lists single answers that are uncertain, and says why.
