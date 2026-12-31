---
description: Test Stripe's financial reports and the scheduled queries of Sigma, without waiting for either.
---

# Reports and Sigma

## Introduction <Badge type="info" text="Since 0.12.0" />

Stripe makes [financial reports](https://docs.stripe.com/reports/api) in the background. Your application asks for one, and a webhook says when it is ready. In a test, the `reportRun` method decides when that is:

```php
$run = $client->reporting->reportRuns->create([
    'report_type' => 'balance.summary.1',
    'parameters' => ['interval_start' => $monday, 'interval_end' => $tuesday],
]);

$run->status; // pending

$event = $stripe->reportRun($run->id)->succeeds();

$event->type; // reporting.report_run.succeeded
```

A report also becomes ready by itself, a minute after the request, when [time passes](/guide/time).

## The file of a report

The result of a report is a CSV file <Badge type="info" text="Since 0.14.0" />. The fake fills it with what happened in the test:

```php
$run = $client->reporting->reportRuns->retrieve($run->id);

$stripe->fileContent($run->result->id);
// "category","description","net_amount","currency"
// "starting_balance","Starting balance (2026-12-28)","0.00",
```

This works for the reports about the balance, payouts and tax, also those about connected accounts. To test with other rows, give the CSV yourself:

```php
$stripe->reportRun($run->id)->succeeds("category,net_amount\ncharge,10.00\n");
```

The `url` of the file gives that content back to a request through stripe-php's HTTP client, and on the [local server](/guide/local-server#uploading-files). If your code downloads it with another client, such as Guzzle, fake that request in the way that you fake others.

## What a report takes <Badge type="info" text="Since 0.14.0" />

The fake refuses a column that the report does not have, a parameter that it does not take, and an interval that ends before it starts. All of that was compared with Stripe test mode, for all 91 types of report.

There is data from 2020 until the last whole hour. At Stripe it begins on the day that your account was made. To test that, say when:

```php
$stripe->reportType('balance.summary.1')->hasData(from: strtotime('2026-12-01'));
```

## Reports that fail

```php
$stripe->reportRun($run->id)->fails('No data.');

$client->reporting->reportRuns->retrieve($run->id)->error; // No data.
```

## Sigma

A [scheduled query](https://docs.stripe.com/sigma/scheduled-queries) of Sigma is written in the Dashboard, and runs without a request from your application. The `runScheduledQuery` method runs one:

```php
$event = $stripe->runScheduledQuery('Sales', <<<'SQL'
    select date_trunc('day', created) as day, sum(amount) / 100.0 as total
    from charges
    where currency = 'gbp' and paid
    group by 1
    SQL);

$event->type; // sigma.scheduled_query_run.created
$stripe->fileContent($event->decoded()->data->object->file->id); // the CSV
```

### What the query reads <Badge type="info" text="Since 0.14.0" />

The fake runs the SQL on what happened in the test. It needs the PHP extension `sqlite3`. The programs of the npm package have it from version 0.5.0 on.

202 of Stripe's 256 tables have rows, such as `charges`, `payment_records`, `rule_decisions`, `balance_transactions`, `subscriptions`, `subscription_item_change_events`, `invoices` and `tax_transactions`. Stripe's SQL is that of Trino, and the fake translates it, with functions such as `x -> x + 1`, maps, `UNNEST`, `LATERAL` and `GROUP BY ROLLUP`. About 280 expressions and 50 whole queries were compared with Stripe test mode, and the tests of the fake repeat that.

When the fake cannot run a query, the test stops with the reason: a table or a column that it cannot fill, or a function that it does not know. Then say what the query gives:

```php
$stripe->runScheduledQuery('Sales', $sql, "day,total\n2026-12-28,35.00\n");
```

The fake is less strict than Stripe. It can run a query that Stripe refuses, for example one that compares a number with a text. `select *` shows a column that the fake cannot fill as empty.

The tables of exchange rates have the rates that your test gave with `hasExchangeRate()` or `settlesIn()`, the same for every day from the first payment to today.

### Queries that fail

```php
$stripe->runScheduledQuery('Sales', $sql, error: 'The query took too long.');
```

### Saved queries <Badge type="info" text="Since 0.14.0" />

Your application can change a query that someone saved in the Dashboard. stripe-php has no method for it, so send the request yourself:

```php
$id = $stripe->hasSavedQuery('Sales', 'select id from charges');

$client->rawRequest('post', "/v1/sigma/saved_queries/{$id}", ['sql' => 'select id, amount from charges']);
```

## What is not supported

- Rows for the reports whose columns Stripe does not explain: exports, the balance of financial accounts, pay-ins, the product catalogue and `tax.transactions.summarized`. They have only the names of the columns, unless your test gives the CSV.
- The other 54 tables of Sigma. They are about products that the fake does not have, such as Capital, revenue recognition and orders of Terminal readers, or Stripe does not explain them.
- `TABLESAMPLE`, which gives other rows each time, `IGNORE NULLS`, which SQLite does not have, `nan()`, `word_stem()`, and `typeof()` of an array, a map or a time.
