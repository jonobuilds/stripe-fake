---
description: Answers of the fake that could not be checked against Stripe, and why.
---

# Not confirmed against Stripe

Most of the fake was compared with Stripe test mode. The answers on this page were not, or only in part. If your code depends on one of them, check it in Stripe test mode yourself.

## Payments and refunds

| Situation | What the fake answers | Why it is uncertain |
| --- | --- | --- |
| Raising an authorisation | it follows the documentation. Only Visa, Mastercard and American Express | the account used for the comparison may not do it. What Stripe refuses before it asks the bank was checked |
| Capturing after the authorisation expired | 400 `charge_expired_for_capture`. The payment has the `cancellation_reason` `expired`, or `automatic` before 2025-03-31.basil | test mode cannot let an authorisation expire. `capture_charge_authorization_expired` is also documented. The error message says it is unconfirmed |
| Charging a saved card [after its expiry date](/guide/saved-cards#expired-cards) | allowed | the bank decides. It was compared with a test clock only, where a card was still charged in the month after its last one |
| Changing `transfer_data` after a payment attempt | allowed until the money is taken | not documented. The other fields were compared |
| Confirming with a card that Stripe refuses | the error describes the payment | seen in test mode only for the card of another customer, one that has paid and one that was declined |
| Expanding the charge of a card payment that is `processing` | the test fails | never seen in test mode |
| The balance transaction of a charge | set as soon as the money is captured, or with `automatic_async` a minute later when [time passes](/guide/time), or once it is refunded | Stripe adds it some time after an `automatic_async` payment, and does not say when |
| The smallest amount of a charge | the documented minimum of the charge's own currency, and none for a currency without a figure. Once the test calls `settlesIn()`, the minimum of that currency | Stripe converts the amount to the currency in which your account is paid out, and checks it there. So without `settlesIn()` the fake can refuse 9 Mexican pesos that Stripe accepts. `acceptsSmallAmounts()` turns the minimum off |
| Capturing a payment several times (`request_multicapture`), or for more than the hold (`request_overcapture`) | it follows the documentation, with one balance transaction for each capture. After an overcapture the payment and its charge show the higher amount | the account used for the comparison may not do it |
| A connected account that gets a share of several captures | each capture has a transfer and a fee of its own, and the charge shows the first ones. An `application_fee_amount` that was agreed for the whole payment is taken once | Stripe documents that each capture can name them, and not what the charge shows |
| Cancelling a payment after a part was captured, and a part below the smallest charge | the rest is released and the part is kept. The small part is refused with `amount_too_small` | not documented |
| Several captures before API version 2025-03-31.basil | the last one adds a refund for what was not captured, as with a single capture | not documented |
| A [conversion](/reference/api/setup#settles-in) together with a transfer to a connected account | without `on_behalf_of` the money is converted to your currency and then to the account's, and with it only to the account's. The fee is in the currency of the account | it follows the documentation. The account used for the comparison has no connected account in another currency |
| A refund of [money left with you](/guide/refunds#money-left-with-you) | it follows the documentation. The money leaves the cash balance with `return_initiated`, and comes back with `return_canceled`. A refund for more than there is fails with an error of our own words | Stripe's test mode sends the email that it needs only to addresses of the account itself. The errors were compared |
| The `failure_reason` of a refund that nobody answered for 45 days | `unknown` | not documented |
| How long a customer can answer when a refund asks for a bank account | `expires_at` is 45 days later | Stripe shows the time, and does not document how it chooses it |
| The fee of a payment with [`chargesFees()`](/reference/api/setup#charges-fees) | one percentage and one fixed amount for every payment | your prices can differ by card, country and payment method. The rounding, conversions, refunds and disputes were compared in pounds |
| Errors about card numbers, once the test calls `acceptsCardNumbers()` | the documented codes | the comparison may not send card numbers |
| Several payments with a recurring [shared payment token](/guide/shared-payments) in one month | allowed, and each one up to `max_amount` | Stripe documents that limit for the whole month. Test mode does not add the payments up, and after the first one it even took one above the maximum |
| The event of a shared payment token that expires | always sent | documented for every token, but test mode sends it only when a payment was tried with the token |
| A payment with a shared payment token that the customer authenticated | it goes through and uses the token up | only the payment that waits was compared |

## Older cards and bank accounts

| Situation | What the fake answers | Why it is uncertain |
| --- | --- | --- |
| [Cards that customers have as sources](/guide/saved-cards#older-cards-and-bank-accounts), once the test calls `acceptsCardTokens()` | they follow the documentation, Stripe's specification and the bank accounts, which were compared. A payment from one shows its `source`, and `payment_method` is `null` | Stripe refused card tokens for customers in all six accounts that were tried. That refusal was compared |

## Payment methods that open a page

| Situation | What the fake answers | Why it is uncertain |
| --- | --- | --- |
| Payments that the customer approved or turned down by `boleto`, `crypto`, `link`, `pix`, `promptpay`, `sequra` and `swish` | they follow the documentation and the others, which were compared | the accounts used for the comparison do not have them, or their test pages could not be completed. The page of `crypto` needs a wallet with test coins |
| `boleto`, `promptpay`, `sequra` and `swish` | they follow the documentation and Stripe's specification | Stripe refused them in every account used for the comparison, also in Singapore and France |
| Refunds of payments by `konbini` | they wait until the customer names a bank account | Stripe asks the customer by email, and does not send such emails from a sandbox |
| PayTo with a `bsb_number` and an `account_number` | the same as the PayID that Stripe documents with the same outcome | the comparison may not send account numbers |
| When a mandate with the PayID `+revoke` of PayTo ends after a setup | a minute after the customer agreed | after a payment, Stripe took about a minute as well. After the one setup that was compared, it took about four minutes |
| `payment_intent.amount_capturable_updated` for a payment by Cash App | sent once | Stripe test mode sends it once or twice |
| When a voucher of Boleto expires | at the end of a day in Brazil | it follows the documentation. OXXO and Konbini were compared |
| Saving Link, and paying with it later | it follows the documentation, and Klarna, PayPal and the others that were compared | its test page could not be completed |
| Saving `boleto` and `crypto`, and paying with them later | they follow the documentation. Boleto is saved at once and sends a new voucher for each period, while the subscription is `past_due`. A later payment by crypto succeeds at once | the account used for the comparison does not have them |
| A later payment by a saved BLIK, Pix or UPI that fails | it fails with a generic decline | Stripe gives no test values that were compared. Later payments that succeed were |
| A later payment with a saved PayPal or similar method that the provider turns down | it fails with `payment_method_provider_decline` | Stripe has no test payment method for it. Later payments that succeed were compared |
| PayPal saved with `setup_future_usage=on_session` | it can only be charged while the customer is there | Stripe test mode answered with an error of its own |

## Bank accounts and transfers

| Situation | What the fake answers | Why it is uncertain |
| --- | --- | --- |
| Subscriptions by `acss_debit` after the first payment | they renew by themselves, once the first payment was confirmed for a subscription | documented like this. In Stripe test mode the first renewal failed and cancelled the subscription, because the account used for the comparison may not debit invoices this way |
| Account numbers instead of the name of a test account | the same as the test account with that number. In the United States and Canada it waits for microdeposits | the comparison may not send account numbers |
| Direct debits in New Zealand | they follow the documentation, and the debits in other countries | the account used for the comparison does not have them |
| Bank transfers in Mexican pesos, and bank holidays | they follow the documentation | the accounts used for the comparison take them in euros, pounds, dollars and yen only. Which payment gets the money when several wait was compared in pounds and yen |
| Refunds of bank transfers in yen | they wait until the customer names a bank account, like those in pounds | Stripe asks the customer by email, and does not send such emails from a sandbox |
| Several open invoices and payments that one bank transfer can pay together | the fake looks for up to five that need the exact amount together. When several groups fit, it takes the smallest one, then the one with the most invoices, then the oldest | compared in 18 situations. Stripe documents the five, and not every choice between groups |

## Subscriptions and usage

| Situation | What the fake answers | Why it is uncertain |
| --- | --- | --- |
| Subscribing in another currency right after a cancelled subscription was changed | allowed | newer API versions sometimes refuse it |
| `next_payment_attempt` after a failed renewal | 42 hours later | Stripe chooses the time of every retry. In test mode it was 41 to 45 hours later |
| `cvc_check` of the charge for a renewal | `pass` | Stripe test mode said `pass`, and some hours later `null` for the same steps |
| `electronic_commerce_indicator` of a Visa card without the customer, on an account in Europe | `07`, and `02` elsewhere | Stripe test mode said `07` for accounts in Great Britain and France, and `02` in the United States, Japan, Australia and Singapore. Other countries in Europe follow the first two |
| A retry after a hard decline, such as a lost card | the attempt is counted, and the card is charged again only when there is a new one | it follows the documentation. No test card of Stripe can be saved and then be refused that way |
| The order of several billing credits on one line of a final invoice | the order in which they are used | Stripe shows them in another order each time |
| `invoice.upcoming` with a test clock | seven days before the renewal, unless you call [`announcesRenewals()`](/reference/api/subscriptions#announces-renewals) | the number of days is a setting of your account. The one used for the comparison has seven |
| `customer.discount.updated` when a subscription with several lasting discounts renews in the billing mode `classic` | nothing is sent | Stripe test mode sends it once or twice, as if one discount had become another, although none changed |
| When things happen while [time passes](/guide/time) | retries every 42 hours and eight at most, debits after five days, holds for seven days | Stripe chooses the time of each retry. Debits depend on the bank, and holds on the card |
| An invoice of its own with `auto_advance`, when time passes | charged after an hour, and tried again like a renewal | it follows the documentation |
| `invoice.will_be_due`, `invoice.overdue` and `invoice.overpaid` | they follow the documentation, and your test says when they are sent | Stripe sends them at a time that the settings of an account choose. What is too much goes to the customer's balance |
| `billing.alert.triggered` | sent at once, and once for each customer | Stripe sends it some time after the usage, and not for customers with a test clock |
| `invoice_payment.paid` | sent at once | Stripe test mode sends it about 40 seconds after the payment |
| A phase of a schedule without `billing_thresholds`, for a subscription that has them | the subscription keeps them when the schedule is updated | Stripe test mode takes them away |
| Usage in the same minute as a change of the price | counts for the old price | Stripe counts by whole minutes, so it counts for the new price too |

## Checkout and payment links

| Situation | What the fake answers | Why it is uncertain |
| --- | --- | --- |
| `transfer_data[amount]` of a Checkout Session that ends up costing less | the customer's total is passed on | Stripe refuses it when the session is made, and does not say what happens later |
| `subscription_data[invoice_settings][issuer]` with another account in Checkout | its invoices name that account | only compared with `type=self` and with an unknown account |
| Quantities, optional items, currencies, tax IDs and saved cards that a customer chooses on a Checkout page | they follow the documentation | only a browser can do it, and the comparison in a browser covered new cards, refused cards and authentication |
| Promotion codes and addresses that a customer types into a Checkout page | what Stripe answered to the page's own endpoint | Stripe does not document that endpoint |
| Adding a card in the customer portal | a setup, like that of a Checkout Session, and the card becomes the default one | Stripe's page asks for a captcha there. Cancelling and changing a plan were compared in a browser |
| A pause in the customer portal | a subscription schedule with `pause_schedules`, which is released when the customer takes the pause back | only a browser can do it |
| `checkout.session.async_payment_failed` when a customer does not verify their bank account | it is sent when the payment fails | Stripe documents the event, and not this reason for it |
| The amount that Stripe suggests for a `custom_unit_amount` without a `preset` | 0, until your test calls `choosesAmount()` | Stripe shows an amount of its own |

## Tax

| Situation | What the fake answers | Why it is uncertain |
| --- | --- | --- |
| The line that takes what rounding leaves with automatic tax, when several have the same tax | the first ones | Stripe test mode did not always choose the same one |
| `percentage` of the tax rate that Stripe makes for a country or state in which you collect no tax | 0 | Stripe knows the rate there, and the fake does not. The tax is 0 in both |
| Automatic tax outside Great Britain, Germany and the United States | one tax for each line, with the same rounding. A city has the whole percentage, with that of its state | the accounts used for the comparison collect tax in Great Britain, California and New York only |
| `taxability_reason` of a product with a tax code of its own | `zero_rated`, `product_exempt` or `reduced_rated`, by the percentage and the type of the tax | only `zero_rated` in Great Britain and `product_exempt` in California were compared |
| Goods for a customer abroad, sold from a country in which you collect tax | `not_collecting` | Stripe test mode said `zero_rated` for a customer in Germany and a seller in Great Britain, because it is an export. The tax is 0 in both |
| `taxability_reason` of a calculation of the Stripe Tax API for a customer abroad | `not_collecting` | Stripe test mode said `not_subject_to_tax` for a seller in the United States and a customer in Great Britain, and named the place of the seller. The tax is 0 in both |
| `taxability_reason` of a state, county, city or district that charges less for a product | `reduced_rated`, as a tax of its own on an invoice | only places that charge everything or nothing were compared, in California and New York |
| `sourcing` of a tax in the United States | `origin` in Illinois, Mississippi, Missouri and Texas for a seller in the same state, and for the state and county in California. `destination` elsewhere | outside California and New York it was compared for places without a registration only |
| A tax registration that ends in the second in which it began | allowed, because a test takes no time | Stripe refuses it |
| Automatic tax without a tax code on the product | it is taxed | Stripe refuses it when the tax settings have no default tax code either |

## Connect

| Situation | What the fake answers | Why it is uncertain |
| --- | --- | --- |
| [Connecting an account that exists already](/guide/connect#oauth), after its owner agreed | the token, its scope and the events follow the documentation | only a person can agree on Stripe's page. The errors of both endpoints were compared |
| A person whose [identity document](/guide/connect#identity-documents) was just sent | `pending`, until the test says what Stripe finds | Stripe's test mode verified documents whichever test token was used, after a time that it does not document |
| The words of `requirements.errors` after `refusesDocument()` | our own | the codes are documented |
| Payouts to debit cards of accounts outside the US | the countries and currencies in the documentation | cards were compared on a US account |
| [Installing Stripe Apps](/guide/connect#stripe-apps) | it follows the documentation. An install is `installed` right after the answer that says `installing`, and an uninstalled one is gone. Before 2026-09-30.endive the events have the same object under their older name | an app has to be uploaded and published by a person. Only the errors for unknown IDs were compared |
| What an account made with `/v1/accounts` needs | the lists of 11 kinds of account were compared. Accounts in Brazil and India need the same as one in Austria | the sandbox used for the comparison may not make them |
| How long Stripe looks at a new account | a minute after it has everything | test mode took from some seconds to a minute |
| `transfer` and `application_fee` of an `automatic_async` charge | set as soon as the money is captured. With [`hasDelays()`](/reference/api/later#has-delays), they and the balance transaction come a minute later | Stripe adds them some time later. It promises the `charge.updated` event within an hour |
| The `description` of an application fee in the balance | null | Stripe names your application and the connected account there |
| What Stripe asks for on an account below `/v2` | the list of an account in Great Britain | the list depends on the country and the capabilities |
| The capabilities of an account below `/v2` that Stripe checks or has rejected, and what an account takes from an account token | they follow the documentation | not possible in the account used for the comparison |
| An account that is only a recipient, and one whose losses are yours | the same as others | the account used for the comparison may not make them |
| `capability.updated` for a new account below `/v2` | not sent. Later changes send it, and `account.updated` | Stripe sends one for each capability, some seconds after the account was made |

## Payouts and other money

| Situation | What the fake answers | Why it is uncertain |
| --- | --- | --- |
| Payouts below `/v2`: balances, transactions, payout intents, checks of names, transfers in and the wording of their errors | they follow the documentation | a payout needs a bank account number, which the comparison may not send. A payout from outside the US needs a financial address, as documented for outbound payments. A payout intent whose payout method was archived, or whose recipient was closed, fails with the reason that fits best. Errors for unknown IDs, setup intents without a payout method, and what a recipient has to give Stripe were compared |
| What happens to a payout below `/v2` when [time passes](/guide/time) | the outcome of the test account. An instant one is posted after a minute and any other after a day, and one that comes back does so a day later | Stripe gives no exact times. It names codes such as `no_account` for its test accounts, which are not among the reasons of a payout. `no_account` becomes `payout_method_does_not_exist`, `invalid_currency` becomes `payout_method_unsupported`, and the others `unknown_failure` |
| The `expected_arrival_date` of a payout below `/v2` | a minute later for an instant one and a day later for any other | Stripe documents a range, such as one to seven days |
| The `estimated_fees` of a payout intent | the fees of your test that fit the payout | Stripe documents their names, and not when it takes which |
| Transfers into a financial account below `/v2` when time passes | they arrive after five days, or fail or come back as their test account does for payouts | Stripe documents three to five business days, and those test accounts for payouts only |
| Payouts below `/v2` that change the currency | the rate of your test, locked for five minutes, and rounded to the nearest unit | Stripe does not say how it rounds, or which currencies it locks no rate for |
| Payouts to the test account `000414141416` | refused when the bank account is added | the documentation can also mean the payout |
| Reversing a transfer from an account [without reserves](/reference/api/connect#has-no-reserves), also with a refund | `balance_insufficient` | Stripe documents that it fails, and not the code. The account used for the comparison has reserves |
| The time of an automatic payout from a connected account, and of a weekly or monthly one | 00:30 UTC, as for a daily payout of the account used for the comparison | only a daily payout was seen |
| Payouts by card, RTP and Fedwire to the US | allowed | Stripe allows them for a sender in the US, and the account used for the comparison is in Great Britain |
| Cancelling a payout, and a top-up that fails | they follow the documentation | Stripe's test mode pays or refuses a payout within seconds, and has no top-up that fails |
| A payout that is reversed | `pending` until time passes | in Stripe's test mode it is `paid` at once. The documentation says that it takes some days |
| A question of a bank that becomes a chargeback | a new status of the same dispute | not possible in test mode |

## Other products

| Situation | What the fake answers | Why it is uncertain |
| --- | --- | --- |
| The balance of [Issuing](/guide/issuing), settlements, PINs, cards in phone wallets and fraud challenges | they follow the documentation. The codes and words of their errors are guesses | the cards in the comparison spend from a financial account. Cards, designs, purchases and disputes were compared |
| A [cardholder](/guide/issuing#cardholders-whom-stripe-asks-for-more) who is a company | allowed | Stripe refused companies for the account in the United States that was used for the comparison |
| What a cardholder has to give | nothing, until your test calls [`checksCardholders()`](/guide/issuing#cardholders-whom-stripe-asks-for-more). Cards are only refused when Stripe has looked at the cardholder and something is missing | it depends on the program. The account used for the comparison needs the name and the terms |
| Scheduled queries of Sigma | they follow the documentation. The codes and words of many errors are guesses | the accounts used for the comparison do not have them |
| The events of [Treasury](/guide/treasury) | only those that start with `treasury.` | Stripe also sends them without that word, such as `outbound_payment.posted`, and does not document those |
| Money for a financial account that the platform [restricts](/guide/treasury#restrictions) | it fails with `account_frozen`, except by wire | not compared |
| A reader that is offline or loses its connection, and a customer who cancels at the reader | the documented code | a simulated reader cannot do it |
| The results of an [identity check](/guide/identity) | they follow the documentation | a person has to send in a document |
| The address of a Terminal location | the fields and the format of the postal code that a country needs | compared for Great Britain, Ireland, Hong Kong, France, the Netherlands, Spain, the United States and Japan. The others follow the documentation |
| Interac, eftpos, card numbers typed into a reader, and apps on readers | they follow the documentation | the account used for the comparison is in Great Britain, and may not install apps |
| What a closed financial account shows of money that it [forwards](/guide/treasury#accounts-that-were-closed) | another financial account gets the received credit itself. For a bank account, the closed one shows the money coming in and going out | not documented, and Stripe's test helpers do not forward money |
| The `reason` of a declined purchase with a wrong or blocked [PIN](/guide/issuing#pins) | `verification_failed` and `pin_blocked`. The result of the check is not on the object | Stripe's reference has no field for it |
| How a [report](/guide/reports) about tax names a tax other than VAT and sales tax | by its name in Stripe's tax reference | the comparison had VAT of Great Britain and sales tax of California only |
| A time in the CSV of a query of [Sigma](/guide/reports#what-the-query-reads) | `2026-12-30 13:04:05.000` | the values of queries were compared, but not a file of a scheduled query |
| A purchase when the Issuing balance is empty | approved until your test puts money there for the first time, and declined with `insufficient_funds` afterwards | this is a choice of the fake, so that a test without a balance works |
| Which reason a declined purchase gets on a card that ended by itself, and on a financial account that is restricted | `spending_controls` and `not_allowed` | not documented |
| Bank accounts that a customer [connected](/guide/bank-connections) | they follow the documentation. A new refresh is possible at once, and disconnecting clears the balance and the owners | a person has to sign in to a bank. Sessions were compared |
| A [Climate order](/guide/climate) that is delivered, delayed, replaced or cancelled by Stripe | it follows the documentation | it takes years. Placing and cancelling an order was compared |
| The prices of Climate products | those of one day in December 2026, and examples for some currencies | Stripe changes them every day |
| How long a report, a purchase on hold and a transfer take when [time passes](/guide/time) | a minute, seven days, and up to two days | Stripe gives no exact times |
| The error of a payment with a bank account whose tokenized number ended | 400 `bank_account_unusable` | the code is documented, and the rest is not |
| `related_person` with a person who does not exist | 400 `resource_missing` | only the errors about the account were compared |

## Tax of payments

| Situation | What the fake answers | Why it is uncertain |
| --- | --- | --- |
| The tax that a payment with `hooks[inputs][tax][calculation]` records, and takes back with a refund | it follows the documentation | Stripe calculates only a few taxes a day in a sandbox |
| The `reference` of the tax that comes back when a refund fails | the ID of the refund with `_failed` | Stripe does not document it |

## Webhook events

| Situation | What the fake answers | Why it is uncertain |
| --- | --- | --- |
| Events of browser payments and setups | their `request` is empty | Stripe.js makes a request of its own, which the fake does not have |
| The thin events of objects that were not compared, such as payouts and connected accounts | they follow the documentation | the accounts used for the comparison cannot make all of them |
| Event destinations at Amazon EventBridge and Azure Event Grid that work | they follow the documentation | creating one makes something in an account at Amazon or Azure. The errors were compared |
| The name of the event source or topic there, in test mode | the ID of the destination without `test_` | Stripe documents it for Azure only |
| `payment_method.automatically_updated` | the card with its new date and last four digits, and what was there before in `previous_attributes` | only a bank can cause it |
| Events in an API version from before 2023-08-16 | built from the differences between the same objects in every version | Stripe only sends events in the version of an endpoint, and the comparison made none. Connected accounts, disputes and refunds look as they do in 2023-08-16. `start` of a subscription is its `start_date`, where Stripe gives the time of its last change |
| When a failed webhook is sent again | after 30 minutes, one hour and two hours | Stripe says three times over a few hours in a sandbox, without the exact times. In live mode it tries for up to three days |
| Webhooks from the local server | which endpoint gets an event follows the documentation. `*` stands for every type | an endpoint changes the settings of the account. Stripe leaves out types that have to be named, and does not say which |
| Thin events that say what changed, about accounts, capabilities, persons, credit grants, tax IDs, refunds, payouts, mandates and Issuing | they follow the descriptions of their types | only those of prices, products, tax rates, payment links, promotion codes, customers, subscriptions, invoices, schedules, disputes and the portal were compared |

## Everything else

| Situation | What the fake answers | Why it is uncertain |
| --- | --- | --- |
| The API versions of the releases that GitHub Actions does not test | they follow Stripe's changelog and specifications | they were not compared with Stripe |
| Expanding an unknown name below an object that is null, such as `customer.nonsense` | 400 | Stripe reports it only when the object is there |
| The `type` of a rate limit error | `invalid_request_error` | the code and the header are documented, the type is not |
| [Rules of Radar](/guide/disputes#rules) that you write | they follow the documentation | only the Dashboard can make a rule. Stripe's own rules and lists were compared |
| A `charge_description_blocklist` | it does not stop a payment intent | documented to, and in test mode it did not |
| Payment evaluations and `exchange_rates` | they follow the documentation | the accounts used for the comparison cannot open them |
| Claimable sandboxes | they follow the documentation | they need an application of the Stripe App Marketplace |
| What Stripe finds for an account signal | what your test says, and pending until then | in test mode Stripe answers by itself, always with a normal risk |
| Reviews | they follow the documentation | no test card of Stripe opens one. Only the errors for an unknown ID were compared |
| A webhook endpoint with a local address, such as `http://localhost` | allowed | Stripe refuses it. The [local server](/guide/local-server) needs it to send events to your computer |
| A purchase that an endpoint for `issuing_authorization.request` answers | it follows the documentation | it was not compared |
| `/v2/billing` on the API versions before 2026-01-28.clover | the same as on that version | Stripe's specification leaves `/v2` out before it |

## Error messages

What Stripe says about a declined card is word for word, for the decline codes that have a test card. Most other error messages are the fake's own wording.
