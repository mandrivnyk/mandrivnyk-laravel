#!/usr/bin/env python3
"""P-349: the brand mark of the storefront, drawn from one set of numbers.

    python3 tools/logo.py [--out public/images]

There is no logo in production worth porting: the only image the theme hands to the social tags is
`wa-data/public/site/themes/supreme/img/logo.png`, measured 2026-10-18 at 150x137 px - below the
200x200 floor under which Facebook ignores a picture, which is the very reason P-349 retargets the
category image away from its 160 px derivative. So the mark is OURS, and this file is its source:
the geometry, the palette and the sizes live here, the files in public/images are its output.

PALETTE, taken from the storefront's own stylesheet (public/css/storefront.css), not invented:
    #265f2c  the accent green of the storefront (table heads, landing figures, the FAQ plus)
    #f2f7f0  its pale green (table head grounds)
    #ffec64  its highlight yellow
    #16401c  one shade under the accent, for a solid field a pale mark can sit on
Contrast is printed by this script, WCAG relative luminance, so the numbers in the card are measured.

GEOMETRY, on a 64x64 grid (scales by division, so the mark is exact at any size): ONE silhouette
with two summits - it reads as two peaks and as the letter M - plus a snow cap on the higher summit
and a sun behind it. One shape, no outline, no gradient: legible at 16 px and at 1200 px.
"""

from __future__ import annotations

import argparse
import glob
import os
import struct
import sys

try:
    from PIL import Image, ImageDraw, ImageFont
except ImportError:  # pragma: no cover - said in words rather than a stack trace
    sys.exit('Pillow is missing: this script runs on the host, where it is installed.')

GREEN = (0x26, 0x5F, 0x2C)
PALE = (0xF2, 0xF7, 0xF0)
SUN = (0xFF, 0xEC, 0x64)
FIELD = (0x16, 0x40, 0x1C)
WHITE = (0xFF, 0xFF, 0xFF)

# The one silhouette: foot, low summit, saddle, high summit, foot.
PEAKS = [(4, 46), (19, 23.5), (28.5, 37), (37, 12.5), (58, 46)]
# The snow is a BAND across the high summit, not a cap over it: a cap drawn in the ground colour
# cuts the summit off and leaves the rounded apex floating (seen on the first render, 2026-10-18).
SNOW = [(34.6, 20), (41.3, 20), (45.1, 26), (32.4, 26)]
SUN_CENTRE, SUN_R = (44.5, 17.0), 7.0  # behind the high summit, emerging on its right
# What is actually drawn inside the 64 grid: left foot, top of the sun, right foot, the base line.
CONTENT = (PEAKS[0][0], SUN_CENTRE[1] - SUN_R, PEAKS[-1][0], PEAKS[-1][1])
GRID = 64.0
SS = 4  # supersampling: drawn four times over, then resampled down


def draw_mark(size: int, *, fill, snow=None, field=None, pad: float = 0.0) -> Image.Image:
    """The mark alone. `field` None leaves the ground transparent; `pad` insets it in grid units.

    `snow` None draws no snow band, which is right wherever the silhouette is ALREADY the pale
    colour: a band of the ground colour across a pale massif reads as a scar, not as snow (seen on
    the second render, 2026-10-18). The band is for the green mark on a light ground.
    """
    big = int(size * SS)
    img = Image.new('RGBA', (big, big), (*field, 255) if field else (0, 0, 0, 0))
    d = ImageDraw.Draw(img)
    k = big / (GRID + 2 * pad)

    def p(point):
        return ((point[0] + pad) * k, (point[1] + pad) * k)

    d.ellipse([*p((SUN_CENTRE[0] - SUN_R, SUN_CENTRE[1] - SUN_R)), *p((SUN_CENTRE[0] + SUN_R, SUN_CENTRE[1] + SUN_R))], fill=(*SUN, 255))
    d.polygon([p(v) for v in PEAKS], fill=(*fill, 255))
    if snow is not None:
        d.polygon([p(v) for v in SNOW], fill=(*snow, 255))

    return img.resize((size, size), Image.LANCZOS)


def mark_content(size: int, **kw) -> Image.Image:
    """The mark cropped to {@see CONTENT}: placing it by the canvas leaves a quarter of empty grid
    under the feet, and the composition then floats above the optical centre (second render)."""
    img = draw_mark(size, **kw)
    k = size / GRID

    return img.crop(tuple(round(v * k) for v in CONTENT))


def letterspaced(d: ImageDraw.ImageDraw, xy, text: str, font, fill, tracking: float) -> float:
    """Draws `text` with `tracking` extra pixels between letters and returns its width."""
    x, y = xy
    for ch in text:
        d.text((x, y), ch, font=font, fill=fill, anchor='ls')
        x += d.textlength(ch, font=font) + tracking

    return x - tracking - xy[0]


def font_at(size: int, bold: bool):
    names = ['/usr/share/fonts/truetype/ubuntu/Ubuntu-%s.ttf' % ('B' if bold else 'R')]
    names += sorted(glob.glob('/usr/share/fonts/truetype/dejavu/DejaVuSans%s.ttf' % ('-Bold' if bold else '')))
    for name in names:
        if os.path.isfile(name):
            return ImageFont.truetype(name, size), name
    sys.exit('no font found for the wordmark')


def social_card(width: int, height: int) -> tuple[Image.Image, str]:
    """1.91:1, the shape `twitter:card = summary_large_image` asks for: mark, wordmark, one line of words."""
    big = (width * SS, height * SS)
    img = Image.new('RGB', big, FIELD)
    d = ImageDraw.Draw(img)

    mark = mark_content(int(height * 0.75) * SS, fill=PALE)
    img.paste(mark, (int(width * 0.085) * SS, (big[1] - mark.size[1]) // 2), mark)

    bold, bold_name = font_at(int(height * 0.125) * SS, True)
    light, _ = font_at(int(height * 0.052) * SS, False)
    x = int(width * 0.45) * SS
    letterspaced(d, (x, int(height * 0.50) * SS), 'MANDRIVNYK', bold, WHITE, int(height * 0.012) * SS)
    letterspaced(d, (x, int(height * 0.60) * SS), 'туристичний прокат у Києві', light, PALE, int(height * 0.004) * SS)

    return img.resize((width, height), Image.LANCZOS), bold_name


SVG = """<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64" role="img" aria-label="Mandrivnyk">
    <title>Mandrivnyk</title>
    <!--
        P-349. One silhouette with two summits (it reads as peaks and as an M), a snow cap and a sun
        behind it. Colours are the storefront's own (public/css/storefront.css): #265f2c accent,
        #ffec64 highlight, #fff snow. Source of the numbers: tools/logo.py.
    -->
    <circle cx="44.5" cy="17" r="7" fill="#ffec64"/>
    <path d="M4 46 L19 23.5 L28.5 37 L37 12.5 L58 46 Z" fill="#265f2c"/>
    <circle cx="19" cy="23.5" r="1.5" fill="#265f2c"/>
    <circle cx="37" cy="12.5" r="1.6" fill="#265f2c"/>
    <path d="M34.6 20 L41.3 20 L45.1 26 L32.4 26 Z" fill="#ffffff"/>
</svg>
"""


def luminance(rgb) -> float:
    def channel(v):
        v /= 255.0

        return v / 12.92 if v <= 0.04045 else ((v + 0.055) / 1.055) ** 2.4

    r, g, b = (channel(v) for v in rgb)

    return 0.2126 * r + 0.7152 * g + 0.0722 * b


def contrast(x, y) -> float:
    a, b = luminance(x), luminance(y)

    return (max(a, b) + 0.05) / (min(a, b) + 0.05)


def png_size(path: str) -> tuple[int, int]:
    with open(path, 'rb') as f:
        head = f.read(32)

    return struct.unpack('>II', head[16:24])


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument('--out', default='public/images')
    args = ap.parse_args()
    os.makedirs(args.out, exist_ok=True)

    written = []

    svg = os.path.join(args.out, 'logo.svg')
    with open(svg, 'w', encoding='utf-8') as f:
        f.write(SVG)
    written.append((svg, 'vector, no font, transparent ground'))

    square = os.path.join(args.out, 'logo.png')
    canvas = Image.new('RGB', (1024, 1024), FIELD)
    mark = mark_content(int(1024 * 0.92), fill=PALE)   # content ~78% of the square: an avatar needs air
    canvas.paste(mark, ((1024 - mark.size[0]) // 2, (1024 - mark.size[1]) // 2), mark)
    canvas.save(square, optimize=True)
    written.append((square, '%dx%d, the square one social networks fall back to' % png_size(square)))

    card = os.path.join(args.out, 'social-card.png')
    image, font_name = social_card(1200, 630)
    image.save(card, optimize=True)
    written.append((card, '%dx%d, 1.91:1, wordmark set in %s' % (*png_size(card), os.path.basename(font_name))))

    for path, what in written:
        print('%-34s %7d bytes  %s' % (path, os.path.getsize(path), what))

    print('\ncontrast, WCAG relative luminance:')
    for label, a, b in [
        ('mark #265f2c on white', GREEN, WHITE),
        ('mark #265f2c on pale #f2f7f0', GREEN, PALE),
        ('pale mark on field #16401c', PALE, FIELD),
        ('white wordmark on field', WHITE, FIELD),
        ('pale subline on field', PALE, FIELD),
        ('sun #ffec64 on field (decoration, not text)', SUN, FIELD),
        ('sun #ffec64 on white (decoration, not text)', SUN, WHITE),
    ]:
        print('  %-44s %5.2f' % (label, contrast(a, b)))

    return 0


if __name__ == '__main__':
    raise SystemExit(main())
