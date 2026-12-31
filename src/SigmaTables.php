<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * The rows of the tables that Sigma has, from what is in the fake.
 *
 * Most columns have the name of a field, with "_" between the names of a field that is inside another one, and "_id" after it for another object.
 * Which column holds what else was read in real rows of Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/stripe-data/schema
 */
final class SigmaTables
{
    /** The kind of object in each table. */
    public const KINDS = [
        'account_activities' => 'v2.signals.account_activity',
        'account_evaluations' => 'v2.signals.account_evaluation',
        'account_signals' => 'v2.signals.account_signal',
        'accounts' => 'account',
        'accounts_metadata' => 'account',
        'application_fee_refunds' => 'fee_refund',
        'application_fee_refunds_metadata' => 'fee_refund',
        'application_fees' => 'application_fee',
        'balance_transaction_fee_details' => 'balance_transaction',
        'balance_transactions' => 'balance_transaction',
        'captures' => 'capture',
        'charges' => 'charge',
        'charges_metadata' => 'charge',
        'checkout_custom_fields' => 'checkout.session',
        'checkout_line_items' => 'checkout.session',
        'checkout_sessions' => 'checkout.session',
        'checkout_sessions_metadata' => 'checkout.session',
        'coupons' => 'coupon',
        'coupons_currency_options' => 'coupon',
        'coupons_metadata' => 'coupon',
        'credit_note_discount_amounts' => 'credit_note',
        'credit_note_line_item_discount_amounts' => 'credit_note',
        'credit_note_line_item_tax_amounts' => 'credit_note',
        'credit_note_line_items' => 'credit_note',
        'credit_note_tax_amounts' => 'credit_note',
        'credit_notes' => 'credit_note',
        'credit_notes_metadata' => 'credit_note',
        'customer_balance_transactions' => 'customer',
        'customer_balance_transactions_metadata' => 'customer',
        'customer_cash_balance_transactions' => 'customer_cash_balance_transaction',
        'customer_tax_ids' => 'tax_id',
        'customers' => 'customer',
        'customers_metadata' => 'customer',
        'discounts' => 'discount',
        'disputes' => 'dispute',
        'disputes_metadata' => 'dispute',
        'early_fraud_warnings' => 'radar.early_fraud_warning',
        'external_account_bank_accounts' => 'bank_account',
        'financial_connections_account_number_details' => 'financial_connections.account',
        'financial_connections_accounts' => 'financial_connections.account',
        'financial_connections_refreshes' => 'financial_connections.account',
        'financial_connections_sessions' => 'financial_connections.session',
        'invoice_custom_fields' => 'invoice',
        'invoice_customer_tax_ids' => 'invoice',
        'invoice_items' => 'invoiceitem',
        'invoice_items_metadata' => 'invoiceitem',
        'invoice_line_item_discount_amounts' => 'invoice',
        'invoice_line_item_tax_amounts' => 'invoice',
        'invoice_line_items' => 'invoice',
        'invoice_payments' => 'invoice_payment',
        'invoices' => 'invoice',
        'invoices_metadata' => 'invoice',
        'issuing_authorizations' => 'issuing.authorization',
        'issuing_authorizations_metadata' => 'issuing.authorization',
        'issuing_authorizations_request_history' => 'issuing.authorization',
        'issuing_cardholders' => 'issuing.cardholder',
        'issuing_cardholders_metadata' => 'issuing.cardholder',
        'issuing_cards' => 'issuing.card',
        'issuing_cards_metadata' => 'issuing.card',
        'issuing_disputes' => 'issuing.dispute',
        'issuing_disputes_metadata' => 'issuing.dispute',
        'issuing_network_tokens' => 'issuing.token',
        'issuing_personalization_designs' => 'issuing.personalization_design',
        'issuing_personalization_designs_metadata' => 'issuing.personalization_design',
        'issuing_transactions' => 'issuing.transaction',
        'issuing_transactions_metadata' => 'issuing.transaction',
        'mandates' => 'mandate',
        'money_management_adjustments' => 'v2.money_management.adjustment',
        'money_management_financial_accounts' => 'v2.money_management.financial_account',
        'money_management_financial_accounts_metadata' => 'v2.money_management.financial_account',
        'money_management_inbound_transfers' => 'v2.money_management.inbound_transfer',
        'money_management_outbound_payments' => 'v2.money_management.outbound_payment',
        'money_management_outbound_payments_metadata' => 'v2.money_management.outbound_payment',
        'money_management_payout_intents' => 'v2.money_management.payout_intent',
        'money_management_payout_intents_metadata' => 'v2.money_management.payout_intent',
        'money_management_received_credits' => 'v2.money_management.received_credit',
        'money_management_received_credits_preview' => 'v2.money_management.received_credit',
        'money_management_transaction_entries' => 'v2.money_management.transaction_entry',
        'payment_attempt_records_metadata' => PaymentRecords::ATTEMPT,
        'payment_intents' => 'payment_intent',
        'payment_intents_metadata' => 'payment_intent',
        'payment_links' => 'payment_link',
        'payment_method_details' => 'charge',
        'payment_methods' => 'payment_method',
        'payment_methods_metadata' => 'payment_method',
        'payment_records_metadata' => PaymentRecords::RECORD,
        'payment_reviews' => 'review',
        'plans' => 'price',
        'plans_metadata' => 'price',
        'price_tiers' => 'price',
        'prices' => 'price',
        'prices_currency_options' => 'price',
        'prices_metadata' => 'price',
        'products' => 'product',
        'products_metadata' => 'product',
        'promotion_code_metadata' => 'promotion_code',
        'promotion_codes' => 'promotion_code',
        'quote_metadata' => 'quote',
        'quotes' => 'quote',
        'refunds' => 'refund',
        'refunds_metadata' => 'refund',
        'setup_attempts' => 'setup_attempt',
        'setup_intents' => 'setup_intent',
        'setup_intents_metadata' => 'setup_intent',
        'subscription_item_change_events' => 'subscription_item_change',
        'subscription_item_change_events_v2_beta' => 'subscription_item_change',
        'subscription_items' => 'subscription',
        'subscription_items_metadata' => 'subscription',
        'subscription_schedule_phase_configuration_items' => 'subscription_schedule',
        'subscription_schedule_phases' => 'subscription_schedule',
        'subscription_schedules' => 'subscription_schedule',
        'subscription_schedules_metadata' => 'subscription_schedule',
        'subscriptions' => 'subscription',
        'subscriptions_metadata' => 'subscription',
        'tax_codes' => 'tax_code',
        'tax_rates' => 'tax_rate',
        'tax_rates_metadata' => 'tax_rate',
        'topups' => 'topup',
        'topups_metadata' => 'topup',
        'transfer_reversals' => 'transfer_reversal',
        'transfer_reversals_metadata' => 'transfer_reversal',
        'transfers' => 'transfer',
        'transfers_metadata' => 'transfer',
        'treasury_credit_reversals' => 'treasury.credit_reversal',
        'treasury_credit_reversals_metadata' => 'treasury.credit_reversal',
        'treasury_debit_reversals' => 'treasury.debit_reversal',
        'treasury_debit_reversals_metadata' => 'treasury.debit_reversal',
        'treasury_financial_accounts' => 'treasury.financial_account',
        'treasury_financial_accounts_metadata' => 'treasury.financial_account',
        'treasury_inbound_transfers' => 'treasury.inbound_transfer',
        'treasury_inbound_transfers_metadata' => 'treasury.inbound_transfer',
        'treasury_outbound_payments' => 'treasury.outbound_payment',
        'treasury_outbound_payments_metadata' => 'treasury.outbound_payment',
        'treasury_outbound_transfers' => 'treasury.outbound_transfer',
        'treasury_outbound_transfers_metadata' => 'treasury.outbound_transfer',
        'treasury_received_credits' => 'treasury.received_credit',
        'treasury_received_debits' => 'treasury.received_debit',
        'treasury_transaction_entries' => 'treasury.transaction_entry',
        'treasury_transactions' => 'treasury.transaction',
        'usage_records' => 'usage_record',
        'verification_reports' => 'identity.verification_report',
        'verification_sessions' => 'identity.verification_session',
    ];

    /** The kind of what is in a row, when that is only a part of the object. */
    public const PARTS = [
        'checkout_line_items' => 'item',
        'credit_note_line_items' => 'credit_note_line_item',
        'customer_balance_transactions' => 'customer_balance_transaction',
        'invoice_line_items' => 'line_item',
        'plans' => 'plan',
        'subscription_items' => 'subscription_item',
    ];

    /** Columns that hold a field with another name. */
    public const FIELDS = [
        'account_activities' => ['account_details_account_id' => 'account_details.account', 'account_details_customer_id' => 'account_details.customer', 'account_evaluation_id' => 'account_evaluation', 'login_decision_status' => 'login_decision.status', 'registration_decision_status' => 'registration_decision.status'],
        'account_evaluations' => ['account_details_account_id' => 'account_details.account', 'account_details_customer_id' => 'account_details.customer', 'account_activity_id' => 'account_activity_details.account_activity'],
        'account_signals' => ['account_details_account_id' => 'account_details.account', 'account_details_customer_id' => 'account_details.customer', 'account_evaluation_id' => 'account_evaluation'],
        'billing_meters' => ['customer_mapping_event_payload_key' => 'customer_mapping.event_payload_key'],
        'money_management_inbound_transfers' => ['debited_amount' => 'from.debited.value', 'debited_currency' => 'from.debited.currency', 'credited_amount' => 'to.credited.value', 'credited_currency' => 'to.credited.currency', 'from_payment_method_id' => 'from.payment_method.us_bank_account'],
        'money_management_outbound_payments' => ['debited_amount' => 'from.debited.value', 'debited_currency' => 'from.debited.currency', 'credited_amount' => 'to.credited.value', 'credited_currency' => 'to.credited.currency', 'payout_method_options_bank_account_preferred_networks' => 'to.payout_method_options.bank_account.preferred_networks', 'ach_submission' => 'to.payout_method_options.bank_account.preferred_network_options.ach.submission', 'ach_transaction_purpose' => 'to.payout_method_options.bank_account.preferred_network_options.ach.transaction_purpose', 'failed_reason' => 'status_details.failed.reason', 'returned_reason' => 'status_details.returned.reason', 'processing_reason' => 'status_details.processing.reason', 'canceled_at' => 'status_transitions.canceled_at', 'failed_at' => 'status_transitions.failed_at', 'posted_at' => 'status_transitions.posted_at', 'returned_at' => 'status_transitions.returned_at'],
        'money_management_payout_intents' => ['debited_amount' => 'from.debited.value', 'debited_currency' => 'from.debited.currency', 'credited_amount' => 'to.credited.value', 'credited_currency' => 'to.credited.currency', 'payout_method_options_bank_account_preferred_networks' => 'to.payout_method_options.bank_account.preferred_networks', 'ach_submission' => 'to.payout_method_options.bank_account.preferred_network_options.ach.submission', 'ach_transaction_purpose' => 'to.payout_method_options.bank_account.preferred_network_options.ach.transaction_purpose', 'latest_payout_type' => 'latest_payout.type', 'latest_payout_id' => 'latest_payout.outbound_payment', 'next_action_confirmation_reason' => 'next_action.confirm.reason', 'next_action_failure_reason' => 'next_action.handle_failure.failure_reason', 'schedule_execute_on' => 'schedule_options.execute_on', 'canceled_at' => 'status_transitions.canceled_at', 'posted_at' => 'status_transitions.posted_at', 'requires_action_at' => 'status_transitions.requires_action_at'],
        'money_management_received_credits' => ['amount' => 'amount.value', 'amount_currency' => 'amount.currency', 'amount_received' => 'amount_received.value', 'amount_received_currency' => 'amount_received.currency', 'money_management_financial_account_id' => 'financial_account', 'failed_at' => 'status_transitions.failed_at', 'returned_at' => 'status_transitions.returned_at', 'succeeded_at' => 'status_transitions.succeeded_at'],
        'money_management_received_credits_preview' => ['amount' => 'amount.value', 'amount_currency' => 'amount.currency', 'amount_received' => 'amount_received.value', 'amount_received_currency' => 'amount_received.currency', 'money_management_financial_account_id' => 'financial_account', 'failed_at' => 'status_transitions.failed_at', 'returned_at' => 'status_transitions.returned_at', 'succeeded_at' => 'status_transitions.succeeded_at'],
        'money_management_transaction_entries' => ['available_balance_impact' => 'balance_impact.available.value', 'inbound_pending_balance_impact' => 'balance_impact.inbound_pending.value', 'outbound_pending_balance_impact' => 'balance_impact.outbound_pending.value', 'transaction_id' => 'transaction', 'currency' => 'balance_impact.available.currency'],
        'money_management_transactions' => ['available_balance_impact' => 'balance_impact.available.value', 'inbound_pending_balance_impact' => 'balance_impact.inbound_pending.value', 'outbound_pending_balance_impact' => 'balance_impact.outbound_pending.value', 'amount' => 'amount.value', 'currency' => 'amount.currency', 'counterparty_name' => 'counterparty.name', 'posted_at' => 'status_transitions.posted_at', 'void_at' => 'status_transitions.void_at'],
        'pending_update_subscription_items' => ['price_id' => 'price.id', 'billing_thresholds_usage_gte' => 'billing_thresholds.usage_gte', 'pending_update_tax_rates' => 'tax_rates'],
        'subscription_schedule_phase_add_invoice_items' => ['period_start_timestamp' => 'period.start.timestamp', 'period_end_timestamp' => 'period.end.timestamp'],
        'accounts' => [
            'business_name' => 'business_profile.name', 'business_url' => 'business_profile.url', 'display_name' => 'settings.dashboard.display_name', 'product_description' => 'business_profile.product_description',
            'statement_descriptor' => 'settings.payments.statement_descriptor', 'support_email' => 'business_profile.support_email', 'support_phone' => 'business_profile.support_phone', 'timezone' => 'settings.dashboard.timezone',
            'debit_negative_balances' => 'settings.payouts.debit_negative_balances', 'payout_statement_descriptor' => 'settings.payouts.statement_descriptor', 'payout_schedule_delay_days' => 'settings.payouts.schedule.delay_days',
            'payout_schedule_interval' => 'settings.payouts.schedule.interval', 'payout_schedule_monthly_anchor' => 'settings.payouts.schedule.monthly_anchor', 'payout_schedule_weekly_anchor' => 'settings.payouts.schedule.weekly_anchor',
            'decline_charge_on_avs_failure' => 'settings.card_payments.decline_on.avs_failure', 'decline_charge_on_cvc_failure' => 'settings.card_payments.decline_on.cvc_failure',
            'verification_disabled_reason' => 'requirements.disabled_reason', 'verification_due_by' => 'requirements.current_deadline', 'verification_fields_needed' => 'requirements.currently_due',
        ],
        'charges' => ['destination_id' => 'transfer_data.destination', 'payment_method_type' => 'payment_method_details.type'],
        'customer_cash_balance_transactions' => ['amount' => 'net_amount', 'amount_currency' => 'currency', 'ending_balance_currency' => 'currency', 'applied_to_payment_intent' => 'applied_to_payment.payment_intent', 'funded_reference' => 'funded.bank_transfer.reference', 'refund_from' => 'refunded_from_payment.refund', 'unapplied_from_payment_intent' => 'unapplied_from_payment.payment_intent'],
        'credit_notes' => ['refund_id' => 'refunds.0.refund'],
        'customers' => ['account_balance' => 'balance', 'discount_coupon_id' => 'discount.source.coupon'],
        'discounts' => ['coupon_id' => 'source.coupon', 'created' => 'start'],
        'disputes' => ['dispute_payment_intent_id' => 'payment_intent', 'network_reason_code' => 'payment_method_details.card.network_reason_code'],
        'financial_connections_accounts' => ['account_holder_v1__account_id' => 'account_holder.account'],
        'financial_connections_sessions' => ['account_holder_v1__account_id' => 'account_holder.account'],
        'invoice_items' => ['price_id' => 'pricing.price_details.price', 'plan_id' => 'pricing.price_details.price', 'subscription_id' => 'parent.subscription_details.subscription', 'subscription_item' => 'parent.subscription_details.subscription_item', 'unit_amount' => 'pricing.unit_amount_decimal', 'unit_amount_decimal' => 'pricing.unit_amount_decimal'],
        'invoice_line_items' => [
            'price_id' => 'pricing.price_details.price', 'plan_id' => 'pricing.price_details.price', 'invoice_item_id' => 'parent.invoice_item_details.invoice_item', 'subscription_item_id' => 'parent.subscription_item_details.subscription_item',
            'source_id' => 'id', 'invoice_id' => 'invoice',
        ],
        'invoice_payments' => ['payment_intent' => 'payment.payment_intent', 'payment_id' => 'payment.payment_intent'],
        'invoices' => ['date' => 'created', 'subscription_id' => 'parent.subscription_details.subscription', 'quote_id' => 'parent.quote_details.quote'],
        'payment_method_details' => [
            'card_3ds_authenticated' => 'card.three_d_secure.authentication_flow', 'card_3ds_succeeded' => 'card.three_d_secure.result', 'card_3ds_version' => 'card.three_d_secure.version', 'card_address_line1_check' => 'card.checks.address_line1_check',
            'card_address_postal_code_check' => 'card.checks.address_postal_code_check', 'card_cvc_check' => 'card.checks.cvc_check', 'card_mandate' => 'card.mandate', 'card_wallet_apple_pay_type' => 'card.wallet.apple_pay.type',
        ],
        'payment_methods' => ['card_address_line1_check' => 'card.checks.address_line1_check', 'card_address_postal_code_check' => 'card.checks.address_postal_code_check', 'card_cvc_check' => 'card.checks.cvc_check', 'card_three_d_secure_supported' => 'card.three_d_secure_usage.supported'],
        'prices' => ['custom_unit_amount_default' => 'custom_unit_amount.preset'],
        'promotion_codes' => ['coupon_id' => 'promotion.coupon', 'restrictions_minium_amount' => 'restrictions.minimum_amount', 'restrictions_minium_amount_currency' => 'restrictions.minimum_amount_currency'],
        'refunds' => ['refund_payment_intent' => 'payment_intent', 'refund_description' => 'description', 'refund_transfer_reversal_id' => 'transfer_reversal'],
        'quotes' => ['accepted_at' => 'status_transitions.accepted_at', 'canceled_at' => 'status_transitions.canceled_at', 'finalized_at' => 'status_transitions.finalized_at', 'cloned_from' => 'from_quote.quote', 'is_revision' => 'from_quote.is_revision'],
        'subscription_schedule_phases' => ['automatic_tax_enabled' => 'automatic_tax.enabled', 'coupon_id' => 'discounts.0.coupon', 'invoice_settings_days_until_due' => 'invoice_settings.days_until_due', 'transfer_data_destination' => 'transfer_data.destination', 'transfer_data_amount_percent' => 'transfer_data.amount_percent'],
        'treasury_received_credits' => ['initiating_payment_method_details_us_bank_account_last_4' => 'initiating_payment_method_details.us_bank_account.last4'],
        'treasury_received_debits' => ['initiating_payment_method_details_us_bank_account_last_4' => 'initiating_payment_method_details.us_bank_account.last4'],
        'verification_reports' => ['selfie_file' => 'selfie.selfie', 'selfie_document_file' => 'selfie.document'],
        'setup_intents' => ['card_request_three_d_secure' => 'payment_method_options.card.request_three_d_secure'],
        'payment_intents' => ['amount_details_tip_amount' => 'amount_details.tip.amount', 'amount_details_discount_amount' => 'amount_details.discount_amount', 'amount_details_tax_total_tax_amount' => 'amount_details.tax.total_tax_amount', 'amount_details_shipping_amount' => 'amount_details.shipping.amount', 'amount_details_shipping_from_postal_code' => 'amount_details.shipping.from_postal_code', 'amount_details_shipping_to_postal_code' => 'amount_details.shipping.to_postal_code', 'card_request_three_d_secure' => 'payment_method_options.card.request_three_d_secure'],
        'subscription_items' => ['item_current_period_start' => 'current_period_start', 'item_current_period_end' => 'current_period_end', 'plan_id' => 'price.id', 'plan_amount' => 'price.unit_amount', 'plan_created' => 'price.created', 'plan_currency' => 'price.currency', 'plan_interval' => 'price.recurring.interval', 'plan_interval_count' => 'price.recurring.interval_count', 'plan_nickname' => 'price.nickname', 'plan_product_id' => 'price.product'],
        'subscriptions' => ['billing' => 'collection_method', 'start' => 'start_date', 'subscription_currency' => 'currency', 'price_id' => 'items.data.0.price.id', 'plan_id' => 'items.data.0.price.id', 'quantity' => 'items.data.0.quantity', 'current_period_start' => 'items.data.0.current_period_start', 'current_period_end' => 'items.data.0.current_period_end', 'pending_invoice_item_interval_count' => 'pending_invoice_item_interval.interval_count', 'cancellation_reason' => 'cancellation_details.feedback', 'cancellation_reason_text' => 'cancellation_details.comment'],
        'transfers' => ['amount_reversed' => 'amount_reversed', 'destination_payment_id' => 'destination_payment', 'source_transaction_id' => 'source_transaction', 'transfer_group' => 'transfer_group'],
    ];

    /** Columns that ::rows() works out itself. */
    public const COMPUTED = [
        'balance_transaction_fee_details' => 'balance_transaction_id id amount currency description type application',
        'balance_transactions' => 'automatic_transfer_id source_id',
        'charges' => 'card_address_city card_address_country card_address_line1 card_address_line1_check card_address_line2 card_address_state card_address_zip card_address_zip_check card_brand card_country card_currency card_customer_id card_cvc_check card_exp_month card_exp_year card_fingerprint card_funding card_id card_last4 card_name card_network dispute_id invoice_id',
        'checkout_custom_fields' => 'checkout_session_id id key optional type value',
        'checkout_line_items' => 'checkout_session_id created product_id',
        'credit_note_discount_amounts' => 'credit_note_id id amount discount',
        'credit_note_line_item_discount_amounts' => 'credit_note_id credit_note_line_item_id id amount discount',
        'credit_note_line_item_tax_amounts' => 'credit_note_line_item_id id amount inclusive tax_rate_id',
        'credit_note_line_items' => 'credit_note_id',
        'credit_note_tax_amounts' => 'credit_note_id id amount inclusive tax_rate_id',
        'invoice_custom_fields' => 'invoice_id name value',
        'invoice_customer_tax_ids' => 'invoice_id type value',
        'invoice_line_item_discount_amounts' => 'invoice_id invoice_line_item_id id amount discount',
        'invoice_line_item_tax_amounts' => 'invoice_id invoice_line_item_id id amount inclusive tax_rate taxable_amount',
        'invoice_line_items' => 'line_item_parent_id line_item_parent_type proration source_type total_discount total_exclusive_tax',
        'invoices' => 'charge_id discount_coupon_id discount_customer_id discount_end discount_start discount_subscription paid parent_id parent_type tax',
        'issuing_authorizations_request_history' => 'issuing_authorization_id approved amount created currency merchant_amount merchant_currency reason reason_message',
        'payment_intents' => 'invoice_id',
        'payment_method_details' => 'charge_id type',
        'customers' => 'discount_customer_id discount_end discount_start discount_subscription',
        'financial_connections_accounts' => 'permission_balances permission_ownership permission_payment_method permission_transactions',
        'financial_connections_sessions' => 'permission_balances permission_ownership permission_payment_method permission_transactions prefetch_balances prefetch_ownership prefetch_transactions',
        'issuing_disputes' => 'card cardholder merchant reason evidence_explanation evidence_additional_documentation evidence_product_description evidence_product_type evidence_expected_at evidence_received_at evidence_original_transaction evidence_cash_receipt evidence_card_statement evidence_check_image evidence_returned_at evidence_return_description evidence_return_status evidence_canceled_at evidence_cancellation_reason evidence_cancellation_policy_provided',
        'products' => 'type',
        'plans' => 'id amount unit_amount_decimal interval interval_count product_id usage_type trial_period_days meter',
        'price_tiers' => 'price_id amount amount_decimal flat_amount flat_amount_decimal upto',
        'prices_currency_options' => 'price_id currency tax_behavior unit_amount unit_amount_decimal',
        'coupons_currency_options' => 'coupon_id currency amount_off',
        'subscription_items' => 'subscription_id',
        'subscription_schedule_phase_configuration_items' => 'phase_id schedule_id price quantity',
        'subscription_schedule_phases' => 'id schedule_id currency start_date end_date proration_behavior trial_end collection_method description application_fee_percent billing_cycle_anchor default_payment_method on_behalf_of',
        'subscriptions' => 'discount_coupon_id discount_customer_id discount_end discount_start discount_subscription',
        'transfers' => 'date kind reversed transfer_instruction type source_type',
    ];

    /** Columns that are empty in the rows of Stripe too, for what the fake can do. */
    public const EMPTY = [
        'charges' => 'card_default_for_currency card_dynamic_last4 card_recipient_id card_token_type card_tokenization_method order_id redaction_status source_id',
        'checkout_sessions' => 'redaction_status',
        'customers' => 'business_vat_id deleted discount_schedule_id redaction_status tax_info_tax_id tax_info_type discount_checkout_session discount_invoice discount_invoice_item discount_subscription_item discount_promotion_code_id sources_data_id',
        'plans' => 'aggregate_usage',
        'prices' => 'recurring_aggregate_usage recurring_trial_period_days',
        'products' => 'caption deactivate_on',
        'subscription_items' => 'plan_trial_period_days price_recurring_trial_period_days',
        'balance_transactions' => 'regulatory_tag',
        'invoices' => 'customer_description discount_checkout_session discount_invoice discount_invoice_item discount_promotion_code_id discount_schedule_id discount_subscription_item subscription_proration_date tax_percent',
        'subscriptions' => 'discount_checkout_session discount_invoice discount_invoice_item discount_promotion_code_id discount_schedule_id discount_subscription_item proration_discounts tax_percent',
    ];

    /** What the tables of connected accounts call the account. */
    private const OWNERS = ['_owning_merchant' => 1, 'account' => 1, 'connected_account_id' => 1];

    private const BRANDS = ['amex' => 'American Express', 'diners' => 'Diners Club', 'discover' => 'Discover', 'jcb' => 'JCB', 'mastercard' => 'MasterCard', 'unionpay' => 'UnionPay', 'visa' => 'Visa'];

    /** @var array<string, list<array<string, mixed>>> */
    private array $found = [];

    public function __construct(private readonly Library $library, private readonly ?string $account, private readonly string $merchant, private readonly SigmaTax $tax, private readonly ExchangeRateList $rates) {}

    /**
     * The rows of a table with these columns, by name.
     *
     * @param  array<string, string>  $columns  With the letter of the type: a boolean, a double, an integer, a string or a timestamp.
     * @return list<array<string, float|int|string|null>>
     */
    public function rows(string $table, array $columns): array
    {
        if (str_starts_with($table, 'connected_account_')) {
            return $this->account === null ? $this->ofConnected(substr($table, strlen('connected_account_')), $columns) : [];
        }
        $rows = [];
        $found = str_starts_with($table, 'tax_transaction') ? $this->tax->rows($table) : (new SigmaRecords($this->all(...), $this->rates))->rows($table);
        foreach ($found ?? (str_ends_with($table, '_metadata') ? $this->metadata($table, $columns) : $this->contents($table)) as $row) {
            $flat = self::flat($row);
            $values = [];
            foreach ($columns as $name => $type) {
                $field = self::FIELDS[$table][$name] ?? null;
                $value = match (true) {
                    $name === 'merchant_id' => $this->merchant,
                    array_key_exists($name, $row) && is_scalar($row[$name]) => $row[$name],
                    $field !== null => Tree::get($row, $field),
                    default => $flat[$name] ?? (str_ends_with($name, '_id') ? $flat[substr($name, 0, -3)] ?? null : null),
                };
                $values[$name] = self::cell($value, $type);
            }
            $rows[] = $values;
        }

        return $rows;
    }

    /**
     * Those of every connected account, for a platform.
     *
     * @param  array<string, string>  $columns
     * @return list<array<string, float|int|string|null>>
     */
    private function ofConnected(string $table, array $columns): array
    {
        $rows = [];
        foreach (array_keys($this->library->everywhere('account') + $this->library->everywhere(CoreAccounts::KIND)) as $account) {
            foreach ((new self($this->library, $account, $this->merchant, $this->tax, $this->rates))->rows($table, array_diff_key($columns, self::OWNERS)) as $row) {
                $rows[] = array_replace(array_fill_keys(array_keys($columns), null), $row, array_intersect_key(array_fill_keys(array_keys(self::OWNERS), $account), $columns));
            }
        }

        return $rows;
    }

    public static function time(int $time): string
    {
        return gmdate('Y-m-d H:i:s', $time).'.000';
    }

    /**
     * @param  array<string, string>  $columns
     * @return list<array<string, mixed>>
     */
    private function metadata(string $table, array $columns): array
    {
        $id = array_values(array_filter(array_keys($columns), fn (string $name): bool => ! in_array($name, ['batch_timestamp', 'key', 'merchant_id', 'value'], true)));
        $rows = [];
        $of = self::KINDS[$table];
        foreach ($of === 'subscription' && $table === 'subscription_items_metadata' ? $this->contents('subscription_items') : $this->all($of) as $object) {
            foreach (is_array($object['metadata'] ?? null) ? $object['metadata'] : [] as $key => $value) {
                $row = ['key' => (string) $key, 'value' => $value];
                foreach ($id as $name) {
                    $row[$name] = $name === 'subscription_id' && isset($object['subscription']) ? $object['subscription'] : $object['id'] ?? null;
                }
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /** @return list<array<array-key, mixed>> */
    private function contents(string $table): array
    {
        $all = $this->all(self::KINDS[$table]);

        return match ($table) {
            'balance_transaction_fee_details' => self::each($all, fn (array $one): array => array_map(fn (int $place, array $fee): array => [
                ...$fee, 'balance_transaction_id' => $one['id'], 'id' => 'fee_'.self::name([$one['id'], $place]),             ], array_keys(self::maps($one, 'fee_details')), self::maps($one, 'fee_details'))),
            'balance_transactions' => self::with($all, fn (array $one): array => ['automatic_transfer_id' => $this->payoutOf($one), 'source_id' => $one['source'] ?? null]),
            'charges' => self::with($all, $this->charge(...)),
            'checkout_custom_fields' => self::each($all, fn (array $one): array => array_map(fn (array $field): array => [
                'checkout_session_id' => $one['id'], 'key' => $field['key'] ?? null, 'type' => $field['type'] ?? null, 'optional' => $field['optional'] ?? false, 'id' => self::name([$one['id'], $field['key'] ?? null]), 'value' => Tree::get($field, (is_string($field['type'] ?? null) ? $field['type'] : '').'.value'),
            ], self::maps($one, 'custom_fields'))),
            'checkout_line_items' => $this->sessionLines(),
            'coupons_currency_options', 'prices_currency_options' => self::each($all, fn (array $one): array => array_map(
                fn (string $currency, mixed $option): array => [...(is_array($option) ? $option : []), 'currency' => $currency, ($table === 'coupons_currency_options' ? 'coupon_id' : 'price_id') => $one['id']],
                array_keys(Tree::map($one, 'currency_options')), array_values(Tree::map($one, 'currency_options')),
            )),
            'credit_note_discount_amounts' => self::each($all, fn (array $one): array => array_map(fn (array $off): array => ['credit_note_id' => $one['id'], 'id' => self::name([$one['id'], $off]), 'amount' => $off['amount'] ?? null, 'discount' => $off['discount'] ?? null], self::maps($one, 'discount_amounts'))),
            'credit_note_tax_amounts' => self::each($all, fn (array $one): array => array_map(fn (array $tax): array => ['credit_note_id' => $one['id'], 'id' => self::name([$one['id'], $tax]), ...self::tax($tax)], self::maps($one, 'total_taxes'))),
            'credit_note_line_items' => $this->lines($all, 'credit_note_id'),
            'credit_note_line_item_discount_amounts' => self::ofLines($this->lines($all, 'credit_note_id'), 'credit_note_line_item_id', 'credit_note_id', 'discount_amounts'),
            'credit_note_line_item_tax_amounts' => self::ofLines($this->lines($all, 'credit_note_id'), 'credit_note_line_item_id', 'credit_note_id', 'taxes'),
            'customer_balance_transactions' => $this->balanceTransactions(),
            'account_activities', 'account_evaluations', 'account_signals' => self::with($all, function (array $one): array {
                $type = Tree::map($one, is_string($one['type'] ?? null) ? $one['type'] : '');

                return ['account_details_data' => Tree::map($one, 'account_details.data') ?: null, 'risk_level' => $type['risk_level'] ?? null, 'score' => $type['score'] ?? null, 'probability' => $type['probability'] ?? null];
            }),
            'financial_connections_account_number_details' => self::each($all, fn (array $one): array => array_map(fn (array $number): array => [
                'id' => $number['id'] ?? self::name([$one['id'], $number]), 'financial_connections_account_id' => $one['id'], 'supported_networks' => implode(',', Tree::words($number, 'networks')),
            ] + $number, self::maps($one, 'account_numbers'))),
            'financial_connections_refreshes' => $this->refreshes(),
            'subscription_item_change_events' => array_values(array_filter($all, fn (array $one): bool => is_string($one['event_type']) && str_starts_with($one['event_type'], 'ACTIVE_'))),
            'invoice_custom_fields' => self::each($all, fn (array $one): array => array_map(fn (array $field): array => ['invoice_id' => $one['id']] + $field, self::maps($one, 'custom_fields'))),
            'invoice_customer_tax_ids' => self::each($all, fn (array $one): array => array_map(fn (array $id): array => ['invoice_id' => $one['id']] + $id, self::maps($one, 'customer_tax_ids'))),
            'invoice_line_items' => array_map(self::invoiceLine(...), $this->lines($all, 'invoice_id')),
            'invoice_line_item_discount_amounts' => self::ofLines($this->lines($all, 'invoice_id'), 'invoice_line_item_id', 'invoice_id', 'discount_amounts'),
            'invoice_line_item_tax_amounts' => self::ofLines($this->lines($all, 'invoice_id'), 'invoice_line_item_id', 'invoice_id', 'taxes'),
            'invoices' => self::with($all, fn (array $one): array => $this->invoice($one) + $this->discount($one)),
            'issuing_authorizations_request_history' => self::each($all, fn (array $one): array => array_map(fn (array $asked): array => ['issuing_authorization_id' => $one['id']] + $asked, self::maps($one, 'request_history'))),
            'payment_intents' => self::with($all, fn (array $one): array => ['invoice_id' => $this->invoiceOf($one['id'])]),
            'customers' => self::with($all, fn (array $one): array => array_diff_key($this->discount(['discounts' => [Tree::get($one, 'discount.id')]]), ['discount_coupon_id' => 1])),
            'financial_connections_accounts', 'financial_connections_sessions' => self::with($all, fn (array $one): array => self::switches($one, 'permissions', 'permission', ['balances', 'ownership', 'payment_method', 'transactions']) + self::switches($one, 'prefetch', 'prefetch', ['balances', 'ownership', 'transactions'])),
            'issuing_disputes' => self::with($all, $this->issuingDispute(...)),
            'products' => self::with($all, fn (): array => ['type' => 'service']),
            'payment_method_details' => array_values(array_filter(array_map(fn (array $one): array => ['charge_id' => $one['id']] + Tree::map($one, 'payment_method_details'), $all), fn (array $row): bool => count($row) > 1)),
            'plans' => array_values(array_filter(array_map(self::plan(...), $all), fn (array $row): bool => $row['interval'] !== null)),
            'price_tiers' => self::each($all, fn (array $one): array => array_map(fn (array $tier): array => [
                'price_id' => $one['id'], 'amount' => $tier['unit_amount'] ?? null, 'amount_decimal' => $tier['unit_amount_decimal'] ?? null, 'flat_amount' => $tier['flat_amount'] ?? null, 'flat_amount_decimal' => $tier['flat_amount_decimal'] ?? null, 'upto' => $tier['up_to'] ?? null,
            ], self::maps($one, 'tiers'))),
            'subscription_items' => self::each($all, fn (array $one): array => array_map(fn (array $item): array => ['subscription_id' => $one['id']] + $item, self::maps($one, 'items.data'))),
            'subscription_schedule_phase_configuration_items' => self::each($all, fn (array $one): array => array_merge([], ...array_map(fn (int $place, array $phase): array => array_map(fn (array $item): array => [
                'phase_id' => self::phase($one, $place), 'schedule_id' => $one['id'], 'price' => $item['price'] ?? null, 'quantity' => $item['quantity'] ?? null,
            ], self::maps($phase, 'items')), array_keys(self::maps($one, 'phases')), self::maps($one, 'phases')))),
            'subscription_schedule_phases' => self::each($all, fn (array $one): array => array_map(fn (int $place, array $phase): array => ['id' => self::phase($one, $place), 'schedule_id' => $one['id']] + $phase, array_keys(self::maps($one, 'phases')), self::maps($one, 'phases'))),
            'subscriptions' => self::with($all, $this->discount(...)),
            'transfers' => $this->transfers($all),
            default => $all,
        };
    }

    /**
     * @param  list<array<string, mixed>>  $all
     * @param  Closure(array<string, mixed>): list<array<array-key, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function each(array $all, Closure $rows): array
    {
        return array_map(Library::named(...), array_merge([], ...array_map($rows, $all)));
    }

    /**
     * @param  list<array<string, mixed>>  $all
     * @param  Closure(array<string, mixed>): array<string, mixed>  $more
     * @return list<array<string, mixed>>
     */
    private static function with(array $all, Closure $more): array
    {
        return array_map(fn (array $one): array => Library::named($more($one) + $one), $all);
    }

    /** @return list<array<string, mixed>> As an application reads them, in the newest version. */
    private function all(string $kind): array
    {
        if (isset($this->found[$kind])) {
            return $this->found[$kind];
        }
        $rows = [];
        // Your own account and each connected one are in the same table.
        if ($kind === 'checkout.line') {
            return $this->found[$kind] = $this->sessionLines();
        }
        foreach ($kind === 'account' ? $this->library->everywhere('account') : $this->library->all($kind, $this->account) as $object) {
            // When a session was completed is not in the API.
            $rows[] = $object instanceof Record && in_array($object->kind, ['billing.meter_hour', 'capture', 'subscription_item_change', 'usage_record', 'v2.money_management.financial_account'], true)
                ? ['id' => $object->id] + $object->values
                : Library::plain($object) + match (true) {
                    ! $object instanceof Record => [],
                    $kind === 'checkout.session' => ['_completed_at' => $object->values['_completed'] ?? null],
                    in_array($kind, [PaymentRecords::RECORD, PaymentRecords::ATTEMPT], true) => array_filter($object->values, fn (string $name): bool => $name[0] === '_', ARRAY_FILTER_USE_KEY),
                    default => [],
                };
        }

        return $this->found[$kind] = $rows;
    }

    /**
     * @param  array<string, mixed>  $charge
     * @return array<string, mixed>
     */
    private function charge(array $charge): array
    {
        $type = Tree::get($charge, 'payment_method_details.type');
        $card = Tree::map($charge, 'payment_method_details.'.(is_string($type) ? $type : ''));
        $card = is_string($type) && str_starts_with($type, 'card') ? $card : [];
        $address = Tree::map($charge, 'billing_details.address');
        $dispute = null;
        foreach ($this->all('dispute') as $one) {
            $dispute = $one['charge'] === $charge['id'] ? $one['id'] : $dispute;
        }
        $row = [
            'card_address_city' => $address['city'] ?? null, 'card_address_country' => $address['country'] ?? null, 'card_address_line1' => $address['line1'] ?? null, 'card_address_line2' => $address['line2'] ?? null,
            'card_address_state' => $address['state'] ?? null, 'card_address_zip' => $address['postal_code'] ?? null, 'card_name' => Tree::get($charge, 'billing_details.name'),
            'card_address_line1_check' => Tree::get($card, 'checks.address_line1_check'), 'card_address_zip_check' => Tree::get($card, 'checks.address_postal_code_check'), 'card_cvc_check' => Tree::get($card, 'checks.cvc_check'),
            'card_brand' => self::BRANDS[is_string($card['brand'] ?? null) ? $card['brand'] : ''] ?? null, 'card_currency' => $card === [] ? null : $charge['currency'], 'card_customer_id' => $card === [] ? null : $charge['customer'] ?? null, 'card_id' => $card === [] ? null : $charge['payment_method'] ?? null,
            'dispute_id' => $dispute, 'invoice_id' => $this->invoiceOf($charge['payment_intent'] ?? null),
        ];
        foreach (['country', 'exp_month', 'exp_year', 'fingerprint', 'funding', 'last4', 'network'] as $name) {
            $row["card_{$name}"] = $card[$name] ?? null;
        }

        return $row;
    }

    private function invoiceOf(mixed $payment): ?string
    {
        foreach ($payment === null ? [] : $this->all('invoice_payment') as $one) {
            if (Tree::get($one, 'payment.payment_intent') === $payment) {
                return is_string($one['invoice'] ?? null) ? $one['invoice'] : null;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $invoice
     * @return array<string, mixed>
     */
    private function invoice(array $invoice): array
    {
        $charge = null;
        foreach ($this->all('invoice_payment') as $one) {
            if (($one['invoice'] ?? null) === $invoice['id']) {
                $payment = $this->library->find('payment_intent', is_string($id = Tree::get($one, 'payment.payment_intent')) ? $id : '', $this->account);
                $charge = $payment === null ? $charge : Library::plain($payment)['latest_charge'] ?? $charge;
            }
        }
        $subscription = Tree::get($invoice, 'parent.subscription_details.subscription');
        $quote = Tree::get($invoice, 'parent.quote_details.quote');
        $taxes = array_column(self::maps($invoice, 'total_taxes'), 'amount');

        return [
            'charge_id' => $charge, 'paid' => $invoice['status'] === 'paid', 'parent_id' => $subscription ?? $quote, 'parent_type' => $subscription === null ? ($quote === null ? null : 'quote') : 'subscription',
            'tax' => $taxes === [] ? null : array_sum(array_filter($taxes, is_int(...))),
        ];
    }

    /**
     * The first discount of a bill or a subscription.
     *
     * @param  array<string, mixed>  $of
     * @return array<string, mixed>
     */
    private function discount(array $of): array
    {
        $first = Tree::get($of, 'discounts.0');
        $discount = $this->library->find('discount', is_string($first) ? $first : '', $this->account);
        $discount = $discount === null ? [] : Library::plain($discount);

        return [
            'discount_coupon_id' => Tree::get($discount, 'source.coupon'), 'discount_customer_id' => $discount['customer'] ?? null, 'discount_end' => $discount['end'] ?? null, 'discount_start' => $discount['start'] ?? null,
            'discount_subscription' => $discount['subscription'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $dispute
     * @return array<string, mixed>
     */
    private function issuingDispute(array $dispute): array
    {
        $row = ['reason' => $reason = Tree::get($dispute, 'evidence.reason')];
        foreach (is_string($reason) ? Tree::map($dispute, "evidence.{$reason}") : [] as $name => $value) {
            $row["evidence_{$name}"] = $value;
        }
        $transaction = $this->library->find('issuing.transaction', is_string($dispute['transaction'] ?? null) ? $dispute['transaction'] : '', $this->account);
        $transaction = $transaction === null ? [] : Library::plain($transaction);

        return ['card' => $transaction['card'] ?? null, 'cardholder' => $transaction['cardholder'] ?? null, 'merchant' => Tree::get($transaction, 'merchant_data.name')] + $row;
    }

    /**
     * @param  array<string, mixed>  $of
     * @param  list<string>  $names
     * @return array<string, bool>
     */
    private static function switches(array $of, string $field, string $before, array $names): array
    {
        $on = [];
        foreach ($names as $name) {
            $on["{$before}_{$name}"] = in_array($name, Tree::map($of, $field), true);
        }

        return $on;
    }

    /** @param  array<string, mixed>  $transaction */
    private function payoutOf(array $transaction): ?string
    {
        return $this->library->record('balance_transaction', is_string($transaction['id']) ? $transaction['id'] : '', $this->account)?->text('payout');
    }

    /**
     * Payouts to a bank and transfers to accounts are in one table.
     *
     * @param  list<array<string, mixed>>  $transfers
     * @return list<array<string, mixed>>
     */
    private function transfers(array $transfers): array
    {
        $rows = [];
        foreach ($this->all('payout') as $payout) {
            $rows[] = Library::named(['date' => $payout['arrival_date'] ?? null, 'kind' => 'payout', 'reversed' => $payout['reversed_by'] !== null, 'amount_reversed' => $payout['reversed_by'] === null ? 0 : $payout['amount'], 'transfer_instruction' => $payout['method'] ?? null,
                'trace_id' => Tree::get($payout, 'trace_id.value'), 'trace_id_status' => Tree::get($payout, 'trace_id.status')] + $payout);
        }
        foreach ($transfers as $transfer) {
            $rows[] = Library::named(['automatic' => false, 'date' => $transfer['created'], 'kind' => 'book', 'reversed' => $transfer['reversed'] ?? false, 'status' => 'paid', 'trace_id_status' => 'unsupported', 'transfer_instruction' => 'standard', 'type' => 'stripe_account'] + $transfer);
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function balanceTransactions(): array
    {
        $rows = [];
        foreach ($this->library->all('customer', $this->account) as $customer) {
            foreach ($customer instanceof Customer ? $customer->balanceTransactions : [] as $transaction) {
                $rows[] = Library::plain($transaction);
            }
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function refreshes(): array
    {
        $rows = [];
        foreach ($this->library->records(FinancialConnections::ACCOUNT, $this->account) as $account) {
            foreach (self::maps($account->values, '_history') as $refresh) {
                $rows[] = Library::named(['financial_connections_account_id' => $account->id] + $refresh);
            }
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function sessionLines(): array
    {
        $rows = [];
        foreach ($this->library->records('checkout.session', $this->account) as $session) {
            foreach (Tree::map($session->values, 'line_items.data') as $line) {
                if ($line instanceof Record) {
                    $price = $line->values['price'] ?? null;
                    $rows[] = Library::named(['checkout_session_id' => $session->id, 'created' => $session->created, 'price_id' => $price instanceof Price ? $price->id : null, 'product_id' => $price instanceof Price ? $price->product : null] + Library::plain($line));
                }
            }
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $all
     * @return list<array<string, mixed>>
     */
    private function lines(array $all, string $name): array
    {
        return array_merge([], ...array_map(fn (array $one): array => array_map(fn (array $line): array => Library::named([$name => $one['id']] + $line), self::maps($one, 'lines.data')), $all));
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private static function invoiceLine(array $line): array
    {
        $item = Tree::get($line, 'parent.subscription_item_details.subscription_item');
        $added = Tree::get($line, 'parent.invoice_item_details.invoice_item');
        $sum = fn (string $of, ?string $behaviour): int => array_sum(array_map(fn (array $one): int => ($behaviour === null || ($one['tax_behavior'] ?? null) === $behaviour) && is_int($one['amount'] ?? null) ? $one['amount'] : 0, self::maps($line, $of)));

        return Library::named([
            'line_item_parent_id' => $item ?? $added, 'line_item_parent_type' => $item === null ? 'invoice_item' : 'subscription_item', 'source_type' => $item === null ? 'invoiceitem' : 'subscription',
            'proration' => Tree::get($line, 'parent.subscription_item_details.proration') ?? Tree::get($line, 'parent.invoice_item_details.proration') ?? false,
            'total_discount' => $sum('discount_amounts', null), 'total_exclusive_tax' => $sum('taxes', 'exclusive'),
        ] + $line);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private static function ofLines(array $lines, string $name, string $parent, string $field): array
    {
        return array_merge([], ...array_map(fn (array $line): array => array_map(fn (array $one): array => Library::named([
            $name => $line['id'], $parent => $line[$parent], 'id' => self::name([$line['id'], $one]), ...($field === 'taxes' ? self::tax($one) : ['amount' => $one['amount'] ?? null, 'discount' => $one['discount'] ?? null]),
        ]), self::maps($line, $field)), $lines));
    }

    /**
     * @param  array<array-key, mixed>  $tax
     * @return array<string, mixed>
     */
    private static function tax(array $tax): array
    {
        return ['amount' => $tax['amount'] ?? null, 'inclusive' => ($tax['tax_behavior'] ?? null) === 'inclusive', 'tax_rate' => $rate = Tree::get($tax, 'tax_rate_details.tax_rate'), 'tax_rate_id' => $rate, 'taxable_amount' => $tax['taxable_amount'] ?? null];
    }

    /**
     * @param  array<string, mixed>  $price
     * @return array<string, mixed>
     */
    private static function plan(array $price): array
    {
        return Library::named([
            'amount' => $price['unit_amount'] ?? null, 'interval' => Tree::get($price, 'recurring.interval'), 'interval_count' => Tree::get($price, 'recurring.interval_count'), 'meter' => Tree::get($price, 'recurring.meter'),
            'product_id' => $price['product'] ?? null, 'trial_period_days' => Tree::get($price, 'recurring.trial_period_days'), 'usage_type' => Tree::get($price, 'recurring.usage_type'),
        ] + $price);
    }

    /** @param  array<string, mixed>  $schedule */
    public static function phase(array $schedule, int $place): string
    {
        return 'sub_sched_phase_'.substr(self::name([$schedule['id'], $place]), 0, 14);
    }

    /** An ID for what has none in the API, that stays the same each time. */
    private static function name(mixed $of): string
    {
        return substr(md5(json_encode($of, JSON_THROW_ON_ERROR)), 0, 24);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<array<array-key, mixed>>
     */
    public static function maps(array $values, string $path): array
    {
        return array_values(array_filter(Tree::map($values, $path), is_array(...)));
    }

    /**
     * Every field, also those inside others, by the name that a column would have.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<string, mixed>
     */
    private static function flat(array $values, string $before = ''): array
    {
        $flat = [];
        foreach ($values as $name => $value) {
            if (is_array($value) && ! array_is_list($value)) {
                $flat += self::flat($value, "{$before}{$name}_");
            }
            $flat["{$before}{$name}"] = $value;
        }

        return $flat;
    }

    private static function cell(mixed $value, string $type): float|int|string|null
    {
        if (is_array($value)) {
            $isList = array_is_list($value);
            $value = isset($value['id']) ? $value['id'] : ($isList ? implode(', ', array_map(fn (mixed $one): string => is_scalar($one) ? (string) $one : (is_array($one) && is_string($one['id'] ?? null) ? $one['id'] : (string) json_encode($one)), $value)) : json_encode($value));
        }
        if (! is_scalar($value)) {
            return null;
        }

        return match ($type) {
            't' => match (true) {
                is_numeric($value) => self::time((int) $value),
                is_string($value) && preg_match('/^\d{4}-\d\d-\d\d(?:T|$)/', $value) === 1 => self::time((int) strtotime("{$value}".(strlen($value) === 10 ? ' UTC' : ''))), // As /v2 has it.
                default => (string) $value,
            },
            'i' => is_numeric($value) ? (int) round((float) $value) : null,
            'd' => is_numeric($value) ? (float) $value : null,
            'b' => (int) (bool) $value,
            default => is_bool($value) ? ($value ? 'true' : 'false') : (string) $value,
        };
    }
}
