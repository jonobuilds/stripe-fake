"""Makes the tables and fonts in src/Pages/scripts for the alphabets that Shaper.php writes, from Bengali to Tibetan.

Shaper.php does what the rules in a font say, so this takes the rules out of each font and writes them down as PHP. The kind and place of each
letter in a syllable, which the rules build on, come from the source code of HarfBuzz. tools/build-pdf-scripts.py makes the other scripts.

It needs fonttools, uharfbuzz, a C++ compiler, the source code of HarfBuzz and the Noto fonts (fonts-noto-core of Debian):
python tools/build-pdf-syllables.py harfbuzz/src /usr/share/fonts/truetype/noto [texts.json]

With texts.json it also writes down how HarfBuzz writes many syllables, with which Shaper.php can be compared.
"""
import collections
import io
import json
import pathlib
import re
import subprocess
import sys
import tempfile
import unicodedata
import zlib

import uharfbuzz as hb
from fontTools import subset
from fontTools.ttLib import TTFont

VIRAMAS = {'bengali': 0x9CD, 'gurmukhi': 0xA4D, 'gujarati': 0xACD, 'odia': 0xB4D, 'tamil': 0xBCD, 'telugu': 0xC4D, 'kannada': 0xCCD, 'malayalam': 0xD4D}

# Name: font, tag of the script, its letters, and the tag by which the font calls it.
SCRIPTS = {
    'bengali': ('NotoSansBengali', 'Beng', 0x980, 0x9FF, 'bng2'), 'gurmukhi': ('NotoSansGurmukhi', 'Guru', 0xA00, 0xA7F, 'gur2'), 'gujarati': ('NotoSansGujarati', 'Gujr', 0xA80, 0xAFF, 'gjr2'),
    'odia': ('NotoSansOriya', 'Orya', 0xB00, 0xB7F, 'ory2'), 'tamil': ('NotoSansTamil', 'Taml', 0xB80, 0xBFF, 'tml2'), 'telugu': ('NotoSansTelugu', 'Telu', 0xC00, 0xC7F, 'tel2'),
    'kannada': ('NotoSansKannada', 'Knda', 0xC80, 0xCFF, 'knd2'), 'malayalam': ('NotoSansMalayalam', 'Mlym', 0xD00, 0xD7F, 'mlm2'), 'sinhala': ('NotoSansSinhala', 'Sinh', 0xD80, 0xDFF, 'sinh'),
    'khmer': ('NotoSansKhmer', 'Khmr', 0x1780, 0x17FF, 'khmr'), 'lao': ('NotoSansLao', 'Laoo', 0xE80, 0xEFF, 'lao '), 'myanmar': ('NotoSansMyanmar', 'Mymr', 0x1000, 0x109F, 'mym2'),
    'ethiopic': ('NotoSansEthiopic', 'Ethi', 0x1200, 0x139F, 'ethi'), 'tibetan': ('NotoSerifTibetan', 'Tibt', 0xF00, 0xFFF, 'tibt'), 'thaana': ('NotoSansThaana', 'Thaa', 0x780, 0x7BF, 'thaa'),
}

# One sign for each kind of letter that HarfBuzz knows. Shaper.php has the same ones.
INDIC = {0: 'X', 1: 'C', 2: 'V', 3: 'N', 4: 'H', 5: 'n', 6: 'j', 7: 'M', 8: 's', 9: 'A', 10: 'P', 11: 'P', 12: 'r', 13: 'm', 14: 'p', 15: 'R', 16: 'c', 17: 'S', 18: 't', 57: 'z',
         20: 'a', 21: 'b', 22: 'e', 23: 'o', 25: 'k', 26: 'g', 27: 'y', 32: 'T', 35: 'h', 36: 'q', 37: 'W', 38: 'Y', 39: 'w', 40: 'v', 41: 'L'}
UNIVERSAL = {0: 'X', 1: 'C', 5: 'P', 11: 'u', 22: 'e', 31: 'k', 32: 'l', 33: 'a', 34: 'b', 35: 'o', 37: 's', 39: 'S', 46: 'f', 53: 'H'}


def grammar(rules, whole):
    """A pattern for a syllable from rules that build on each other, where a name in braces is another rule."""
    for name, rule in reversed(rules):
        whole = whole.replace('{' + name + '}', '(?:' + rule + ')')
    return whole.replace(' ', '')


GRAMMARS = {
    # hb-ot-shaper-indic-machine.rl
    'indic': grammar([
        ('z', '[jn]'), ('n', '(?:n?r)?(?:NN?)?'), ('cn', '[CR]j?{n}'), ('matras', '{z}*(?:M|[sz]?m)N?H?'), ('tail', '(?:{z}?[sz][sz]?n?)?A*'),
        ('halant', '{z}?H(?:jN?)?'), ('rest', '(?:{halant}{cn})*c?(?:Hn|{matras}+|(?:{halant})?){tail}'),
    ], '[pt]?{cn}{rest}|(?:RH|p)?V{n}(?:{rest}|j)|(?:[pt]?P){n}{rest}|SN?{tail}|(?:RH|p)?{n}{rest}'),
    # hb-ot-shaper-khmer-machine.rl
    'khmer': grammar([
        ('cn', '[CRV](?:[jn]?k)?'), ('g', '(?:[jn]*g)*'), ('tail', '{g}e?{g}b?{g}(?:[jn]?a)?{g}o?{g}(?:H[CRV])?y*'), ('rest', 'k?(?:H{cn})*(?:{tail}|H)'),
    ], '(?:{cn}|P){rest}|{rest}'),
    # hb-ot-shaper-myanmar-machine.rl
    'myanmar': grammar([
        ('medials', 'Y?T?q?(?:(?:Wh?L?|hL?|L)T?)?'), ('vowels', '(?:ev?)*a*b*A*(?:NT?)?'), ('more', 'oh?L?T*a*A*(?:NT?)?'), ('tones', '[sz]|wA*N?T?'),
        ('tail', '(?:H[CRV]v?)*(?:T*{medials}{vowels}{more}*{tones}*[jn]?|H)'),
    ], '(?:RTH|t)?[CRVP]v?(?:H[CRV]v?)*(?:H(?![CRV])|T*{medials}{vowels}{more}*{tones}*[jn]?)|z|(?:RTH)?v?{tail}'),
    # hb-ot-shaper-use-machine.rl, for the kinds of letters that Sinhala and Tibetan have. A joiner can stand anywhere.
    'universal': re.sub(r'\[\w+\]|\w', r'(?:\g<0>j*)', grammar([('vowels', 'e*a*b*o*|H'), ('tail', 'k*l*(?:(?:HC|u)k*l*)*{vowels}H?s*S*f*')], '[CPX]?{tail}n?')),
    # A letter with its marks
    'plain': '.N*',
}
KINDS = {'sinhala': 'universal', 'tibetan': 'universal', 'khmer': 'khmer', 'myanmar': 'myanmar', 'lao': 'plain', 'ethiopic': 'plain', 'thaana': 'plain'}

# The features of each way to write, in the steps in which Shaper.php follows them.
LATE = {'rlig', 'calt', 'clig', 'rclt'}
FEATURES = {
    'indic': {'ccmp', 'locl', 'nukt', 'akhn', 'rphf', 'rkrf', 'pref', 'blwf', 'abvf', 'half', 'pstf', 'vatu', 'cjct', 'init', 'pres', 'abvs', 'blws', 'psts', 'haln', *LATE},
    'khmer': {'ccmp', 'locl', 'pref', 'blwf', 'abvf', 'pstf', 'cfar', 'pres', 'abvs', 'blws', 'psts', *LATE},
    'myanmar': {'ccmp', 'locl', 'rphf', 'pref', 'blwf', 'pstf', 'pres', 'abvs', 'blws', 'psts', 'liga', *LATE},
    'universal': {'ccmp', 'locl', 'nukt', 'akhn', 'rphf', 'pref', 'rkrf', 'abvf', 'blwf', 'half', 'pstf', 'vatu', 'cjct', 'abvs', 'blws', 'haln', 'pres', 'psts', 'liga', *LATE},
    'plain': {'ccmp', 'locl', 'liga', *LATE},
}
PLACING = {'abvm', 'blwm', 'mark', 'mkmk', 'dist', 'curs'}  # Without kerning, which only makes the text a little finer.

# Letters that HarfBuzz takes apart or leaves whole against what Unicode says.
APART = {0x17BE: '\u17c1\u17be', 0x17BF: '\u17c1\u17bf', 0x17C0: '\u17c1\u17c0', 0x17C4: '\u17c1\u17c4', 0x17C5: '\u17c1\u17c5'}
WHOLE = {0x9DC, 0x9DD, 0xB94}
# hb-unicode.hh, where it differs from Unicode
ORDER = {84: 4, 91: 5, 103: 3, 130: 132, 132: 131}


def kinds_of_harfbuzz(source):
    with tempfile.TemporaryDirectory() as folder:
        code = pathlib.Path(folder) / 'kinds.cc'
        code.write_text('#include "hb.hh"\n#include "hb-ot-shaper-indic-table.cc"\n#include "hb-ot-shaper-use-table.hh"\n#include <stdio.h>\n'
                        'int main () { for (unsigned u = 0; u < 0x3000; u++) printf ("%u %u %u\\n", hb_indic_get_categories (u) & 255, hb_indic_get_categories (u) >> 8, hb_use_get_category (u)); }')
        subprocess.run(['c++', '-w', '-DHB_NO_MT', f'-I{source}', '-o', f'{folder}/kinds', str(code)], check=True)
        return [tuple(map(int, line.split())) for line in subprocess.run([f'{folder}/kinds'], capture_output=True, text=True, check=True).stdout.splitlines()]


class Rules:
    """The lookups of a font in one form each, with the numbers of the glyphs and sets of glyphs that they share."""

    def __init__(self, font):
        self.font, self.number, self.sets = font, font.getReverseGlyphMap(), {}
        self.classes = font['GDEF'].table.GlyphClassDef.classDefs if 'GDEF' in font and font['GDEF'].table.GlyphClassDef else {}

    def set(self, glyphs):
        return self.sets.setdefault(tuple(sorted(self.number[glyph] for glyph in glyphs)), len(self.sets))

    def skipped(self, lookup):
        """The glyphs that a lookup does not see."""
        flag, gdef = lookup.LookupFlag, self.font['GDEF'].table if 'GDEF' in self.font else None
        out = {glyph for glyph, kind in self.classes.items() if (kind == 1 and flag & 2) or (kind == 2 and flag & 4) or (kind == 3 and flag & 8)}
        marks = {glyph for glyph, kind in self.classes.items() if kind == 3}
        if flag & 16:
            out |= marks - set(gdef.MarkGlyphSetsDef.Coverage[lookup.MarkFilteringSet].glyphs)
        elif flag >> 8:
            out |= {glyph for glyph in marks if gdef.MarkAttachClassDef.classDefs.get(glyph, 0) != flag >> 8}
        return self.set(out) if out else None

    def lookups(self, table):
        done = []
        for lookup in table.LookupList.Lookup if table.LookupList else []:
            parts = [getattr(part, 'ExtSubTable', part) for part in lookup.SubTable]
            kind = parts[0].LookupType if parts else 0
            name = ('S' if table is self.changes else 'P') + str(kind)
            done.append([name, self.skipped(lookup), getattr(self, name)(parts)])
        return done

    def S1(self, parts):
        return {self.number[one]: self.number[other] for part in reversed(parts) for one, other in part.mapping.items()}

    def S2(self, parts):
        return {self.number[one]: [self.number[other] for other in others] for part in reversed(parts) for one, others in part.mapping.items()}

    def S3(self, parts):  # Forms to choose from, which nothing asks for.
        return {}

    def S4(self, parts):
        done = collections.defaultdict(list)
        for part in parts:
            for first, some in part.ligatures.items():
                done[self.number[first]] += [[self.number[one.LigGlyph], *(self.number[glyph] for glyph in one.Component)] for one in some]
        return dict(done)

    def context(self, parts, chained, word):
        done = []
        every = set(self.font.getGlyphOrder())
        records = lambda rule: [[one.SequenceIndex, one.LookupListIndex] for one in getattr(rule, word + 'LookupRecord')]
        chain = 'Chain' if chained else ''
        kind = 'Sub' if word == 'Subst' else 'Pos'
        for part in parts:
            if part.Format == 3:
                inputs = part.InputCoverage if chained else part.Coverage
                done.append([[self.set(one.glyphs) for one in (part.BacktrackCoverage if chained else [])], [self.set(one.glyphs) for one in inputs], [self.set(one.glyphs) for one in (part.LookAheadCoverage if chained else [])], records(part)])
            elif part.Format == 1:
                for first, rules in zip(part.Coverage.glyphs, getattr(part, f'{chain}{kind}RuleSet')):
                    for rule in getattr(rules, f'{chain}{kind}Rule') if rules else []:
                        done.append([[self.set([one]) for one in (rule.Backtrack if chained else [])], [self.set([one]) for one in [first, *rule.Input]], [self.set([one]) for one in (rule.LookAhead if chained else [])], records(rule)])
            else:
                def of(definition):
                    classes = collections.defaultdict(set)
                    for glyph, number in (definition.classDefs if definition else {}).items():
                        classes[number].add(glyph)
                    classes[0] = every - set().union(*(some for number, some in classes.items() if number))
                    return lambda number: self.set(classes.get(number, set()))
                back, middle, ahead = (of(part.BacktrackClassDef), of(part.InputClassDef), of(part.LookAheadClassDef)) if chained else (None, of(part.ClassDef), None)
                definition = part.InputClassDef if chained else part.ClassDef
                for number, rules in enumerate(getattr(part, f'{chain}{kind}ClassSet')):
                    first = [glyph for glyph in part.Coverage.glyphs if definition.classDefs.get(glyph, 0) == number]
                    for rule in getattr(rules, f'{chain}{kind}ClassRule') if rules and first else []:
                        done.append([[back(one) for one in (rule.Backtrack if chained else [])], [self.set(first), *(middle(one) for one in (rule.Input if chained else rule.Class))], [ahead(one) for one in (rule.LookAhead if chained else [])], records(rule)])
        return done

    def S5(self, parts):
        return self.context(parts, False, 'Subst')

    def S6(self, parts):
        return self.context(parts, True, 'Subst')

    def P7(self, parts):
        return self.context(parts, False, 'Pos')

    def P8(self, parts):
        return self.context(parts, True, 'Pos')

    @staticmethod
    def move(value):
        return [getattr(value, name, 0) or 0 for name in ('XPlacement', 'YPlacement', 'XAdvance')] if value else [0, 0, 0]

    def P1(self, parts):
        return {self.number[glyph]: self.move(part.Value if part.Format == 1 else part.Value[at]) for part in reversed(parts) for at, glyph in enumerate(part.Coverage.glyphs)}

    def P2(self, parts):
        """For each pair how the first and the second move. A second that moves too is not the first of the next pair."""
        done = []
        for part in parts:
            if part.Format == 1:
                pairs = {self.number[first]: {self.number[one.SecondGlyph]: [self.move(one.Value1), self.move(one.Value2) if part.ValueFormat2 else []] for one in some.PairValueRecord} for first, some in zip(part.Coverage.glyphs, part.PairSet)}
                done.append([pairs, {}, {}, []])
            else:
                firsts = {self.number[glyph]: part.ClassDef1.classDefs.get(glyph, 0) for glyph in part.Coverage.glyphs}
                seconds = {self.number[glyph]: number for glyph, number in part.ClassDef2.classDefs.items()}
                values = {}
                for a, row in enumerate(part.Class1Record):
                    for b, one in enumerate(row.Class2Record):
                        pair = [self.move(one.Value1), self.move(one.Value2) if part.ValueFormat2 else []]
                        if any(pair[0]) or any(pair[1]):
                            values.setdefault(a, {})[b] = pair
                done.append([{}, firsts, seconds, values])
        return done

    @staticmethod
    def at(anchor):
        return [anchor.XCoordinate, anchor.YCoordinate] if anchor else None

    def P3(self, parts):
        return {self.number[glyph]: [self.at(one.EntryAnchor), self.at(one.ExitAnchor)] for part in reversed(parts) for glyph, one in zip(part.Coverage.glyphs, part.EntryExitRecord)}

    def marks(self, parts, base, records, anchors):
        done = []
        for part in parts:
            marks = {self.number[glyph]: [one.Class, *self.at(one.MarkAnchor)] for glyph, one in zip(part.Mark1Coverage.glyphs if base == 'Mark2' else part.MarkCoverage.glyphs, (part.Mark1Array if base == 'Mark2' else part.MarkArray).MarkRecord)}
            bases = {}
            for glyph, one in zip(getattr(part, f'{base}Coverage').glyphs, getattr(getattr(part, f'{base}Array'), records)):
                rows = one.ComponentRecord if base == 'Ligature' else [one]
                bases[self.number[glyph]] = [[self.at(anchor) for anchor in getattr(row, anchors)] for row in rows]
            done.append([marks, bases])
        return done

    def P4(self, parts):
        return self.marks(parts, 'Base', 'BaseRecord', 'BaseAnchor')

    def P5(self, parts):
        return self.marks(parts, 'Ligature', 'LigatureAttach', 'LigatureAnchor')

    def P6(self, parts):
        return self.marks(parts, 'Mark2', 'Mark2Record', 'Mark2Anchor')

    def features(self, table, tag, wanted):
        if table is None:
            return {}
        scripts = {one.ScriptTag: one.Script for one in table.ScriptList.ScriptRecord}
        script = scripts.get(tag) or scripts['DFLT']
        system = next((one.LangSys for one in script.LangSysRecord if one.LangSysTag == 'MAL '), script.DefaultLangSys)  # What a text in Malayalam gets.
        done = collections.defaultdict(set)
        for number in system.FeatureIndex:
            feature = table.FeatureList.FeatureRecord[number]
            if feature.FeatureTag in wanted:
                done[feature.FeatureTag] |= set(feature.Feature.LookupListIndex)
        return {feature: sorted(some) for feature, some in done.items() if some}


def apart(code, known):
    """The letters that take the place of one, or nothing."""
    if code in APART:
        return APART[code]
    text = unicodedata.normalize('NFD', chr(code))
    if text == chr(code) or code in WHOLE or any(ord(one) not in known for one in text):
        return None
    return text if unicodedata.category(text[0]).startswith('M') or code not in known else None


def together(code, known):
    """Two letters that HarfBuzz makes into one, or nothing."""
    text = unicodedata.normalize('NFD', chr(code))
    return text if len(text) == 2 and code in known and code not in WHOLE and not unicodedata.category(text[0]).startswith('M') else None


def would_change(lookups, numbers, glyphs, is_alone):
    """Whether one of the lookups changes just these glyphs."""
    for number in numbers:
        kind, _, rules = lookups[number]
        if kind == 'S4' and any(rule[1:] == glyphs[1:] for rule in rules.get(glyphs[0], [])):
            return True
        if kind in ('S5', 'S6') and any(len(rule[1]) == len(glyphs) and not (is_alone and (rule[0] or rule[2])) and all(glyph in rule[1][at] for at, glyph in enumerate(glyphs)) for rule in rules):
            return True
    return False


def written(value):
    """A value as PHP writes it."""
    if value is None:
        return 'null'
    if isinstance(value, bool):
        return 'true' if value else 'false'
    if isinstance(value, str):
        return "'" + value.replace('\\', '\\\\').replace("'", "\\'") + "'"
    if isinstance(value, dict):
        return '[' + ', '.join(f'{written(key)} => {written(one)}' for key, one in value.items()) + ']'
    if isinstance(value, (list, tuple)):
        return '[' + ', '.join(written(one) for one in value) + ']'
    return str(value)


def build(name, kinds, fonts, folder):
    file, tag, first, last, called = SCRIPTS[name]
    way = KINDS.get(name, 'indic')
    path = next(pathlib.Path(fonts).rglob(f'{file}-Regular.ttf'))
    font = TTFont(path)
    assert font['head'].unitsPerEm == 1000
    codes = [code for code in (*range(first, last + 1), 0x200C, 0x200D) if code in font.getBestCmap()]
    options = subset.Options(hinting=False, layout_features=[*FEATURES[way], *PLACING], layout_scripts=[called, 'DFLT'], name_IDs=[], notdef_outline=True, drop_tables=['kern', 'FFTM', 'gasp', 'post', 'OS/2', 'name', 'DSIG', 'fpgm', 'prep', 'cvt ', 'STAT', 'BASE'])
    cutter = subset.Subsetter(options)
    cutter.populate(unicodes=codes)
    cutter.subset(font)
    rules = Rules(font)
    known = font.getBestCmap()
    rules.changes = font['GSUB'].table if 'GSUB' in font else None
    changes = rules.lookups(rules.changes) if rules.changes else []
    places = rules.lookups(font['GPOS'].table)
    steps = rules.features(rules.changes, called, FEATURES[way])
    placing = sorted({number for some in rules.features(font['GPOS'].table, called, PLACING).values() for number in some})

    glyph = lambda code: rules.number[known[code]]
    sets = [set(some) for some in rules.sets]
    seen = [[kind, skipped, [[[sets[one] for one in part] for part in rule[:3]] + [rule[3]] for rule in some] if kind in ('S5', 'S6') else some] for kind, skipped, some in changes]
    virama = VIRAMAS.get(name)
    letters = {}
    for code in codes:
        indic, place, universal = kinds[code]
        kind = UNIVERSAL[universal] if way == 'universal' and code < 0x2000 else INDIC[indic]
        if way == 'plain':
            kind = 'N' if unicodedata.category(chr(code)).startswith('M') or code > 0x2000 else 'C'
        if way == 'indic' and place == 4:
            pairs = [[glyph(virama), glyph(code)], [glyph(code), glyph(virama)]]
            changed = lambda *some: any(would_change(seen, steps.get(one, []), pair, name != 'malayalam') for one in some for pair in pairs)
            place = 8 if changed('blwf', 'vatu') else 11 if changed('pstf', 'pref') else 4
        letters[chr(code)] = [glyph(code), kind, place]
    hooks = early = []
    if virama:
        consonants = [code for code in codes if letters[chr(code)][1] in 'CR']
        hooks = [text for code in consonants if letters[chr(code)][1] == 'R' for text in (chr(code) + chr(virama), chr(code) + chr(virama) + '\u200d')
                 if all(ord(one) in known for one in text) and would_change(seen, steps.get('rphf', []), [glyph(ord(one)) for one in text], name != 'malayalam')]
        early = [chr(virama) + chr(code) for code in consonants if would_change(seen, steps.get('pref', []), [glyph(virama), glyph(code)], name != 'malayalam')]
    marks = rules.set([one for one, kind in rules.classes.items() if kind == 3 and one in rules.number])
    order = {chr(code): ORDER.get(unicodedata.combining(chr(code)), unicodedata.combining(chr(code))) for code in codes if unicodedata.combining(chr(code))}
    swaps = {chr(code): text for code in range(first, last + 1) if (text := apart(code, known))} | {text: chr(code) for code in range(first, last + 1) if (text := together(code, known))}

    advances = [font['hmtx'][one][0] for one in font.getGlyphOrder()]
    box = ' '.join(str(getattr(font['head'], side)) for side in ('xMin', 'yMin', 'xMax', 'yMax'))
    for table in ('GSUB', 'GPOS', 'GDEF'):
        if table in font:
            del font[table]
    font['cmap'].tables = []
    buffer = io.BytesIO()
    font.save(buffer)
    (folder / f'{name}.font').write_bytes(zlib.compress(buffer.getvalue(), 9))
    lines = lambda items: '[\n' + ''.join(f'    {one},\n' for one in items) + ']'
    text = f"""<?php

declare(strict_types=1);

// Made by tools/build-pdf-syllables.py. Shaper.php says what is in it. All lengths are thousandths of the size of the text.
return ['size' => {len(buffer.getvalue())}, 'box' => '{box}', 'way' => '{way}', 'syllable' => {written('/(*NOTEMPTY)' + GRAMMARS[way] + '|./s')}, 'widths' => {written(advances)}, 'letters' => [
{chr(10).join('    ' + ' '.join(f'{written(letter)} => {written(some)},' for letter, some in list(letters.items())[at:at + 10]) for at in range(0, len(letters), 10))}
], 'swaps' => {written(swaps)}, 'order' => {written(order)}, 'hooks' => {written(hooks)}, 'early' => {written(early)}, 'marks' => {marks}, 'sets' => {lines(written(list(some)) for some in rules.sets)}, 'features' => {written(steps)}, 'changes' => {lines(written(one) for one in changes)}, 'placing' => {written(placing)}, 'places' => {lines(written(one) for one in places)}];
"""
    (folder / f'{name}.php').write_text(text)
    print(name, len(letters), 'letters,', len(advances), 'glyphs,', len(text) // 1024, 'KB of rules,', (folder / f'{name}.font').stat().st_size // 1024, 'KB of font')

    return path, tag, font.getReverseGlyphMap()


def answers(name, path, tag, texts):
    """How HarfBuzz writes some texts: the width, then the place of each glyph with its name in the font."""
    font = hb.Font(hb.Face(hb.Blob.from_file_path(str(path))))
    done = {}
    for text in texts:
        buffer = hb.Buffer()
        buffer.add_str(text)
        buffer.guess_segment_properties()
        buffer.script = tag
        if tag == 'Mlym':
            buffer.language = 'ml'
        buffer.flags = hb.BufferFlags.REMOVE_DEFAULT_IGNORABLES | hb.BufferFlags.DO_NOT_INSERT_DOTTED_CIRCLE
        hb.shape(font, buffer, {'kern': False})
        pen, glyphs = 0, []
        for info, place in zip(buffer.glyph_infos, buffer.glyph_positions):
            glyphs.append([font.glyph_to_string(info.codepoint), pen + place.x_offset, place.y_offset])
            pen += place.x_advance
        done[text] = [pen, glyphs]
    return done


if __name__ == '__main__':
    folder = pathlib.Path(__file__).parent.parent / 'src' / 'Pages' / 'scripts'
    kinds = kinds_of_harfbuzz(sys.argv[1])
    texts = json.loads(pathlib.Path(sys.argv[3]).read_text()) if len(sys.argv) > 3 else {}
    right = {}
    for name in SCRIPTS:
        path, tag, numbers = build(name, kinds, sys.argv[2], folder)
        if name in texts:
            right[name] = {'numbers': numbers, 'texts': answers(name, path, tag, texts[name])}
    if texts:
        pathlib.Path(sys.argv[3]).with_suffix('.answers.json').write_text(json.dumps(right, ensure_ascii=False))
