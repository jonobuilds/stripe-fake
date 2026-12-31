<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use DateTimeImmutable;
use DateTimeZone;

/**
 * What is in a financial report, worked out from what happened in the test.
 *
 * The rows, their order and the file, byte for byte, were compared with reports of Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/reports/report-types
 */
final readonly class ReportContents
{
    /** The order of the categories in a summary. Others come after them. */
    private const ORDER = [
        'charge', 'charge_failure', 'refund', 'refund_failure', 'partial_capture_reversal', 'dispute', 'dispute_reversal', 'transfer', 'transfer_reversal',
        'platform_earning', 'platform_earning_refund', 'connect_reserved_funds', 'connect_collection_transfer', 'fee', 'network_cost', 'tax', 'contribution', 'other_adjustment',
        'topup', 'topup_reversal', 'payout', 'payout_reversal', 'climate_order_purchase', 'climate_order_refund',
    ];

    /** The currencies with a thousand of the smallest unit in one. */
    private const THREE_PLACES = ['bhd', 'jod', 'kwd', 'omr', 'tnd'];

    private const PAYOUTS = ['payout', 'payout_reversal'];

    /** Columns with an amount, and what those of the tax reports have in their name. */
    private const MONEY = '/^(customer_facing_amount|fee|fee_net_of_withheld_tax|gross|net|withheld_tax|subtotal|(filing_)?(\w+_amount|total(_\w+)?|tax_payable))$/';

    private const TIMES = ['automatic_payout_effective_at', 'available_on', 'charge_created', 'created', 'effective_at', 'payout_reversed_at', 'tax_date', 'transaction_date', 'transaction_date_end', 'transaction_date_start'];

    private const BALANCES = 'balance.summary';

    /** The kinds of report that the fake can fill, with the name of each before its version. */
    private const FAMILIES = [
        self::BALANCES, 'balance_change_from_activity.itemized', 'balance_change_from_activity.summary', 'ending_balance_reconciliation.itemized', 'ending_balance_reconciliation.summary',
        'failed_payouts.itemized', 'failed_payouts.summary', 'payout_reconciliation.by_id.itemized', 'payout_reconciliation.by_id.summary', 'payout_reconciliation.itemized',
        'payout_reconciliation.summary', 'payouts.itemized', 'payouts.summary',
    ];

    private const TAXES = ['tax.filing.itemized', 'tax.itemized_export', 'tax.summarized_export', 'tax.transactions.itemized'];

    public function __construct(private Library $library, private TaxEntries $taxes) {}

    /**
     * The CSV of a report run. It has no rows when the fake does not know what Stripe puts in reports of its type.
     */
    public function of(Record $run): string
    {
        $type = (string) $run->text('report_type');
        $name = substr($type, 0, (int) strrpos($type, '.'));
        $isConnected = str_starts_with($name, 'connected_account_');
        $family = $isConnected ? substr($name, strlen('connected_account_')) : $name;
        $asked = $run->map('parameters');
        $accounts = $isConnected ? $this->connected($asked) : [$run->account];
        $rows = match (true) {
            in_array($family, self::TAXES, true) => $this->taxes($family, $accounts, $asked),
            in_array($family, self::FAMILIES, true) => $this->rows($family, new ReportRows($this->library, $accounts), $asked, str_ends_with($type, '.1')),
            default => [],
        };
        $columns = array_values(array_filter(is_array($asked['columns'] ?? null) && $asked['columns'] !== [] ? $asked['columns'] : ReportTypes::ALL[$type][2], is_string(...)));

        return self::write($columns, $rows, is_string($asked['timezone'] ?? null) ? $asked['timezone'] : 'Etc/UTC');
    }

    /**
     * @param  array<array-key, mixed>  $asked
     * @return list<string>
     */
    private function connected(array $asked): array
    {
        return is_string($asked['connected_account'] ?? null) ? [$asked['connected_account']] : array_keys($this->library->everywhere('account'));
    }

    /**
     * @param  array<array-key, mixed>  $asked
     * @return list<array<string, mixed>>
     */
    private function rows(string $family, ReportRows $data, array $asked, bool $isFirst): array
    {
        $from = is_int($asked['interval_start'] ?? null) ? $asked['interval_start'] : 0;
        $until = is_int($asked['interval_end'] ?? null) ? $asked['interval_end'] : PHP_INT_MAX;
        $all = array_filter($data->transactions(), fn (Record $one): bool => ! isset($asked['currency']) || $one->text('currency') === $asked['currency']);
        if ($family === self::BALANCES) {
            return $this->balances($data, $all, $from, $until, $isFirst, is_string($asked['timezone'] ?? null) ? $asked['timezone'] : 'Etc/UTC');
        }
        $isIn = fn (?int $time): bool => $time !== null && $time >= $from && $time < $until;
        $isPayout = fn (Record $one): bool => in_array($one->text('reporting_category'), self::PAYOUTS, true);
        // The transaction of an automatic payout names that payout too, and is not a part of it.
        $isPart = fn (Record $one): bool => $one->text('payout') !== null && $one->text('source') !== $one->text('payout');
        $what = substr($family, 0, (int) strrpos($family, '.'));
        $chosen = array_filter($all, fn (Record $one): bool => match ($what) {
            'balance_change_from_activity' => ! $isPayout($one) && $isIn($one->created),
            'payouts' => $isPayout($one) && $isIn($data->effectiveAt($one)),
            'ending_balance_reconciliation' => $data->effectiveAt($one) < $until && ($one->text('payout') === null || $data->paidOutAt($one) >= $until),
            'payout_reconciliation.by_id' => $isPart($one) && $one->text('payout') === ($asked['payout'] ?? null),
            'failed_payouts' => $isPart($one) && $isIn($data->paidOutAt($one)) && $this->reversal($data, $one->text('payout')) !== null,
            default => $isPart($one) && $isIn($data->paidOutAt($one)) && $this->reversal($data, $one->text('payout')) === null, // The SQL that Stripe shows of this report leaves out what came back.
        });
        if (str_ends_with($family, '.summary')) {
            return $this->summary($chosen, $what === 'payouts');
        }
        if (is_string($asked['reporting_category'] ?? null)) {
            $chosen = array_filter($chosen, fn (Record $one): bool => $one->text('reporting_category') === $asked['reporting_category']);
        }
        if ($what === 'payouts') {
            return $this->payouts($data, $chosen);
        }
        $rows = array_map(fn (Record $one): array => $data->about($one) + ['retried_payout_id' => $what === 'failed_payouts' ? $this->reversal($data, $one->text('payout'))?->text('payout') : null], array_values($chosen));
        if (str_contains($what, 'payout')) {
            usort($rows, fn (array $one, array $other): int => [$one['automatic_payout_effective_at'], $one['automatic_payout_id'], $one['created'], $one['balance_transaction_id']] <=> [$other['automatic_payout_effective_at'], $other['automatic_payout_id'], $other['created'], $other['balance_transaction_id']]);
        }

        return $rows;
    }

    /**
     * @param  list<string|null>  $accounts
     * @param  array<array-key, mixed>  $asked
     * @return list<array<string, mixed>>
     */
    private function taxes(string $family, array $accounts, array $asked): array
    {
        $entries = $this->taxes->of($accounts, is_int($asked['interval_start'] ?? null) ? $asked['interval_start'] : 0, is_int($asked['interval_end'] ?? null) ? $asked['interval_end'] : PHP_INT_MAX);
        $entries = array_values(array_filter($entries, fn (array $entry): bool => ! isset($asked['currency']) || $entry['currency'] === $asked['currency']));

        return match ($family) {
            'tax.filing.itemized' => TaxEntries::summary($entries, true),
            'tax.summarized_export' => TaxEntries::summary($entries, false),
            // The two kinds of report write this differently, by their documentation.
            'tax.itemized_export' => array_map(fn (array $entry): array => [...$entry, 'taxability' => $entry['taxability'] === 'taxable' ? 'taxable' : 'nontaxable', 'transaction_type' => $entry['_type']], $entries),
            default => $entries,
        };
    }

    /** What brought the money of a payout back that failed or was canceled. */
    private function reversal(ReportRows $data, ?string $payout): ?Record
    {
        foreach ($data->transactions() as $one) {
            if ($one->text('source') === $payout && $one->text('reporting_category') === 'payout_reversal') {
                return $one;
            }
        }

        return null;
    }

    /**
     * @param  array<Record>  $chosen
     * @return list<array<string, mixed>>
     */
    private function payouts(ReportRows $data, array $chosen): array
    {
        $rows = [];
        foreach ($chosen as $one) {
            $id = (string) $one->text('source');
            $isReversal = $one->text('reporting_category') === 'payout_reversal';
            $payout = $isReversal ? [] : $data->find('payout', $id, $one->account);
            $status = $payout['status'] ?? null;
            $rows[] = [
                'balance_transaction_id' => $one->id,
                'connected_account' => $one->account,
                'currency' => $one->text('currency'),
                'description' => $one->text('description'),
                'effective_at' => $data->effectiveAt($one),
                'fee' => -$one->number('fee'),
                'gross' => -$one->number('amount'),
                'net' => -$one->number('net'),
                'payout_description' => $payout['description'] ?? null,
                'payout_destination_id' => $payout['destination'] ?? null,
                'payout_expected_arrival_date' => is_int($payout['arrival_date'] ?? null) ? gmdate('Y-m-d H:i:s', $payout['arrival_date']) : null,
                'payout_id' => $id,
                'payout_reversed_at' => in_array($status, ['canceled', 'failed'], true) ? $this->reversal($data, $id)?->created : null,
                'payout_status' => $status,
                'payout_type' => $payout['type'] ?? null,
                'reporting_category' => $one->text('reporting_category'),
                'trace_id' => Tree::map($payout, 'trace_id')['value'] ?? null,
                'trace_id_status' => Tree::map($payout, 'trace_id')['status'] ?? null,
            ];
        }
        usort($rows, fn (array $one, array $other): int => [$one['effective_at'], $one['payout_id']] <=> [$other['effective_at'], $other['payout_id']]);

        return $rows;
    }

    /**
     * One row for each category and currency, and one with the total.
     *
     * @param  array<Record>  $chosen
     * @param  bool  $isOut  Whether what leaves the balance is more than zero, as in a summary of payouts.
     * @return list<array<string, mixed>>
     */
    private function summary(array $chosen, bool $isOut): array
    {
        $sums = [];
        foreach ($chosen as $one) {
            $sign = $isOut ? -1 : 1;
            foreach ([(string) $one->text('reporting_category'), 'total'] as $category) {
                $key = "{$category} {$one->text('currency')}";
                [$count, $gross, $fee, $net] = $sums[$key]['sums'] ?? [0, 0, 0, 0];
                $sums[$key] = ['reporting_category' => $category, 'currency' => (string) $one->text('currency'), 'sums' => [
                    $count + 1, $gross + $sign * $one->number('amount'), $fee - $sign * $one->number('fee'), $net + $sign * $one->number('net'),
                ]];
            }
        }
        $rank = function (string $category): int {
            $known = array_search($category, self::ORDER, true);

            return $known === false ? ($category === 'total' ? PHP_INT_MAX - 1 : PHP_INT_MAX) : $known;
        };
        usort($sums, fn (array $one, array $other): int => [$rank($one['reporting_category']), $one['currency']] <=> [$rank($other['reporting_category']), $other['currency']]);

        return array_map(fn (array $one): array => [
            ...$one, 'count' => $one['sums'][0], 'gross' => self::decimal($one['sums'][1], $one['currency']), 'fee' => self::decimal($one['sums'][2], $one['currency']), 'net' => self::decimal($one['sums'][3], $one['currency']),
        ], $sums);
    }

    /**
     * @param  array<Record>  $all
     * @return list<array<string, mixed>>
     */
    private function balances(ReportRows $data, array $all, int $from, int $until, bool $isFirst, string $zone): array
    {
        $sums = [];
        foreach ($all as $one) {
            $currency = (string) $one->text('currency');
            $at = $data->effectiveAt($one);
            foreach (['starting' => $from, 'ending' => $until] as $end => $moment) {
                if ($at < $moment) {
                    $sums["{$end}_balance"][$currency] = ($sums["{$end}_balance"][$currency] ?? 0) + $one->number('net');
                    $part = "{$end}_balance_".($one->number('available_on') < $moment ? 'available' : 'pending');
                    $sums["{$end}_balance_available"][$currency] ??= 0;
                    $sums[$part][$currency] = ($sums[$part][$currency] ?? 0) + $one->number('net');
                }
            }
            if ($at < $from || $at >= $until) {
                continue;
            }
            $category = (string) $one->text('reporting_category');
            $of = in_array($category, self::PAYOUTS, true) ? 'payouts' : 'activity';
            $isFee = in_array($category, ['fee', 'network_cost', 'stripe_balance_payment_debit'], true);
            foreach (["{$of}_gross" => $isFee ? null : $one->number('amount'), "{$of}_fee" => $isFee ? $one->number('net') : -$one->number('fee'), $of => $one->number('net')] as $name => $amount) {
                if ($amount !== null) {
                    $sums[$name][$currency] = ($sums[$name][$currency] ?? 0) + $amount;
                }
            }
        }
        $day = fn (int $time): string => self::time($time, $zone, 'Y-m-d');
        $rows = [];
        foreach ([
            'starting_balance' => "Starting balance ({$day($from)})", 'starting_balance_available' => "Available balance ({$day($from)})", 'starting_balance_pending' => "Pending balance ({$day($from)})",
            'activity_gross' => 'Account activity before fees', 'activity_fee' => 'Less fees', 'activity' => 'Activity',
            'payouts_gross' => 'Payouts to bank', 'payouts_fee' => 'Payout fees', 'payouts' => 'Total payouts',
            'ending_balance' => "Ending balance ({$day($until - 1)})", 'ending_balance_available' => "Available balance ({$day($until - 1)})", 'ending_balance_pending' => "Pending balance ({$day($until - 1)})",
        ] as $category => $description) {
            if ($isFirst && preg_match('/_(available|pending)$/', $category) === 1) {
                continue; // The first version does not have these.
            }
            $of = $sums[$category] ?? ['' => 0];
            ksort($of);
            foreach ($of as $currency => $amount) {
                $rows[] = ['category' => $category, 'description' => $description, 'net_amount' => self::decimal($amount, $currency), 'currency' => $currency === '' ? null : $currency];
            }
        }

        return $rows;
    }

    /**
     * @param  list<string>  $columns
     * @param  list<array<string, mixed>>  $rows
     */
    private static function write(array $columns, array $rows, string $zone): string
    {
        $csv = self::line($columns);
        foreach ($rows as $row) {
            $csv .= self::line(array_map(fn (string $column): ?string => self::cell($row, $column, $zone), $columns));
        }

        return $csv;
    }

    /** @param  array<string, mixed>  $row */
    private static function cell(array $row, string $column, string $zone): ?string
    {
        if (preg_match('/^(credit_note|invoice|payment|refund|tax_transaction|transfer)_metadata\[(.*)]$/s', $column, $match) === 1) {
            $value = Tree::map($row, "_{$match[1]}_metadata")[$match[2]] ?? null;
        } elseif (str_ends_with($column, '_utc') && in_array($name = substr($column, 0, -4), self::TIMES, true)) {
            return is_int($row[$name] ?? null) ? self::time($row[$name], 'Etc/UTC', isset($row['tax_date']) ? 'Y-m-d H:i' : 'Y-m-d H:i:s') : null; // Checked in Stripe test mode on 2026-12-30.
        } else {
            $value = $row[$column] ?? null;
        }

        return match (true) {
            is_int($value) && in_array($column, self::TIMES, true) => self::time($value, $zone, 'Y-m-d H:i:s'),
            is_int($value) && preg_match(self::MONEY, $column) === 1 => self::money($value, is_string($currency = (str_starts_with($column, 'filing_') ? $row['filing_currency'] ?? null : null) ?? $row['currency'] ?? $row['transaction_currency'] ?? null) ? $currency : ''),
            is_bool($value) => $value ? 'true' : 'false',
            default => is_scalar($value) ? (string) $value : null,
        };
    }

    private static function places(string $currency): int
    {
        return in_array(strtolower($currency), self::THREE_PLACES, true) ? 3 : ChargeLimits::places(strtolower($currency));
    }

    public static function money(int $amount, string $currency): string
    {
        $places = self::places($currency);

        return number_format($amount / 10 ** $places, $places, '.', '');
    }

    /** An amount in a summary, which has two decimals in every currency. Checked in Stripe test mode on 2026-12-30. */
    public static function decimal(int $amount, string $currency): string
    {
        return number_format($amount / 10 ** self::places($currency), 2, '.', '');
    }

    /** @param  list<string|null>  $cells */
    public static function line(array $cells): string
    {
        return implode(',', array_map(fn (?string $cell): string => $cell === null ? '' : '"'.str_replace('"', '""', $cell).'"', $cells))."\n";
    }

    public static function time(int $time, string $zone, string $format): string
    {
        return (new DateTimeImmutable("@{$time}"))->setTimezone(new DateTimeZone($zone))->format($format);
    }
}
