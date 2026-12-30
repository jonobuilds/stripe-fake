<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Every tax that Stripe worked out, line by line, as its tax reports show it.
 *
 * A bill is recorded once it is finalized, a Checkout Session once it is paid, and a credit note or a void bill takes back what was recorded.
 * Checked in reports of Stripe test mode on 2026-12-30, with VAT of the United Kingdom.
 *
 * @internal
 *
 * @link https://docs.stripe.com/tax/reports
 *
 * @phpstan-import-type Part from Jurisdictions
 */
final readonly class TaxEntries
{
    private const ADDRESS = ['city', 'country', 'line1', 'line2', 'postal_code', 'state'];

    /** How a report calls a tax. Checked in Stripe test mode on 2026-12-30 for vat only. */
    private const NAMES = ['vat' => 'Value added tax (VAT)'];

    private const SHIPPING_CODE = 'txcd_92010001';

    /** What the summaries leave out, as the SQL has it that Stripe shows of them. */
    private const NOT_FILED = ['excluded_territory', 'jurisdiction_unsupported', 'not_collecting', 'not_subject_to_tax', 'not_supported', 'product_not_supported', 'seller_not_registered'];

    public function __construct(private Library $library, private ExchangeRates $exchangeRates) {}

    /**
     * Newest first. Times are Unix timestamps and amounts are in the smallest unit.
     *
     * @param  list<string|null>  $accounts
     * @return list<array<string, mixed>>
     */
    public function of(array $accounts, int $from, int $until): array
    {
        $rows = [];
        foreach ($accounts as $account) {
            $rows = [...$rows, ...$this->ofInvoices($account), ...$this->ofCreditNotes($account), ...$this->ofSessions($account), ...$this->ofTransactions($account)];
        }
        $rows = array_values(array_filter($rows, fn (array $row): bool => $row['transaction_date'] >= $from && $row['transaction_date'] < $until));
        usort($rows, fn (array $one, array $other): int => [$other['transaction_date'], $one['id'], $one['line_item_id']] <=> [$one['transaction_date'], $other['id'], $other['line_item_id']]);

        return $rows;
    }

    /**
     * What to file, for each place, rate and currency.
     *
     * @param  list<array<string, mixed>>  $entries
     * @param  bool  $isNet  Whether a void bill counts as less sales, and not as a refund.
     * @return list<array<string, mixed>>
     */
    public static function summary(array $entries, bool $isNet): array
    {
        $groups = [];
        foreach ($entries as $entry) {
            if (in_array($entry['taxability_reason'], self::NOT_FILED, true)) {
                continue;
            }
            $of = ['country_code' => $entry['country_code'], 'state_code' => $entry['_state'], 'jurisdiction_level' => $entry['jurisdiction_level'], 'jurisdiction_name' => $entry['jurisdiction_name'], 'tax_rate' => $entry['tax_rate'], 'transaction_currency' => $entry['currency'], 'filing_currency' => $entry['filing_currency']];
            $key = implode('|', array_map(fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $of));
            $groups[$key] ??= ['of' => $of, 'rows' => []];
            $groups[$key]['rows'][] = $entry;
        }
        $rows = [];
        foreach ($groups as ['of' => $of, 'rows' => $group]) {
            $isSale = fn (array $entry): bool => $entry['transaction_type'] === 'sale' || ($isNet && $entry['type'] !== 'credit_note' && $entry['transaction_type'] === 'void');
            $sales = array_filter($group, $isSale);
            $refunds = array_filter($group, fn (array $entry): bool => ! $isSale($entry));
            $sum = fn (array $entries, string $name): int => array_sum(array_filter(array_column($entries, $name), is_int(...)));
            $times = array_filter(array_column($group, 'transaction_date'), is_int(...));
            $row = [
                ...$of,
                'transaction_date_start' => $times === [] ? 0 : min($times), 'transaction_date_end' => $times === [] ? 0 : max($times), 'total' => $sum($sales, 'total'),
            ];
            foreach (['', 'filing_'] as $in) {
                $row = [
                    ...$row,
                    "{$in}total_sales" => $sum($sales, "{$in}taxable_amount") + $sum($sales, "{$in}non_taxable_amount"),
                    "{$in}total_taxable_sales" => $sum($sales, "{$in}taxable_amount"),
                    "{$in}total_nontaxable_sales" => $sum($sales, "{$in}non_taxable_amount"),
                    "{$in}total_tax_collected" => $sum($sales, "{$in}tax_amount"),
                    "{$in}total_sales_refunded" => $refunded = $sum($refunds, "{$in}taxable_amount") + $sum($refunds, "{$in}non_taxable_amount"),
                    "{$in}total_refunds" => $refunded, // Its name in an earlier version.
                    "{$in}total_tax_refunded" => $sum($refunds, "{$in}tax_amount"),
                    "{$in}total_taxable_refunded" => $taxable = $sum($refunds, "{$in}taxable_amount"),
                    "{$in}total_taxable_refunds" => $taxable,
                ];
            }
            $rows[] = Library::named([...$row, 'filing_tax_payable' => $sum($group, 'filing_tax_amount')]);
        }
        usort($rows, fn (array $one, array $other): int => [$one['country_code'], $one['state_code'], $one['jurisdiction_name'], $other['tax_rate'], $one['transaction_currency']] <=> [$other['country_code'], $other['state_code'], $other['jurisdiction_name'], $one['tax_rate'], $other['transaction_currency']]);

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function ofInvoices(?string $account): array
    {
        $rows = [];
        foreach ($this->library->all('invoice', $account) as $invoice) {
            $invoice = Library::plain($invoice);
            $at = Tree::get($invoice, 'status_transitions.finalized_at');
            if (! is_int($at) || Tree::get($invoice, 'automatic_tax.enabled') !== true) {
                continue;
            }
            $sold = $this->lines($invoice, Tree::map($invoice, 'lines.data'), $account, [
                ...$this->common($invoice, $account, 'invoice', self::id($invoice), $at),
                ...$this->ofInvoice($invoice, $account),
            ]);
            $voided = Tree::get($invoice, 'status_transitions.voided_at');
            $rows = [...$rows, ...$sold, ...(is_int($voided) ? $this->back($sold, $voided) : [])];
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function ofCreditNotes(?string $account): array
    {
        $rows = [];
        foreach ($this->library->records('credit_note', $account) as $note) {
            $note = Library::plain($note);
            $of = $this->library->find('invoice', self::word($note, 'invoice') ?? '', $account);
            $invoice = $of === null ? [] : Library::plain($of);
            $at = is_int($note['created'] ?? null) ? $note['created'] : 0;
            $finalized = Tree::get($invoice, 'status_transitions.finalized_at');
            $original = self::name('tax', (string) $account, self::id($invoice), '');
            $taken = $this->lines($note, Tree::map($note, 'lines.data'), $account, [
                ...$this->common($invoice, $account, 'credit_note', self::id($note), $at),
                ...$this->ofInvoice($invoice, $account),
                'reversal_original_tax_transaction_id' => $original,
                'tax_date' => is_int($finalized) ? $finalized : $at,
                'transaction_type' => 'refund',
                '_credit_note_metadata' => $note['metadata'] ?? [],
                '_type' => 'reversal',
            ], -1);
            $voided = $note['voided_at'] ?? null;
            $rows = [...$rows, ...$taken, ...(is_int($voided) ? $this->back($taken, $voided) : [])];
        }

        return $rows;
    }

    /**
     * A subscription that began on a Checkout page is recorded with its bill.
     *
     * @return list<array<string, mixed>>
     */
    private function ofSessions(?string $account): array
    {
        $rows = [];
        foreach ($this->library->records('checkout.session', $account) as $record) {
            $at = $record->values['_completed'] ?? null;
            if (! is_int($at) || $record->text('mode') !== 'payment') {
                continue;
            }
            $session = Library::plain($record);
            if (Tree::get($session, 'automatic_tax.enabled') !== true) {
                continue;
            }
            $lines = [];
            foreach (Tree::map($record->values, 'line_items.data') as $line) {
                $lines[] = $line instanceof Record ? [...$line->values, 'id' => $line->id] : []; // With the taxes, which Stripe shows only when asked.
            }
            $session['shipping_cost'] = Tree::map($session, 'shipping_cost') === [] ? null : [...Tree::map($session, 'shipping_cost'), 'taxes' => $record->values['shipping_cost.taxes'] ?? []];
            $rows = [...$rows, ...$this->lines($session, $lines, $account, [
                ...$this->common($session, $account, 'checkout', self::id($session), $at),
                'invoice_id' => self::word($session, 'invoice'),
                'payment_intent_id' => self::word($session, 'payment_intent'),
            ])];
        }

        return $rows;
    }

    /**
     * What an application recorded itself, with the reference that it gave.
     *
     * @return list<array<string, mixed>>
     */
    private function ofTransactions(?string $account): array
    {
        $rows = [];
        foreach ($this->library->records('tax.transaction', $account) as $transaction) {
            $details = $transaction->map('customer_details');
            $address = is_array($details['address'] ?? null) ? $details['address'] : [];
            $posted = $transaction->values['posted_at'] ?? null;
            $common = [
                ...$this->common(['customer' => $transaction->text('customer')], $account, 'external', (string) $transaction->text('reference'), is_int($posted) ? $posted : $transaction->created),
                ...self::address('destination_resolved_address', $address),
                'customer_taxability_override' => is_string($details['taxability_override'] ?? null) ? $details['taxability_override'] : 'none',
                'effective_at' => $transaction->created,
                'reversal_original_tax_transaction_id' => $transaction->map('reversal')['original_transaction'] ?? null,
                'tax_date' => $transaction->number('tax_date'),
                'tax_transaction_id' => $transaction->id,
                'transaction_type' => $transaction->text('type') === 'reversal' ? 'refund' : 'sale',
                '_state' => $address['state'] ?? '',
                '_tax_transaction_metadata' => $transaction->map('metadata'),
                '_type' => $transaction->text('type'),
            ];
            foreach (is_array($transaction->values['lines'] ?? null) ? $transaction->values['lines'] : [] as $line) {
                if ($line instanceof Record) {
                    $rows = [...$rows, ...$this->external($line->values + ['id' => $line->id], $common, (string) $transaction->text('currency'), $address)];
                }
            }
            $shipping = $transaction->map('shipping_cost');
            if ($shipping !== []) {
                foreach ($this->external($shipping + ['reference' => $shipping['_reference'] ?? 'shipping'], $common, (string) $transaction->text('currency'), $address) as $row) {
                    $rows[] = [...$row, 'quantity' => null, 'quantity_decimal' => null, '_isShipping' => true];
                }
            }
        }

        return $rows;
    }

    /**
     * @param  array<array-key, mixed>  $line
     * @param  array<string, mixed>  $common
     * @param  array<array-key, mixed>  $address
     * @return list<array<string, mixed>>
     */
    private function external(array $line, array $common, string $currency, array $address): array
    {
        $tax = $line['amount_tax'] ?? 0;
        $amount = $line['amount'] ?? 0;
        $rate = $line['_rate'] ?? 0.0;
        $country = is_string($address['country'] ?? null) ? $address['country'] : '';
        $state = is_string($line['_state'] ?? null) ? $line['_state'] : null;
        $city = is_string($line['_city'] ?? null) ? $line['_city'] : null;

        return $this->split([
            ...$common,
            'line_item_id' => $line['reference'] ?? null,
            'product_id' => $line['product'] ?? null,
            'quantity' => $line['quantity'] ?? null,
            'tax_code' => $line['tax_code'] ?? null,
            '_line' => $line['id'] ?? null,
            '_lineMetadata' => $line['metadata'] ?? [],
        ], $currency, is_int($amount) ? $amount : 0, is_int($tax) ? $tax : 0, $line['tax_behavior'] === 'inclusive', is_string($line['_reason'] ?? null) ? $line['_reason'] : 'standard_rated', [
            'country' => $country, 'jurisdiction' => $city ?? $state ?? Tax::countryName($country), 'jurisdiction_level' => $city !== null ? 'multiple' : ($state !== null ? 'state' : 'country'), 'state' => $state, 'percentage' => is_numeric($rate) ? (float) $rate : 0.0, 'tax_type' => $line['_type'] ?? 'vat', '_parts' => $line['_parts'] ?? [],
        ]);
    }

    /**
     * The lines of something that Stripe taxed by itself. Tax rates of your own are in no report.
     *
     * @param  array<array-key, mixed>  $of
     * @param  array<array-key, mixed>  $lines
     * @param  array<string, mixed>  $common
     * @return list<array<string, mixed>>
     */
    private function lines(array $of, array $lines, ?string $account, array $common, int $sign = 1): array
    {
        $rows = [];
        $shipping = Tree::map($of, 'shipping_cost');
        if ($shipping !== []) {
            $lines[] = ['amount' => $shipping['amount_subtotal'] ?? 0, 'id' => $shipping['shipping_rate'] ?? null, 'taxes' => $shipping['taxes'] ?? [], 'isShipping' => true];
        }
        foreach ($lines as $line) {
            $line = is_array($line) ? $line : [];
            $taxes = array_filter(is_array($line['taxes'] ?? null) ? $line['taxes'] : [], is_array(...));
            $all = array_sum(array_filter(array_column($taxes, 'amount'), is_int(...)));
            foreach ($taxes as $tax) {
                $rate = Tree::get($tax, 'tax_rate_details.tax_rate');
                $rate = ($tax['rate'] ?? null) instanceof Record ? $tax['rate'] : $this->library->record('tax_rate', is_string($rate) ? $rate : '', $account);
                if ($rate === null || ($rate->values['_isByStripe'] ?? false) !== true) {
                    continue;
                }
                $off = array_sum(array_filter(array_column(is_array($line['discount_amounts'] ?? null) ? $line['discount_amounts'] : [], 'amount'), is_int(...))) + (is_int($line['amount_discount'] ?? null) ? $line['amount_discount'] : 0);
                $amount = $line['amount_subtotal'] ?? $line['amount'] ?? 0;
                $price = $line['price'] ?? null;
                $product = $price instanceof Price ? $price->product : Tree::get($line, 'pricing.price_details.product');
                $rows = [...$rows, ...$this->split([
                    ...$common,
                    'line_item_id' => $line['id'] ?? null,
                    'product_id' => is_string($product) ? $product : null,
                    'quantity' => isset($line['isShipping']) ? null : $line['quantity'] ?? 1,
                    'tax_code' => isset($line['isShipping']) ? self::SHIPPING_CODE : $this->codeOf($product, $account),
                    '_isShipping' => isset($line['isShipping']),
                ], (string) self::word($of, 'currency'), $sign * ((is_int($amount) ? $amount : 0) - $off), $sign * (is_int($tax['amount'] ?? null) ? $tax['amount'] : 0), $rate->values['inclusive'] === true, self::word($tax, 'taxability_reason') ?? 'standard_rated', $rate->values, $sign * $all)];
            }
        }

        return $rows;
    }

    /**
     * A row for each state, county, city and district, when the test named them. It has the usual rate also when nothing is due.
     * Checked in a report of Stripe test mode on 2026-12-30, with sales tax in California.
     *
     * @link https://docs.stripe.com/tax/reports#itemized-exports
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $rate
     * @param  int|null  $all  Every tax on the line. Only this one when null.
     * @return list<array<string, mixed>>
     */
    private function split(array $row, string $currency, int $amount, int $tax, bool $isInclusive, string $reason, array $rate, ?int $all = null): array
    {
        /** @var list<Part> $parts */
        $parts = $rate['_parts'] ?? [];
        if ($parts === []) {
            return [$this->amounts($row, $currency, $amount, $tax, $isInclusive, $reason, $rate, $all ?? $tax)];
        }

        return array_map(fn (array $part, int $share): array => [
            ...$this->amounts($row, $currency, $amount, $share, $isInclusive, $part['reason'], ['jurisdiction' => $part['name'], 'jurisdiction_level' => $part['level'], 'percentage' => $part['percentage']] + $rate, $all ?? $tax),
            'tax_rate' => self::decimal(round((in_array($part['reason'], Tax::TAXED, true) ? $part['percentage'] : $part['usual']) / 100, 8)),
            ...($part['reason'] === 'not_subject_to_tax' ? ['tax_name' => null, 'tax_type' => null] : []),
        ], $parts, Jurisdictions::share($tax, $parts));
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $rate
     * @param  int  $all  Every tax on the line.
     * @return array<string, mixed>
     */
    private function amounts(array $row, string $currency, int $amount, int $tax, bool $isInclusive, string $reason, array $rate, int $all): array
    {
        $net = $isInclusive ? $amount - $all : $amount;
        $isTaxed = in_array($reason, Tax::TAXED, true);
        $type = is_string($rate['tax_type'] ?? null) ? $rate['tax_type'] : 'vat';
        $country = is_string($rate['country'] ?? null) ? $rate['country'] : '';
        $filing = Accounts::currencyOf($country);
        $exchange = $filing === null || $filing === $currency ? null : $this->exchangeRates->find($currency, $filing);
        $filing = $exchange === null ? $currency : $filing;
        $in = fn (int $value): int => $exchange === null ? $value : ExchangeRates::exchange($value, $exchange, ChargeLimits::places($currency), ChargeLimits::places((string) $filing));
        $percentage = $isTaxed && is_numeric($rate['percentage'] ?? null) ? (float) $rate['percentage'] : 0.0;

        return [
            ...$row,
            'country_code' => $country,
            'state_code' => $rate['state'] ?? null,
            '_state' => $rate['state'] ?? $row['_state'],
            'currency' => $currency,
            'determination_method' => 'engine_calculated',
            'filing_currency' => $filing,
            'filing_exchange_rate' => $exchange === null ? '1.0' : self::decimal((float) $exchange),
            'filing_non_taxable_amount' => $in($isTaxed ? 0 : $net),
            'filing_tax_amount' => $in($tax),
            'filing_taxable_amount' => $in($isTaxed ? $net : 0),
            'filing_total' => $in($net + $all),
            'gross_amount' => $net,
            'jurisdiction_level' => $rate['jurisdiction_level'] ?? 'country',
            'jurisdiction_name' => strtoupper(is_string($rate['jurisdiction'] ?? null) ? $rate['jurisdiction'] : $country),
            'non_taxable_amount' => $isTaxed ? 0 : $net,
            'quantity_decimal' => is_numeric($row['quantity'] ?? null) ? self::decimal((float) $row['quantity']) : null,
            'subtotal' => $amount,
            'tax_amount' => $tax,
            'tax_behavior' => $isInclusive ? 'inclusive' : 'exclusive',
            'tax_name' => self::NAMES[$type] ?? Tax::nameOf($type),
            'tax_rate' => self::decimal(round($percentage / 100, 8)),
            'tax_type' => $type,
            'taxability' => $isTaxed ? 'taxable' : 'non_taxable',
            'taxability_reason' => $reason,
            'taxable_amount' => $isTaxed ? $net : 0,
            'total' => $net + $all,
        ];
    }

    /**
     * The same amounts the other way, for a bill or a credit note that is void.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function back(array $rows, int $at): array
    {
        return array_map(function (array $row) use ($at): array {
            foreach (['filing_non_taxable_amount', 'filing_tax_amount', 'filing_taxable_amount', 'filing_total', 'gross_amount', 'non_taxable_amount', 'subtotal', 'tax_amount', 'taxable_amount', 'total'] as $name) {
                $row[$name] = is_int($row[$name]) ? -$row[$name] : $row[$name];
            }
            $original = is_string($row['tax_transaction_id']) ? $row['tax_transaction_id'] : '';

            return [
                ...$row, 'determination_method' => 'proportional_calculated', 'effective_at' => $at, 'refund_id' => $row['id'], 'reversal_original_tax_transaction_id' => $original,
                'tax_transaction_id' => self::name('tax', $original, 'void', ''), 'transaction_date' => $at, 'transaction_type' => 'void', '_type' => 'reversal',
            ];
        }, $rows);
    }

    /**
     * @param  array<array-key, mixed>  $of
     * @return array<string, mixed>
     */
    private function common(array $of, ?string $account, string $type, string $id, int $at): array
    {
        $customer = $this->library->find('customer', self::word($of, 'customer') ?? '', $account);
        $customer = $customer === null ? [] : Library::plain($customer);
        $entered = Tree::map($of, 'customer_details') ?: ['address' => $of['customer_address'] ?? null, 'email' => $of['customer_email'] ?? null, 'name' => $of['customer_name'] ?? null, 'tax_exempt' => $of['customer_tax_exempt'] ?? null, 'tax_ids' => $of['customer_tax_ids'] ?? null];
        $sentTo = Tree::map($of, 'customer_shipping.address') ?: (Tree::map($of, 'collected_information.shipping_details.address') ?: Tree::map($entered, 'address'));
        $office = Tree::map($this->library->record('tax.settings', 'tax.settings', $account)->values ?? [], 'head_office.address');
        $payment = $this->library->find('payment_intent', self::word($of, 'payment_intent') ?? '', $account);

        return [
            'connected_account' => $account,
            'customer_email' => self::word($entered, 'email') ?? self::word($customer, 'email'),
            'customer_id' => self::word($of, 'customer'),
            'customer_name' => self::word($entered, 'name') ?? self::word($customer, 'name'),
            'customer_shipping_address_country' => Tree::get($customer, 'shipping.address.country'),
            'customer_tax_id' => $taxId = Tree::get($entered, 'tax_ids.0.value'),
            'customer_taxability_override' => ['exempt' => 'customer_exempt', 'reverse' => 'reverse_charge'][self::word($entered, 'tax_exempt') ?? ''] ?? 'none',
            'effective_at' => $at,
            'id' => $id,
            'provider' => 'stripe',
            'tax_date' => $at,
            'tax_transaction_id' => self::name('tax', (string) $account, $id, ''),
            'transaction_date' => $at,
            'transaction_type' => 'sale',
            'type' => $type,
            '_payment_metadata' => $payment === null ? [] : Tree::map(Library::plain($payment), 'metadata'),
            '_state' => $sentTo['state'] ?? '',
            '_taxIdCountry' => $taxId === null ? null : Tree::get($entered, 'address.country'),
            '_taxIdType' => Tree::get($entered, 'tax_ids.0.type'),
            '_type' => 'transaction',
            ...self::address('origin_resolved_address', $office),
            ...self::address('destination_resolved_address', $sentTo),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $invoice
     * @return array<string, mixed>
     */
    private function ofInvoice(array $invoice, ?string $account): array
    {
        $intent = null;
        foreach ($this->library->all('invoice_payment', $account) as $paid) {
            $paid = Library::plain($paid);
            if (($paid['invoice'] ?? null) === ($invoice['id'] ?? null)) {
                $intent ??= Tree::get($paid, 'payment.payment_intent');
            }
        }

        return ['invoice_id' => $invoice['id'] ?? null, 'invoice_number' => $invoice['number'] ?? null, 'payment_intent_id' => $intent, '_invoice_metadata' => $invoice['metadata'] ?? []];
    }

    private function codeOf(mixed $product, ?string $account): string
    {
        $found = is_string($product) ? $this->library->find('product', $product, $account) : null;

        return ($found === null ? null : self::word(Library::plain($found), 'tax_code')) ?? Tax::DEFAULT_CODE;
    }

    /**
     * @param  array<array-key, mixed>  $address
     * @return array<string, mixed>
     */
    private static function address(string $name, array $address): array
    {
        $columns = [];
        foreach (self::ADDRESS as $part) {
            $columns["{$name}_{$part}"] = $address[$part] ?? ''; // Checked in Stripe test mode on 2026-12-30: empty, and not null.
        }

        return $columns;
    }

    /** An ID that stays the same each time a report is made. */
    private static function name(string $prefix, string ...$parts): string
    {
        return $prefix.'_'.substr(md5(implode('|', $parts)), 0, 24);
    }

    private static function decimal(float $value): string
    {
        $text = rtrim(number_format($value, 8, '.', ''), '0');

        return str_ends_with($text, '.') ? "{$text}0" : $text;
    }

    /** @param  array<array-key, mixed>  $values */
    private static function id(array $values): string
    {
        return self::word($values, 'id') ?? '';
    }

    /** @param  array<array-key, mixed>  $values */
    private static function word(array $values, string $name): ?string
    {
        return is_string($values[$name] ?? null) ? $values[$name] : null;
    }
}
