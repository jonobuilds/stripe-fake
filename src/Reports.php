<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use DateTimeZone;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use stdClass;

/**
 * Financial reports, and the queries that Sigma runs on a schedule.
 *
 * Reports were checked in Stripe test mode on 2026-12-29. A scheduled query follows the documentation, and running its SQL was compared with Stripe on 2026-12-30.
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

    /** What a test said about the data of a report type. */
    private const DATA = '_report_data';

    private const QUERY = 'scheduled_query_run';

    private const SAVED = 'sigma.sigma_api_query';

    private const PATH = '/v1/reporting/report_';

    /** The first moment that the fake has reports about: 2020-01-01. */
    private const SINCE = 1577836800;

    /** How long a report takes when a test lets time pass. Stripe says minutes. */
    private const SECONDS = 60;

    private const YEAR = 365 * 86400;

    public function __construct(private Library $library, private Events $events, private Files $files, private ReportContents $contents, private Sigma $sigma) {}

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
            'POST /v1/sigma/saved_queries/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                $query = $this->library->record(self::SAVED, $id, $request->account()) ?? throw StripeError::noSuch(404, 'reportingqueryfile', $id, 'id');
                $given = Parameters::read($request, $version, '', ['expand', 'name', 'sql'], ['expand', 'name', 'sql']); // stripe-php has no method for it, but Stripe's reference has.
                $query->values = [...$query->values, 'name' => $given->string('name') ?? $query->text('name'), 'sql' => $given->string('sql') ?? $query->text('sql')];

                return new Response(200, ['id' => $id, 'object' => self::SAVED, 'created' => $query->created, 'livemode' => false, ...$query->values]);
            },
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
                $deadlines[] = [$run->created + self::SECONDS, fn () => $this->finish($run)];
            }
        }

        return $deadlines;
    }

    public function named(string $id): ?Record
    {
        return $this->library->onAnyAccount(self::RUN, $id);
    }

    /** @param  string|null  $csv  What is in it. Worked out from the test when null, as far as the fake knows the type of report. */
    public function finish(Record $run, ?string $csv = null): void
    {
        $csv ??= $this->contents->of($run);
        $this->change($run, [
            'status' => 'succeeded',
            'succeeded_at' => Clock::now(),
            'result' => $this->files->make($run->account, 'finance_report_run', "{$run->id}.csv", "FinanceReportRun {$run->id}", $csv, Clock::now() + self::YEAR),
        ], 'succeeded');
    }

    public function fail(Record $run, string $message): void
    {
        $this->change($run, ['status' => 'failed', 'error' => $message], 'failed');
    }

    /** Sigma ran a query that someone scheduled in the dashboard. Without an error it has a result. */
    public function runQuery(string $title, string $sql, ?string $csv, ?string $error): void
    {
        $csv ??= $error === null ? $this->sigma->run($sql, null) : '';
        $this->events->begin();
        $id = Id::make('sqr');
        $run = $this->library->add(new Record(self::QUERY, $id, null, [
            'data_load_time' => Clock::now() - Clock::now() % 86400,
            'file' => $error === null ? $this->files->make(null, 'sigma_scheduled_query', "{$id}.csv", $title, $csv, null) : null,
            'result_available_until' => Clock::now() + self::YEAR,
            'sql' => $sql,
            'status' => $error === null ? 'completed' : 'failed',
            'title' => $title,
        ] + ($error === null ? [] : ['error' => ['message' => $error]])));
        $this->events->afterwards(function () use ($run): void {
            $this->events->record('sigma.scheduled_query_run.created', $run);
        });
    }

    /** Someone saved a query in the dashboard. */
    public function saveQuery(string $name, string $sql): string
    {
        return $this->library->add(new Record(self::SAVED, Id::make('qry'), null, ['name' => $name, 'sql' => $sql]))->id;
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
        if (is_string($asked['payout'] ?? null) && $this->library->record('payout', $asked['payout'], $account) === null) {
            throw StripeError::noSuch(400, 'payout', $asked['payout'], 'parameters[payout]');
        }
        if (is_string($asked['connected_account'] ?? null) && $this->library->onAnyAccount('account', $asked['connected_account']) === null) {
            throw StripeError::noSuch(400, 'account', $asked['connected_account'], 'parameters[connected_account]');
        }
        self::ensureTaken($name, $asked);
        if (str_contains($name, '.by_id.')) {
            $needed = str_starts_with($name, 'connected_account') ? ['connected_account', 'payout'] : ['payout'];
        }
        foreach ($needed as $end) {
            if (! isset($asked[$end])) {
                throw StripeError::missingParameter("parameters[{$end}]");
            }
        }
        [$since, $until] = $this->data($name);
        foreach (array_intersect(array_reverse($needed), ['interval_start', 'interval_end']) as $end) {
            if ($asked[$end] < $since || $asked[$end] > $until) {
                throw StripeError::rule('The fake has data from '.gmdate('Y-m-d H:i:s', $since).' UTC until '.gmdate('Y-m-d H:i:s', $until)." UTC, and {$end} is not in it.", "parameters.{$end}");
            }
        }
        if (isset($asked['interval_start'], $asked['interval_end']) && $asked['interval_start'] >= $asked['interval_end']) {
            throw StripeError::rule('parameters.interval_start has to be before parameters.interval_end.');
        }

        return ['report_type' => $name, 'parameters' => $asked === [] ? new stdClass : $asked, 'status' => 'pending'];
    }

    /**
     * What a report takes, and which columns it can have. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/reports/report-types
     *
     * @param  array<array-key, mixed>  $asked
     */
    private static function ensureTaken(string $name, array $asked): void
    {
        /** @var array<string, array{string|null, string}> $known */
        static $known = require __DIR__.'/report-columns.php';
        [$takes, $columns] = $known[$name];
        $given = array_filter(is_array($asked['columns'] ?? null) ? $asked['columns'] : [], is_string(...));
        $unknown = array_filter($given, fn (string $column): bool => ! in_array(preg_replace('/\[.+]$/s', '[key]', $column), explode('|', $columns), true)); // Any key of the metadata.
        if ($unknown !== []) {
            throw StripeError::rule("Reports of the type {$name} have no columns called \"".implode('", "', $unknown).'". They can have: '.str_replace('|', ', ', $columns).'.');
        }
        if (is_string($asked['timezone'] ?? null) && ! in_array($asked['timezone'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw StripeError::refusedValue("'{$asked['timezone']}' is not a time zone. Send one such as Europe/London.", 'parameters[timezone]');
        }
        foreach ($takes === null ? [] : array_diff(array_keys($asked), explode(' ', $takes)) as $parameter) {
            throw StripeError::rule("Reports of the type {$name} do not take parameters[{$parameter}].", "parameters[{$parameter}]");
        }
    }

    /** @return array{int, int} The first and the last moment that there is data about. */
    private function data(string $type): array
    {
        $set = $this->library->onAnyAccount(self::DATA, $type)->values ?? [];

        return [is_int($set['from'] ?? null) ? $set['from'] : self::SINCE, is_int($set['until'] ?? null) ? $set['until'] : self::until()];
    }

    public function setData(string $type, int $from, ?int $until): void
    {
        if ($from >= ($until ?? self::until())) {
            throw new StripeFakeException('The data of a report ends after it begins.');
        }
        $this->events->begin();
        $this->library->add(new Record(self::DATA, $type, null, ['from' => $from, 'until' => $until]));
        $this->events->afterwards(function () use ($type): void {
            $this->events->record(self::TYPE.'.updated', $this->type($type, null));
        });
    }

    private function type(string $id, ?string $account): Record
    {
        [$since, $until] = $this->data($id);
        [$name, $version, $columns] = ReportTypes::ALL[$id];

        return new Record(self::TYPE, $id, $account, [
            'data_available_end' => $until,
            'data_available_start' => $since,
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
