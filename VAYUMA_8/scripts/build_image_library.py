#!/usr/bin/env python3
"""VAYUMA community seed image library builder (2026-12-12).

Takes the free-license web images collected under image-search/ (Pexels,
Wikimedia Commons, Vecteezy free photos only — stock/paywalled sources are
never included), resizes them to a feed-friendly 800px JPEG library under
vayuma/assets/images/community_seed/, dedupes by content hash and writes a
credits.json with source URLs and licences for attribution.

Usage: python3 scripts/build_image_library.py
"""
import hashlib
import json
import os
import sys

from PIL import Image, ImageOps

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
# image_search writes into the workspace root, which is one level above the repo.
SRC_DIR = os.path.join(os.path.dirname(ROOT), 'image-search')
if not os.path.isdir(SRC_DIR):
    SRC_DIR = os.path.join(ROOT, 'image-search')
OUT_DIR = os.path.join(ROOT, 'vayuma', 'assets', 'images', 'community_seed')

PEXELS = 'Pexels License'
COMMONS = 'Wikimedia Commons'
VECTEEZY = 'Vecteezy Free License'

def slug_of(query):
    # image_search names files: query lowercased, spaces -> dashes, cut to 40.
    return query.lower().replace(' ', '-')[:40]


def px(query, n, pid):
    return (f'{slug_of(query)}-{n}.jpg', f'https://www.pexels.com/photo/{pid}', PEXELS)

# Manifest: (out_topic, [(source file in image-search/, source url, licence)])
MANIFEST = [
    ('maize', [
        ('wikimedia-commons-maize-field-farmer-ken-2.jpg',
         'https://commons.wikimedia.org/wiki/File:Maize_farming_in_Kenya.jpg', COMMONS),
    ]),
    ('tomato', [
        px('pexels free photo tomato harvest farm', 1, '41507319-freshly-harvested-tomatoes'),
        px('pexels free photo tomato harvest farm', 3, '33273097-hand-picking-tomatoes'),
        px('pexels free photo tomato harvest farm', 4, '20801524-cherry-tomatoes'),
        px('pexels free photo tomato harvest farm', 5, '32381164-heirloom-tomatoes'),
    ]),
    ('tea', [
        px('pexels free photo tea plantation green field', 1, '32262523-tea-fields-aerial'),
        px('pexels free photo tea plantation green field', 2, '5663388-tea-plantation'),
        px('pexels free photo tea plantation green field', 3, '5672693-tea-hills'),
        px('pexels free photo tea plantation green field', 4, '33718279-tea-terraces'),
        px('pexels free photo tea plantation green field', 5, '11669957-tea-road'),
    ]),
    ('coffee', [
        px('pexels free photo coffee cherries plantation harvest', 1, '7125689-coffee-picking'),
        px('pexels free photo coffee cherries plantation harvest', 2, '13802102-coffee-harvest'),
        px('pexels free photo coffee cherries plantation harvest', 3, '7125453-arabica-berries'),
        px('pexels free photo coffee cherries plantation harvest', 4, '7125691-coffee-farmer'),
        px('pexels free photo coffee cherries plantation harvest', 5, '7125695-coffee-basket'),
    ]),
    ('dairy', [
        px('pexels free photo dairy cow cattle farm grazing', 1, '254178-cow-grazing'),
        px('pexels free photo dairy cow cattle farm grazing', 2, '8637749-dairy-cattle'),
        px('pexels free photo dairy cow cattle farm grazing', 3, '31458840-holstein-pasture'),
        px('pexels free photo dairy cow cattle farm grazing', 4, '18624617-cows-pasture'),
        px('pexels free photo dairy cow cattle farm grazing', 5, '8633332-herd-grazing'),
    ]),
    ('poultry', [
        px('pexels free photo poultry chickens farm village', 1, '4566557-farm-chickens'),
        px('pexels free photo poultry chickens farm village', 2, '4270954-free-range-chicken'),
        px('pexels free photo poultry chickens farm village', 3, '28625922-chickens-pen'),
        px('pexels free photo poultry chickens farm village', 4, '18474428-hen-fence'),
        px('pexels free photo poultry chickens farm village', 5, '2446695-brood-hen'),
    ]),
    ('kale', [
        px('pexels free photo kale sukuma green vegetables garden', 1, '12363206-kale-leaves'),
        px('pexels free photo kale sukuma green vegetables garden', 2, '12363216-kale-tray'),
        px('pexels free photo kale sukuma green vegetables garden', 3, '5755904-kale-purple'),
        px('pexels free photo kale sukuma green vegetables garden', 5, '2280567-green-vegetables'),
    ]),
    ('onion', [
        px('pexels free photo onion harvest farm soil', 2, '13834327-onion-farmer'),
        px('pexels free photo onion harvest farm soil', 5, '13457580-onions-bunch'),
    ]),
    ('avocado', [
        px('pexels free photo avocado tree fruit farm', 1, '37113091-avocado-branch'),
        px('pexels free photo avocado tree fruit farm', 2, '14023214-avocado-tree'),
        px('pexels free photo avocado tree fruit farm', 3, '3687927-avocado-fruits'),
        px('pexels free photo avocado tree fruit farm', 5, '34203032-ripe-avocados'),
    ]),
    ('mango', [
        px('pexels free photo mango fruit tree tropical', 1, '8523870-mango-leaves'),
        px('pexels free photo mango fruit tree tropical', 2, '16977471-green-mango'),
        px('pexels free photo mango fruit tree tropical', 3, '2667738-mangoes-hanging'),
        px('pexels free photo mango fruit tree tropical', 4, '29782357-ripe-mangoes'),
        px('pexels free photo mango fruit tree tropical', 5, '22212145-mango-branch'),
    ]),
    ('banana', [
        px('pexels free photo banana plantation tree bunch', 1, '214158-banana-tree'),
        px('pexels free photo banana plantation tree bunch', 2, '7457038-banana-bunch'),
        px('pexels free photo banana plantation tree bunch', 3, '13192299-banana-cluster'),
        px('pexels free photo banana plantation tree bunch', 4, '28656798-green-bananas'),
        px('pexels free photo banana plantation tree bunch', 5, '2168838-banana-ripe'),
    ]),
    ('beans', [
        px('pexels free photo beans pods green legume plant', 1, '17949473-green-pods'),
        px('pexels free photo beans pods green legume plant', 3, '6181525-seed-pods'),
        px('pexels free photo beans pods green legume plant', 4, '23531561-bean-pods'),
        px('pexels free photo beans pods green legume plant', 5, '18202177-aponogeton-leaves'),
    ]),
    ('roots', [
        px('pexels free photo cassava sweet potato tuber harvest', 1, '9798994-sweet-potato-harvest'),
        ('pexels-free-photo-cassava-sweet-potato-t-2.jpg',
         'https://vecteezy.com/free-photos/sweet-cassava', VECTEEZY),
        px('pexels free photo cassava sweet potato tuber harvest', 3, '9798971-sweet-potato-crates'),
        px('pexels free photo cassava sweet potato tuber harvest', 4, '7543155-cassava-roots'),
        ('pexels-free-photo-cassava-sweet-potato-t-5.jpg',
         'https://www.vecteezy.com/free-photos/cassava-tubers', VECTEEZY),
    ]),
    ('irrigation', [
        px('pexels free photo drip irrigation watering crops field', 2, '40650630-irrigated-field'),
        px('pexels free photo drip irrigation watering crops field', 3, '40650630-sprinkler-field'),
        px('pexels free photo drip irrigation watering crops field', 4, '26903736-irrigation-pivot'),
        px('pexels free photo drip irrigation watering crops field', 5, '17765487-sprinkler-sunset'),
    ]),
    ('compost', [
        px('pexels free photo compost soil hands earthworm', 1, '33534747-soil-earthworm'),
        px('pexels free photo compost soil hands earthworm', 3, '33534747-hand-soil'),
    ]),
    ('market', [
        px('pexels free photo vegetable market stall produce crates', 1, '15279910-pepper-crates'),
        px('pexels free photo vegetable market stall produce crates', 2, '15279907-market-vegetables'),
        px('pexels free photo vegetable market stall produce crates', 3, '14914417-pepper-display'),
        px('pexels free photo vegetable market stall produce crates', 4, '32027597-peppers-market'),
        px('pexels free photo vegetable market stall produce crates', 5, '7267055-red-peppers-box'),
    ]),
    ('weather', [
        px('pexels free photo dramatic sky rain clouds over farmland', 1, '15171911-rain-clouds-field'),
        px('pexels free photo dramatic sky rain clouds over farmland', 2, '38010049-storm-wheat'),
        px('pexels free photo dramatic sky rain clouds over farmland', 3, '17437555-storm-farmland'),
        px('pexels free photo dramatic sky rain clouds over farmland', 4, '15211444-storm-cloud'),
        px('pexels free photo dramatic sky rain clouds over farmland', 5, '37535605-storm-swiss'),
    ]),
    ('bees', [
        px('pexels free photo beehive honey bees farm', 1, '34063094-honeycomb-bees'),
        px('pexels free photo beehive honey bees farm', 2, '56876-honey-making'),
        px('pexels free photo beehive honey bees farm', 3, '5336243-hive-swarm'),
        px('pexels free photo beehive honey bees farm', 5, '18231103-hive-frame'),
    ]),
    ('fish', [
        px('pexels free photo fish pond aquaculture farm', 1, '5806533-fish-ponds'),
        px('pexels free photo fish pond aquaculture farm', 2, '4220575-aquaculture-aerial'),
        px('pexels free photo fish pond aquaculture farm', 3, '5774415-ponds-top'),
        px('pexels free photo fish pond aquaculture farm', 4, '19145549-fish-farm-lake'),
        px('pexels free photo fish pond aquaculture farm', 5, '9210283-ponds-malaysia'),
    ]),
    ('grain', [
        px('pexels free photo dried maize cobs grain sorghum millet', 1, '3739642-dry-corn-cobs'),
        px('pexels free photo dried maize cobs grain sorghum millet', 4, '8080077-dried-corn-wall'),
        px('pexels free photo dried maize cobs grain sorghum millet', 5, '3739642-corn-pile'),
    ]),
]


def main():
    os.makedirs(OUT_DIR, exist_ok=True)
    seen_hash = {}
    credits = {}
    topic_counts = {}
    skipped = 0
    for topic, entries in MANIFEST:
        n = 0
        for src_name, source_url, licence in entries:
            src_path = os.path.join(SRC_DIR, src_name)
            if not os.path.isfile(src_path):
                print(f'MISSING {src_name}', file=sys.stderr)
                skipped += 1
                continue
            with open(src_path, 'rb') as fh:
                digest = hashlib.md5(fh.read()).hexdigest()
            if digest in seen_hash:
                continue  # duplicate photo served twice by the search
            seen_hash[digest] = src_name
            try:
                im = Image.open(src_path)
                im = ImageOps.exif_transpose(im).convert('RGB')
            except Exception as exc:  # noqa: BLE001
                print(f'BAD {src_name}: {exc}', file=sys.stderr)
                skipped += 1
                continue
            w, h = im.size
            scale = 800 / max(w, h)
            if scale < 1:
                im = im.resize((round(w * scale), round(h * scale)), Image.LANCZOS)
            n += 1
            out_name = f'{topic}-{n:02d}.jpg'
            im.save(os.path.join(OUT_DIR, out_name), 'JPEG', quality=78, optimize=True)
            credits[out_name] = {
                'topic': topic,
                'source_url': source_url,
                'license': licence,
                'query_file': src_name,
                'w': im.size[0],
                'h': im.size[1],
            }
        topic_counts[topic] = n
    with open(os.path.join(OUT_DIR, 'credits.json'), 'w') as fh:
        json.dump(credits, fh, indent=1, sort_keys=True)
    total = sum(topic_counts.values())
    print(json.dumps({'images': total, 'skipped': skipped, 'topics': topic_counts}, indent=1))


if __name__ == '__main__':
    main()
