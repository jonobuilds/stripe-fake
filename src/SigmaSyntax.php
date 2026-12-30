<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Rewrites the parts of a query for Sigma that SQLite has no words for, before SigmaSql writes the rest.
 *
 * What each one gives was compared with the answers of Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://trino.io/docs/current/sql/select.html
 */
final class SigmaSyntax
{
    private const SET_WORDS = ['except', 'intersect', 'union'];

    /** Functions that make one value of many rows. */
    private const AGGREGATES = [
        'any_value', 'approx_distinct', 'approx_percentile', 'arbitrary', 'array_agg', 'avg', 'bitwise_and_agg', 'bitwise_or_agg', 'bool_and', 'bool_or', 'corr', 'count', 'count_if', 'covar_pop', 'covar_samp', 'every', 'geometric_mean', 'histogram',
        'map_agg', 'map_union', 'max', 'max_by', 'min', 'min_by', 'multimap_agg', 'reduce_agg', 'regr_intercept', 'regr_slope', 'skewness', 'stddev', 'stddev_pop', 'stddev_samp', 'sum', 'var_pop', 'var_samp', 'variance',
    ];

    /**
     * Gives what a function such as x -> x + 1 takes a number, so that nothing else can have the same name.
     *
     * @param  list<array{string, mixed}>  $tokens
     * @return list<array{string, mixed}>
     */
    public static function withLambdas(array $tokens, int &$number): array
    {
        foreach ($tokens as $at => $token) {
            if ($token !== ['sign', '->']) {
                continue;
            }
            $given = $tokens[$at - 1] ?? ['', null];
            $names = $given[0] === 'group' ? array_map(fn (array $one): string => self::word($one[0] ?? null), self::split(self::tokens($given[1]), ',')) : [self::word($given)];
            $size = 0;
            while (isset($tokens[$at + 1 + $size]) && $tokens[$at + 1 + $size] !== ['sign', ',']) {
                $size++;
            }
            $body = array_slice($tokens, $at + 1, $size);
            $parameters = [];
            foreach (array_filter($names, fn (string $name): bool => $name !== '') as $name) {
                $parameters[] = ['parameter', (string) ++$number];
                $body = self::replaced($body, $name, end($parameters));
            }
            $lambda = ['lambda', [['group', $parameters], ['group', self::withLambdas($body, $number)]]];

            return [...self::withLambdas(array_slice($tokens, 0, max(0, $at - 1)), $number), $lambda, ...self::withLambdas(array_slice($tokens, $at + 1 + $size), $number)];
        }

        $done = [];
        foreach ($tokens as $at => [$kind, $value]) {
            $inside = self::tokens($value);
            if ($kind === 'group' && in_array(self::word($tokens[$at - 1] ?? null), ['cast', 'try_cast'], true)) { // The names in a type are not columns.
                $parts = self::split($inside, 'as');
                $inside = [...$parts[0], ['name', 'as'], ['type', self::type($parts[1] ?? [])]];
            }
            $done[] = [$kind, is_array($value) ? self::withLambdas($inside, $number) : $value];
        }

        return $done;
    }

    /** @param  list<array{string, mixed}>  $tokens */
    private static function type(array $tokens): string
    {
        return strtolower(implode(' ', array_map(fn (array $token): string => is_string($token[1]) ? $token[1] : '('.self::type(self::tokens($token[1])).')', $tokens)));
    }

    /**
     * An array, a map or a query that looks at the tables before it, as a table: SQLite calls it json_each(), with a column "value".
     *
     * @param  list<array{string, mixed}>  $tokens
     * @return list<array{string, mixed}>
     */
    public static function withoutUnnest(array $tokens): array
    {
        foreach ($tokens as $at => $token) {
            $word = self::word($token);
            if (! in_array($word, ['unnest', 'lateral'], true) || ($tokens[$at + 1][0] ?? null) !== 'group') {
                continue;
            }
            $inside = self::tokens($tokens[$at + 1][1]);
            $rest = array_slice($tokens, $at + 2);
            $isNumbered = self::word($rest[0] ?? null) === 'with' && self::word($rest[1] ?? null) === 'ordinality';
            $rest = array_slice($rest, $isNumbered ? 2 : 0);
            $hasAs = self::word($rest[0] ?? null) === 'as';
            $rest = array_slice($rest, $hasAs ? 1 : 0);
            $table = '_unnest'.count($rest);
            if (in_array($rest[0][0] ?? null, ['name', 'quoted'], true) && ($hasAs || ! self::isClause($rest[0]))) {
                $table = trim(is_string($rest[0][1]) ? $rest[0][1] : '', '"');
                $rest = array_slice($rest, 1);
            }
            $columns = null;
            if (($rest[0][0] ?? null) === 'group') {
                $columns = array_map(fn (array $one): string => trim(is_string($one[0][1] ?? null) ? $one[0][1] : '', '"'), self::split(self::tokens($rest[0][1]), ','));
                $rest = array_slice($rest, 1);
            }
            if ($word === 'lateral') {
                $columns ??= self::namesOf($inside);
                $names = array_map(fn (int $place): array => ['quoted', "\"_c{$place}\""], array_keys($columns));
                $row = [];
                foreach ($names as $name) {
                    array_push($row, ...($row === [] ? [] : [['sign', ',']]), ...[$name]);
                }
                $from = [['group', [['name', 'select'], ['name', 'array_agg'], ['group', [['name', 'row'], ['group', $row]]], ['name', 'from'], ['group', $inside], ['name', 'as'], ['name', '_lateral'], ['group', $row]]]];
                $isRow = true;
            } else {
                $arrays = count(self::split($inside, ','));
                $columns ??= array_map(fn (int $place): string => "_col{$place}", range(0, $arrays - 1 + ($isNumbered ? 1 : 0)));
                $width = count($columns) - ($isNumbered ? 1 : 0);
                $isRow = $arrays > 1 || $width > 1;
                $from = $isRow ? [['name', 'rows_of'], ['group', [['number', (string) $width], ['sign', ','], ...$inside]]] : $inside;
            }
            $source = '`'.str_replace('`', '``', $table).'`.';
            $values = [];
            foreach ($columns as $place => $name) {
                $values[strtolower($name)] = [['raw', match (true) {
                    $isNumbered && $place === count($columns) - 1 => "({$source}key + 1)",
                    $isRow => "element_at({$source}value, ".($place + 1).')',
                    default => "{$source}value",
                }], $name];
            }
            $tokens = [...self::withStars(array_slice($tokens, 0, $at), $rest, $table, $values), ['name', 'json_each'], ['group', $from], ['name', 'as'], ['quoted', "\"{$table}\""], ...$rest];
            foreach ($values as $name => [$value]) {
                $tokens = self::renamed($tokens, (string) $name, $table, $value);
            }

            return self::withoutUnnest($tokens);
        }

        return $tokens;
    }

    /**
     * GROUP BY ROLLUP, CUBE and GROUPING SETS, as one query for each set of columns.
     *
     * @param  list<array{string, mixed}>  $tokens
     * @return list<array{string, mixed}>
     */
    public static function withoutGroupingSets(array $tokens): array
    {
        $words = array_map(self::word(...), $tokens);
        foreach ($words as $at => $word) {
            if ($word !== 'group' || ($words[$at + 1] ?? '') !== 'by') {
                continue;
            }
            $end = $at + 2;
            while (isset($tokens[$end]) && ! in_array($words[$end], ['having', 'order', 'limit', 'offset', 'fetch', 'window', ...self::SET_WORDS], true)) {
                $end++;
            }
            $items = self::split(array_slice($tokens, $at + 2, $end - $at - 2), ',');
            if (array_filter($items, fn (array $item): bool => self::isSets($item)) === []) {
                continue;
            }
            $start = $at;
            while ($start > 0 && $words[$start] !== 'select') {
                $start--;
            }
            $last = $end;
            while (isset($tokens[$last]) && ! in_array($words[$last], ['order', 'limit', 'offset', 'fetch', ...self::SET_WORDS], true)) {
                $last++;
            }
            if (in_array('over', array_slice($words, $start, $last - $start), true)) {
                throw new StripeFakeException('a window function together with grouping sets');
            }
            $sets = [[]];
            foreach ($items as $item) {
                $sets = array_merge(...array_map(fn (array $set): array => array_map(fn (array $more): array => [...$set, ...$more], self::sets($item)), $sets));
            }
            $isLast = ! in_array($words[$last] ?? '', self::SET_WORDS, true) && array_intersect(array_slice($words, 0, $start), self::SET_WORDS) === [];
            $made = self::grouped(array_slice($tokens, $start, $at - $start), array_slice($tokens, $end, $last - $end), $sets, $isLast ? array_slice($tokens, $last) : []);

            return [...array_slice($tokens, 0, $start), ...$made, ...($isLast ? [] : self::withoutGroupingSets(array_slice($tokens, $last)))];
        }

        return $tokens;
    }

    public static function word(mixed $token): string
    {
        return is_array($token) && ($token[0] ?? null) === 'name' && is_string($token[1] ?? null) ? strtolower($token[1]) : '';
    }

    /** @return list<array{string, mixed}> */
    public static function tokens(mixed $value): array
    {
        $tokens = [];
        foreach (is_array($value) ? $value : [] as $token) {
            if (is_array($token) && is_string($token[0] ?? null)) {
                $tokens[] = [$token[0], $token[1] ?? null];
            }
        }

        return $tokens;
    }

    /**
     * @param  list<array{string, mixed}>  $tokens
     * @return non-empty-list<list<array{string, mixed}>>
     */
    public static function split(array $tokens, string $at): array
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

    /**
     * @param  list<array{string, mixed}>  $select  From SELECT to GROUP BY.
     * @param  list<array{string, mixed}>  $having
     * @param  list<list<list<array{string, mixed}>>>  $sets
     * @param  list<array{string, mixed}>  $after  The order, and how many rows.
     * @return list<array{string, mixed}>
     */
    private static function grouped(array $select, array $having, array $sets, array $after): array
    {
        $isDistinct = self::word($select[1] ?? null) === 'distinct';
        $select = array_slice($select, $isDistinct ? 2 : 1);
        $from = 0;
        while (isset($select[$from]) && self::word($select[$from]) !== 'from') {
            $from++;
        }
        $items = [];
        $outside = [];
        foreach (self::split(array_slice($select, 0, $from), ',') as $place => $item) {
            $name = self::nameOf($item);
            $last = end($item);
            if ($name !== null && count($item) > 1 && $last !== false && ($item[count($item) - 2] ?? null) !== ['sign', '.']) {
                $item = array_slice($item, 0, self::word($item[count($item) - 2] ?? null) === 'as' ? -2 : -1);
            }
            $name ??= "_col{$place}";
            $items[] = [$name, $item];
            array_push($outside, ...($outside === [] ? [] : [['sign', ',']]), ...[['quoted', "\"{$name}\""]]);
        }
        $shown = count($items);
        $order = [];
        $by = 0;
        if (self::word($after[0] ?? null) === 'order') {
            $by = 2;
            while (isset($after[$by]) && ! in_array(self::word($after[$by]), ['limit', 'offset', 'fetch'], true)) {
                $by++;
            }
            foreach (self::split(array_slice($after, 2, $by - 2), ',') as $one) {
                $size = count($one);
                while ($size > 1 && in_array(self::word($one[$size - 1]), ['asc', 'desc', 'nulls', 'first', 'last'], true)) {
                    $size--;
                }
                $what = array_slice($one, 0, $size);
                $isShown = $size === 1 && ($what[0][0] === 'number' || in_array(strtolower(trim(is_string($what[0][1]) ? $what[0][1] : '', '"')), array_map(fn (array $item): string => strtolower($item[0]), array_slice($items, 0, $shown)), true));
                if (! $isShown) {
                    foreach (array_slice($items, 0, $shown) as [$name, $item]) {
                        $what = count($item) === 1 && self::word($item[0]) === strtolower($name) ? $what : self::replaced($what, $name, ['group', $item]);
                    }
                    $items[] = ['_order'.count($items), $what];
                    $what = [['quoted', '"_order'.(count($items) - 1).'"']];
                }
                array_push($order, ...($order === [] ? [['name', 'order'], ['name', 'by']] : [['sign', ',']]), ...$what, ...array_slice($one, $size));
            }
        }
        $all = [];
        foreach ($sets as $set) {
            foreach ($set as $column) {
                $all[self::key($column)] = $column;
            }
        }
        $inside = [];
        foreach ($sets as $set) {
            $has = array_map(self::key(...), $set);
            $missing = array_values(array_filter(array_map(strval(...), array_keys($all)), fn (string $key): bool => ! in_array($key, $has, true)));
            array_push($inside, ...($inside === [] ? [] : [['name', 'union'], ['name', 'all']]), ...[['name', 'select']]);
            foreach ($items as $place => [$name, $item]) {
                array_push($inside, ...($place === 0 ? [] : [['sign', ',']]), ...self::blanked($item, $missing), ...[['name', 'as'], ['quoted', "\"{$name}\""]]);
            }
            array_push($inside, ...array_slice($select, $from));
            $columns = [];
            foreach ($set as $column) {
                array_push($columns, ...($columns === [] ? [['name', 'group'], ['name', 'by']] : [['sign', ',']]), ...$column);
            }
            $isOne = $columns === [] && ! self::hasAggregate(array_merge($having, ...array_column($items, 1)));
            array_push($inside, ...($isOne ? [['name', 'group'], ['name', 'by'], ['name', 'null']] : $columns), ...self::blanked($having, $missing));
        }

        return [['name', 'select'], ...($isDistinct ? [['name', 'distinct']] : []), ...$outside, ['name', 'from'], ['group', $inside], ...$order, ...array_slice($after, $by)];
    }

    /**
     * What is null, and what grouping() gives, where these columns are not grouped by.
     *
     * @param  list<array{string, mixed}>  $tokens
     * @param  list<string>  $missing
     * @return list<array{string, mixed}>
     */
    private static function blanked(array $tokens, array $missing): array
    {
        $done = [];
        for ($at = 0; $at < count($tokens); $at++) {
            [$kind, $value] = $tokens[$at];
            $word = self::word($tokens[$at]);
            $next = $tokens[$at + 1] ?? ['', null];
            if ($word === 'grouping' && $next[0] === 'group') {
                $number = 0;
                foreach (self::split(self::tokens($next[1]), ',') as $column) {
                    if (array_filter($column, fn (array $one): bool => $one[0] === 'group') !== []) {
                        throw new StripeFakeException('grouping() of something that is not a column'); // Stripe refuses it too, also when a column has the name of what is selected.
                    }
                    $number = $number * 2 + (in_array(self::key($column), $missing, true) ? 1 : 0);
                }
                $done[] = ['number', (string) $number];
                $at++;
            } elseif (in_array($word, self::AGGREGATES, true) && $next[0] === 'group') { // The rows that it is about still have the column.
                array_push($done, $tokens[$at], $next);
                $at++;
                if (self::word($tokens[$at + 1] ?? null) === 'filter') {
                    array_push($done, ...array_slice($tokens, $at + 1, 2));
                    $at += 2;
                }
            } elseif (is_array($value)) {
                $done[] = [$kind, self::blanked(self::tokens($value), $missing)];
            } elseif (in_array($kind, ['name', 'quoted'], true)) {
                $column = [$tokens[$at]];
                while ($next === ['sign', '.'] && isset($tokens[$at + 2])) {
                    array_push($column, $next, $tokens[$at + 2]);
                    $at += 2;
                    $next = $tokens[$at + 1] ?? ['', null];
                }
                array_push($done, ...($next[0] !== 'group' && in_array(self::key($column), $missing, true) ? [['name', 'null']] : $column));
            } else {
                $done[] = $tokens[$at];
            }
        }

        return $done;
    }

    /** @param  list<array{string, mixed}>  $tokens */
    private static function hasAggregate(array $tokens): bool
    {
        foreach ($tokens as $at => $token) {
            if (in_array(self::word($token), self::AGGREGATES, true) && ($tokens[$at + 1][0] ?? null) === 'group' || is_array($token[1]) && self::hasAggregate(self::tokens($token[1]))) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<array{string, mixed}>  $item */
    private static function isSets(array $item): bool
    {
        $word = self::word($item[0] ?? null);

        return in_array($word, ['rollup', 'cube'], true) && ($item[1][0] ?? null) === 'group' || $word === 'grouping' && self::word($item[1] ?? null) === 'sets';
    }

    /**
     * The sets of columns that a part of GROUP BY stands for.
     *
     * @param  list<array{string, mixed}>  $item
     * @return list<list<list<array{string, mixed}>>>
     */
    private static function sets(array $item): array
    {
        if (! self::isSets($item)) {
            return [self::columnsOf($item)];
        }
        $word = self::word($item[0]);
        $parts = self::split(self::tokens($item[$word === 'grouping' ? 2 : 1][1] ?? null), ',');
        if ($word === 'grouping') {
            return array_merge(...array_map(self::sets(...), $parts));
        }
        $parts = array_map(function (array $part): array {
            $columns = self::columnsOf($part);
            foreach ($columns as $column) {
                if (self::word($column[0] ?? null) === '' && ($column[0][0] ?? null) !== 'quoted' || count($column) % 2 === 0) {
                    throw new StripeFakeException('GROUP BY expression must be a column reference'); // What Stripe answers.
                }
            }

            return $columns;
        }, $parts);
        if ($word === 'rollup') {
            return array_map(fn (int $size): array => array_merge([], ...array_slice($parts, 0, $size)), range(count($parts), 0));
        }

        return array_map(fn (int $which): array => array_merge([], ...array_values(array_filter($parts, fn (int $place): bool => ($which & (1 << $place)) !== 0, ARRAY_FILTER_USE_KEY))), range(2 ** count($parts) - 1, 0));
    }

    /**
     * @param  list<array{string, mixed}>  $item  Such as a, or (a, b).
     * @return list<list<array{string, mixed}>>
     */
    private static function columnsOf(array $item): array
    {
        if (count($item) !== 1 || $item[0][0] !== 'group') {
            return [$item];
        }

        return array_values(array_filter(self::split(self::tokens($item[0][1]), ','), fn (array $column): bool => $column !== []));
    }

    /**
     * What says whether two mentions are of one column.
     *
     * @param  list<array{string, mixed}>  $column
     */
    private static function key(array $column): string
    {
        $last = end($column);
        $isName = array_filter($column, fn (array $one): bool => ! in_array($one[0], ['name', 'quoted'], true) && $one !== ['sign', '.']) === [];

        return $isName && $last !== false && is_string($last[1]) ? strtolower(trim($last[1], '"')) : (string) json_encode($column);
    }

    /**
     * The name that something selected has, or null without one.
     *
     * @param  list<array{string, mixed}>  $item
     */
    private static function nameOf(array $item): ?string
    {
        $last = end($item);
        if ($last === false || ! in_array($last[0], ['name', 'quoted'], true) || ! is_string($last[1]) || in_array(self::word($last), ['end', 'null', 'true', 'false'], true)) {
            return null;
        }

        return trim($last[1], '"');
    }

    /**
     * @param  list<array{string, mixed}>  $query
     * @return list<string>
     */
    private static function namesOf(array $query): array
    {
        $size = 1;
        while (isset($query[$size]) && self::word($query[$size]) !== 'from') {
            $size++;
        }
        $names = [];
        foreach (self::split(array_slice($query, 1, $size - 1), ',') as $place => $item) {
            if ($item === [['sign', '*']]) {
                throw new StripeFakeException('LATERAL (SELECT *) without names for its columns');
            }
            $names[] = self::nameOf($item) ?? "_col{$place}";
        }

        return $names;
    }

    /**
     * SELECT * with the columns of an array instead of those of json_each().
     *
     * @param  list<array{string, mixed}>  $before
     * @param  list<array{string, mixed}>  $after
     * @param  array<string, array{array{string, mixed}, string}>  $values
     * @return list<array{string, mixed}>
     */
    private static function withStars(array $before, array $after, string $table, array $values): array
    {
        $select = count($before) - 1;
        while ($select > 0 && self::word($before[$select]) !== 'select') {
            $select--;
        }
        $from = $select;
        while (isset($before[$from]) && self::word($before[$from]) !== 'from') {
            $from++;
        }
        $own = [];
        foreach ($values as [$value, $name]) {
            array_push($own, ...($own === [] ? [] : [['sign', ',']]), ...[$value, ['name', 'as'], ['quoted', "\"{$name}\""]]);
        }
        for ($at = $from + 1; $at < count($before); $at++) { // A query between brackets needs a name for its columns.
            if ($before[$at][0] === 'group' && in_array(self::word($before[$at - 1]) ?: $before[$at - 1][1], ['from', 'join', ','], true) && (! isset($before[$at + 1]) || $before[$at + 1] === ['sign', ','] || self::isClause($before[$at + 1]))) {
                array_splice($before, $at + 1, 0, [['name', 'as'], ['quoted', "\"_from{$at}\""]]);
            }
        }
        $done = array_slice($before, 0, $select + 1);
        foreach (self::split(array_slice($before, $select + 1, max(0, $from - $select - 1)), ',') as $place => $item) {
            $isAll = $item === [['sign', '*']];
            if ($isAll) {
                $item = [];
                foreach (self::tablesOf(array_slice($before, $from), $after) as $other) {
                    array_push($item, ['quoted', "\"{$other}\""], ['sign', '.'], ['sign', '*'], ['sign', ',']);
                }
                array_push($item, ...$own);
            } elseif (count($item) === 3 && $item[2] === ['sign', '*'] && is_string($item[0][1]) && strtolower(trim($item[0][1], '"')) === strtolower($table)) {
                $item = $own;
            }
            array_push($done, ...($place === 0 ? [] : [['sign', ',']]), ...$item);
        }

        return [...$done, ...array_slice($before, $from)];
    }

    /**
     * The names of the other tables in a FROM.
     *
     * @param  list<array{string, mixed}>  $before
     * @param  list<array{string, mixed}>  $after
     * @return list<string>
     */
    private static function tablesOf(array $before, array $after): array
    {
        $names = [];
        foreach ([[...$before], $after] as $tokens) {
            foreach ($tokens as $at => $token) {
                $word = self::word($token);
                if (in_array($word, ['where', 'group', 'order', 'limit', 'having', ...self::SET_WORDS], true)) {
                    break;
                }
                if ($word !== 'from' && $word !== 'join' && $token !== ['sign', ','] || ! isset($tokens[$at + 1])) {
                    continue;
                }
                $isCall = in_array(self::word($tokens[$at + 1]), ['unnest', 'lateral', 'json_each'], true);
                $next = $at + ($isCall ? 3 : 2);
                $next += self::word($tokens[$next] ?? null) === 'with' ? 2 : 0;
                $next += self::word($tokens[$next] ?? null) === 'as' ? 1 : 0;
                $name = isset($tokens[$next]) && in_array($tokens[$next][0], ['name', 'quoted'], true) && ! self::isClause($tokens[$next]) ? $tokens[$next][1] : ($isCall ? null : $tokens[$at + 1][1]);
                if (is_string($name)) {
                    $names[] = trim($name, '"');
                }
            }
        }

        return $names;
    }

    /** @param  array{string, mixed}  $token */
    private static function isClause(array $token): bool
    {
        return in_array(self::word($token), ['where', 'group', 'order', 'limit', 'having', 'offset', 'fetch', 'window', 'on', 'using', 'cross', 'join', 'inner', 'left', 'right', 'full', 'natural', ...self::SET_WORDS], true);
    }

    /**
     * @param  list<array{string, mixed}>  $tokens
     * @param  array{string, mixed}  $with
     * @return list<array{string, mixed}>
     */
    private static function replaced(array $tokens, string $name, array $with): array
    {
        $done = [];
        foreach ($tokens as $at => $token) {
            $isIt = in_array($token[0], ['name', 'quoted'], true) && is_string($token[1]) && strtolower(trim($token[1], '"')) === strtolower($name) && ($tokens[$at - 1] ?? null) !== ['sign', '.'] && ($tokens[$at + 1][0] ?? null) !== 'group';
            $done[] = $isIt ? $with : [$token[0], is_array($token[1]) ? self::replaced(self::tokens($token[1]), $name, $with) : $token[1]];
        }

        return $done;
    }

    /**
     * @param  list<array{string, mixed}>  $tokens
     * @param  array{string, mixed}  $with
     * @return list<array{string, mixed}>
     */
    private static function renamed(array $tokens, string $name, string $table, array $with): array
    {
        $done = [];
        $isSelected = false;
        foreach ($tokens as $at => [$kind, $value]) {
            $word = self::word([$kind, $value]);
            $isSelected = $word === 'select' || ($isSelected && $word !== 'from');
            $isIt = in_array($kind, ['name', 'quoted'], true) && is_string($value) && strtolower(trim($value, '"')) === $name && self::word($tokens[$at - 1] ?? null) !== 'as' && ($tokens[$at + 1][0] ?? null) !== 'group';
            $isOf = ($tokens[$at - 1] ?? null) === ['sign', '.'];
            if ($isIt && $isOf) {
                $isIt = is_string($tokens[$at - 2][1] ?? null) && strtolower(trim($tokens[$at - 2][1], '"')) === strtolower($table);
                $done = $isIt ? array_slice($done, 0, -2) : $done;
            }
            if (! $isIt) {
                $done[] = [$kind, is_array($value) ? self::renamed(self::tokens($value), $name, $table, $with) : $value];

                continue;
            }
            $before = $tokens[$at - ($isOf ? 3 : 1)] ?? null;
            $after = $tokens[$at + 1] ?? null;
            $isWhole = $isSelected && (in_array(self::word($before), ['select', 'distinct'], true) || $before === ['sign', ',']) && (self::word($after) === 'from' || $after === ['sign', ',']);
            array_push($done, $with, ...($isWhole ? [['name', 'as'], ['name', $value]] : []));
        }

        return $done;
    }
}
