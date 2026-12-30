<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The tables of Sigma about tax: a transaction, its lines, and what each place gets of them.
 *
 * Stripe's own SQL for its tax reports reads them, and gives here what those reports of the fake give.
 *
 * @internal
 *
 * @link https://docs.stripe.com/tax/reports
 */
final readonly class SigmaTax
{
    private const ADDRESS = ['city', 'country', 'line1', 'line2', 'postal_code', 'state'];

    public function __construct(private TaxEntries $entries, private ?string $account) {}

    /** @return list<array<string, mixed>> */
    public function rows(string $table): array
    {
        $rows = [];
        foreach ($this->entries->of([$this->account], 0, PHP_INT_MAX) as $entry) {
            $isShipping = ($entry['_isShipping'] ?? false) === true;
            $id = $entry['tax_transaction_id'];
            $line = $entry['_line'] ?? 'tax_li_'.substr(md5(json_encode([$id, $entry['line_item_id'], $isShipping], JSON_THROW_ON_ERROR)), 0, 24);
            $isExternal = $entry['type'] === 'external';
            foreach (match ($table) {
                'tax_transactions' => [[$id, [
                    ...self::address('customer_details_address', 'destination_resolved_address', $entry),
                    'created' => $entry['effective_at'], 'customer_details_taxability_override' => $entry['customer_taxability_override'], 'customer_id' => $entry['customer_id'], 'id' => $id, 'posted_at' => $entry['transaction_date'], 'provider' => $entry['provider'],
                    'reference' => $isExternal ? $entry['id'] : null, 'reversal_original_tax_transaction_id' => $entry['reversal_original_tax_transaction_id'] ?? null, 'source_id' => $isExternal ? null : $entry['id'], 'source_type' => $entry['type'],
                    'tax_date' => $entry['tax_date'], 'type' => $entry['_type'],
                ]]],
                'tax_transaction_customer_tax_ids' => ($entry['customer_tax_id'] ?? null) === null ? [] : [[$id, ['country' => $entry['_taxIdCountry'] ?? null, 'tax_transaction_id' => $id, 'type' => $entry['_taxIdType'] ?? null, 'value' => $entry['customer_tax_id']]]],
                'tax_transactions_metadata' => array_map(fn (string $key, mixed $value): array => [[$id, $key], ['key' => $key, 'tax_transaction_id' => $id, 'value' => $value]], array_keys($of = Library::named(is_array($entry['_tax_transaction_metadata'] ?? null) ? $entry['_tax_transaction_metadata'] : [])), $of),
                'tax_transaction_line_items_metadata' => array_map(fn (string $key, mixed $value): array => [[$line, $key], ['key' => $key, 'tax_transaction_line_item_id' => $line, 'value' => $value]], array_keys($of = Library::named(is_array($entry['_lineMetadata'] ?? null) ? $entry['_lineMetadata'] : [])), $of),
                'tax_transaction_line_items', 'tax_transaction_shipping_costs' => $isShipping !== ($table === 'tax_transaction_shipping_costs') ? [] : [[$line, [
                    ...self::address('determined_origin_address', 'origin_resolved_address', $entry), ...self::address('determined_destination_address', 'destination_resolved_address', $entry),
                    'amount' => $entry['subtotal'], 'amount_tax' => $entry['tax_amount'], 'currency' => $entry['currency'], 'id' => $line, 'product_id' => $entry['product_id'] ?? null, 'quantity_decimal' => $entry['quantity_decimal'] ?? null,
                    'reference' => $isExternal ? $entry['line_item_id'] : null, 'shipping_rate_id' => $isShipping ? $entry['line_item_id'] : null, 'source_line_item_id' => $isExternal ? null : $entry['line_item_id'],
                    'tax_behavior' => $entry['tax_behavior'], 'tax_code' => $entry['tax_code'], 'tax_transaction_id' => $id,
                ]]],
                default => [[count($rows), [
                    'amount_non_taxable' => $entry['non_taxable_amount'], 'amount_tax' => $entry['tax_amount'], 'amount_taxable' => $entry['taxable_amount'], 'currency' => $entry['currency'], 'determination_method' => $entry['determination_method'],
                    'filing_amount_non_taxable' => $entry['filing_non_taxable_amount'], 'filing_amount_tax' => $entry['filing_tax_amount'], 'filing_amount_taxable' => $entry['filing_taxable_amount'], 'filing_currency' => $entry['filing_currency'], 'filing_exchange_rate' => $entry['filing_exchange_rate'],
                    'jurisdiction_country' => $entry['country_code'], 'jurisdiction_level' => $entry['jurisdiction_level'], 'jurisdiction_name' => $entry['jurisdiction_name'], 'jurisdiction_state' => $entry['state_code'] ?? null, 'tax_rate_percentage' => is_numeric($entry['tax_rate']) ? 100 * (float) $entry['tax_rate'] : null,
                    'tax_transaction_id' => $id, 'tax_transaction_item_id' => $line, 'tax_transaction_item_type' => $isShipping ? 'tax_transaction_shipping_cost' : 'tax_transaction_line_item',
                    'tax_type' => $entry['tax_type'], 'tax_type_display_name' => $entry['tax_name'], 'taxability' => $entry['taxability'] === 'taxable' ? 'taxable' : 'nontaxable', 'taxability_reason' => $entry['taxability_reason'],
                ]]],
            } as [$key, $row]) {
                $key = json_encode($key, JSON_THROW_ON_ERROR);
                if (isset($rows[$key]['amount_tax'], $row['amount_tax']) && is_int($rows[$key]['amount_tax']) && is_int($row['amount_tax'])) { // A line with taxes of more than one place.
                    $row['amount_tax'] += $rows[$key]['amount_tax'];
                }
                $rows[$key] = $row;
            }
        }

        return array_values($rows);
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private static function address(string $as, string $from, array $entry): array
    {
        $columns = [];
        foreach (self::ADDRESS as $part) {
            $columns["{$as}_{$part}"] = $entry["{$from}_{$part}"] ?? '';
        }

        return $columns;
    }
}
