---
description: Every public method of stripe-fake, with its signature, its parameters and what it does.
---

# API reference

## Introduction

This reference describes every method that a test can call. To learn how to test something, begin with the [documentation](/guide/getting-started) instead. To find a call quickly, use the [cheat sheet](/reference/outcomes).

Each entry says what the method does, shows a call, and ends with its signature and parameters:

- **`$stripe`** is the object that `StripeFake::install()` returns. The methods below are called on it.
- **Chained methods** have both names in their title, such as `browser()->pays()`.
- **Amounts** are integers in the smallest unit of the currency, as at Stripe, so `10000` is £100.00.
- **Mistakes in a test** throw a [`StripeFakeException`](./exceptions#stripe-fake-exception), and never one of stripe-php's exceptions.
- **"Since"** names the release that added a method. Methods without it have been there since 0.1.0.
- **Anything not listed here** is internal, and can change in any release. Before version 1.0, names listed here may change too. The release notes say so.

## Setup and settings

| Method | What it does |
| --- | --- |
| [`StripeFake::install()`](./setup#install) | Replaces the network until the test ends. |
| [`StripeFake::finish()`](./setup#finish) | Cleans up. Pest and the PHPUnit trait call it for you. |
| [`respondTo()`](./setup#respond-to) | Answers an endpoint that the fake does not support. |
| [`acceptsSmallAmounts()`](./setup#accepts-small-amounts) | Turns off Stripe's minimum amounts. |
| [`requiresShippingAddress()`](./setup#requires-shipping-address) | Makes a Checkout page insist on an address. |
| [`chargesTax()`](./setup#charges-tax) | Says what Stripe Tax and automatic tax charge. |
| [`chargesSalesTax()`](./setup#charges-sales-tax) | Says what a state, a county, a city and districts in the United States charge. |
| [`chargesFees()`](./setup#charges-fees) | Says what Stripe keeps of each payment. |
| [`settlesIn()`](./setup#settles-in) | Names the currency of your account and the exchange rates. |
| [`allowsOvercapture()`](./setup#allows-overcapture) | Lets your account capture more than a card holds. |
| [`acceptsCardNumbers()`](./setup#accepts-card-numbers) | Lets your application send the numbers of test cards. |
| [`acceptsCardTokens()`](./setup#accepts-card-tokens) | Lets your account save cards for customers from tokens. |
| [`switchesOff()`](./setup#switches-off) | Names payment methods that your account does not have. |
| [`locatesIpAddress()`](./setup#locates-ip-address) | Says where Stripe Tax finds an IP address. |
| [`hasCatalogue()`](./setup#has-catalogue) | Your own products and prices, with their real IDs. |
| [`hasRadarRule()`](./setup#has-radar-rule) | A rule of Radar that decides about payments by card. |
| [`radarSees()`](./setup#radar-sees) | What Radar knows about the next payments. |
| [`radarSession()`](./setup#radar-session) | The ID of a Radar session that a browser made. |
| [`forwardsRequests()`](./setup#forwards-requests) | What another payment processor answers when you forward a card to it. |
| [`hasCustomPaymentMethod()`](./setup#has-custom-payment-method) | A payment method of your own, for payment records. |
| [`accountWithKey()`](./setup#account-with-key) | A second Stripe account, with a secret key of its own. |

## Checking the result

| Method | What it does |
| --- | --- |
| [Pest expectations](/reference/expectations) | `toHaveCaptured()`, `toHaveRefunded()` and the others. |
| [`captured()`](./money#captured) and [`timesCaptured()`](./money#times-captured) | What was captured, and how many times. |
| [`refunded()`](./money#refunded) and [`timesRefunded()`](./money#times-refunded) | What was refunded, and how many times. |
| [`captures()`](./money#captures) and [`refunds()`](./money#refunds) | Every capture and refund, on every account. |
| [`requests()`](./money#requests) | Every request that your code made. |
| [`lastEvent()`](./events#last-event) and [`events()`](./events#events) | The webhook events that Stripe would have sent. |
| [`deliverWebhooks()`](./events#deliver-webhooks) | Hands every new event to your webhook route. |
| [`webhooksArrive()`](./events#webhooks-arrive) and [`mayBeInterrupted()`](./events#may-be-interrupted) | Repeats webhooks, changes their order, or stops your application in the middle of one. |
| [`webhooksHaveVersion()`](./events#webhooks-have-version) | The API version of your webhook endpoint. |
| [`webhookUpgrade()`](./events#webhook-upgrade) | What your webhooks lose in a newer API version. |
| [`customEvent()`](./events#custom-event) | An event that you describe yourself. |

## Before your code calls Stripe

| Method | What it does |
| --- | --- |
| [`nextConfirmation()`](./planned-outcomes#next-confirmation) | How the next payment ends. |
| [`nextSetup()`](./planned-outcomes#next-setup) | How the next SetupIntent ends. |
| [`nextCapture()`](./planned-outcomes#next-capture) | How the next capture ends. |
| [`nextRefund()`](./planned-outcomes#next-refund) | How the next refund ends. |
| [`nextRequest()`](./planned-outcomes#next-request) | Makes the next request of any kind fail. |

## What the customer does

| Method | What it does |
| --- | --- |
| [`browser()`](./customers#browser) | Pays with Stripe.js, by card or another payment method. |
| [`browserSetup()`](./customers#browser-setup) | Saves a card or a bank account with Stripe.js. |
| [`browserAuthentication()`](./customers#browser-authentication) | Answers the bank for 3D Secure without a payment. |
| [`checkout()`](./customers#checkout) | Fills in the page of a Checkout Session. |
| [`openPaymentLink()`](./customers#open-payment-link) | Opens a payment link. |

## What happens later

| Method | What it does |
| --- | --- |
| [`timePasses()`](./later#time-passes) | Time goes by, and everything that is due happens. |
| [`hasDelays()`](./later#has-delays) | Search, usage and payments are behind, as at Stripe. |
| [`timeRuns()`](./later#time-runs) and [`timeStops()`](./later#time-stops) | Time passes by itself, also faster. |
| [`timeStartsAt()`](./later#time-starts-at) and [`timeFollows()`](./later#time-follows) | The test takes place on a fixed day, or by the clock of your application. |
| [`retriesPayments()`](./subscriptions#retries-payments) and [`retriesPaymentsAfter()`](./subscriptions#retries-payments-after) | How often your account retries a failed payment. |
| [`afterLastRetry()`](./subscriptions#after-last-retry) | What your account does when the last retry fails. |
| [`announcesRenewals()`](./subscriptions#announces-renewals) | How many days before a renewal `invoice.upcoming` comes. |
| [`lastPayment()`](./later#last-payment) | A payment that is processing settles or fails. |
| [`lastRefund()`](./later#last-refund) | A refund fails, a pending one succeeds, one gets its reference number, or the customer says where the money goes. |
| [`renewCard()`](./later#renew-card) | The bank gives a customer a new card, and Stripe updates the saved one. |
| [`verifyTaxId()`](./later#verify-tax-id) | The government answers whether a tax ID exists. |
| [`disputePayment()`](./later#dispute-payment) and [`dispute()`](./later#dispute) | A cardholder disputes a payment, and the bank decides. |
| [`warnOfFraud()`](./later#warn-of-fraud) and [`openReview()`](./later#open-review) | The bank warns of fraud, or a payment has to be reviewed. |
| [`sharedPaymentToken()`](./later#shared-payment-token) | The token of an AI agent expires. |
| [`fundsBecomeAvailable()`](./later#funds-become-available) | The money of payments can be used. |
| [`paysOutAutomatically()`](./later#pays-out-automatically) | Stripe pays out by itself while time passes. |
| [`payout()`](./later#payout) and [`topUp()`](./later#top-up) | The bank accepts or refuses a payout or top-up, or takes a top-up back. |
| [`subscription()`](./subscriptions#subscription) | Renewals, retries, trials and the end of a subscription. |
| [`checkAccess()`](./subscriptions#check-access) and [`accessStory()`](./subscriptions#access-story) | Whether your application gives the right customers access, from the trial to a dispute. |
| [`subscriptionSchedule()`](./subscriptions#subscription-schedule) | A schedule starts, and its phases end. |
| [`invoice()`](./subscriptions#invoice) | An invoice is late, or was paid twice. |

## Other products

| Method | What it does |
| --- | --- |
| [`reader()`](./other-products#reader) | A customer holds their card against a reader of Terminal. |
| [`appReview()`](./other-products#app-review) | Stripe reviews an app for your readers. |
| [`verification()`](./other-products#verification) and [`verificationFlow()`](./other-products#verification-flow) | A person proves who they are to Identity, or fails to. |
| [`issuedCard()`](./other-products#issued-card) and [`issuedDispute()`](./other-products#issued-dispute) | Someone pays with a card of Issuing, and disputes are decided. |
| [`asksAboutPurchases()`](./other-products#asks-about-purchases) and [`challengesFraud()`](./other-products#challenges-fraud) | Every purchase asks your application, or the cardholder. |
| [`checksCardholders()`](./other-products#checks-cardholders) | Stripe looks for what the terms for cardholders need. |
| [`issuedCardholder()`](./other-products#issued-cardholder) | Stripe needs something from a person who has a card. |
| [`banksWith()`](./other-products#banks-with) | Payouts go to a financial account of Treasury. |
| [`connectBank()`](./other-products#connect-bank) and [`connectedBank()`](./other-products#connected-bank) | A customer connects a bank account, and the bank answers. |
| [`reportRun()`](./other-products#report-run) and [`runScheduledQuery()`](./other-products#run-scheduled-query) | A financial report or a query of Sigma is ready. |
| [`fileContent()`](./other-products#file-content) | What is in a file, such as the CSV of a report. |
| [`hasSavedQuery()`](./other-products#has-saved-query) | Someone saved a query of Sigma in the Dashboard. |
| [`reportType()`](./other-products#report-type) | Stripe has data for a report, or not. |
| [`climateOrder()`](./other-products#climate-order) | Carbon removal is delivered, delayed or cancelled. |
| [`climateProduct()`](./other-products#climate-product) and [`addClimateProduct()`](./other-products#add-climate-product) | Carbon removal sells out, changes its price or is new. |

## Accounts and Stripe's v2 API

| Method | What it does |
| --- | --- |
| [`connectAccount()`](./connect#connect-account) | A connected account that is ready before the test. |
| [`connectedAccount()`](./connect#connected-account) | The owner of an account finishes onboarding or disconnects. |
| [`agreeToConnect()`](./connect#agree-to-connect) and [`refuseToConnect()`](./connect#refuse-to-connect) | The owner of an account opens your link to connect it, or to install your app. |
| [`hasApp()`](./connect#has-app) and [`app()`](./connect#app) | A Stripe App, and what the people who install it do. |
| [`hasFinancialAccount()`](./v2#has-financial-account) | A financial account to pay other people from. |
| [`hasExchangeRate()`](./v2#has-exchange-rate) | The rate for payouts and purchases that change the currency. |
| [`hasPayoutFee()`](./v2#has-payout-fee) | What Stripe charges for a payout. |
| [`payoutIntent()`](./v2#payout-intent), [`outboundPayment()`](./v2#outbound-payment) and [`inboundTransfer()`](./v2#inbound-transfer) | What the bank does with money in and out of it. |
| [`catalogueImport()`](./v2#catalogue-import) | Uploads an import file, or says what Stripe finds in it. |
| [`catalogueProducts()`](./v2#catalogue-products) | The products that import files have given an account. |
| [`eventDestination()`](./v2#event-destination) | What happens to an event destination at Amazon or Azure, and what it gets. |
| [`claimableSandbox()`](./v2#claimable-sandbox) | What a user does with a sandbox. |
| [`accountEvaluation()`](./v2#account-evaluation) and [`hasAccountSignal()`](./v2#has-account-signal) | What Stripe finds out about an account. |
