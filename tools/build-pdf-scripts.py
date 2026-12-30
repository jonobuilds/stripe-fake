"""Makes src/Pages/scripts/*.font and *.php, with which the PDFs of the local server write Arabic, Hebrew, Hindi and Thai.

In these scripts a letter changes with its neighbours, and marks go above and below it. PHP has nothing that knows how without an extension, so
this asks HarfBuzz for every letter, every pair of letters that joins, and every group of marks, and writes down what comes out. Script.php puts
the parts together. What cannot be put together from parts is in the table as a whole.

It needs fonttools, uharfbuzz and four fonts:
python tools/build-pdf-scripts.py DejaVuSans.ttf NotoSansArabic-Regular.ttf NotoSansDevanagari-Regular.ttf NotoSansThai-Regular.ttf [corpus.json]

With a list of texts by language it also says how many words come out as HarfBuzz writes them.
"""
import collections
import io
import json
import pathlib
import re
import sys
import zlib

import uharfbuzz as hb
from fontTools import subset
from fontTools.ttLib import TTFont

ZWJ = '\u200d'
VIRAMA = '\u094d'
NUKTA = '\u093c'
REPH = 'र' + VIRAMA


def together(letter, tail):
    """The text of a letter with marks. A joiner stays last, and the sign of an r that comes before the letter is written before it."""
    if tail.startswith(REPH):
        return REPH + letter + tail[2:]
    return letter[:-1] + tail + ZWJ if letter.endswith(ZWJ) else letter + tail


class Script:
    def __init__(self, name, path, tag, is_rtl, letters, tails):
        self.name, self.path, self.tag, self.is_rtl = name, path, tag, is_rtl
        self.font = hb.Font(hb.Face(hb.Blob.from_file_path(path)))
        self.scale = 1000 / self.font.face.upem
        self.known = TTFont(path).getBestCmap()
        self.memory = {}
        self.tails = [tail for tail in tails if all(ord(one) in self.known for one in tail)]
        self.letters = [letter for letter in letters if all(ord(one) in self.known or one == ZWJ for one in letter)]
        self.exceptions = {}

    def shape(self, text):
        """The glyphs with where they stand, and how wide all of it is."""
        if text in self.memory:
            return self.memory[text]
        buffer = hb.Buffer()
        buffer.add_str(text)
        buffer.direction, buffer.script, buffer.language = 'rtl' if self.is_rtl else 'ltr', self.tag, 'hi' if self.tag == 'Deva' else 'und'
        buffer.flags = hb.BufferFlags.REMOVE_DEFAULT_IGNORABLES | hb.BufferFlags.DO_NOT_INSERT_DOTTED_CIRCLE
        # Without the finest spacing and the optional forms, a letter looks the same next to every other one.
        hb.shape(self.font, buffer, {'kern': False, 'dist': False, 'psts': False, 'calt': False})
        pen, glyphs = 0, []
        for info, place in zip(buffer.glyph_infos, buffer.glyph_positions):
            glyphs.append((info.codepoint, round((pen + place.x_offset) * self.scale), round(place.y_offset * self.scale)))
            pen += place.x_advance
        self.memory[text] = (glyphs, round(pen * self.scale))
        return self.memory[text]

    @staticmethod
    def rest(whole, part):
        """The glyphs that a mark adds to a letter, or None when the letter changes with it."""
        left = collections.Counter(glyph for glyph, _, _ in whole)
        left.subtract(collections.Counter(glyph for glyph, _, _ in part))
        if min(left.values(), default=0) < 0:
            return None
        more = []
        for glyph in whole:
            if left[glyph[0]] > 0 and glyph not in part:
                left[glyph[0]] -= 1
                more.append(glyph)
        return more if sum(left.values()) == 0 else None

    def find_classes(self):
        """Marks that always stand at the same distance from each other share an anchor. The first anchor is the end of the letter."""
        placed = {}
        for tail in self.tails:
            added = {letter: self.rest(self.shape(together(letter, tail))[0], self.shape(letter)[0]) or [] for letter in self.letters}
            usual = collections.Counter(tuple(glyph for glyph, _, _ in more) for more in added.values() if more).most_common(1)
            for letter, more in added.items():
                if usual and tuple(glyph for glyph, _, _ in more) == usual[0][0]:
                    for at, (glyph, x, y) in enumerate(more):
                        placed.setdefault((tail, at, glyph), {})[letter] = (x, y)
        self.ends = {letter: (self.shape(letter)[1], 0) for letter in self.letters}
        self.anchors = [self.ends]
        self.parts = {}
        for (tail, at, glyph), places in sorted(placed.items(), key=lambda one: (len(one[0][0]), -len(one[1]))):
            if len(places) < 5:
                continue
            best = None
            for kind, anchor in enumerate(self.anchors):
                gaps = collections.Counter((x - anchor[letter][0], y - anchor[letter][1]) for letter, (x, y) in places.items() if letter in anchor)
                if gaps:
                    gap, _ = gaps.most_common(1)[0]
                    share = sum(count for one, count in gaps.items() if abs(one[0] - gap[0]) < 3 and abs(one[1] - gap[1]) < 3) / sum(gaps.values())
                    if best is None or share > best[0]:
                        best = (share, kind, gap)
            if best[0] < .8 and len(self.anchors) < 9:
                self.anchors.append(dict(places))
                best = (1, len(self.anchors) - 1, (0, 0))
            _, kind, gap = best
            for letter, (x, y) in places.items():
                if kind:
                    self.anchors[kind].setdefault(letter, (x - gap[0], y - gap[1]))
            known = self.parts.setdefault(tail, {}).get(at)
            if known is None or known[0] < len(places):
                self.parts[tail][at] = (len(places), glyph, kind, *gap)
        self.marks = {tail: ([part[1:] for _, part in sorted(parts.items())], self.wide(tail)) for tail, parts in self.parts.items()}

    def wide(self, tail):
        return collections.Counter(self.shape(together(letter, tail))[1] - self.shape(letter)[1] for letter in self.letters).most_common(1)[0][0]

    def put(self, letter, tail):
        """What Script.php makes of a letter with marks."""
        if letter + tail in self.exceptions:
            return self.exceptions[letter + tail]
        if letter not in self.letters:
            return [(-1, 0, 0)], 600  # A question mark.
        glyphs, width = self.shape(letter)
        marks, more = self.marks.get(tail, ([], 0))
        placed = list(glyphs)
        for glyph, kind, x, y in marks:
            anchor = self.anchors[kind].get(letter) or self.anchors[0][letter]
            placed.append((glyph, anchor[0] + x, anchor[1] + y))
        return placed, width + more

    def find_exceptions(self):
        for letter in self.letters:
            if letter.count(VIRAMA) > 1:  # Three in a row are rare. Their marks may stand a little off.
                continue
            for tail in self.tails:
                if tail.startswith(REPH) and not '\u0915' <= letter[0] <= '\u0939':
                    continue
                right = self.shape(together(letter, tail))
                if tail not in self.marks or not same(self.put(letter, tail), right):
                    self.exceptions[letter + tail] = right

    def clusters(self, word):
        """The parts of a word, in the order in which they are read."""
        if self.tag == 'Deva':
            return devanagari(self, word)
        parts = []
        letters = re.findall(r'[\u0600-\u0610\u061b-\u064a\u0660-\u066f\u0671-\u06d5\u06dd-\u06de\u06e5-\u06e6\u06e9\u06ee-\u06ff\u0750-\u077f\u05be\u05c0\u05c3\u05c6-\u05f4\u0e01-\u0e30\u0e32\u0e40-\u0e46\u0e4f-\u0e5b][\u0610-\u061a\u064b-\u065f\u0670\u06d6-\u06dc\u06df-\u06e4\u06e7-\u06e8\u06ea-\u06ed\u05b0-\u05bd\u05bf\u05c1-\u05c2\u05c4-\u05c5\u0e31\u0e33-\u0e3a\u0e47-\u0e4e]*', word)
        at = 0
        joins = False
        while at < len(letters):
            letter, tail = letters[at][0], ''.join(sorted(letters[at][1:])) if self.is_rtl else letters[at][1:]
            if letter + (letters[at + 1][0] if at + 1 < len(letters) else '') in self.letters and self.tag == 'Arab' and tail == '' and at + 1 < len(letters):
                at += 1
                letter, tail = letter + letters[at][0], ''.join(sorted(letters[at][1:]))
            for size in (2, 1):
                if tail[:size] and letter + tail[:size] in self.letters:
                    letter, tail = letter + tail[:size], tail[size:]
                    break
            if self.tag == 'Arab':
                before = joins and ZWJ + letter in self.letters
                following = letters[at + 1][0] if at + 1 < len(letters) else ''
                joins = letter + ZWJ in self.letters and following != '' and ZWJ + following in self.letters
                letter = (ZWJ if before else '') + letter + (ZWJ if joins else '')
            parts.append((letter, tail))
            at += 1
        return parts

    def write(self, word):
        pen, placed = 0, []
        clusters = self.clusters(word)
        for one in reversed(clusters) if self.is_rtl else clusters:
            glyphs, width = one if self.tag == 'Deva' else self.put(*one)
            placed += [(glyph, pen + x, y) for glyph, x, y in glyphs]
            pen += width
        return placed, pen


def same(one, other, room=12):
    if abs(one[1] - other[1]) > room or len(one[0]) != len(other[0]):
        return False
    return all(a[0] == b[0] and abs(a[1] - b[1]) <= room and abs(a[2] - b[2]) <= room for a, b in zip(sorted(one[0]), sorted(other[0])))


CONSONANT = '[\u0915-\u0939]\u093c?'


def joined(script, parts):
    """Consonants in a row: the longest pieces that the font has, all but the last in their half form."""
    pieces, at = [], 0
    while at < len(parts):
        for size in (3, 2, 1):
            text = VIRAMA.join(parts[at:at + size]) + ('' if at + size >= len(parts) else VIRAMA + ZWJ)
            if at + size <= len(parts) and text in script.pieces:
                pieces.append(text)
                at += size
                break
        else:
            return None
    return pieces


def devanagari(script, word):
    done = []
    for syllable in re.findall(f'(?:{CONSONANT}{VIRAMA})*{CONSONANT}(?:{VIRAMA}|[\u093a\u093b\u093e-\u094c\u094e\u094f\u0955-\u0957\u0962\u0963]*)[\u0900-\u0903]*|[\u0900-\u097f][\u0900-\u0903]*', word):
        found = re.match(f'((?:{CONSONANT}{VIRAMA})*{CONSONANT})(.*)$', syllable)
        if found is None and syllable[0] not in script.pieces:
            done.append(([(-1, 0, 0)], 600))  # A question mark.
            continue
        parts, tail = (found[1].split(VIRAMA), found[2]) if found else ([syllable[0]], syllable[1:])
        reph = ''
        if len(parts) > 1 and parts[0] == 'र':
            reph, parts = REPH, parts[1:]
        if tail[:1] == VIRAMA:
            parts, tail = [*parts[:-1], parts[-1] + VIRAMA], tail[1:]
        early = tail[:1] == 'ि'
        if early:
            tail = tail[1:]
        pieces = joined(script, parts) or parts
        whole = pieces[-1] + reph + tail
        glyphs, pen = [], 0
        if early and pieces[-1] in script.early:
            sign, pen = script.early[pieces[-1]]
            reach = script.arms[sign] + sum(script.pieces[piece][1] for piece in pieces[:-1])
            glyphs = [(sign if len(pieces) == 1 else min(script.arms, key=lambda one: abs(script.arms[one] - reach)), 0, 0)]
        for piece in pieces[:-1]:
            shown, width = script.pieces[piece]
            glyphs += [(glyph, pen + x, y) for glyph, x, y in shown]
            pen += width
        if reph + tail == '':
            shown, width = script.pieces[pieces[-1]]
        elif reph + tail in script.marks or whole in script.exceptions:
            shown, width = script.put(pieces[-1], reph + tail)
        else:
            shown, width = script.pieces[pieces[-1]]  # Marks that no word has together are left out.
        done.append((glyphs + [(glyph, pen + x, y) for glyph, x, y in shown], pen + width))
    return done


def prepare_devanagari(script):
    """The shapes of consonants in a row, but only those that are not the half form of one next to the other."""
    single = [one for one in script.letters if re.fullmatch(CONSONANT, one)]
    plain = [one for one in single if len(one) == 1]
    script.pieces = {one: script.shape(one) for one in [*script.letters, *(chr(code) for code in (*range(0x900, 0x904), *range(0x93E, 0x94E), 0x962, 0x963))]}
    half = VIRAMA + ZWJ
    for one in single:
        script.pieces[one + half] = script.shape(one + half)
        script.pieces[one + VIRAMA] = script.shape(one + VIRAMA)
    apart = lambda pieces: (lambda shown: ([(glyph, sum(width for _, width in shown[:at]) + x, y) for at, (glyphs, _) in enumerate(shown) for glyph, x, y in glyphs], sum(width for _, width in shown)))([script.pieces[one] for one in pieces])
    more = []
    for size in (2, 3):
        rows = [[a, b] for a in single for b in single if a != 'र'] if size == 2 else [[a, b, c] for a in plain for b in plain for c in 'रयवनमल' if a != 'र']
        for row in rows:
            for end in ('', half, VIRAMA):
                text = VIRAMA.join(row) + end
                pieces = joined(script, row[:-1] + [row[-1] + VIRAMA] if end == VIRAMA else (row + ['क'] if end else row))
                pieces = pieces[:-1] if end == half and pieces else pieces
                if pieces is None or not same(apart(pieces), script.shape(text)):
                    script.pieces[text] = script.shape(text)
                    more.append(text)
    script.letters += [one for one in more if not one.endswith((VIRAMA, ZWJ)) and one.count(VIRAMA) == 1]
    script.last = [one for one in more if not one.endswith((VIRAMA, ZWJ)) and one.count(VIRAMA) > 1]


def finish_devanagari(script):
    """The sign that stands before its consonants has an arm over them, in many lengths."""
    font = TTFont(script.path)
    script.early, script.arms = {}, {}
    for piece in script.pieces:
        if re.match(CONSONANT, piece) and not piece.endswith((ZWJ, VIRAMA)):
            glyphs, width = script.shape(piece + 'ि')
            script.early[piece] = (glyphs[0][0], width - script.pieces[piece][1])
            script.arms[glyphs[0][0]] = round(font['glyf'][font.getGlyphName(glyphs[0][0])].xMax * script.scale)


def marks_of(first, *others):
    tails = ['']
    for group in (first, *others):
        tails = [tail + one for tail in tails for one in ['', *group]]
    return [tail for tail in dict.fromkeys(tails) if tail]


def scripts(sans, naskh, hindi, thai):
    arabic = [chr(code) for code in range(0x620, 0x6FF) if not (0x64B <= code <= 0x65F or code in (0x670, 0x6DD) or 0x6D6 <= code <= 0x6ED)]
    probe = Script('arabic', naskh, 'Arab', True, arabic, [])
    forms = [*(chr(code) for code in (0x60C, 0x61B, 0x61F))]
    for letter in [*probe.letters, *('ل' + alef for alef in 'اآأإ')]:
        alone = probe.shape(letter)
        forms.append(letter)
        after, before = probe.shape(ZWJ + letter) != alone or letter == 'ـ', probe.shape(letter + ZWJ) != alone or letter == 'ـ'
        forms += [ZWJ + letter] * after + [letter + ZWJ] * before + [ZWJ + letter + ZWJ] * (after and before)
    vowels = [chr(code) for code in range(0x64B, 0x651)] + ['\u0652', '\u0670']
    script = Script('arabic', naskh, 'Arab', True, dict.fromkeys(forms), [*vowels, '\u0651', '\u0653', '\u0654', '\u0655', *(''.join(sorted('\u0651' + one)) for one in vowels)])
    alef = script.shape('ا')
    for tail in ['', *script.tails]:  # A heh that stands alone in a word is not the one that stands alone as a sign.
        glyphs, width = script.shape('اه' + tail)
        script.memory['ه' + tail] = (glyphs[:-1], width - alef[1])
    yield script
    hebrew = [chr(code) for code in (*range(0x5D0, 0x5EB), 0x5BE, 0x5C0, 0x5C3, *range(0x5F0, 0x5F5))]
    points = [one + '\u05bc' for one in hebrew[:27]] + [*('ש' + one for one in ('\u05c1', '\u05c2', '\u05bc\u05c1', '\u05bc\u05c2')), 'וֹ']
    points = [''.join([one[0], *sorted(one[1:])]) for one in points]
    yield Script('hebrew', sans, 'Hebr', True, hebrew + points, [chr(code) for code in (*range(0x5B0, 0x5BC), 0x5BD, 0x5BF)])
    devanagari = [chr(code) for code in (*range(0x904, 0x93A), 0x93D, 0x950, *range(0x960, 0x962), *range(0x964, 0x978))] + [one + NUKTA for one in 'कखगजडढफयनरळ']
    signs, rare = [*'ाीुूृॅेैॉोौ'], [*'ॄॆॊॢॣ']
    tails = [*marks_of([REPH], signs, 'ँंः'), *rare]
    yield Script('devanagari', hindi, 'Deva', False, devanagari, tails)
    letters = [chr(code) for code in (*range(0xE01, 0xE31), 0xE32, 0xE3F, *range(0xE40, 0xE47), *range(0xE4F, 0xE5C))]
    above, tones = [*'ัิีึืฺุู็ํ'], [*'่้๊๋์๎']
    yield Script('thai', thai, 'Thai', False, letters, marks_of(above, tones) + [one + 'ำ' for one in ['', *tones]] + ['ๅ'])


def save(script, folder):
    font = TTFont(script.path)
    order = font.getGlyphOrder()
    pieces = getattr(script, 'pieces', {letter: script.shape(letter) for letter in script.letters})
    used = {glyph for glyphs, _ in [*pieces.values(), *script.exceptions.values()] for glyph, _, _ in glyphs} | {part[0] for parts, _ in script.marks.values() for part in parts}
    early = getattr(script, 'early', {})
    used |= {glyph for glyph, _ in early.values()}
    options = subset.Options(hinting=False, layout_features=[], name_IDs=[], notdef_outline=True, drop_tables=['GDEF', 'GPOS', 'GSUB', 'kern', 'FFTM', 'gasp', 'post', 'OS/2', 'name', 'DSIG', 'fpgm', 'prep', 'cvt ', 'STAT'])
    options.glyph_names = True
    cutter = subset.Subsetter(options)
    cutter.populate(glyphs=[order[glyph] for glyph in used])
    cutter.subset(font)
    new = font.getReverseGlyphMap()
    number = {glyph: new[order[glyph]] for glyph in used}
    advances = [round(font['hmtx'][name][0] * script.scale) for name in font.getGlyphOrder()]
    font['cmap'].tables = []
    buffer = io.BytesIO()
    font.save(buffer)
    (folder / f'{script.name}.font').write_bytes(zlib.compress(buffer.getvalue(), 9))

    quoted = lambda text: "'" + text + "'"
    flat = lambda shown: '[' + ', '.join([str(shown[1]), *(f'{number[glyph]}, {x}, {y}' for glyph, x, y in shown[0])]) + ']'
    lines = lambda items: '\n'.join('    ' + ' '.join(items[at:at + 6]) for at in range(0, len(items), 6))
    anchors = {piece: [anchor.get(piece) for anchor in script.anchors[1:]] for piece in pieces if script.tag != 'Deva' or not piece.endswith(ZWJ)}
    anchored = [f"{quoted(piece)} => [" + ', '.join('null' if one is None else f'[{one[0]}, {one[1]}]' for one in some) + '],' for piece, some in anchors.items() if any(some)]
    box = ' '.join(str(round(getattr(font['head'], side) * script.scale)) for side in ('xMin', 'yMin', 'xMax', 'yMax'))
    (folder / f'{script.name}.php').write_text(f"""<?php

declare(strict_types=1);

// Made by tools/build-pdf-scripts.py. Script.php says what is in it. All lengths are thousandths of the size of the text.
return ['size' => {len(buffer.getvalue())}, 'box' => '{box}', 'widths' => [{', '.join(map(str, advances))}], 'pieces' => [
{lines([f'{quoted(piece)} => {flat(shown)},' for piece, shown in pieces.items()])}
], 'anchors' => [
{lines(anchored)}
], 'marks' => [
{lines([f'{quoted(tail)} => [' + ', '.join([str(width), *(f'{number[glyph]}, {kind}, {x}, {y}' for glyph, kind, x, y in parts)]) + '],' for tail, (parts, width) in script.marks.items()])}
], 'early' => [
{lines([f'{quoted(piece)} => [{number[glyph]}, {width}],' for piece, (glyph, width) in early.items()])}
], 'arms' => [{', '.join(f'{number[glyph]} => {arm}' for glyph, arm in sorted(getattr(script, 'arms', {}).items(), key=lambda one: one[1]))}], 'whole' => [
{lines([f'{quoted(text)} => {flat(shown)},' for text, shown in script.exceptions.items()])}
]];
""")
    print(script.name, f'{len(pieces)} pieces, {len(script.marks)} groups of marks, {len(script.exceptions)} as a whole, {len(zlib.compress(buffer.getvalue(), 9)) // 1024} KB of font')


def compare(script, texts):
    words = collections.Counter(word for text in texts for word in re.findall({'Arab': r'[\u0620-\u06ff]+', 'Hebr': r'[\u05b0-\u05f4]+', 'Deva': r'[\u0900-\u097f]+', 'Thai': r'[\u0e00-\u0e5b]+'}[script.tag], text))
    wrong = [word for word in words if not same(script.write(word), script.shape(word), 30)]
    print(f'  {len(words) - len(wrong)} of {len(words)} words are as HarfBuzz writes them.', ' '.join(wrong[:40]))


if __name__ == '__main__':
    folder = pathlib.Path(__file__).parent.parent / 'src' / 'Pages' / 'scripts'
    folder.mkdir(exist_ok=True)
    corpus = json.loads(pathlib.Path(sys.argv[5]).read_text()) if len(sys.argv) > 5 else {}
    languages = {'arabic': ['ar', 'fa', 'ur'], 'hebrew': ['he'], 'devanagari': ['hi', 'mr', 'ne'], 'thai': ['th']}
    for script in scripts(*sys.argv[1:5]):
        if script.tag == 'Deva':
            prepare_devanagari(script)
            script.letters += script.last
        script.find_classes()
        script.find_exceptions()
        if script.tag == 'Deva':
            finish_devanagari(script)
        save(script, folder)
        compare(script, [text for language in languages[script.name] for text in corpus.get(language, [])])
