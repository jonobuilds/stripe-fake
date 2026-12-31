<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

/*
 * Queries of Sigma: https://docs.stripe.com/stripe-data/write-queries
 * What each expression in the fixture gives was recorded in Stripe test mode on 2026-12-30.
 */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** @return list<array<array-key, string|null>> */
function askSigma(StripeFake $fake, string $sql): array
{
    $id = $fake->runScheduledQuery('A query', $sql)->decoded()->data->object->id;
    $csv = $fake->fileContent(stripe()->sigma->scheduledQueryRuns->retrieve($id)->file->id);
    $rows = array_map(fn (string $line): array => str_getcsv($line, escape: ''), explode("\n", substr($csv, 0, -1)));
    $names = array_shift($rows);

    return array_map(fn (array $row): array => array_combine($names, $row), $rows);
}

function sell(int $amount, array $more = []): object
{
    return stripe()->paymentIntents->create($more + ['amount' => $amount, 'currency' => 'gbp', 'payment_method' => 'pm_card_visa', 'confirm' => true, 'return_url' => 'https://example.com']);
}

it('answers an expression as Stripe does', function (array $expressions) {
    foreach ($expressions as $expression => $answer) {
        $csv = $this->fake->fileContent($this->fake->runScheduledQuery('One', "select {$expression} as answer")->decoded()->data->object->file->id);
        $given = str_getcsv(explode("\n", $csv, 2)[1], escape: '')[0];

        expect(rtrim((string) $given, "\n"))->toBe((string) $answer, $expression);
    }
})->with(fn (): array => array_map(fn (array $some): array => [$some], array_chunk(json_decode((string) file_get_contents(__DIR__.'/../Fixtures/sigma-expressions.json'), true), 25, true)));

it('answers a query as Stripe does', function (string $sql, array $rows) {
    $csv = $this->fake->fileContent($this->fake->runScheduledQuery('One', $sql)->decoded()->data->object->file->id);
    $given = array_map(fn (string $line): array => str_getcsv($line, escape: ''), explode("\n", substr($csv, 0, -1)));
    $names = array_shift($given);

    expect($names)->toBe(array_keys($rows[0]))
        ->and(array_map(fn (array $row): array => array_map(strval(...), $row), $given))->toBe(array_map(fn (array $row): array => array_map(strval(...), array_values($row)), $rows));
})->with(fn (): array => array_map(array_values(...), json_decode((string) file_get_contents(__DIR__.'/../Fixtures/sigma-queries.json'), true)));

it('uses the columns of a row in a function, and gives totals for groups', function () {
    $ada = stripe()->customers->create(['metadata' => ['plan' => 'gold', 'team' => 'one']]);
    sell(1000, ['customer' => $ada->id, 'metadata' => ['fees' => '[100, 900]']]);
    sell(500, ['currency' => 'usd', 'metadata' => ['fees' => '[]']]);

    expect(askSigma($this->fake, "select p.amount, transform(cast(json_parse(m.value) as array(bigint)), fee -> p.amount - fee) as rest from payment_intents p join payment_intents_metadata m on m.payment_intent_id = p.id where m.key = 'fees' order by 1"))->toBe([['amount' => '500', 'rest' => '[]'], ['amount' => '1000', 'rest' => '[900,100]']])
        ->and(askSigma($this->fake, "select if(grouping(currency) = 1, 'all', currency) as money, sum(amount) as total from charges group by rollup(currency) order by grouping(currency), 1"))->toBe([['money' => 'gbp', 'total' => '1000'], ['money' => 'usd', 'total' => '500'], ['money' => 'all', 'total' => '1500']])
        ->and(askSigma($this->fake, 'select customer_id, map_agg(key, value) as metadata from customers_metadata group by 1'))->toBe([['customer_id' => $ada->id, 'metadata' => '{"plan":"gold","team":"one"}']])
        ->and(askSigma($this->fake, 'select c.id, last.amount from customers c cross join lateral (select p.amount from payment_intents p where p.customer_id = c.id order by p.created desc limit 1) as last'))->toBe([['id' => $ada->id, 'amount' => '1000']]);
});

it('says what a query cannot use', function (string $sql, string $reason) {
    stripe();

    expect(fn () => $this->fake->runScheduledQuery('One', $sql))->toThrow(StripeFakeException::class, $reason);
})->with([
    'a part that is not in an array' => ['select array[1, 2][5]', 'an array has nothing at 5'],
    'a key that is not in a map' => ["select map(array['a'], array[1])['z']", "a map has no key 'z'"],
    'sets of something other than columns' => ['select upper(currency), count(*) from charges group by rollup(upper(currency))', 'GROUP BY expression must be a column reference'],
    'grouping() of what is selected' => ["select coalesce(currency, 'all') as currency from charges group by rollup(currency) order by grouping(currency)", 'grouping() of something that is not a column'],
    'other rows each time' => ['select id from charges tablesample bernoulli (10)', 'TABLESAMPLE'],
    'a window that skips nothing' => ['select lag(amount) ignore nulls over (order by amount) from charges', 'IGNORE NULLS'],
]);

it('reads mandates, the parts of a payment and tax codes', function () {
    $debit = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'eur', 'payment_method' => 'pm_sepaDebit_success_de', 'confirm' => true, 'mandate_data' => ['customer_acceptance' => ['type' => 'offline']]] + methodTypes('sepa_debit'));
    $payment = sell(1000, ['capture_method' => 'manual', 'payment_method_options' => ['card' => ['request_multicapture' => 'if_available']]]);
    stripe()->paymentIntents->capture($payment->id, ['amount_to_capture' => 300, 'final_capture' => false]);
    stripe()->paymentIntents->capture($payment->id, ['amount_to_capture' => 700]);
    sell(400);

    expect(askSigma($this->fake, 'select type, customer_acceptance_type as agreed, payment_method, payment_method_details_type as kind, single_use_amount from mandates'))->toBe([['type' => 'single_use', 'agreed' => 'offline', 'payment_method' => $debit->payment_method, 'kind' => 'sepa_debit', 'single_use_amount' => '1000']])
        ->and(askSigma($this->fake, 'select c.charge_id, c.amount, t.amount = c.amount as is_same from captures c join balance_transactions t on t.id = c.balance_transaction_id order by c.amount'))->toBe([
            ['charge_id' => $payment->latest_charge, 'amount' => '300', 'is_same' => 'true'],
            ['charge_id' => $payment->latest_charge, 'amount' => '700', 'is_same' => 'true'],
        ])
        ->and(askSigma($this->fake, "select name from tax_codes where id = 'txcd_35010000'"))->toBe([['name' => 'Books']]);
});

it('reads what happened in the test', function () {
    $ada = stripe()->customers->create(['email' => 'ada@example.com', 'metadata' => ['plan' => 'gold']]);
    sell(1000, ['customer' => $ada->id, 'metadata' => ['order' => '7']]);
    sell(2500, ['customer' => $ada->id]);
    $refunded = sell(400, ['currency' => 'usd']);
    stripe()->refunds->create(['payment_intent' => $refunded->id, 'amount' => 100]);

    expect(askSigma($this->fake, 'select currency, count(*) as n, sum(amount) / 100.0 as total from charges where paid group by 1 order by 1'))->toBe([
        ['currency' => 'gbp', 'n' => '2', 'total' => '35.0'],
        ['currency' => 'usd', 'n' => '1', 'total' => '4.0'],
    ])->and(askSigma($this->fake, 'select c.email, sum(p.amount) > 3000 as is_big from customers c join payment_intents p on p.customer_id = c.id group by c.email'))->toBe([['email' => 'ada@example.com', 'is_big' => 'true']])
        ->and(askSigma($this->fake, "select p.amount, m.value as \"order\" from payment_intents p join payment_intents_metadata m on m.payment_intent_id = p.id and m.key = 'order'"))->toBe([['amount' => '1000', 'order' => '7']])
        ->and(askSigma($this->fake, 'select amount, charge_id is null as is_lost from refunds'))->toBe([['amount' => '100', 'is_lost' => 'false']])
        ->and(askSigma($this->fake, "select reporting_category, decimalize_amount(currency, sum(amount), 2) as amount from balance_transactions where currency = 'gbp' and created >= date_trunc('day', current_date - interval '1' day) group by 1, currency"))->toBe([['reporting_category' => 'charge', 'amount' => '35.00']]);
});

it('reads subscriptions and their bills', function () {
    $sam = stripe()->customers->create(['payment_method' => 'pm_card_visa', 'invoice_settings' => ['default_payment_method' => 'pm_card_visa']]);
    $price = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 900, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Pro']]);
    $subscription = stripe()->subscriptions->create(['customer' => $sam->id, 'items' => [['price' => $price->id, 'quantity' => 2]]]);

    expect(askSigma($this->fake, 'select s.id, s.status, i.price_id, i.quantity, p.name from subscriptions s join subscription_items i on i.subscription_id = s.id join prices on prices.id = i.price_id join products p on p.id = prices.product_id'))
        ->toBe([['id' => $subscription->id, 'status' => 'active', 'price_id' => $price->id, 'quantity' => '2', 'name' => 'Pro']])
        ->and(askSigma($this->fake, 'select total, paid from invoices'))->toBe([['total' => '1800', 'paid' => 'true']])
        ->and(askSigma($this->fake, 'select interval, amount from plans'))->toBe([['interval' => 'month', 'amount' => '900']]);
});

it('reads tax', function () {
    $this->fake->chargesTax(20, 'vat', 'GB');
    $kim = stripe()->customers->create(['address' => ['country' => 'GB', 'postal_code' => 'LS1 1AA']]);
    $invoice = stripe()->invoices->create(['customer' => $kim->id, 'automatic_tax' => ['enabled' => true]]);
    stripe()->invoiceItems->create(['customer' => $kim->id, 'invoice' => $invoice->id, 'amount' => 1000, 'currency' => 'gbp', 'tax_behavior' => 'exclusive']);
    stripe()->invoices->finalizeInvoice($invoice->id);

    expect(askSigma($this->fake, 'select t.source_id, l.amount, l.amount_tax, d.tax_rate_percentage, d.jurisdiction_country from tax_transactions t join tax_transaction_line_items l on l.tax_transaction_id = t.id join tax_transaction_jurisdiction_details d on d.tax_transaction_item_id = l.id'))
        ->toBe([['source_id' => $invoice->id, 'amount' => '1000', 'amount_tax' => '200', 'tax_rate_percentage' => '20.0', 'jurisdiction_country' => 'GB']]);
});

it('knows how Trino is written', function (string $sql, array $rows) {
    expect(askSigma($this->fake, $sql))->toBe($rows);
})->with([
    'the time between two times' => ["select date '2026-03-31' - date '2026-03-01' as since, extract(day from (timestamp '2026-03-31 00:00:00' - timestamp '2026-03-01 00:00:00')) as days", [['since' => '30 00:00:00.000', 'days' => '30']]],
    'a list as a table' => ["select x, n from (select 1 as n) cross join unnest(array['a', 'b']) as t(x)", [['x' => 'a', 'n' => '1'], ['x' => 'b', 'n' => '1']]],
    'a list with places' => ["select t.x as y, i from unnest(split('q,r', ',')) with ordinality as t(x, i) where i = 2", [['y' => 'r', 'i' => '2']]],
    'amounts from a table that the query makes' => ["with a as (select decimalize_amount('gbp', 1050, 2) as net) select net, sum(net) as total from a group by net", [['net' => '10.50', 'total' => '10.50']]],
    'a column without a name' => ['select 1, 2 as two', [['_col0' => '1', 'two' => '2']]],
    'names for columns' => ['select n from (values (3), (1), (2)) as v(n) order by n fetch first 2 rows only', [['n' => '1'], ['n' => '2']]],
    'nulls at the end' => ['with v(n) as (values (1), (null), (2)) select n from v order by n desc', [['n' => '2'], ['n' => '1'], ['n' => null]]],
    'only some rows' => ['with v(n) as (values (1), (2), (3)) select count(*) filter (where n > 1) as big, max_by(n, -n) as least from v offset 0 rows fetch first 1 rows only', [['big' => '2', 'least' => '1']]],
]);

it('says why it cannot run a query', function (string $sql, string $problem) {
    expect(fn () => $this->fake->runScheduledQuery('A query', $sql))->toThrow(StripeFakeException::class, $problem);
})->with([
    'no such table' => ['select 1 from nonsense', "Sigma has no table 'nonsense'"],
    'a table without an equal in the fake' => ['select * from crypto_onramp_sessions', "the fake has nothing for the table 'crypto_onramp_sessions'"],
    'a column that it cannot fill' => ['select captured_at from charges', "the fake does not know the column 'captured_at' of the table 'charges'"],
    'no such column' => ['select nonsense from charges', 'no such column: nonsense'],
    'no query' => ['selec 1', 'syntax error'],
    'an unknown function' => ['select nonsense(1)', 'no such function: nonsense'],
    'an open bracket' => ['select (1', "a '(' without its end"],
]);

it('keeps the answer that a test gives', function () {
    $run = $this->fake->runScheduledQuery('A query', 'select nonsense from nonsense', "a\n1\n")->decoded()->data->object;

    expect($this->fake->fileContent($run->file->id))->toBe("a\n1\n");
});

it('changes a saved query', function () {
    $id = $this->fake->hasSavedQuery('Sales', 'select 1');
    $change = fn (string $id, array $with) => stripe()->rawRequest('post', "/v1/sigma/saved_queries/{$id}", $with)->json;

    expect($change($id, ['sql' => 'select 2']))->toMatchArray(['id' => $id, 'object' => 'sigma.sigma_api_query', 'name' => 'Sales', 'sql' => 'select 2', 'livemode' => false])
        ->and($change($id, ['name' => 'Refunds']))->toMatchArray(['name' => 'Refunds', 'sql' => 'select 2'])
        ->and(fn () => $change('qry_1', ['name' => 'Refunds']))->toThrow(InvalidRequestException::class, "No such reportingqueryfile: 'qry_1'")
        ->and(fn () => $change($id, ['nonsense' => 1]))->toThrow(InvalidRequestException::class, 'Received unknown parameter: nonsense');
})->skip(! method_exists(StripeClient::class, 'rawRequest'), 'This release of stripe-php has no rawRequest().');

it('writes a number in the same way with other settings of PHP', function () {
    $before = ini_set('serialize_precision', '17');
    try {
        expect(askSigma($this->fake, 'select 0.1 as a, cast(5.0 as varchar) as b'))->toBe([['a' => '0.1', 'b' => '5.0E0']])
            ->and(ini_get('serialize_precision'))->toBe('17');
    } finally {
        ini_set('serialize_precision', (string) $before);
    }
});

it('reads the tax of a state', function () {
    $this->fake->chargesTax(6.5, 'sales_tax', 'US', 'WA');
    $calculation = stripe()->tax->calculations->create(['currency' => 'usd', 'line_items' => [['amount' => 1000, 'reference' => 'tea']], 'customer_details' => ['address' => ['country' => 'US', 'state' => 'WA', 'postal_code' => '98101', 'line1' => '1 Main St', 'city' => 'Seattle'], 'address_source' => 'shipping']]);
    stripe()->tax->transactions->createFromCalculation(['calculation' => $calculation->id, 'reference' => 'order_1']);

    expect(askSigma($this->fake, 'select t.reference, d.jurisdiction_level, d.jurisdiction_state, d.amount_taxable, d.amount_tax from tax_transactions t join tax_transaction_jurisdiction_details d on d.tax_transaction_id = t.id'))
        ->toBe([['reference' => 'order_1', 'jurisdiction_level' => 'state', 'jurisdiction_state' => 'WA', 'amount_taxable' => '1000', 'amount_tax' => '65']]);
});

it('counts what a subscription brings in each month', function () {
    $customer = stripe()->customers->create(['payment_method' => 'pm_card_visa', 'invoice_settings' => ['default_payment_method' => 'pm_card_visa']]);
    $product = stripe()->products->create(['name' => 'Tea']);
    $price = fn (int $amount, string $interval = 'month'): string => stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => $amount, 'recurring' => ['interval' => $interval], 'product' => $product->id])->id;
    $coupon = stripe()->coupons->create(['percent_off' => 15, 'duration' => 'forever']);
    $subscription = stripe()->subscriptions->create(['customer' => $customer->id, 'items' => [['price' => $price(1000)]]]);
    $item = $subscription->items->data[0]->id;
    stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $item, 'quantity' => 3]]]);
    stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $item, 'price' => $price(1000, 'year'), 'quantity' => 1]]]);
    stripe()->subscriptions->cancel($subscription->id);
    stripe()->subscriptions->create(['customer' => $customer->id, 'items' => [['price' => $price(900, 'week')], ['price' => $price(1000, 'week')]]] + (Version::isBefore('2025-03-31.basil') ? ['coupon' => $coupon->id] : ['discounts' => [['coupon' => $coupon->id]]]));

    expect(askSigma($this->fake, 'select event_type, customer_change_event_type as customer, mrr_change, quantity_change from subscription_item_change_events_v2_beta'))->toBe([
        ['event_type' => 'ACTIVE_START', 'customer' => 'ACTIVE_START', 'mrr_change' => '1000', 'quantity_change' => '1'],
        ['event_type' => 'ACTIVE_UPGRADE', 'customer' => 'ACTIVE_UPGRADE', 'mrr_change' => '2000', 'quantity_change' => '2'],
        ['event_type' => 'ACTIVE_END', 'customer' => 'ACTIVE_DOWNGRADE', 'mrr_change' => '-3000', 'quantity_change' => '-3'],
        ['event_type' => 'ACTIVE_START', 'customer' => 'ACTIVE_DOWNGRADE', 'mrr_change' => '83', 'quantity_change' => '1'],
        ['event_type' => 'ACTIVE_END', 'customer' => 'ACTIVE_END', 'mrr_change' => '-83', 'quantity_change' => '-1'],
        ['event_type' => 'ACTIVE_START', 'customer' => 'REACTIVATE', 'mrr_change' => '3326', 'quantity_change' => '1'],
        ['event_type' => 'ACTIVE_START', 'customer' => 'REACTIVATE', 'mrr_change' => '3695', 'quantity_change' => '1'],
    ]);
});

it('has the trials of subscriptions only in the newer table', function () {
    $customer = stripe()->customers->create(['payment_method' => 'pm_card_visa', 'invoice_settings' => ['default_payment_method' => 'pm_card_visa']]);
    $price = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 1000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Tea']]);
    $subscription = stripe()->subscriptions->create(['customer' => $customer->id, 'items' => [['price' => $price->id]], 'trial_period_days' => 7]);
    stripe()->subscriptions->update($subscription->id, ['trial_end' => 'now']);

    expect(array_column(askSigma($this->fake, 'select event_type from subscription_item_change_events_v2_beta order by 1'), 'event_type'))->toBe(['ACTIVE_START', 'CONVERT_TRIAL', 'TRIAL_END', 'TRIAL_START'])
        ->and(askSigma($this->fake, 'select event_type, mrr_change from subscription_item_change_events'))->toBe([['event_type' => 'ACTIVE_START', 'mrr_change' => '1000']]);
});

it('reads what was sold in a checkout', function () {
    $product = stripe()->products->create(['name' => 'Mug']);
    $price = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 1000, 'product' => $product->id]);
    $customer = stripe()->customers->create();
    $session = stripe()->checkout->sessions->create(['mode' => 'payment', 'customer' => $customer->id, 'line_items' => [['price' => $price->id, 'quantity' => 2]], 'success_url' => 'https://example.com']);
    $this->fake->checkout($session->id)->completes();
    sell(500);

    expect(askSigma($this->fake, 'select product_name, price_type, quantity, unit_amount, line_item_amount from checkout_line_items_with_products'))->toBe([['product_name' => 'Mug', 'price_type' => 'one_time', 'quantity' => '2', 'unit_amount' => '1000', 'line_item_amount' => '2000']])
        ->and(askSigma($this->fake, 'select product_names, product_ids from balance_transactions_product_enrichment'))->toBe([['product_names' => 'Mug', 'product_ids' => $product->id]])
        ->and(askSigma($this->fake, 'select user_facing_payment_category as category, attributed_session from payment_intents_with_attributed_sessions order by 1'))->toBe([['category' => 'one_time', 'attributed_session' => $session->id], ['category' => '', 'attributed_session' => '']])
        ->and(askSigma($this->fake, 'select mode, succeeded_at is not null as is_paid from checkout_session_interactions'))->toBe([['mode' => 'payment', 'is_paid' => 'true']])
        ->and(askSigma($this->fake, "select elapsed_month, currency, gross_volume from gross_volume_by_customer_cohort where payment_record_scope = 'without_payment_records'"))->toBe([['elapsed_month' => '0', 'currency' => 'gbp', 'gross_volume' => '2000']]);
});

it('reads meters and what was used in each hour', function () {
    $meter = stripe()->billing->meters->create(['display_name' => 'Calls', 'event_name' => 'calls', 'default_aggregation' => ['formula' => 'sum']]);
    $customer = stripe()->customers->create();
    $hour = intdiv(time(), 3600) * 3600 - 7200;
    foreach ([[3, 10], [4, 20], [5, 3700]] as [$value, $at]) {
        stripe()->billing->meterEvents->create(['event_name' => 'calls', 'payload' => ['stripe_customer_id' => $customer->id, 'value' => (string) $value], 'timestamp' => $hour + $at]);
    }

    expect(askSigma($this->fake, 'select id, status, default_aggregation_formula as formula, customer_mapping_type as mapping, deactivated is null as is_on from billing_meters'))->toBe([['id' => $meter->id, 'status' => 'ACTIVE', 'formula' => 'SUM', 'mapping' => 'BY_ID', 'is_on' => 'true']])
        ->and(askSigma($this->fake, 'select customer_id, value_grouping_window as size, to_unixtime(start_time) as start, aggregated_value as used from billing_meter_event_summaries order by 3'))->toBe([
            ['customer_id' => $customer->id, 'size' => 'HOUR', 'start' => json_encode((float) $hour).'.0', 'used' => '7.0'],
            ['customer_id' => $customer->id, 'size' => 'HOUR', 'start' => json_encode((float) $hour + 3600).'.0', 'used' => '5.0'],
        ]);
})->skip(! Version::has('Billing\Meter'), 'Meters are newer than this version.');

/** @link https://docs.stripe.com/api/payment-record/report-payment */
function sellElsewhere(int $amount, string $customer): object
{
    return stripe()->paymentRecords->reportPayment([
        'amount_requested' => ['value' => $amount, 'currency' => 'gbp'], 'initiated_at' => time(), 'outcome' => 'guaranteed', 'guaranteed' => ['guaranteed_at' => time()], 'customer_details' => ['customer' => $customer],
        'payment_method_details' => ['type' => 'custom', 'custom' => ['display_name' => 'Cash']], 'processor_details' => ['type' => 'custom', 'custom' => ['payment_reference' => 'till-7']], 'metadata' => ['shop' => 'Leeds'],
    ]);
}

// Which columns are empty was read in rows of Stripe test mode on 2026-12-30.
it('has the records of payments, also of those that were made elsewhere', function () {
    $customer = stripe()->customers->create(['email' => 'ada@example.com']);
    sell(400); // Only a payment with a shared token has a record of its own.
    $token = stripe()->request('post', '/v1/test_helpers/shared_payment/granted_tokens', ['payment_method' => 'pm_card_visa', 'usage_limits' => ['currency' => 'gbp', 'max_amount' => 5000, 'expires_at' => time() + 3600]], [])->id;
    $sold = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'confirm' => true, 'customer' => $customer->id, 'metadata' => ['order' => '7'], 'payment_method_data' => ['shared_payment_granted_token' => $token]]);
    stripe()->refunds->create(['payment_intent' => $sold->id, 'amount' => 300]);
    sellElsewhere(2500, $customer->id);
    $charge = stripe()->charges->retrieve($sold->latest_charge);

    expect(askSigma($this->fake, 'select reported_by, processor_type, processor_custom_payment_reference as reference, processor_stripe_charge as charge, amount_value, amount_refunded_value as refunded, amount_failed_currency as failed, payment_method_details_type as type, payment_method_details_card_last4 as last4, capture_method from payment_records order by amount_value'))->toBe([
        ['reported_by' => 'stripe', 'processor_type' => 'stripe', 'reference' => '', 'charge' => $charge->id, 'amount_value' => '1000', 'refunded' => '300', 'failed' => '', 'type' => 'card', 'last4' => '4242', 'capture_method' => $sold->capture_method],
        ['reported_by' => 'self', 'processor_type' => 'custom', 'reference' => 'till-7', 'charge' => '', 'amount_value' => '2500', 'refunded' => '', 'failed' => '', 'type' => 'custom', 'last4' => '', 'capture_method' => ''],
    ])
        ->and(askSigma($this->fake, 'select a.customer_details_id = r.customer_details_customer as is_same, a.is_latest_payment_attempt_record as is_latest from payment_attempt_records a join payment_records r on r.id = a.payment_record_id'))->toBe([['is_same' => 'true', 'is_latest' => 'true'], ['is_same' => 'true', 'is_latest' => 'true']])
        ->and(askSigma($this->fake, 'select balance_transaction_id as id from payment_attempt_records_balance_transactions'))->toBe([['id' => $charge->balance_transaction]])
        ->and(askSigma($this->fake, 'select m.key, m.value from payment_records_metadata m order by 1'))->toBe([['key' => 'order', 'value' => '7'], ['key' => 'shop', 'value' => 'Leeds']])
        ->and(askSigma($this->fake, 'select key from payment_attempt_records_metadata order by 1'))->toBe([['key' => 'order'], ['key' => 'shop']])
        ->and(askSigma($this->fake, 'select payment_record_scope as scope, gross_volume from gross_volume_by_customer_cohort order by 1'))->toBe([['scope' => 'with_payment_records', 'gross_volume' => '3500'], ['scope' => 'without_payment_records', 'gross_volume' => '1000']]);
})->skip(fn (): bool => ! Version::has('PaymentRecord'), 'Payment records are newer than this version.');

it('says what the rules of Radar decided', function () {
    $block = $this->fake->hasRadarRule('Block if :amount_in_gbp: > 100');
    $error = thrownBy(fn () => sell(20000));
    sell(500);
    thrownBy(fn () => sell(600, ['payment_method' => 'pm_card_radarBlock']));

    expect(askSigma($this->fake, 'select action, rule_id, charge_id is not null as has_charge, payment_intent_id as payment, rule_override_by_allow_rule as overrides from rule_decisions order by rule_id'))->toEqualCanonicalizing([
        ['action' => 'block', 'rule_id' => 'block_if_high_fraud_dispute_score', 'has_charge' => 'true', 'payment' => '', 'overrides' => 'false'],
        ['action' => 'block', 'rule_id' => $block, 'has_charge' => 'true', 'payment' => '', 'overrides' => 'false'],
    ])
        ->and(askSigma($this->fake, 'select id from rule_decisions where charge_id = \''.$error->getError()->charge.'\''))->toBe([['id' => 'srd_'.substr($error->getError()->charge, 3)]]);
});

// The smallest unit of one currency for the smallest of another. Checked in Stripe test mode on 2026-12-30: 1.62687 yen for a cent.
it('has the exchange rates of the test for each day', function () {
    $this->fake->hasExchangeRate('usd', 'jpy', '160');
    $this->fake->hasExchangeRate('usd', 'gbp', '0.8');

    expect(askSigma($this->fake, "select buy_currency, exchange_rate from exchange_rate_daily_averages where sell_currency = 'usd' and date = date_trunc('day', now()) order by 1"))->toBe([
        ['buy_currency' => 'gbp', 'exchange_rate' => '0.8'], ['buy_currency' => 'jpy', 'exchange_rate' => '1.6'], ['buy_currency' => 'usd', 'exchange_rate' => '1.0'],
    ])
        ->and(askSigma($this->fake, "select distinct cast(json_extract(buy_currency_exchange_rates, '$.gbp') as double) as rate from exchange_rates_from_usd"))->toBe([['rate' => '0.8']]);
});

it('has what Radar thought of payments elsewhere, and the pauses in schedules', function () {
    if (! Version::has('Radar\\PaymentEvaluation')) {
        $this->markTestSkipped('Payment evaluations are newer than this version.');
    }
    stripe()->radar->paymentEvaluations->create([
        'customer_details' => ['email' => 'jenny@example.com'],
        'payment_details' => ['amount' => 2000, 'currency' => 'gbp', 'payment_method_details' => ['payment_method' => 'pm_card_riskLevelHighest']],
    ]);

    expect(askSigma($this->fake, 'select recommended_action as action, fraudulent_payment_score as score, fraudulent_payment_risk_level as level, amount, customer_email as email from payment_evaluations'))
        ->toBe([['action' => 'block', 'score' => '80.0', 'level' => 'highest', 'amount' => '2000', 'email' => 'jenny@example.com']]);

    onlySince('2026-10-28.endive');
    $subscription = subscribe();
    stripe()->subscriptionSchedules->create(['from_subscription' => $subscription->id, 'pause_schedules' => [['pause' => ['pause_at' => ['type' => 'timestamp', 'timestamp' => $subscription->items->data[0]->current_period_end]]]]]);

    expect(askSigma($this->fake, 'select pause_status, pause_invoicing_behavior as invoicing, pause_unused_time_from as unused, resume_status, resume_at from subscription_schedule_pause_schedules'))
        ->toBe([['pause_status' => 'scheduled', 'invoicing' => 'pending_invoice_item', 'unused' => 'pause_at', 'resume_status' => '', 'resume_at' => '']]);
});
