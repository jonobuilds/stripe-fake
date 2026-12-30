<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use Stripe\PaymentIntent;

/*
 * What is in a financial report: https://docs.stripe.com/reports/report-types
 * The rows and the way they are written were compared with reports of Stripe test mode on 2026-12-30.
 */

beforeEach(function () {
    $this->fake = StripeFake::install();
    $this->start = intdiv(stripe()->customers->create()->created, 3600) * 3600;
});

/**
 * @param  array<string, mixed>  $parameters
 * @return list<array<string, string|null>>
 */
function rowsOf(StripeFake $fake, string $type, array $parameters): array
{
    $run = stripe()->reporting->reportRuns->create(['report_type' => $type, 'parameters' => $parameters]);
    $fake->reportRun($run->id)->succeeds();
    $lines = array_map(fn (string $line): array => str_getcsv($line, escape: ''), explode("\n", trim($fake->fileContent(stripe()->reporting->reportRuns->retrieve($run->id)->result->id))));
    $names = array_shift($lines);

    return array_map(fn (array $line): array => array_combine($names, $line), $lines);
}

function payForReport(int $amount, array $more = [], array $options = []): PaymentIntent
{
    return stripe()->paymentIntents->create($more + ['amount' => $amount, 'currency' => 'gbp', 'payment_method' => 'pm_card_visa', 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'], 'confirm' => true], $options);
}

it('writes a report as Stripe does', function () {
    payForReport(1000, ['description' => 'A "good" one']);
    $this->fake->timePasses('2 hours');
    $run = stripe()->reporting->reportRuns->create(['report_type' => 'balance_change_from_activity.itemized.3', 'parameters' => [
        'interval_start' => $this->start, 'interval_end' => $this->start + 3600, 'columns' => ['reporting_category', 'gross', 'connected_account_id', 'description'],
    ]]);
    $this->fake->reportRun($run->id)->succeeds();

    expect($this->fake->fileContent(stripe()->reporting->reportRuns->retrieve($run->id)->result->id))
        ->toBe("\"reporting_category\",\"gross\",\"connected_account_id\",\"description\"\n\"charge\",\"10.00\",,\"A \"\"good\"\" one\"\n");
});

it('tells what changed the balance', function () {
    $customer = stripe()->customers->create(['name' => 'Ada', 'email' => 'ada@example.com'])->id;
    $payment = payForReport(1000, ['customer' => $customer, 'metadata' => ['order' => '7']]);
    stripe()->refunds->create(['payment_intent' => $payment->id, 'amount' => 300]);
    payForReport(500, ['currency' => 'jpy']);
    $this->fake->timePasses('2 hours');
    $when = ['interval_start' => $this->start, 'interval_end' => $this->start + 3600];

    $rows = rowsOf($this->fake, 'balance_change_from_activity.itemized.3', $when + ['columns' => ['reporting_category', 'gross', 'currency', 'customer_facing_amount', 'customer_name', 'payment_intent_id', 'payment_metadata[order]', 'card_brand', 'created', 'created_utc'], 'timezone' => 'Asia/Tokyo']);
    $rows = array_column($rows, null, 'gross');
    expect(array_keys($rows))->toEqualCanonicalizing(['10.00', '-3.00', 500])
        ->and($rows['-3.00'])->toMatchArray(['reporting_category' => 'refund', 'customer_facing_amount' => '-3.00', 'customer_name' => 'Ada', 'payment_intent_id' => $payment->id, 'payment_metadata[order]' => '7', 'card_brand' => 'Visa'])
        ->and(strtotime($rows['10.00']['created'].' UTC') - strtotime($rows['10.00']['created_utc'].' UTC'))->toBe(9 * 3600);

    expect(rowsOf($this->fake, 'balance_change_from_activity.summary.1', $when))->toBe([
        ['reporting_category' => 'charge', 'currency' => 'gbp', 'count' => '1', 'gross' => '10.00', 'fee' => '0.00', 'net' => '10.00'],
        ['reporting_category' => 'charge', 'currency' => 'jpy', 'count' => '1', 'gross' => '500.00', 'fee' => '0.00', 'net' => '500.00'],
        ['reporting_category' => 'refund', 'currency' => 'gbp', 'count' => '1', 'gross' => '-3.00', 'fee' => '0.00', 'net' => '-3.00'],
        ['reporting_category' => 'total', 'currency' => 'gbp', 'count' => '2', 'gross' => '7.00', 'fee' => '0.00', 'net' => '7.00'],
        ['reporting_category' => 'total', 'currency' => 'jpy', 'count' => '1', 'gross' => '500.00', 'fee' => '0.00', 'net' => '500.00'],
    ]);

    $balance = rowsOf($this->fake, 'balance.summary.2', $when + ['currency' => 'gbp']);
    expect($balance)->toHaveCount(12)
        ->and($balance[0])->toBe(['category' => 'starting_balance', 'description' => 'Starting balance ('.gmdate('Y-m-d', $this->start).')', 'net_amount' => '0.00', 'currency' => ''])
        ->and(array_column($balance, 'net_amount', 'category'))->toMatchArray(['activity' => '7.00', 'payouts' => '0.00', 'ending_balance' => '7.00', 'ending_balance_available' => '0.00', 'ending_balance_pending' => '7.00'])
        ->and(rowsOf($this->fake, 'balance.summary.1', $when))->not->toContain('ending_balance_pending');
});

it('tells which payments a payout has', function () {
    $this->fake->paysOutAutomatically();
    payForReport(1000);
    $this->fake->timePasses('9 days');
    $payout = stripe()->payouts->all()->data[0];
    $this->fake->payout($payout->id)->fails();
    $this->fake->timePasses('9 days');
    $retried = stripe()->payouts->all()->data[0];
    $when = ['interval_start' => $this->start, 'interval_end' => $this->start + 18 * 86400];

    expect($payout->automatic)->toBeTrue()->and($retried->id)->not->toBe($payout->id)
        ->and(array_column(rowsOf($this->fake, 'payouts.itemized.3', $when), 'payout_status', 'gross'))->toHaveKeys(['10.00', '-10.00'])
        ->and(array_column(rowsOf($this->fake, 'payouts.summary.1', $when), 'net', 'reporting_category'))->toBe(['payout' => '20.00', 'payout_reversal' => '-10.00', 'total' => '10.00'])
        ->and(array_column(rowsOf($this->fake, 'payout_reconciliation.by_id.itemized.4', ['payout' => $payout->id]), 'reporting_category'))->toBe(['charge'])
        ->and(array_column(rowsOf($this->fake, 'payout_reconciliation.itemized.5', $when), 'reporting_category', 'automatic_payout_id'))->toBe([$retried->id => 'payout_reversal'])
        ->and(rowsOf($this->fake, 'failed_payouts.itemized.1', $when)[0]['retried_payout_id'])->toBe($retried->id)
        ->and(rowsOf($this->fake, 'ending_balance_reconciliation.itemized.4', ['interval_end' => $when['interval_end']]))->toBe([])
        ->and(rowsOf($this->fake, 'ending_balance_reconciliation.itemized.4', ['interval_end' => $this->start + 3600]))->toHaveCount(1);
});

it('adds connected accounts together in a summary', function () {
    foreach ([1, 2] as $_) {
        $this->fake->connectAccount($id = "acct_{$_}")->finishesOnboarding();
        payForReport(1000 * $_, options: ['stripe_account' => $id]);
    }
    payForReport(700);
    $this->fake->timePasses('2 hours');
    $when = ['interval_start' => $this->start, 'interval_end' => $this->start + 3600];

    expect(array_column(rowsOf($this->fake, 'connected_account_balance_change_from_activity.itemized.3', $when), 'gross', 'connected_account'))->toEqual(['acct_1' => '10.00', 'acct_2' => '20.00'])
        ->and(array_column(rowsOf($this->fake, 'connected_account_balance_change_from_activity.summary.1', $when), 'gross', 'reporting_category'))->toBe(['charge' => '30.00', 'total' => '30.00'])
        ->and(rowsOf($this->fake, 'connected_account_balance_change_from_activity.itemized.3', $when + ['connected_account' => 'acct_2']))->toHaveCount(1);
});

it('tells which tax was charged', function () {
    $this->fake->chargesTax(20, 'vat', 'GB');
    $customer = stripe()->customers->create(['address' => ['country' => 'GB', 'postal_code' => 'LS1 1AA']])->id;
    $bills = [];
    foreach ([1000, 500] as $amount) {
        $bill = stripe()->invoices->create(['customer' => $customer, 'automatic_tax' => ['enabled' => true], 'collection_method' => 'send_invoice', 'days_until_due' => 7]);
        stripe()->invoiceItems->create(['customer' => $customer, 'invoice' => $bill->id, 'amount' => $amount, 'currency' => 'gbp', 'tax_behavior' => 'exclusive']);
        $bills[] = stripe()->invoices->finalizeInvoice($bill->id);
    }
    stripe()->creditNotes->create(['invoice' => $bills[0]->id, 'lines' => [['type' => 'invoice_line_item', 'invoice_line_item' => $bills[0]->lines->data[0]->id, 'amount' => 333]]]);
    stripe()->invoices->voidInvoice($bills[1]->id);
    $calculation = stripe()->tax->calculations->create(['currency' => 'gbp', 'customer_details' => ['address' => ['country' => 'GB'], 'address_source' => 'billing'], 'line_items' => [['amount' => 240, 'reference' => 'mug', 'tax_behavior' => 'inclusive']]]);
    stripe()->tax->transactions->createFromCalculation(['calculation' => $calculation->id, 'reference' => 'order_1']);
    $this->fake->timePasses('2 hours');
    $when = ['interval_start' => $this->start, 'interval_end' => $this->start + 3600];

    $rows = rowsOf($this->fake, 'tax.transactions.itemized.1', $when + ['columns' => ['id', 'type', 'transaction_type', 'line_item_id', 'subtotal', 'taxable_amount', 'tax_amount', 'total', 'tax_rate', 'jurisdiction_name', 'tax_name']]);
    expect($rows)->toHaveCount(5)
        ->and(array_values(array_filter($rows, fn (array $row): bool => $row['id'] === 'order_1')))->toBe([
            ['id' => 'order_1', 'type' => 'external', 'transaction_type' => 'sale', 'line_item_id' => 'mug', 'subtotal' => '2.40', 'taxable_amount' => '2.00', 'tax_amount' => '0.40', 'total' => '2.40', 'tax_rate' => '0.2', 'jurisdiction_name' => 'UNITED KINGDOM', 'tax_name' => 'Value added tax (VAT)'],
        ])
        ->and(array_count_values(array_column($rows, 'transaction_type')))->toEqualCanonicalizing(['sale' => 3, 'refund' => 1, 'void' => 1])
        ->and(array_column($rows, 'total', 'transaction_type'))->toMatchArray(['refund' => '-4.00', 'void' => '-6.00']);

    expect(rowsOf($this->fake, 'tax.summarized_export.1', $when)[0])->toMatchArray(['total_sales' => '17.00', 'total_sales_refunded' => '-8.33', 'total_tax_collected' => '3.40', 'filing_tax_payable' => '1.73', 'state_code' => ''])
        ->and(rowsOf($this->fake, 'tax.filing.itemized.3', $when)[0])->toMatchArray(['total_sales' => '12.00', 'total_sales_refunded' => '-3.33', 'total_tax_collected' => '2.40', 'filing_tax_payable' => '1.73']);
});

it('has only the names of the columns when Stripe does not say what is in a report', function () {
    $run = stripe()->reporting->reportRuns->create(['report_type' => 'exports.coupons', 'parameters' => []]);
    $this->fake->reportRun($run->id)->succeeds();

    expect($this->fake->fileContent(stripe()->reporting->reportRuns->retrieve($run->id)->result->id))->toStartWith('"')->toEndWith("\"\n");
});

// https://docs.stripe.com/tax/reports#itemized-exports
it('has a row for the state, the county and the district that share a tax', function () {
    $this->fake->chargesSalesTax('NY', 4, county: ['Nassau' => 4.25], city: ['Garden City' => 0], districts: ['MCTD' => 0.375]);
    $this->fake->chargesSalesTax('NY', 0, taxCode: 'txcd_30011000');
    $address = ['city' => 'Garden City', 'state' => 'NY', 'postal_code' => '11530', 'country' => 'US'];
    $customer = stripe()->customers->create(['address' => $address])->id;
    $bill = stripe()->invoices->create(['customer' => $customer, 'automatic_tax' => ['enabled' => true], 'currency' => 'usd']);
    stripe()->invoiceItems->create(['customer' => $customer, 'invoice' => $bill->id, 'amount' => 5000, 'currency' => 'usd', 'tax_behavior' => 'inclusive', 'tax_code' => 'txcd_30011000']);
    stripe()->invoices->finalizeInvoice($bill->id);
    $calculation = stripe()->tax->calculations->create(['currency' => 'usd', 'customer_details' => ['address' => $address, 'address_source' => 'billing'], 'line_items' => [['amount' => 5000, 'reference' => 'mug']], 'shipping_cost' => ['amount' => 1000]]);
    $sale = stripe()->tax->transactions->createFromCalculation(['calculation' => $calculation->id, 'reference' => 'order_1']);
    stripe()->tax->transactions->createReversal(['mode' => 'full', 'original_transaction' => $sale->id, 'reference' => 'back_1']);
    $this->fake->timePasses('2 hours');
    $when = ['interval_start' => $this->start, 'interval_end' => $this->start + 3600];
    $rows = rowsOf($this->fake, 'tax.transactions.itemized.1', $when + ['columns' => ['id', 'line_item_id', 'jurisdiction_name', 'jurisdiction_level', 'state_code', 'taxable_amount', 'non_taxable_amount', 'tax_amount', 'total', 'tax_rate', 'taxability_reason', 'tax_name']]);
    $of = fn (string $id, ?string $line = null): array => array_values(array_map(
        fn (array $row): array => array_slice(array_values($row), 2),
        array_filter($rows, fn (array $row): bool => $row['id'] === $id && ($line === null || $row['line_item_id'] === $line)),
    ));

    expect($of($bill->id))->toBe([
        ['NEW YORK', 'state', 'NY', '0.00', '47.79', '0.00', '50.00', '0.04', 'product_exempt', 'Sales Tax'],
        ['GARDEN CITY', 'city', 'NY', '0.00', '47.79', '0.00', '50.00', '0.0', 'not_subject_to_tax', ''],
        ['NASSAU', 'county', 'NY', '47.79', '0.00', '2.03', '50.00', '0.0425', 'standard_rated', 'Sales Tax'],
        ['MCTD', 'district', 'NY', '47.79', '0.00', '0.18', '50.00', '0.00375', 'standard_rated', 'Sales Tax'],
    ])
        ->and($of('order_1', 'mug'))->toBe([
            ['NEW YORK', 'state', 'NY', '50.00', '0.00', '2.00', '54.32', '0.04', 'standard_rated', 'Sales Tax'],
            ['NASSAU', 'county', 'NY', '50.00', '0.00', '2.13', '54.32', '0.0425', 'standard_rated', 'Sales Tax'],
            ['MCTD', 'district', 'NY', '50.00', '0.00', '0.19', '54.32', '0.00375', 'standard_rated', 'Sales Tax'],
            ['GARDEN CITY', 'city', 'NY', '0.00', '50.00', '0.00', '54.32', '0.0', 'not_subject_to_tax', ''],
        ])
        ->and($of('order_1', 'shipping'))->toHaveCount(4)
        ->and($of('order_1'))->toHaveCount(8)
        ->and(round(array_sum(array_column($of('back_1'), 5)), 2))->toBe(-5.18);

    $filed = array_column(rowsOf($this->fake, 'tax.summarized_export.1', $when), null, 'jurisdiction_name');
    expect($filed['NASSAU'])->toMatchArray(['total_sales' => '107.79', 'total_tax_collected' => '4.58', 'filing_tax_payable' => '2.03']);
});
