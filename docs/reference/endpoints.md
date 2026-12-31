---
description: Every Stripe endpoint that the fake can answer, and what works on each of them.
---

# Supported endpoints

This page lists every endpoint that the fake can answer. Paths are below `/v1` unless they begin with `/v2`.

- **Any other endpoint** fails the test and is named in the message. You can [register an answer of your own](/guide/connection-problems#unsupported-endpoints).
- **A parameter that Stripe does not know** gets Stripe's error. One that Stripe knows but the fake does not support fails the test.
- **`expand`** works on all of them where it does at Stripe.
- **An endpoint exists** only in the versions of stripe-php that have it.

## Payments

| Endpoint | What works | Notes |
| --- | --- | --- |
| `payment_intents` | Create, retrieve, update, list, search, `apply_customer_balance`, `cancel`, `capture`, `confirm`, `increment_authorization`, `verify_microdeposits`, `amount_details_line_items` | Cards, direct debits (such as `bacs_debit`, `sepa_debit`, `us_bank_account`), bank transfers (`customer_balance`), and [types that open another page](/guide/payment-methods#all-the-types), such as `klarna`. What can still change after an attempt depends on the status, as at Stripe. |
| `charges` | Create, retrieve, update, list, search, `refunds`, `capture` | Payments make them. `create` is always an error, because Stripe no longer takes cards for it. |
| `refunds` | Create, retrieve, update, list, `cancel`, `test_helpers/refunds/expire` | `cancel` and `expire` work for a refund that [waits for the customer](/guide/refunds#refunds-that-need-the-customer). For any other it is an error, as at Stripe. `create` also gives back [money left with you](/guide/refunds#money-left-with-you). |
| `disputes` | Retrieve, update, list, `close` |  |
| `three_d_secure/authentications` | Create, retrieve, list, `submit`, `cancel` | [3D Secure without a payment](/guide/payments#3d-secure-without-a-payment). |
| `reviews` | Retrieve, list, `approve` |  |
| `balance` | Retrieve | Fees are 0 until your test names them with [`chargesFees()`](/guide/balance#fees-and-other-currencies). |
| `balance_transactions` | Retrieve, list |  |
| `balance_settings` | Retrieve, update |  |
| `payment_records` | Retrieve, list, `report_payment`, `report_payment_attempt`, `report_payment_attempt_informational`, `report_payment_attempt_guaranteed`, `report_payment_attempt_failed`, `report_payment_attempt_canceled`, `report_refund` | See [Payments made elsewhere](/guide/payment-records). <Badge type="info" text="Since 0.15.0" /> |
| `payment_attempt_records` | Retrieve, list | <Badge type="info" text="Since 0.15.0" /> |
| `exchange_rates` | Retrieve, list | The [rates of your test](/guide/balance#reading-exchange-rates). <Badge type="info" text="Since 0.15.0" /> |
| `country_specs` | Retrieve, list | Stripe's own data. <Badge type="info" text="Since 0.15.0" /> |
| `payouts` | Create, retrieve, update, list, `cancel`, `reverse` |  |
| `topups` | Create, retrieve, update, list, `cancel` | `source` takes the bank account token `btok_us_verified`, and sends `source.chargeable`. |

## Payment methods

| Endpoint | What works | Notes |
| --- | --- | --- |
| `payment_methods` | Create, retrieve, update, list, `attach`, `detach` | Cards from test tokens, Stripe's test accounts for direct debits, by name or by number, and types that open another page. |
| `setup_intents` | Create, retrieve, update, list, `cancel`, `confirm`, `verify_microdeposits` |  |
| `setup_attempts` | List |  |
| `mandates` | Retrieve | What a customer agreed to for direct debits, PayPal and others. <Badge type="info" text="Since 0.14.0" /> |
| `payment_method_configurations` | Create, retrieve, update, list |  |
| `payment_method_domains` | Create, retrieve, update, list, `validate` | Always accepted. |
| `apple_pay/domains` | Create, retrieve, delete, list | Always accepted. |
| `tokens` | Create, retrieve | For `account`, `person`, `pii`, `cvc_update` and `bank_account`. Not from card numbers. |
| `confirmation_tokens` | Retrieve |  |
| `shared_payment/granted_tokens` | Retrieve | A preview of Stripe. See [Payments from AI agents](/guide/shared-payments). |
| `customer_sessions` | Create |  |
| `ephemeral_keys` | Create, delete |  |

## Customers

| Endpoint | What works | Notes |
| --- | --- | --- |
| `customers` | Create, retrieve, update, delete, list, search, `discount`, `tax_ids`, `balance_transactions`, `cash_balance`, `cash_balance_transactions`, `payment_methods`, `funding_instructions`, `sources`, `cards`, `bank_accounts` with `verify` | [Sources](/guide/saved-cards#older-cards-and-bank-accounts) come from Stripe's test tokens. |
| `tax_ids` | Create, retrieve, delete, list |  |
| `entitlements/features` | Create, retrieve, update, list |  |
| `entitlements/active_entitlements` | Retrieve, list |  |

## Products

| Endpoint | What works | Notes |
| --- | --- | --- |
| `products` | Create, retrieve, update, delete, list, search, `features` |  |
| `prices` | Create, retrieve, update, list, search | `currency_options` can be added, and their amounts cannot change. |
| `plans`, `coupons` | Create, retrieve, update, delete, list |  |
| `promotion_codes`, `shipping_rates`, `tax_rates` | Create, retrieve, update, list |  |
| `tax_codes` | Retrieve, list | The descriptions are the fake's own words. |

## Subscriptions and invoices

| Endpoint | What works | Notes |
| --- | --- | --- |
| `subscriptions` | Create, retrieve, update, delete, list, search, `discount`, `migrate`, `pause`, `resume` | `delete` cancels it. |
| `subscription_items` | Create, retrieve, update, delete, list, `usage_record_summaries`, `usage_records` | Usage is reported before stripe-php 17. |
| `subscription_schedules` | Create, retrieve, update, list, `cancel`, `release` |  |
| `invoices` | Create, retrieve, update, delete, list, search, `upcoming`, `lines`, `create_preview`, `add_lines`, `attach_payment`, `finalize`, `mark_uncollectible`, `pay`, `remove_lines`, `send`, `update_lines`, `void` |  |
| `invoiceitems` | Create, retrieve, update, delete, list |  |
| `invoice_payments` | Retrieve, list |  |
| `invoice_rendering_templates` | Retrieve, list, `archive`, `unarchive` | There are none, because only the Dashboard makes them. |
| `credit_notes` | Create, retrieve, update, list, `preview`, `lines`, `void` | The [local server](/guide/local-server#pages-in-a-browser) has the `pdf`. |
| `quotes` | Create, retrieve, update, list, `computed_upfront_line_items`, `line_items`, `accept`, `cancel`, `finalize`, `pdf` | The PDF is a short one of the fake, not the design of Stripe. |
| `product_catalog/trial_offers` | Create, retrieve, update, list | From API version 2026-09-30.endive. [They give an item another price for a while](/guide/subscriptions#trial-offers). |
| `billing/feedback_options` | Create, retrieve, update, list, `deactivate` | From API version 2026-08-26.dahlia. |
| `billing_portal/configurations` | Create, retrieve, update, list |  |
| `billing_portal/sessions` | Create |  |

## Usage and credits

| Endpoint | What works | Notes |
| --- | --- | --- |
| `billing/meters` | Create, retrieve, update, list, `event_summaries`, `deactivate`, `reactivate` | From stripe-php 13.16. |
| `billing/meter_events`, `billing/meter_event_adjustments` | Create |  |
| `billing/credit_grants` | Create, retrieve, update, list, `expire`, `void` | [They pay for usage](/guide/usage-billing#billing-credits) when an invoice becomes final. |
| `billing/credit_balance_summary` | Retrieve |  |
| `billing/credit_balance_transactions` | Retrieve, list |  |
| `billing/alerts` | Create, retrieve, list, `activate`, `archive`, `deactivate` | They [send an event](/guide/usage-billing#alerts) once a customer has used enough. |
| `/v2/billing/meter_events`, `meter_event_adjustments`, `meter_event_session`, `meter_event_stream` | Create | From stripe-php 16.0. |

## Checkout

| Endpoint | What works | Notes |
| --- | --- | --- |
| `checkout/sessions` | Create, retrieve, update, list, `line_items`, `expire` | [What can change](/guide/checkout#changing-an-open-session) while a session is open. |
| `payment_links` | Create, retrieve, update, list, `line_items` |  |

## Tax

| Endpoint | What works | Notes |
| --- | --- | --- |
| `tax/calculations` | Create, retrieve, `line_items` | Needs `chargesTax()`, or `chargesSalesTax()` for `tax_breakdown` of a line. |
| `tax/transactions` | Retrieve, `line_items`, `create_from_calculation`, `create_reversal` |  |
| `tax/associations` | `find` | The tax that a [payment with a calculation](/guide/payments#tax-of-a-payment) recorded. |
| `tax/registrations` | Create, retrieve, update, list |  |
| `tax/settings` | Retrieve, update |  |
| `tax/locations` | Create, retrieve, list |  |

## Connect

| Endpoint | What works | Notes |
| --- | --- | --- |
| `accounts` | Create, retrieve, update, delete, list, `external_accounts`, `persons`, `capabilities`, `login_links`, `reject`, `unreject` | With [identity documents](/guide/connect#identity-documents) and [debit cards](/guide/connect#payouts-to-debit-cards). |
| `account` | Retrieve |  |
| `account_links`, `account_sessions` | Create |  |
| `oauth/token`, `oauth/deauthorize` | Create | At `connect.stripe.com`. See [Accounts that connect themselves](/guide/connect#oauth). |
| `apps/installs` | Create, retrieve, update, list, `uninstall` | From stripe-php 22. See [Stripe Apps](/guide/connect#stripe-apps). |
| `transfers` | Create, retrieve, update, list, `reversals` |  |
| `application_fees` | Retrieve, list, `refunds`, `refund` |  |

## Fraud

| Endpoint | What works | Notes |
| --- | --- | --- |
| `radar/early_fraud_warnings` | Retrieve, list |  |
| `radar/value_lists` | Create, retrieve, update, delete, list | With the [lists that every account has](/guide/disputes#allow-and-block-lists). |
| `radar/value_list_items` | Create, retrieve, delete, list |  |
| `radar/payment_evaluations` | Create | Follows the documentation. <Badge type="info" text="Since 0.15.0" /> |

## Terminal

| Endpoint | What works | Notes |
| --- | --- | --- |
| `terminal/locations`, `terminal/configurations` | Create, retrieve, update, delete, list |  |
| `terminal/readers` | Create, retrieve, update, delete, list, `process_payment_intent`, `collect_payment_method`, `confirm_payment_intent`, `process_setup_intent`, `collect_inputs`, `set_reader_display`, `refund_payment`, `cancel_action` | Simulated readers. `refund_payment` is only for Interac. |
| `terminal/device_assets`, `terminal/device_asset_versions` | Create, retrieve, update, list, `archive`, `unarchive` | Follows the documentation. |
| `terminal/device_deploy_groups` | Create, retrieve, update, delete, list | Follows the documentation. |
| `terminal/deploy_plans` | Create, retrieve, update, list, `activate`, `advance`, `pause` | Follows the documentation. |
| `terminal/connection_tokens`, `terminal/onboarding_links` | Create |  |
| `test_helpers/terminal/readers` | `present_payment_method`, `succeed_input_collection`, `timeout_input_collection` | See [Payments in person](/guide/terminal). |

## Issuing

| Endpoint | What works | Notes |
| --- | --- | --- |
| `issuing/cardholders`, `issuing/cards` | Create, retrieve, update, list | See [Issued cards](/guide/issuing). |
| `issuing/authorizations` | Retrieve, update, list, `approve`, `decline` |  |
| `issuing/transactions`, `issuing/tokens` | Retrieve, update, list |  |
| `issuing/disputes` | Create, retrieve, update, list, `submit` |  |
| `issuing/personalization_designs` | Create, retrieve, update, list |  |
| `issuing/physical_bundles` | Retrieve, list |  |
| `issuing/funding_instructions`, `test_helpers/issuing/fund_balance` | Create | Euros and pounds only. stripe-php has no methods for these, so use `rawRequest()`. |
| `issuing/settlements`, `test_helpers/issuing/settlements` | Create in test mode, retrieve, update, list, `complete` | In the versions of stripe-php that have it. |
| `test_helpers/issuing/authorizations` | Create, `capture`, `expire`, `finalize_amount`, `fraud_challenges/respond`, `increment`, `reverse` |  |
| `test_helpers/issuing/cards/{id}/shipping` | `submit`, `ship`, `deliver`, `fail`, `return` |  |
| `test_helpers/issuing/personalization_designs` | `activate`, `deactivate`, `reject` |  |
| `test_helpers/issuing/transactions` | `create_force_capture`, `create_unlinked_refund`, `refund` |  |

## Treasury

| Endpoint | What works | Notes |
| --- | --- | --- |
| `treasury/financial_accounts` | Create, retrieve, update, list, `features`, `close` | See [Financial accounts](/guide/treasury). |
| `treasury/outbound_payments`, `treasury/outbound_transfers`, `treasury/inbound_transfers` | Create, retrieve, list, `cancel` |  |
| `treasury/received_credits`, `treasury/received_debits` | Retrieve, list |  |
| `treasury/credit_reversals`, `treasury/debit_reversals` | Create, retrieve, list |  |
| `treasury/transactions`, `treasury/transaction_entries` | Retrieve, list |  |
| `test_helpers/treasury/outbound_payments`, `outbound_transfers` | Update, `post`, `fail`, `return` |  |
| `test_helpers/treasury/inbound_transfers` | `succeed`, `fail`, `return` |  |
| `test_helpers/treasury/received_credits`, `received_debits` | Create |  |

## Identity, bank connections, reports and Climate

| Endpoint | What works | Notes |
| --- | --- | --- |
| `identity/verification_sessions` | Create, retrieve, update, list, `cancel`, `redact` | See [Identity checks](/guide/identity). |
| `identity/verification_reports` | Retrieve, list |  |
| `financial_connections/sessions` | Create, retrieve | See [Bank connections](/guide/bank-connections). |
| `financial_connections/accounts` | Retrieve, list, `owners`, `disconnect`, `refresh`, `subscribe`, `unsubscribe` |  |
| `financial_connections/transactions` | Retrieve, list |  |
| `reporting/report_runs` | Create, retrieve, list | See [Reports and Sigma](/guide/reports). |
| `reporting/report_types` | Retrieve, list |  |
| `sigma/scheduled_query_runs` | Retrieve, list | A test runs a query with `runScheduledQuery()`. |
| `sigma/saved_queries` | Update | A test saves a query with `hasSavedQuery()`. |
| `climate/orders` | Create, retrieve, update, list, `cancel` | From stripe-php 13. See [Climate orders](/guide/climate). |
| `climate/products`, `climate/suppliers` | Retrieve, list | The four products of December 2026. A test adds others with `addClimateProduct()`. |

## Everything else

| Endpoint | What works | Notes |
| --- | --- | --- |
| `events` | Retrieve, list | Only what the fake sent in this test. |
| `files` | Create, retrieve, list |  |
| `file_links` | Create, retrieve, update, list |  |
| `webhook_endpoints` | Create, retrieve, update, delete, list | Only the [local server](/guide/local-server#receiving-webhooks) delivers to them. |
| `apps/secrets` | Create, list, `find`, `delete` |  |
| `test_helpers/test_clocks` | Create, retrieve, delete, list, `advance` |  |
| `test_helpers/confirmation_tokens` | Create |  |
| `test_helpers/shared_payment/granted_tokens` | Create, `revoke` | For cards. |
| `test_helpers/customers` | `fund_cash_balance` |  |
| `test_helpers/refunds` | `expire` | For a refund that waits for the customer. |

## v2 events

| Endpoint | What works | Notes |
| --- | --- | --- |
| `/v2/core/events` | Retrieve, list | From stripe-php 16.0. |
| `/v2/core/event_destinations` | Create, retrieve, update, delete, list, `disable`, `enable`, `ping` | From stripe-php 16.2. [Amazon EventBridge and Azure Event Grid](/guide/webhooks#amazon-eventbridge-and-azure-event-grid) too. |

## v2 accounts

| Endpoint | What works | Notes |
| --- | --- | --- |
| `/v2/core/accounts` | Create, retrieve, update, list, `close`, `reject`, `unreject` | From stripe-php 19.1, the last two from 24.0. The same accounts as in `/v1/accounts`. See [Accounts in the v2 API](/guide/connect#accounts-in-the-v2-api). |
| `/v2/core/accounts/{id}/persons` | Create, retrieve, update, delete, list |  |
| `/v2/core/account_links`, `/v2/core/account_tokens`, `/v2/core/accounts/{id}/person_tokens` | Create, and retrieve for tokens |  |

## v2 payouts

| Endpoint | What works | Notes |
| --- | --- | --- |
| `/v2/money_management/financial_accounts`, `transactions` | Retrieve, update, list, and `refresh_regulatory_receipt` for transactions | From stripe-php 22.1, like all of `/v2/money_management`. A test opens a financial account with `hasFinancialAccount()`. |
| `/v2/money_management/financial_addresses` | Create, retrieve, list, `credit` in test mode |  |
| `/v2/money_management/transaction_entries`, `received_credits`, `adjustments` | Retrieve, list | There are never adjustments, because only Stripe makes them. |
| `/v2/money_management/outbound_payments` | Create, retrieve, list, `cancel` | In the currency of the financial account. Bank accounts in the US and Great Britain, and Stripe's test cards. |
| `/v2/money_management/payout_intents` | Create, retrieve, update, list, `cancel`, `confirm`, `refresh_recipient_verification`, `refresh_fx_quote` | The same, and only to somebody else. |
| `/v2/money_management/recipient_verifications` | Create, retrieve, `acknowledge` |  |
| `/v2/money_management/outbound_setup_intents` | Create, retrieve, update, list, `cancel` |  |
| `/v2/money_management/payout_methods` | Retrieve, list, `archive`, `unarchive` |  |
| `/v2/money_management/payout_methods_bank_account_spec` | Retrieve |  |
| `/v2/money_management/inbound_transfers` | Create, retrieve, list | From a bank account in the US. |
| `/v2/core/vault/us_bank_accounts`, `gb_bank_accounts` | Create, retrieve, update (US), list, `archive`, `unarchive`, `send_microdeposits` and `confirm_microdeposits` (US) | From stripe-php 22.1. No `iban`, and only a `descriptor_code` for microdeposits. |

## Other v2 endpoints

| Endpoint | What works | Notes |
| --- | --- | --- |
| `/v2/commerce/product_catalog/imports` | Create, retrieve, list | From stripe-php 20.2. The fake reads the file that your test [uploads](/guide/global-payouts#product-catalogue-files). |
| `/v2/core/claimable_sandboxes` | Create, retrieve, `renew_onboarding_link` | From stripe-php 23.1. |
| `/v2/signals/account_activities` | Create, retrieve, delete | From stripe-php 24.0, like all of `/v2/signals`. |
| `/v2/signals/account_evaluations`, `account_signals` | Create for evaluations, retrieve, list for signals |  |

## Older paths {#older-paths}

Stripe still answers some paths from before an object had one of its own. The fake does too, since 0.16.0:

| Endpoint | What works | Notes |
| --- | --- | --- |
| `/v1/charges/{id}/refund`, `refunds`, `dispute` | The same as `/v1/refunds` and `/v1/disputes` |  |
| `/v1/customers/{id}/subscriptions` | The same as `/v1/subscriptions` | Also `discount` of a subscription. |
| `/v1/balance/history` | The same as `/v1/balance_transactions` |  |
| `/v1/accounts/{id}/bank_accounts` | The same as `external_accounts` |  |
| `/v1/link_account_sessions`, `/v1/linked_accounts/{id}` | The same as `/v1/financial_connections` |  |
| `/v1/sources` | The errors that Stripe gives | Stripe has ended the Sources API. |

## Forwarding

| Endpoint | What works | Notes |
| --- | --- | --- |
| `/v1/forwarding/requests` | Create, retrieve, list | Since 0.16.0. Your test says with [`forwardsRequests()`](/reference/api/setup#forwards-requests) what the other side answers. |

## Not supported

Every path that is not listed above is not supported, such as those of Capital.
