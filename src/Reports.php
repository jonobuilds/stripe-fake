<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use stdClass;

/**
 * Financial reports, and the queries that Sigma runs on a schedule.
 *
 * Reports were checked in Stripe test mode on 2026-12-29. Sigma follows the documentation, because test mode does not have it.
 *
 * @internal
 *
 * @link https://docs.stripe.com/reports/api
 * @link https://docs.stripe.com/sigma/scheduled-queries
 */
final readonly class Reports implements Deadlines, Endpoints
{
    private const RUN = 'reporting.report_run';

    private const TYPE = 'reporting.report_type';

    private const QUERY = 'scheduled_query_run';

    private const PATH = '/v1/reporting/report_';

    /** The first moment that the fake has reports about: 2020-01-01. */
    private const SINCE = 1577836800;

    /** How long a report takes when a test lets time pass. Stripe says minutes. */
    private const SECONDS = 60;

    private const YEAR = 365 * 86400;

    public function __construct(private Library $library, private Events $events, private Files $files) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            ...(new Resource(
                $this->library, $this->events, self::RUN, self::PATH.'runs', 'frr', 'report_run',
                create: fn (array $given, RecordedRequest $request): array => $this->ask($given, $request->account()), called: 'reporting report run',
            ))->routes(),
            ...(new Resource(
                $this->library, $this->events, self::QUERY, '/v1/sigma/scheduled_query_runs', 'sqr', 'scheduled_query_run',
                create: fn (array $given): array => $given, without: ['create'], called: 'scheduled query run',
            ))->routes(),
            'GET '.self::PATH.'types' => function (RecordedRequest $request, ApiVersion $version): Response {
                Input::read($request, $version, 'GET '.self::PATH.'types');
                $types = array_map(fn (string $id): array => $this->type($id, $request->account())->toArray($version), array_keys(ReportTypes::ALL));

                return new Response(200, ['object' => 'list', 'data' => $types, 'has_more' => false, 'url' => self::PATH.'types']);
            },
            'GET '.self::PATH.'types/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                Input::read($request, $version, 'GET '.self::PATH.'types/{id}');
                if (! isset(ReportTypes::ALL[$id])) {
                    throw StripeError::noSuch(404, 'report type', $id, 'report_type');
                }

                return new Response(200, $this->type($id, $request->account())->toArray($version));
            },
        ];
    }

    /** A report is ready after a while. */
    public function deadlines(): array
    {
        $deadlines = [];
        foreach ($this->library->everywhere(self::RUN) as $run) {
            if ($run->text('status') === 'pending') {
                $deadlines[] = [$run->created + self::SECONDS, fn () => $this->finish($run, '')];
            }
        }

        return $deadlines;
    }

    public function named(string $id): ?Record
    {
        return $this->library->onAnyAccount(self::RUN, $id);
    }

    public function finish(Record $run, string $csv): void
    {
        $this->change($run, [
            'status' => 'succeeded',
            'succeeded_at' => Clock::now(),
            'result' => $this->files->make($run->account, 'finance_report_run', "{$run->id}.csv", "FinanceReportRun {$run->id}", strlen($csv), Clock::now() + self::YEAR),
        ], 'succeeded');
    }

    public function fail(Record $run, string $message): void
    {
        $this->change($run, ['status' => 'failed', 'error' => $message], 'failed');
    }

    /** Sigma ran a query that someone scheduled in the dashboard. Without an error it has a result. */
    public function runQuery(string $title, string $sql, string $csv, ?string $error): void
    {
        $this->events->begin();
        $id = Id::make('sqr');
        $run = $this->library->add(new Record(self::QUERY, $id, null, [
            'data_load_time' => Clock::now() - Clock::now() % 86400,
            'file' => $error === null ? $this->files->make(null, 'sigma_scheduled_query', "{$id}.csv", $title, strlen($csv), null) : null,
            'result_available_until' => Clock::now() + self::YEAR,
            'sql' => $sql,
            'status' => $error === null ? 'completed' : 'failed',
            'title' => $title,
        ] + ($error === null ? [] : ['error' => ['message' => $error]])));
        $this->events->afterwards(function () use ($run): void {
            $this->events->record('sigma.scheduled_query_run.created', $run);
        });
    }

    /**
     * @link https://docs.stripe.com/api/reporting/report_run/create
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function ask(array $given, ?string $account): array
    {
        $name = is_string($given['report_type'] ?? null) ? $given['report_type'] : '';
        $needed = ReportTypes::ALL[$name][3] ?? throw StripeError::rule("There is no report type {$name}.", 'report_type');
        $asked = is_array($given['parameters'] ?? null) ? $given['parameters'] : [];
        foreach (['interval_start', 'interval_end'] as $end) {
            if (isset($asked[$end]) && ! in_array($end, $needed, true)) {
                throw StripeError::rule("Reports of the type {$name} have no parameters[{$end}].", "parameters[{$end}]");
            }
        }
        foreach ($needed as $end) {
            if (! isset($asked[$end])) {
                throw StripeError::missingParameter("parameters[{$end}]");
            }
        }
        if (is_string($asked['payout'] ?? null) && $this->library->record('payout', $asked['payout'], $account) === null) {
            throw StripeError::noSuch(400, 'payout', $asked['payout'], 'parameters[payout]');
        }
        foreach (array_reverse($needed) as $end) {
            if ($asked[$end] < self::SINCE || $asked[$end] > self::until()) {
                throw StripeError::rule('The fake has data from '.gmdate('Y-m-d H:i:s', self::SINCE).' UTC until '.gmdate('Y-m-d H:i:s', self::until())." UTC, and {$end} is not in it.", "parameters.{$end}");
            }
        }

        return ['report_type' => $name, 'parameters' => $asked === [] ? new stdClass : $asked, 'status' => 'pending'];
    }

    private function type(string $id, ?string $account): Record
    {
        [$name, $version, $columns] = ReportTypes::ALL[$id];

        return new Record(self::TYPE, $id, $account, [
            'data_available_end' => self::until(),
            'data_available_start' => self::SINCE,
            'default_columns' => $columns,
            'name' => $name,
            'updated' => self::until(),
            'version' => $version,
        ]);
    }

    /** @param  array<string, mixed>  $values */
    private function change(Record $run, array $values, string $event): void
    {
        $run->values = [...$run->values, ...$values];
        $this->events->afterwards(function () use ($run, $event): void {
            $this->events->record(self::RUN.".{$event}", $run); // Stripe does not say what changed.
        });
    }

    /** The end of the last whole hour. */
    private static function until(): int
    {
        return Clock::now() - Clock::now() % 3600;
    }
}
