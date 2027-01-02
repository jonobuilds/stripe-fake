---
description: Undocumented behaviour of Stripe test mode that the fake follows.
---

# Where Stripe surprises you

Stripe does not always do what its documentation says. These cases were found by running the same scenarios against the fake and Stripe test mode. In each of them the fake does what Stripe did.

## Payments and charges

| Situation | What Stripe does |
| --- | --- |
| `payment_method_types` from 2026-09-30.endive | 400 without the documented code |
| Declines for `expired_card`, `incorrect_cvc` and `processing_error` | a decline code as well as the error code |
| A card after its expiry date, for a customer with a test clock | still charged while the real date is before it. Only the real date counts |
| A subscription with a trial whose card is declined | starts as `trialing`, and its `pending_setup_intent` is at `requires_payment_method`, also with `error_if_incomplete` |
| Changing `metadata` or `description` on a canceled payment | allowed |
| Changing the amount while authentication waits | allowed, and the payment goes back to `requires_confirmation` |
| A payment whose card was detached before it was confirmed | 400 `payment_method_unexpected_state`, and the payment loses its card |
| `amount_refunded` of a charge on 2023-08-16 | includes money that was authorised but never captured |
| `description` and `metadata` of a charge | copied from the payment when the charge is made. Later changes do not reach it |
| Another refund after one failed | 400 without a code, also for the rest of the money |
| `error_on_requires_action` with the payment methods of your Dashboard | 400 without a code. It needs a payment that names its types |
| Confirming a payment again while authentication waits | it keeps waiting, also with `off_session`. Stripe sends `payment_intent.requires_action` again only when `setup_future_usage` changed |
| A card with two networks, such as `pm_card_visa_cartesBancaires`, in euros | Cartes Bancaires is charged, unless the customer or your application chose the other one. In any other currency it is the other one |
| `reason=regulatory_compliance` for 3D Secure without a payment | nobody is asked for any test card, and the outcome is `not_triggered` |
| `request_three_d_secure` with a card whose bank has no question, such as `pm_card_visa` | the payment waits with `requires_action`, and then goes through without a question. Its charge has the result `attempt_acknowledged` |
| `last_payment_error` | gone once the payment waits for authentication or is cancelled |
| Creating a charge without a payment | refused for every card, on every API version: 400 without a code for a token or a payment method, and 402 `missing` for a customer alone |
| The largest amount on one card | 999,999,999,999 for every card, although the documentation gives American Express less |
| `stored_credential_usage` of a charge, from 2026-10-28.endive on | the documentation does not explain it. An invoice that Stripe collects without the customer has `recurring` with a subscription and `unscheduled` without one. Every other payment has it only when the request says so in `payment_method_options[card]`, not because of `off_session` |
| A payment without the customer by a [card from India](/guide/saved-cards#cards-from-india) | refused with an `invalid_request_error` that has no code, and the payment stays `requires_confirmation`. With `off_session=one_off` it is declined with `authentication_required` |
| The `reference` of a card's `mandate_options` | belongs to one mandate of the account. Using it again fails with `resource_already_exists`, also for another customer and for a card that needs no mandate |
| `billing_details` next to a [shared payment token](/guide/shared-payments) | ignored |
| `payment_intent.created` of a payment with a shared payment token | names the token, but not the payment method |
| `payment_method_details` of a shared payment token | null once the token was used up, has expired or was revoked, also in its event |
| Capturing a payment whose shared payment token was revoked or has expired since | allowed, and `amount_captured` of the token goes up |

## Cards and setups

| Situation | What Stripe does |
| --- | --- |
| A card of another customer | 400 without a code. A payment without any customer gets `parameter_missing` for `source` |
| A card that has paid or was declined, and is not attached to a customer | it cannot be used again, even for the same payment: 400 without a code. The same goes for one that an unfinished payment or setup names |
| `pm_card_authenticationRequiredOnSetup` after setup | on-session payments still ask for authentication, although one of the two tables on the testing page says otherwise |
| Setting up `pm_card_authenticationRequiredOnSetup` with `usage=on_session` | succeeds without authentication |
| A card that was set up without a customer | it can only be attached to one: 400 without a code for anything else |
| Choosing a default card that is not attached | 400 without a code |
| Setting up `pm_card_chargeCustomerFail` | succeeds, although every payment is then declined |
| Last four digits of `pm_card_amex`, `pm_card_discover` and `pm_card_jcb` | not those of the card numbers it lists |
| `setup_intent.created` | shows the result of the attempt when the setup was confirmed at once |
| Changing a SetupIntent that has succeeded or was canceled | allowed for `description` and `metadata` |
| The card of a cancelled SetupIntent without a customer | it cannot be used again: 400 without a code |
| Changing the expiry date to one in the past | 402, so stripe-php throws `CardException` |
| `save_default_payment_method` | a card that pays without being attached to the customer is not saved |
| Confirming off session a payment that also saves its card | 400 without a code. This includes the first payment of a subscription |

## Bank payments

| Situation | What Stripe does |
| --- | --- |
| The answer of `applyCustomerBalance()` | a shorter PaymentIntent, without fields such as `amount_received`, `customer` and `latest_charge`. Retrieve the payment to see them |
| Microdeposits that nobody confirms in time (`SM44DD`) | 200, and the payment is back at `requires_payment_method` |
| `pm_usBankAccount_success` with `verification_method=microdeposits` | needs no microdeposits. Only `pm_usBankAccount_failMicrodeposits` waits for them |
| Deleting a customer who still has cash | 400 without a code |
| `latest_charge` of a payment by Bacs, in the answer that begins it | the charge. Stripe adds it a moment later, and answers null at first |
| A direct debit that is refunded while it is `processing` | allowed. The refund is `pending`, and fails when the debit does |
| The balance transaction of a dispute | in the currency of your account, without an `exchange_rate` |
| A default bank account that cannot pay in the currency of a subscription or an invoice | 400 with the param `currency`. With `payment_behavior=default_incomplete` the subscription is made without it |
| A renewal that the default bank account cannot pay in its currency | it counts as an attempt: the subscription is `past_due` and Stripe plans the next one. The payment has no charge and no error |
| Paying an invoice with a type that its `payment_method_types` do not name | allowed for `invoices->pay()`, which adds the type |
| A subscription by `acss_debit` that nobody has confirmed | `incomplete`, with `attempted` true and `attempt_count` 0. With `payment_behavior=error_if_incomplete`: 400 `billing_invalid_mandate` |
| Any payment by `sofort` | 402 `payment_method_not_available`, because Stripe has discontinued it. A `giropay` payment method can still be made, and no payment takes it |
| Paying an invoice by `acss_debit` without `mandate` | 400, after `invoice.payment_failed`, and the customer is `delinquent` |

## Customers

| Situation | What Stripe does |
| --- | --- |
| A card whose customer was deleted | still returned, with the customer's ID. It can be detached, but not attached or charged: 400 without a code |
| A payment whose customer was deleted before it was confirmed | 400 without a code, even with a new card, and the payment stays as it was |
| A SetupIntent whose customer was deleted | 400 without a code for a saved card, but a new card succeeds |
| Deleting a customer twice | 404, although updating a deleted customer is 400 |

## Subscriptions

| Situation | What Stripe does |
| --- | --- |
| A renewal that needs authentication | the payment fails with `authentication_required`, and then waits at `requires_action`. Stripe does not try again until the customer has failed to authenticate, and `attempt_count` does not go up unless the bank itself refused |
| A trial that ends while its SetupIntent is still open | before 2025-09-30.clover Stripe cancels the SetupIntent once a payment is due, and later versions leave it open |
| Paying the older of two open invoices | the subscription stays `past_due`, but the customer is no longer `delinquent` |
| Starting a subscription with `off_session` when the bank asks for authentication | the payment fails first and then waits with `requires_action`, instead of staying declined |
| Taking the card away from a subscription | the customer's default card is set up for it again, or a new SetupIntent waits for one |
| Changing the card while a SetupIntent waits | that SetupIntent is canceled, and `pending_setup_intent` goes on naming it |
| Saving the card of a trial after the subscription was cancelled | the subscription still takes the card |
| Canceling a subscription twice | 404 |
| Deleting a customer whose subscription was never paid | the subscription ends as `canceled`, although its event says `incomplete_expired` |
| An upgrade that waits for its payment with `pending_if_incomplete` | any other change of the items gives it up, and voids its invoice |
| Paying for a change at once without a card | the change is refused, but the canceled payment stays |
| Leaving a discount out of the list `discounts` | from 2025-09-30.clover no `customer.discount.deleted` is sent |
| A paused subscription whose invoice is paid | `customer.subscription.resumed` still says `trialing` |
| Resuming a subscription that paused on request, with `proration_behavior=none` | a new period is billed in full when the unused time was given back, and not at all otherwise |
| Resuming a paused subscription when its customer has no card, with `resume_on_payment_success` | the request is refused, but the payment that Stripe made for it stays, `canceled` |
| Marking the invoice of a resume `uncollectible` | the subscription goes on, and `customer.subscription.updated` comes twice |
| `cancel_at` of a subscription whose schedule ends with `cancel` | null while a pause or a resume is still ahead |
| `quantity` on a subscription itself | not documented, but it works for a subscription with one item and the billing mode `classic`. Laravel Cashier sends it |
| `end_behavior` of a schedule | `none` and `renew` are in the specification, and Stripe refuses both: 400 without a code |
| Setting `cancel_at` before the end of a trial, with the billing mode `classic` | shortens the trial. Taking `cancel_at` away again does not bring the old end back |
| Previewing a subscription that has a schedule | the next phase counts too, also when the request names only the subscription |
| `trial_end` of a Checkout session, less than two days away | 400, although a subscription without Checkout takes any time in the future |
| Restarting the billing period with the billing mode `flexible`, while the price stays the same | nothing is given back. The customer pays only for the time after the old period, on the next invoice |
| `coupon` or `promotion_code` for a subscription with several discounts, before 2025-03-31.basil | refused in an update, and ignored in a preview |
| Resuming a subscription with a new period from now and a `proration_date` | 400 without a code |
| Releasing a schedule whose subscription has an end | `canceled_at` becomes the time of the release |

## Invoices and discounts

| Situation | What Stripe does |
| --- | --- |
| The payment of an invoice | the application cannot cancel it, or change its amount: 400 without a code |
| Expanding a field of an invoice that newer versions no longer have, such as `payment_intent` | nothing is added, and there is no error |
| Deleting the discount of a subscription | the event `customer.subscription.updated` does not say what changed |
| Creating an invoice item for an amount | makes a price that is not active, and a product with the same description |
| Changing the price or quantity of a proration | allowed with the billing mode `classic`, and refused with `flexible` because it is frozen |
| `discount` of an invoice or a subscription with several discounts | null, on the API versions that have the field |
| Expanding `payments`, `confirmation_secret` or `amount_paid_off_stripe` of an invoice | works on every API version, also on those that came before the field |

## Usage

| Situation | What Stripe does |
| --- | --- |
| A price billed by usage in a quote | shows a quantity of 1, but any quantity that is sent is refused: 400 without a code. Checkout wants none either |
| A price billed by usage in a payment link | refused: 400 without a code |
| Completing a Checkout Session that sells usage alone | from 2025-09-30.clover there is no invoice, and `payment_status` stays `unpaid` |
| Backdating a subscription billed by usage, before 2025-09-30.clover | a meter counts from the earlier day, and usage records from the creation |
| Removing an item with usage records | refused without `clear_usage`, even when nothing was used |
| Sending a meter event below `/v2` twice with the same idempotency key | both count. Only the same `identifier` is refused |
| Taking back a meter event below `/v2` with another `event_name`, or for the second time | 200 |
| A meter event below `/v2` with the value `-1`, `1.5` or `1e3` | accepted, although the message for `five` asks for a positive integer |
| A `timestamp` below `/v2` that does not exist, such as `T25:00:00Z` | rolls over to the next hour, day or month |

## Products and prices

| Situation | What Stripe does |
| --- | --- |
| Creating a product with `default_price_data` | `price.created` comes before `product.created` |
| Creating a price with `product_data` | the price becomes the product's default price, and no event says so |
| Listing products by `ids` | in no particular order. The fake lists the newest first, as every other list does |
| Creating a recurring price | also sends `plan.created` |
| Updating a currency that a price already has, without `tax_behavior` | its `tax_behavior` becomes `unspecified` again |
| Percentages, such as `percent_off` | always with a decimal point: `10.0`, not `10` |

## Lists, events and fields

| Situation | What Stripe does |
| --- | --- |
| `payment_intent.created` | never shows the payment method, even when the payment was created with one or confirmed at once |
| `limit` below 1 or above 100 | the nearest of the two is used |
| A status that does not exist, as a filter of a list | ignored |
| Fields of a Customer | no `next_invoice_sequence` |
| Fields of a PaymentIntent, an Invoice and a Subscription | a few more than the OpenAPI specification lists. The fake leaves them out |
