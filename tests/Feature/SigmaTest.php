<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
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
