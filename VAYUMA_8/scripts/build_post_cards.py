#!/usr/bin/env python3
"""VAYUMA community seed — generated card art library (2026-12-12).

Renders premium feed cards for every crop (using the CC0 hedgerow icons) and
every circle topic, so the 50k-post feed carries thousands of distinct visuals
instead of a handful of repeated photos. Photos (Pexels etc.) stay the top
layer for ~1/3 of posts; cards give every crop its own visual identity.

Usage: node scripts/rasterize_crop_icons.js && python3 scripts/build_post_cards.py
Output: vayuma/assets/images/community_seed/card-*.jpg + cards_manifest.json
"""
import hashlib
import json
import os
import sys

from PIL import Image, ImageDraw, ImageFilter, ImageFont

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
ICONS = os.path.join(ROOT, 'storage', 'corpus', 'icons_png')
CROPS_DIR = os.path.join(ROOT, 'storage', 'corpus', '_raw', 'hedgerow-garden_hedgerow-data', 'crops')
OUT_DIR = os.path.join(ROOT, 'vayuma', 'assets', 'images', 'community_seed')
FONT_B = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf'
FONT_R = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf'

W, H = 800, 600

# VAYUMA-aligned deep palettes: (bg top, bg bottom, accent glow, text)
PALETTES = [
    ((11, 43, 32), (16, 185, 129), (52, 211, 153), (243, 246, 244)),    # emerald
    ((43, 29, 11), (180, 120, 20), (251, 191, 36), (250, 244, 230)),    # gold earth
    ((10, 18, 32), (30, 58, 95), (96, 165, 250), (232, 240, 250)),      # midnight
    ((32, 16, 42), (109, 40, 217), (167, 139, 250), (244, 238, 252)),   # plum
    ((42, 18, 11), (170, 60, 20), (251, 146, 60), (252, 240, 230)),     # clay
    ((18, 36, 15), (77, 124, 15), (132, 204, 22), (240, 246, 228)),     # forest
    ((10, 34, 38), (13, 148, 136), (45, 212, 191), (230, 248, 246)),    # teal
    ((38, 16, 15), (170, 30, 60), (251, 113, 133), (252, 236, 240)),    # rose earth
]

CIRCLES = {
    'maize': 'Maize', 'legumes': 'Legumes', 'potatoes': 'Roots & Tubers',
    'vegetables': 'Vegetables', 'fruits': 'Fruits', 'cash-crops': 'Cash Crops',
    'dairy': 'Dairy', 'livestock': 'Livestock', 'poultry': 'Poultry',
    'fish-bees': 'Fish & Bees', 'pests': 'Pest Watch', 'soil': 'Soil Health',
    'irrigation': 'Water & Irrigation', 'market': 'Market & Money', 'weather': 'Weather',
}

# Hero topics (photo pools) that deserve their own card identity even when the
# hedgerow set has no matching crop file. Icon aliases reuse CC0 crop icons.
HERO_TOPICS = {
    'maize': ('Maize', 'sweet-corn'), 'grain': ('Grain & Cereals', 'sweet-corn'),
    'tea': ('Tea', None), 'coffee': ('Coffee', None), 'dairy': ('Dairy', None),
    'poultry': ('Poultry', None), 'kale': ('Sukuma & Greens', 'kale'),
    'onion': ('Onion', 'onion'), 'avocado': ('Avocado', None), 'mango': ('Mango', None),
    'banana': ('Banana', None), 'beans': ('Beans', 'bush-bean'),
    'roots': ('Roots & Tubers', 'sweet-potato'), 'irrigation': ('Water & Irrigation', None),
    'compost': ('Soil & Compost', None), 'market': ('Market & Money', None),
    'weather': ('Weather', None), 'bees': ('Beekeeping', None), 'fish': ('Fish Farming', None),
}


def font(path, size):
    try:
        return ImageFont.truetype(path, size)
    except Exception:  # noqa: BLE001
        return ImageFont.load_default()


def gradient_bg(pal):
    top, bottom, glow, text = pal
    base = Image.new('RGB', (W, H))
    d = ImageDraw.Draw(base)
    for y in range(H):
        t = y / H
        row = tuple(int(top[i] + (bottom[i] - top[i]) * (t * 0.85 + 0.15 * ((y % 3) / 3))) for i in range(3))
        d.line([(0, y), (W, y)], fill=row)
    # soft glow blob
    gl = Image.new('RGBA', (W, H), (0, 0, 0, 0))
    gd = ImageDraw.Draw(gl)
    gd.ellipse([W * 0.55, -H * 0.35, W * 1.35, H * 0.55], fill=glow + (60,))
    gd.ellipse([-W * 0.35, H * 0.55, W * 0.35, H * 1.35], fill=glow + (36,))
    gl = gl.filter(ImageFilter.GaussianBlur(70))
    base = Image.alpha_composite(base.convert('RGBA'), gl)
    # dot texture
    tex = Image.new('RGBA', (W, H), (0, 0, 0, 0))
    td = ImageDraw.Draw(tex)
    for y in range(24, H, 26):
        for x in range(24, W, 26):
            td.ellipse([x, y, x + 2, y + 2], fill=text + (14,))
    base = Image.alpha_composite(base, tex)
    return base, text, glow


def draw_wordmark(d, text_rgb):
    f = font(FONT_B, 17)
    label = 'VAYUMA TRIX  ·  FIELD NOTES'
    d.text((40, H - 52), label, font=f, fill=text_rgb + (150,))


def crop_card(crop_id, name, icon, variant):
    pal = PALETTES[(int(hashlib.sha1(crop_id.encode()).hexdigest(), 16) + variant) % len(PALETTES)]
    img, text_rgb, glow = gradient_bg(pal)
    d = ImageDraw.Draw(img)
    layout = variant % 3
    f_big = font(FONT_B, 52 if layout == 0 else 44)
    f_sub = font(FONT_R, 21)
    if icon is not None:
        ic = icon.copy()
        if layout == 0:
            ic = ic.resize((330, 330), Image.LANCZOS)
            img.alpha_composite(ic, ((W - 330) // 2, 86))
        elif layout == 1:
            ic = ic.resize((300, 300), Image.LANCZOS)
            img.alpha_composite(ic, (W - 356, 150))
        else:
            ic = ic.resize((300, 300), Image.LANCZOS)
            img.alpha_composite(ic, (56, 150))
    # accent bar
    d.rounded_rectangle([40, H - 118, 150, H - 110], 8, fill=glow + (230,))
    if layout == 0:
        d.text((W / 2, 452), name, font=f_big, fill=text_rgb + (255,), anchor='mm')
        d.text((W / 2, 502), 'Growing notes for Kenyan farms', font=f_sub, fill=text_rgb + (185,), anchor='mm')
    elif layout == 1:
        d.text((56, 220), name, font=f_big, fill=text_rgb + (255,))
        d.text((56, 286), 'Growing notes for', font=f_sub, fill=text_rgb + (185,))
        d.text((56, 316), 'Kenyan farms', font=f_sub, fill=text_rgb + (185,))
    else:
        d.text((400, 230), name, font=f_big, fill=text_rgb + (255,))
        d.text((400, 296), 'Growing notes for Kenyan farms', font=f_sub, fill=text_rgb + (185,))
    draw_wordmark(d, text_rgb)
    return img


TOPIC_GLYPHS = {
    'weather': 'sun', 'market': 'bars', 'soil': 'layers', 'pests': 'leaf',
    'irrigation': 'drop', 'dairy': 'arc', 'poultry': 'feather', 'fish-bees': 'waves',
    'maize': 'stalk', 'legumes': 'pod', 'potatoes': 'root', 'vegetables': 'leaf',
    'fruits': 'circle', 'cash-crops': 'sun', 'livestock': 'arc',
}


def draw_glyph(d, kind, cx, cy, r, glow):
    if kind == 'sun':
        d.ellipse([cx - r, cy - r, cx + r, cy + r], outline=glow + (220,), width=8)
        for i in range(8):
            import math
            a = i * math.pi / 4
            d.line([cx + math.cos(a) * r * 1.25, cy + math.sin(a) * r * 1.25,
                    cx + math.cos(a) * r * 1.6, cy + math.sin(a) * r * 1.6], fill=glow + (220,), width=8)
    elif kind == 'bars':
        for i, hgt in enumerate([0.5, 0.8, 0.62, 1.0]):
            x = cx - r + i * r * 0.55
            d.rounded_rectangle([x, cy + r - r * hgt * 1.8, x + r * 0.34, cy + r], 10, fill=glow + (210,))
    elif kind == 'drop':
        d.ellipse([cx - r * 0.75, cy - r * 0.4, cx + r * 0.75, cy + r], outline=glow + (230,), width=9)
        d.polygon([(cx, cy - r), (cx - r * 0.62, cy - r * 0.1), (cx + r * 0.62, cy - r * 0.1)], fill=glow + (230,))
    elif kind == 'waves':
        for i in range(3):
            y = cy - r * 0.5 + i * r * 0.55
            d.arc([cx - r, y - r * 0.4, cx + r, y + r * 0.4], 200, 340, fill=glow + (230,), width=8)
    elif kind == 'leaf':
        d.polygon([(cx, cy - r), (cx + r * 0.9, cy + r * 0.4), (cx, cy + r), (cx - r * 0.9, cy + r * 0.4)],
                  outline=glow + (230,), width=8)
        d.line([cx, cy - r * 0.8, cx, cy + r * 0.85], fill=glow + (230,), width=6)
    else:  # arc / stalk / pod / root / circle / feather / layers
        d.ellipse([cx - r, cy - r, cx + r, cy + r], outline=glow + (220,), width=9)
        d.arc([cx - r * 0.55, cy - r * 0.55, cx + r * 0.55, cy + r * 0.55], 140, 380, fill=glow + (220,), width=8)


def topic_card(circle, label, variant):
    pal = PALETTES[(int(hashlib.sha1((circle + str(variant)).encode()).hexdigest(), 16)) % len(PALETTES)]
    img, text_rgb, glow = gradient_bg(pal)
    d = ImageDraw.Draw(img)
    draw_glyph(d, TOPIC_GLYPHS.get(circle, 'arc'), W // 2, 250, 110, glow)
    f_big = font(FONT_B, 48)
    f_sub = font(FONT_R, 21)
    d.text((W / 2, 430), label, font=f_big, fill=text_rgb + (255,), anchor='mm')
    d.text((W / 2, 480), 'VAYUMA community knowledge', font=f_sub, fill=text_rgb + (185,), anchor='mm')
    draw_wordmark(d, text_rgb)
    return img


def crop_name_of(crop_id):
    # names.en from the hedgerow YAML without a YAML dep: tiny regex parse.
    path = os.path.join(CROPS_DIR, crop_id + '.yaml')
    if not os.path.isfile(path):
        return crop_id.replace('-', ' ').title()
    with open(path, encoding='utf-8') as fh:
        text = fh.read()
    import re
    m = re.search(r'\n\s+en:\s*(.+)', text)
    return (m.group(1).strip() if m else crop_id.replace('-', ' ').title())


def main():
    os.makedirs(OUT_DIR, exist_ok=True)
    manifest = {}
    icons = {}
    if os.path.isdir(ICONS):
        for fn in os.listdir(ICONS):
            if fn.endswith('.png'):
                icons[fn[:-4]] = Image.open(os.path.join(ICONS, fn)).convert('RGBA')
    crops = sorted(fn[:-5] for fn in os.listdir(CROPS_DIR) if fn.endswith('.yaml')) if os.path.isdir(CROPS_DIR) else []
    made = 0
    for crop_id in crops:
        name = crop_name_of(crop_id)
        icon = icons.get(crop_id) or icons.get(crop_id.replace('-', ' '))
        for variant in range(3):
            out = f'card-{crop_id}-{variant + 1}.jpg'
            img = crop_card(crop_id, name, icon, variant)
            img.convert('RGB').save(os.path.join(OUT_DIR, out), 'JPEG', quality=78, optimize=True)
            manifest[out] = {'kind': 'card', 'topic': 'crop:' + crop_id, 'crop': crop_id}
            made += 1
    for circle, label in CIRCLES.items():
        for variant in range(4):
            out = f'card-topic-{circle}-{variant + 1}.jpg'
            topic_card(circle, label, variant).convert('RGB').save(
                os.path.join(OUT_DIR, out), 'JPEG', quality=78, optimize=True)
            manifest[out] = {'kind': 'card', 'topic': 'circle:' + circle, 'crop': None}
            made += 1
    for topic, (label, alias) in HERO_TOPICS.items():
        icon = icons.get(alias) if alias else None
        for variant in range(3):
            out = f'card-hero-{topic}-{variant + 1}.jpg'
            img = crop_card('hero-' + topic, label, icon, variant)
            img.convert('RGB').save(os.path.join(OUT_DIR, out), 'JPEG', quality=78, optimize=True)
            manifest[out] = {'kind': 'card', 'topic': 'hero:' + topic, 'crop': None}
            made += 1
    with open(os.path.join(OUT_DIR, 'cards_manifest.json'), 'w') as fh:
        json.dump(manifest, fh, indent=1, sort_keys=True)
    print(json.dumps({'cards': made, 'crops': len(crops), 'icons': len(icons)}))


if __name__ == '__main__':
    main()
