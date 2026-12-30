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

it('joins and moves the letters of a syllable as HarfBuzz does', function (string $font, string $text, int $width, string $places) {
    [$wide, $syllables] = Script::from($font)->shape($text, $font === 'F25');
    $glyphs = array_map(fn (array $glyph): array => [$glyph[1], $glyph[2]], array_merge(...array_column($syllables, 1)));
    sort($glyphs);

    expect($wide)->toBe($width)->and(implode(' ', array_map(fn (array $glyph): string => implode(',', $glyph), $glyphs)))->toBe($places);
})->with([ // What tools/build-pdf-syllables.py writes down for these words.
    ['F11', 'চালান', 2434, '0,0 567,0 833,0 1564,0 1830,0'],
    ['F11', 'শ্রীমঙ্গল', 3037, '0,0 692,0 958,0 1580,0 2306,0'],
    ['F11', 'কর্তৃপক্ষ', 3149, '0,0 807,0 1357,0 1406,0 1514,0 2230,0'],
    ['F12', 'ਭੁਗਤਾਨ', 2752, '0,0 566,0 577,0 1327,0 1869,0 2104,0'],
    ['F12', 'ਪ੍ਰਾਪਤੀ', 2222, '0,0 593,0 593,0 828,0 1421,0 1963,0'],
    ['F13', 'ચુકવણી', 2834, '0,0 660,0 660,0 1171,0 1748,0 2569,0'],
    ['F13', 'શ્રી', 985, '0,0 720,0'],
    ['F13', 'વર્ષનું', 1701, '0,0 577,0 1155,0 1155,0 1701,0 1701,0'],
    ['F14', 'ପ୍ରାପ୍ତି', 1717, '0,0 233,0 741,0 942,0 971,0'],
    ['F14', 'ବର୍ଷ', 1459, '0,0 718,0 1000,0'],
    ['F15', 'விலைப்பட்டியல்', 8501, '0,0 1044,0 1306,0 2466,0 3479,0 4257,0 5035,0 5728,0 6525,0 7488,0'],
    ['F15', 'கொடுக்கப்பட்டது', 9064, '0,0 901,0 1726,0 2366,0 3381,0 4206,0 5031,0 5809,0 6587,0 7280,0 7973,0'],
    ['F15', 'ஸ்ரீ', 1514, '0,0'],
    ['F16', 'చెల్లింపు', 2990, '0,0 760,0 1417,0 1485,0 1992,0'],
    ['F16', 'స్త్రీ', 702, '0,0 701,0'],
    ['F17', 'ಪಾವತಿ', 2651, '0,0 792,0 1241,0 2035,0'],
    ['F17', 'ವರ್ಷ', 2162, '0,0 794,0 1595,0'],
    ['F17', 'ಸ್ತ್ರೀ', 1218, '0,0 705,0 810,0'],
    ['F18', 'ഇൻവോയ്സ്', 6363, '0,0 986,0 2048,0 2643,0 3601,0 4105,0 5140,0 5140,0 6363,0'],
    ['F18', 'ക്ഷേത്രം', 3990, '0,0 595,0 2291,0 2523,0 3537,0'],
    ['F18', 'പ്രാർത്ഥന', 4936, '0,0 205,0 1101,0 1605,0 2341,0 4025,0'],
    ['F19', "ශ්\u{200d}රී", 917, '0,0 917,0'],
    ['F19', 'ගෙවීම', 3200, '0,0 631,0 1538,0 2350,0'],
    ['F19', 'වර්ෂය', 3116, '0,0 812,0 1514,0 2304,0'],
    ['F20', 'វិក្កយបត្រ', 3472, '0,0 326,0 392,40 960,-26 962,0 1915,0 2550,0 2837,0'],
    ['F20', 'ស្ត្រី', 1215, '0,0 287,0 1183,-29 1229,-26'],
    ['F20', 'បានបង់ប្រាក់', 4674, '0,0 923,0 1558,0 2193,0 2782,30 2828,0 3115,0 4038,0 4651,-29'],
    ['F21', 'ໃບເກັບເງິນ', 3667, '0,0 280,0 894,0 1175,0 1779,0 1789,0 2403,0 2684,0 3053,0 3053,0'],
    ['F21', 'ນ້ຳ', 938, '0,0 614,0 614,0'],
    ['F22', 'ငွေတောင်းခံလွှာ', 6718, '0,0 618,0 1268,0 1276,0 1886,0 3010,0 3465,0 4108,0 4115,0 4461,0 5093,0 5137,0 6263,0 6271,0'],
    ['F22', 'အင်္ဂလိပ်', 3538, '0,0 1068,0 1732,0 1736,0 2858,0 2862,0 3502,0'],
    ['F22', 'မြန်မာ', 2606, '0,0 229,0 905,0 1475,0 1518,0 2151,0'],
    ['F23', 'ደረሰኝ', 2294, '0,0 601,0 1137,0 1755,0'],
    ['F24', 'རྫོང་ཁ', 2169, '-57,0 0,0 682,0 1259,0 1469,0'],
    ['F24', 'བརྒྱུད', 1924, '0,0 641,0 1345,0'],
    ['F25', 'އިންވޮއިސް', 3432, '0,0 410,78 1019,0 1107,-10 1552,0 1587,78 2090,0 2382,78 2899,0 2987,-10'],
]);

it('writes alphabets whose letters change with their neighbours', function (string $text, string $font) {
    $file = (new Pdf)->row($text, $text, 10, true)->row(str_repeat($text, 30))->answer('invoice')->body;

    preg_match_all('/^(\d{10}) 00000 n $/m', $file, $places);
    foreach ($places[1] as $number => $place) {
        expect(substr($file, (int) $place, 10))->toStartWith(($number + 1).' 0 obj');
    }
    expect($file)->toContain("/BaseFont /{$font} ")->toContain('/CIDToGIDMap ')->not->toMatch('/\(\?+\) Tj/');
})->with([
    'Arabic' => ['فاتورة مدفوعة', 'StripeFakeArabic'], 'Hebrew' => ['חשבונית', 'StripeFakeHebrew'],
    'Hindi' => ['हिन्दी में चालान', 'StripeFakeDevanagari'], 'Thai' => ['ใบแจ้งหนี้น้ำผึ้ง', 'StripeFakeThai'],
    'Bengali' => ['চালান', 'StripeFakeBengali'], 'Tamil' => ['விலைப்பட்டியல்', 'StripeFakeTamil'], 'Khmer' => ['វិក្កយបត្រ', 'StripeFakeKhmer'], 'Burmese' => ['ငွေတောင်းခံလွှာ', 'StripeFakeMyanmar'],
    'Dhivehi' => ['އިންވޮއިސް', 'StripeFakeThaana'],
]);

it('writes a question mark for letters of other alphabets', function () {
    expect((new Pdf)->row('ᏣᎳ')->answer('invoice')->body)->toContain('(??)');
});
