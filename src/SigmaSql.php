<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Writes a query for Sigma, which is in the SQL of Trino, in the SQL of SQLite.
 *
 * @internal
 *
 * @link https://docs.stripe.com/stripe-data/write-queries
 * @link https://trino.io/docs/current/language.html
 *
 * @phpstan-type Token array{string, string}|array{string, list<mixed>}
 */
final class SigmaSql
{
    /** Words that something between brackets can follow without being a function. */
    private const WORDS = [
        'all', 'and', 'any', 'as', 'asc', 'between', 'by', 'case', 'cross', 'desc', 'distinct', 'else', 'end', 'escape', 'except', 'exists', 'filter', 'from', 'full', 'group', 'having', 'in', 'inner', 'intersect', 'is', 'join',
        'left', 'like', 'limit', 'natural', 'not', 'null', 'offset', 'on', 'or', 'order', 'outer', 'over', 'partition', 'range', 'recursive', 'right', 'rows', 'select', 'some', 'then', 'union', 'using', 'values', 'when', 'where', 'window', 'with',
    ];

    /** Names that a query for Sigma may use as they are, and SQLite only between quotes. */
    private const RESERVED = ['add', 'autoincrement', 'check', 'collate', 'commit', 'constraint', 'default', 'deferrable', 'foreign', 'index', 'isnull', 'nothing', 'notnull', 'primary', 'references', 'returning', 'set', 'to', 'transaction', 'unique'];

    /** Where a list of tables, or the order of the rows, ends. */
    private const CLAUSES = ['except', 'fetch', 'group', 'groups', 'having', 'intersect', 'limit', 'offset', 'on', 'order', 'range', 'rows', 'select', 'union', 'using', 'where', 'window'];

    private const NOW = ['current_date', 'current_timestamp', 'data_load_time', 'localtimestamp', 'now'];

    /** Functions with another name in SQLite, or one that SQLite keeps for its own. */
    private const NAMES = ['avg_if' => null, 'character_length' => 'length', 'json_array' => 'json_array_of', 'replace' => 'replace', 'substring' => 'substr', 'typeof' => 'typeof_of_trino'];

    /** What gives a date, so that it can be compared with a time. */
    private const DATES = ['date', 'date_add', 'date_trunc', 'last_day_of_month', 'from_iso8601_date'];

    private const YES_OR_NO = ['bool_and', 'bool_or', 'contains', 'every', 'regexp_like', 'starts_with'];

    /** @var list<string> The tables that the query reads. */
    public array $tables = [];

    /** @var array<string, string> The names of columns that it mentions. */
    public array $names = [];

    /** @var array<string, true> What it gives a name itself. */
    private array $own = [];

    /** @var array<string, int> The names of amounts with decimal places, as Trino's DECIMAL has them. */
    private array $places = [];

    /**
     * @param  array<string, true>  $switches  The columns that are true or false.
     * @param  array<string, true>  $times  The columns with a time.
     */
    private function __construct(private readonly int $now, private readonly array $switches, private readonly array $times) {}

    /**
     * Which tables and columns a query is about.
     *
     * @return array{tables: list<string>, names: array<string, string>}
     */
    public static function read(string $sql): array
    {
        $reader = new self(0, [], []);
        $reader->write($reader->tree($sql), true);

        return ['tables' => array_values(array_unique(array_filter($reader->tables, fn (string $table): bool => ! isset($reader->own[$table])))), 'names' => array_diff_key($reader->names, $reader->own)];
    }

    /**
     * @param  array<string, true>  $switches
     * @param  array<string, true>  $times
     */
    public static function translate(string $sql, int $now, array $switches, array $times): string
    {
        $writer = new self($now, $switches, $times);

        return $writer->write($writer->tree($sql), true);
    }

    /**
     * The words of a query, with everything between brackets in a list of its own.
     *
     * @return list<array{string, mixed}>
     */
    private function tree(string $sql): array
    {
        $pattern = '/\G(?:(?<space>\s+|--[^\n]*|\/\*.*?\*\/)|(?<text>\'(?:[^\']|\'\')*\')|(?<quoted>"(?:[^"]|"")*")|(?<number>(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?)|(?<name>[A-Za-z_][\w$]*)|(?<sign><>|<=|>=|!=|\|\||->|=>|[^\s\w]))/As';
        $stack = [[]];
        $kinds = [];
        $at = 0;
        while ($at < strlen($sql)) {
            if (preg_match($pattern, $sql, $match, PREG_UNMATCHED_AS_NULL, $at) !== 1) {
                throw new StripeFakeException('a character that is not SQL, at '.substr($sql, $at, 20));
            }
            $at += strlen((string) $match[0]);
            $last = count($stack) - 1;
            if ($match['space'] !== null) {
                continue;
            }
            if ($match['sign'] === '(' || $match['sign'] === '[') {
                $kinds[] = $match['sign'];
                $stack[] = [];
            } elseif ($match['sign'] === ')' || $match['sign'] === ']') {
                if (array_pop($kinds) !== ($match['sign'] === ')' ? '(' : '[')) {
                    throw new StripeFakeException("a '{$match['sign']}' without its beginning");
                }
                $inside = array_pop($stack);
                $stack[$last - 1][] = [$match['sign'] === ')' ? 'group' : 'list', $inside];
            } else {
                foreach (['text', 'quoted', 'number', 'name', 'sign'] as $kind) {
                    if ($match[$kind] !== null) {
                        $stack[$last][] = [$kind, $match[$kind]];
                    }
                }
            }
        }
        if (count($stack) !== 1) {
            throw new StripeFakeException("a '(' without its end");
        }
        $tokens = $stack[0];
        if ($tokens !== [] && end($tokens) === ['sign', ';']) {
            array_pop($tokens);
        }

        return $tokens;
    }

    /**
     * @param  list<array{string, mixed}>  $tokens
     * @param  bool  $isOutside  Whether what it selects is what the query gives.
     */
    private function write(array $tokens, bool $isOutside = false): string
    {
        $tokens = $this->withoutUnnest($tokens);
        $out = [];
        $clause = null;
        $isOrdered = false;
        $endItem = function () use (&$out, &$isOrdered): void {
            /** @var list<string> $out */
            /** @var bool $isOrdered */
            if ($isOrdered && ! in_array(end($out), ['first', 'last'], true)) {
                $out[] = 'nulls last'; // Trino has them at the end in both directions.
            }
        };
        $count = count($tokens);
        for ($at = 0; $at < $count; $at++) {
            [$kind, $value] = $tokens[$at];
            $word = $kind === 'name' && is_string($value) && ($tokens[$at - 1][1] ?? null) !== '.' ? strtolower($value) : null;
            $next = $tokens[$at + 1] ?? null;
            $follows = fn (int $steps, string $name): bool => ($tokens[$at + $steps][0] ?? null) === 'name' && is_string($tokens[$at + $steps][1]) && strtolower($tokens[$at + $steps][1]) === $name;

            if ($word !== null && in_array($word, self::CLAUSES, true) && ($word !== 'range' || $isOrdered) && $next !== null && $next !== ['sign', ',']) {
                $endItem();
                $isOrdered = false;
                $clause = $word;
            }
            if ($word === 'from' || $word === 'join') {
                $clause = 'from';
                $this->reads($tokens, $at + 1);
            } elseif ($kind === 'sign' && $value === ',') {
                $endItem();
                if ($clause === 'from') {
                    $this->reads($tokens, $at + 1);
                }
            }

            if ($word === 'order' && $follows(1, 'by')) {
                $out[] = 'order by';
                $isOrdered = true;
                $at++;
            } elseif ($word === 'with' && $clause === null || $word === 'recursive') {
                $out[] = $word;
            } elseif ($word !== null && $follows(1, 'as') && ($tokens[$at + 2][0] ?? null) === 'group' && $clause === null) {
                $this->own[$word] = true;
                $out[] = self::quote($word);
            } elseif ($word !== null && ($next[0] ?? null) === 'group' && $follows(2, 'as') && ($tokens[$at + 3][0] ?? null) === 'group') { // The columns of a table that the query makes.
                $this->own[$word] = true;
                $out[] = self::quote($word).$this->columns($next);
                $at++;
            } elseif ($word === 'as' && ($next[0] ?? null) === 'name' && is_string($next[1]) && ($tokens[$at + 2][0] ?? null) === 'group' && $clause === 'from') {
                $this->own[strtolower($next[1])] = true;
                $name = self::quote($next[1]);
                $made = (string) array_pop($out);
                if (! str_starts_with($made, '(')) {
                    throw new StripeFakeException("names for the columns of {$next[1]}, which is a table");
                }
                $out[] = "(with {$name}{$this->columns($tokens[$at + 2])} as {$made} select * from {$name}) as {$name}"; // SQLite takes such names only there.
                $at += 2;
            } elseif ($word === 'as' && in_array($next[0] ?? null, ['name', 'quoted'], true) && is_string($next[1])) {
                $this->own[strtolower(trim($next[1], '"'))] = true;
                $this->notePlaces($out, strtolower(trim($next[1], '"')));
                $out[] = 'as '.self::quote(trim($next[1], '"'));
                $at++;
            } elseif (in_array($word, ['timestamp', 'date', 'decimal', 'double', 'varchar', 'json'], true) && ($next[0] ?? null) === 'text') {
                $out[] = $this->literal($word, is_string($next[1]) ? $next[1] : '');
                $at++;
            } elseif ($word === 'interval' && (($next[0] ?? null) === 'text' || in_array($next[1] ?? null, ['-', '+'], true) && ($tokens[$at + 2][0] ?? null) === 'text')) {
                $isMinus = ($next[1] ?? null) === '-';
                $at += in_array($next[1] ?? null, ['-', '+'], true) ? 1 : 0;
                [$number, $unit] = [$tokens[$at + 1] ?? null, $tokens[$at + 2] ?? null];
                $sign = array_pop($out);
                $from = array_pop($out);
                if ($from === null || ! in_array($sign, ['+', '-'], true) || ! is_string($number[1] ?? null) || ! is_string($unit[1] ?? null) || ! ctype_digit(trim($number[1], "'"))) {
                    throw new StripeFakeException('an INTERVAL that is not added to a time, or taken from it');
                }
                $out[] = "(date_add('".rtrim(strtolower($unit[1]), 's')."', ".((($sign === '-') !== $isMinus) ? '-' : '').trim($number[1], "'").", {$from}) collate moment)";
                $at += 2;
            } elseif ($kind === 'sign' && $value === '-' && $this->isTime((string) end($out)) && $next !== null && ! $follows(1, 'interval')) {
                $size = 1;
                while (($tokens[$at + $size + 1][1] ?? null) === '.' || ($tokens[$at + $size][1] ?? null) === '.' || in_array($tokens[$at + $size + 1][0] ?? null, ['group', 'text'], true)) {
                    $size++;
                }
                $from = $this->write(array_slice($tokens, $at + 1, $size));
                $out[] = 'time_between('.array_pop($out).", {$from})";
                $at += $size;
            } elseif ($word === 'at' && $follows(1, 'time') && $follows(2, 'zone')) {
                $out[] = 'at_timezone('.array_pop($out).', '.$this->write([$tokens[$at + 3] ?? ['name', 'null']]).')';
                $at += 3;
            } elseif ($word === 'fetch') {
                $out[] = 'limit '.(is_string($tokens[$at + 2][1] ?? null) ? $tokens[$at + 2][1] : '1');
                $at += 4;
            } elseif ($word === 'limit' && $follows(1, 'all')) {
                $at++;
            } elseif ($word === 'offset' && ($follows(2, 'rows') || $follows(2, 'row'))) {
                // SQLite takes an offset only after a limit.
                $limit = strtolower((string) (is_string($tokens[$at + 3][1] ?? null) ? $tokens[$at + 3][1] : '')) === 'fetch' ? $tokens[$at + 5][1] ?? '1' : ($follows(3, 'limit') ? $tokens[$at + 4][1] ?? '1' : '-1');
                $out[] = 'limit '.(is_string($limit) ? $limit : '1').' offset '.(is_string($next[1] ?? null) ? $next[1] : '0');
                $at = $count;
            } elseif ($word === 'offset' && ! in_array('limit', $out, true)) {
                $limit = $follows(2, 'limit') ? $tokens[$at + 3][1] ?? '1' : '-1';
                $out[] = 'limit '.(is_string($limit) ? $limit : '1').' offset '.(is_string($next[1] ?? null) ? $next[1] : '0');
                $at = $count;
            } elseif ($word === 'array' && ($next[0] ?? null) === 'list') {
                $out[] = 'json_array_of('.$this->inside($next).')';
                $at++;
            } elseif ($word !== null && in_array($word, self::NOW, true)) {
                $out[] = $word === 'current_date' ? "('".gmdate('Y-m-d', $this->now)."' collate moment)" : "'".SigmaTables::time($word === 'data_load_time' ? intdiv($this->now, 86400) * 86400 : $this->now)."'";
                $at += ($next[0] ?? null) === 'group' ? 1 : 0;
            } elseif ($kind === 'list') {
                $out[] = 'element_at('.array_pop($out).', '.$this->write(self::tokens($value)).')';
            } elseif ($word !== null && ($next[0] ?? null) === 'group' && ! in_array($word, self::WORDS, true)) {
                $out[] = $this->call($word, self::tokens($next[1]));
                $at++;
            } elseif ($kind === 'group') {
                $out[] = '('.$this->write(self::tokens($value)).')';
            } elseif ($kind === 'quoted' && is_string($value)) {
                $name = str_replace('""', '"', substr($value, 1, -1));
                $this->names[strtolower($name)] = $name;
                $out[] = self::quote($name);
            } elseif ($kind === 'sign' && $value === '.' || ($tokens[$at - 1][1] ?? null) === '.') {
                if ($kind === 'name' && is_string($value)) {
                    $this->names[strtolower($value)] = $value;
                    $value = self::quote($value);
                }
                $out[] = array_pop($out).(is_string($value) ? $value : '');
            } elseif ($word !== null) {
                if (in_array($word, self::RESERVED, true)) {
                    $value = self::quote($word);
                }
                if (! in_array($word, self::WORDS, true)) {
                    $this->names[$word] = $word;
                }
                $out[] = $value;
            } else {
                $out[] = is_string($value) ? $value : '';
            }
        }
        $endItem();

        return implode(' ', $isOutside ? $this->shown($out) : $out);
    }

    /**
     * An array as a table: SQLite calls it json_each(), and its column "value".
     *
     * @param  list<array{string, mixed}>  $tokens
     * @return list<array{string, mixed}>
     */
    private function withoutUnnest(array $tokens): array
    {
        foreach ($tokens as $at => $token) {
            if ($token[0] !== 'name' || ! is_string($token[1]) || strtolower($token[1]) !== 'unnest' || ($tokens[$at + 1][0] ?? null) !== 'group') {
                continue;
            }
            $rest = array_slice($tokens, $at + 2);
            $isNumbered = ($rest[0][1] ?? null) === 'with' || ($rest[0][1] ?? null) === 'WITH';
            $rest = array_slice($rest, $isNumbered ? 2 : 0);
            $rest = is_string($rest[0][1] ?? null) && strtolower($rest[0][1]) === 'as' ? array_slice($rest, 1) : $rest;
            $columns = self::split(self::tokens($rest[1][1] ?? null), ',');
            $table = $rest[0][1] ?? null;
            if (! is_string($table) || ($rest[1][0] ?? null) !== 'group' || count($columns) !== ($isNumbered ? 2 : 1) || count(self::split(self::tokens($tokens[$at + 1][1]), ',')) !== 1) {
                throw new StripeFakeException('an UNNEST that is not written as UNNEST(an array) AS a_name (a_column)');
            }
            $this->own[strtolower($table)] = true;
            $tokens = [...array_slice($tokens, 0, $at), ['name', 'json_each'], $tokens[$at + 1], ['name', 'as'], $rest[0], ...array_slice($rest, 2)];
            foreach ($columns as $place => $column) {
                $name = strtolower(is_string($column[0][1] ?? null) ? $column[0][1] : '');
                $tokens = self::renamed($tokens, $name, $table, $place === 0 ? [['name', $table], ['sign', '.'], ['name', 'value']] : [['group', [['name', $table], ['sign', '.'], ['name', 'key'], ['sign', '+'], ['number', '1']]]]);
            }

            return $this->withoutUnnest($tokens);
        }

        return $tokens;
    }

    /**
     * @param  list<array{string, mixed}>  $tokens
     * @param  list<array{string, mixed}>  $with
     * @return list<array{string, mixed}>
     */
    private static function renamed(array $tokens, string $name, string $table, array $with): array
    {
        $done = [];
        $isSelected = false;
        foreach ($tokens as $at => [$kind, $value]) {
            $word = $kind === 'name' && is_string($value) ? strtolower($value) : null;
            $isSelected = $word === 'select' || ($isSelected && $word !== 'from');
            $isIt = $kind === 'name' && is_string($value) && strtolower($value) === $name && ! (is_string($tokens[$at - 1][1] ?? null) && strtolower($tokens[$at - 1][1]) === 'as');
            if ($isIt && ($tokens[$at - 1][1] ?? null) === '.') {
                $isIt = is_string($tokens[$at - 2][1] ?? null) && strtolower($tokens[$at - 2][1]) === strtolower($table);
                $done = $isIt ? array_slice($done, 0, -2) : $done;
            }
            $before = strtolower(is_string($tokens[$at - (($tokens[$at - 1][1] ?? null) === '.' ? 3 : 1)][1] ?? null) ? $tokens[$at - (($tokens[$at - 1][1] ?? null) === '.' ? 3 : 1)][1] : '');
            $after = strtolower(is_string($tokens[$at + 1][1] ?? null) ? $tokens[$at + 1][1] : '');
            if ($isIt && $isSelected && in_array($before, ['select', 'distinct', ','], true) && in_array($after, ['from', ','], true)) {
                array_push($done, ...$with, ...[['name', 'as'], ['name', $value]]);

                continue;
            }
            array_push($done, ...($isIt ? $with : [[$kind, is_array($value) ? self::renamed(self::tokens($value), $name, $table, $with) : $value]]));
        }

        return $done;
    }

    /**
     * Notes which table stands at a place.
     *
     * @param  list<array{string, mixed}>  $tokens
     */
    private function reads(array $tokens, int $at): void
    {
        [$kind, $value] = $tokens[$at] ?? ['', null];
        if (! in_array($kind, ['name', 'quoted'], true) || ! is_string($value)) {
            return;
        }
        $name = strtolower(trim($value, '"'));
        if ($name === 'json_each') { // From withoutUnnest().
            return;
        }
        if ($name === 'unnest' || $name === 'lateral' || $name === 'table') {
            throw new StripeFakeException(strtoupper($name).' in a way that it does not know');
        }
        $this->tables[] = $name;
        $alias = strtolower(is_string($tokens[$at + 1][1] ?? null) ? $tokens[$at + 1][1] : '');
        if (preg_match('/^[a-z_]\w*$/', $alias) === 1) {
            $this->own[$name === $alias ? '' : $alias] = true;
        }
    }

    /** @param  list<array{string, mixed}>  $inside */
    private function call(string $name, array $inside): string
    {
        $arguments = self::split($inside, ',');
        if ($name === 'cast' || $name === 'try_cast') {
            $parts = self::split($inside, 'as');
            $type = strtolower(implode(' ', array_map(fn (array $token): string => is_string($token[1]) ? $token[1] : '('.implode(' ', array_map(fn (array $one): string => is_string($one[1]) ? $one[1] : '', self::tokens($token[1]))).')', end($parts) ?: [])));
            $value = $this->write($parts[0]);
            $isTry = $name === 'try_cast' ? 1 : 0;
            if (str_starts_with($type, 'varchar') && $this->isYesOrNo($value)) {
                return "boolean_text({$value})";
            }

            return $type === 'date' ? "(trino_cast({$value}, 'date', {$isTry}) collate moment)" : "trino_cast({$value}, '{$type}', {$isTry})";
        }
        if ($name === 'extract') {
            $parts = self::split($inside, 'from');

            return strtolower(is_string($parts[0][0][1] ?? null) ? $parts[0][0][1] : '').'('.$this->write($parts[1] ?? []).')';
        }
        if ($name === 'position') {
            $parts = self::split($inside, 'in');

            return 'strpos('.$this->write($parts[1] ?? []).', '.$this->write($parts[0]).')';
        }
        $inner = implode(', ', count($arguments) === 1 ? [$this->write($arguments[0])] : array_map(fn (array $one): string => $this->write($one), $arguments));
        if (self::has($inside, 'order')) { // Such as array_agg(x order by y).
            $inner = $this->write($inside);
        }
        if (self::has($inside, '->')) {
            throw new StripeFakeException("a function inside {$name}()");
        }

        return match (true) {
            $name === 'if' => 'case when '.$this->write($arguments[0]).' then '.$this->write($arguments[1] ?? []).' else '.(isset($arguments[2]) ? $this->write($arguments[2]) : 'null').' end',
            $name === 'try' => "({$inner})",
            $name === 'approx_distinct' => 'count(distinct '.$this->write($arguments[0]).')',
            $name === 'date_add' && count($arguments) === 3, in_array($name, self::DATES, true) => "({$name}({$inner}) collate moment)",
            default => (self::NAMES[$name] ?? $name)."({$inner})",
        };
    }

    private function literal(string $type, string $text): string
    {
        if ($type === 'date') {
            return "({$text} collate moment)";
        }
        if ($type !== 'timestamp') {
            return in_array($type, ['decimal', 'double'], true) ? trim($text, "'") : $text;
        }

        return 'trino_cast('.$text.", 'timestamp', 0)";
    }

    /**
     * Remembers whether what gets a name here is an amount with decimal places.
     *
     * @param  list<string>  $out
     */
    private function notePlaces(array $out, string $name): void
    {
        $item = '';
        foreach (array_reverse($out) as $part) {
            if ($part === ',' || strtolower($part) === 'select') {
                break;
            }
            $item = trim("{$part} {$item}");
        }
        $places = $this->placesOf($item);
        unset($this->places[$name]);
        if ($places !== null) {
            $this->places[$name] = $places;
        }
    }

    /** With how many decimal places Trino writes something, or null for a number that is no DECIMAL. */
    private function placesOf(string $sql): ?int
    {
        if (preg_match('/\bdecimalize_amount/i', $sql) === 1) {
            return 2;
        }
        if (preg_match("/^trino_cast\(.*, '(decimal[^']*)', \d\)$/s", $sql, $match) === 1) {
            return SigmaFunctions::places($match[1]);
        }
        if (preg_match('/^(?:-?\s*\d*\s*\*?\s*(?:sum|min|max|abs|coalesce)?\(?\s*)(?:[\w`]+\.)?`?(\w+)`?[\s,\d)]*$/i', $sql, $match) === 1) {
            return $this->places[strtolower($match[1])] ?? null;
        }

        return null;
    }

    /** Whether something is a time, by how it is written. */
    private function isTime(string $sql): bool
    {
        return preg_match("/ collate moment\)$|^trino_cast\(.*, 'timestamp/s", $sql) === 1
            || preg_match('/^(?:[\w`]+\.)?`?(\w+)`?$/', $sql, $match) === 1 && isset($this->times[strtolower($match[1])]);
    }

    /**
     * What the query gives, with a name for each column as Trino has it, and true and false and amounts written as Trino does.
     *
     * @param  list<string>  $out
     * @return list<string>
     */
    private function shown(array $out): array
    {
        $done = [];
        /** @var list<string>|null $item */
        $item = null;
        $place = 0;
        $finish = function () use (&$done, &$item, &$place): void {
            /** @var list<string> $item */
            /** @var string|null $alias */
            $alias = null;
            if (str_starts_with((string) end($item), 'as `')) {
                $alias = array_pop($item);
            } elseif (count($item) > 1 && preg_match('/^(?:`[^`]+`|[A-Za-z_]\w*)$/', (string) end($item)) === 1 && preg_match('/^(?:end|null|true|false)$/i', (string) end($item)) !== 1 && preg_match('/[\w)`\']$/', $item[count($item) - 2]) === 1 && ! in_array(strtolower($item[count($item) - 2]), ['not', 'is', 'and', 'or', 'distinct'], true)) {
                $alias = 'as '.self::quote(trim((string) array_pop($item), '`'));
            }
            $sql = implode(' ', $item);
            $start = '';
            if (preg_match('/^(distinct|all) /i', $sql, $match) === 1) {
                $start = $match[0];
                $sql = substr($sql, strlen($start));
            }
            $isName = preg_match('/^(?:[\w`]+\.)?(?:`([^`]+)`|(\w+)|\*)$/', $sql, $match) === 1 && ! is_numeric($sql) && ! in_array(strtolower($sql), ['null', 'true', 'false'], true);
            $places = $this->placesOf($sql);
            if ($places !== null) {
                $alias ??= $isName ? 'as '.self::quote(end($match)) : null;
                $sql = "decimal_text({$sql}, {$places})";
            } elseif (! $isName && $this->isYesOrNo($sql)) {
                $sql = "boolean_text({$sql})";
            }
            $done[] = $start.$sql;
            $done[] = $alias ?? ($isName ? '' : 'as `_col'.$place.'`');
            $place++;
            $item = null;
        };
        foreach ($out as $part) {
            $word = strtolower($part);
            if ($word === 'select') {
                $done[] = $part;
                $item = [];
                $place = 0;
            } elseif ($item !== null && in_array($word, ['from', 'where', 'union', 'order by', 'limit', 'except', 'intersect'], true)) {
                $finish();
                $done[] = $part;
            } elseif ($item !== null && $part === ',') {
                $finish();
                $done[] = $part;
                $item = [];
            } elseif ($item !== null) {
                $item[] = $part;
            } else {
                $done[] = $part;
            }
        }
        if ($item !== null) {
            $finish();
        }

        return array_values(array_filter($done, fn (string $one): bool => $one !== ''));
    }

    /** Whether something is true or false, by how it is written. */
    private function isYesOrNo(string $sql): bool
    {
        if (preg_match('/^(?:[\w`]+\.)?`?(\w+)`?$/', $sql, $match) === 1) {
            return isset($this->switches[strtolower($match[1])]) || in_array(strtolower($sql), ['true', 'false'], true);
        }
        $plain = (string) preg_replace("/'(?:[^']|'')*'/", "''", $sql);
        do { // Only what is not between brackets or in a CASE says what the whole is.
            $before = $plain;
            $plain = (string) preg_replace(['/\([^()]*\)/', '/\bcase\b(?:(?!\bcase\b|\bend\b).)*\bend\b/is'], ['', '0'], $plain);
        } while ($before !== $plain);
        if (preg_match('/^\s*(\w+)\s*$/', $plain, $match) === 1 && in_array(strtolower($match[1]), self::YES_OR_NO, true)) {
            return true;
        }
        if (trim($plain) === '' && preg_match('/^\((.*)\)$/s', $sql, $match) === 1) {
            return preg_match('/^\s*select\b/i', $match[1]) !== 1 && $this->isYesOrNo($match[1]);
        }

        return preg_match('/<|>|=|\b(?:is|like|in|between|and|or|not|exists)\b/i', $plain) === 1;
    }

    /** @param  array{string, mixed}  $group */
    private function columns(array $group): string
    {
        $names = [];
        foreach (self::tokens($group[1]) as [$kind, $value]) {
            if (($kind === 'name' || $kind === 'quoted') && is_string($value)) {
                $this->own[strtolower(trim($value, '"'))] = true;
                $names[] = self::quote(trim($value, '"'));
            }
        }

        return '('.implode(', ', $names).')';
    }

    /** @param  array{string, mixed}  $group */
    private function inside(array $group): string
    {
        return $this->write(self::tokens($group[1]));
    }

    /** @param  list<array{string, mixed}>  $tokens */
    private static function has(array $tokens, string $word): bool
    {
        return array_filter($tokens, fn (array $token): bool => in_array($token[0], ['name', 'sign'], true) && is_string($token[1]) && strtolower($token[1]) === $word) !== [];
    }

    /**
     * @param  list<array{string, mixed}>  $tokens
     * @return non-empty-list<list<array{string, mixed}>>
     */
    private static function split(array $tokens, string $at): array
    {
        $parts = [[]];
        foreach ($tokens as $token) {
            if (in_array($token[0], ['name', 'sign'], true) && is_string($token[1]) && strtolower($token[1]) === $at) {
                $parts[] = [];
            } else {
                $parts[count($parts) - 1][] = $token;
            }
        }

        return $parts;
    }

    /** @return list<array{string, mixed}> */
    private static function tokens(mixed $value): array
    {
        $tokens = [];
        foreach (is_array($value) ? $value : [] as $token) {
            if (is_array($token) && is_string($token[0] ?? null)) {
                $tokens[] = [$token[0], $token[1] ?? null];
            }
        }

        return $tokens;
    }

    /** With marks that SQLite never takes for text. */
    private static function quote(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }
}
