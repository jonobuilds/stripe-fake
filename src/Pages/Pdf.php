<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\Server\Answer;

/**
 * A plain document of rows, each with a text on the left and perhaps one on the right. It has the fonts that every reader brings along,
 * so it writes the letters of Western European languages only.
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

    /** @var list<string> */
    private array $pages = [];

    private string $page = '';

    private int $y = self::HEIGHT - self::MARGIN;

    public function row(string $left, string $right = '', int $size = 10, bool $isBold = false): self
    {
        $lines = explode("\n", wordwrap($left, (int) (($right === '' ? 1000 : 700) / $size), "\n", true));
        foreach ($lines as $place => $line) {
            if ($this->y < self::MARGIN) {
                $this->pages[] = $this->page;
                [$this->page, $this->y] = ['', self::HEIGHT - self::MARGIN];
            }
            $this->write($line, self::MARGIN, $size, $isBold);
            if ($place === 0 && $right !== '') {
                $this->write($right, (int) (self::WIDTH - self::MARGIN - self::width($right) * $size / 1000), $size, $isBold);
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
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Count '.count($pages).' /Kids ['.implode(' ', array_map(fn (int $page): string => (5 + 2 * $page).' 0 R', array_keys($pages))).'] >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];
        foreach ($pages as $place => $content) {
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.self::WIDTH.' '.self::HEIGHT.'] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents '.(6 + 2 * $place).' 0 R >>';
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

    private function write(string $text, int $x, int $size, bool $isBold): void
    {
        $text = addcslashes(mb_convert_encoding($text, 'Windows-1252', 'UTF-8'), '\\()');
        $this->page .= 'BT /F'.($isBold ? 2 : 1)." {$size} Tf {$x} {$this->y} Td ({$text}) Tj ET\n";
    }

    private static function width(string $text): int
    {
        return array_sum(array_map(fn (string $letter): int => self::WIDTHS[$letter] ?? (ctype_upper($letter) ? 700 : 556), mb_str_split($text)));
    }
}
