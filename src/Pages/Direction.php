<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

/**
 * Where the parts of a line go when some of it is written from right to left, as Arabic and Hebrew are. Numbers and Latin words within
 * those still go from left to right.
 *
 * @internal
 *
 * @link https://www.unicode.org/reports/tr9/
 */
final class Direction
{
    private const RIGHT = '\x{0590}-\x{05ff}\x{0600}-\x{065f}\x{066a}-\x{06ef}\x{06fa}-\x{07bf}\x{200f}';

    private const MIRRORED = ['(' => ')', ')' => '(', '[' => ']', ']' => '[', '{' => '}', '}' => '{', '<' => '>', '>' => '<', '«' => '»', '»' => '«', '‹' => '›', '›' => '‹'];

    /** Whether a text as a whole goes from right to left, which its first letter decides. */
    public static function isRight(string $text): bool
    {
        return preg_match('/^[^\p{L}]*['.self::RIGHT.']/u', $text) === 1;
    }

    public static function hasRight(string $text): bool
    {
        return preg_match('/['.self::RIGHT.']/u', $text) === 1;
    }

    /**
     * How deep each letter is within text of the other direction. Those with an odd number go from right to left.
     *
     * @param  list<string>  $letters
     * @return list<int>
     */
    public static function levels(array $letters, bool $isRight): array
    {
        $base = $isRight ? 'R' : 'L';
        $kinds = self::numbers(self::kinds($letters, $base), $base);
        $levels = [];
        foreach ($kinds as $place => $kind) {
            if ($kind === 'N') {
                $before = $after = $place;
                while (($kinds[$before] ?? $base) === 'N') {
                    $before--;
                }
                while (($kinds[$after] ?? $base) === 'N') {
                    $after++;
                }
                // Numbers count as text from right to left here.
                $sides = array_map(fn (string $side): string => $side === 'L' ? 'L' : 'R', [$kinds[$before] ?? $base, $kinds[$after] ?? $base]);
                $kind = $sides[0] === $sides[1] ? $sides[0] : $base;
            }
            $levels[] = match ($kind) {
                'R' => 1,
                'L' => $isRight ? 2 : 0,
                default => 2,
            };
        }

        return $levels;
    }

    /**
     * Puts the parts of a line in the order in which they stand on paper, from left to right.
     *
     * @param  list<array{string, string, int}>  $parts  The last value of each is its level.
     * @return list<array{string, string, int}>
     */
    public static function order(array $parts): array
    {
        for ($level = 2; $level > 0; $level--) {
            $done = $turned = [];
            foreach ($parts as $part) {
                if ($part[2] >= $level) {
                    array_unshift($turned, $part);
                } else {
                    $done = [...$done, ...$turned, $part];
                    $turned = [];
                }
            }
            $parts = [...$done, ...$turned];
        }

        return $parts;
    }

    /** A text that goes from right to left, with its letters as they stand from left to right. */
    public static function turn(string $text): string
    {
        return implode('', array_map(fn (string $letter): string => self::MIRRORED[$letter] ?? $letter, array_reverse(mb_str_split($text))));
    }

    /**
     * L and R for the letters of a direction, A for those of Arabic, E and D for European and Arabic digits, S, C and T for what stands
     * between and beside digits, and N for the rest.
     *
     * @param  list<string>  $letters
     * @return list<string>
     */
    private static function kinds(array $letters, string $base): array
    {
        $kinds = [];
        foreach ($letters as $letter) {
            $kinds[] = match (true) {
                preg_match('/[\p{M}\x{200c}\x{200d}]/u', $letter) === 1 => $kinds[count($kinds) - 1] ?? $base,
                preg_match('/[0-9\x{06f0}-\x{06f9}\x{00b2}\x{00b3}\x{00b9}]/u', $letter) === 1 => 'E',
                preg_match('/[\x{0660}-\x{0669}\x{066b}\x{066c}]/u', $letter) === 1 => 'D',
                preg_match('/[+-]/', $letter) === 1 => 'S',
                preg_match('/[,.:\/\x{00a0}\x{060c}]/u', $letter) === 1 => 'C',
                preg_match('/[#%\x{00b0}\x{0609}\x{060a}\x{066a}]|\p{Sc}/u', $letter) === 1 => 'T',
                preg_match('/[\x{0600}-\x{07bf}]/u', $letter) === 1 => 'A',
                preg_match('/['.self::RIGHT.']/u', $letter) === 1 => 'R',
                preg_match('/[\p{L}\p{N}]/u', $letter) === 1 => 'L',
                default => 'N',
            };
        }

        return $kinds;
    }

    /**
     * Decides what goes with a number.
     *
     * @param  list<string>  $kinds
     * @return list<string> Only L, R, E, D and N.
     */
    private static function numbers(array $kinds, string $base): array
    {
        $strong = $base;
        foreach ($kinds as $place => $kind) { // European digits after Arabic letters count as Arabic ones.
            $strong = in_array($kind, ['L', 'R', 'A'], true) ? $kind : $strong;
            $kinds[$place] = $kind === 'E' && $strong === 'A' ? 'D' : $kind;
        }
        foreach ($kinds as $place => $kind) { // One sign between two digits belongs to the number.
            $before = $kinds[$place - 1] ?? '';
            if (($kind === 'C' && in_array($before, ['E', 'D'], true) || $kind === 'S' && $before === 'E') && $before === ($kinds[$place + 1] ?? '')) {
                $kinds[$place] = $before;
            }
        }
        foreach ([$kinds, array_reverse($kinds, true)] as $way) { // Signs of money and percent belong to it from both sides.
            $last = '';
            foreach (array_keys($way) as $place) {
                $kinds[$place] = $kinds[$place] === 'T' && $last === 'E' ? 'E' : $kinds[$place];
                $last = $kinds[$place];
            }
        }
        $strong = $base;
        foreach ($kinds as $place => $kind) {
            $kinds[$place] = $kind = match ($kind) {
                'A' => 'R',
                'S', 'C', 'T' => 'N',
                default => $kind,
            };
            $strong = in_array($kind, ['L', 'R'], true) ? $kind : $strong;
            $kinds[$place] = $kind === 'E' && $strong === 'L' ? 'L' : $kind;
        }

        return array_values($kinds);
    }
}
