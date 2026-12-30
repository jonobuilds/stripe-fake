<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\Server\Answer;

/**
 * A plain document of rows, each with a text on the left and perhaps one on the right. Western European letters have a font that every
 * reader brings along. For Greek, Cyrillic, Armenian, Georgian, Vietnamese and the rest of Latin the file has a font of its own, and for
 * Chinese, Japanese and Korean it names one that the reader has or finds a replacement for. Script writes alphabets whose letters change with
 * their neighbours, from Arabic to Thai. Letters that none of these has become question marks.
 *
 * @internal
 *
 * @link https://opensource.adobe.com/dc-acrobat-sdk-docs/pdfstandards/PDF32000_2008.pdf
 */
final class Pdf
{
    private const WIDTH = 595;

    private const HEIGHT = 842;

    private const MARGIN = 56;

    /** How wide the letters are that amounts and dates have, in thousandths of the size. Others count as a digit. */
    private const WIDTHS = [' ' => 278, ',' => 278, '.' => 278, '-' => 333, 'i' => 222, 'l' => 222, 'j' => 222, 't' => 278, 'r' => 333, 'm' => 833, 'M' => 833, 'I' => 278];

    /** The fonts of Adobe for these languages, with how they number their letters. PDF 32000-1:2008, 9.7.5.2. */
    private const EASTERN = [
        'F4' => ['STSong-Light', 'UniGB-UTF16-H', 'GB1', 2], 'F5' => ['HeiseiKakuGo-W5', 'UniJIS-UTF16-H', 'Japan1', 2], 'F6' => ['HYGoThic-Medium', 'UniKS-UTF16-H', 'Korea1', 1],
    ];

    /** The signs that join the letters of a syllable, for which some versions of PHP end a letter. */
    private const JOINING = '(?<=[\x{094d}\x{09cd}\x{0a4d}\x{0acd}\x{0b4d}\x{0bcd}\x{0c4d}\x{0ccd}\x{0d4d}\x{0dca}\x{17d2}\x{1039}\x{200d}])';

    /** @var list<string> */
    private array $pages = [];

    /** @var array<string, true> The fonts that the text needs besides Helvetica. */
    private array $fonts = [];

    /** @var array<string, list<array{int, string}>> For the fonts of Script, the glyphs in use with the letters that they stand for. */
    private array $codes = [];

    /** @var array{size: int, box: string, letters: array<int, array{int, int}>}|null */
    private static ?array $own = null;

    private string $page = '';

    private int $y = self::HEIGHT - self::MARGIN;

    public function row(string $left, string $right = '', int $size = 10, bool $isBold = false): self
    {
        $room = ($right === '' ? self::WIDTH - 2 * self::MARGIN : 340) * 1000 / $size;
        $lines = [];
        foreach (explode("\n", $left) as $paragraph) {
            $isRight = Direction::isRight($paragraph);
            $lines = [...$lines, ...array_map(fn (string $line): array => [$line, $isRight], $this->wrap($paragraph, $room))];
        }
        foreach ($lines as $place => [$line, $isRight]) {
            if ($this->y < self::MARGIN) {
                $this->pages[] = $this->page;
                [$this->page, $this->y] = ['', self::HEIGHT - self::MARGIN];
            }
            $this->write($line, self::MARGIN, $size, $isBold, $isRight);
            if ($place === 0 && $right !== '') {
                $this->write($right, (int) (self::WIDTH - self::MARGIN - $this->width($right) * $size / 1000), $size, $isBold, Direction::isRight($right));
            }
            $this->y -= (int) ($size * 1.6);
        }

        return $this;
    }

    public function space(int $points = 14): self
    {
        $this->y -= $points;

        return $this;
    }

    public function answer(string $name): Answer
    {
        $pages = [...$this->pages, $this->page];
        ksort($this->fonts);
        $fonts = [];
        $named = '';
        foreach (array_keys($this->fonts) as $font) {
            $first = 3 + count($fonts);
            $named .= "/{$font} {$first} 0 R ";
            $fonts = [...$fonts, ...$this->font($font, $first)];
        }
        $start = 3 + count($fonts);
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Count '.count($pages).' /Kids ['.implode(' ', array_map(fn (int $page): string => ($start + 2 * $page).' 0 R', array_keys($pages))).'] >>',
            ...$fonts,
        ];
        foreach ($pages as $place => $content) {
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.self::WIDTH.' '.self::HEIGHT."] /Resources << /Font << {$named}>> >> /Contents ".($start + 1 + 2 * $place).' 0 R >>';
            $objects[] = '<< /Length '.strlen($content)." >>\nstream\n{$content}\nendstream";
        }
        $file = "%PDF-1.4\n";
        $table = "0000000000 65535 f \n";
        foreach ($objects as $place => $object) {
            $table .= sprintf("%010d 00000 n \n", strlen($file));
            $file .= ($place + 1)." 0 obj\n{$object}\nendobj\n";
        }
        $count = count($objects) + 1;
        $file .= "xref\n0 {$count}\n{$table}trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n".strlen($file)."\n%%EOF\n";

        return new Answer(200, $file, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.preg_replace('/[^A-Za-z0-9_-]+/', '-', $name).'.pdf"', 'Cache-Control' => 'no-store']);
    }

    /** @return non-empty-list<string> */
    private function wrap(string $text, float $room): array
    {
        $lines = [''];
        // Chinese and Japanese have no spaces, so a line may end after each of their letters.
        foreach (preg_split('/(?<= )|(?=[\x{3040}-\x{30ff}\x{3400}-\x{9fff}])/u', $text) ?: [$text] as $word) {
            $last = count($lines) - 1;
            if ($lines[$last] !== '' && $this->width($lines[$last].rtrim($word)) > $room) {
                $lines[++$last] = '';
            }
            // A word can be longer than a line, and Thai, Lao, Khmer and Burmese have no spaces. A mark stays with its letter, and so does a sign
            // that stands before it or joins two letters.
            preg_match_all('/[\x{0e40}-\x{0e44}\x{0ec0}-\x{0ec4}]?(?:\X'.self::JOINING.')*\X/u', $word, $letters);
            foreach ($letters[0] as $letter) {
                if ($this->width($lines[$last].$letter) > $room && $letter !== ' ') {
                    $lines[++$last] = '';
                }
                $lines[$last] .= $letter;
            }
        }

        return array_values(array_map(rtrim(...), $lines));
    }

    /**
     * The parts of a text that share a font and a direction.
     *
     * @return list<array{string, string, int}> Each font with its part and the level that Direction gives it.
     */
    private function parts(string $text, bool $isRight = false): array
    {
        $letters = mb_str_split(mb_scrub($text, 'UTF-8'));
        $levels = $isRight || Direction::hasRight($text) ? Direction::levels($letters, $isRight) : [];
        $han = match (true) {
            preg_match('/[\x{3040}-\x{30ff}]/u', $text) === 1 => 'F5',
            preg_match('/[\x{1100}-\x{11ff}\x{ac00}-\x{d7af}]/u', $text) === 1 => 'F6',
            default => 'F4',
        };
        $parts = [];
        foreach ($letters as $place => $letter) {
            if ($letter === "\u{200e}" || $letter === "\u{200f}") { // These only say which way the text goes.
                continue;
            }
            $code = mb_ord($letter);
            $last = count($parts) - 1;
            $font = match (true) {
                self::isWestern($letter) => 'F1',
                Script::isMark($letter) && $last >= 0 && Script::isFont($parts[$last][0]) => $parts[$last][0],
                isset(self::own()['letters'][$code]) => 'F3',
                $code >= 0x2E80 && $code <= 0x9FFF, $code >= 0xAC00 && $code <= 0xD7AF, $code >= 0x1100 && $code <= 0x11FF, $code >= 0xF900 && $code <= 0xFAFF, $code >= 0xFF00 && $code <= 0xFFEF => $han,
                default => Script::of($letter) ?? 'F1',
            };
            $level = $levels[$place] ?? 0;
            $letter = $font === 'F1' && ! self::isWestern($letter) ? '?' : $letter;
            if ($last >= 0 && $parts[$last][0] === $font && $parts[$last][2] === $level) {
                $parts[$last][1] .= $letter;
            } else {
                $parts[] = [$font, $letter, $level];
            }
        }

        return $parts;
    }

    private static function isWestern(string $letter): bool
    {
        return mb_ord($letter) < 128 || mb_convert_encoding(mb_convert_encoding($letter, 'Windows-1252', 'UTF-8'), 'UTF-8', 'Windows-1252') === $letter;
    }

    /** @return array{size: int, box: string, letters: array<int, array{int, int}>} What tools/build-pdf-letters.py made. */
    private static function own(): array
    {
        if (self::$own === null) {
            /** @var array{size: int, box: string, letters: array<int, array{int, int}>} $read */
            $read = require __DIR__.'/letters.php';
            self::$own = $read;
        }

        return self::$own;
    }

    /** @return list<string> The objects of a font, the first of which is the font itself. */
    private function font(string $name, int $first): array
    {
        if ($name === 'F1' || $name === 'F2') {
            return ['<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica'.($name === 'F2' ? '-Bold' : '').' /Encoding /WinAnsiEncoding >>'];
        }
        if (isset(self::EASTERN[$name])) {
            [$font, $encoding, $order, $supplement] = self::EASTERN[$name];

            return [
                "<< /Type /Font /Subtype /Type0 /BaseFont /{$font} /Encoding /{$encoding} /DescendantFonts [".($first + 1).' 0 R] >>',
                "<< /Type /Font /Subtype /CIDFontType0 /BaseFont /{$font} /CIDSystemInfo << /Registry (Adobe) /Ordering ({$order}) /Supplement {$supplement} >> /DW 1000 /FontDescriptor ".($first + 2).' 0 R >>',
                "<< /Type /FontDescriptor /FontName /{$font} /Flags 4 /FontBBox [-200 -300 1100 1000] /ItalicAngle 0 /Ascent 880 /Descent -120 /CapHeight 880 /StemV 90 >>",
            ];
        }
        $widths = $names = $map = '';
        $lines = [];
        if ($name === 'F3') {
            ['size' => $size, 'box' => $box, 'letters' => $letters] = self::own();
            foreach ($letters as $code => [$glyph, $width]) {
                $widths .= "{$glyph} [{$width}] ";
                $lines[] = sprintf('<%04X> <%04X>', $glyph, $code);
            }
            [$called, $path] = ['StripeFakeSans', 'letters.font'];
        } else {
            $script = Script::from($name);
            ['size' => $size, 'box' => $box, 'widths' => $all] = $script->font;
            $map = "\0\0";
            foreach ($this->codes[$name] ?? [] as $code => [$glyph, $said]) {
                $map .= pack('n', $glyph);
                $widths .= ($code + 1)." [{$all[$glyph]}] ";
                $lines[] = sprintf('<%04X> <%s>', $code + 1, strtoupper(bin2hex(mb_convert_encoding($said, 'UTF-16BE', 'UTF-8'))));
            }
            [$called, $path] = ['StripeFake'.ucfirst($script->name), "scripts/{$script->name}.font"];
        }
        foreach (array_chunk($lines, 100) as $some) {
            $names .= count($some)." beginbfchar\n".implode("\n", $some)."\nendbfchar\n";
        }
        $names = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CMapName /StripeFake def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n{$names}endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";
        $file = (string) file_get_contents(__DIR__.'/'.$path);

        return [
            "<< /Type /Font /Subtype /Type0 /BaseFont /{$called} /Encoding /Identity-H /DescendantFonts [".($first + 1).' 0 R] /ToUnicode '.($first + 3).' 0 R >>',
            "<< /Type /Font /Subtype /CIDFontType2 /BaseFont /{$called} /CIDToGIDMap ".($map === '' ? '/Identity' : ($first + 5).' 0 R').' /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /DW 600 /W ['.trim($widths).'] /FontDescriptor '.($first + 2).' 0 R >>',
            "<< /Type /FontDescriptor /FontName /{$called} /Flags 4 /FontBBox [{$box}] /ItalicAngle 0 /Ascent 928 /Descent -236 /CapHeight 729 /StemV 80 /FontFile2 ".($first + 4).' 0 R >>',
            '<< /Length '.strlen($names)." >>\nstream\n{$names}\nendstream",
            '<< /Length '.strlen($file)." /Length1 {$size} /Filter /FlateDecode >>\nstream\n{$file}\nendstream",
            ...$map === '' ? [] : ['<< /Length '.strlen($map)." >>\nstream\n{$map}\nendstream"],
        ];
    }

    private function write(string $text, int $x, int $size, bool $isBold, bool $isRight): void
    {
        $shown = '';
        foreach (Direction::order($this->parts($text, $isRight)) as [$font, $part, $level]) {
            $isTurned = $level % 2 === 1;
            $isOwn = $font !== 'F1';
            $this->fonts[$font === 'F1' && $isBold ? 'F2' : $font] = true;
            $part = $isTurned && ! Script::isFont($font) ? Direction::turn($part) : $part;
            $written = match ($font) {
                'F1' => '('.addcslashes(mb_convert_encoding($part, 'Windows-1252', 'UTF-8'), '\\()').') Tj',
                'F3' => '<'.implode('', array_map(fn (string $letter): string => sprintf('%04X', self::own()['letters'][mb_ord($letter)][0]), mb_str_split($part))).'> Tj',
                'F4', 'F5', 'F6' => '<'.strtoupper(bin2hex(mb_convert_encoding($part, 'UTF-16BE', 'UTF-8'))).'> Tj',
                default => $this->shaped($font, $part, $isTurned, $size),
            };
            // The other fonts have no bold letters, so those get an outline.
            $shown .= '/'.($font === 'F1' && $isBold ? 'F2' : $font)." {$size} Tf ".($isOwn && $isBold ? '2 Tr '.round($size / 40, 2).' w ' : '0 Tr ')."{$written} ";
        }
        $this->page .= "BT {$x} {$this->y} Td {$shown}ET\n";
    }

    /** What draws the letters of a script, each glyph moved from where the one before it ends. */
    private function shaped(string $font, string $text, bool $isTurned, int $size): string
    {
        $script = Script::from($font);
        [$width, $letters] = $script->shape($text, $isTurned);
        $pen = $height = 0;
        $drawn = '';
        foreach ($letters as [$said, $glyphs]) {
            // The widest glyph stands for the letter that was given, so that this is what a reader copies. The others stand for nothing.
            $wide = array_map(fn (array $glyph): int => $script->font['widths'][$glyph[0]], $glyphs);
            $main = $wide === [] ? null : array_search(max($wide), $wide, true);
            foreach ($glyphs as $place => [$glyph, $x, $y]) {
                $code = $this->code($font, $glyph, $place === $main ? $said : '');
                $drawn .= ($y === $height ? '' : round($y * $size / 1000, 3).' Ts ').($x === $pen ? '' : '['.($pen - $x).'] TJ ').sprintf('<%04X> Tj ', $code);
                $height = $y;
                $pen = $x + $script->font['widths'][$glyph];
            }
        }

        $drawn .= ($pen === $width ? '' : '['.($pen - $width).'] TJ ').'0 Ts';

        // Readers that take a gap between two letters for a space find the text itself here. From right to left they would turn it around.
        return $isTurned ? $drawn : '/Span << /ActualText <FEFF'.strtoupper(bin2hex(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8')))."> >> BDC {$drawn} EMC";
    }

    /** The number by which the text names a glyph of a script. One glyph has several when it is a part of several letters. */
    private function code(string $font, int $glyph, string $said): int
    {
        $known = array_search([$glyph, $said], $this->codes[$font] ?? [], true);
        if ($known === false) {
            $this->codes[$font][] = [$glyph, $said];
            $known = count($this->codes[$font]) - 1;
        }

        return $known + 1;
    }

    private function width(string $text): int
    {
        $width = 0;
        foreach ($this->parts($text) as [$font, $part]) {
            if (Script::isFont($font)) {
                $width += Script::from($font)->shape($part, false)[0];

                continue;
            }
            foreach (mb_str_split($part) as $letter) {
                $width += match ($font) {
                    'F1' => self::WIDTHS[$letter] ?? (ctype_upper($letter) ? 700 : 556),
                    'F3' => self::own()['letters'][mb_ord($letter)][1],
                    default => 1000,
                };
            }
        }

        return $width;
    }
}
