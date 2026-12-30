"""Makes src/Pages/letters.font and letters.php, with which the PDFs of the local server write letters beyond Western Europe.

It needs fonttools and the font DejaVu Sans: python tools/build-pdf-letters.py /usr/share/fonts/truetype/dejavu/DejaVuSans.ttf
The font stays compressed, because the packed program has no zlib. Its licence asks for another name after a change.
"""
import io
import pathlib
import sys
import zlib

from fontTools import subset
from fontTools.ttLib import TTFont

# Alphabets that are written from left to right, one letter after another.
RANGES = [(0x20, 0x7E), (0xA0, 0x24F), (0x259, 0x259), (0x2B0, 0x2FF), (0x300, 0x36F), (0x370, 0x3FF), (0x400, 0x52F), (0x531, 0x58A), (0x10A0, 0x10FF),
          (0x1E00, 0x1EFF), (0x1F00, 0x1FFF), (0x2010, 0x2027), (0x2030, 0x205E), (0x2070, 0x209C), (0x20A0, 0x20BF), (0x2100, 0x214F), (0x2190, 0x2199), (0x2200, 0x2265)]

font = TTFont(sys.argv[1])
known = font.getBestCmap()
codes = [code for first, last in RANGES for code in range(first, last + 1) if code in known]
options = subset.Options(hinting=False, layout_features=[], name_IDs=[], notdef_outline=True, drop_tables=['GDEF', 'GPOS', 'GSUB', 'kern', 'FFTM', 'gasp', 'post', 'OS/2', 'name', 'DSIG', 'fpgm', 'prep', 'cvt '])
cutter = subset.Subsetter(options)
cutter.populate(unicodes=codes)
cutter.subset(font)
buffer = io.BytesIO()
font.save(buffer)

glyphs = font.getReverseGlyphMap()
cmap = font.getBestCmap()
scale = 1000 / font['head'].unitsPerEm
letters = {code: (glyphs[cmap[code]], round(font['hmtx'][cmap[code]][0] * scale)) for code in codes}
pages = pathlib.Path(__file__).parent.parent / 'src' / 'Pages'
(pages / 'letters.font').write_bytes(zlib.compress(buffer.getvalue(), 9))
box = [round(getattr(font['head'], side) * scale) for side in ('xMin', 'yMin', 'xMax', 'yMax')]
lines = '\n'.join('    ' + ' '.join(f'{code} => [{glyph}, {width}],' for code, (glyph, width) in list(letters.items())[start:start + 12]) for start in range(0, len(letters), 12))
(pages / 'letters.php').write_text(f"""<?php

declare(strict_types=1);

// Made by tools/build-pdf-letters.py from DejaVu Sans. The number of each letter in letters.font, and its width in thousandths of the size.
return ['size' => {len(buffer.getvalue())}, 'box' => '{' '.join(map(str, box))}', 'letters' => [
{lines}
]];
""")
