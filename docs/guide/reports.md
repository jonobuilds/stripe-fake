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

The result of a report is a file. Give its content as CSV, and the file has the right size:

```php
$stripe->reportRun($run->id)->succeeds("category,net_amount\ncharge,10.00\n");

$client->reporting->reportRuns->retrieve($run->id)->result->size; // 33
```

::: warning The file cannot be downloaded
The fake knows the file, but serves no content at its `url`. Fake that download in the way that you fake other HTTP requests.
:::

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
$event = $stripe->runScheduledQuery('Payments', 'select id from charges', "id\nch_1\n");

$event->type; // sigma.scheduled_query_run.created
```

For a query that fails, say why:

```php
$stripe->runScheduledQuery('Payments', 'select id from charges', error: 'The query took too long.');
```

The fake does not run the SQL. This part follows Stripe's documentation only.

## What is not supported

- What is in a report. Your test gives the CSV, and the fake only counts its size. A file is downloaded from `files.stripe.com`, which stripe-php does not do.
- Saved queries of Sigma, for which stripe-php has no method, and running SQL.
