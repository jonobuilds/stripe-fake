<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use Normalizer;
use SQLite3;
use Throwable;

/**
 * The functions that a query of Sigma can use and SQLite does not have, or has in another way.
 *
 * What each one gives was compared with the answers of Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/stripe-data/write-queries
 */
final class SigmaFunctions
{
    /** Those that work with null too. For the others the result is null as soon as something is. */
    private const WITH_NULL = ['array_join', 'boolean_text', 'concat_ws', 'decimalize_amount', 'decimalize_amount_deprecated', 'decimalize_amount_no_display', 'stringify_amount'];

    /** The parts of a time in date_format() of Trino, and in that of PHP. */
    private const FORMATS = [
        '%a' => 'D', '%b' => 'M', '%c' => 'n', '%d' => 'd', '%e' => 'j', '%f' => 'u', '%H' => 'H', '%h' => 'h', '%I' => 'h', '%i' => 'i', '%k' => 'G', '%l' => 'g',
        '%M' => 'F', '%m' => 'm', '%p' => 'A', '%r' => 'h:i:s A', '%S' => 's', '%s' => 's', '%T' => 'H:i:s', '%v' => 'W', '%W' => 'l', '%x' => 'o', '%Y' => 'Y', '%y' => 'y',
    ];

    public function __construct(private readonly SQLite3 $database) {}

    public function register(): void
    {
        $lists = new SigmaLists($this->database);
        $withNull = [...self::WITH_NULL, ...array_keys($lists->withNull())];
        foreach ([...$this->scalars(), ...$this->texts(), ...self::spans(), ...$lists->scalars(), ...$lists->withNull()] as $name => $function) {
            $isStrict = ! in_array($name, $withNull, true) && ! in_array($name, ['json_item', 'lambda_of', 'reduce', 'rows_of'], true);
            $this->database->createFunction($name, fn (mixed ...$values): mixed => $isStrict && in_array(null, $values, true) ? null : $function(...array_values($values)));
        }
        foreach ([...$this->aggregates(), ...$lists->aggregates()] as $name => $finish) {
            $this->database->createAggregate($name, function (mixed $rows, int $number, mixed ...$values): array {
                $rows = is_array($rows) ? $rows : [];
                $rows[] = array_values($values);

                return $rows;
            }, fn (mixed $rows): mixed => $finish(is_array($rows) ? array_map(array_values(...), array_values(array_filter($rows, is_array(...)))) : []));
        }
        $this->database->createCollation('span', fn (string $one, string $other): int => self::seconds($one) <=> self::seconds($other));
        $this->database->createCollation('moment', fn (string $one, string $other): int => self::full($one) <=> self::full($other));
    }

    /** What a type of Trino makes of a value. */
    public static function cast(mixed $value, string $type, int $isTry): mixed
    {
        try {
            $text = is_scalar($value) ? (string) $value : '';

            return match (true) {
                str_starts_with($type, 'varchar'), str_starts_with($type, 'char') => is_float($value) ? self::scientific($value) : preg_replace('/(:\d\d)\.000$/', '$1', $text),
                in_array($type, ['bigint', 'int', 'integer', 'smallint', 'tinyint'], true) => is_numeric($text) ? (int) round((float) $text) : throw new StripeFakeException("Cannot cast '{$text}' to {$type}"),
                in_array($type, ['double', 'real', 'float'], true) => is_numeric($text) ? (float) $text : throw new StripeFakeException("Cannot cast '{$text}' to {$type}"),
                str_starts_with($type, 'decimal') => is_numeric($text) ? round((float) $text, self::places($type)) : throw new StripeFakeException("Cannot cast '{$text}' to {$type}"),
                $type === 'boolean' => in_array(strtolower($text), ['1', 't', 'true'], true) ? 1 : (in_array(strtolower($text), ['0', 'f', 'false'], true) ? 0 : throw new StripeFakeException("Cannot cast '{$text}' to boolean")),
                $type === 'date' => substr(self::text(self::moment($text), $text), 0, 10),
                str_starts_with($type, 'timestamp') => self::text(self::moment($text), ''),
                $type === 'json' => $text,
                default => self::castParts($text, $type, $isTry),
            };
        } catch (Throwable $error) {
            return $isTry === 1 ? null : throw $error;
        }
    }

    public static function places(string $type): int
    {
        return preg_match('/\((\d+) , (\d+)\)|\((\d+),(\d+)\)/', $type, $match) === 1 ? (int) end($match) : 0;
    }

    /** @return array<string, Closure> */
    private function scalars(): array
    {
        $part = fn (string $format): Closure => fn (string $time): int => (int) (preg_match('/^(-?)(\d+) (\d\d):(\d\d):(\d\d)/', $time, $since) === 1 ? $since[1].match ($format) {
            'j' => $since[2],
            'G' => $since[3],
            'i' => $since[4],
            's' => $since[5],
            default => throw new StripeFakeException('a part of the time between two times that is not a day, hour, minute or second'),
        } : self::moment($time)->format($format));
        $format = fn (string $time, string $format): string => preg_replace_callback('/%./', fn (array $match): string => match ($match[0]) {
            '%%' => '%',
            '%j' => str_pad((string) (1 + (int) self::moment($time)->format('z')), 3, '0', STR_PAD_LEFT),
            default => isset(self::FORMATS[$match[0]]) ? self::moment($time)->format(self::FORMATS[$match[0]]) : throw new StripeFakeException("{$match[0]} in a date format"),
        }, $format) ?? '';
        $zoned = fn (string $time, string $zone): string => self::moment($time)->setTimezone(new DateTimeZone($zone))->format('Y-m-d H:i:s.v')." {$zone}";
        $amount = fn (string $currency, float|int|string $amount): string => ReportContents::money((int) $amount, strtolower($currency));

        return [
            'abs' => abs(...),
            'array_join' => fn (?string $list, string $between, ?string $null = null): ?string => $list === null ? null : implode($between, array_map(self::word(...), array_filter(array_map(fn (mixed $one): mixed => $one ?? $null, SigmaLists::items($list)), fn (mixed $one): bool => $one !== null))),
            'at_timezone' => $zoned,
            'boolean_text' => fn (float|int|string|null $value): ?string => $value === null ? null : ((bool) $value ? 'true' : 'false'),
            'cbrt' => fn (float|int $value): float => $value ** (1 / 3),
            'ceil' => self::rounded(ceil(...)), 'ceiling' => self::rounded(ceil(...)), 'floor' => self::rounded(floor(...)), 'truncate' => self::rounded(fn (float $value): float => (float) (int) $value),
            'chr' => fn (int $code): string => (string) mb_chr($code),
            'concat' => fn (float|int|string ...$parts): string => implode('', array_map(strval(...), $parts)),
            'concat_ws' => fn (?string $between, float|int|string|null ...$parts): ?string => $between === null ? null : implode($between, array_filter($parts, fn (float|int|string|null $one): bool => $one !== null)),
            'date' => fn (string $time): string => self::moment($time)->format('Y-m-d'),
            'date_add' => fn (string $unit, int $number, string $time): string => self::text(self::moved(self::moment($time), $unit, $number), $time),
            'date_diff' => fn (string $unit, string $from, string $to): int => self::between($unit, self::moment($from), self::moment($to)),
            'date_format' => $format,
            'date_parse' => fn (string $text, string $format): string => self::text(self::parsed($text, $format), ''),
            'date_trunc' => fn (string $unit, string $time): string => self::text(self::start($unit, self::moment($time)), $time),
            'day' => $part('j'), 'day_of_month' => $part('j'), 'day_of_week' => $part('N'), 'dow' => $part('N'), 'hour' => $part('G'), 'minute' => $part('i'), 'month' => $part('n'), 'second' => $part('s'), 'week' => $part('W'), 'week_of_year' => $part('W'), 'year' => $part('Y'), 'year_of_week' => $part('o'), 'yow' => $part('o'),
            'day_of_year' => $year = fn (string $time): int => 1 + (int) self::moment($time)->format('z'), 'doy' => $year,
            'decimalize_amount' => $decimal = fn (?string $currency, float|int|string|null $value): ?float => $value === null ? null : (float) ReportContents::decimal((int) $value, strtolower($currency ?? 'usd')) /* Without a currency it has two places too. Checked in Stripe test mode on 2026-12-30. */, 'decimalize_amount_deprecated' => $decimal, 'decimalize_amount_no_display' => $decimal,
            'decimal_text' => fn (float|int|string $value, int $places): string => number_format((float) $value, $places, '.', ''),
            'exp' => fn (float|int $value): float => exp($value), 'ln' => fn (float|int $value): float => log($value), 'log10' => fn (float|int $value): float => log10($value), 'pi' => fn (): float => M_PI, 'sqrt' => fn (float|int $value): float => sqrt($value),
            'format' => sprintf(...),
            'from_iso8601_date' => fn (string $time): string => self::moment($time)->format('Y-m-d'),
            'from_iso8601_timestamp' => fn (string $time): string => self::text(self::moment($time), '').' UTC',
            'from_unixtime' => fn (float|int $time): string => gmdate('Y-m-d H:i:s', (int) floor($time)).'.000',
            'greatest' => fn (float|int|string $first, float|int|string ...$more): float|int|string => array_reduce($more, fn (mixed $best, mixed $one): mixed => SigmaLists::compare($one, $best) > 0 ? $one : $best, $first),
            'human_readable_seconds' => fn (float|int $seconds): string => self::spoken((int) round($seconds)),
            'width_bucket' => fn (float|int $value, float|int $from, float|int $to, int $count): int => max(0, min($count + 1, (int) floor(($value - $from) / ($to - $from) * $count) + 1)),
            'in_timezone' => fn (string $zone, string $time, string $as): string => $format($zoned($time, $zone), $as),
            'json_extract' => fn (string $json, string $path): ?string => ($found = self::inside($json, $path)) === null ? null : (string) json_encode($found, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'json_extract_scalar' => fn (string $json, string $path): ?string => is_scalar($found = self::inside($json, $path)) ? self::word($found) : null,
            'json_format' => fn (string $json): string => $json,
            'json_parse' => fn (string $json): string => json_encode(json_decode($json, false, 512, JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'last_day_of_month' => fn (string $time): string => self::moment($time)->format('Y-m-t'),
            'least' => fn (float|int|string $first, float|int|string ...$more): float|int|string => array_reduce($more, fn (mixed $best, mixed $one): mixed => SigmaLists::compare($one, $best) < 0 ? $one : $best, $first),
            'length' => fn (float|int|string $text): int => mb_strlen((string) $text),
            'lower' => fn (string $text): string => mb_strtolower($text), 'upper' => fn (string $text): string => mb_strtoupper($text),
            'lpad' => fn (string $text, int $length, string $with): string => mb_strlen($text) >= $length ? mb_substr($text, 0, $length) : mb_substr(str_repeat($with, $length), 0, $length - mb_strlen($text)).$text,
            'rpad' => fn (string $text, int $length, string $with): string => mb_substr($text.str_repeat($with, $length), 0, $length),
            'mod' => fn (float|int $value, float|int $by): float|int => is_int($value) && is_int($by) ? $value % $by : fmod((float) $value, (float) $by),
            'power' => $power = fn (float|int $value, float|int $by): float => (float) $value ** $by, 'pow' => $power,
            'quarter' => fn (string $time): int => (int) ceil((int) self::moment($time)->format('n') / 3),
            'regexp_extract' => fn (string $text, string $pattern, int $group = 0): ?string => preg_match(self::pattern($pattern), $text, $match) === 1 ? $match[$group] ?? null : null,
            'regexp_like' => fn (string $text, string $pattern): int => (int) preg_match(self::pattern($pattern), $text),
            'regexp_replace' => fn (string $text, string $pattern, string $with = ''): ?string => preg_replace(self::pattern($pattern), $with, $text),
            'replace' => fn (string $text, string $what, string $with = ''): string => str_replace($what, $with, $text),
            'reverse' => fn (string $text): string => implode('', array_reverse(mb_str_split($text))),
            'round' => fn (float|int $value, int $places = 0): float|int => is_int($value) ? $value : round($value, $places),
            'sign' => fn (float|int $value): float|int => is_int($value) ? $value <=> 0 : (float) ($value <=> 0),
            'split' => fn (string $text, string $at, int $most = PHP_INT_MAX): string => SigmaLists::json($at === '' ? [$text] : explode($at, $text, $most)),
            'split_part' => fn (string $text, string $at, int $place): ?string => $at === '' ? null : explode($at, $text)[$place - 1] ?? null,
            'starts_with' => fn (string $text, string $start): int => (int) str_starts_with($text, $start),
            'stringify_amount' => fn (?string $currency, float|int|string|null $value, string $point): ?string => $value === null ? null : str_replace('.', $point, $amount($currency ?? 'usd', $value)),
            'strpos' => function (string $text, string $what, int $which = 1): int {
                for ($at = -1; $which > 0 && $at !== false; $which--) {
                    $at = mb_strpos($text, $what, $at + 1);
                }

                return $at === false ? 0 : $at + 1;
            },
            'to_iso8601' => fn (string $time): string => strlen($time) === 10 ? $time : self::moment($time)->format('Y-m-d\TH:i:s').(preg_match('/ [A-Z]\S*$/', $time) === 1 ? self::moment($time)->format('p') : ''),
            'time_between' => fn (string $to, string $from): string => self::since(self::moment($to)->getTimestamp() - self::moment($from)->getTimestamp()),
            'to_unixtime' => fn (string $time): float => (float) self::moment($time)->format('U.u'),
            'trino_cast' => self::cast(...),
            'with_timezone' => fn (string $time, string $zone): string => self::moment($time)->format('Y-m-d H:i:s.v')." {$zone}",
        ];
    }

    /** @return array<string, Closure(list<list<mixed>>): mixed> With what every row gave. */
    private function aggregates(): array
    {
        $given = fn (array $rows): array => array_values(array_filter(array_column($rows, 0), fn (mixed $value): bool => $value !== null));
        $numbers = fn (array $rows): array => array_map(floatval(...), array_filter($given($rows), is_numeric(...)));
        $spread = function (array $rows, int $less) use ($numbers): ?float {
            $all = $numbers($rows);
            $mean = $all === [] ? 0 : array_sum($all) / count($all);

            return count($all) <= $less ? null : array_sum(array_map(fn (float $one): float => ($one - $mean) ** 2, $all)) / (count($all) - $less);
        };
        $by = function (array $rows, int $sign): mixed {
            $best = [];
            foreach ($rows as $row) {
                if (is_array($row) && isset($row[1]) && (! isset($best[1]) || $sign * SigmaLists::compare($row[1], $best[1]) > 0)) {
                    $best = $row;
                }
            }

            return $best[0] ?? null;
        };
        $root = fn (?float $value): ?float => $value === null ? null : sqrt($value);

        return [
            'approx_percentile' => function (array $rows) use ($numbers): ?float {
                $all = $numbers($rows);
                sort($all);
                $share = is_array($rows[0] ?? null) ? $rows[0][1] ?? null : null;

                return $all === [] ? null : $all[max(0, min(count($all) - 1, (int) ceil((is_numeric($share) ? (float) $share : 0.5) * count($all)) - 1))];
            },
            'percentiles' => function (array $rows) use ($numbers): ?string {
                $all = $numbers($rows);
                sort($all);
                $shares = is_array($rows[0] ?? null) && is_string($rows[0][1] ?? null) ? SigmaLists::items($rows[0][1]) : [];
                $isWhole = array_filter($all, fn (float $one): bool => $one !== floor($one)) === [];
                $found = array_map(fn (mixed $share): float|int => $all[max(0, min(count($all) - 1, (int) ceil((is_numeric($share) ? (float) $share : 0.5) * count($all)) - 1))] ?? 0, $shares);

                return $all === [] ? null : SigmaLists::json($isWhole ? array_map(intval(...), $found) : $found);
            },
            'interval_sum' => fn (array $rows): ?string => ($all = array_map(self::seconds(...), array_filter($given($rows), is_string(...)))) === [] ? null : self::since(array_sum($all)),
            'interval_avg' => fn (array $rows): ?string => ($all = array_map(self::seconds(...), array_filter($given($rows), is_string(...)))) === [] ? null : self::since(array_sum($all) / count($all)),
            'bitwise_and_agg' => fn (array $rows): ?int => ($all = $numbers($rows)) === [] ? null : array_reduce($all, fn (int $so, float $one): int => $so & (int) $one, -1),
            'bitwise_or_agg' => fn (array $rows): ?int => ($all = $numbers($rows)) === [] ? null : array_reduce($all, fn (int $so, float $one): int => $so | (int) $one, 0),
            'geometric_mean' => fn (array $rows): ?float => ($all = $numbers($rows)) === [] ? null : round(exp(array_sum(array_map(log(...), $all)) / count($all)), 14),
            'skewness' => function (array $rows) use ($numbers, $spread): ?float {
                $all = $numbers($rows);
                $wide = $spread($rows, 0);
                $mean = $all === [] ? 0 : array_sum($all) / count($all);

                return count($all) < 3 || $wide === null || $wide <= 0.0 ? null : array_sum(array_map(fn (float $one): float => ($one - $mean) ** 3, $all)) / count($all) / $wide ** 1.5;
            },
            'corr' => fn (array $rows): ?float => self::together($rows, fn (float $both, float $x, float $y): ?float => $x * $y <= 0.0 ? null : $both / sqrt($x * $y)),
            'covar_pop' => fn (array $rows): ?float => self::together($rows, fn (float $both, float $x, float $y, int $count): float => $both / $count),
            'covar_samp' => fn (array $rows): ?float => self::together($rows, fn (float $both, float $x, float $y, int $count): ?float => $count < 2 ? null : $both / ($count - 1)),
            'regr_slope' => fn (array $rows): ?float => self::together($rows, fn (float $both, float $x): ?float => $x <= 0.0 ? null : $both / $x),
            'regr_intercept' => fn (array $rows): ?float => self::together($rows, fn (float $both, float $x, float $y, int $count, float $meanX, float $meanY): ?float => $x <= 0.0 ? null : $meanY - $both / $x * $meanX),
            'any_value' => fn (array $rows): mixed => $given($rows)[0] ?? null,
            'arbitrary' => fn (array $rows): mixed => $given($rows)[0] ?? null,
            'bool_and' => $every = fn (array $rows): ?int => $given($rows) === [] ? null : (int) ! in_array(0, $given($rows), true),
            'every' => $every,
            'bool_or' => fn (array $rows): ?int => $given($rows) === [] ? null : (int) in_array(1, $given($rows), true),
            'count_if' => fn (array $rows): int => count(array_filter($given($rows))),
            'max_by' => fn (array $rows): mixed => $by($rows, 1),
            'min_by' => fn (array $rows): mixed => $by($rows, -1),
            'stddev' => fn (array $rows): ?float => $root($spread($rows, 1)),
            'stddev_pop' => fn (array $rows): ?float => $root($spread($rows, 0)),
            'stddev_samp' => fn (array $rows): ?float => $root($spread($rows, 1)),
            'var_pop' => fn (array $rows): ?float => $spread($rows, 0),
            'var_samp' => fn (array $rows): ?float => $spread($rows, 1),
            'variance' => fn (array $rows): ?float => $spread($rows, 1),
        ];
    }

    /** @return array<string, Closure> About text, numbers, addresses and JSON. */
    private function texts(): array
    {
        $url = fn (string $name): Closure => fn (string $url): int|string|null => ($found = parse_url($url)) === false ? null : $found[$name] ?? ($name === 'port' ? null : '');
        $random = fn (int $from = 0, ?int $to = null): float|int => func_num_args() === 0 ? mt_rand() / (mt_getrandmax() + 1) : ($to === null ? mt_rand(0, $from - 1) : mt_rand($from, $to - 1));

        return [
            'acos' => acos(...), 'asin' => asin(...), 'atan' => atan(...), 'cos' => cos(...), 'cosh' => cosh(...), 'sin' => sin(...), 'sinh' => sinh(...), 'tan' => tan(...), 'tanh' => tanh(...),
            'atan2' => fn (float|int $one, float|int $other): float => atan2($one, $other),
            'bitwise_and' => fn (int $one, int $other): int => $one & $other,
            'bitwise_left_shift' => fn (int $value, int $by): int => $value << $by,
            'bitwise_not' => fn (int $value): int => ~$value,
            'bitwise_or' => fn (int $one, int $other): int => $one | $other,
            'bitwise_right_shift' => fn (int $value, int $by): int => $value >> $by,
            'bitwise_xor' => fn (int $one, int $other): int => $one ^ $other,
            'codepoint' => fn (string $text): int => (int) mb_ord($text),
            'crc32' => fn (string $text): int => crc32($text),
            'degrees' => fn (float|int $value): float => rad2deg($value),
            'e' => fn (): float => M_E,
            'format_datetime' => fn (string $time, string $format): string => self::moment($time)->format(self::joda($format)),
            'format_number' => fn (float|int $value): string => self::short((float) $value),
            'from_base' => fn (string $text, int $base): int => (int) base_convert($text, $base, 10),
            'from_base64' => fn (string $text): string => (string) base64_decode($text, true),
            'from_hex' => fn (string $text): string => (string) hex2bin($text),
            'from_utf8' => fn (string $text): string => $text,
            'hamming_distance' => fn (string $one, string $other): int => mb_strlen($one) === mb_strlen($other) ? count(array_diff_assoc(mb_str_split($one), mb_str_split($other))) : throw new StripeFakeException('hamming_distance() of texts with another length'),
            'infinity' => fn (): float => INF,
            'is_finite' => fn (float|int $value): int => (int) is_finite((float) $value),
            'is_infinite' => fn (float|int $value): int => (int) is_infinite((float) $value),
            'json_array_contains' => fn (string $json, float|int|string $value): int => (int) in_array((string) $value, array_map(self::word(...), SigmaLists::items($json)), true),
            'json_array_get' => fn (string $json, int $place): ?string => ($items = SigmaLists::items($json)) === [] ? null : (string) SigmaLists::plain($items[$place < 0 ? count($items) + $place : $place] ?? null),
            'json_array_length' => fn (string $json): int => count(SigmaLists::items($json)),
            'json_exists' => fn (string $json, string $path): int => (int) (self::inside($json, $path) !== null),
            'json_query' => fn (string $json, string $path): ?string => ($found = self::inside($json, $path)) === null ? null : json_encode($found, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'json_size' => fn (string $json, string $path): int => ($found = self::inside($json, $path)) === null || is_scalar($found) ? 0 : count((array) $found),
            'json_value' => fn (string $json, string $path): ?string => is_scalar($found = self::inside($json, $path)) ? self::word($found) : null,
            'levenshtein_distance' => fn (string $one, string $other): int => levenshtein($one, $other),
            'log' => fn (float|int $base, float|int $value): float => round(log($value) / log($base), 14),
            'log2' => fn (float|int $value): float => log($value, 2),
            'luhn_check' => fn (string $number): int => (int) (array_sum(array_map(fn (string $digit, int $place): int => $place % 2 === 0 ? (int) $digit : (int) array_sum(str_split((string) (2 * (int) $digit))), str_split(strrev($number)), array_keys(str_split($number)))) % 10 === 0),
            'md5' => fn (string $text): string => md5($text, true),
            'normalize' => fn (string $text): string => class_exists(Normalizer::class) && is_string($normal = Normalizer::normalize($text)) ? $normal : $text,
            'parse_datetime' => fn (string $text, string $format): string => ($moment = DateTimeImmutable::createFromFormat('!'.self::joda($format), $text, new DateTimeZone('UTC'))) === false ? throw new StripeFakeException("'{$text}' is not a time in the format '{$format}'") : self::text($moment, ''),
            'radians' => fn (float|int $value): float => deg2rad($value),
            'rand' => $random, 'random' => $random,
            'regexp_count' => fn (string $text, string $pattern): int => (int) preg_match_all(self::pattern($pattern), $text),
            'regexp_extract_all' => fn (string $text, string $pattern, int $group = 0): string => SigmaLists::json(preg_match_all(self::pattern($pattern), $text, $match) > 0 ? $match[$group] ?? [] : []),
            'regexp_split' => fn (string $text, string $pattern): string => SigmaLists::json(preg_split(self::pattern($pattern), $text) ?: []),
            'sha1' => fn (string $text): string => sha1($text, true),
            'sha256' => fn (string $text): string => hash('sha256', $text, true),
            'sha512' => fn (string $text): string => hash('sha512', $text, true),
            'soundex' => fn (string $text): string => soundex($text),
            'split_to_map' => fn (string $text, string $between, string $is): string => $text === '' || $between === '' || $is === '' ? '{}' : SigmaLists::map(array_map(fn (string $one): array => [explode($is, $one, 2)[0], explode($is, $one, 2)[1] ?? ''], explode($between, $text))),
            'timezone_hour' => fn (string $time): int => intdiv(self::moment($time)->getOffset(), 3600),
            'timezone_minute' => fn (string $time): int => intdiv(self::moment($time)->getOffset() % 3600, 60),
            'to_base' => fn (int $value, int $base): string => base_convert((string) $value, 10, $base),
            'to_base64' => fn (string $text): string => base64_encode($text),
            'to_char' => fn (string $time, string $format): string => self::moment($time)->format(self::joda(str_replace(['hh24', 'mi', 'mm', 'hh'], ['HH', 'II', 'MM', 'HH'], $format))),
            'to_hex' => fn (string $text): string => strtoupper(bin2hex($text)),
            'to_utf8' => fn (string $text): string => $text,
            'translate' => fn (string $text, string $from, string $to): string => strtr($text, array_combine(mb_str_split($from), array_slice([...mb_str_split($to), ...array_fill(0, mb_strlen($from), '')], 0, mb_strlen($from)))),
            'typeof_of_trino' => fn (float|int|string $value): string => is_int($value) ? 'bigint' : (is_float($value) ? 'double' : 'varchar'),
            'url_decode' => fn (string $text): string => urldecode($text),
            'url_encode' => fn (string $text): string => urlencode($text),
            'url_extract_fragment' => $url('fragment'), 'url_extract_host' => $url('host'), 'url_extract_path' => $url('path'), 'url_extract_port' => $url('port'), 'url_extract_protocol' => $url('scheme'), 'url_extract_query' => $url('query'),
            'url_extract_parameter' => function (string $url, string $name): ?string {
                foreach (explode('&', (string) parse_url($url, PHP_URL_QUERY)) as $one) {
                    if (urldecode(explode('=', $one, 2)[0]) === $name) {
                        return urldecode(explode('=', $one, 2)[1] ?? '');
                    }
                }

                return null;
            },
        ];
    }

    /** @return array<string, Closure> About an INTERVAL, which is text such as "2 00:00:00.000", or "0-1" for a month. */
    private static function spans(): array
    {
        return [
            'interval_of' => fn (string $unit, float|int $number): string => match ($unit) {
                'year', 'month' => self::months((int) $number * ($unit === 'year' ? 12 : 1)),
                default => self::since($number * (['week' => 604800, 'day' => 86400, 'hour' => 3600, 'minute' => 60, 'second' => 1][$unit] ?? throw new StripeFakeException("an INTERVAL in {$unit}"))),
            },
            'interval_plus' => fn (string $one, string $other, int $sign): string => self::isMonths($one) && self::isMonths($other) ? self::months((int) (self::seconds($one) + $sign * self::seconds($other))) : self::since(self::seconds($one) + $sign * self::seconds($other)),
            'interval_times' => fn (string $one, float|int $number): string => self::isMonths($one) ? self::months((int) (self::seconds($one) * $number)) : self::since(self::seconds($one) * $number),
            'time_plus' => fn (string $time, string $span, int $sign): string => self::text(self::isMonths($span) ? self::moved(self::moment($time), 'month', $sign * (int) self::seconds($span)) : self::later(self::moment($time), $sign * self::seconds($span)), $time),
            'to_milliseconds' => fn (string $span): int => (int) round(self::seconds($span) * 1000),
            'sequence' => function (int|string $from, int|string $to, int|string|null $step = null): string {
                $all = [];
                if (is_int($from) && is_int($to)) {
                    $step = is_int($step) ? $step : ($from <= $to ? 1 : -1);
                    if ($step === 0 || ($to - $from) / $step > 10000 || ($to - $from) / $step < 0) {
                        throw new StripeFakeException('a sequence() that does not end, or that has more than 10,000 items');
                    }

                    return SigmaLists::json(range($from, $to, abs($step)));
                }
                $start = self::moment((string) $from);
                $end = self::moment((string) $to);
                $step = is_string($step) ? $step : ($start <= $end ? '1 00:00:00.000' : '-1 00:00:00.000');
                $size = self::seconds($step);
                for ($number = 0; $number <= 10000; $number++) {
                    $next = self::isMonths($step) ? self::moved($start, 'month', (int) ($number * $size)) : self::later($start, $number * $size);
                    if ($size > 0 ? $next > $end : $next < $end) {
                        return SigmaLists::json($all);
                    }
                    $all[] = self::text($next, (string) $from);
                }

                throw new StripeFakeException('a sequence() with more than 10,000 items');
            },
        ];
    }

    private static function isMonths(string $span): bool
    {
        return preg_match('/^-?\d+-\d+$/', $span) === 1;
    }

    private static function months(int $months): string
    {
        return ($months < 0 ? '-' : '').intdiv(abs($months), 12).'-'.abs($months) % 12;
    }

    /** How long an INTERVAL is: in seconds, or in months when it is made of those. */
    private static function seconds(string $span): float|int
    {
        if (preg_match('/^(-?)(\d+)-(\d+)$/', $span, $match) === 1) {
            return ($match[1] === '-' ? -1 : 1) * ((int) $match[2] * 12 + (int) $match[3]);
        }
        if (preg_match('/^(-?)(\d+) (\d+):(\d\d):(\d\d)\.(\d{3})$/', $span, $match) !== 1) {
            throw new StripeFakeException("'{$span}' is not the time between two times");
        }
        $seconds = (int) $match[2] * 86400 + (int) $match[3] * 3600 + (int) $match[4] * 60 + (int) $match[5];

        return ($match[1] === '-' ? -1 : 1) * ($match[6] === '000' ? $seconds : $seconds + (int) $match[6] / 1000);
    }

    private static function later(DateTimeImmutable $moment, float|int $seconds): DateTimeImmutable
    {
        return $moment->modify(sprintf('%+d milliseconds', (int) round($seconds * 1000)));
    }

    /** What a type such as array(bigint) makes of a value. */
    private static function castParts(string $text, string $type, int $isTry): string
    {
        $type = trim($type);
        if (preg_match('/^(array|map|row) ?\((.*)\)$/s', $type, $match) !== 1) {
            throw new StripeFakeException("the type {$type}");
        }
        $inner = array_map(trim(...), preg_split('/,(?![^(]*\))/', $match[2]) ?: []);
        $part = function (mixed $value, string $type) use ($isTry): mixed {
            $value = SigmaLists::plain($value);
            $value = $value === null ? null : self::cast($value, $type, $isTry);

            return match (true) {
                $value === null => null,
                $type === 'boolean' => (bool) $value,
                preg_match('/^(?:array|map|row|json)\b/', $type) === 1 && is_string($value) => json_decode($value),
                default => $value,
            };
        };
        if ($match[1] === 'map') {
            $pairs = [];
            foreach (get_object_vars((object) json_decode($text)) as $key => $value) {
                $pairs[] = [$part($key, $inner[0]), $part($value, $inner[1] ?? 'varchar')];
            }

            return SigmaLists::map($pairs);
        }
        $given = json_decode($text);
        if ($match[1] === 'array') {
            return SigmaLists::json(array_map(fn (mixed $one): mixed => $part($one, $inner[0]), is_array($given) ? $given : throw new StripeFakeException("Cannot cast '{$text}' to {$type}")));
        }
        $row = [];
        foreach ($inner as $place => $field) {
            [$name, $of] = [...explode(' ', $field, 2), ''];
            $value = is_object($given) ? get_object_vars($given)[$name] ?? null : (is_array($given) ? $given[$place] ?? null : null);
            $row[] = $part($value, $of === '' ? $name : $of);
        }

        return (string) json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * How two columns of numbers go together, in 32 bits as Sigma has them.
     *
     * @param  array<mixed>  $rows  The y and the x of each.
     * @param  Closure(float, float, float, int, float, float): ?float  $of
     */
    private static function together(array $rows, Closure $of): ?float
    {
        $pairs = [];
        foreach ($rows as $row) {
            if (is_array($row) && is_numeric($row[0] ?? null) && is_numeric($row[1] ?? null)) {
                $pairs[] = [(float) $row[0], (float) $row[1]];
            }
        }
        if ($pairs === []) {
            return null;
        }
        $count = count($pairs);
        $meanY = array_sum(array_column($pairs, 0)) / $count;
        $meanX = array_sum(array_column($pairs, 1)) / $count;
        [$both, $x, $y] = [0.0, 0.0, 0.0];
        foreach ($pairs as [$one, $other]) {
            $both += ($one - $meanY) * ($other - $meanX);
            $x += ($other - $meanX) ** 2;
            $y += ($one - $meanY) ** 2;
        }
        $value = $of($both, $x, $y, $count, $meanX, $meanY);
        if ($value === null) {
            return null;
        }
        $short = function (float $one): float {
            $bits = unpack('g', pack('g', $one));

            return is_array($bits) && is_float($bits[1] ?? null) ? $bits[1] : $one;
        };
        $value = $short($value);
        for ($places = 1; $places < 9 && $short((float) sprintf("%.{$places}e", $value)) !== $value; $places++); // The shortest text that means the same number in 32 bits.

        return (float) sprintf("%.{$places}e", $value);
    }

    /** A pattern such as yyyy-MM-dd in the way that PHP writes it. */
    private static function joda(string $format): string
    {
        $parts = [
            'yyyy' => 'Y', 'YYYY' => 'Y', 'yy' => 'y', 'MMMM' => 'F', 'MMM' => 'M', 'MM' => 'm', 'M' => 'n', 'dd' => 'd', 'd' => 'j', 'EEEE' => 'l', 'EEE' => 'D', 'HH' => 'H', 'H' => 'G', 'hh' => 'h', 'h' => 'g',
            'mm' => 'i', 'II' => 'i', 'ss' => 's', 'SSS' => 'v', 'a' => 'A', 'ZZ' => 'P', 'Z' => 'O', 'xx' => 'W', 'ww' => 'W',
        ];

        return (string) preg_replace_callback("/'([^']*)'|([a-zA-Z])\\2*/", fn (array $match): string => isset($match[2]) ? $parts[$match[0]] ?? throw new StripeFakeException("{$match[0]} in a date format") : (string) preg_replace('/[a-zA-Z]/', '\\\\$0', $match[1]), $format);
    }

    /** A number with three digits, such as 1.23M. */
    private static function short(float $value): string
    {
        $sign = '';
        foreach (['', 'K', 'M', 'B', 'T', 'Q'] as $sign) {
            if (abs($value) < 1000) {
                break;
            }
            $value /= 1000;
        }
        $places = abs($value) >= 100 || $value === floor($value) ? 0 : (abs($value) >= 10 ? 1 : 2);

        return rtrim(number_format($value, $places, '.', ''), $places > 0 ? '0.' : ' ').$sign;
    }

    /** A time that a query has, which is text such as "2026-03-31 13:04:05.000", with the name of its zone when it has one. */
    private static function moment(string $time): DateTimeImmutable
    {
        if (preg_match('/^(\d{4}-\d\d-\d\d(?:[ T]\d\d:\d\d(?::\d\d(?:\.\d+)?)?)?) ?(\S+)?$/', trim($time), $match) !== 1) {
            throw new StripeFakeException("'{$time}' is not a time");
        }

        return new DateTimeImmutable($match[1], new DateTimeZone($match[2] ?? 'UTC'));
    }

    /** @param  Closure(float): float  $way */
    private static function rounded(Closure $way): Closure
    {
        return fn (float|int $value): float|int => is_int($value) ? $value : $way($value);
    }

    /** The time between two times as Trino shows it, such as "30 00:00:00.000". */
    private static function since(float|int $seconds): string
    {
        $all = (int) round(abs($seconds) * 1000);

        return ($seconds < 0 ? '-' : '').intdiv($all, 86400000).gmdate(' H:i:s', intdiv($all, 1000) % 86400).sprintf('.%03d', $all % 1000);
    }

    private static function spoken(int $seconds): string
    {
        $parts = [];
        foreach (['week' => 604800, 'day' => 86400, 'hour' => 3600, 'minute' => 60, 'second' => 1] as $name => $size) {
            $number = intdiv($seconds, $size);
            $seconds %= $size;
            if ($number > 0) {
                $parts[] = "{$number} {$name}".($number === 1 ? '' : 's');
            }
        }

        return $parts === [] ? '0 seconds' : implode(', ', $parts);
    }

    /** As text again, in the same way as the time that it came from: a date stays a date. */
    private static function text(DateTimeImmutable $moment, string $like): string
    {
        return match (true) {
            strlen($like) === 10 && $moment->format('H:i:s.v') === '00:00:00.000' => $moment->format('Y-m-d'),
            preg_match('/ ([A-Z]\S*)$/', $like, $match) === 1 => $moment->format('Y-m-d H:i:s.v')." {$match[1]}",
            default => $moment->format('Y-m-d H:i:s.v'),
        };
    }

    private static function full(string $time): string
    {
        return strlen($time) === 10 ? "{$time} 00:00:00.000" : $time;
    }

    private static function moved(DateTimeImmutable $moment, string $unit, int $number): DateTimeImmutable
    {
        $months = ['month' => 1, 'quarter' => 3, 'year' => 12][$unit] ?? null;
        if ($months !== null) {
            $first = $moment->modify('first day of this month')->modify(sprintf('%+d months', $number * $months));

            return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), min((int) $moment->format('j'), (int) $first->format('t')));
        }

        return match ($unit) {
            'millisecond', 'second', 'minute', 'hour', 'day', 'week' => $moment->modify(sprintf('%+d %ss', $number, $unit)),
            default => throw new StripeFakeException("the unit '{$unit}'"),
        };
    }

    private static function between(string $unit, DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        $seconds = ['second' => 1, 'minute' => 60, 'hour' => 3600, 'day' => 86400, 'week' => 604800][$unit] ?? null;
        $passed = (float) $to->format('U.u') - (float) $from->format('U.u');
        if ($seconds !== null) {
            return (int) ($passed / $seconds);
        }
        if ($unit === 'millisecond') {
            return (int) round($passed * 1000);
        }
        $size = ['month' => 1, 'quarter' => 3, 'year' => 12][$unit] ?? throw new StripeFakeException("the unit '{$unit}'");
        $months = ((int) $to->format('Y') - (int) $from->format('Y')) * 12 + (int) $to->format('n') - (int) $from->format('n');
        while ($months > 0 && self::moved($from, 'month', $months) > $to) {
            $months--;
        }
        while ($months < 0 && self::moved($from, 'month', $months) < $to) {
            $months++;
        }

        return intdiv($months, $size);
    }

    private static function start(string $unit, DateTimeImmutable $moment): DateTimeImmutable
    {
        $year = (int) $moment->format('Y');
        $month = (int) $moment->format('n');

        return match ($unit) {
            'second' => $moment->setTime((int) $moment->format('G'), (int) $moment->format('i'), (int) $moment->format('s')),
            'minute' => $moment->setTime((int) $moment->format('G'), (int) $moment->format('i')),
            'hour' => $moment->setTime((int) $moment->format('G'), 0),
            'day' => $moment->setTime(0, 0),
            'week' => $moment->setTime(0, 0)->sub(new DateInterval('P'.((int) $moment->format('N') - 1).'D')),
            'month' => $moment->setTime(0, 0)->setDate($year, $month, 1),
            'quarter' => $moment->setTime(0, 0)->setDate($year, $month - ($month - 1) % 3, 1),
            'year' => $moment->setTime(0, 0)->setDate($year, 1, 1),
            default => throw new StripeFakeException("the unit '{$unit}'"),
        };
    }

    private static function parsed(string $text, string $format): DateTimeImmutable
    {
        $php = preg_replace_callback('/%.|[a-zA-Z]/', fn (array $match): string => $match[0][0] !== '%' ? "\\{$match[0]}" : self::FORMATS[$match[0]] ?? throw new StripeFakeException("{$match[0]} in a date format"), $format);
        $moment = DateTimeImmutable::createFromFormat("!{$php}", $text, new DateTimeZone('UTC'));

        return $moment === false ? throw new StripeFakeException("'{$text}' is not a time in the format '{$format}'") : $moment;
    }

    private static function scientific(float $value): string
    {
        if ($value === 0.0) {
            return '0.0E0';
        }
        for ($places = 1; $places < 16 && (float) sprintf("%.{$places}e", $value) !== (float) $value; $places++); // The shortest text that means the same number.
        [$digits, $power] = explode('e', sprintf("%.{$places}e", $value));

        return (rtrim($digits, '0').(str_ends_with(rtrim($digits, '0'), '.') ? '0' : '')).'E'.(int) $power;
    }

    private static function word(mixed $value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? (string) $value : (string) json_encode($value));
    }

    private static function inside(string $json, string $path): mixed
    {
        $value = json_decode($json);
        preg_match_all('/\.([\w-]+)|\[(\d+)]|\["([^"]+)"]/', $path, $steps, PREG_SET_ORDER);
        foreach ($steps as $step) {
            $value = is_array($value) || is_object($value) ? ((array) $value)[$step[3] ?? (($step[2] ?? '') !== '' ? (int) $step[2] : $step[1] ?? '')] ?? null : null;
        }

        return $value;
    }

    private static function pattern(string $pattern): string
    {
        return '~'.str_replace('~', '\~', $pattern).'~u';
    }
}
