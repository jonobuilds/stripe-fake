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
    private const NAMES = ['character_length' => 'length', 'filter' => 'array_filter', 'json_array' => 'json_array_of', 'map' => 'map_of', 'row' => 'row_of', 'substring' => 'substr'];

    /** What gives a date, so that it can be compared with a time. */
    private const DATES = ['date', 'date_add', 'date_trunc', 'last_day_of_month', 'from_iso8601_date'];

    private const YES_OR_NO = [
        'all_match', 'any_match', 'arrays_overlap', 'bool_and', 'bool_or', 'contains', 'every', 'is_finite', 'is_infinite', 'json_array_contains', 'json_exists', 'luhn_check', 'none_match', 'regexp_like', 'starts_with',
    ];

    /** Whether it is inside try(), which makes null of what cannot be. */
    private bool $isTried = false;

    /** @var list<string> The tables that the query reads. */
    public array $tables = [];

    /** @var array<string, string> The names of columns that it mentions. */
    public array $names = [];

    /** @var array<string, true> What it gives a name itself. */
    private array $own = [];

    /** @var array<string, true> The names that the query gives to what is true or false. */
    private array $noted = [];

    /** @var array<string, true> The names of arrays, maps and rows. */
    private array $lists = [];

    /** @var array<string, true> The names of the times between two times. */
    private array $spans = [];

    /** @var list<array{parameters: list<string>, columns: list<string>}> The functions such as x -> x + 1 that it is writing, the outer one first. */
    private array $lambdas = [];

    /** @var array<string, int> The names of amounts with decimal places, as Trino's DECIMAL has them. */
    private array $places = [];

    /**
     * @param  array<string, true>  $switches  The columns that are true or false.
     * @param  array<string, true>  $times  The columns with a time.
     */
    private function __construct(private readonly int $now, private array $switches, private array $times) {}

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

        $tokens = $writer->tree($sql);
        if (SigmaSyntax::word($tokens[0] ?? null) === 'values') { // Alone.
            $size = count(SigmaSyntax::split(($tokens[1][0] ?? null) === 'group' ? SigmaSyntax::tokens($tokens[1][1]) : [], ','));
            $names = [];
            foreach (range(0, $size - 1) as $place) {
                array_push($names, ...($names === [] ? [] : [['sign', ',']]), ...[['name', "_col{$place}"]]);
            }
            $tokens = [['name', 'select'], ['sign', '*'], ['name', 'from'], ['group', $tokens], ['name', 'as'], ['name', '_values'], ['group', $names]];
        }

        $writer->write($tokens, true); // So that it knows what the names are that stand before the query that makes them.

        return $writer->write($tokens, true);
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

        $number = 0;

        return SigmaSyntax::withLambdas($tokens, $number);
    }

    /**
     * @param  list<array{string, mixed}>  $tokens
     * @param  bool  $isOutside  Whether what it selects is what the query gives.
     */
    private function write(array $tokens, bool $isOutside = false): string
    {
        $tokens = SigmaSyntax::withoutUnnest(SigmaSyntax::withoutGroupingSets($tokens));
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
            if ($word === 'from' && SigmaSyntax::word($tokens[$at - 1] ?? null) !== 'distinct' || $word === 'join') {
                $clause = 'from';
                $this->reads($tokens, $at + 1);
            } elseif ($kind === 'sign' && $value === ',') {
                $endItem();
                if ($clause === 'from') {
                    $this->reads($tokens, $at + 1);
                }
            }

            if ($word === 'distinct' && $follows(1, 'from')) {
                $out[] = 'distinct from';
                $at++;
            } elseif ($kind === 'group' && in_array(SigmaSyntax::word(SigmaSyntax::tokens($value)[0] ?? null), ['select', 'values', 'with'], true) && (self::joinsQueries($next) || self::joinsQueries($tokens[$at - 1] ?? null) || SigmaSyntax::word($tokens[$at - 1] ?? null) === 'all' && self::joinsQueries($tokens[$at - 2] ?? null))) { // SQLite takes no query between brackets there.
                array_push($out, 'select', '*', 'from', "({$this->write(SigmaSyntax::tokens($value))})");
            } elseif ($word === 'order' && $follows(1, 'by')) {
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
            } elseif ($word === 'interval' && ($size = self::sizeOfInterval($tokens, $at)) > 0) {
                $out[] = $this->interval(array_slice($tokens, $at, $size));
                $at += $size - 1;
            } elseif ($kind === 'sign' && in_array($value, ['+', '-', '*', '/', '||'], true) && $out !== [] && ($joined = $this->joined((string) end($out), $value, $right = $this->operand($tokens, $at + 1, $value))) !== null) {
                array_pop($out);
                $out[] = $joined;
                $at += $right[1];
            } elseif ($word === 'tablesample') {
                throw new StripeFakeException('TABLESAMPLE, which gives other rows each time');
            } elseif ($word === 'ignore' && $follows(1, 'nulls')) {
                throw new StripeFakeException('IGNORE NULLS, which SQLite does not have');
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
                $out[] = 'json_array_of('.$this->items($next).')';
                $at++;
            } elseif ($word !== null && in_array($word, self::NOW, true)) {
                $out[] = $word === 'current_date' ? "('".gmdate('Y-m-d', $this->now)."' collate moment)" : "'".SigmaTables::time($word === 'data_load_time' ? intdiv($this->now, 86400) * 86400 : $this->now)."'";
                $at += ($next[0] ?? null) === 'group' ? 1 : 0;
            } elseif ($kind === 'list') {
                $out[] = ($this->isTried ? 'element_at(' : 'item_at(').array_pop($out).', '.$this->write(SigmaSyntax::tokens($value)).')';
            } elseif ($kind === 'lambda') {
                $out[] = $this->lambda(SigmaSyntax::tokens($value));
            } elseif ($kind === 'parameter' || $kind === 'raw') {
                $out[] = $this->held(is_string($value) ? $value : '', $kind === 'parameter');
            } elseif ($word !== null && ($next[0] ?? null) === 'group' && (! in_array($word, self::WORDS, true) || $word === 'filter' && SigmaSyntax::word(SigmaSyntax::tokens($next[1])[0] ?? null) !== 'where')) {
                $out[] = $this->call($word, SigmaSyntax::tokens($next[1]));
                $at++;
            } elseif ($kind === 'group' && $clause === 'select' && (in_array(SigmaSyntax::word($tokens[$at - 1] ?? null), ['select', 'distinct'], true) || ($tokens[$at - 1] ?? null) === ['sign', ',']) && ($next === null || $next === ['sign', ','] || in_array(SigmaSyntax::word($next), ['as', 'from'], true)) && self::has(SigmaSyntax::tokens($value), ',')) {
                $out[] = $this->call('row', SigmaSyntax::tokens($value));
            } elseif ($kind === 'group') {
                $out[] = '('.$this->write(SigmaSyntax::tokens($value)).')';
            } elseif ($kind === 'quoted' && is_string($value)) {
                $name = str_replace('""', '"', substr($value, 1, -1));
                $this->names[strtolower($name)] = $name;
                $out[] = self::quote($name);
            } elseif ($kind === 'sign' && $value === '.' || ($tokens[$at - 1][1] ?? null) === '.') {
                if ($kind === 'name' && is_string($value) && ($field = self::field((string) end($out), $value)) !== null) { // Of a row.
                    array_pop($out);
                    $out[] = $field;

                    continue;
                }
                if ($kind === 'sign' && $next !== null && is_string($next[1]) && self::field((string) end($out), $next[1]) !== null) {
                    continue;
                }
                if ($kind === 'name' && is_string($value)) {
                    $this->names[strtolower($value)] = $value;
                    $value = self::quote($value);
                }
                $out[] = array_pop($out).(is_string($value) ? $value : '');
            } elseif ($word !== null) {
                if (! in_array($word, self::WORDS, true)) {
                    $this->names[$word] = $word;
                }
                $value = in_array($word, self::RESERVED, true) ? self::quote($word) : (string) $value;
                if ($this->lambdas !== [] && ! in_array($word, [...self::WORDS, 'true', 'false'], true)) {
                    while ($next === ['sign', '.'] && is_string($tokens[$at + 2][1] ?? null)) {
                        $this->names[strtolower($tokens[$at + 2][1])] = $tokens[$at + 2][1];
                        $value .= '.'.self::quote(trim($tokens[$at + 2][1], '"'));
                        $at += 2;
                        $next = $tokens[$at + 1] ?? null;
                    }
                    $value = $this->held($value, false);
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
        if ($name === 'json_each') { // From SigmaSyntax::withoutUnnest().
            return;
        }
        if ($name === 'table') {
            throw new StripeFakeException('TABLE in a way that it does not know');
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
        $arguments = SigmaSyntax::split($inside, ',');
        if ($name === 'cast' || $name === 'try_cast') {
            $parts = SigmaSyntax::split($inside, 'as');
            $type = is_string($parts[1][0][1] ?? null) ? $parts[1][0][1] : '';
            $value = $this->write($parts[0]);
            $isTry = $name === 'try_cast' || $this->isTried ? 1 : 0;
            if (str_starts_with($type, 'varchar') && $this->isYesOrNo($value)) {
                return "boolean_text({$value})";
            }

            return $type === 'date' ? "(trino_cast({$value}, 'date', {$isTry}) collate moment)" : "trino_cast({$value}, '{$type}', {$isTry})";
        }
        if ($name === 'extract') {
            $parts = SigmaSyntax::split($inside, 'from');

            return strtolower(is_string($parts[0][0][1] ?? null) ? $parts[0][0][1] : '').'('.$this->write($parts[1] ?? []).')';
        }
        if ($name === 'substring' && self::has($inside, 'from')) {
            $parts = SigmaSyntax::split($inside, 'from');

            return 'substr('.$this->write($parts[0]).', '.implode(', ', array_map(fn (array $one): string => $this->write($one), SigmaSyntax::split($parts[1] ?? [], 'for'))).')';
        }
        if ($name === 'position') {
            $parts = SigmaSyntax::split($inside, 'in');

            return 'strpos('.$this->write($parts[1] ?? []).', '.$this->write($parts[0]).')';
        }
        if ($name === 'typeof') {
            return $this->typeOf($this->write($inside), $inside);
        }
        if ($name === 'try') {
            $isTried = $this->isTried;
            $this->isTried = true;
            $value = $this->write($inside);
            $this->isTried = $isTried;

            return "({$value})";
        }
        $takesItems = in_array($name, ['array_agg', 'histogram', 'json_array', 'map_agg', 'multimap_agg', 'repeat', 'row'], true);
        $inner = $takesItems ? implode(', ', array_map(fn (array $one): string => $one === [] ? '' : $this->item($this->write($one)), $arguments)) : implode(', ', count($arguments) === 1 ? [$this->write($arguments[0])] : array_map(fn (array $one): string => $this->write($one), $arguments));
        if (self::has($inside, 'order') || self::has($inside, 'distinct')) { // Such as array_agg(x order by y).
            $inner = $this->write($inside);
        }
        $first = $arguments[0] === [] ? '' : $this->write($arguments[0]);
        $isList = $this->isList($first);
        $name = match (true) {
            in_array($name, ['max', 'min', 'max_by', 'min_by'], true) && count($arguments) === (str_ends_with($name, '_by') ? 3 : 2) => "{$name}_of",
            in_array($name, ['sum', 'avg'], true) && $this->isSpan($first) => 'interval_'.$name,
            $name === 'approx_percentile' && isset($arguments[1]) && $this->isList($this->write($arguments[1])) => 'percentiles',
            $name === 'concat' && $isList => 'array_concat',
            $name === 'reverse' && $isList => 'array_reverse',
            default => $name,
        };

        return match (true) {
            $name === 'if' => 'case when '.$this->write($arguments[0]).' then '.$this->write($arguments[1] ?? []).' else '.(isset($arguments[2]) ? $this->write($arguments[2]) : 'null').' end',
            $name === 'approx_distinct' => "count(distinct {$first})",
            str_starts_with($name, 'interval_') => "({$name}({$inner}) collate span)",
            $name === 'date_add' && count($arguments) === 3, in_array($name, self::DATES, true) => "({$name}({$inner}) collate moment)",
            default => (self::NAMES[$name] ?? $name)."({$inner})",
        };
    }

    /**
     * How long an interval such as INTERVAL '1' DAY is in tokens, or 0 when it is something else.
     *
     * @param  list<array{string, mixed}>  $tokens
     */
    private static function sizeOfInterval(array $tokens, int $at): int
    {
        $sign = in_array($tokens[$at + 1][1] ?? null, ['-', '+'], true) ? 1 : 0;

        return ($tokens[$at + 1 + $sign][0] ?? null) === 'text' && SigmaSyntax::word($tokens[$at + 2 + $sign] ?? null) !== '' ? 3 + $sign : 0;
    }

    /** @param  list<array{string, mixed}>  $tokens */
    private function interval(array $tokens): string
    {
        $isMinus = $tokens[1] === ['sign', '-'];
        $number = trim(is_string($tokens[count($tokens) - 2][1]) ? $tokens[count($tokens) - 2][1] : '', "'");
        if (! is_numeric($number)) {
            throw new StripeFakeException("an INTERVAL of '{$number}'");
        }

        return "(interval_of('".rtrim(SigmaSyntax::word(end($tokens)), 's')."', ".($isMinus ? '-' : '')."{$number}) collate span)";
    }

    /**
     * What stands after a sign, as SQL and as a number of tokens.
     *
     * @param  list<array{string, mixed}>  $tokens
     * @return array{string, int}
     */
    private function operand(array $tokens, int $at, string $sign): array
    {
        $end = $at;
        do {
            $end += in_array($tokens[$end] ?? null, [['sign', '-'], ['sign', '+']], true) ? 1 : 0;
            $word = SigmaSyntax::word($tokens[$end] ?? null);
            $end += $word === 'interval' ? max(1, self::sizeOfInterval($tokens, $end)) : 1;
            while (isset($tokens[$end]) && ($tokens[$end] === ['sign', '.'] || $tokens[$end - 1] === ['sign', '.'] || in_array($tokens[$end][0], ['group', 'list'], true) || $tokens[$end][0] === 'text' && in_array($word, ['date', 'timestamp', 'decimal', 'double', 'json'], true) && $tokens[$end - 1][0] === 'name')) {
                $end++;
            }
            $goesOn = in_array($sign, ['+', '-'], true) && in_array($tokens[$end] ?? null, [['sign', '*'], ['sign', '/']], true); // These come first.
            $end += $goesOn ? 1 : 0;
        } while ($goesOn);
        if (SigmaSyntax::word($tokens[$at] ?? null) === 'case') {
            return ['', 0];
        }
        [$names, $tables] = [$this->names, $this->tables];
        $lambdas = $this->lambdas;
        $sql = $this->write(array_slice($tokens, $at, $end - $at));
        [$this->names, $this->tables] = [$names + $this->names, $tables];
        $this->lambdas = $lambdas;

        return [$sql, $end - $at];
    }

    /**
     * Two sides of a sign that SQLite does not know for times, intervals and arrays, or null when it knows this one.
     *
     * @param  array{string, int}  $with
     */
    private function joined(string $left, string $sign, array $with): ?string
    {
        $right = $with[0];
        if ($right === '' || $sign === '||') {
            return $right !== '' && ($this->isList($left) || $this->isList($right)) ? "array_concat({$this->asList($left)}, {$this->asList($right)})" : null;
        }
        $isSpan = $this->isSpan($left);
        $by = $sign === '-' ? '-1' : '1';

        return match (true) {
            $sign === '*' && $isSpan => "(interval_times({$left}, {$right}) collate span)",
            $sign === '*' && $this->isSpan($right) => "(interval_times({$right}, {$left}) collate span)",
            $sign === '/' && $isSpan => "(interval_times({$left}, 1.0 / {$right}) collate span)",
            $sign === '*', $sign === '/' => null,
            $isSpan && $this->isSpan($right) => "(interval_plus({$left}, {$right}, {$by}) collate span)",
            $this->isSpan($right) => "(time_plus({$left}, {$right}, {$by}) collate moment)",
            $isSpan && $sign === '+' => "(time_plus({$right}, {$left}, 1) collate moment)",
            $sign === '-' && $this->isTime($left) => "(time_between({$left}, {$right}) collate span)",
            default => null,
        };
    }

    /** @param  array{string, mixed}|null  $token */
    private static function joinsQueries(?array $token): bool
    {
        return in_array(SigmaSyntax::word($token), ['except', 'intersect', 'union'], true);
    }

    private function asList(string $sql): string
    {
        return $this->isList($sql) || preg_match('/^[`\w.:]+$/', $sql) === 1 && ! is_numeric($sql) ? $sql : "json_array_of({$this->item($sql)})";
    }

    /**
     * A function such as x -> x + 1, as its SQL and what it uses of the row.
     *
     * @param  list<array{string, mixed}>  $parts  What it takes, and what it gives.
     */
    private function lambda(array $parts): string
    {
        $this->lambdas[] = ['parameters' => array_map(fn (array $one): string => is_string($one[1]) ? $one[1] : '', SigmaSyntax::tokens($parts[0][1])), 'columns' => []];
        $body = $this->item($this->write(SigmaSyntax::tokens($parts[1][1])));
        $columns = array_pop($this->lambdas)['columns'] ?? [];

        return 'lambda_of('.implode(', ', ["'".str_replace("'", "''", $body)."'", ...$columns]).')';
    }

    /** What stands in a function for something it takes, or for a column that it uses. */
    private function held(string $name, bool $isParameter, ?int $depth = null): string
    {
        $depth ??= count($this->lambdas) - 1;
        if ($depth < 0) {
            return $name;
        }
        $place = $isParameter ? array_search($name, $this->lambdas[$depth]['parameters'], true) : false;
        if ($place !== false) {
            return ":p{$place}";
        }
        $outside = $this->held($name, $isParameter, $depth - 1);
        $place = array_search($outside, $this->lambdas[$depth]['columns'], true);
        if ($place === false) {
            $place = count($this->lambdas[$depth]['columns']);
            $this->lambdas[$depth]['columns'][] = $outside;
        }

        return ":c{$place}";
    }

    /** What a column of the row is called for which a function has only a mark. */
    private function nameOf(string $sql): string
    {
        for ($depth = count($this->lambdas) - 1; $depth >= 0 && preg_match('/^:c(\d+)$/', $sql, $match) === 1; $depth--) {
            $sql = $this->lambdas[$depth]['columns'][(int) $match[1]] ?? $sql;
        }

        return $sql;
    }

    /** @param  array{string, mixed}  $list */
    private function items(array $list): string
    {
        return implode(', ', array_map(fn (array $one): string => $one === [] ? '' : $this->item($this->write($one)), SigmaSyntax::split(SigmaSyntax::tokens($list[1]), ',')));
    }

    /** A value as a part of an array, where true, amounts and other arrays are more than a number or text. */
    private function item(string $sql): string
    {
        $places = $this->placesOf($sql);

        return match (true) {
            $places !== null => "decimal_text({$sql}, {$places})",
            $this->isYesOrNo($sql) => "json_item({$sql}, 1)",
            $this->isList($sql) => "json_item({$sql}, 0)",
            default => $sql,
        };
    }

    /** Whether something is an array, a map or a row, by how it is written. */
    private function isList(string $sql): bool
    {
        $sql = $this->nameOf($sql);
        if (preg_match('/^(?:[\w`]+\.)?`?(\w+)`?$/', $sql, $match) === 1) {
            return isset($this->lists[strtolower($match[1])]);
        }

        return preg_match("/^trino_cast\(.*, '(?:array|json|map|row)\b[^']*', \d\)$/s", $sql) === 1 || preg_match('/^(\w+)\(.*\)$/s', $sql, $match) === 1 && in_array($match[1], SigmaLists::GIVE_LISTS, true);
    }

    /** Whether something is the time between two times, by how it is written. */
    private function isSpan(string $sql): bool
    {
        $sql = $this->nameOf($sql);

        return str_ends_with($sql, ' collate span)') || preg_match('/^(?:[\w`]+\.)?`?(\w+)`?$/', $sql, $match) === 1 && isset($this->spans[strtolower($match[1])]) || preg_match('/^\((.*)\)$/s', $sql, $match) === 1 && ! str_contains($match[1], ')') && $this->isSpan($match[1]);
    }

    /** What stands for a named field of CAST(... AS ROW(name type, ...)). */
    private static function field(string $sql, string $name): ?string
    {
        if (preg_match("/^trino_cast\(.*, 'row ?\(([^']*)\)', \d\)$/s", $sql, $match) !== 1) {
            return null;
        }
        foreach (preg_split('/,(?![^(]*\))/', $match[1]) ?: [] as $place => $field) {
            if (strtolower(explode(' ', trim($field))[0]) === strtolower($name)) {
                return "element_at({$sql}, ".($place + 1).')';
            }
        }

        return null;
    }

    /**
     * What typeof() gives.
     *
     * @param  list<array{string, mixed}>  $inside
     */
    private function typeOf(string $sql, array $inside): string
    {
        [$kind, $value] = count($inside) === 1 ? $inside[0] : ['', null];

        return match (true) {
            strtolower($sql) === 'null' => "'unknown'",
            $kind === 'number' => is_string($value) && ctype_digit($value) ? "'integer'" : "'double'",
            $kind === 'text' => "'varchar(".mb_strlen(str_replace("''", "'", substr($sql, 1, -1))).")'",
            preg_match("/^trino_cast\(.*, '([^']+)', \d\)$/s", $sql, $match) === 1 => "'".str_replace([' ( ', ' (', ' )', ' , '], ['(', '(', ')', ','], $match[1])."'",
            $this->isYesOrNo($sql) => "'boolean'",
            $this->isSpan($sql) => "'interval day to second'",
            preg_match("/^\((?:'\d{4}-\d\d-\d\d'|date\(.*\)) collate moment\)$/", $sql) === 1 => "'date'",
            $this->isList($sql), $this->isTime($sql) => throw new StripeFakeException('typeof() of an array, a map or a time'),
            default => "typeof_of_trino({$sql})",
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
        $item = (string) preg_replace('/^(?:distinct|all) /i', '', $item);
        unset($this->places[$name], $this->noted[$name], $this->switches[$name], $this->times[$name], $this->lists[$name], $this->spans[$name]);
        match (true) {
            $places !== null => null,
            $this->isSpan($item) => $this->spans[$name] = true,
            $this->isTime($item) => $this->times[$name] = true,
            $this->isList($item) => $this->lists[$name] = true,
            $this->isYesOrNo($item) => $this->switches[$name] = $this->noted[$name] = true,
            default => null,
        };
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
        $sql = $this->nameOf($sql);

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
            } elseif (count($item) > 1 && preg_match('/^(?:`[^`]+`|[A-Za-z_]\w*)$/', (string) end($item)) === 1 && preg_match('/^(?:end|null|true|false)$/i', (string) end($item)) !== 1 && preg_match('/[\w)`\']$/', $item[count($item) - 2]) === 1 && ! in_array(strtolower($item[count($item) - 2]), ['not', 'is', 'and', 'or', 'distinct', 'distinct from'], true)) {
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
            } elseif ($isName ? isset(($alias === null ? $this->noted : $this->switches)[strtolower((string) end($match))]) : $this->isYesOrNo($sql)) {
                $alias ??= $isName ? 'as '.self::quote((string) end($match)) : null;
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
        $sql = $this->nameOf($sql);
        if (preg_match('/^(?:[\w`]+\.)?`?(\w+)`?$/', $sql, $match) === 1) {
            return isset($this->switches[strtolower($match[1])]) || in_array(strtolower($sql), ['true', 'false'], true);
        }
        if (preg_match("/^trino_cast\(.*, 'boolean', \d\)$|^(?:element|item)_at\(json_array_of\(json_item\([^()]*, 1\)/s", $sql) === 1) {
            return true;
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
        foreach (SigmaSyntax::tokens($group[1]) as [$kind, $value]) {
            if (($kind === 'name' || $kind === 'quoted') && is_string($value)) {
                $this->own[strtolower(trim($value, '"'))] = true;
                $names[] = self::quote(trim($value, '"'));
            }
        }

        return '('.implode(', ', $names).')';
    }

    /** @param  list<array{string, mixed}>  $tokens */
    private static function has(array $tokens, string $word): bool
    {
        return array_filter($tokens, fn (array $token): bool => in_array($token[0], ['name', 'sign'], true) && is_string($token[1]) && strtolower($token[1]) === $word) !== [];
    }

    /** With marks that SQLite never takes for text. */
    private static function quote(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }
}
