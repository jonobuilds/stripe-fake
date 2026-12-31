---
description: Every type of webhook event that the fake builds.
---

# Webhook event types

These are the events that the fake builds. [Webhooks](/guide/webhooks) shows how to sign one and send it to your application.

Asking for any other type fails with an explanation. You can [describe such an event yourself](/guide/webhooks#events-of-your-own).

| Object | Events |
| --- | --- |
| Payments | `payment_intent.*`: `created`, `succeeded`, `payment_failed`, `requires_action`, `processing`, `amount_capturable_updated`, `partially_funded`, `canceled` |
| 3D Secure without a payment | `three_d_secure.authentication.*`: `requires_submission`, `requires_challenge`, `challenge_started`, `succeeded`, `failed`, `canceled`, `errored` |
| Charges | `charge.*`: `succeeded`, `pending`, `failed`, `captured`, `updated`, `refunded`, `expired` |
| Refunds | `refund.*`: `created`, `updated`, `failed`, and `charge.refund.updated` |
| Disputes and fraud | `charge.dispute.*`: `created`, `updated`, `closed`, `funds_withdrawn`, `funds_reinstated`. `radar.early_fraud_warning.*`, `review.opened`, `review.closed` |
| Setups and cards | `setup_intent.*`: `created`, `succeeded`, `setup_failed`, `requires_action`, `canceled`. `payment_method.*`: `attached`, `updated`, `automatically_updated`, `detached`. `mandate.updated` |
| Customers | `customer.*`: `created`, `updated`, `deleted`. `customer.source.*`: `created`, `updated`, `deleted`, and `expiring` for a card. `customer.tax_id.*`, `customer.discount.*`, `customer_cash_balance_transaction.created`, `cash_balance.funds_available` |
| Products | `product.*`, `price.*` and `plan.*`: `created`, `updated`, `deleted`. `coupon.*`, `promotion_code.*`, `tax_rate.*` |
| Subscriptions | `customer.subscription.*`: `created`, `updated`, `deleted`, `paused`, `resumed`, `trial_will_end`, `pending_update_applied`, `pending_update_expired`. `subscription_schedule.*` |
| Invoices | `invoice.*`: `upcoming`, `will_be_due`, `overdue`, `overpaid`, `created`, `finalized`, `finalization_failed`, `updated`, `deleted`, `sent`, `paid`, `payment_succeeded`, `payment_failed`, `payment_action_required`, `voided`, `marked_uncollectible`. `invoice_payment.paid`, `invoiceitem.*`, `credit_note.*`, `quote.*` |
| Checkout | `checkout.session.*`: `completed`, `expired`, `async_payment_succeeded`, `async_payment_failed`. `payment_link.*`, `billing_portal.*` |
| Use and rights | `billing.meter.*`, `billing.alert.triggered`, `billing.credit_grant.*`, `billing.credit_balance_transaction.created`, `entitlements.active_entitlement_summary.updated` |
| Accounts and money | `account.*`, `capability.updated`, `person.*`, `application_fee.*`, `transfer.*`, `payment.created`, `payout.*`, `balance.available`, `balance_settings.updated`, `source.chargeable`. `topup.*`: `created`, `succeeded`, `failed`, `canceled`, `reversed` |
| Stripe Apps | `apps.install.*`: `created`, `updated`, `deleted`. Before 2026-09-30.endive they are called `app.install.*` |
| Payments from AI agents | `shared_payment.granted_token.deactivated` |
| Terminal | `terminal.reader.*`: `action_succeeded`, `action_failed`, `action_updated` |
| Issuing | `issuing_authorization.*`: `request`, `created`, `updated`. `issuing_transaction.*`, `issuing_card.*`, `issuing_cardholder.*` and `issuing_token.*`: `created`, `updated`. `issuing_dispute.*`, `issuing_personalization_design.*` |
| Treasury | `treasury.financial_account.*`, `treasury.outbound_payment.*`, `treasury.outbound_transfer.*`, `treasury.inbound_transfer.*`, `treasury.received_credit.*`, `treasury.received_debit.created`, `treasury.credit_reversal.*`, `treasury.debit_reversal.*` |
| Identity | `identity.verification_session.*`: `created`, `processing`, `verified`, `requires_input`, `canceled`, `redacted` |
| Bank connections | `financial_connections.account.*`: `created`, `deactivated`, `reactivated`, `disconnected`, `refreshed_balance`, `refreshed_ownership`, `refreshed_transactions`, `account_numbers_updated`, `expected_deactivation_date_updated`, `upcoming_deactivation`, `upcoming_account_number_expiry` |
| Reports and Climate | `reporting.report_run.succeeded`, `reporting.report_run.failed`, `reporting.report_type.updated`, `sigma.scheduled_query_run.created`. `climate.order.*`: `created`, `canceled`, `delayed`, `delivered`, `product_substituted`. `climate.product.*`: `created`, `pricing_updated` |
| Others | `test_helpers.test_clock.*`, `tax.settings.updated`, `file.created` |
