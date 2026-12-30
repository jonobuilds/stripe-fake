---
description: What the fake does not support, and what was never compared with Stripe.
---

# What it does not cover

Read this page before you rely on a passing test. It has two parts: what the fake does not support, and what it supports without a comparison with Stripe.

## Not supported

[Supported endpoints](/reference/endpoints) lists everything that works.

The fake fails the test when your code uses an endpoint or parameter that it does not support. The lists below name the gaps inside the areas that it does support.

### Payments

- Overcapture. With multicapture: API versions before 2025-03-31.basil, a part below the smallest charge, fees or transfers with several captures, and a partial refund that also takes back the fee or the transfer.
- Card and account numbers, and the payment methods `sofort` and `giropay`, which Stripe has discontinued.
- Saving `blik`, `boleto`, `crypto`, `payto`, `pix` and `upi` for later payments, whose mandates are of another kind. Paying invoices and subscriptions with `acss_debit` or `customer_balance`.
- Which payment methods are switched on in your account, and what Klarna makes of `on_demand` and `subscriptions`.
- Disputes about direct debits, refunds of a payment that is still `processing`, and Stripe's test accounts that exceed a limit.
- Stripe's fees, which are 0, and currency conversion. Where Stripe uses the currency of your account, the fake uses `usd`.

- Resolving a [shared payment token](/guide/shared-payments) of an AI agent for another payment processor, and Link Agent Wallet.
- The field `shared_payment_granted_token` on payments that were not made with such a token. Stripe shows it as null there.

### Checkout and pages

- Checkout converting a price to a currency that it has no `currency_options` for, as Adaptive Pricing does. The rates are Stripe's own.
- Pages and files, such as Checkout, the customer portal, hosted invoices and PDFs, in a PHP test. Their addresses open on the [local server](/guide/local-server#pages-in-a-browser) only, and look different from Stripe's.
- The pages for sellers in other languages: Connect onboarding, the dashboard and the embedded components of Connect are in English. So is what stripe-fake says about itself. The pages for customers speak [the languages of Stripe](/guide/local-server#languages).
- On the Checkout page of the local server: verifying a US bank account by microdeposits. A bank account there is always verified at once.
- With the [stand-in for Stripe.js](/guide/card-forms#what-is-missing): some elements and methods, which are listed there. The script stops with an `IntegrationError` that names what is missing.
- On the onboarding page of the local server: numbers that Stripe has no name for below `/v2`, such as the one of a person in Australia. The page takes them, and an account made with `/v2/core/accounts` does not show them.
- The full Stripe Dashboard. A dashboard link opens the smaller one that Express accounts have, and its parts are there as [embedded components](/guide/card-forms#connect-components).
- On the PDFs of the local server: letters of alphabets that are used less often, such as Bengali and Tamil. They become question marks. Arabic, Hebrew, Hindi, Thai, Greek, Cyrillic, Armenian and Georgian work, and the reader's own fonts show Chinese, Japanese and Korean.
- What is in a file in a PHP test, and in one that Stripe makes. The local server keeps what your application uploads.

### Subscriptions and invoices

- Usage or an invoice that costs more than Stripe counts, 99,999,999,999,999 in the smallest unit of the currency. The test stops where Stripe does not document what happens then.
- `payment_behavior=error_if_incomplete` or `pending_if_incomplete` for a change that an `unpaid` subscription is billed for at once. Stripe collects nothing from such a subscription, and does not say how these end. The test stops.
- Prices with different intervals in one subscription, a trial that begins while a subscription is `past_due` or has metered prices, and `proration_date` when you resume one. The test stops.

### Tax

- The rates of any country, state or city, and which products are exempt. Your test says so with [`chargesTax()`](/reference/api/setup#charges-tax).
- The state or city of an address in the United States, from its postal code alone. The test stops when a rate depends on it.
- The place of a public IP address, until your test gives it with [`locatesIpAddress()`](/reference/api/setup#locates-ip-address).

### Payments in person

- `terminal/refunds`, because Stripe does not document its fields. Saving a card of Interac, the routing of eftpos, and typing a card number into a reader.
- An address in Japan in only one of kana and kanji, because Stripe writes the other one. Whether a postal code exists, and the provinces of Italy, Spain and Hong Kong.
- How many readers installed an app, and the version numbers inside its file.
- Readers that you connect with one of Stripe's SDKs, which happens outside your code.

### Issuing

- Exchange rates. A purchase in another currency needs both amounts, and without them the test stops.
- Blocking a card after wrong PINs. A `pin` is accepted and never shown, as at Stripe, whose test mode uses 0000 for every card.
- Finding out by itself which cardholders are incomplete or a risk. Your test says so with `issuedCardholder()`, or with `risk_assessment`.
- Fraud challenges by email, which are a private preview. `asksAboutPurchases()` on the local server, which cannot take a function.

### Treasury

- ACH on the same day, which is a private preview. Stripe refuses its parameters without access.
- Money that arrives after an account was closed, which `forwarding_settings` would send on. The settings are checked and not used.
- What becomes of money that others send to an account with `platform_restrictions`, and reversing a payout that went to a financial account.

### Identity, bank connections, reports and Climate

- The pictures of documents and faces. Their files have an ID and a link, and nothing to download. `options` together with `verification_flow`.
- `us_bank_account[financial_connections_account]` inside `payment_method_data`, and external accounts whose tokenized number ends.
- The content of a report, which your test gives. Saved queries of Sigma, for which stripe-php has no method, and running SQL.

### Connected accounts and payouts

- Payouts below `/v2` to an account of your own, to crypto wallets and by Pix, and the `receipt_url` of a payout. Stripe has them only in its preview versions of the API, which the released stripe-php does not send.
- Payouts to bank accounts in other countries that are not [Stripe's test accounts](https://docs.stripe.com/global-payouts/testing), in another currency than that of the country, or below its minimum, and outbound payments from Great Britain to another country. Stripe does not document how it refuses them, so the test stops. For the last one, use a payout intent.

### Time and delays

- When [time passes](/guide/time), the test still decides what a person, a bank or a supplier does: card payments that stay `processing`, purchases of an issued card, checks of Identity, orders of Climate, catalogue imports and account signals. Each has a method of its own.

### Requests

- The fake makes the retries of stripe-php at once, without the wait between them, so that your tests stay fast.
- The PDF of a quote is a short one of the fake, and not the design of Stripe. `request_log_url` has the address that Stripe uses, but there is no log behind it.

### Webhooks

- Events in an API version before 2017-04-06. Stripe called payouts transfers then.

## Never compared with Stripe

Most of the fake was compared with Stripe test mode, on every [API version that the full suite runs on](/reference/versions). These follow the documentation only:

- the stand-in for Connect's embedded components, and the parts of the one for Stripe.js that are [not compared yet](/guide/card-forms#what-is-missing), such as wallets and Link
- payments that stay `processing`, except direct debits
- what the pages of the local server do, beyond the methods of the fake that they use: the customer portal, Connect onboarding, the dashboard of a connected account, and what Checkout says after a refused authentication
- [payment methods that open a page](/guide/payment-methods#klarna-ideal-and-others-that-open-a-page) after the customer has gone there, for Klarna, Pay by Bank, WeChat Pay and [some others](/reference/unconfirmed#payment-methods-that-open-a-page)
- `affirm`, `alma`, `boleto`, `cashapp`, `crypto`, `fpx`, `grabpay`, `konbini`, `mobilepay`, `oxxo`, `paynow`, `paypay`, `payto`, `promptpay`, `sequra`, `sunbit`, `swish` and `zip`, and direct debits in Australia and New Zealand
- refunds that fail later
- connected accounts made with `/v1/accounts`, and the fees and transfers of subscriptions, invoices, Checkout and quotes. Those of payments, and accounts below `/v2`, were compared
- the Stripe Tax API, reviews, webhook endpoints, payment method domains and configurations, and balance settings
- payouts that fail or are reversed, and top-ups
- authorisations that expired
- failed connections and rate limits
- all of Issuing, Treasury and Sigma, because the account used for the comparison does not have them
- readers that are offline or lose their connection, and customers who cancel at a reader
- the results of an identity check, bank accounts after a customer connected them, and what Stripe does with a Climate order later

[Not confirmed against Stripe](/reference/unconfirmed) lists single answers that are uncertain, and says why.
