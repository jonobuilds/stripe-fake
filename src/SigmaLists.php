<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use SQLite3;
use SQLite3Stmt;
use stdClass;

/**
 * The functions of Sigma about arrays, maps and rows, and those that take a function such as x -> x + 1.
 *
 * An array is text with JSON here, as Sigma shows it. What each function gives was compared with the answers of Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://trino.io/docs/current/functions/array.html
 */
final class SigmaLists
{
    /** Goes before JSON that is part of an array as it is, and not as text. */
    public const MARK = "\x01";

    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /** Those that give an array, a map or a row. */
    public const GIVE_LISTS = [
        'array_agg', 'array_concat', 'array_distinct', 'array_except', 'array_filter', 'array_intersect', 'array_remove', 'array_reverse', 'array_sort', 'array_union', 'combinations', 'flatten', 'histogram', 'json_array_of', 'json_extract', 'json_parse',
        'json_query', 'map_agg', 'map_concat', 'map_entries', 'map_filter', 'map_from_entries', 'map_keys', 'map_of', 'map_union', 'map_values', 'max_by_of', 'max_of', 'min_by_of', 'min_of', 'multimap_agg', 'ngrams', 'percentiles', 'regexp_extract_all', 'regexp_split', 'repeat', 'row_of',
        'sequence', 'slice', 'split', 'split_to_map', 'transform', 'transform_keys', 'transform_values', 'trim_array', 'zip', 'zip_with',
    ];

    /** @var array<string, SQLite3Stmt> */
    private array $prepared = [];

    public function __construct(private readonly SQLite3 $database) {}

    /** @return array<string, Closure> */
    public function scalars(): array
    {
        $filter = fn (string $list, string $function): string => self::json(array_filter(self::items($list), fn (mixed $one): bool => $this->isTrue($function, $one)));
        $sort = function (string $list, ?string $function = null): string {
            $items = self::items($list);
            usort($items, $function === null ? self::compare(...) : function (mixed $one, mixed $other) use ($function): int {
                $order = $this->result($function, $one, $other);

                return is_int($order) ? $order : throw new StripeFakeException('a function in array_sort() that does not give -1, 0 or 1');
            });

            return self::json($items);
        };

        return [
            'all_match' => fn (string $list, string $function): ?int => $this->matches($list, $function, false),
            'any_match' => fn (string $list, string $function): ?int => $this->matches($list, $function, true),
            'none_match' => fn (string $list, string $function): ?int => ($any = $this->matches($list, $function, true)) === null ? null : 1 - $any,
            'array_concat' => fn (string ...$lists): string => self::json(array_merge(...array_map(self::items(...), array_values($lists)))),
            'array_distinct' => fn (string $list): string => self::json(self::unique(self::items($list))),
            'array_except' => fn (string $list, string $other): string => self::json(self::unique(array_filter(self::items($list), fn (mixed $one): bool => ! self::has(self::items($other), $one)))),
            'array_filter' => $filter,
            'array_intersect' => fn (string $list, string $other): string => self::json(self::unique(array_filter(self::items($list), fn (mixed $one): bool => self::has(self::items($other), $one)))),
            'array_max' => fn (string $list): float|int|string|null => self::most(self::items($list), 1),
            'array_min' => fn (string $list): float|int|string|null => self::most(self::items($list), -1),
            'array_position' => fn (string $list, float|int|string $value): int => 1 + (int) array_key_first(array_filter([...self::items($list), $value], fn (mixed $one): bool => self::same($one, $value))) - (self::has(self::items($list), $value) ? 0 : count(self::items($list)) + 1),
            'array_remove' => fn (string $list, float|int|string $value): string => self::json(array_filter(self::items($list), fn (mixed $one): bool => ! self::same($one, $value))),
            'array_reverse' => fn (string $list): string => self::json(array_reverse(self::items($list))),
            'array_sort' => $sort,
            'array_union' => fn (string $list, string $other): string => self::json(self::unique([...self::items($list), ...self::items($other)])),
            'arrays_overlap' => fn (string $list, string $other): int => (int) (array_filter(self::items($list), fn (mixed $one): bool => $one !== null && self::has(self::items($other), $one)) !== []),
            'cardinality' => fn (string $list): int => count((array) json_decode($list)),
            'combinations' => fn (string $list, int $size): string => self::json(self::combinations(self::items($list), $size)),
            'contains' => fn (string $list, float|int|string $value): int => (int) self::has(self::items($list), $value),
            'element_at' => $at = fn (string $list, float|int|string $place): float|int|string|null => self::plain(self::at($list, $place)),
            'item_at' => fn (string $list, float|int|string $place): float|int|string|null => self::holds($list, $place) ? $at($list, $place) : throw new StripeFakeException(is_int($place) ? "an array has nothing at {$place}" : "a map has no key '{$place}'"),
            'flatten' => fn (string $list): string => self::json(array_merge([], ...array_map(fn (mixed $one): array => is_array($one) ? array_values($one) : [], self::items($list)))),
            'json_item' => fn (float|int|string|null $value, int $isYesOrNo): string => $value === null ? self::MARK.'null' : self::MARK.($isYesOrNo === 1 ? ((bool) $value ? 'true' : 'false') : $value),
            'lambda_of' => fn (string $sql, float|int|string|null ...$with): string => json_encode([$sql, array_values($with)], self::FLAGS),
            'map_concat' => fn (string ...$maps): string => self::map(array_merge(...array_map(self::pairs(...), array_values($maps)))),
            'map_entries' => fn (string $map): string => self::json(self::pairs($map)),
            'map_filter' => fn (string $map, string $function): string => self::map(array_values(array_filter(self::pairs($map), fn (array $pair): bool => $this->isTrue($function, ...$pair)))),
            'map_from_entries' => fn (string $list): string => self::map(array_map(fn (mixed $one): array => is_array($one) ? [$one[0] ?? null, $one[1] ?? null] : throw new StripeFakeException('map_from_entries() of something that has no rows'), self::items($list))),
            'map_keys' => fn (string $map): string => self::json(array_column(self::pairs($map), 0)),
            'map_of' => fn (string $keys = '[]', string $values = '[]'): string => count(self::items($keys)) === count(self::items($values)) ? self::map(array_map(fn (mixed $key, mixed $value): array => [$key, $value], self::items($keys), self::items($values))) : throw new StripeFakeException('a map with another number of keys than values'),
            'map_values' => fn (string $map): string => self::json(array_column(self::pairs($map), 1)),
            'ngrams' => function (string $list, int $size): string {
                $items = self::items($list);

                return self::json(count($items) <= $size ? [$items] : array_map(fn (int $from): array => array_slice($items, $from, $size), range(0, count($items) - $size)));
            },
            'reduce' => function (string $list, float|int|string|null $start, string $function, string $last): float|int|string|null {
                foreach (self::items($list) as $one) {
                    $start = self::plain($this->result($function, $start, $one));
                }

                return self::plain($this->result($last, $start));
            },
            'repeat' => fn (float|int|string $value, int $times): string => self::json(array_fill(0, max(0, $times), self::item($value))),
            'rows_of' => fn (int $width, ?string ...$lists): string => self::json(self::rows($width, array_values($lists))),
            'slice' => fn (string $list, int $from, int $size): string => self::json(array_slice(self::items($list), $from < 0 ? $from : $from - 1, $size)),
            'transform' => fn (string $list, string $function): string => self::json(array_map(fn (mixed $one): mixed => $this->result($function, $one), self::items($list))),
            'transform_keys' => fn (string $list, string $function): string => self::map(array_map(fn (array $pair): array => [$this->result($function, ...$pair), $pair[1]], self::pairs($list))),
            'transform_values' => fn (string $list, string $function): string => self::map(array_map(fn (array $pair): array => [$pair[0], $this->result($function, ...$pair)], self::pairs($list))),
            'trim_array' => fn (string $list, int $less): string => self::json(array_slice(self::items($list), 0, max(0, count(self::items($list)) - $less))),
            'zip' => fn (string ...$lists): string => self::json(self::rows(count($lists), array_values($lists))),
            'zip_with' => fn (string $list, string $other, string $function): string => self::json(array_map(fn (mixed $one, mixed $two): mixed => $this->result($function, $one, $two), self::items($list), self::items($other))),
        ];
    }

    /** @return array<string, Closure> Those that work with null too. */
    public function withNull(): array
    {
        return [
            'json_array_of' => $list = fn (float|int|string|null ...$values): string => self::json(array_map(self::item(...), $values)),
            'row_of' => fn (float|int|string|null ...$values): string => json_encode(array_values(array_map(self::item(...), $values)), self::FLAGS),
        ];
    }

    /** @return array<string, Closure(list<list<mixed>>): mixed> With what every row gave. */
    public function aggregates(): array
    {
        $most = function (array $rows, int $sign, int $by): ?string {
            $rows = array_values(array_filter($rows, fn (mixed $row): bool => is_array($row) && ($row[$by] ?? null) !== null));
            usort($rows, fn (array $one, array $other): int => $sign * self::compare($one[$by] ?? null, $other[$by] ?? null));
            $first = $rows[0] ?? null;
            $size = is_array($first) ? end($first) : 0;

            return $rows === [] ? null : self::json(array_map(self::item(...), array_column(array_slice($rows, 0, is_int($size) ? $size : 0), 0)));
        };

        return [
            'array_agg' => fn (array $rows): ?string => $rows === [] ? null : self::json(array_map(self::item(...), array_column($rows, 0))),
            'histogram' => function (array $rows): ?string {
                $counts = [];
                foreach (array_column($rows, 0) as $value) {
                    if ($value !== null) {
                        $key = self::keyOf(self::item($value));
                        $counts[$key] = [$key, ($counts[$key][1] ?? 0) + 1];
                    }
                }

                return $counts === [] ? null : self::map(array_values($counts));
            },
            'map_agg' => fn (array $rows): ?string => $rows === [] ? null : self::map(array_values(array_map(fn (mixed $row): array => is_array($row) ? [$row[0] ?? null, self::item($row[1] ?? null)] : [null, null], $rows))),
            'map_union' => fn (array $rows): ?string => $rows === [] ? null : self::map(array_merge([], ...array_map(fn (mixed $map): array => is_string($map) ? self::pairs($map) : [], array_column($rows, 0)))),
            'max_of' => fn (array $rows): ?string => $most($rows, -1, 0),
            'min_of' => fn (array $rows): ?string => $most($rows, 1, 0),
            'max_by_of' => fn (array $rows): ?string => $most($rows, -1, 1),
            'min_by_of' => fn (array $rows): ?string => $most($rows, 1, 1),
            'multimap_agg' => function (array $rows): ?string {
                $lists = [];
                foreach ($rows as $row) {
                    if (is_array($row)) {
                        $key = self::keyOf(self::item($row[0] ?? null));
                        $lists[$key] = [$key, [...($lists[$key][1] ?? []), self::item($row[1] ?? null)]];
                    }
                }

                return $lists === [] ? null : self::map(array_values($lists));
            },
            'reduce_agg' => function (array $rows): mixed {
                $value = is_array($rows[0] ?? null) ? $rows[0][1] ?? null : null;
                foreach ($rows as $row) {
                    if (is_array($row) && ($row[0] ?? null) !== null && is_string($row[2] ?? null)) {
                        $value = self::plain($this->result($row[2], $value, $row[0]));
                    }
                }

                return $rows === [] ? null : $value;
            },
        ];
    }

    /** What a value is as a part of an array. */
    public static function item(mixed $value): mixed
    {
        return is_string($value) && str_starts_with($value, self::MARK) ? json_decode(substr($value, 1), false, 512, JSON_THROW_ON_ERROR) : $value;
    }

    /** @return list<mixed> */
    public static function items(string $list): array
    {
        $items = json_decode($list);

        return is_array($items) ? array_values($items) : throw new StripeFakeException("'{$list}' is not an array");
    }

    /** @param  array<mixed>  $items */
    public static function json(array $items): string
    {
        $items = array_values($items);
        if (array_filter($items, is_float(...)) !== []) { // All of an array has one type.
            $items = array_map(fn (mixed $one): mixed => is_int($one) ? (float) $one : $one, $items);
        }

        return json_encode($items, self::FLAGS);
    }

    public static function plain(mixed $value): float|int|string|null
    {
        return is_bool($value) ? (int) $value : (is_scalar($value) ? $value : ($value === null ? null : json_encode($value, self::FLAGS)));
    }

    /** Which of two values comes first, with null at the end. */
    public static function compare(mixed $one, mixed $other): int
    {
        return match (true) {
            $one === null || $other === null => ($one === null ? 1 : 0) <=> ($other === null ? 1 : 0),
            is_string($one) && is_string($other) => strcmp($one, $other) <=> 0,
            default => $one <=> $other,
        };
    }

    /** @param  array<array{mixed, mixed}>  $pairs */
    public static function map(array $pairs): string
    {
        $map = new stdClass;
        foreach ($pairs as [$key, $value]) {
            $map->{self::keyOf($key)} = $value;
        }

        return json_encode($map, self::FLAGS);
    }

    private static function keyOf(mixed $key): string
    {
        return $key === null ? throw new StripeFakeException('a map with null as a key') : (is_string($key) ? $key : (string) self::plain($key));
    }

    /** @return list<array{string, mixed}> */
    private static function pairs(string $map): array
    {
        $given = json_decode($map);
        if (! $given instanceof stdClass) {
            throw new StripeFakeException("'{$map}' is not a map");
        }
        $pairs = [];
        foreach (get_object_vars($given) as $key => $value) {
            $pairs[] = [(string) $key, $value];
        }

        return $pairs;
    }

    private static function at(string $list, float|int|string $place): mixed
    {
        $given = json_decode($list);
        if ($given instanceof stdClass) {
            return get_object_vars($given)[(string) $place] ?? null;
        }
        $items = self::items($list);

        return $items[(int) $place < 0 ? count($items) + (int) $place : (int) $place - 1] ?? null;
    }

    private static function holds(string $list, float|int|string $place): bool
    {
        $given = json_decode($list);

        return $given instanceof stdClass ? array_key_exists((string) $place, get_object_vars($given)) : is_int($place) && $place >= 1 && $place <= count(self::items($list));
    }

    /**
     * What UNNEST makes of several arrays, of a map, and of an array of rows.
     *
     * @param  list<string|null>  $lists
     * @return list<list<mixed>>
     */
    private static function rows(int $width, array $lists): array
    {
        $columns = [];
        foreach ($lists as $list) {
            $given = json_decode($list ?? '[]');
            $rows = $given instanceof stdClass ? self::pairs((string) $list) : self::items($list ?? '[]');
            $size = $given instanceof stdClass ? 2 : ($width > count($lists) && is_array($rows[0] ?? null) ? count($rows[0]) : 1);
            for ($place = 0; $place < $size; $place++) {
                $columns[] = $size === 1 ? $rows : array_map(fn (mixed $row): mixed => is_array($row) ? $row[$place] ?? null : null, $rows);
            }
        }
        $height = max([0, ...array_map(count(...), $columns)]);
        if ($height > 0 && count($columns) !== $width) {
            throw new StripeFakeException("an UNNEST with {$width} names for ".count($columns).' columns');
        }

        return $height === 0 ? [] : array_map(fn (int $row): array => array_map(fn (array $column): mixed => $column[$row] ?? null, $columns), range(0, $height - 1));
    }

    /**
     * @param  list<mixed>  $items
     * @return list<list<mixed>>
     */
    private static function combinations(array $items, int $size): array
    {
        if ($size === 0) {
            return [[]];
        }
        $all = [];
        foreach ($items as $place => $item) {
            foreach (self::combinations(array_slice($items, $place + 1), $size - 1) as $rest) {
                $all[] = [$item, ...$rest];
            }
        }

        return $all;
    }

    /** @param  list<mixed>  $items */
    private static function most(array $items, int $sign): float|int|string|null
    {
        $best = $items[0] ?? null;
        foreach ($items as $item) {
            if ($item === null) {
                return null;
            }
            $best = $sign * self::compare($item, $best) > 0 ? $item : $best;
        }

        return self::plain($best);
    }

    private static function same(mixed $one, mixed $other): bool
    {
        [$one, $other] = [self::plain($one), self::plain($other)];

        return is_string($one) || is_string($other) || $one === null || $other === null ? $one === $other : (float) $one === (float) $other;
    }

    /** @param  list<mixed>  $items */
    private static function has(array $items, mixed $value): bool
    {
        return array_filter($items, fn (mixed $one): bool => self::same($one, $value)) !== [];
    }

    /**
     * @param  array<mixed>  $items
     * @return list<mixed>
     */
    private static function unique(array $items): array
    {
        $done = [];
        foreach ($items as $item) {
            if (! self::has($done, $item)) {
                $done[] = $item;
            }
        }

        return $done;
    }

    private function isTrue(string $function, mixed ...$values): bool
    {
        return in_array($this->result($function, ...$values), [true, 1], true);
    }

    /** Whether one item, or else every item, does what a function asks: null when only a null keeps it from being sure. */
    private function matches(string $list, string $function, bool $isAny): ?int
    {
        $isUnsure = false;
        foreach (self::items($list) as $one) {
            $result = $this->result($function, $one);
            $isUnsure = $isUnsure || $result === null;
            if ($result !== null && in_array($result, [true, 1], true) === $isAny) {
                return (int) $isAny;
            }
        }

        return $isUnsure ? null : (int) ! $isAny;
    }

    /** What a function such as x -> x + 1 gives. SigmaSql wrote its SQL, with :p0 for what it takes and :c0 for what it uses of the row. */
    private function result(string $function, mixed ...$values): mixed
    {
        $lambda = json_decode($function);
        [$sql, $with] = is_array($lambda) && is_string($lambda[0] ?? null) && is_array($lambda[1] ?? null) ? $lambda : throw new StripeFakeException('something else where a function such as x -> x + 1 should be');
        if ($sql === ':p0') {
            return $values[0] ?? null;
        }
        $this->prepared[$sql] ??= $this->database->prepare("select {$sql}") ?: throw new StripeFakeException($this->database->lastErrorMsg());
        $statement = $this->prepared[$sql];
        foreach (['p' => array_values($values), 'c' => $with] as $letter => $all) {
            foreach ($all as $place => $value) {
                $statement->bindValue(":{$letter}{$place}", self::plain($value));
            }
        }
        $result = $statement->execute();
        $row = $result === false ? false : $result->fetchArray(SQLITE3_NUM);
        $statement->reset();

        return is_array($row) ? self::item($row[0]) : null;
    }
}
