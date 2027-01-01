---
description: Every Stripe test card that stripe-fake supports, with its number, its token and what it does.
---

# Test cards

## Introduction

Stripe has cards that exist only for testing. `pm_card_visa` is one of them: it is Stripe's name for the test card `4242 4242 4242 4242`, a Visa credit card that always pays. No money moves, and you don't need to create the card first.

Every card decides how a payment ends. Use its name wherever your code sends a payment method:

```php
$client->paymentIntents->create([
    'amount' => 2000,
    'currency' => 'gbp',
    'payment_method' => 'pm_card_visa', // pays
    'confirm' => true,
    'return_url' => 'https://shop.example/thanks',
]);
```

Change the name, and the same code meets a card without enough money. stripe-php then throws a `CardException`:

```php
'payment_method' => 'pm_card_visa_chargeDeclinedInsufficientFunds',
```

These are the ones you will need most:

| To test | Name | Card number |
| --- | --- | --- |
| A payment that succeeds | `pm_card_visa` | `4242424242424242` |
| A declined card | `pm_card_visa_chargeDeclined` | `4000000000000002` |
| Not enough money | `pm_card_visa_chargeDeclinedInsufficientFunds` | `4000000000009995` |
| A bank that asks the customer | `pm_card_authenticationRequired` | `4000002760003184` |
| A saved card that is declined later | `pm_card_chargeCustomerFail` | `4000000000000341` |
| A disputed payment | `pm_card_createDispute` | `4000000000000259` |

The names and numbers are [Stripe's own](https://docs.stripe.com/testing), so they mean the same in Stripe's test mode.

::: tip Test cards or planned outcomes?
You can also decide how a payment ends without changing the card, with [`nextConfirmation()`](/guide/payments#declined-cards). That is useful when your code chooses the card, and for outcomes that no card has.
:::

## Name, token or number?

Each card can be written in three ways:

| Form | Example | Where to use it |
| --- | --- | --- |
| Name | `pm_card_visa` | Wherever Stripe expects a payment method, such as `payment_method`. |
| Token | `tok_visa` | Where Stripe expects a card token, such as `'card' => ['token' => 'tok_visa']`. |
| Number | `4242424242424242` | Where a customer types a card: the pages of the [local server](/guide/local-server#pages-in-a-browser) and [card forms](/guide/card-forms). |

To turn a name on this page into a token, replace `pm_card_` with `tok_`. `pm_card_mastercard` becomes `tok_mastercard`.

With a number, use any date in the future and any security code.

Card numbers in your own requests are refused, because Stripe refuses them from most accounts. If your account may send them, call [`acceptsCardNumbers()`](/reference/api/setup#accepts-card-numbers) first.

## Cards that pay

| Card | Name | Number | Last four digits |
| --- | --- | --- | --- |
| Visa | `pm_card_visa` or `pm_card_us` | `4242424242424242` | 4242 |
| Visa, debit | `pm_card_visa_debit` | `4000056655665556` | 5556 |
| Mastercard | `pm_card_mastercard` | `5555555555554444` or `2223003122003222` | 4444 |
| Mastercard, debit | `pm_card_mastercard_debit` | `5200828282828210` | 8210 |
| Mastercard, prepaid | `pm_card_mastercard_prepaid` | `5105105105105100` | 5100 |
| American Express | `pm_card_amex` | `378282246310005` or `371449635398431` | 8431 |
| Discover | `pm_card_discover` | `6011111111111117` or `6011000990139424` | 9424 |
| Diners Club | `pm_card_diners` | `3056930009020004` | 0004 |
| JCB | `pm_card_jcb` | `3566002020360505` | 0000 |
| UnionPay | `pm_card_unionpay` | `6200000000000005` | 0005 |

Stripe has no name for these, so a customer has to [type the number](#name-token-or-number). These take part since 0.18.0:

| Card | Number |
| --- | --- |
| Discover, debit | `6011981111111113` |
| BCcard and DinaCard | `6555900000604105` |
| Diners Club with 14 digits | `36227206271667` |
| UnionPay, debit | `6200000000000047` |
| UnionPay with 19 digits | `6205500000000000004` |
| JCB from Japan | `3530111333300000` |
| Visa from Saudi Arabia | `4000006820000007` |

The last column of the first table is what `last4` says when you use the name. For JCB it differs from the number, as it does at Stripe.

For a Visa or Mastercard from another country, see [Cards by country](#cards-by-country).

## Cards that are declined

Stripe answers with a 402, and stripe-php throws a `CardException`:

| Reason | Name | Number | `code` | `decline_code` |
| --- | --- | --- | --- | --- |
| No reason given | `pm_card_visa_chargeDeclined` | `4000000000000002` | `card_declined` | `generic_decline` |
| Not enough money | `pm_card_visa_chargeDeclinedInsufficientFunds` | `4000000000009995` | `card_declined` | `insufficient_funds` |
| Lost card | `pm_card_visa_chargeDeclinedLostCard` | `4000000000009987` | `card_declined` | `lost_card` |
| Stolen card | `pm_card_visa_chargeDeclinedStolenCard` | `4000000000009979` | `card_declined` | `stolen_card` |
| Used too often | `pm_card_visa_chargeDeclinedVelocityLimitExceeded` | `4000000000006975` | `card_declined` | `card_velocity_exceeded` |
| Expired card | `pm_card_chargeDeclinedExpiredCard` | `4000000000000069` | `expired_card` | `expired_card` |
| Wrong security code | `pm_card_chargeDeclinedIncorrectCvc` | `4000000000000127` | `incorrect_cvc` | `incorrect_cvc` |
| The bank had a problem | `pm_card_chargeDeclinedProcessingError` | `4000000000000119` | `processing_error` | `processing_error` |

Each of these names works with and without `visa_`, so `pm_card_chargeDeclined` is the same card as `pm_card_visa_chargeDeclined`.

These cards are also declined when you save them, so they can't be attached to a customer. To test a saved card that fails later, for example at a renewal, use this one:

| Card | Name | Number |
| --- | --- | --- |
| Can be saved, but every payment is declined | `pm_card_chargeCustomerFail` | `4000000000000341` |

These three are declined when the customer pays. Stripe lists them as tokens, such as `tok_visa_chargeCustomerFailLostCard`, and they take part since 0.18.0:

| Reason | Name | Can it be saved? |
| --- | --- | --- |
| Not enough money, with a debit card | `pm_card_visa_debit_chargeDeclinedInsufficientFunds` | No |
| Lost card | `pm_card_visa_chargeCustomerFailLostCard` | Yes |
| Stolen card | `pm_card_visa_chargeCustomerFailStolenCard` | Yes |

## Cards that ask the customer

With these cards a payment gets the status `requires_action`, and [nothing is thrown](/guide/payments#authentication). Then act for the customer:

```php
$stripe->browser($payment->id)->completesAuthentication();
```

| What it does | Name | Number |
| --- | --- | --- |
| Always asks | `pm_card_authenticationRequired` | `4000002760003184` |
| Asks, unless it was set up and the customer is not there | `pm_card_authenticationRequiredOnSetup` | `4000002500003155` |
| Asks only when the customer is there | `pm_card_authenticationRequiredSetupForOffSession` | `4000003800000446` |
| Asks, then has insufficient funds | `pm_card_authenticationRequiredChargeDeclinedInsufficientFunds` | `4000008260003178` |

The customer is not there when your code sends `off_session`. If the card still asks, the payment fails with `authentication_required`. [Saved cards](/guide/saved-cards) explains this in full.

### 3D Secure

3D Secure is the check behind these questions. These cards are for each way that it can go:

| What it does | Name | Number |
| --- | --- | --- |
| Asks, then pays | `pm_card_threeDSecure2Required` | `4000000000003220` |
| Asks, then pays | `pm_card_threeDSecureRequired` | `4000000000003063` |
| Asks, then is declined | `pm_card_threeDSecureRequiredChargeDeclined` | `4000008400001629` |
| Asks, then is declined because 3D Secure had a problem | `pm_card_threeDSecureRequiredProcessingError` | `4000008400001280` |
| Asks, as with Radar's adaptive 3D Secure | `pm_card_adaptive3dsChallenge` | `4000008405600003` |
| Pays, and asks only [when your code wants it](/guide/payments#asking-for-3d-secure) | `pm_card_threeDSecureOptional` | `4000000000003055` |
| Pays, but 3D Secure has a problem when your code wants it | `pm_card_threeDSecureOptionalProcessingError` | `4000000000003097` |
| Pays, and does not know 3D Secure | `pm_card_amex_threeDSecureNotSupported` | |

These have a number only, and take part since 0.18.0:

| What it does | Number |
| --- | --- |
| Pays without a question, and the bank still vouches for the customer (frictionless) | `4000000032200000` |
| Asks, then pays, with an American card | `4000008400000027` |
| Asks with an app of the bank, a code, one choice or several choices in a mobile app, then pays | `4000582600000094`, `4000582600000045`, `4000582600000102`, `4000582600000110` |

On a web page, and in the fake, the last four all ask in the same way.

## Cards with a dispute

The payment succeeds, and then something happens to it. [Disputes and fraud](/guide/disputes) shows how to answer and decide a dispute.

| What happens | Name | Number |
| --- | --- | --- |
| Disputed as fraud | `pm_card_createDispute` | `4000000000000259` |
| Disputed because nothing arrived | `pm_card_createDisputeProductNotReceived` | `4000000000002685` |
| The bank only asks, which is an inquiry | `pm_card_createDisputeInquiry` | `4000000000001976` |
| The bank warns of fraud | `pm_card_createIssuerFraudRecord` | `4000000000005423` |
| Disputed twice | `pm_card_createMultipleDisputes` | `4000000404000079` |
| Disputed, with Visa Compelling Evidence 3.0 | `pm_card_createCe3EligibleDispute` | `4000000404000038` |
| Disputed for breaking Visa's rules | `pm_card_createComplianceDispute` | `4000008400000779` |
| Disputed for breaking Mastercard's rules | `pm_card_createMastercardComplianceDispute` | `5105008400000002` |
| Disputed as fraud, for Smart Disputes | `pm_card_createAutoRepresentmentEligibleDispute` | `4000000001000043` |

These have a number only, and take part since 0.18.0:

| What happens | Number |
| --- | --- |
| Disputed as fraud, some seconds later | `4061219946393810` |
| Disputed as fraud, with Discover | `6026507838377928` |
| Disputed because nothing arrived, some seconds later | `4054561192161907` |
| Refunded in full, and then disputed as fraud | `4000000001000050` |
| Refunded in full, and then the bank asks | `4000000001000068` |
| Nothing, until you refund a part. Then the rest is disputed as fraud | `4000008400000795` |

The fake doesn't wait these seconds: the dispute is there when the payment has succeeded.

Stripe can prevent the disputes of the next three when your account has signed up for that. In the fake they become a normal dispute, as in an account that has not:

| Service | Name | Number |
| --- | --- | --- |
| Visa Rapid Dispute Resolution | `pm_card_createRapidDisputeResolutionDispute` | `4000000404004816` |
| Verifi, with Compelling Evidence 3.0 | `pm_card_createCe3BlockDispute` | `4000000404005649` |
| Ethoca alerts | `pm_card_createEthocaAlert` | `5105000300000018` |

## Cards for fraud checks

Stripe Radar blocks these, so the payment is declined with the `decline_code` `fraudulent`:

| Why | Name | Number |
| --- | --- | --- |
| Always blocked | `pm_card_radarBlock` | `4100000000000019` |
| The highest risk | `pm_card_riskLevelHighest` | `4000000000004954` |
| Likely to be disputed | `pm_card_highFraudDisputeScore` | `4000008400000407` |
| Likely to bring a fraud warning | `pm_card_highEfwScore` | `4000008400000159` |
| Declined as fraud | `pm_card_chargeDeclinedFraudulent` | |

These pay, and show a problem on the charge. You can block them with [a rule of your own](/guide/disputes#rules):

| What the charge shows | Name | Number |
| --- | --- | --- |
| An elevated risk | `pm_card_riskLevelElevated` | `4000000000009235` |
| The security code is wrong | `pm_card_cvcCheckFail` | `4000000000000101` |
| The security code is wrong, with an elevated risk | `pm_card_cvcCheckFailElevatedRisk` | `4000058400307872` |
| The postcode is wrong | `pm_card_avsZipFail` | `4000000000000036` |
| The postcode is wrong, with an elevated risk | `pm_card_avsZipFailElevatedRisk` | `4000058400306072` |
| The street is wrong | `pm_card_avsLine1Fail` | `4000000000000028` |
| The street and the postcode are wrong | `pm_card_avsFail` | `4000000000000010` |
| The address could not be checked | `pm_card_avsUnchecked` | `4000000000000044` |

At Stripe the next two react only to a setting of Radar. The fake has no such setting, so they pay:

| Setting | Name | Number |
| --- | --- | --- |
| Dynamic risk thresholds | `pm_card_radarDynamicRiskThreshold` | `4000008400001017` |
| Free trial abuse | `pm_card_freeTrialAbuseBlock` | `4001858821843804` |

## Cards for refunds and your balance

| What it does | Name | Number |
| --- | --- | --- |
| A refund stays `pending`, and succeeds later | `pm_card_pendingRefund` | `4000000000007726` |
| A refund succeeds, and fails later | `pm_card_refundFail` | `4000000000005126` |
| The money is available at once | `pm_card_bypassPending` | `4000000000000077` |
| The same, with a card from Ireland | `pm_card_bypassPendingInternational` | `4000003720000278` |

"Later" comes when your test calls [`timePasses()`](/guide/time), or ends the refund itself. [Refunds](/guide/refunds) shows both.

## Cards for special cases

| Card | Name | Number |
| --- | --- | --- |
| Cartes Bancaires and Visa | `pm_card_visa_cartesBancaires` | `4000002500001001` |
| Cartes Bancaires and Mastercard | `pm_card_mastercard_cartesBancaires` | `5555552500001001` |
| eftpos Australia and Visa | `pm_card_visa_debit_eftposAuCoBranded` | `4000050360000001` |
| eftpos Australia and Mastercard | `pm_card_mastercard_debit_eftposAuCoBranded` | `5555050360000080` |
| Visa for health costs in the US (FSA) | `pm_card_debit_visaFsaProductCode` | `4000051230000072` |
| Visa for health costs in the US (HSA) | `pm_card_debit_visaHsaProductCode` | |
| Mastercard for health costs in the US (FSA) | `pm_card_mastercard_debit_mastercardFsaProductCode` | `5200828282828897` |
| A hold that your code [raises](/guide/payments#capturing-more-or-several-times) | `pm_card_debit_incrementalAuthAuthorized` | |
| A hold that can't be raised, or captured several times | `pm_card_credit_disableEnterpriseCardFeatures` | |

## Cards by country

These pay, and the `country` of the card is the one in the table. The card from India is the exception: it asks the customer first, and follows [India's own rules](/guide/saved-cards#cards-from-india).

| Country | Name | Number | Brand |
| --- | --- | --- | --- |
| Argentina | `pm_card_ar` | `4000000320000021` | Visa |
| Australia | `pm_card_au` | `4000000360000006` | Visa |
| Austria | `pm_card_at` | `4000000400000008` | Visa |
| Belarus | `pm_card_by` | `4000001120000005` | Visa |
| Belgium | `pm_card_be` | `4000000560000004` | Visa |
| Brazil | `pm_card_br` | `4000000760000002` | Visa |
| Bulgaria | `pm_card_bg` | `4000001000000000` | Visa |
| Canada | `pm_card_ca` | `4000001240000000` | Visa |
| Chile | `pm_card_cl` | `4000001520000001` | Visa |
| China | `pm_card_cn` | `4000001560000002` | Visa |
| Colombia | `pm_card_co` | `4000001700000003` | Visa |
| Costa Rica | `pm_card_cr` | `4000001880000005` | Visa |
| Croatia | `pm_card_hr` | `4000001910000009` | Visa |
| Cyprus | `pm_card_cy` | `4000001960000008` | Visa |
| Czech Republic | `pm_card_cz` | `4000002030000002` | Visa |
| Denmark | `pm_card_dk` | `4000002080000001` | Visa |
| Ecuador | `pm_card_ec` | `4000002180000000` | Visa |
| Estonia | `pm_card_ee` | `4000002330000009` | Visa |
| Finland | `pm_card_fi` | `4000002460000001` | Visa |
| France | `pm_card_fr` | `4000002500000003` | Visa |
| Germany | `pm_card_de` | `4000002760000016` | Visa |
| Gibraltar | `pm_card_gi` | `4000002920000005` | Visa |
| Greece | `pm_card_gr` | `4000003000000030` | Visa |
| Hong Kong | `pm_card_hk` | `4000003440000004` | Visa |
| Hungary | `pm_card_hu` | `4000003480000005` | Visa |
| India | `pm_card_in` | `4000003560000008` | Visa |
| Ireland | `pm_card_ie` | `4000003720000005` | Visa |
| Italy | `pm_card_it` | `4000003800000008` | Visa |
| Japan | `pm_card_jp` | `4000003920000003` | Visa |
| Latvia | `pm_card_lv` | `4000004280000005` | Visa |
| Liechtenstein | `pm_card_li` | `4000004380000004` | Visa |
| Lithuania | `pm_card_lt` | `4000004400000000` | Visa |
| Luxembourg | `pm_card_lu` | `4000004420000006` | Visa |
| Malaysia | `pm_card_my` | `4000004580000002` | Visa |
| Malta | `pm_card_mt` | `4000004700000007` | Visa |
| Mexico | `pm_card_mx` | `4000004840008001` | Visa |
| Netherlands | `pm_card_nl` | `4000005280000002` | Visa |
| New Zealand | `pm_card_nz` | `4000005540000008` | Visa |
| Norway | `pm_card_no` | `4000005780000007` | Visa |
| Panama | `pm_card_pa` | `4000005910000000` | Visa |
| Paraguay | `pm_card_py` | `4000006000000066` | Visa |
| Peru | `pm_card_pe` | `4000006040000068` | Visa |
| Poland | `pm_card_pl` | `4000006160000005` | Visa |
| Portugal | `pm_card_pt` | `4000006200000007` | Visa |
| Romania | `pm_card_ro` | `4000006420000001` | Visa |
| Singapore | `pm_card_sg` | `4000007020000003` | Visa |
| Slovakia | `pm_card_sk` | `4000007030000001` | Visa |
| Slovenia | `pm_card_si` | `4000007050000006` | Visa |
| Spain | `pm_card_es` | `4000007240000007` | Visa |
| Sweden | `pm_card_se` | `4000007520000008` | Visa |
| Switzerland | `pm_card_ch` | `4000007560000009` | Visa |
| Taiwan | `pm_card_tw` | `4000001580000008` | Visa |
| Thailand | `pm_card_th_credit` | `4000007640000003` | Visa |
| Thailand | `pm_card_th_debit` | `4000057640000008` | Visa, debit |
| United Arab Emirates | `pm_card_ae_mastercard` | `5200007840000022` | Mastercard, debit |
| United Arab Emirates | `pm_card_ae` | `4000007840000001` | Visa |
| United Kingdom | `pm_card_gb_debit` | `4000058260000005` | Visa, debit |
| United Kingdom | `pm_card_gb_mastercard` | `5555558265554449` | Mastercard |
| United Kingdom | `pm_card_gb` | `4000008260000000` | Visa |
| Uruguay | `pm_card_uy` | `4000008580000003` | Visa |

## Cards that are not supported

A card that the fake doesn't know never pays by accident. An unknown name gets Stripe's error "No such PaymentMethod", and an unknown number is refused with a message that says so.

Stripe lists a few cards that the fake doesn't have yet:

- `5062210000000009`, a Carnet card from Mexico, which only some accounts can take.
- `4000000000001208` and `4000000000003725`, which ask the customer to solve a captcha.

## Other test details

- **Bank accounts**, such as `pm_bacsDebit_success`: [Other payment methods](/guide/payment-methods).
- **Cards on a reader**: [Payments in person](/guide/terminal).
- **Debit cards that you pay out to**: [Payouts to debit cards](/guide/connect#payouts-to-debit-cards).
