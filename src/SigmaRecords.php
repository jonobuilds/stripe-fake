<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * The rows of Sigma that are made of more than one object, or of a part of one.
 *
 * What Stripe puts in them was read in rows of Stripe test mode on 2026-12-30, except for the tables of `/v2`, disputes with more evidence and Issuing.
 *
 * @internal
 *
 * @link https://docs.stripe.com/stripe-data/schema
 */
final readonly class SigmaRecords
{
    /** @param  Closure(string): list<array<string, mixed>>  $all  The objects of a kind, as an application reads them. */
    public function __construct(private Closure $all, private ExchangeRateList $rates) {}

    /** @return list<array<string, mixed>>|null Null for a table that has the objects as they are. */
    public function rows(string $table): ?array
    {
        return match ($table) {
            'account_capabilities_v2' => $this->each('account', fn (array $one): array => [['account_id' => $one['id']] + Tree::map($one, 'capabilities')]),
            'account_requirements_errors' => $this->each('account', fn (array $one): array => self::parts($one, 'requirements.errors', ['account_id' => $one['id']])),
            'account_future_requirements_errors' => $this->each('account', fn (array $one): array => self::parts($one, 'future_requirements.errors', ['account_id' => $one['id']])),
            'balance_transactions_product_enrichment' => $this->products(),
            'billing_meters' => $this->each('billing.meter', fn (array $one): array => [[
                'customer_mapping_type' => self::upper(Tree::get($one, 'customer_mapping.type')), 'deactivated' => Tree::get($one, 'status_transitions.deactivated_at'), 'default_aggregation_formula' => self::upper(Tree::get($one, 'default_aggregation.formula')),
                'event_time_window' => self::upper($one['event_time_window'] ?? null), 'status' => self::upper($one['status'] ?? null),
            ] + $one]),
            'billing_meter_event_summaries' => array_map(fn (array $one): array => ['meter_id' => $one['meter'], 'segment_hash' => '', 'value_grouping_window' => 'HOUR'] + $one, ($this->all)('billing.meter_hour')),
            'checkout_line_items_with_products' => $this->lines(),
            'checkout_session_interactions' => $this->each('checkout.session', fn (array $one): array => [[
                'checkout_session_id' => $one['id'], 'created_at' => $one['created'], 'first_confirmed_at' => $one['_completed_at'] ?? null, 'mode' => $one['mode'], 'succeeded_at' => $one['_completed_at'] ?? null,
            ]]),
            'disputes_enhanced_eligibility' => $this->each('dispute', fn (array $one): array => Tree::map($one, 'evidence_details.enhanced_eligibility') === [] ? [] : [[
                'id' => $one['id'], 'created' => $one['created'], 'visa_compelling_evidence_3_required_actions' => Tree::get($one, 'evidence_details.enhanced_eligibility.visa_compelling_evidence_3.required_actions'),
                'visa_compelling_evidence_3_status' => Tree::get($one, 'evidence_details.enhanced_eligibility.visa_compelling_evidence_3.status'), 'visa_compliance_status' => Tree::get($one, 'evidence_details.enhanced_eligibility.visa_compliance.status'),
                'mastercard_compliance_status' => Tree::get($one, 'evidence_details.enhanced_eligibility.mastercard_compliance.status'),
            ]]),
            'financial_connections_session_accounts' => $this->each('financial_connections.session', fn (array $one): array => array_map(fn (array $account): array => [
                'id' => self::name([$one['id'], $account['id'] ?? null]), 'financial_connections_session_id' => $one['id'], 'financial_connections_account_id' => $account['id'] ?? null,
            ], SigmaTables::maps($one, 'accounts.data'))),
            'gross_volume_by_customer_cohort' => [...$this->cohorts('with_payment_records', true), ...$this->cohorts('without_payment_records', false)],
            'invoice_item_discount_amounts' => $this->each('invoiceitem', fn (array $one): array => array_map(fn (array $off): array => ['invoice_item_id' => $one['id'], 'discount_id' => $off['discount'] ?? null, 'amount' => $off['amount'] ?? null], SigmaTables::maps($one, 'proration_details.discount_amounts'))),
            'invoice_shipping_cost_taxes' => $this->each('invoice', fn (array $one): array => array_map(fn (int $place, array $tax): array => [
                'invoice_id' => $one['id'], 'id' => 'ta_'.self::name([$one['id'], 'shipping', $place]), 'amount' => $tax['amount'] ?? null, 'inclusive' => ($tax['tax_behavior'] ?? null) === 'inclusive' || ($tax['inclusive'] ?? null) === true,
                'taxable_amount' => $tax['taxable_amount'] ?? null, 'tax_rate' => Tree::get($tax, 'rate.id') ?? $tax['rate'] ?? Tree::get($tax, 'tax_rate_details.tax_rate'),
            ], array_keys(SigmaTables::maps($one, 'shipping_cost.taxes')), SigmaTables::maps($one, 'shipping_cost.taxes'))),
            'issuing_transaction_amount_details_tax' => $this->each('issuing.transaction', fn (array $one): array => self::parts($one, 'amount_details.tax', ['issuing_transaction_id' => $one['id']])),
            'purchase_details_receipts' => $this->each('issuing.transaction', fn (array $one): array => self::parts($one, 'purchase_details.receipt', ['issuing_transaction_id' => $one['id']])),
            'money_management_financial_addresses' => $this->each('v2.money_management.financial_address', fn (array $one): array => [[
                'bank_account_aba_account_number_last4' => self::last4(Tree::get($one, 'bank_account.aba.account_number')), 'bank_account_iban_iban_last4' => self::last4(Tree::get($one, 'bank_account.iban.iban')),
                'bank_account_sort_code_account_number_last4' => self::last4(Tree::get($one, 'bank_account.sort_code.account_number')), 'money_management_financial_account_id' => $one['financial_account'] ?? null,
            ] + $one]),
            'money_management_inbound_transfers_history' => $this->each('v2.money_management.inbound_transfer', fn (array $one): array => array_map(fn (array $entry): array => [
                'bank_debit_failure_reason' => Tree::get($entry, 'bank_debit_failed.failure_reason'), 'bank_debit_return_reason' => Tree::get($entry, 'bank_debit_returned.return_reason'), 'inbound_transfer_id' => $one['id'],
            ] + $entry, SigmaTables::maps($one, 'transfer_history'))),
            'money_management_transactions' => $this->each('v2.money_management.transaction', fn (array $one): array => [['flow_id' => Tree::get($one, 'flow.'.(is_string($type = Tree::get($one, 'flow.type')) ? $type : ''))] + $one]),
            'exchange_rate_daily_averages' => $this->ofEachDay(function (): array {
                $rows = [];
                foreach ($this->rates->inSmallestUnits() as $from => $rates) {
                    foreach ($rates as $to => $rate) {
                        $rows[] = ['sell_currency' => $from, 'buy_currency' => $to, 'exchange_rate' => $rate];
                    }
                }

                return $rows;
            }),
            'exchange_rates_from_usd' => $this->ofEachDay(fn (): array => [['sell_currency' => 'usd', 'buy_currency_exchange_rates' => json_encode($this->rates->inSmallestUnits()['usd'] ?? [], JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT)]]),
            'payment_attempt_records' => array_map(fn (array $one): array => $this->record($one) + ['is_latest_payment_attempt_record' => in_array($one['id'], array_column(($this->all)(PaymentRecords::RECORD), 'latest_payment_attempt_record'), true)], ($this->all)(PaymentRecords::ATTEMPT)),
            'payment_attempt_records_balance_transactions' => $this->balanceTransactions(),
            'payment_evaluations' => $this->each('radar.payment_evaluation', fn (array $one): array => [self::evaluation($one)]),
            'payment_records' => array_map($this->record(...), ($this->all)(PaymentRecords::RECORD)),
            'rule_decisions' => $this->decisions(),
            'subscription_schedule_pause_schedules' => $this->each('subscription_schedule', fn (array $one): array => array_map(fn (array $entry): array => self::pause($one['id'], $entry), SigmaTables::maps($one, 'pause_schedules'))),
            'payment_intents_with_attributed_sessions' => $this->sessions(),
            'payout_minimum_balance_settings' => $this->each('balance_settings', fn (array $one): array => array_map(fn (string $currency, mixed $amount): array => ['amount' => $amount, 'currency' => $currency], array_keys($all = Library::named(Tree::map($one, 'payments.payouts.minimum_balance_by_currency'))), $all)),
            'pending_update_subscription_items' => $this->each('subscription', fn (array $one): array => array_map(fn (array $item): array => ['subscription_id' => $one['id'], 'subscription' => $one['id']] + $item, SigmaTables::maps($one, 'pending_update.subscription_items'))),
            'subscription_schedule_phase_add_invoice_items' => $this->phases('add_invoice_items', fn (array $item): array => [$item + ['currency' => $this->currency($item['price'] ?? null)]]),
            'subscription_schedule_phase_add_invoice_items_metadata' => $this->phases('add_invoice_items', self::metadata(...)),
            'subscription_schedule_phase_configuration_items_metadata' => $this->phases('items', self::metadata(...)),
            'subscription_schedule_phases_metadata' => $this->phases(null, self::metadata(...)),
            default => null,
        };
    }

    /**
     * @param  Closure(array<string, mixed>): array<array-key, array<array-key, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function each(string $kind, Closure $rows): array
    {
        return array_map(Library::named(...), array_merge([], ...array_map(fn (array $one): array => array_values($rows($one)), ($this->all)($kind))));
    }

    /**
     * @param  array<string, mixed>  $of
     * @param  array<string, mixed>  $more
     * @return list<array<array-key, mixed>>
     */
    private static function parts(array $of, string $path, array $more): array
    {
        return array_map(fn (array $part): array => $more + $part, SigmaTables::maps($of, $path));
    }

    /**
     * What a phase of a schedule has, with the phase before it.
     *
     * @param  string|null  $list  Null for the phase itself.
     * @param  Closure(array<array-key, mixed>): list<array<array-key, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function phases(?string $list, Closure $rows): array
    {
        return $this->each('subscription_schedule', function (array $schedule) use ($list, $rows): array {
            $all = [];
            foreach (SigmaTables::maps($schedule, 'phases') as $place => $phase) {
                foreach ($list === null ? [$phase] : SigmaTables::maps($phase, $list) as $part) {
                    foreach ($rows($part) as $row) {
                        $all[] = ['schedule_id' => $schedule['id'], 'phase_id' => SigmaTables::phase($schedule, $place)] + $row;
                    }
                }
            }

            return $all;
        });
    }

    /**
     * @param  array<array-key, mixed>  $of
     * @return list<array<string, mixed>>
     */
    private static function metadata(array $of): array
    {
        $all = Library::named(Tree::map($of, 'metadata'));

        return array_map(fn (string $key, mixed $value): array => ['price' => $of['price'] ?? null, 'key' => $key, 'value' => $value], array_keys($all), array_values($all));
    }

    private function currency(mixed $price): mixed
    {
        return array_column(($this->all)('price'), 'currency', 'id')[is_string($price) ? $price : ''] ?? null;
    }

    /** @return list<array<string, mixed>> */
    private function lines(): array
    {
        $prices = array_column(($this->all)('price'), null, 'id');
        $products = array_column(($this->all)('product'), 'name', 'id');
        $rows = [];
        foreach (($this->all)('checkout.line') as $line) {
            $price = $prices[is_string($line['price_id']) ? $line['price_id'] : ''] ?? [];
            $unit = $price['unit_amount'] ?? null;
            $rows[] = [
                'checkout_line_item_id' => $line['id'], 'checkout_session_id' => $line['checkout_session_id'], 'created' => $line['created'], 'line_item_amount' => is_int($unit) && is_int($line['quantity']) ? $unit * $line['quantity'] : null,
                'price_currency' => $price['currency'] ?? null, 'price_id' => $line['price_id'], 'price_type' => $price['type'] ?? null, 'product_id' => $line['product_id'], 'product_name' => $products[is_string($line['product_id']) ? $line['product_id'] : ''] ?? null,
                'quantity' => $line['quantity'], 'recurring_interval' => Tree::get($price, 'recurring.interval'), 'unit_amount' => $unit,
            ];
        }

        return $rows;
    }

    /**
     * What was sold with a payment, when that is known. Stripe has no row for other payments.
     *
     * @return list<array<string, mixed>>
     */
    private function products(): array
    {
        $names = array_column(($this->all)('product'), 'name', 'id');
        $sold = [];
        $invoices = array_column(($this->all)('invoice'), null, 'id');
        foreach (($this->all)('invoice_payment') as $payment) {
            foreach (SigmaTables::maps($invoices[is_string($payment['invoice'] ?? null) ? $payment['invoice'] : ''] ?? [], 'lines.data') as $line) {
                $sold[self::text(Tree::get($payment, 'payment.payment_intent'))][] = self::text(Tree::get($line, 'pricing.price_details.product'));
            }
        }
        $payments = array_column(($this->all)('checkout.session'), 'payment_intent', 'id');
        foreach (($this->all)('checkout.line') as $line) {
            $sold[self::text($payments[self::text($line['checkout_session_id'])] ?? null)][] = self::text($line['product_id']);
        }
        $charges = array_column(($this->all)('charge'), 'payment_intent', 'id');
        $rows = [];
        foreach (($this->all)('balance_transaction') as $transaction) {
            $products = array_values(array_unique(array_filter($sold[self::text($charges[self::text($transaction['source'] ?? null)] ?? null)] ?? [])));
            if ($products !== [] && in_array($transaction['reporting_category'] ?? null, ['charge', 'charge_failure'], true)) {
                $rows[] = [
                    'balance_transaction_id' => $transaction['id'], 'product_ids' => implode(',', $products), 'reporting_category' => $transaction['reporting_category'], 'source_id' => $transaction['source'],
                    'product_names' => implode(',', array_unique(array_map(fn (string $id): string => self::text($names[$id] ?? null), $products))),
                ];
            }
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function sessions(): array
    {
        $sessions = array_column(($this->all)('checkout.session'), null, 'payment_intent');

        return $this->each('payment_intent', function (array $payment) use ($sessions): array {
            $session = $sessions[self::text($payment['id'])] ?? null;

            return [['payment_intent_id' => $payment['id'], 'created_at' => $payment['created']] + ($session === null ? [] : [
                'attributed_session' => $session['id'], 'attributed_session_source' => 'payment_intent', 'attributed_session_type' => 'checkout_session_id', 'checkout_session_mode' => $session['mode'],
                'user_facing_payment_category' => $session['mode'] === 'subscription' ? 'recurring' : 'one_time',
            ])];
        });
    }

    /**
     * What the customers of each month have paid in each month.
     *
     * @return list<array<string, mixed>>
     */
    private function cohorts(string $scope, bool $withRecords): array
    {
        $first = $sums = [];
        $charges = array_filter(($this->all)('charge'), fn (array $charge): bool => $charge['status'] === 'succeeded' && $charge['captured'] === true && isset($charge['customer']));
        if ($withRecords) { // Of money that did not go through Stripe.
            $charges = [...$charges, ...array_map(fn (array $one): array => [
                'customer' => Tree::get($one, 'customer_details.customer'), 'created' => $one['_initiated'] ?? $one['created'], 'currency' => Tree::get($one, 'amount_guaranteed.currency'), 'amount_captured' => Tree::get($one, 'amount_guaranteed.value'),
            ], array_filter(($this->all)(PaymentRecords::RECORD), fn (array $one): bool => $one['reported_by'] === 'self' && Tree::get($one, 'customer_details.customer') !== null && Tree::get($one, 'amount_guaranteed.value') !== 0))];
        }
        usort($charges, fn (array $one, array $other): int => $one['created'] <=> $other['created']);
        foreach ($charges as $charge) {
            $month = gmdate('Y-m', is_int($charge['created']) ? $charge['created'] : 0);
            $begun = $first[self::text($charge['customer'])] ??= $month;
            $amount = $charge['amount_captured'] ?? 0;
            $sums["{$begun} {$month} ".self::text($charge['currency'])] = ($sums["{$begun} {$month} ".self::text($charge['currency'])] ?? 0) + (is_int($amount) ? $amount : 0);
        }
        $rows = [];
        foreach ($sums as $key => $sum) {
            [$begun, $month, $currency] = explode(' ', $key);
            $rows[] = [
                'activity_month' => "{$month}-01 00:00:00.000", 'cohort_month' => "{$begun}-01 00:00:00.000", 'currency' => $currency, 'gross_volume' => $sum, 'payment_record_scope' => $scope,
                'elapsed_month' => 12 * ((int) substr($month, 0, 4) - (int) substr($begun, 0, 4)) + (int) substr($month, 5) - (int) substr($begun, 5),
            ];
        }

        return $rows;
    }

    /**
     * A payment record or one of its attempts. An amount of nothing is empty.
     *
     * @param  array<string, mixed>  $one
     * @return array<string, mixed>
     */
    private function record(array $one): array
    {
        $payments = array_column(($this->all)('payment_intent'), null, 'id');
        $charges = array_column(($this->all)('charge'), null, 'id');
        $payment = $payments[self::text($one['_payment'] ?? null)] ?? null;
        $charge = $charges[self::text($one['_charge'] ?? null)] ?? null;
        $last = $one['_occurred'] ?? $one['_at'] ?? $one['_initiated'] ?? $one['created'];
        foreach ($charge === null ? [] : ($this->all)('refund') as $refund) {
            $last = $refund['charge'] === $one['_charge'] ? max($last, $refund['created']) : $last;
        }
        $row = [
            'payment_record_id' => $one['payment_record'] ?? null,
            'initiated_at' => $one['_initiated'] ?? $one['created'],
            'latest_occurred_at' => $last,
            'updated' => $one['_updated'] ?? $last,
            'capture_method' => $payment['capture_method'] ?? null,
            'setup_future_usage' => $payment['setup_future_usage'] ?? null,
            'customer_details_id' => Tree::get($one, 'customer_details.customer'),
            'payment_method_details_shared_payment_granted_token' => $one['_token'] ?? null,
            'payment_method_details_billing' => Tree::get($one, 'payment_method_details.billing_details'),
            'shipping' => $one['shipping_details'] ?? null,
            'processor' => ($one['processor_details'] ?? null),
            'processor_stripe_charge' => $one['_charge'] ?? null,
        ];
        if (is_array(Tree::get($one, 'payment_method_details.card'))) {
            $row['payment_method_details_card_moto'] = false;
        }
        foreach (['amount', 'amount_authorized', 'amount_canceled', 'amount_failed', 'amount_guaranteed', 'amount_refunded', 'amount_requested'] as $name) {
            $one[$name] = Tree::get($one, "{$name}.value") === 0 ? null : $one[$name];
        }

        return $row + $one;
    }

    /** @return list<array<string, mixed>> Only of the payment itself, not of its refunds. */
    private function balanceTransactions(): array
    {
        $of = array_column(($this->all)('charge'), 'balance_transaction', 'id');
        $rows = [];
        foreach (($this->all)(PaymentRecords::ATTEMPT) as $one) {
            $transaction = $of[self::text($one['_charge'] ?? null)] ?? null;
            if ($transaction !== null) {
                $rows[] = ['payment_attempt_record_id' => $one['id'], 'balance_transaction_id' => $transaction];
            }
        }

        return $rows;
    }

    /**
     * The payments that a rule of Radar decided about. Stripe leaves out which payment intent it was when there is a charge.
     *
     * @return list<array<string, mixed>>
     */
    private function decisions(): array
    {
        $rules = array_column(($this->all)('radar.rule'), 'action', 'id');

        return $this->each('charge', fn (array $one): array => is_string($rule = Tree::get($one, 'outcome.rule')) ? [[
            'id' => 'srd_'.substr(self::text($one['id']), 3), 'created' => $one['created'], 'rule_id' => $rule, 'charge_id' => $one['id'], 'action' => $rules[$rule] ?? null,
            'rule_override_by_allow_rule' => ($rules[$rule] ?? null) === 'allow' && Tree::get($one, 'outcome.reason') === 'rule',
        ]] : []);
    }

    /**
     * @param  array<string, mixed>  $one
     * @return array<string, mixed>
     */
    private static function evaluation(array $one): array
    {
        $row = [
            'id' => $one['id'], 'created' => $one['created_at'] ?? null, 'recommended_action' => $one['recommended_action'] ?? null, 'amount' => Tree::get($one, 'payment_details.amount'), 'currency' => Tree::get($one, 'payment_details.currency'),
            'payment_method_id' => Tree::get($one, 'payment_details.payment_method_details.payment_method'), 'customer_email' => Tree::get($one, 'customer_details.email'), 'billing_email' => Tree::get($one, 'payment_details.payment_method_details.billing_details.email'),
        ];
        foreach (['fraudulent_payment', 'fraudulent_dispute', 'early_fraud_warning'] as $signal) {
            $row["{$signal}_score"] = Tree::get($one, "signals.{$signal}.score");
            $row["{$signal}_risk_level"] = Tree::get($one, "signals.{$signal}.risk_level");
        }

        return $row;
    }

    /**
     * @param  array<array-key, mixed>  $entry
     * @return array<string, mixed>
     */
    private static function pause(mixed $schedule, array $entry): array
    {
        $row = ['schedule_id' => $schedule, 'key' => $entry['key'] ?? null, 'pause_at' => Tree::get($entry, 'pause.pause_at'), 'resume_at' => Tree::get($entry, 'resume.resume_at')];
        foreach (['pause', 'resume'] as $part) {
            $row["{$part}_status"] = Tree::get($entry, "{$part}.status.type");
            $row["{$part}_error_code"] = Tree::get($entry, "{$part}.status.error.code");
        }
        foreach (['billing_cycle_anchor', 'payment_behavior', 'proration_behavior'] as $setting) {
            $row["resume_{$setting}"] = Tree::get($entry, "resume.settings.{$setting}");
        }

        return $row + [
            'pause_invoicing_behavior' => Tree::get($entry, 'pause.settings.invoicing_behavior'), 'pause_outstanding_usage_through' => Tree::get($entry, 'pause.settings.bill_for.outstanding_usage_through.type'),
            'pause_unused_time_from' => Tree::get($entry, 'pause.settings.bill_for.unused_time_from.type'),
        ];
    }

    /**
     * The same on every day since the first payment, because the rates of a test do not move. Stripe has them up to yesterday.
     *
     * @param  Closure(): list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function ofEachDay(Closure $rows): array
    {
        $today = intdiv(Clock::now(), 86400);
        $times = array_filter(array_column(($this->all)('charge'), 'created'), is_int(...));
        $all = [];
        foreach (range(min($today - 1, intdiv(min([Clock::now(), ...$times]), 86400)), $today) as $day) {
            foreach ($rows() as $row) {
                $all[] = ['date' => $day * 86400] + $row;
            }
        }

        return $all;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function upper(mixed $value): ?string
    {
        return is_string($value) ? strtoupper($value) : null;
    }

    private static function last4(mixed $number): ?string
    {
        return is_string($number) && $number !== '' ? substr($number, -4) : null;
    }

    private static function name(mixed $of): string
    {
        return substr(md5(json_encode($of, JSON_THROW_ON_ERROR)), 0, 24);
    }
}
