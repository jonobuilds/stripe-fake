<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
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
    private const WITH_NULL = ['array_join', 'boolean_text', 'concat_ws', 'decimalize_amount', 'decimalize_amount_deprecated', 'decimalize_amount_no_display', 'json_array_of', 'stringify_amount'];

    /** The parts of a time in date_format() of Trino, and in that of PHP. */
    private const FORMATS = [
        '%a' => 'D', '%b' => 'M', '%c' => 'n', '%d' => 'd', '%e' => 'j', '%f' => 'u', '%H' => 'H', '%h' => 'h', '%I' => 'h', '%i' => 'i', '%k' => 'G', '%l' => 'g',
        '%M' => 'F', '%m' => 'm', '%p' => 'A', '%r' => 'h:i:s A', '%S' => 's', '%s' => 's', '%T' => 'H:i:s', '%v' => 'W', '%W' => 'l', '%x' => 'o', '%Y' => 'Y', '%y' => 'y',
    ];

    public function __construct(private readonly SQLite3 $database) {}

    public function register(): void
    {
        foreach ($this->scalars() as $name => $function) {
            $isStrict = ! in_array($name, self::WITH_NULL, true);
            $this->database->createFunction($name, fn (mixed ...$values): mixed => $isStrict && in_array(null, $values, true) ? null : $function(...array_values($values)));
        }
        foreach ($this->aggregates() as $name => $finish) {
            $this->database->createAggregate($name, function (mixed $rows, int $number, mixed ...$values): array {
                $rows = is_array($rows) ? $rows : [];
                $rows[] = array_values($values);

                return $rows;
            }, fn (mixed $rows): mixed => $finish(is_array($rows) ? array_map(array_values(...), array_values(array_filter($rows, is_array(...)))) : []));
        }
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
                default => throw new StripeFakeException("the type {$type}"),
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
            'array_join' => fn (?string $list, string $between, ?string $null = null): ?string => $list === null ? null : implode($between, array_map(self::word(...), array_filter(array_map(fn (mixed $one): mixed => $one ?? $null, self::items($list)), fn (mixed $one): bool => $one !== null))),
            'at_timezone' => $zoned,
            'boolean_text' => fn (float|int|string|null $value): ?string => $value === null ? null : ((bool) $value ? 'true' : 'false'),
            'cardinality' => fn (string $list): int => count(self::items($list)),
            'cbrt' => fn (float|int $value): float => $value ** (1 / 3),
            'ceil' => self::rounded(ceil(...)), 'ceiling' => self::rounded(ceil(...)), 'floor' => self::rounded(floor(...)), 'truncate' => self::rounded(fn (float $value): float => (float) (int) $value),
            'chr' => fn (int $code): string => (string) mb_chr($code),
            'concat' => fn (float|int|string ...$parts): string => implode('', array_map(strval(...), $parts)),
            'concat_ws' => fn (?string $between, float|int|string|null ...$parts): ?string => $between === null ? null : implode($between, array_filter($parts, fn (float|int|string|null $one): bool => $one !== null)),
            'contains' => fn (string $list, float|int|string $value): int => (int) in_array((string) $value, array_map(self::word(...), self::items($list)), true),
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
            'element_at' => fn (string $list, int $place): float|int|string|null => self::plain(self::items($list)[$place < 0 ? count(self::items($list)) + $place : $place - 1] ?? null),
            'exp' => fn (float|int $value): float => exp($value), 'ln' => fn (float|int $value): float => log($value), 'log10' => fn (float|int $value): float => log10($value), 'pi' => fn (): float => M_PI, 'sqrt' => fn (float|int $value): float => sqrt($value),
            'format' => sprintf(...),
            'from_iso8601_date' => fn (string $time): string => self::moment($time)->format('Y-m-d'),
            'from_iso8601_timestamp' => fn (string $time): string => self::text(self::moment($time), '').' UTC',
            'from_unixtime' => fn (float|int $time): string => gmdate('Y-m-d H:i:s', (int) floor($time)).'.000',
            'greatest' => fn (float|int|string $first, float|int|string ...$more): float|int|string => max([$first, ...array_values($more)]),
            'human_readable_seconds' => fn (float|int $seconds): string => self::spoken((int) round($seconds)),
            'width_bucket' => fn (float|int $value, float|int $from, float|int $to, int $count): int => max(0, min($count + 1, (int) floor(($value - $from) / ($to - $from) * $count) + 1)),
            'in_timezone' => fn (string $zone, string $time, string $as): string => $format($zoned($time, $zone), $as),
            'json_array_of' => fn (float|int|string|null ...$values): string => (string) json_encode(array_values($values), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'json_extract' => fn (string $json, string $path): ?string => ($found = self::inside($json, $path)) === null ? null : (string) json_encode($found, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'json_extract_scalar' => fn (string $json, string $path): ?string => is_scalar($found = self::inside($json, $path)) ? self::word($found) : null,
            'json_format' => fn (string $json): string => $json,
            'json_parse' => fn (string $json): string => json_encode(json_decode($json, false, 512, JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'last_day_of_month' => fn (string $time): string => self::moment($time)->format('Y-m-t'),
            'least' => fn (float|int|string $first, float|int|string ...$more): float|int|string => min([$first, ...array_values($more)]),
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
            'split' => fn (string $text, string $at): string => (string) json_encode($at === '' ? [$text] : explode($at, $text), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'split_part' => fn (string $text, string $at, int $place): ?string => $at === '' ? null : explode($at, $text)[$place - 1] ?? null,
            'starts_with' => fn (string $text, string $start): int => (int) str_starts_with($text, $start),
            'stringify_amount' => fn (?string $currency, float|int|string|null $value, string $point): ?string => $value === null ? null : str_replace('.', $point, $amount($currency ?? 'usd', $value)),
            'strpos' => fn (string $text, string $what): int => ($at = mb_strpos($text, $what)) === false ? 0 : $at + 1,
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
                if (is_array($row) && isset($row[1]) && (! isset($best[1]) || $sign * ($row[1] <=> $best[1]) > 0)) {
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
            'any_value' => fn (array $rows): mixed => $given($rows)[0] ?? null,
            'arbitrary' => fn (array $rows): mixed => $given($rows)[0] ?? null,
            'array_agg' => fn (array $rows): ?string => $rows === [] ? null : (string) json_encode(array_column($rows, 0), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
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
    private static function since(int $seconds): string
    {
        $all = abs($seconds);

        return ($seconds < 0 ? '-' : '').intdiv($all, 86400).gmdate(' H:i:s', $all % 86400).'.000';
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

    /** @return list<mixed> */
    private static function items(string $list): array
    {
        $items = json_decode($list, true);

        return is_array($items) ? array_values($items) : throw new StripeFakeException("'{$list}' is not an array");
    }

    private static function word(mixed $value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? (string) $value : (string) json_encode($value));
    }

    private static function plain(mixed $value): float|int|string|null
    {
        return is_bool($value) ? (int) $value : (is_scalar($value) ? $value : ($value === null ? null : (string) json_encode($value)));
    }

    private static function inside(string $json, string $path): mixed
    {
        $value = json_decode($json, true);
        preg_match_all('/\.([\w-]+)|\[(\d+)]|\["([^"]+)"]/', $path, $steps, PREG_SET_ORDER);
        foreach ($steps as $step) {
            $value = is_array($value) ? $value[$step[3] ?? (($step[2] ?? '') !== '' ? (int) $step[2] : $step[1] ?? '')] ?? null : null;
        }

        return $value;
    }

    private static function pattern(string $pattern): string
    {
        return '~'.str_replace('~', '\~', $pattern).'~u';
    }
}
