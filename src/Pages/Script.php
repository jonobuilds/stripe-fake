<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

/**
 * Writes alphabets where a letter changes with its neighbours and has marks above and below it. Shaper does it for most of them. Arabic,
 * Hebrew, Hindi and Thai are put together here from the parts that tools/build-pdf-scripts.py found with HarfBuzz:
 *
 * - `pieces`: letters, and letters that make one shape together, each with its width and then the number, x and y of each glyph. A joiner
 *   (U+200D) before or after an Arabic letter says that it is joined there, and one after a letter of Hindi that it is a half letter.
 * - `marks`: groups of marks, each with how much wider they make the letter and then the number, anchor, x and y of each glyph.
 * - `anchors`: where on a letter the marks stand. Anchor 0 is its end.
 * - `whole`: letters with marks for which that comes out wrong, in the form of a piece.
 * - `early` and `arms`: the sign for a short i in Hindi, which stands before its letters, and how far the arm of each of its shapes goes.
 *
 * @internal
 *
 * @phpstan-import-type Table from Shaper as Rules
 *
 * @phpstan-type Parts array{size: int, box: string, widths: list<int>, pieces: array<string, list<int>>, anchors: array<string, list<array{int, int}|null>>, marks: array<string, list<int>>, early: array<string, array{int, int}>, arms: array<int, int>, whole: array<string, list<int>>}
 */
final class Script
{
    /** The font of each script in a PDF, with the letters that it is for. */
    private const FONTS = [
        'F7' => ['arabic', '/^[\x{0600}-\x{06ff}]/u'], 'F8' => ['hebrew', '/^[\x{0590}-\x{05ff}]/u'],
        'F9' => ['devanagari', '/^[\x{0900}-\x{097f}]/u'], 'F10' => ['thai', '/^[\x{0e01}-\x{0e5b}]/u'],
        'F11' => ['bengali', '/^[\x{0980}-\x{09ff}]/u'], 'F12' => ['gurmukhi', '/^[\x{0a00}-\x{0a7f}]/u'], 'F13' => ['gujarati', '/^[\x{0a80}-\x{0aff}]/u'],
        'F14' => ['odia', '/^[\x{0b00}-\x{0b7f}]/u'], 'F15' => ['tamil', '/^[\x{0b80}-\x{0bff}]/u'], 'F16' => ['telugu', '/^[\x{0c00}-\x{0c7f}]/u'],
        'F17' => ['kannada', '/^[\x{0c80}-\x{0cff}]/u'], 'F18' => ['malayalam', '/^[\x{0d00}-\x{0d7f}]/u'], 'F19' => ['sinhala', '/^[\x{0d80}-\x{0dff}]/u'],
        'F20' => ['khmer', '/^[\x{1780}-\x{17ff}]/u'], 'F21' => ['lao', '/^[\x{0e80}-\x{0eff}]/u'], 'F22' => ['myanmar', '/^[\x{1000}-\x{109f}]/u'],
        'F23' => ['ethiopic', '/^[\x{1200}-\x{139f}]/u'], 'F24' => ['tibetan', '/^[\x{0f00}-\x{0fff}]/u'], 'F25' => ['thaana', '/^[\x{0780}-\x{07bf}]/u'],
    ];

    /** What a script has that Shaper writes. */
    private const NONE = ['size' => 0, 'box' => '', 'widths' => [], 'pieces' => [], 'anchors' => [], 'marks' => [], 'early' => [], 'arms' => [], 'whole' => []];

    private const JOINER = "\u{200d}";

    private const VIRAMA = "\u{94d}";

    private const CONSONANT = '[\x{0915}-\x{0939}]\x{093c}?';

    /** @var array<string, self> */
    private static array $read = [];

    /**
     * @param  array{size: int, box: string, widths: list<int>, ...}  $font
     * @param  Parts  $table
     */
    private function __construct(public readonly string $name, public readonly array $font, private readonly array $table = self::NONE, private readonly ?Shaper $shaper = null) {}

    public static function isFont(string $font): bool
    {
        return isset(self::FONTS[$font]);
    }

    /** The font for a letter, if it is of one of these scripts. */
    public static function of(string $letter): ?string
    {
        foreach (self::FONTS as $font => [, $letters]) {
            if (preg_match($letters, $letter) === 1) {
                return self::from($font)->knows($letter) ? $font : null;
            }
        }

        return null;
    }

    public static function from(string $font): self
    {
        if (! isset(self::$read[$font])) {
            $name = self::FONTS[$font][0];
            /** @var Parts|Rules $table */
            $table = require __DIR__."/scripts/{$name}.php";
            self::$read[$font] = isset($table['way']) ? new self($name, $table, shaper: new Shaper($name, $table)) : new self($name, $table, $table);
        }

        return self::$read[$font];
    }

    public static function isMark(string $letter): bool
    {
        return preg_match('/^[\p{M}\x{200c}\x{200d}]/u', $letter) === 1;
    }

    /**
     * The glyphs of a text, from left to right, with how wide it is. Lengths are thousandths of the size of the text.
     *
     * @return array{int, list<array{string, list<array{int, int, int}>}>} Each letter with its marks, and its glyphs with number, x and y.
     */
    public function shape(string $text, bool $isTurned): array
    {
        if ($this->shaper !== null) {
            return $this->shaper->shape($text, $isTurned);
        }
        $clusters = $this->name === 'devanagari' ? $this->syllables($text) : $this->letters($text);
        $pen = 0;
        $placed = [];
        foreach ($isTurned ? array_reverse($clusters) : $clusters as [$width, $glyphs, $said]) {
            $placed[] = [$said, array_map(fn (array $glyph): array => [$glyph[0], $pen + $glyph[1], $glyph[2]], $glyphs)];
            $pen += $width;
        }

        return [$pen, $placed];
    }

    private function knows(string $letter): bool
    {
        return $this->shaper?->knows($letter) ?? isset($this->table['pieces'][$letter]) || self::isMark($letter) || preg_match('/^[\x{0958}-\x{095f}\x{0e33}]/u', $letter) === 1;
    }

    /** @return list<array{int, list<array{int, int, int}>, string}> */
    private function letters(string $text): array
    {
        preg_match_all('/([^\p{M}\x{0e33}])([\p{M}\x{0e33}]*)/u', $text, $found, PREG_SET_ORDER);
        $pieces = $this->table['pieces'];
        $clusters = [];
        $isJoined = false;
        for ($at = 0; $at < count($found); $at++) {
            [, $letter, $marks] = $found[$at];
            if ($letter === self::JOINER || $letter === "\u{200c}") {
                $isJoined = $letter === self::JOINER;

                continue;
            }
            $said = $letter.$marks;
            $next = $found[$at + 1][1] ?? '';
            if ($this->name === 'arabic' && $marks === '' && $next !== '' && isset($pieces[$letter.$next])) { // The two of لا are one shape.
                $letter .= $next;
                $marks = $found[++$at][2];
                $said = $letter.$marks;
                $next = $found[$at + 1][1] ?? '';
            }
            if ($this->name !== 'thai') {
                $marks = mb_str_split($marks);
                sort($marks);
                $marks = implode('', $marks);
            }
            foreach ([2, 1] as $size) { // A dot within a letter of Hebrew is a part of it.
                $dots = mb_substr($marks, 0, $size);
                if ($dots !== '' && isset($pieces[$letter.$dots])) {
                    [$letter, $marks] = [$letter.$dots, mb_substr($marks, $size)];

                    break;
                }
            }
            if ($this->name === 'arabic') {
                $before = $isJoined && isset($pieces[self::JOINER.$letter]);
                $isJoined = isset($pieces[$letter.self::JOINER]) && ($next === self::JOINER || isset($pieces[self::JOINER.$next]));
                $letter = ($before ? self::JOINER : '').$letter.($isJoined ? self::JOINER : '');
            }
            $clusters[] = [...$this->put($letter, $marks), $said];
        }

        return $clusters;
    }

    /** @return list<array{int, list<array{int, int, int}>, string}> */
    private function syllables(string $text): array
    {
        $text = strtr($text, ["\u{958}" => "\u{915}\u{93c}", "\u{959}" => "\u{916}\u{93c}", "\u{95a}" => "\u{917}\u{93c}", "\u{95b}" => "\u{91c}\u{93c}", "\u{95c}" => "\u{921}\u{93c}", "\u{95d}" => "\u{922}\u{93c}", "\u{95e}" => "\u{92b}\u{93c}", "\u{95f}" => "\u{92f}\u{93c}", self::JOINER => '', "\u{200c}" => '']);
        $row = '((?:'.self::CONSONANT.self::VIRAMA.')*'.self::CONSONANT.')';
        preg_match_all("/{$row}(".self::VIRAMA.'|[\x{093a}\x{093b}\x{093e}-\x{094c}\x{094e}\x{094f}\x{0955}-\x{0957}\x{0962}\x{0963}]*)([\x{0900}-\x{0903}]*)|(.)([\x{0900}-\x{0903}]*)/u', $text, $found, PREG_SET_ORDER);
        $clusters = [];
        foreach ($found as $syllable) {
            $syllable += ['', '', '', '', '', ''];
            if ($syllable[1] === '') {
                $clusters[] = [...$this->put($syllable[4], $syllable[5]), $syllable[0]];

                continue;
            }
            $row = explode(self::VIRAMA, $syllable[1]);
            [$marks, $reph] = [$syllable[2].$syllable[3], ''];
            if (count($row) > 1 && $row[0] === 'र') { // An r before others is a hook above the last of them.
                $reph = array_shift($row).self::VIRAMA;
            }
            if (str_starts_with($marks, self::VIRAMA)) {
                $row[count($row) - 1] .= self::VIRAMA;
                $marks = substr($marks, strlen(self::VIRAMA));
            }
            $sign = str_starts_with($marks, 'ि');
            $pieces = $this->join($row);
            $last = (string) array_pop($pieces);
            $before = array_sum(array_map(fn (string $piece): int => $this->table['pieces'][$piece][0], $pieces));
            $pen = 0;
            $glyphs = [];
            if ($sign) {
                $marks = substr($marks, strlen('ि'));
                [$shape, $pen] = $this->table['early'][$last] ?? $this->table['early']['क'];
                $glyphs[] = [$pieces === [] ? $shape : $this->arm($this->table['arms'][$shape] + $before), 0, 0];
            }
            foreach ([...array_map(fn (string $piece): array => $this->put($piece, ''), $pieces), $this->put($last, $reph.$marks)] as [$width, $some]) {
                foreach ($some as [$glyph, $x, $y]) {
                    $glyphs[] = [$glyph, $pen + $x, $y];
                }
                $pen += $width;
            }
            $clusters[] = [$pen, $glyphs, $syllable[0]];
        }

        return $clusters;
    }

    /**
     * Consonants in a row: the longest pieces that there are, all but the last as a half letter.
     *
     * @param  list<string>  $row
     * @return list<string>
     */
    private function join(array $row): array
    {
        $pieces = [];
        for ($at = 0; $at < count($row); $at += $size) {
            for ($size = 3; $size > 0; $size--) {
                $piece = implode(self::VIRAMA, array_slice($row, $at, $size)).($at + $size < count($row) ? self::VIRAMA.self::JOINER : '');
                if ($at + $size <= count($row) && isset($this->table['pieces'][$piece])) {
                    $pieces[] = $piece;

                    continue 2;
                }
            }
            $size = 1;
        }

        return $pieces;
    }

    /** The shape of the sign for a short i whose arm goes about this far. */
    private function arm(int $reach): int
    {
        $arms = array_map(fn (int $arm): int => abs($arm - $reach), $this->table['arms']);
        asort($arms);

        return (int) array_key_first($arms);
    }

    /** @return array{int, list<array{int, int, int}>} A letter with its marks. */
    private function put(string $letter, string $marks): array
    {
        $whole = $this->table['whole'][$letter.$marks] ?? null;
        $piece = $whole ?? $this->table['pieces'][$letter] ?? [0];
        $width = $piece[0];
        $glyphs = [];
        for ($at = 1; $at < count($piece); $at += 3) {
            $glyphs[] = [$piece[$at], $piece[$at + 1], $piece[$at + 2]];
        }
        if ($whole !== null || $marks === '') {
            return [$width, $glyphs];
        }
        while ($marks !== '' && ! isset($this->table['marks'][$marks])) { // More marks than any word has.
            $marks = mb_substr($marks, 0, -1);
        }
        $group = $this->table['marks'][$marks] ?? [0];
        for ($at = 1; $at < count($group); $at += 4) {
            [$x, $y] = ($group[$at + 1] === 0 ? null : $this->table['anchors'][$letter][$group[$at + 1] - 1] ?? null) ?? [$width, 0];
            $glyphs[] = [$group[$at], $x + $group[$at + 2], $y + $group[$at + 3]];
        }

        return [$width + $group[0], $glyphs];
    }
}
