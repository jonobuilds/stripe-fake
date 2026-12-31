<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use SQLite3;
use Throwable;

/**
 * Runs a query for Sigma on what is in the fake.
 *
 * The tables that the query names are made in a database in memory, for this query only.
 *
 * @internal
 *
 * @link https://docs.stripe.com/stripe-data/write-queries
 */
final readonly class Sigma
{
    private const TYPES = ['b' => 'BOOLEAN', 'd' => 'REAL', 'i' => 'INTEGER', 's' => 'TEXT', 't' => 'TIMESTAMP TEXT COLLATE moment'];

    public function __construct(private Library $library, private Accounts $accounts, private TaxEntries $tax, private ExchangeRateList $rates) {}

    /** What a query gives, as the CSV that Stripe makes. */
    public function run(string $sql, ?string $account): string
    {
        if (! class_exists(SQLite3::class)) {
            throw new StripeFakeException('To run a query for Sigma, the fake needs the PHP extension sqlite3. Install it, or say what the query gives in the csv argument.');
        }
        $precision = ini_set('serialize_precision', '-1'); // So that 0.1 is not written as 0.10000000000000001.
        try {
            return $this->answer($sql, $account);
        } catch (Throwable $error) {
            throw new StripeFakeException("stripe-fake cannot run this query for Sigma: {$error->getMessage()}. When the query is right, say what it gives in the csv argument.", previous: $error);
        } finally {
            ini_set('serialize_precision', (string) $precision);
        }
    }

    private function answer(string $sql, ?string $account): string
    {
        $schema = self::schema();
        $query = SigmaSql::read($sql);
        $columns = [];
        foreach ($query['tables'] as $table) {
            if (! array_key_exists($table, $schema)) {
                throw new StripeFakeException("Sigma has no table '{$table}'");
            }
            $columns[$table] = $schema[$table] ?? throw new StripeFakeException("the fake has nothing for the table '{$table}'");
        }
        $this->ensureKnown($query['names'], $columns);
        $database = new SQLite3(':memory:');
        $database->enableExceptions(true);
        (new SigmaFunctions($database))->register();
        $database->exec('PRAGMA case_sensitive_like = ON');
        $tables = new SigmaTables($this->library, $account, $account ?? $this->accounts->ownId(), new SigmaTax($this->tax, $account), $this->rates);
        foreach ($columns as $table => $types) {
            $this->fill($database, $table, $types, $tables->rows($table, array_map(fn (string $type): string => ltrim($type, '!'), $types)));
        }
        $switches = self::ofType('b', $columns);
        $result = $database->query(SigmaSql::translate($sql, Clock::now(), $switches, self::ofType('t', $columns)));
        if ($result === false) {
            throw new StripeFakeException($database->lastErrorMsg());
        }
        $names = array_map($result->columnName(...), range(0, $result->numColumns() - 1));
        $csv = ReportContents::line(array_map(strval(...), $names));
        while (is_array($row = $result->fetchArray(SQLITE3_NUM))) {
            $csv .= ReportContents::line(array_map(fn (mixed $value, string|false $name): ?string => self::cell($value, $switches[(string) $name] ?? false), $row, $names));
        }

        return $csv;
    }

    /**
     * The columns that have a type in every table that has them.
     *
     * @param  array<string, array<string, string>>  $columns
     * @return array<string, true>
     */
    private static function ofType(string $wanted, array $columns): array
    {
        $is = [];
        foreach ($columns as $types) {
            foreach ($types as $name => $type) {
                $is[$name] = ($is[$name] ?? true) && ltrim($type, '!') === $wanted;
            }
        }

        return array_fill_keys(array_keys(array_filter($is)), true);
    }

    /**
     * What the fake does not know may not look like something that is empty.
     *
     * @param  array<string, string>  $names
     * @param  array<string, array<string, string>>  $columns
     */
    private function ensureKnown(array $names, array $columns): void
    {
        foreach ($names as $name => $_) {
            $types = array_filter(array_map(fn (array $types): ?string => $types[$name] ?? null, $columns));
            if ($types !== [] && array_filter($types, fn (string $type): bool => $type[0] !== '!') === []) {
                throw new StripeFakeException("the fake does not know the column '{$name}' of the table '".array_key_first($types)."'");
            }
        }
    }

    /**
     * @param  array<string, string>  $types
     * @param  list<array<string, float|int|string|null>>  $rows
     */
    private function fill(SQLite3 $database, string $table, array $types, array $rows): void
    {
        $database->exec("CREATE TABLE `{$table}` (".implode(', ', array_map(fn (string $name, string $type): string => "`{$name}` ".self::TYPES[ltrim($type, '!')], array_keys($types), $types)).')');
        $insert = $database->prepare("INSERT INTO `{$table}` VALUES (".implode(', ', array_fill(0, count($types), '?')).')');
        if ($insert === false) {
            throw new StripeFakeException($database->lastErrorMsg());
        }
        foreach ($rows as $row) {
            foreach (array_values($row) as $place => $value) {
                $insert->bindValue($place + 1, $value);
            }
            $insert->execute();
            $insert->reset();
        }
    }

    private static function cell(mixed $value, bool $isSwitch): ?string
    {
        return match (true) {
            $value === null => null,
            $isSwitch && is_int($value) => $value === 1 ? 'true' : 'false',
            is_float($value) && is_infinite($value) => '0.0', // Checked in Stripe test mode on 2026-12-30.
            is_float($value) => str_contains($text = (string) json_encode($value), '.') ? $text : "{$text}.0",
            is_string($value) => preg_replace('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{3}) [A-Z]\S*$/', '$1', $value), // Without the name of the zone. Checked in Stripe test mode on 2026-12-30.
            default => is_scalar($value) ? (string) $value : null,
        };
    }

    /** @return array<string, array<string, string>|null> The type of every column of every table. */
    private static function schema(): array
    {
        /** @var array<string, array<string, string>|null>|null $schema */
        static $schema = null;
        if ($schema === null) {
            $schema = [];
            /** @var array<string, string|null> $tables */
            $tables = require __DIR__.'/sigma-tables.php';
            foreach ($tables as $table => $columns) {
                $schema[$table] = $columns === null ? null : [];
                foreach ($columns === null ? [] : explode('|', $columns) as $column) {
                    [$name, $type] = explode(' ', $column);
                    $schema[$table][ltrim($name, '!')] = ($name[0] === '!' ? '!' : '').$type;
                }
            }
        }

        return $schema;
    }
}
