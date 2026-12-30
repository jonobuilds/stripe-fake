<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Pages\Direction;
use JonoBuilds\StripeFake\Pages\Pdf;
use JonoBuilds\StripeFake\Pages\Script;

/** What stands on a line from left to right. */
function lineOf(string $text): string
{
    $letters = mb_str_split($text);
    $parts = array_map(fn (string $letter, int $level): array => ['F1', $letter, $level], $letters, Direction::levels($letters, Direction::isRight($text)));

    return implode('', array_map(fn (array $part): string => $part[2] % 2 === 1 ? Direction::turn($part[1]) : $part[1], Direction::order($parts)));
}

it('puts text from right to left in its order', function (string $text, string $line) {
    expect(lineOf($text))->toBe($line);
})->with([
    'only from left to right' => ['Invoice 42 (paid)', 'Invoice 42 (paid)'],
    'Hebrew with a number and brackets' => ['אבג 42 (דה)', '(הד) 42 גבא'],
    'Hebrew within English' => ['Paid by אבג דהו, London', 'Paid by והד גבא, London'],
    'English within Hebrew' => ['אבג INV-0042 דהו', 'והד INV-0042 גבא'],
    'an amount after Hebrew' => ['אבג ₪12.50', '₪12.50 גבא'],
    'an amount after Arabic' => ['بكم 12.50 USD', 'USD 12.50 مكب'],
]);

it('joins the letters of Arabic', function () {
    $arabic = Script::from('F7');
    $glyphs = fn (string $text): array => array_map(fn (array $letter): array => array_column($letter[1], 0), $arabic->shape($text, true)[1]);

    // The first letter of a word, one within it, the last and one that stands alone look different.
    expect(array_unique(array_map(json_encode(...), [...$glyphs('ععع'), ...$glyphs('ع')])))->toHaveCount(4)
        // The two letters of لا are one shape, and nothing joins after an alef.
        ->and($arabic->shape('لا', true)[1])->toHaveCount(1)
        ->and($glyphs('اع')[0])->toBe($glyphs('ع')[0])
        // This sign between two letters keeps them apart.
        ->and($glyphs("ع\u{200c}ع"))->toBe([...$glyphs('ع'), ...$glyphs('ع')]);
});

it('puts the marks and joined letters of Hindi, Hebrew and Thai where HarfBuzz does', function (string $font, string $text, int $width, int $glyphs) {
    [$wide, $letters] = Script::from($font)->shape($text, $font === 'F8');

    expect($wide)->toBe($width)->and(array_merge(...array_column($letters, 1)))->toHaveCount($glyphs);
})->with([
    'the hook of an r' => ['F9', 'पूर्वी', 1383, 4],
    'the sign before its letter' => ['F9', 'केल्विन', 2638, 6],
    'a letter that Unicode has twice' => ['F9', "\u{958}", Script::from('F9')->shape("\u{915}\u{93c}", false)[0], 1],
]);

it('writes invoices in Arabic, Hebrew, Hindi and Thai', function (string $text, string $font) {
    $file = (new Pdf)->row($text, $text, 10, true)->row(str_repeat($text, 30))->answer('invoice')->body;

    preg_match_all('/^(\d{10}) 00000 n $/m', $file, $places);
    foreach ($places[1] as $number => $place) {
        expect(substr($file, (int) $place, 10))->toStartWith(($number + 1).' 0 obj');
    }
    expect($file)->toContain("/BaseFont /{$font} ")->toContain('/CIDToGIDMap ')->not->toContain('(?');
})->with([
    'Arabic' => ['فاتورة مدفوعة', 'StripeFakeArabic'], 'Hebrew' => ['חשבונית', 'StripeFakeHebrew'],
    'Hindi' => ['हिन्दी में चालान', 'StripeFakeDevanagari'], 'Thai' => ['ใบแจ้งหนี้น้ำผึ้ง', 'StripeFakeThai'],
]);

it('writes a question mark for letters of other alphabets', function () {
    expect((new Pdf)->row('বা')->answer('invoice')->body)->toContain('(??)');
});
