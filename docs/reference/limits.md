---
description: What the fake does not support, and what was never compared with Stripe.
---

# What it does not cover

Read this page before you rely on a passing test. It has two parts: what the fake does not support, and what it supports without a comparison with Stripe.

## Not supported

[Supported endpoints](/reference/endpoints) lists everything that works.

The fake fails the test when your code uses an endpoint or parameter that it does not support. The lists below name the gaps inside the areas that it does support.

### Payments

- With multicapture: API versions before 2025-03-31.basil, a part below the smallest charge, fees or transfers with several captures, and raising the hold or cancelling after a part was captured. Stripe does not say what happens then.
- Multicapture together with overcapture. A transfer to a connected account together with a [conversion](/reference/api/setup#settles-in).
- Bank accounts and cards other than [Stripe's test ones](https://docs.stripe.com/testing), so that no real number ends up in a test. Accounts in Canada work by the name of a test account only.
- The payment methods `sofort` and `giropay`, which Stripe has discontinued.
- Saving `boleto`, `crypto` and `payto` for later payments. The account used for the comparison does not have them, and Stripe describes their mandates only in part.
- Paying subscriptions with `acss_debit`. In Stripe test mode the first renewal always failed and cancelled the subscription.
- What Klarna makes of `on_demand` and `subscriptions`. Stripe does not show it.
- Several payments that wait for the same bank transfer. Stripe chooses one of them, and does not document how.
- Changing `transfer_data` after a payment was tried.
- Resolving a [shared payment token](/guide/shared-payments) of an AI agent for another payment processor, and Link Agent Wallet.

### Checkout and pages

- Checkout converting a price to a currency that it has no `currency_options` for, as Adaptive Pricing does. The rates are Stripe's own.
- Pages and files, such as Checkout, the customer portal, hosted invoices and PDFs, in a PHP test. Their addresses open on the [local server](/guide/local-server#pages-in-a-browser) only, and look different from Stripe's.
- On the Checkout page of the local server: other languages, and verifying a US bank account by microdeposits. A bank account there is always verified at once.
- With the [stand-in for Stripe.js](/guide/card-forms#what-is-missing): some elements and methods, which are listed there. The script stops with an `IntegrationError` that names what is missing.
- In the customer portal of the local server: pausing a subscription. Stripe does it with the `pause_schedules` of a subscription schedule, which the fake does not have and refuses.
- On the onboarding page of the local server: an account made with `/v2/core/accounts` does not keep every number that Stripe asks for later. The page takes it, and the account goes on.
- Some [embedded components of Connect](/guide/card-forms#connect-components), which are listed there, and the full Stripe Dashboard. A dashboard link opens the smaller one that Express accounts have.
- On the PDFs of the local server: alphabets that go from right to left or join their letters, such as Arabic, Hebrew, Hindi and Thai. The rules for that are too much for a test page, so they become question marks. The reader's own fonts show Chinese, Japanese and Korean.
- What is in a file in a PHP test, and in one that Stripe makes. The local server keeps what your application uploads.

### Subscriptions and invoices

- A quantity beyond 1,000,000,000,000, a price that comes to more than 10,000,000,000,000, or a renewal that comes to more than 999,999,999,999. The test stops.
- Itemised proration discounts.
- `add_invoice_items` together with `billing_cycle_anchor` and `proration_behavior=none`. Stripe bills them with the next invoice, and the fake at once.
- The exact share of a first period with the billing mode `classic` when a subscription starts on the 29th or 30th with `billing_cycle_anchor_config[day_of_month]=31`. Stripe counts a longer month there.
- Changing the items of a `paused` subscription, and charging at once for a change of an `unpaid` one.
- In schedules: a trial right after another trial, a trial together with `add_invoice_items` in any phase but the first, and another trial for the phase that runs. Discounts on single lines of a quote.
- `schedule_details` and `preview_mode=recurring` in a preview.
- `invoice.upcoming` before a new phase of a schedule. Nothing says so when a test clock passes that day.
- A trial that ends without a card and with `missing_payment_method=cancel`, while invoice items wait. The test stops.

### Tax

- Automatic tax for a connected account that owes it (`liability[type]=account`), with `customer_details[tax_ids]` in a preview, and by IP address. The tax is one percentage for each country, without states, cities or reduced rates for a tax code.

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

- `reverse_transfer` on a refund for a connected account [without reserves](/reference/api/connect#has-no-reserves). Only reversing the transfer itself looks at the balance.
- Payouts below `/v2` to an account of your own. Stripe's specification has no outbound transfer below `/v2` yet. Outbound payments from Great Britain to another country, which Stripe only makes from a payout intent.
- Payouts to bank accounts in other countries that are not [Stripe's test accounts](https://docs.stripe.com/global-payouts/testing), in another currency than that of the country, or below its minimum. Stripe does not document what it checks there, or how it refuses them. Pix and crypto wallets are missing too.
- `estimated_fees`, `expected_arrival_date` and `receipt_url` of those payouts are null. The fees depend on the contract of your account, and Stripe gives no exact date or address.

### Time and delays

- Some things do not happen when [time passes](/guide/time), because a person, a bank or a supplier decides about them: card payments that stay `processing`, purchases of an issued card, checks of Identity and orders of Climate. Settle those with their own method.
- Transfers into a financial account below `/v2`, imports, sandboxes and signals, for which Stripe gives no times.
- Stripe's delays. Search, meters, entitlements, subscriptions and invoices are up to date at once. Stripe says that search takes less than a minute, and not how long the others take.

### Requests

- The wait between the retries of stripe-php. The fake makes them at once.
- Streaming requests, except for the PDF of a quote. That PDF is a short one of the fake, and not the design of Stripe.
- `request_log_url` has the address that Stripe uses, but there is no log behind it.

### Webhooks

- The `context` of an event below `/v1`, for a connected account. Stripe has the field, and does not say what is in it. The thin events below `/v2` have it.
- Events in an API version before 2023-08-16. An endpoint with such a version gets the version of the request.
- The `refund.*` events of a request before API version 2024-10-28.acacia, for an endpoint with a later one. It gets `charge.refund.updated`.

### Details

- Some details inside objects.

## Never compared with Stripe

Most of the fake was compared with Stripe test mode, on every [API version that the full suite runs on](/reference/versions). These follow the documentation only:

- card payments and setups that the customer completes in the browser, and the stand-ins for Stripe.js and Connect's embedded components, which follow Stripe's documentation and the types in its npm packages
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
