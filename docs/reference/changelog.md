---
description: What changed in each release of stripe-fake, and which of your tests can need a change.
outline: 2
---

# Changelog

The newest release is at the top. Before you update, read the [upgrade guide](/guide/upgrade), and what each release since yours says about answers that are different. Until 1.0, any release can change names and answers.

The local server has its own version on npm. From 0.11.0 on, it is next to the date.

## 0.18.1 {#v0-18-1}

2 January 2027 · npm 0.9.1 · [All changes on GitHub](https://github.com/jonobuilds/stripe-fake/compare/v0.18.0...v0.18.1)

stripe-fake 0.18.1 declines saved cards after their expiry date, as Stripe does. Before, the fake still charged them, so a test could pass on a payment that Stripe would decline.

Most tests need no change. Only those that let time pass beyond the last month of a card can meet the difference.

### Fixed

- **An expired card is declined** with `expired_card`, for payments, setups, invoices and renewals. A card works until the end of the month in which it expires, and authentication comes first when the bank or your code asks for it. [More about expired cards](/guide/saved-cards#expired-cards).
- **A trial starts with a card that is declined**, as at Stripe, and its `pending_setup_intent` needs another card. Before, the fake refused this as not supported, also after `nextSetup()->declines()`.

The documentation said that Stripe still charges an expired card. That is only true for a customer with a test clock, while the real date is before the expiry date. It was corrected after trying expired cards in Stripe test mode.

For the local server and the helpers of other languages, this needs version 0.9.1 or later of the npm package, or of the Docker image. The Rust crate and the helpers for Python, Ruby and Go have not changed.

### Answers that are different

- After `timePasses()` or `timeFollows()`, or on a local server whose time runs, a payment with an expired card is declined and its subscription can become `past_due`. Cards made from Stripe's test cards expire in December of the next year. If your test covers more time, [give the card a later date](/guide/upgrade#cards-past-their-expiry-date), or call `renewCard()`. Test clocks and `renews()` don't make a card expire.

## 0.18.0 {#v0-18-0}

1 January 2027 · npm 0.9.0 · [All changes on GitHub](https://github.com/jonobuilds/stripe-fake/compare/v0.17.0...v0.18.0)

For stripe-fake 0.18.0, thousands of requests were sent to Stripe test mode and to the fake, each with one parameter changed, and the answers were compared: payments and billing first, then Connect, Issuing, Treasury and Terminal. Where the fake took something that Stripe refuses, a test could pass although the application was wrong. Most of those places are closed now.

Most tests that pass on 0.17.0 need no change. The [upgrade guide](/guide/upgrade#upgrade-0-18) shows the ones that can.

### New

- **More test cards**: 22 more of Stripe's, such as cards that are disputed or refunded after the payment, and 3D Secure with the app of a bank. [See all cards](/guide/test-cards).
- **Checkout says what invoices say**, with `subscription_data[invoice_settings]`: a description, a footer, your own fields and your tax IDs. So do payment links.
- **Previews of invoices for customers who don't exist yet**, with `invoices->createPreview()` and `customer_details`.
- **The link to Stripe's documentation** in each error that has one, as `doc_url`.
- A quote can name the connected account that issues its invoices.
- **A preview of a new subscription counts from the day you choose**, with `billing_cycle_anchor` in `subscription_details`.
- **What one payment method needs from a connected account** is in its `requirements`, such as a support email for Bacs Direct Debit. The others work in the meantime.

### Fixed

- A phase of a subscription schedule can have a price made with `price_data`. The fake refused the price because it was not active.
- An empty `on_behalf_of`, `transfer_data` or `default_payment_method` in a new schedule means that there is none. A schedule can also pause from its start.
- Lists of disputes by an unknown charge, and of Checkout Sessions by an unknown payment, are empty instead of an error.
- A missing field of a Radar signal gives Stripe's error.

For the local server and the helpers of other languages, all of this needs version 0.9.0 or later of the npm package, or of the Docker image. The Rust crate and the helpers for Python, Ruby and Go have not changed.

### Answers that are different

**Checkout and payment links**

- Settings that do not fit together are refused, such as `submit_type: pay` for a subscription, `customer_update` without a customer, a dropdown without options, or a text about a shipping address that is not asked for.
- `tax_id_collection` for an existing customer needs `customer_update[name]`, and `customer_update[address]` when the customer has no address.
- A payment link with a recurring price takes no `payment_intent_data`, `invoice_creation` or `customer_creation`, and only payment methods that can renew it. A payment link only takes payment methods for its currency.

**Payments**

- Options of payment methods have Stripe's limits, such as how long a voucher is valid, and the mandates of Canadian debits and PayTo have to be complete.
- The evidence of a new dispute already has what Stripe knows, such as the name, email address and addresses of the customer, and earlier refunds.
- A charge with a saved card says more about 3D Secure for the few cards that pass it without a question.
- A delivery estimate of a shipping rate is 100 days at most.

**Subscriptions and invoices**

- Lines of an invoice are worded as Stripe words them: `1 × Gold (at $20.00 / month)`, `2 × Gold (Tier 2 at $0.80 / month)` or `Free trial for 1 × Gold`.
- `due_date` and `days_until_due` are refused on an invoice that is not sent, and `days_until_due` in a schedule that does not send its invoices.
- An invoice item needs an amount or a price.
- The `effective_at` of a credit note has to be after its invoice was finalized.

**Connected accounts**

- A capability has to exist in the country of the account, and `card_payments` and `transfers` have to be requested together where Stripe wants that. An account with the smaller dashboard or none needs `transfers`.
- Details of accounts and people are checked: countries, dates, phone numbers, IP addresses, web addresses, tax numbers, statement descriptors and Japanese addresses. Phone numbers are returned as `+14155552671`.
- An account has one representative. A person without a role does not need to be verified, and says so in `verification.details`.
- The days of a payout schedule need the interval that they belong to.
- An account session shows what each component can do by default.

**Issuing, Treasury and Terminal**

- Addresses, phone numbers, currencies, spending limits and the details of a purchase have Stripe's limits.
- The evidence of an Issuing dispute needs a `reason`.
- Money in and out of a financial account needs complete bank details, and an address for a wire.
- Locations, readers, their configurations and what a reader shows are checked as at Stripe.

**Customers and the portal**

- A configuration of the customer portal is refused when its settings contradict each other, or when it lets customers change something without saying what.
- A customer session shows the features of each component, and refuses those that do not go together.
- A customer's shipping needs an address.
- Tax IDs of every type have to look as Stripe wants them. Most types were compared with about 40 values each.
- `metadata` cannot be empty in a new object, except in a subscription.

**Errors**

- Many messages have Stripe's own words now. `No such customer: 'cus_123'` no longer ends with a full stop.

## 0.17.0 {#v0-17-0}

1 January 2027 · npm 0.8.0 · [All changes on GitHub](https://github.com/jonobuilds/stripe-fake/compare/v0.16.0...v0.17.0)

stripe-fake 0.17.0 has no big new feature. The whole package was reviewed, and about 100 places were corrected where a test could pass although the application was wrong, or where the fake answered differently from Stripe. Where it was unclear what Stripe does, the answer was compared with Stripe test mode first.

Some tests that pass on 0.16.0 can need a change, above all tests of connected accounts, automatic retries, old payments and long time spans. The [upgrade guide](/guide/upgrade) shows the likely ones, with the code to change.

### New

- **Webhooks of connected accounts** go to an endpoint of their own, with `deliverWebhooks($deliver, connect: true)`. [Read the guide](/guide/connect#webhooks-of-connected-accounts).
- **Several lost answers**, with `succeedsButLosesResponse(times: 3)`, for an application that tries again by itself. [Read the guide](/guide/connection-problems#automatic-retries).
- **More in the helpers of other languages.** All of them can lose several answers. Rust gets `browser()`, `time_passes()`, `completes_with()`, and the `event` and `endpoint` of a webhook. In Go, `Completes()` takes a card.

### Fixed

- **A test could miss that a customer pays twice**, when an earlier test or webhook had turned on automatic retries, as Laravel Cashier does in some webhooks. Settings of the `Stripe` class, such as the retries and the API key, now go back after each test, and the retries also after each webhook of `deliverWebhooks`. [Read the guide](/guide/connection-problems#retries-that-another-part-of-your-application-turns-on).
- A lost answer reaches JavaScript, Ruby and Go applications too. Their Stripe libraries sent the request again before the application noticed.
- A request with more than 1,000 values is read in full.
- On the local server, settings such as `takesCardNumbers()` belong to the key that made them. They used to count for every test.
- The Rust helper fails a test when the server is gone at its end, starts the server when `STRIPE_FAKE_URL` is empty, and waits for slow webhooks. The Ruby helper also checks a block that ends with `return`.
- The health check of the Docker image finds a server on another `--port`.
- The Pest plugin cleans up after the `afterEach` of your test file, so that one can still ask the fake.

For the local server and the JavaScript helper, all of this needs version 0.8.0 or later of the npm package, or of the Docker image. The Rust crate is at 0.4.0, and the helpers for Python, Ruby and Go are at 0.2.0. They need that version of the server to lose several answers.

### Answers that are different

**Webhooks and events**

- `deliverWebhooks` sends only events of your own account, as a webhook endpoint does. It sent those of connected accounts too.
- `previous_attributes` has the whole old list when an entry of a list has changed.

**Test helpers**

- A mistake in a test fails at once, where it made a check that could never fail: an unknown event type, a currency or account that cannot exist, an impossible path in `respondTo`, or `checkAccess` without stories.
- An answer from `respondTo` that was never used fails the test when your application asked for nearly the same path.
- `toHaveSentNothing` also counts requests with other keys.
- `webhookUpgrade` says so when there was nothing to compare.
- `browser()->pays()`, `browserSetup()->savesCard()` and `checkout()->completes()` stop a test that uses a card which Stripe always declines. Use `declines()` for those.

**Requests and keys**

- Endpoints that need a secret key refuse a publishable or malformed one.
- An idempotency key is forgotten after 24 hours. The same request then does its work again.
- Metadata, texts, email addresses and page addresses have Stripe's limits.
- Search refuses what Stripe's search does not understand.

**Payments**

- Each payment method has Stripe's smallest and largest amount, and is not offered outside them.
- Some payment methods can only be refunded for a while, and a refund has to name the charge that took the money.
- Refunds and disputes take settled money out of what is available. They always lowered what is pending.
- A closed dispute takes no more evidence.
- Amounts in ISK and UGX have to be whole.
- A confirmation token is valid for 12 hours, and a payment by Pix ends when nobody pays in time.
- Bank transfers go back to the balance of the customer when their payment is cancelled or gets smaller.
- The application cannot cancel the SetupIntent of an open Checkout Session.
- Prices of archived products cannot be sold. A Checkout line keeps its tax rates and metadata when its price changes, and a session of a payment link has its optional items and payment methods.

**Subscriptions, invoices and tax**

- A subscription is `past_due` when any invoice that was sent is late, and stays so while an older invoice is open.
- Phases of a schedule keep the discounts, tax rates and metadata of their items.
- `payment_behavior: pending_if_incomplete` also works for changes of a subscription item.
- A subscription has a limit of items, and all of them have its currency.
- A trial with a price per unit charges nothing when the quantity changes.
- Credit notes also give back what the balance of the customer paid, and only name refunds of their own invoice.
- An invoice refuses a promotion code that Stripe refuses there.
- Tax of exactly half a cent is rounded up.
- Tax IDs have to look like those of their country.
- A tax calculation ends after 90 days, and its dates have limits.
- Entitlements end with their subscription, also when the product has lost its features.

**Connect**

- A platform has no access to an account that disconnected, was rejected or was deleted.
- An account that only has the `transfers` capability takes no payments of its own.
- Payouts need an account that can have them. Instant payouts need a card or bank that takes them, and a payout needs a bank account in its currency.
- An update of an account that Stripe refuses in part changes nothing.
- A link to a file ends in time.
- A financial account of Treasury with money in it cannot be closed, and takes money only from a bank account that was verified.

**Pages of the local server**

- The customer portal refuses a session for something that it cannot do, keeps to the quantities in its configuration, and offers no other plan for a subscription that is paid by invoice, metered or has several products.
- A portal session closes after 5 minutes if nobody opens it, and an hour after it was last used.
- A later downgrade in the portal keeps the discounts and tax rates, and a coupon that keeps customers is offered once.
- Stripe Elements refuse a payment with another currency, capture method, future usage or payment methods than the page named, and show no form for a payment that is over or too small.

**Local server**

- A request with a JSON body below `/v1` gets Stripe's error. Stripe takes forms there.
- An error inside the server fails the test when it ends.
- `/_fake` takes only plain values, and `hasCatalogue` only reads JSON files in the folder that the server was started in.

## 0.16.0 {#v0-16-0}

31 December 2026 · npm 0.7.0 · [All changes on GitHub](https://github.com/jonobuilds/stripe-fake/compare/v0.15.0...v0.16.0)

stripe-fake 0.16.0 helps you find mistakes that a normal test misses: webhooks that come twice or out of order, customers who keep access that they should have lost, and fields that disappear in a newer API version. The local server gets a control panel in the browser and a Docker image, and JavaScript, Python, Ruby and Go get helpers of their own.

Most tests that pass on 0.15.0 need no change. The [upgrade guide](/guide/upgrade) shows the ones that can, such as tests that read an invoice with more than ten lines.

### New

**Webhooks and access**

- **Webhooks that repeat, change order or stop halfway**, with `webhooksArrive()` and `mayBeInterrupted()`. [Read the guide](/guide/webhooks#repeated-events-and-other-orders).
- **Who still has access** through trials, failed renewals, cancellations, refunds and disputes, in one call to `checkAccess()`. [Read the guide](/guide/access).
- **What your webhooks lose in another API version**, with `webhookUpgrade()`. [Read the guide](/guide/webhooks#upgrading-the-version-of-your-endpoint).
- **Three more events**: `customer.tax_id.updated`, `topup.reversed` and `customer.source.expiring`. `customEvent()` also takes the ID of an object that the fake has.

**Your own products and prices**

- **The real IDs of your prices work in every test.** `stripe-fake copy-catalogue` copies products and prices from a Stripe sandbox to a file, and `hasCatalogue()` loads it. [Read the guide](/guide/products#your-own-products-and-prices).

**Local server**

- **A control panel in the browser.** See each webhook with the answer of your application, send it again, and make renewals and declined cards happen. [Read the guide](/guide/control-panel).
- **A Docker image**, for Docker Compose and GitHub Actions. [Read the guide](/guide/docker).
- **Other computers can reach the server** with `--host`, and `--url` says where a browser finds it. [Read the guide](/guide/local-server#starting-the-server).
- **The server starts before your application** also when the name in `--forward-to` does not exist yet.

**Other languages**

- **Helpers for [JavaScript and TypeScript](/guide/javascript), [Python](/guide/python), [Ruby](/guide/ruby) and [Go](/guide/go)**, with the same methods as the one for Rust. They start the server, give each test a Stripe of its own, and check for problems at the end. They are experimental.

**Payments and billing**

- **Tax amounts that you counted yourself**, on the lines of an invoice. [Read the guide](/guide/invoices#your-own-taxes).
- **More on invoices and subscriptions**: products described in prices and lines, tax on shipping, previews of pausing and resuming, and test clocks for customers who exist already.
- **More on payments**: Radar sessions with `radarSession()`, mandates for a single payment, custom payment methods, and texts on transfers.
- **Checked tax IDs and reversed top-ups**, with [`verifyTaxId()`](/reference/api/later#verify-tax-id) and [`topUp()->reverses()`](/reference/api/later#top-up-reverses).
- **Cards sent to another payment processor**, with `/v1/forwarding/requests` and [`forwardsRequests()`](/reference/api/setup#forwards-requests).
- **About 150 more fields that `expand` takes**, and [older paths](/reference/endpoints#older-paths) such as `/v1/charges/{id}/refund`.

**Documentation**

- New pages about [Laravel Cashier](/guide/cashier), [Rust](/guide/rust) and [every test card](/guide/test-cards), and an [upgrade guide](/guide/upgrade).

An endpoint of the local server with the version 2023-08-16 got events in a wrong version when `webhooksHaveVersion()` named an older one. It gets its own now ([#86](https://github.com/jonobuilds/stripe-fake/pull/86)).

For the local server, all of this needs version 0.7.0 or later of the npm package. The Rust crate has not changed.

### Answers that are different

**Lists inside an object** ([#89](https://github.com/jonobuilds/stripe-fake/pull/89))

- **A list inside an object has ten entries at most**, such as `lines` of an invoice. `has_more` says that there are others. Until now, all of them were there.

**Billing and customers** ([#89](https://github.com/jonobuilds/stripe-fake/pull/89))

- A customer has at most five tax IDs. The sixth is refused.
- A list of invoices refuses a few expansions that Stripe only allows on a single invoice, and `application` expands to an object.
- A credit note line for a line of the invoice refuses `tax_rates`.
- Totals include tax amounts of your own, and `shipping_cost` shows its tax.
- The preview of a paused subscription shows what Stripe charges when it goes on.
- Customer sessions limit how many saved payment methods they show again.
- A credit grant without a name has an empty text as its name, not null.

**Payments and events** ([#89](https://github.com/jonobuilds/stripe-fake/pull/89))

- `customer.source.expiring` is sent when time passes the start of the month in which a card expires that a customer has as a source. Payment methods have no such event.
- Payments, setups, Checkout Sessions and invoice payments have more of Stripe's fields, such as `managed_payments`. A test that compares a whole object sees them.
- Errors about Radar options, refunds, tokens, statement descriptors and search pages follow Stripe, and errors about invoice lines name the line.

**Requests that stopped the test** ([#89](https://github.com/jonobuilds/stripe-fake/pull/89))

- `/v1/sources` answers with Stripe's error that the Sources API has ended.
- `client_secret` is ignored when a payment is retrieved with a secret key, and refused when microdeposits are verified.

**Terminal** ([#89](https://github.com/jonobuilds/stripe-fake/pull/89))

- The splash screen of a configuration has to be a file that exists.

**Local server** ([#83](https://github.com/jonobuilds/stripe-fake/pull/83), [#84](https://github.com/jonobuilds/stripe-fake/pull/84))

- `GET /` without a key opens the control panel. It answered 401 before.
- The `url` of a file has the name that your program used for the server, such as `localhost`, instead of always `127.0.0.1`. The addresses of pages have not changed.
- In a terminal, the server prints a second line with the address of the panel. A program that reads its output still gets one line.

## 0.15.0 {#v0-15-0}

31 December 2026 · npm 0.6.0 · [All changes on GitHub](https://github.com/jonobuilds/stripe-fake/compare/v0.14.0...v0.15.0)

stripe-fake 0.15.0 fills gaps in payments, billing and Connect, and adds payment records and rules of Radar. Issuing, Treasury and accounts made with `/v1/accounts` were compared with Stripe test mode for the first time, and so were payment methods of Japan, Singapore, Australia and France.

Some tests that pass on 0.14.0 can need a change. The [upgrade guide](/guide/upgrade#upgrade-0-15) shows the likely ones, with the code to change. "Answers that are different" below has the full list. Read both before you update, above all if you test refunds for fraud, connected accounts that your application makes, cards from India, PayTo, Issuing or Treasury, or if you count events.

### New

**Payments**

- **Payments made elsewhere**, such as cash and cheques, and **invoices paid in parts**. [Read the guide](/guide/payment-records).
- **Rules of Radar** in Stripe's own language with `hasRadarRule()`, and Stripe's allow and block lists. [Read the guide](/guide/disputes#rules).
- **Charging a saved card without the customer**: `off_session` takes `one_off` and `recurring`, and the options of a card do what they do at Stripe. [Read the guide](/guide/saved-cards#payments-without-the-customer).
- **3D Secure when your application asks for it**, from another provider, or without a payment. [Read the guide](/guide/payments#asking-for-3d-secure).
- **Options for every payment method**, order details, statement descriptors and the tax of a payment. [Read the guide](/guide/payments#order-details).
- **Cards and bank accounts from before payment methods**, with `default_source`. [Read the guide](/guide/saved-cards#older-cards-and-bank-accounts).
- **Refunds of money that a customer left with you**. [Read the guide](/guide/refunds#money-left-with-you).

**Checkout, subscriptions and invoices**

- **Changes to an open Checkout Session**, such as its lines and shipping options. [Read the guide](/guide/checkout#changing-an-open-session).
- **Trial offers** and **several periods on one invoice**. [Read the guide](/guide/subscriptions#trial-offers).
- **Invoices before the period is over**, with `billing_thresholds`, and alerts about usage. [Read the guide](/guide/usage-billing#billing-before-the-period-is-over).
- **More on invoices**, such as your own numbers, custom fields and corrections, and events for invoices that are late. [Read the guide](/guide/invoices#what-an-invoice-shows).
- **Many more filters** in the lists of invoices, invoice items, products, prices and subscriptions.
- **Sales tax in the United States by state, county, city and district**, with `chargesSalesTax()`. [See the method](/reference/api/setup#charges-sales-tax).

**Connect and `/v2`**

- **Accounts that exist already** can connect through OAuth, with `agreeToConnect()`. [Read the guide](/guide/connect#oauth).
- **Identity documents, payouts to debit cards, and cards shared with a connected account**. [Read the guide](/guide/connect#identity-documents).
- **Stripe Apps** that an account installs. [Read the guide](/guide/connect#stripe-apps).
- **One account in `/v1` and `/v2`**, which can also be a customer. [Read the guide](/guide/connect#one-account-in-both-apis).
- **Events to Amazon EventBridge and Azure Event Grid**, and thin events that say what changed. [Read the guide](/guide/webhooks#amazon-eventbridge-and-azure-event-grid).
- **Product catalogue files** that the fake reads and checks. [Read the guide](/guide/global-payouts#product-catalogue-files).

**Local server**

- **PDFs in 15 more alphabets**, such as Bengali, Tamil and Khmer. [Read the guide](/guide/local-server#alphabets).
- **No English left** on translated pages. No native speaker has read the translations yet.

**Reports**

- **15 more tables of Sigma**, so 202 of Stripe's 256 have rows. [Read the guide](/guide/reports#what-the-query-reads).

Several requests that gave only a part of a setting, such as a colour in `branding_settings`, stopped the test. They work now ([#70](https://github.com/jonobuilds/stripe-fake/pull/70)).

For the local server, all of this needs version 0.6.0 or later of the npm package. The Rust crate has not changed.

### Answers that are different

These are the changes that most tests can meet. Each heading links the pull requests with the full lists.

**Events and lists** ([#68](https://github.com/jonobuilds/stripe-fake/pull/68), [#75](https://github.com/jonobuilds/stripe-fake/pull/75))

- There are more events: `invoice_payment.paid` for every paid invoice, `file.created` for every file, and thin events that say what changed. A test that counts all events sees them.
- Lists of invoices, subscriptions and the like leave out what belongs to a customer with a test clock, unless you filter by the clock or the customer.

**Payments and refunds** ([#62](https://github.com/jonobuilds/stripe-fake/pull/62), [#69](https://github.com/jonobuilds/stripe-fake/pull/69), [#71](https://github.com/jonobuilds/stripe-fake/pull/71), [#74](https://github.com/jonobuilds/stripe-fake/pull/74))

- **A refund with the reason `fraudulent` blocks the customer.** A later payment with the same test card in the same test is declined.
- Options and statement descriptors that Stripe refuses are refused, such as an empty `statement_descriptor`.
- A card with two networks is charged by Cartes Bancaires in euros, and by the other network in any other currency.
- Boleto needs its tax ID in `boleto[tax_id]`.
- `source=tok_…` on a customer is refused with Stripe's 400, unless the test calls `acceptsCardTokens()`. It stopped the test before.
- When a customer turns down Affirm, the error has Stripe's codes.

**Saved cards** ([#73](https://github.com/jonobuilds/stripe-fake/pull/73), [#76](https://github.com/jonobuilds/stripe-fake/pull/76))

- `pm_card_in` follows India's rules. Every payment with the customer asks for authentication, and one without the customer fails. Subscriptions start as `incomplete`, and are `past_due` after each renewal until the customer authenticates.
- `request_three_d_secure` set to `any` or `challenge` asks for authentication, also with a card whose bank does not.
- `electronic_commerce_indicator` follows the network of the card. It was always `07`.
- Cards that customers enter in Checkout have `allow_redisplay` set to `limited`, or `always` in setup mode.

**Payment methods of four countries** ([#66](https://github.com/jonobuilds/stripe-fake/pull/66))

- PayTo needs the customer's name and one of Stripe's test PayIDs or accounts. A payment is `processing` before it succeeds, and a renewal above the limit of the mandate cancels the subscription.
- Konbini takes 120 to 300,000 yen.
- GrabPay, PayNow and MobilePay have their own error codes, and MobilePay charges have an ID that starts with `ch_`.
- Alma has two instalments, not three.

**Checkout and payment links** ([#70](https://github.com/jonobuilds/stripe-fake/pull/70), [#74](https://github.com/jonobuilds/stripe-fake/pull/74), [#76](https://github.com/jonobuilds/stripe-fake/pull/76))

- Sessions always show `branding_settings`, and show their payment method types and options as Stripe does.
- An update of a payment link or of a schedule's `default_settings` keeps the parts that it does not name.
- A payment link with a limit in `restrictions` stops after its last session.
- An archived shipping rate is refused, and so is `redirect_on_completion` for a session that is not embedded.

**Subscriptions, invoices and tax** ([#63](https://github.com/jonobuilds/stripe-fake/pull/63), [#69](https://github.com/jonobuilds/stripe-fake/pull/69), [#75](https://github.com/jonobuilds/stripe-fake/pull/75), [#76](https://github.com/jonobuilds/stripe-fake/pull/76))

- A change to an unpaid subscription that is billed at once is collected at once, and makes the subscription active again when it is paid.
- When retries end with `unpaid` or `past_due`, the older invoices stay as they are.
- An invoice of which a part was paid cannot be voided, and `attach_payment` needs a payment of the same customer.
- A draft invoice of a subscription with a percentage as its fee shows the amounts once it is final.
- The account in `on_behalf_of` is the issuer of the invoice, and has to be the one that owes the tax.
- A tax calculation rounds over all lines and the shipping cost together, so its total can differ by a cent or more.

**Connected accounts and payouts** ([#68](https://github.com/jonobuilds/stripe-fake/pull/68), [#72](https://github.com/jonobuilds/stripe-fake/pull/72), [#76](https://github.com/jonobuilds/stripe-fake/pull/76))

- A new account has the `requirements` of its country, type and capabilities. When your application has filled in everything, `charges_enabled` is true a minute later, so a test can need `timePasses('1 minute')` or `finishesOnboarding()`.
- An account without a dashboard has to ask for a capability, and one made without a `type` is a standard one.
- A person with a new identity document is `pending`, not `unverified`.
- `account.application.authorized` is sent for every account that a platform makes.
- The IDs of capabilities are `transfers` and not `acct_…/transfers`.
- A login link is refused before onboarding, and `account_update` links are only for custom accounts.
- A payout to a test bank account that fails does so after ten seconds.
- An account below `/v2` with the `customer` configuration creates a customer and sends `customer.created`.
- An event destination with snapshots is a webhook endpoint (`we_…`) in both APIs.

**Issuing** ([#76](https://github.com/jonobuilds/stripe-fake/pull/76), [#77](https://github.com/jonobuilds/stripe-fake/pull/77))

- A purchase that a spending control stops has the reason `authorization_controls`, not `spending_controls`.
- The test helper declines a purchase in another currency. Use `issuedCard()->requests()` for both amounts.
- A dispute needs `evidence[reason]`, and `submit()` names what is missing for that reason.
- With an open financial account, a new card has to name it.
- With `checksCardholders()`, a new cardholder is `under_review` for a few seconds. Names, phone numbers and addresses of cardholders are always checked.

**Treasury** ([#77](https://github.com/jonobuilds/stripe-fake/pull/77))

- Test money moves within seconds and not days.
- `pm_usBankAccount` needs a `customer` for outbound payments. Payments go to other owners, and transfers to accounts of the same owner.
- An account that was used in the last 75 days closes only with `forwarding_settings`.
- There are no `received_credit.succeeded` and `received_credit.failed` events, only `created`.

**Pages and PDFs** ([#65](https://github.com/jonobuilds/stripe-fake/pull/65))

- Pages in another language no longer have the English line "stripe-fake test page" at the top.
- The sign-in page of the customer portal follows the language of the browser.

### Not compared with Stripe

- Rules of Radar that you write yourself, accounts that connect through OAuth, installed apps, and working destinations at Amazon and Azure. They follow Stripe's documentation.
- Paying with a card from before payment methods, because Stripe refused such cards in every account that was tried.
- The Issuing balance, settlements, PINs and cards in phone wallets.

The [documentation](/reference/unconfirmed) names the rest.

## 0.14.0 {#v0-14-0}

30 December 2026 · npm 0.5.0 · [All changes on GitHub](https://github.com/jonobuilds/stripe-fake/compare/v0.13.0...v0.14.0)

stripe-fake 0.14.0 closes most of the gaps that the documentation listed. A subscription can mix monthly and yearly prices, Apple Pay and Link work in card forms, the pages speak Stripe's languages, and much more of the fake was compared with Stripe test mode.

Some tests that pass on 0.13.0 can need a change. Read "Answers that are different" below before you update, above all if you test subscriptions with several items, OXXO or Boleto, or the Stripe Tax API.

### New

**Payments**

- **Capture more than was held, or in several parts**, each with its own transfer and fee. [Read the guide](/guide/payments#capturing-more-or-several-times).
- **Fees and other currencies** on every payment, with `chargesFees()` and `settlesIn()`. [Read the guide](/guide/balance#fees-and-other-currencies).
- **Bank transfers** and debits in Canada pay invoices and subscriptions, and BLIK, Pix, UPI, Boleto, crypto and PayTo can be saved. [Read the guide](/guide/payment-methods).
- **Refunds that need the customer's bank details**, disputes about direct debits, and Stripe's test card and account numbers.

**Subscriptions and tax**

- **Prices with different intervals in one subscription**, such as a monthly plan with a yearly add-on.
- **Pausing and resuming**, by request, in a schedule or in the customer portal. [Read the guide](/guide/subscriptions#pausing).
- **Tax for a state, a city or a kind of product**, with `chargesTax()`.

**Webhooks, requests and time**

- **`deliverWebhooks()`** sends every event to your own route, signed and in order, in the API version of your endpoint. [Read the guide](/guide/webhooks#sending-every-event).
- **Errors of Stripe itself** with `hasServerError()`, and the automatic retries of stripe-php. [Read the guide](/guide/connection-problems#errors-of-stripe).
- **Tests on a fixed day** with `timeStartsAt()`, and Stripe's own delays with `hasDelays()`. [Read the guide](/guide/time#a-fixed-day).
- **Payouts to people in 112 countries**. [Read the guide](/guide/global-payouts#other-countries).

**Local server**

- **Apple Pay, Google Pay, Link** and every other payment method of the fake in card forms, and Connect's embedded components. [Read the guide](/guide/card-forms).
- **38 languages** on the pages for customers and in card forms, and 35 on the pages for sellers. No native speaker has read the translations yet. [Read the guide](/guide/local-server#languages).
- **More on the pages**: quantities, optional items, currencies, tax IDs and saved cards in Checkout, more changes in the customer portal, and a dashboard for connected accounts.

**Other Stripe products**

- **Reports with content**, and **Sigma queries** that run on what happened in your test, on 187 of Stripe's 256 tables. In PHP this needs the extension `sqlite3`. [Read the guide](/guide/reports).
- **Terminal, Issuing, Treasury, Identity, bank connections and Climate** cover most of what was missing. [See the new methods](/reference/api/other-products).

For the local server, all of this needs version 0.5.0 or later of the npm package. The Rust crate has not changed.

### Answers that are different

These are the changes that most tests can meet. Each heading links the pull requests with the full lists.

**Subscriptions and invoices** ([#51](https://github.com/jonobuilds/stripe-fake/pull/51), [#58](https://github.com/jonobuilds/stripe-fake/pull/58))

- On an invoice for several items, credits come first and then charges, each in the order of the items.
- With several discounts, each one is rounded by itself, which can move an amount by a penny.
- Restarting the billing period in the flexible billing mode gives nothing back while the price stays the same.
- After a hard decline, such as a stolen card, retries are counted but the card is not charged again until the customer has another one.
- In the classic billing mode, a first period that starts on the 28th to 31st is a share of the longer month.
- `quantity` of a subscription with one metered price is 1, not null.
- `chargesTax()` for a place stops the test when a customer there buys something for which no call fits.

**Payments and refunds** ([#54](https://github.com/jonobuilds/stripe-fake/pull/54), [#55](https://github.com/jonobuilds/stripe-fake/pull/55), [#59](https://github.com/jonobuilds/stripe-fake/pull/59))

- `automatic_payment_methods` together with `confirmation_method` is refused.
- After a refund failed, another refund of the same payment is refused, and `amount_refunded` goes back to 0.
- OXXO and Boleto payments cannot be refunded. Refunds of Konbini and PromptPay start as `requires_action`.
- An OXXO voucher lasts until the end of the fifth day in Mexico City. It was three days. While a payment waits for it, it cannot be cancelled or changed.
- A held payment by Affirm, Korean cards or Sunbit can only be captured in full.
- Refusals by Klarna, WeChat Pay, Pay by Bank, Cash App, FPX, Wero and Zip have Stripe's codes, and charges have more details.
- `last_payment_error` and `last_setup_error` name the payment method.

**Checkout and the customer portal** ([#52](https://github.com/jonobuilds/stripe-fake/pull/52), [#55](https://github.com/jonobuilds/stripe-fake/pull/55), [#56](https://github.com/jonobuilds/stripe-fake/pull/56))

- The pages of the local server follow the language of the browser when nothing else names one. They were always in English, so a browser test that looks for English words needs a browser in English.
- `payment_intent.requires_action` is sent when the bank asks during Checkout.
- Cancelling in the portal at the end of the period sets `cancel_at`, and `cancel_at_period_end` only in the classic billing mode.
- A portal configuration with `subscription_update` also needs `payment_method_update`.

**Card forms** ([#49](https://github.com/jonobuilds/stripe-fake/pull/49))

- They were compared with the real Stripe.js. The Payment Element fires `ready` before its first `change`, errors have Stripe's words for customers, and with Stripe.js `endive` the page uses `allowedPaymentMethodTypes`, not `paymentMethodTypes`.

**Stripe Tax API and settings** ([#57](https://github.com/jonobuilds/stripe-fake/pull/57), [#59](https://github.com/jonobuilds/stripe-fake/pull/59))

- Every line of a tax calculation needs its own `reference`, an address needs an `address_source`, and one in the US a `postal_code`. A calculation can be recorded once.
- Tax codes that Stripe does not have are refused.
- `*` cannot be combined with other event types on a webhook endpoint. Payment method domains and configurations, and balance settings, are checked as at Stripe.

**Requests, webhooks and time** ([#46](https://github.com/jonobuilds/stripe-fake/pull/46), [#50](https://github.com/jonobuilds/stripe-fake/pull/50))

- Requests are retried when your application sets `max_network_retries`.
- An endpoint with a version older than 2023-08-16 gets its events in that version.
- When time passes, there are more refund events, payouts below `/v2` move on, and the local server sends failed webhooks again.

**Other Stripe products** ([#48](https://github.com/jonobuilds/stripe-fake/pull/48), [#53](https://github.com/jonobuilds/stripe-fake/pull/53))

- On a card reader, amounts that end in 01, 05, 55, 65 or 75 are declined, as in Stripe test mode.
- A purchase with an issued card in another currency needs both amounts, or an exchange rate.
- Wrong columns and parameters of reports are refused, and a query without `csv` runs its SQL.

### Not compared with Stripe

- Issuing and Treasury, connected accounts made with `/v1/accounts`, and the wallets, Link and Connect components of the local server. They follow Stripe's documentation.
- Some payment methods, and some answers after the customer left for another page. The [documentation](/reference/unconfirmed) names them.

## 0.13.0 {#v0-13-0}

30 December 2026 · npm 0.4.0 · [All changes on GitHub](https://github.com/jonobuilds/stripe-fake/compare/v0.12.1...v0.13.0)

stripe-fake 0.13.0 lets a browser test click through your own card form, adds 40 payment methods, and follows Stripe more closely for billing credits, retries and scheduled plan changes.

Some tests that pass on 0.12.1 can need a change. Read "Answers that are different" below before you update, above all if you test unpaid subscriptions or trials in Checkout.

### New

- **Card forms in a browser.** The local server has a stand-in for Stripe.js, for applications with Stripe Elements or embedded Checkout. Your page stays as it is, and the test types a card, passes bank authentication or is declined. [Read the guide](/guide/card-forms).
- **40 more payment methods**, such as Link, Cash App, Afterpay, Alipay, Pix and Swish, and direct debits in Canada, Australia and New Zealand. [Read the guide](/guide/payment-methods).
- **PayPal, Klarna and others saved for later**, and used for subscriptions and invoices. [Read the guide](/guide/payment-methods#saving-paypal-klarna-and-others).
- **Connect onboarding** as a page on the local server, where you choose what Stripe finds. [Read the guide](/guide/local-server#connect-onboarding).
- **Billing credits** pay for metered usage on invoices. [Read the guide](/guide/usage-billing#billing-credits).
- **Previews of scheduled plan changes**, with `schedule` in `invoices/create_preview`, and automatic tax in subscription schedules.
- **Your own retry policy**, with `retriesPayments(4, withinDays: 7)` or `retriesPaymentsAfter(3, 5, 7)`.
- **A program for Macs with an Intel processor.** It is tested with Apple's emulation, not on such a Mac.

For the local server, all of this needs version 0.4.0 or later of the npm package. The Rust crate has not changed.

### Answers that are different

**Subscriptions and invoices**

- A failed payment is retried eight times, 42 hours apart. It was four times, two days apart. When time passes, an unpaid subscription is cancelled about 14 days after its renewal instead of 8.
- After `renews()`, `failsToRenew()` and the other methods that move a subscription, `created` of the events is the day on which they happen. It was the current day.
- A preview for a subscription with a schedule counts the next phase.
- An update of a schedule leaves out the phases that are over, and is refused when it names one. `trial_end` of a phase in an update now works.
- A discount in a proration is rounded as at Stripe, which moves some amounts by one penny.
- Voiding or expiring a credit grant makes a credit balance transaction. A grant that begins later has none until then. The credit summary for metered prices leaves out grants for single prices.
- Previewing a credit note for a paid invoice no longer needs to say where the money goes.

**Checkout and payments**

- Checkout refuses a trial that ends within two days or after more than 730, and a request with both `trial_end` and `trial_period_days`.
- A Checkout page without named payment methods offers more of them.
- A subscription whose default is a PayPal that nobody approved is `incomplete`, and waits for the customer.
- A refused payment by a method that opens a page leaves a charge with `captured: true` and the full `amount_captured`. The error code of Afterpay and Alipay is `payment_intent_payment_attempt_failed`.
- A PayPal refund has no `balance_transaction` while it is pending, and its payer has an email address when the payment names none.

### Fixed

- A payment that waits for a method such as Klarna can be confirmed again with a card. The test stopped there before.
- The `invoice.upcoming` event of a seven-day trial with a test clock could go missing.

### Not compared with Stripe

- The stand-in for Stripe.js and the onboarding page. They follow Stripe's documentation.
- What happens after the customer approves or refuses, for some of the new payment methods. The [documentation](/reference/unconfirmed) names them.

## 0.12.1 {#v0-12-1}

30 December 2026 · npm 0.3.1 · [All changes on GitHub](https://github.com/jonobuilds/stripe-fake/compare/v0.12.0...v0.12.1)

stripe-fake 0.12.1 fixes two security problems in the local server. Update if you run `stripe-fake` as a command, from Composer or npm. Tests in PHP that use the fake directly are not affected.

### Security

- **A website could use your local server.** While the server ran, a malicious website that you opened could reach it by letting its own name lead to your computer (DNS rebinding). It could then make the server send webhooks to other addresses on your computer or private network, and see which status they answered with. It could not run code or read files. The server now refuses requests for any name that somebody could register on the internet.
- **A program on your computer could freeze the server**, with a malformed request or by not reading its answer. Neither stops the server any more.

For the npm package, update to 0.3.1. The Rust crate starts the server that npm or Composer installed, so update that one. The crate itself has not changed.

### If the server refuses your address

It answers to IP addresses, `localhost`, names without a dot, and names that end in `.localhost`, `.test` or `.internal`, such as `host.docker.internal`. If you gave it another name, use `http://127.0.0.1` with the port instead.

### How the packages are built

The build now checks the PHP and OpenSSL sources that go into the npm packages against known checksums, and every GitHub Action is fixed to one commit.

## 0.12.0 {#v0-12-0}

29 December 2026 · npm 0.3.0 · [All changes on GitHub](https://github.com/jonobuilds/stripe-fake/compare/v0.11.0...v0.12.0)

stripe-fake 0.12.0 opens Checkout and the customer portal in your browser, lets time pass by itself, and covers seven more Stripe products.

Most tests that pass on 0.11.0 need no changes. Two answers are different:

- On the local server, the addresses of pages such as Checkout now start with `http://127.0.0.1`, and open. In a PHP test they stay those of Stripe.
- `allowed_payment_method_types` of a payment or setup is null when the request named `payment_method_types`, as at Stripe. This shows on API versions 2026-07-29.dahlia and 2026-08-26.dahlia.

### New

- **Pages in your browser**, on the local server: Checkout, payment links, the customer portal, invoices, receipts and card authentication. Pay with Stripe's test cards. The pages look different from Stripe's. [Read the guide](/guide/local-server#pages-in-a-browser).
- **Time that passes by itself.** `$stripe->timePasses('1 month')` runs every renewal, retry, trial end and expiry that falls due, in order. `timeRuns()` and the server's `--speed` let time go on without further calls. Nothing happens by itself unless you ask for it. [Read the guide](/guide/time).
- **More products**: Terminal, Identity, Financial Connections, Issuing, Treasury, Climate and Sigma, and financial reports. [See the methods](/reference/api/other-products).
- **File uploads on the local server**, from curl and Stripe's own libraries. [Read the guide](/guide/local-server#uploading-files).
- **Webhooks to `https://` addresses** on your computer or private network, also with a certificate that you signed yourself. [Read the guide](/guide/local-server#https).
- **The local server on Windows**, for x64 processors.

For tests in other languages, all of this needs version 0.3.0 or later of the npm package.

### Fixed

- A SetupIntent accepts `flow_directions`, which used to fail the test.
- The first invoice of a subscription schedule could stay a draft when a second passed while the subscription began.

### Not compared with Stripe

- Issuing, Treasury and Sigma, and the results of Identity and Financial Connections. They follow Stripe's documentation.
- When things happen as time passes. Stripe retries a failed renewal up to eight times in two weeks by default, and the fake four times, two days apart.
- What the customer portal does.

## 0.11.0 {#v0-11-0}

29 December 2026 · npm 0.2.0 · [All changes on GitHub](https://github.com/jonobuilds/stripe-fake/compare/v0.10.0...v0.11.0)

stripe-fake 0.11.0 sends webhooks to your application from the local server, and shows how to use the fake in Go, Rust, JavaScript, Python and Ruby.

Tests that pass on 0.10.0 need no changes. One thing to know if you use the local server: a webhook endpoint or event destination that your application registers with an `http://` address on your computer or private network now really receives its events.

### New

- **Webhooks from the local server**, signed as Stripe signs them. Start it with `vendor/bin/stripe-fake --forward-to=http://localhost:3000/stripe/webhook`, or give each test an address of its own through `/_fake/webhooks`. Your test can wait until your application has answered them all, see how each one went, and send the failed ones again. [Read the guide](/guide/local-server#receiving-webhooks).
- **Registered endpoints and event destinations** get the events that they asked for, including those of connected accounts and thin events.
- **The server on npm and crates.io**, so that tests in other languages don't need PHP. Run `npm install --save-dev stripe-fake`, on Linux or on a Mac with Apple Silicon, or `cargo add --dev stripe-fake`. The crate starts the command from npm or Composer, so install that as well. Webhooks need version 0.2.0 or later of both.
- **A guide for other languages**, with a complete test for Go, JavaScript, Python and Ruby. [Read the guide](/guide/other-languages).

The local server is still experimental: its command and the `/_fake` address can change in any release.

### Limits of these webhooks

- They go only to `http://` addresses on your computer and in its private network.
- Each address gets them one at a time and in order. Stripe does not promise that.
- A failed webhook is sent again only when your test asks for it.
- Which endpoint gets an event follows Stripe's documentation, and was not compared with Stripe.

In PHP, a test still takes an event with `lastEvent()` and hands it to your application.

## 0.10.0 {#v0-10-0}

29 December 2026 · [All changes on GitHub](https://github.com/jonobuilds/stripe-fake/compare/v0.9.0...v0.10.0)

stripe-fake 0.10.0 can test payments from AI agents, and can run as a local server for tests in other languages. Both are early: the first follows a preview of Stripe, and the second is experimental.

Tests that pass on 0.9.0 need no changes.

### New

- **Payments from AI agents**, with Stripe's shared payment tokens. A test can grant a token, charge it, revoke it, or let it expire with `sharedPaymentToken($id)->expires()`. The maximum, the currency and the expiry are enforced, and one payment uses a token up. Stripe can still change this preview. [Read the guide](/guide/shared-payments).
- **A local server** for tests in Rust, Go, JavaScript or any other language. Start it with `vendor/bin/stripe-fake`, and point your Stripe library at `http://127.0.0.1:12111` with any test key. Every key has a Stripe of its own, so tests can run side by side. The command and its `/_fake` address can still change. [Read the guide](/guide/local-server).
- **A Rust package** that starts the server for your tests, in the repository and not on crates.io yet. It was tried with a Laravel Rust application and the community package `laravel-cashier`.
- **New documentation**, with one page for each topic.

### Not confirmed against Stripe

- What happens to a payment with a shared payment token after the customer authenticates.
- The event for an expired token, which Stripe documents for every token but sends in test mode only after a payment was tried.
- The limit of a recurring token over a whole period. The fake checks each payment on its own.

The local server does not send webhooks by itself and takes no file uploads.

## 0.9.0 {#v0-9-0}

29 December 2026 · [All changes on GitHub](https://github.com/jonobuilds/stripe-fake/compare/v0.8.0...v0.9.0)

stripe-fake 0.9.0 adds automatic tax, direct debits, Klarna and nine other payment methods, and support for Laravel Cashier 15.

### Changes that can break your tests

**Subscriptions and invoices**

- **Waiting invoice items** go on the first invoice of a new subscription, so its total can be higher. Before, they went on the next one. Checkout and quotes still leave them waiting. This also applies to subscription schedules and to previews of a new subscription.
- **Previews of a new subscription** take `trial_end` into account.
- **Lines of a first invoice** come in Stripe's order: part of a period, fees from `add_invoice_items`, items that waited, then the full period and usage.
- **Before API version 2025-03-31.basil**, `invoices->upcoming()`, and `invoices->createPreview()` with only a customer, return a preview when invoice items wait, instead of `invoice_upcoming_none`. With a `subscription_*` parameter for a customer without a subscription, `upcoming()` is refused with 400 instead of 404.

**Checkout and bank debits**

- A Checkout Session that names its payment methods without `card` no longer completes with a test card. Name a method that the page has.
- A failed US bank debit has a `balance_transaction`, a `failure_balance_transaction` and the error of its test account.

**Connect**

- `application_fee.created` comes after `payment_intent.succeeded`, and so does `transfer.created` with `automatic_async`. The connected account also gets `payment.created`.
- Payments with a destination have a `transfer_group`.
- Refused, as at Stripe: `transfer_data[amount]` above the total, a connected account as its own destination, and another or an empty `transfer_data` on an existing payment.
- Accepted, as at Stripe: `refund_application_fee` on the reversal of a transfer without a fee, and refunding a fee again after it was refunded in full.
- Balance entries of fees and reversals, and some errors, have Stripe's values.

**Others**

- `last_payment_error` is empty after any update of a payment.
- Tax calculations give the reason `not_collecting` and a taxable amount of 0 for a product that is not taxable, instead of `product_exempt`.
- `customer_tax_exempt` on an invoice, and `customer_details[tax_exempt]` on a Checkout Session, show the customer's own value instead of always `none`.

### New

- **Automatic tax** on invoices, subscriptions, Checkout, payment links, quotes and previews. Say what Stripe charges with `chargesTax(20)`, or `chargesTax(20, country: 'GB')` for one country.
- **Direct debits** by Bacs, SEPA and US bank account, for payments, invoices, subscriptions and Checkout. The money arrives with `lastPayment()->settles()`, or not with `failsToSettle()`.
- **Payments that open another page**: Klarna, iDEAL, PayPal, Bancontact, EPS, Przelewy24, TWINT, Pay by Bank, Amazon Pay and Revolut Pay. Use `browser($id)->pays('klarna')` or `checkout($id)->completes('klarna')`.
- **For tests**: `browserSetup($id)->savesBankAccount()`, `lastPayment($id)` to choose among several payments, and names of payment methods for `pays()`, `leaves()`, `staysProcessing()` and `completes()`.
- **Laravel Cashier 15** works. Versions 15.0, 15.4, 15.5 and 15.8 were tried, next to 16.12. Cashier 14 and older need an older stripe-php than the fake supports.
- **Application fees, transfers and reversals of payments** were compared with Stripe test mode and corrected. Taking a transfer back gives the connected account a refund that can be retrieved there.

### Not confirmed against Stripe

- Klarna, Pay by Bank and TWINT after the customer has gone to their page.
- Fees and transfers of subscriptions, invoices, payment links and quotes, and accounts made with `/v1/accounts`.
- Automatic tax on several levels, such as a US state and city. The fake has one percentage for each country.

Automatic tax in subscription schedules, and saving Klarna and the others for later payments, are not supported and stop the test.

## 0.8.0 {#v0-8-0}

29 December 2026 · [All changes on GitHub](https://github.com/jonobuilds/stripe-fake/compare/v0.7.0...v0.8.0)

stripe-fake 0.8.0 adds a billing date to Checkout.

### Changes that can break your tests

Both are about subscriptions whose first bill covers only part of a period, such as with `billing_cycle_anchor`:

- **A coupon with `duration=once`** is used up by that first bill. Before, it was taken off the next invoice too.
- **Fees from `add_invoice_items`** come after the part of the period on the first invoice. Before, they came first.

### New

- **A billing date in Checkout**: `subscription_data` takes `billing_cycle_anchor` and `proration_behavior`, and `billing_cycle_anchor_config` from stripe-php 20.3. The customer pays for the time until that day, or nothing with `proration_behavior=none`. This is what Laravel Cashier's `anchorBillingCycleOn()` sends.
- **The issuer of the invoices**: `subscription_data[invoice_settings][issuer]` in Checkout.

### Corrections

- The notes of 0.6.0 say that the meter event stream was not compared with Stripe test mode. It was, and it matches.
- The documentation said that some things are missing or were not compared, although they work: accounts below `/v2`, `Stripe-Context` below `/v2/money_management` and `/v2/core/vault`, the `context` of thin events, and a trial with `add_invoice_items` in the first phase of a schedule.
- The limits page now says that all secret keys share the same fake data within a test.

### Not confirmed against Stripe

An issuer that is a connected account follows Stripe's documentation.

## 0.7.0 {#v0-7-0}

29 December 2026 · [All changes on GitHub](https://github.com/jonobuilds/stripe-fake/compare/v0.6.0...v0.7.0)

stripe-fake 0.7.0 adds the rest of Stripe's `/v2` API.

### Changes that can break your tests

- **A connected account that is not ready** is refused payments, card setups and transfers, as at Stripe. Call `connectedAccount($id)->finishesOnboarding()` first, or make a ready one with `connectAccount()`.
- **A destination** needs the `transfers` capability.

### New

- **Events below `/v2`**: `/v2/core/events` and event destinations. Every event of `/v1` also has its thin event, which `lastEvent('v1.payment_intent.succeeded')` gives you.
- **Accounts below `/v2`**: accounts, persons, account links and tokens, from stripe-php 19.1.
- **Payouts to other people**, from stripe-php 22.1: financial accounts, bank accounts, outbound payments, payout intents and Confirmation of Payee. Start with `hasFinancialAccount()`, then use `payoutIntent()`, `outboundPayment()` and `inboundTransfer()`.
- **Product catalogue imports**, from stripe-php 20.2: `catalogueImport()`.
- **Claimable sandboxes**, from stripe-php 23.1: `claimableSandbox()`.
- **Account signals**, from stripe-php 24.0: `accountEvaluation()` and `hasAccountSignal()`.

### Not confirmed against Stripe

Payouts, checks of names, imports, claimable sandboxes and account signals follow Stripe's documentation, and were not compared with Stripe test mode.

## 0.6.0 {#v0-6-0}

29 December 2026 · [All changes on GitHub](https://github.com/jonobuilds/stripe-fake/compare/v0.5.0...v0.6.0)

stripe-fake 0.6.0 works with every stable stripe-php release from 12.8.1 to 24.0.0, and with Laravel Cashier 16.

### Changes that can break your tests

- **Declined payments** have Stripe's own wording. A test that compares the old text fails.
- **Amounts below Stripe's minimum** are refused, such as 29 pence or 49 US cents. Call `acceptsSmallAmounts()` to turn this off. An invoice below the minimum is carried over to the next one.
- **Event counts change**: a test clock sends `invoice.upcoming` seven days before a renewal, and an expired hold sends `charge.expired`.
- **Percentages are floats** (`10.0`), so `toBe(10)` on `percent_off` fails.
- A subscription that ends with its period gets a last invoice when usage or prorations are waiting.
- Before API version 2025-03-31.basil, releasing a hold makes a refund, also in lists. The refund expectations still count only what your code refunded.
- A metered price in Checkout takes no quantity and costs 0 at first.
- `discount` on an invoice or subscription is null when there are several discounts. The `products` of a portal configuration only show when expanded. Releasing a schedule moves `canceled_at`.
- `coupon` together with `discounts` in one schedule phase stops the test.
- `final_capture` on an ordinary payment is Stripe's error now, and not an unsupported call.

### New

- **Laravel Cashier 16**, including `reportMeterEvent()`. `billing_cycle_anchor` in Checkout is not supported yet.
- **Usage below `/v2`**: `meterEvents`, `meterEventAdjustments`, `meterEventSession` and `meterEventStream`, from stripe-php 16.
- **Billing modes** (`classic` and `flexible`), `subscriptions->migrate()`, tiered prices and `transform_quantity`.
- **Payments**: `/v1/charges`, incremental authorisation, several captures, US bank accounts, microdeposits and bank transfers.
- **Checkout**: `entersPromotionCode()`, `choosesShipping()`, `choosesAmount()`, `currency_options` and `custom_unit_amount`. `requiresShippingAddress()` makes `completes()` fail when the page asks for a shipping address and your test gives none.
- **Subscriptions**: changes to incomplete and unpaid ones, trials that start later, and `invoice.upcoming` with `willRenew()`.

### Not confirmed against Stripe

Connect fees and transfers, the meter event stream and a few other answers follow Stripe's documentation, and were not compared with Stripe test mode.

## 0.5.0 {#v0-5-0}

28 December 2026 · [All changes on GitHub](https://github.com/jonobuilds/stripe-fake/compare/v0.4.0...v0.5.0)

stripe-fake 0.5.0 adds Checkout, quotes, schedules, disputes, Connect and the rest of billing.

### Changes that can break your tests

- A finalised invoice accepts only the changes that Stripe accepts.
- An invoice for a subscription also bills the items that wait for the customer.
- Money is rounded the same on every PHP version. On PHP 8.3 a tax could be a penny more than at Stripe.

### New

- **Selling**: Checkout sessions, payment links, the customer portal and quotes.
- **Subscriptions**: changes of plan with prorations, upgrades that wait for payment, schedules, pauses, billing dates, test clocks and billing by use.
- **Prices and invoices**: plans, coupons, promotion codes, tax rates, credit notes and invoice items.
- **Money**: charges, the balance, disputes, payouts, top-ups and cash balances.
- **Connect**: accounts, transfers, application fees, and direct and destination charges.
- **Others**: Stripe Tax, files, Radar lists, events, search and account settings.

## 0.4.0 {#v0-4-0}

28 December 2026 · [All changes on GitHub](https://github.com/jonobuilds/stripe-fake/compare/v0.3.1...v0.4.0)

stripe-fake 0.4.0 goes past the first payment of a subscription.

### Changes that can break your tests

- `last_payment_error` is gone once a payment waits for authentication or is cancelled.
- `save_default_payment_method` keeps a card only when it is attached to the customer.

### New

- **Renewals** with `renews()`, `failsToRenew()` and `renewalRequiresAction()`, and the retries after them with `retries()`, `retryFails()` and `stopsRetrying()`.
- **The end of a trial or an unpaid subscription** with `trialEnds()` and `expires()`.
- A payment that waits for authentication can be confirmed with another card. The test stopped there before.

## 0.3.1 {#v0-3-1}

28 December 2026 · [All changes on GitHub](https://github.com/jonobuilds/stripe-fake/compare/v0.3.0...v0.3.1)

### New

- **`toHaveCapturedOnce()`** passes when money was captured exactly once, in any currency.

## 0.3.0 {#v0-3-0}

28 December 2026 · [All changes on GitHub](https://github.com/jonobuilds/stripe-fake/compare/v0.2.0...v0.3.0)

stripe-fake 0.3.0 adds subscriptions, trials and invoices.

### New

- **Subscriptions**: create, update, retrieve, list and cancel them, now or at the end of the period. The first payment can succeed, be declined, need authentication or wait for the customer.
- **Trials**, with or without a saved card.
- **Invoices**: retrieve and list the one that starts a subscription.
- **What would take weeks**: `subscription($id)->ends()` and `trialWillEnd()`.

## 0.2.0 {#v0-2-0}

28 December 2026 · [All changes on GitHub](https://github.com/jonobuilds/stripe-fake/compare/v0.1.0...v0.2.0)

stripe-fake 0.2.0 adds products, prices, card management and `expand`.

### New

- **Products and prices**: create, update, retrieve and list them, and delete products.
- **Cards**: list the cards of a customer, make one from a test token, and update a saved one.
- **SetupIntents**: update and cancel them.
- **`expand`** on every endpoint that returns an object or a list, with the charge behind `latest_charge`.

## 0.1.0 {#v0-1-0}

28 December 2026 · [All changes on GitHub](https://github.com/jonobuilds/stripe-fake/tree/v0.1.0)

The first release: payments, refunds, saved cards, customers and webhooks in Pest and PHPUnit, with declines, authentication, lost responses, failed connections and rate limits.
