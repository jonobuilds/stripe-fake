<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

/**
 * Writes the alphabets of India, Sri Lanka, Cambodia, Laos, Myanmar, Ethiopia, Tibet and the Maldives, where the letters of a syllable change
 * places, join and carry marks. It does what the rules of the font say, as HarfBuzz would, with what tools/build-pdf-syllables.py took from it:
 *
 * - `letters`: each letter with its glyph, its kind and its place in a syllable. `syllable` is a pattern for the kinds in one syllable.
 * - `swaps`: letters that are written as others, such as a vowel with a part on each side. `order` sorts marks that were typed in any order.
 * - `features`: the numbers of the `changes` that each feature makes. A change is its kind in the OpenType format, with S for GSUB, then the
 *   set of glyphs that it does not see and its rules.
 * - `placing`: the numbers of the `places`, which are the same for GPOS.
 * - `hooks` and `early`: letters that become a hook on the syllable, or a sign before it.
 *
 * @internal
 *
 * @link https://learn.microsoft.com/en-us/typography/opentype/spec/gsub
 * @link https://learn.microsoft.com/en-us/typography/script-development/bengali
 *
 * @phpstan-type Context array<int, array{list<int>, non-empty-list<int>, list<int>, list<array{int, int}>}>
 * @phpstan-type Pairs list<array{array<int, array<int, array{list<int>, list<int>}>>, array<int, int>, array<int, int>, array<int, array<int, array{list<int>, list<int>}>>}>
 * @phpstan-type Chains array<int, array{array{int, int}|null, array{int, int}|null}>
 * @phpstan-type Anchors list<array{array<int, array{int, int, int}>, array<int, list<list<array{int, int}|null>>>}>
 * @phpstan-type Lookup array{'S1', int|null, array<int, int>}|array{'S2', int|null, array<int, list<int>>}|array{'S3', int|null, array{}}|array{'S4', int|null, array<int, list<non-empty-list<int>>>}|array{'S5'|'S6'|'P7'|'P8', int|null, Context}|array{'P1', int|null, array<int, array{int, int, int}>}|array{'P2', int|null, Pairs}|array{'P3', int|null, Chains}|array{'P4'|'P5'|'P6', int|null, Anchors}
 * @phpstan-type Table array{size: int, box: string, way: string, syllable: string, widths: list<int>, letters: array<string, array{int, string, int}>, swaps: array<string, string>, order: array<string, int>, hooks: list<string>, early: list<string>, marks: int, sets: list<list<int>>, features: array<string, list<int>>, changes: list<Lookup>, placing: list<int>, places: list<Lookup>}
 */
final class Shaper
{
    /** The features of each way to write, in steps. A minus is for one that sees joiners, and a plus for one that changes only some glyphs. */
    private const STEPS = [
        'indic' => [['locl', 'ccmp'], 'arrange', ['-nukt'], ['-akhn'], ['-+rphf'], ['-rkrf'], ['-+pref'], ['-+blwf'], ['-+abvf'], ['-+half'], ['-+pstf'], ['-vatu'], ['-cjct'], 'finish', ['-+init', '-pres', '-abvs', '-blws', '-psts', '-haln', ...self::LATE]],
        'khmer' => ['arrange', ['locl', 'ccmp', '-+pref', '-+blwf', '-+abvf', '-+pstf', '-+cfar'], ['-pres', '-abvs', '-blws', '-psts', ...self::LATE]],
        'myanmar' => [['locl', 'ccmp'], 'arrange', ['-rphf'], ['-pref'], ['-blwf'], ['-pstf'], ['-pres', '-abvs', '-blws', '-psts', 'liga', ...self::LATE]],
        'universal' => [['locl', 'ccmp', 'nukt', '-akhn'], 'forget', ['-+rphf'], 'hook', ['-pref'], 'sign', ['-rkrf', '-abvf', '-blwf', '-half', '-pstf', '-vatu', '-cjct'], 'arrange', ['-abvs', '-blws', '-haln', '-pres', '-psts', 'liga', ...self::LATE]],
        'plain' => [['locl', 'ccmp', 'liga', ...self::LATE]],
    ];

    private const LATE = ['rlig', 'calt', 'clig', 'rclt'];

    /** After which place the hook on a syllable goes. In the other alphabets it goes to the end. */
    private const HOOKS = ['bengali' => 9, 'odia' => 5, 'malayalam' => 5];

    private const CONSONANTS = 'CRVPct';

    private const PRE = 2;

    private const BEFORE = 3;

    private const BASE = 4;

    private const BELOW = 8;

    private const AFTER = 11;

    private const LAST = 13;

    /** @var list<Glyph> */
    private array $glyphs = [];

    /** @var array<int, array<int, int>> */
    private array $sets = [];

    /** How many glyphs were joined so far. */
    private int $joined = 0;

    /** What the feature at work needs: its name if it changes only some glyphs, whether it sees joiners and whether it stays in a syllable. */
    private ?string $feature = null;

    private bool $seesJoiners = false;

    private bool $isWithin = false;

    /** @param  Table  $table */
    public function __construct(private readonly string $name, private readonly array $table) {}

    public function knows(string $letter): bool
    {
        return isset($this->table['letters'][$letter]);
    }

    /**
     * The glyphs of a text, from left to right, with how wide it is.
     *
     * @return array{int, list<array{string, list<array{int, int, int}>}>} Each syllable, and its glyphs with number, x and y.
     */
    public function shape(string $text, bool $isTurned): array
    {
        $syllables = $this->read($text);
        foreach (self::STEPS[$this->table['way']] as $step) {
            if (is_array($step)) {
                $this->change($step);

                continue;
            }
            for ($start = 0; $start < count($this->glyphs); $start = $end) {
                $end = $this->end($start);
                match ($step) {
                    'arrange' => match ($this->table['way']) {
                        'indic' => $this->arrange($start, $end),
                        'khmer' => $this->arrangeKhmer($start, $end),
                        'myanmar' => $this->arrangeMyanmar($start, $end),
                        default => $this->arrangeUniversal($start, $end),
                    },
                    'finish' => $this->finish($start, $end),
                    default => $this->note($step, $start, $end),
                };
            }
        }
        $this->place();

        return $this->written($syllables, $isTurned);
    }

    /** @return list<string> The syllables of a text, whose letters become the glyphs to start with. */
    private function read(string $text): array
    {
        if ($this->name === 'lao') { // This vowel is a ring above the letter, below its tone, and then another vowel.
            $text = (string) preg_replace('/([\x{0eb1}\x{0eb4}-\x{0eb7}\x{0ebb}\x{0ec8}-\x{0ecd}]*)\x{0eb3}/u', "\u{ecd}$1\u{eb2}", $text);
        }
        $order = $this->table['order'];
        $letters = [];
        foreach (mb_str_split(strtr($text, $this->table['swaps'])) as $letter) {
            if (! isset($this->table['letters'][$letter])) {
                continue;
            }
            $at = count($letters);
            while (isset($order[$letter]) && $at > 0 && ($order[$letters[$at - 1]] ?? 0) > $order[$letter]) {
                $at--;
            }
            $letters = [...array_slice($letters, 0, $at), $letter, ...array_slice($letters, $at)];
        }
        preg_match_all($this->table['syllable'], implode('', array_map(fn (string $letter): string => $this->table['letters'][$letter][1], $letters)), $found);
        $this->glyphs = $syllables = [];
        foreach ($found[0] as $number => $kinds) {
            $syllables[] = $said = implode('', array_splice($letters, 0, strlen($kinds)));
            foreach (mb_str_split($said) as $letter) {
                $this->glyphs[] = new Glyph(...$this->table['letters'][$letter], syllable: $number);
            }
        }

        return $syllables;
    }

    /** @return list<int> The glyphs of some letters before anything changes them. */
    private function ids(string $letters): array
    {
        return array_map(fn (string $letter): int => $this->table['letters'][$letter][0], mb_str_split($letters));
    }

    private function end(int $start): int
    {
        for ($end = $start + 1; $end < count($this->glyphs) && $this->glyphs[$end]->syllable === $this->glyphs[$start]->syllable;) {
            $end++;
        }

        return $end;
    }

    private function is(int $at, string $kinds): bool
    {
        $glyph = $this->glyphs[$at] ?? null;

        return $glyph !== null && ! $glyph->isJoined && str_contains($kinds, $glyph->kind);
    }

    private function has(string $feature): bool
    {
        return isset($this->table['features'][$feature]);
    }

    private function move(int $from, int $to): void
    {
        array_splice($this->glyphs, $to, 0, array_splice($this->glyphs, $from, 1));
    }

    /** Puts the glyphs of a syllable in the order of their places. Vowels before the letter come in turn from the inside out. */
    private function sort(int $start, int $end, string $vowels): void
    {
        $some = array_slice($this->glyphs, $start, $end - $start);
        usort($some, fn (Glyph $one, Glyph $other): int => $one->place <=> $other->place);
        $signs = array_filter($some, fn (Glyph $glyph): bool => $glyph->place === self::PRE);
        if (count($signs) > 1) {
            $first = (int) array_key_first($signs);
            $groups = [[]];
            foreach ($signs as $sign) { // What comes after a vowel stays after it.
                if ($groups[0] !== [] && str_contains($vowels, $sign->kind)) {
                    array_unshift($groups, []);
                }
                $groups[0][] = $sign;
            }
            array_splice($some, $first, count($signs), array_merge(...$groups));
        }
        array_splice($this->glyphs, $start, $end - $start, $some);
    }

    /** The alphabets of India before their letters join. HarfBuzz calls it initial_reordering_consonant_syllable. */
    private function arrange(int $start, int $end): void
    {
        if ($this->name === 'kannada' && $this->is($start, 'R') && $this->is($start + 1, 'H') && $start + 2 < $end && $this->is($start + 2, 'j')) {
            $this->move($start + 2, $start + 1);
        }
        $limit = $start;
        $hasHook = false;
        if ($this->name === 'malayalam') {
            $hasHook = $this->is($start, 'p');
            $limit += (int) $hasHook;
        } elseif ($start + 3 <= $end && ($this->name === 'telugu') === $this->is($start + 2, 'j') && ! $this->is($start + 2, 'n')) {
            foreach ($this->table['hooks'] as $hook) {
                $ids = $this->ids($hook);
                $hasHook = $hasHook || $ids === array_map(fn (Glyph $glyph): int => $glyph->id, array_slice($this->glyphs, $start, count($ids)));
            }
            $limit += $hasHook ? 2 : 0;
        }
        while ($hasHook && $limit < $end && $this->is($limit, 'jn')) {
            $limit++;
        }
        $base = $hasHook ? $start : $end;
        $isBelow = false;
        for ($at = $end - 1; $at >= $limit; $at--) {
            $place = $this->glyphs[$at]->place;
            if ($this->is($at, self::CONSONANTS)) {
                $base = $at;
                if ($place !== self::BELOW && ($place !== self::AFTER || $isBelow)) {
                    break;
                }
                $isBelow = $isBelow || $place === self::BELOW;
            } elseif ($start < $at && $this->is($at, 'j') && $this->is($at - 1, 'H')) {
                break;
            }
        }
        $hasHook = $hasHook && ! ($base === $start && $limit - $base <= 2);
        for ($at = $start; $at < $base; $at++) {
            $this->glyphs[$at]->place = min(self::BEFORE, $this->glyphs[$at]->place);
        }
        if ($base < $end) {
            $this->glyphs[$base]->place = self::BASE;
        }
        if ($hasHook) {
            $this->glyphs[$start]->place = 1;
        }
        $this->attach($start, $base, $end);
        $this->sort($start, $end, 'Mm');
        for ($base = $start; $base < $end && $this->glyphs[$base]->place !== self::BASE;) {
            $base++;
        }
        for ($at = $start; $at < $end; $at++) {
            $glyph = $this->glyphs[$at];
            $glyph->features = match (true) {
                $at > $base => ['blwf' => true, 'abvf' => true, 'pstf' => true],
                $at === $base => [],
                in_array($this->name, ['telugu', 'kannada'], true) => ['half' => true],
                default => ['half' => true, 'blwf' => true],
            } + ($glyph->place === 1 ? ['rphf' => true] : []);
        }
        $early = array_map($this->ids(...), $this->table['early']);
        for ($at = $base + 1; $base + 2 < $end && $at + 1 < $end; $at++) {
            if (in_array([$this->glyphs[$at]->id, $this->glyphs[$at + 1]->id], $early, true)) {
                $this->glyphs[$at]->features['pref'] = $this->glyphs[$at + 1]->features['pref'] = true;

                break;
            }
        }
        for ($at = $start + 1; $at < $end; $at++) {
            for ($before = $at - 1; $this->is($at, 'n') && $before >= $start; $before--) { // A letter before this sign stays whole.
                unset($this->glyphs[$before]->features['half']);
                if ($this->is($before, self::CONSONANTS)) {
                    break;
                }
            }
        }
    }

    /** Dots and joiners go where the glyph before them goes, and signs between two consonants with the second. */
    private function attach(int $start, int $base, int $end): void
    {
        $last = 0;
        for ($at = $start; $at < $end; $at++) {
            $glyph = $this->glyphs[$at];
            if (str_contains('jnNrcH', $glyph->kind)) {
                $glyph->place = $last;
                for ($before = $at - 1; $glyph->kind === 'H' && $last === self::PRE && $before >= $start; $before--) {
                    if ($this->glyphs[$before]->place !== self::PRE) {
                        $glyph->place = $this->glyphs[$before]->place;

                        break;
                    }
                }
            } elseif ($glyph->place !== self::LAST) {
                if ($glyph->kind === 'm' && $at > $start && $this->glyphs[$at - 1]->kind === 's') {
                    $this->glyphs[$at - 1]->place = $glyph->place;
                }
                $last = $glyph->place;
            }
        }
        $last = $base;
        for ($at = $base + 1; $at < $end; $at++) {
            if ($this->is($at, self::CONSONANTS)) {
                for ($between = $last + 1; $between < $at; $between++) {
                    if ($this->glyphs[$between]->place < self::LAST) {
                        $this->glyphs[$between]->place = $this->glyphs[$at]->place;
                    }
                }
                $last = $at;
            } elseif (str_contains('Mm', $this->glyphs[$at]->kind)) {
                $last = $at;
            }
        }
    }

    /** The alphabets of India once their letters have joined. HarfBuzz calls it final_reordering_syllable_indic. */
    private function finish(int $start, int $end): void
    {
        $glyphs = &$this->glyphs;
        $virama = array_column(array_filter($this->table['letters'], fn (array $letter): bool => $letter[1] === 'H'), 0)[0] ?? 0;
        for ($at = $start; $at < $end; $at++) {
            if ($glyphs[$at]->id === $virama && $glyphs[$at]->isJoined && $glyphs[$at]->isSplit) {
                [$glyphs[$at]->kind, $glyphs[$at]->isJoined, $glyphs[$at]->isSplit] = ['H', false, false];
            }
        }
        $isEarly = $this->has('pref');
        $base = $this->base($start, $end, $isEarly);
        if ($base === $end && $start < $base && $this->is($base - 1, 'j')) {
            $base--;
        }
        while ($base < $end && $start < $base && $this->is($base, 'NH')) {
            $base--;
        }
        if ($start + 1 < $end && $start < $base) {
            $base = $this->moveSigns($start, $base, $end);
        }
        if ($start + 1 < $end && $glyphs[$start]->place === 1 && ($glyphs[$start]->kind === 'p') !== ($glyphs[$start]->isJoined && ! $glyphs[$start]->isSplit)) {
            $to = $this->afterHook($start, $base, $end);
            $this->move($start, $to);
            $base -= $start < $base && $base <= $to ? 1 : 0;
        }
        for ($at = $base + 1; $isEarly && $at < $end; $at++) {
            if (! isset($glyphs[$at]->features['pref'])) {
                continue;
            }
            if ($glyphs[$at]->isJoined && ! $glyphs[$at]->isSplit) {
                $to = $base;
                while ($this->name !== 'malayalam' && $this->name !== 'tamil' && $to > $start && ! $this->is($to - 1, 'MmH')) {
                    $to--;
                }
                $to += $to > $start && $this->is($to - 1, 'H') && $this->is($to, 'jn') ? 1 : 0;
                $this->move($at, $to);
            }

            break;
        }
        if ($glyphs[$start]->place === self::PRE && $start === 0) {
            $glyphs[$start]->features['init'] = true;
        }
    }

    private function base(int $start, int $end, bool &$isEarly): int
    {
        for ($base = $start; $base < $end && $this->glyphs[$base]->place < self::BASE;) {
            $base++;
        }
        for ($at = $base + 1; $isEarly && $at < $end; $at++) {
            if (isset($this->glyphs[$at]->features['pref'])) {
                if (! ($this->glyphs[$at]->isChanged && $this->glyphs[$at]->isJoined && ! $this->glyphs[$at]->isSplit)) {
                    for ($base = $at; $base < $end && $this->is($base, 'H');) {
                        $base++;
                    }
                    if ($base < $end) {
                        $this->glyphs[$base]->place = self::BASE;
                    }
                    $isEarly = false;
                }

                break;
            }
        }
        if ($base === $end) {
            return $base;
        }
        for ($at = $base + 1; $this->name === 'malayalam' && $at < $end; $at++) {
            while ($at < $end && $this->is($at, 'jn')) {
                $at++;
            }
            if ($at === $end || ! $this->is($at, 'H')) {
                break;
            }
            for ($at++; $at < $end && $this->is($at, 'jn');) {
                $at++;
            }
            if ($at < $end && $this->is($at, self::CONSONANTS) && $this->glyphs[$at]->place === self::BELOW) {
                $base = $at;
                $this->glyphs[$base]->place = self::BASE;
            }
        }

        return $base - ($start < $base && $this->glyphs[$base]->place > self::BASE ? 1 : 0);
    }

    /** Vowels that stand before the letter go after a sign that keeps two letters apart. */
    private function moveSigns(int $start, int $base, int $end): int
    {
        $to = $base === $end ? $base - 2 : $base - 1;
        if ($this->name !== 'malayalam' && $this->name !== 'tamil') {
            while (true) {
                while ($to > $start && ! $this->is($to, 'MmH')) {
                    $to--;
                }
                if (! $this->is($to, 'H') || $this->glyphs[$to]->place === self::PRE) {
                    $to = $start;
                } elseif ($to + 1 < $end && $this->glyphs[$to + 1]->kind === 'j' && $to > $start) {
                    $to--;

                    continue;
                }

                break;
            }
        }
        if ($start < $to && $this->glyphs[$to]->place !== self::PRE) {
            for ($at = $to; $at > $start; $at--) {
                if ($this->glyphs[$at - 1]->place === self::PRE) {
                    $base -= $at - 1 < $base && $base <= $to ? 1 : 0;
                    $this->move($at - 1, $to);
                    $to--;
                }
            }
        }

        return $base;
    }

    /** Where the hook of a syllable goes. */
    private function afterHook(int $start, int $base, int $end): int
    {
        for ($to = $start + 1; $to < $base && ! $this->is($to, 'H');) {
            $to++;
        }
        if ($to < $base) {
            return $to + ($to + 1 < $base && $this->is($to + 1, 'jn') ? 1 : 0);
        }
        $place = self::HOOKS[$this->name] ?? null;
        if ($place === 5 && $base < $end) {
            for ($to = $base; $to + 1 < $end && $this->glyphs[$to + 1]->place <= $place;) {
                $to++;
            }

            return $to;
        }
        if ($place === 9 && $base < $end) {
            for ($to = $base; $to + 1 < $end && ! in_array($this->glyphs[$to + 1]->place, [self::AFTER, 12, self::LAST], true);) {
                $to++;
            }

            return $to;
        }
        for ($to = $end - 1; $to > $start && $this->glyphs[$to]->place === self::LAST;) {
            $to--;
        }
        if ($this->is($to, 'H')) {
            $vowels = count(array_filter(array_slice($this->glyphs, $base + 1, max(0, $to - $base - 1)), fn (Glyph $glyph): bool => str_contains('Mm', $glyph->kind)));
            $to -= $vowels;
        }

        return $to;
    }

    private function arrangeKhmer(int $start, int $end): void
    {
        for ($at = $start + 1; $at < $end; $at++) {
            $this->glyphs[$at]->features = ['blwf' => true, 'abvf' => true, 'pstf' => true];
        }
        $below = 0;
        for ($at = $start + 1; $at < $end; $at++) {
            if ($this->glyphs[$at]->kind === 'H' && $below <= 2 && $at + 1 < $end) {
                $below++;
                if ($this->glyphs[$at + 1]->kind === 'R') { // An r below another letter is written before it.
                    $this->glyphs[$at]->features['pref'] = $this->glyphs[$at + 1]->features['pref'] = true;
                    $this->move($at, $start);
                    $this->move($at + 1, $start + 1);
                    for ($after = $at + 2; $after < $end; $after++) {
                        $this->glyphs[$after]->features['cfar'] = true;
                    }
                    $below = 2;
                }
            } elseif ($this->glyphs[$at]->kind === 'e') {
                $this->move($at, $start);
            }
        }
    }

    private function arrangeMyanmar(int $start, int $end): void
    {
        $kinds = implode('', array_map(fn (Glyph $glyph): string => $glyph->kind, array_slice($this->glyphs, $start, $end - $start)));
        $first = str_starts_with($kinds, 'RTH') ? 3 : 0;
        $base = $start + $first + strcspn($kinds, 'CRVPt', $first);
        $base = $base === $end ? $start + $first : $base;
        $place = 5;
        for ($at = $start; $at < $end; $at++) {
            $glyph = $this->glyphs[$at];
            if ($at <= $base) {
                $glyph->place = $at === $base ? self::BASE : ($at < $start + $first ? 5 : self::BEFORE);

                continue;
            }
            $glyph->place = match (true) {
                $glyph->kind === 'q' => self::BEFORE,
                $glyph->kind === 'e' => self::PRE,
                $glyph->kind === 'v' => $this->glyphs[$at - 1]->place,
                $place === 5 && $glyph->kind === 'b' => $place = self::BELOW,
                $place === self::BELOW && $glyph->kind === 'A' => 7,
                $place === self::BELOW && $glyph->kind !== 'b' => $place = 9,
                default => $place,
            };
        }
        $this->sort($start, $end, 'e');
    }

    private function arrangeUniversal(int $start, int $end): void
    {
        $isVirama = fn (int $at): bool => $this->is($at, 'H');
        if ($this->glyphs[$start]->kind === 'p' && $end - $start > 1) {
            for ($to = $start + 1; $to < $end - 1 && ! $isVirama($to) && ! str_contains('eaboslSf', $this->glyphs[$to]->kind);) {
                $to++;
            }
            $this->move($start, $to - ($isVirama($to) || str_contains('eabosSf', $this->glyphs[$to]->kind) ? 1 : 0));
        }
        $first = $start;
        for ($at = $start; $at < $end; $at++) {
            if ($isVirama($at)) {
                $first = $at + 1;
            } elseif ($this->glyphs[$at]->kind === 'e' && $first < $at) {
                $this->move($at, $first);
            }
        }
    }

    /** Between the steps for Sinhala and Tibetan, whose rules say themselves what becomes a hook or a sign before the letter. */
    private function note(string $step, int $start, int $end): void
    {
        for ($at = $start; $at < $end; $at++) {
            $glyph = $this->glyphs[$at];
            if ($step === 'forget') {
                $glyph->isChanged = $glyph->isJoined = $glyph->isSplit = false;
                $glyph->features = $at < $start + 3 ? ['rphf' => true] : [];
            } elseif ($glyph->isChanged && ($step === 'sign' || isset($glyph->features['rphf']))) {
                $glyph->kind = $step === 'hook' ? 'p' : 'e';

                break;
            }
        }
        for ($at = $start; $step === 'hook' && $at < $end; $at++) {
            $this->glyphs[$at]->isChanged = $this->glyphs[$at]->isJoined = $this->glyphs[$at]->isSplit = false;
        }
    }

    /** @param  list<string>  $features */
    private function change(array $features): void
    {
        $isLast = in_array('calt', $features, true);
        $steps = [];
        foreach ($features as $written) {
            $name = substr($written, -4);
            foreach ($this->table['features'][$name] ?? [] as $number) {
                $steps[$number][] = [
                    str_contains($written, '+') ? $name : null,
                    str_starts_with($written, '-'),
                    ! $isLast || ($this->table['way'] === 'indic' && ! in_array($name, self::LATE, true)),
                ];
            }
        }
        ksort($steps);
        foreach ($steps as $number => $some) {
            foreach ($some as [$this->feature, $this->seesJoiners, $this->isWithin]) {
                for ($at = 0; $at < count($this->glyphs);) {
                    $at = $this->apply('changes', $number, $at) ?? $at + 1;
                }
            }
        }
    }

    /**
     * Follows a rule for the glyph at a place, and says at which one to go on, or null when it says nothing about this one.
     *
     * @param  'changes'|'places'  $table
     */
    private function apply(string $table, int $number, int $at): ?int
    {
        $lookup = $this->table[$table][$number];
        $skipped = $lookup[1];
        $glyph = $this->glyphs[$at];
        if (($skipped !== null && $this->in($skipped, $glyph->id)) || ($this->feature !== null && ! isset($glyph->features[$this->feature]))) {
            return null;
        }

        return match ($lookup[0]) {
            'S1' => $this->swap($lookup[2], $at),
            'S2' => $this->split($lookup[2], $at),
            'S4' => $this->join($lookup[2], $skipped, $at),
            'S5', 'S6', 'P7', 'P8' => $this->follow($table, $lookup[2], $skipped, $at),
            'P1' => $this->shift($lookup[2], $at),
            'P2' => $this->pair($lookup[2], $skipped, $at),
            'P3' => $this->chain($lookup[2], $skipped, $at),
            'P4', 'P5', 'P6' => $this->hang($lookup[0], $lookup[2], $skipped, $at),
            default => null,
        };
    }

    private function in(int $set, int $glyph): bool
    {
        return isset(($this->sets[$set] ??= array_flip($this->table['sets'][$set]))[$glyph]);
    }

    /**
     * The next glyph that a rule sees, in one direction.
     *
     * @param  (callable(int): bool)|null  $fits  Without it, any glyph does but a joiner.
     */
    private function next(int $at, int $step, ?int $skipped, bool $isAround, ?callable $fits): ?int
    {
        $syllable = $this->glyphs[$at]->syllable;
        for ($at += $step; isset($this->glyphs[$at]); $at += $step) {
            $glyph = $this->glyphs[$at];
            if ($this->isWithin && $glyph->syllable !== $syllable) {
                return null;
            }
            if ($skipped !== null && $this->in($skipped, $glyph->id)) {
                continue;
            }
            if (($fits === null ? $glyph->kind !== 'j' && $glyph->kind !== 'n' : $fits($glyph->id)) && ($isAround || $this->feature === null || isset($glyph->features[$this->feature]))) {
                return $at;
            }
            if (($glyph->kind === 'j' && ($isAround || ! $this->seesJoiners)) || ($glyph->kind === 'n' && ($isAround || $fits === null) && ! $this->seesJoiners)) {
                continue;
            }

            return null;
        }

        return null;
    }

    /** @param  array<int, int>  $rules */
    private function swap(array $rules, int $at): ?int
    {
        $glyph = $this->glyphs[$at];
        if (! isset($rules[$glyph->id])) {
            return null;
        }
        [$glyph->id, $glyph->isChanged] = [$rules[$glyph->id], true];

        return $at + 1;
    }

    /** @param  array<int, list<int>>  $rules */
    private function split(array $rules, int $at): ?int
    {
        $glyph = $this->glyphs[$at];
        $parts = $rules[$glyph->id] ?? null;
        if ($parts === null) {
            return null;
        }
        $some = [];
        foreach ($parts as $id) {
            $some[] = $part = clone $glyph;
            [$part->id, $part->isChanged, $part->isSplit] = [$id, true, $glyph->isSplit || count($parts) > 1];
        }
        array_splice($this->glyphs, $at, 1, $some);

        return $at + count($parts);
    }

    /** @param  array<int, list<non-empty-list<int>>>  $rules */
    private function join(array $rules, ?int $skipped, int $at): ?int
    {
        foreach ($rules[$this->glyphs[$at]->id] ?? [] as $rule) {
            $places = [$at];
            foreach (array_slice($rule, 1) as $id) {
                $next = $this->next($places[count($places) - 1], 1, $skipped, false, fn (int $other): bool => $other === $id);
                if ($next === null) {
                    continue 2;
                }
                $places[] = $next;
            }
            $glyph = $this->glyphs[$at];
            [$glyph->id, $glyph->isChanged] = [$rule[0], true];
            if (count($places) === 1) {
                return $at + 1;
            }
            $areMarks = array_filter($places, fn (int $place): bool => ! $this->in($this->table['marks'], $this->glyphs[$place]->id)) === [];
            [$glyph->isJoined, $glyph->isSplit] = [true, false];
            if (! $areMarks) {
                [$glyph->whole, $glyph->part] = [++$this->joined, 0];
            }
            $end = $places[count($places) - 1];
            $part = 1;
            for ($between = $at + 1; $between <= $end; $between++) { // Marks between them belong to the part before them.
                if (in_array($between, $places, true)) {
                    $part++;
                } elseif (! $areMarks) {
                    [$this->glyphs[$between]->whole, $this->glyphs[$between]->part] = [$this->joined, $part];
                }
            }
            $this->glyphs = array_values(array_filter($this->glyphs, fn (int $place): bool => $place === $at || ! in_array($place, $places, true), ARRAY_FILTER_USE_KEY));

            return $end - count($places) + 2;
        }

        return null;
    }

    /**
     * @param  'changes'|'places'  $table
     * @param  Context  $rules  What stands before, the glyphs, what stands after, and which rule changes which glyph.
     */
    private function follow(string $table, array $rules, ?int $skipped, int $at): ?int
    {
        foreach ($rules as [$before, $sets, $after, $records]) {
            if (! $this->in($sets[0], $this->glyphs[$at]->id)) {
                continue;
            }
            $places = [$at];
            $fits = fn (int $set): callable => fn (int $id): bool => $this->in($set, $id);
            foreach (array_slice($sets, 1) as $set) {
                $next = $this->next($places[count($places) - 1], 1, $skipped, false, $fits($set));
                if ($next === null) {
                    continue 2;
                }
                $places[] = $next;
            }
            foreach ([[$before, -1, $at], [$after, 1, $places[count($places) - 1]]] as [$around, $step, $last]) {
                foreach ($around as $set) {
                    $last = $this->next($last, $step, $skipped, true, $fits($set));
                    if ($last === null) {
                        continue 3;
                    }
                }
            }
            $end = $places[count($places) - 1] + 1;
            foreach ($records as [$which, $number]) {
                if (! isset($places[$which])) {
                    continue;
                }
                $count = count($this->glyphs);
                $this->apply($table, $number, $places[$which]);
                $more = count($this->glyphs) - $count;
                $end = max($end + $more, $places[$which]);
                if ($more !== 0) {
                    $rest = array_slice($places, $which + 1 + max(0, -$more));
                    $new = $more > 0 ? range($places[$which] + 1, $places[$which] + $more) : [];
                    $places = [...array_slice($places, 0, $which + 1), ...$new, ...array_map(fn (int $place): int => $place + $more, $rest)];
                }
            }

            return max($end, $at + 1);
        }

        return null;
    }

    private function place(): void
    {
        $way = $this->table['way'];
        foreach ($this->glyphs as $glyph) {
            $isMark = $this->in($this->table['marks'], $glyph->id);
            $glyph->wide = $isMark && ($way === 'myanmar' || $way === 'universal') ? 0 : $this->table['widths'][$glyph->id];
        }
        [$this->feature, $this->seesJoiners, $this->isWithin] = [null, false, false];
        foreach ($this->table['placing'] as $number) {
            for ($at = 0; $at < count($this->glyphs);) {
                $at = $this->apply('places', $number, $at) ?? $at + 1;
            }
        }
        foreach ($this->glyphs as $glyph) {
            if ($way === 'plain' && $this->in($this->table['marks'], $glyph->id)) {
                $glyph->wide = 0;
            }
        }
    }

    /** @param  list<int>  $by */
    private static function add(Glyph $glyph, array $by): void
    {
        $glyph->x += $by[0];
        $glyph->y += $by[1];
        $glyph->wide += $by[2];
    }

    /** @param  array<int, array{int, int, int}>  $rules */
    private function shift(array $rules, int $at): ?int
    {
        $glyph = $this->glyphs[$at];
        if (! isset($rules[$glyph->id])) {
            return null;
        }
        self::add($glyph, $rules[$glyph->id]);

        return $at + 1;
    }

    /** @param  Pairs  $rules  How two glyphs move, by both glyphs or by the classes of both. */
    private function pair(array $rules, ?int $skipped, int $at): ?int
    {
        $next = $this->next($at, 1, $skipped, false, null);
        if ($next === null) {
            return null;
        }
        [$one, $other] = [$this->glyphs[$at], $this->glyphs[$next]];
        foreach ($rules as [$pairs, $firsts, $seconds, $values]) {
            $found = $pairs[$one->id][$other->id] ?? null;
            if ($found === null && isset($firsts[$one->id])) {
                $found = $values[$firsts[$one->id]][$seconds[$other->id] ?? 0] ?? [[0, 0, 0], []];
            }
            if ($found !== null) {
                self::add($one, $found[0]);
                if ($found[1] === []) {
                    return $next;
                }
                self::add($other, $found[1]);

                return $next + 1;
            }
        }

        return null;
    }

    /** @param  Chains  $rules  Where each glyph is entered and left. */
    private function chain(array $rules, ?int $skipped, int $at): ?int
    {
        $entry = $rules[$this->glyphs[$at]->id][0] ?? null;
        $before = $entry === null ? null : $this->next($at, -1, $skipped, false, null);
        $exit = $before === null ? null : $rules[$this->glyphs[$before]->id][1] ?? null;
        if ($entry === null || $before === null || $exit === null) {
            return null;
        }
        [$one, $other] = [$this->glyphs[$before], $this->glyphs[$at]];
        $one->wide = $exit[0] + $one->x;
        $more = $entry[0] + $other->x;
        $other->wide -= $more;
        $other->x -= $more;
        [$one->beside, $one->y] = [$other, $entry[1] - $exit[1]];

        return $at + 1;
    }

    /** @param  Anchors  $rules  Each mark with its class and anchor, and the anchors of what it hangs on by part and class. */
    private function hang(string $kind, array $rules, ?int $skipped, int $at): ?int
    {
        $mark = $this->glyphs[$at];
        $isOnMark = $kind === 'P6';
        for ($on = $at - 1; $on >= 0; $on--) {
            $id = $this->glyphs[$on]->id;
            if ($isOnMark ? ($skipped === null || ! $this->in($skipped, $id)) : ! $this->in($this->table['marks'], $id)) {
                break;
            }
        }
        if ($on < 0) {
            return null;
        }
        $base = $this->glyphs[$on];
        if ($isOnMark && ($base->whole !== $mark->whole || $base->part !== $mark->part) && ! ($base->whole > 0 && $base->part === 0) && ! ($mark->whole > 0 && $mark->part === 0)) {
            return null;
        }
        foreach ($rules as [$marks, $bases]) {
            if (! isset($marks[$mark->id], $bases[$base->id])) {
                continue;
            }
            $parts = $bases[$base->id];
            $part = $kind === 'P5' && $mark->part > 0 && $mark->whole === $base->whole ? min($mark->part, count($parts)) : count($parts);
            [$class, $x, $y] = $marks[$mark->id];
            $anchor = $parts[$part - 1][$class] ?? null;
            if ($anchor === null) {
                continue;
            }
            [$mark->on, $mark->x, $mark->y] = [$base, $anchor[0] - $x, $anchor[1] - $y];

            return $at + 1;
        }

        return null;
    }

    /**
     * @param  list<string>  $syllables
     * @return array{int, list<array{string, list<array{int, int, int}>}>}
     */
    private function written(array $syllables, bool $isTurned): array
    {
        $pen = 0;
        $starts = [];
        $glyphs = array_filter($this->glyphs, fn (Glyph $glyph): bool => ! ($glyph->kind === 'j' || $glyph->kind === 'n') || $glyph->isChanged);
        foreach ($isTurned ? array_reverse($glyphs) : $glyphs as $glyph) {
            $starts[spl_object_id($glyph)] = $pen;
            $pen += $glyph->wide;
        }
        $written = [];
        foreach ($glyphs as $glyph) {
            [$x, $y] = [0, 0];
            for ($on = $glyph; $on->on !== null; $on = $on->on) {
                [$x, $y] = [$x + $on->x, $y + $on->y];
            }
            [$x, $y] = [$x + ($starts[spl_object_id($on)] ?? 0) + $on->x, $y + $on->y];
            for ($beside = $on->beside; $beside !== null; $beside = $beside->beside) {
                $y += $beside->y;
            }
            $written[$glyph->syllable][] = [$glyph->id, $x, $y];
        }
        $done = array_map(fn (int $syllable): array => [$syllables[$syllable], $written[$syllable]], array_keys($written));

        return [$pen, $isTurned ? array_reverse($done) : $done];
    }
}
