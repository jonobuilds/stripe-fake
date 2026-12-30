<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\InvalidRequestException;
use Stripe\Reporting\ReportRun;

/*
 * Financial reports: https://docs.stripe.com/reports/api, and Sigma: https://docs.stripe.com/sigma/scheduled-queries
 * A story compares reports with Stripe. Sigma follows the documentation, because test mode does not have it.
 */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

function report(): ReportRun
{
    $day = intdiv(time(), 86400) * 86400 - 2 * 86400;

    return stripe()->reporting->reportRuns->create(['report_type' => 'balance.summary.1', 'parameters' => ['interval_start' => $day, 'interval_end' => $day + 86400]]);
}

it('makes a report', function () {
    $run = report();
    expect($run->status)->toBe('pending')->and($run->result)->toBeNull();

    $event = $this->fake->reportRun($run->id)->succeeds("category,net_amount\ncharge,10.00\n");

    $run = stripe()->reporting->reportRuns->retrieve($run->id);
    expect($event->type)->toBe('reporting.report_run.succeeded')
        ->and($run->status)->toBe('succeeded')
        ->and($run->result->object)->toBe('file')
        ->and($run->result->size)->toBe(33)
        ->and($run->result->purpose)->toBe('finance_report_run')
        ->and(stripe()->files->retrieve($run->result->id)->filename)->toBe("{$run->id}.csv");
});

it('fails to make a report', function () {
    $run = report();
    $this->fake->reportRun($run->id)->fails('No data.');

    expect(stripe()->reporting->reportRuns->retrieve($run->id)->error)->toBe('No data.')
        ->and(fn () => $this->fake->reportRun($run->id)->succeeds())->toThrow(StripeFakeException::class, 'status is failed')
        ->and(fn () => $this->fake->reportRun('frr_nope'))->toThrow(StripeFakeException::class, 'no report run');
});

it('makes a report by itself when time passes', function () {
    $run = report();
    $this->fake->timePasses('5 minutes');

    expect(stripe()->reporting->reportRuns->retrieve($run->id)->status)->toBe('succeeded');
});

it('knows the report types of Stripe', function () {
    $types = stripe()->reporting->reportTypes->all()->data;

    expect($types)->toHaveCount(91)
        ->and(stripe()->reporting->reportTypes->retrieve('balance.summary.1')->default_columns)->toBe(['category', 'description', 'net_amount', 'currency']);
});

it('runs a scheduled query', function () {
    $event = $this->fake->runScheduledQuery('Payments', 'select id from charges', "id\nch_1\n");
    $id = $event->decoded()->data->object->id;

    $run = stripe()->sigma->scheduledQueryRuns->retrieve($id);
    expect($event->type)->toBe('sigma.scheduled_query_run.created')
        ->and($run->status)->toBe('completed')
        ->and($run->sql)->toBe('select id from charges')
        ->and($run->file->size)->toBe(8);

    $this->fake->runScheduledQuery('Broken', 'select', error: 'Syntax error.');
    expect(stripe()->sigma->scheduledQueryRuns->all()->data[0]->error->message)->toBe('Syntax error.');
});

it('refuses a report that Stripe does not make', function (array $params, string $problem, string $type = 'balance.summary.1') {
    $day = intdiv(time(), 86400) * 86400 - 2 * 86400;
    $ask = fn () => stripe()->reporting->reportRuns->create(['report_type' => $type, 'parameters' => array_filter($params + ['interval_start' => $day, 'interval_end' => $day + 86400])]);

    expect($ask)->toThrow(InvalidRequestException::class, $problem);
})->with([
    'an unknown column' => [['columns' => ['currency', 'nonsense']], '"nonsense"'],
    'a parameter it does not take' => [['reporting_category' => 'charge'], 'do not take parameters[reporting_category]'],
    'an end before the start' => [['interval_start' => 1600000000, 'interval_end' => 1600000000], 'before'],
    'no payout' => [['interval_start' => null, 'interval_end' => null], 'parameters[payout]', 'payout_reconciliation.by_id.itemized.4'],
]);

it('says since when there is data', function () {
    $day = intdiv(time(), 86400) * 86400;
    $event = $this->fake->reportType('balance.summary.1')->hasData($day - 86400);

    expect($event->type)->toBe('reporting.report_type.updated')
        ->and(stripe()->reporting->reportTypes->retrieve('balance.summary.1')->data_available_start)->toBe($day - 86400)
        ->and(fn () => report())->toThrow(InvalidRequestException::class, 'interval_start')
        ->and(fn () => $this->fake->reportType('nope'))->toThrow(StripeFakeException::class, 'no report type');
});
