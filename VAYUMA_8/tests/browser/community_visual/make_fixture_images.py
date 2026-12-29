"""Generates ILLUSTRATIVE fixture images for the Community browser harness.
They are labelled as fixtures. They are not field photographs or licensed media."""
import os
from PIL import Image, ImageDraw, ImageFont

HERE = os.path.dirname(os.path.abspath(__file__))
OUT = os.path.join(HERE, 'fixtures')
os.makedirs(OUT, exist_ok=True)


def make(name, top, bottom, label):
    w, h = 1200, 800
    img = Image.new('RGB', (w, h), top)
    draw = ImageDraw.Draw(img)
    for y in range(h):
        t = y / (h - 1)
        c = tuple(int(top[i] * (1 - t) + bottom[i] * t) for i in range(3))
        draw.line([(0, y), (w, y)], fill=c)
    # stylised rows (illustrative only)
    for x in range(80, w, 140):
        draw.rectangle([x, 470, x + 26, 700], fill=(34, 110, 62))
        draw.ellipse([x - 20, 380, x + 46, 480], fill=(16, 185, 129))
    try:
        font = ImageFont.load_default(size=34)
    except TypeError:
        font = ImageFont.load_default()
    draw.rectangle([0, 0, w, 90], fill=(9, 13, 11))
    draw.text((28, 26), label, fill=(245, 158, 11), font=font)
    img.save(os.path.join(OUT, name), 'PNG', optimize=True)


make('fixture-maize-rows.png', (18, 52, 36), (6, 30, 20),
     'FIXTURE - illustrative graphic - not a field photo')
make('fixture-market-stall.png', (24, 40, 30), (10, 22, 16),
     'FIXTURE - illustrative graphic - not a field photo')
print('ok', sorted(os.listdir(OUT)))
