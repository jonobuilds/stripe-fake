---
description: Every outcome that a test can choose, on one page, from a declined card to a lost connection.
---

# Cheat sheet

Everything succeeds unless you say otherwise. This page has the call for each outcome, with a link to the page that explains it. `$stripe` is the fake, and `$id` is the ID of the object.

## Before your code runs

Plan these first. They are used in order, and one that is never used fails the test.

| To test | Call |
| --- | --- |
| [A declined card](/guide/payments#declined-cards) | `$stripe->nextConfirmation()->declines('insufficient_funds')` |
| [A bank that asks for authentication](/guide/payments#authentication) | `$stripe->nextConfirmation()->requiresAction()` |
| [A payment that takes days](/guide/payments#payments-that-take-days) | `$stripe->nextConfirmation()->staysProcessing()` |
| [A capture that comes too late](/guide/payments#refused-captures) | `$stripe->nextCapture()->isRejected()` |
| [A refused refund](/guide/refunds#refused-refunds) | `$stripe->nextRefund()->isRejected()` |
| [A refund that stays pending](/guide/refunds#pending-refunds) | `$stripe->nextRefund()->staysPending()` |
| [A card that cannot be saved](/guide/saved-cards#setting-up-a-card) | `$stripe->nextSetup()->declines('insufficient_funds')` |
| [A response that is lost](/guide/connection-problems#lost-responses) | `$stripe->nextConfirmation()->succeedsButLosesResponse()` |
| [A request that never arrives](/guide/connection-problems#requests-that-never-arrive) | `$stripe->nextRequest()->losesConnectionBeforeSending()` |
| [Too many requests](/guide/connection-problems#rate-limits) | `$stripe->nextRequest()->isRateLimited()` |
| [Something that goes wrong at Stripe](/guide/connection-problems#errors-of-stripe) | `$stripe->nextRequest()->hasServerError()` |
| [The price IDs in your settings](/guide/products#your-own-products-and-prices) | `$stripe->hasCatalogue('stripe-catalogue.json')` |
| [Automatic tax](/guide/invoices#automatic-tax) | `$stripe->chargesTax(20)` |
| [An amount below Stripe's minimum](/guide/payments#minimum-amounts) | `$stripe->acceptsSmallAmounts()` |
| [Stripe's fees](/guide/balance#fees-and-other-currencies) | `$stripe->chargesFees(1.5, 20)` |
| [Payments in another currency than your account's](/guide/balance#fees-and-other-currencies) | `$stripe->settlesIn('gbp', ['usd' => 0.79])` |
| [Capturing more than a card holds](/guide/payments#capturing-more-or-several-times) | `$stripe->allowsOvercapture(15)` |
| [A payment method that your account does not have](/guide/payment-methods#all-the-types) | `$stripe->switchesOff('klarna')` |
| [A rule of Radar](/guide/disputes#rules) | `$stripe->hasRadarRule("Block if :card_country: = 'FR'")` |
| [A risky payment](/guide/disputes#what-radar-knows) | `$stripe->radarSees(['risk_score' => 80])` |
| [A card that you forward to another processor](/reference/api/setup#forwards-requests) | `$stripe->forwardsRequests('https://pay.example/charges', '{}')` |
| [An endpoint the fake does not support](/guide/connection-problems#unsupported-endpoints) | `$stripe->respondTo('GET', '/v1/capital/financing_offers', [...])` |

## What the customer does

Your code makes no request for these, so it learns the result from a webhook or by looking the object up.

| To test | Call |
| --- | --- |
| [Paying with Stripe.js](/guide/payments#payments-in-the-browser) | `$stripe->browser($id)->pays()` |
| [Approving a payment](/guide/payments#authentication) | `$stripe->browser($id)->completesAuthentication()` |
| [Closing the page](/guide/payments#payments-in-the-browser) | `$stripe->browser($id)->leaves()` |
| [Paying with Klarna or iDEAL](/guide/payment-methods#klarna-ideal-and-others-that-open-a-page) | `$stripe->browser($id)->pays('klarna')` |
| [Paying by direct debit](/guide/payment-methods#direct-debits) | `$stripe->browser($id)->staysProcessing('pm_bacsDebit_success')` |
| [Answering the bank without a payment](/guide/payments#3d-secure-without-a-payment) | `$stripe->browserAuthentication($id)->completes()` |
| [Saving a card](/guide/saved-cards#in-the-browser) | `$stripe->browserSetup($id)->savesCard()` |
| [Saving PayPal or Klarna](/guide/payment-methods#saving-paypal-klarna-and-others) | `$stripe->browserSetup($id)->saves('paypal')` |
| [Paying on a Checkout page](/guide/checkout) | `$stripe->checkout($id)->completes()` |
| [Buying more of something there](/guide/checkout#filling-in-the-page) | `$stripe->checkout($id)->choosesQuantity($line->id, 3)` |
| [Paying there in another currency](/guide/checkout#filling-in-the-page) | `$stripe->checkout($id)->choosesCurrency('eur')` |
| [Leaving a Checkout page until it expires](/guide/checkout#sessions-that-are-not-paid) | `$stripe->checkout($id)->expires()` |
| [Opening a payment link](/guide/checkout#payment-links) | `$stripe->openPaymentLink($id)->completes()` |
| [Finishing onboarding](/guide/connect#onboarding) | `$stripe->connectedAccount($id)->finishesOnboarding()` |

## What happens later

| To test | Call |
| --- | --- |
| [Money that arrives](/guide/payments#payments-that-take-days) | `$stripe->lastPayment()->settles()` |
| [Money that doesn't](/guide/payments#payments-that-take-days) | `$stripe->lastPayment()->failsToSettle()` |
| [A refund that fails](/guide/refunds#refunds-that-fail-later) | `$stripe->lastRefund()->fails('lost_or_stolen_card')` |
| [A customer who says where a refund goes](/guide/refunds#refunds-that-need-the-customer) | `$stripe->lastRefund()->getsBankDetails()` |
| [The number by which a refund can be traced](/guide/refunds#reference-numbers) | `$stripe->lastRefund()->getsReference()` |
| [A new card from the bank](/guide/saved-cards#cards-that-the-bank-replaces) | `$stripe->renewCard($id, 4, 2031)` |
| [An AI agent's token that expires](/guide/shared-payments#tokens-that-end-early) | `$stripe->sharedPaymentToken($id)->expires()` |
| [A month that goes by, with all that is due](/guide/time) | `$stripe->timePasses('32 days')` |
| [Who still has access](/guide/access), through all of these | `$stripe->checkAccess($subscribe, $hasAccess)` |
| [A renewal](/guide/subscriptions#renewals) | `$stripe->subscription($id)->renews()` |
| [A renewal that fails](/guide/subscriptions#renewals) | `$stripe->subscription($id)->failsToRenew()` |
| [Another try after that](/guide/subscriptions#failed-payments) | `$stripe->subscription($id)->retries()` |
| [The end of a trial](/guide/subscriptions#trials) | `$stripe->subscription($id)->trialEnds()` |
| [The end of a subscription](/guide/subscriptions#endings) | `$stripe->subscription($id)->ends()` |
| [A disputed payment](/guide/disputes) | `$stripe->disputePayment($id)` |
| [Every webhook in order](/guide/webhooks#sending-every-event) | `$stripe->deliverWebhooks(fn ($webhook) => ...)` |
| [Webhooks that repeat, or come in another order](/guide/webhooks#repeated-events-and-other-orders) | `$stripe->webhooksArrive('shuffled')` |
| [Money that can be paid out](/guide/balance) | `$stripe->fundsBecomeAvailable()` |
| [A payout that arrives](/guide/balance#payouts) | `$stripe->payout($id)->arrives()` |

## Other products

| To test | Call |
| --- | --- |
| [A card held against a reader](/guide/terminal#taking-a-payment) | `$stripe->reader($id)->presentsCard()` |
| [A card that is declined there](/guide/terminal#declined-cards) | `$stripe->reader($id)->declines('insufficient_funds')` |
| [A person who is verified](/guide/identity) | `$stripe->verification($id)->verifies()` |
| [A document that has expired](/guide/identity#checks-that-fail) | `$stripe->verification($id)->fails('document_expired')` |
| [A purchase with an issued card](/guide/issuing#approving-purchases) | `$stripe->issuedCard($id)->requests(5000)` |
| [A dispute about such a purchase](/guide/issuing#disputes) | `$stripe->issuedDispute($id)->isWon()` |
| [A customer who connects a bank account](/guide/bank-connections) | `$stripe->connectBank($id)` |
| [A report that is ready](/guide/reports) | `$stripe->reportRun($id)->succeeds()` |
| [Carbon removal that is delivered](/guide/climate#what-happens-to-an-order) | `$stripe->climateOrder($id)->isDelivered()` |

The [API reference](/reference/api/) has every method, with its parameters.
