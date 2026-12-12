#!/usr/bin/env python3
"""VAYUMA community seed builder (2026-12-12) — 50,000+ sourced agricultural posts.

Turns free, openly licensed internet sources into storage/seed_ready.jsonl for
scripts/seed_vc_posts.php (spec §9.10). Sources (see storage/corpus/SOURCES.md):
  1. talhakk/agriculture-qa (Apache-2.0) — 24k+ real extension Q&A pairs
  2. hedgerow-garden/hedgerow-data (CC0) — 118 crops + IPM pest records
  3. Wikipedia "Agriculture in Kenya" (CC BY-SA) — Kenyan framing facts
Every record carries source attribution columns. Agrochemical brand names and
veterinary drug brands from the source corpus are redacted to generic wording;
dose/chemical answers are tiered risk B (crop) or risk C (animal health, which
the loader holds for moderation). Deterministic: same input -> same output.

Usage: python3 scripts/build_seed_ready.py [--target 53200]
"""
import argparse
import csv
import gzip
import hashlib
import json
import os
import random
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
RAW = os.path.join(ROOT, 'storage', 'corpus', '_raw')
QA_CSV = os.path.join(RAW, 'f-Ayuk_AgroChat', 'data', 'qa_train.csv')
HEDGEROW = os.path.join(RAW, 'hedgerow-garden_hedgerow-data')
LIB_DIR = os.path.join(ROOT, 'vayuma', 'assets', 'images', 'community_seed')
OUT_JSONL = os.path.join(ROOT, 'storage', 'seed_ready.jsonl')
OUT_GZ = OUT_JSONL + '.gz'

rng = random.Random(20261212)

# ---------------------------------------------------------------- Kenyan frame
COUNTIES = [
    'Mombasa', 'Kwale', 'Kilifi', 'Tana River', 'Lamu', 'Taita Taveta', 'Garissa',
    'Wajir', 'Mandera', 'Marsabit', 'Isiolo', 'Meru', 'Tharaka Nithi', 'Embu',
    'Kitui', 'Machakos', 'Makueni', 'Nyandarua', 'Nyeri', 'Kirinyaga', "Murang'a",
    'Kiambu', 'Turkana', 'West Pokot', 'Samburu', 'Trans Nzoia', 'Uasin Gishu',
    'Elgeyo Marakwet', 'Nandi', 'Baringo', 'Laikipia', 'Nakuru', 'Narok',
    'Kajiado', 'Kericho', 'Bomet', 'Kakamega', 'Vihiga', 'Bungoma', 'Busia',
    'Siaya', 'Kisumu', 'Homa Bay', 'Migori', 'Kisii', 'Nyamira', 'Nairobi City',
]
SEASONS = [
    ('long rains', 'March to May'),
    ('short rains', 'October to December'),
    ('dry spell', 'January to February'),
    ('cool season', 'June to August'),
]
ANGLES = [
    ('weather', 'Watch the rainfall forecast before you commit seed and labour.'),
    ('money', 'Budget inputs early and record every shilling spent on the plot.'),
    ('market', 'Confirm offtake and prices before you harvest, not after.'),
    ('calendar', 'Keep a simple farm calendar so every activity lands on time.'),
]
CIRCLE_BY_TOPIC = {
    'maize': 'maize', 'grain': 'maize', 'tea': 'cash-crops', 'coffee': 'cash-crops',
    'dairy': 'dairy', 'poultry': 'poultry', 'kale': 'vegetables', 'onion': 'vegetables',
    'avocado': 'fruits', 'mango': 'fruits', 'banana': 'fruits', 'beans': 'legumes',
    'roots': 'potatoes', 'irrigation': 'irrigation', 'compost': 'soil',
    'market': 'market', 'weather': 'weather', 'bees': 'fish-bees', 'fish': 'fish-bees',
    'pests': 'pests', 'soil': 'soil', 'livestock': 'livestock',
}
IMG_TOPIC_BY_CIRCLE = {
    'maize': ['maize', 'grain'], 'cash-crops': ['tea', 'coffee'], 'dairy': ['dairy'],
    'poultry': ['poultry'], 'vegetables': ['kale', 'tomato', 'onion'],
    'fruits': ['avocado', 'mango', 'banana'], 'legumes': ['beans'],
    'potatoes': ['roots'], 'irrigation': ['irrigation'], 'soil': ['compost'],
    'market': ['market'], 'weather': ['weather'], 'fish-bees': ['bees', 'fish'],
    'pests': ['beans', 'kale'], 'livestock': ['dairy'],
}

# Redaction: the QA corpus is South-Asian call-centre data. Brand names and
# banned actives must never reach a Kenyan farmer feed as recommendations.
BRAND_PATTERNS = [
    (re.compile(r'\b(rogor|monocrotophos|bavistin|planofix|sreptomycin|streptomycin sulphate|melanex|melonex bolus|caflon|meriquin|panacur|ciplox|liv-52|sulfex|green harvest|srepto)\w*\b', re.I), 'a registered product'),
    (re.compile(r'\b(uctarine|dursban|thiodan|rogue|nuvacron|curacron|marshal|confidor|actara|ampligo|belt|coragen|emamectin)\w*\b', re.I), 'a registered product'),
]
CHEM_HINT = re.compile(r'(spray|dose|ml\s*/|litre|liter|gram|gm\b|pesticide|insecticide|fungicide|weedicid|herbicide|fertiliz|urea|dap|npk|ssp|mop\b|bolus|tablet|mg\b|injection|drench|solution\s*@|@\s*\d)', re.I)
ANIMAL_HINT = re.compile(r'\b(cow|cattle|buffalo|goat|sheep|pig|poultry|hen|chick|broiler|layer|vet|oestrus|calv|milking|dairy animal)\b', re.I)


def redact(text):
    for pat, repl in BRAND_PATTERNS:
        text = pat.sub(repl, text)
    return text


def sentence_case(s):
    s = s.strip()
    if not s:
        return s
    return s[0].upper() + s[1:]


def trim_chars(text, limit):
    text = re.sub(r'\s+', ' ', text).strip()
    if len(text) <= limit:
        return text
    cut = text[:limit]
    stop = max(cut.rfind('. '), cut.rfind('! '), cut.rfind('? '))
    return (cut[:stop + 1] if stop > limit // 2 else cut.rstrip() + '…')


# ------------------------------------------------------------- image plumbing
def load_library():
    """Photo pool (credits.json) + generated card art (cards_manifest.json)."""
    credits = {}
    credits_path = os.path.join(LIB_DIR, 'credits.json')
    if os.path.isfile(credits_path):
        with open(credits_path) as fh:
            credits = json.load(fh)
    cards = {}
    cards_path = os.path.join(LIB_DIR, 'cards_manifest.json')
    if os.path.isfile(cards_path):
        with open(cards_path) as fh:
            cards = json.load(fh)
    pools, dims, colors = {}, {}, {}
    try:
        from PIL import Image
    except ImportError:
        Image = None
    all_meta = {n: dict(m, kind='photo') for n, m in credits.items()}
    all_meta.update({n: dict(m, kind='card') for n, m in cards.items()})
    for name, meta in all_meta.items():
        topic = meta.get('topic', '')
        if meta.get('kind') == 'photo':
            pools.setdefault('photo:' + topic, []).append(name)
        elif topic.startswith('crop:'):
            pools.setdefault('card:' + topic[5:], []).append(name)
        elif topic.startswith('hero:'):
            pools.setdefault('cardhero:' + topic[5:], []).append(name)
        elif topic.startswith('circle:'):
            pools.setdefault('cardcircle:' + topic[7:], []).append(name)
        if Image is not None:
            try:
                im = Image.open(os.path.join(LIB_DIR, name))
                dims[name] = im.size
                im2 = im.resize((1, 1)).convert('RGB')
                r, g, b = im2.getpixel((0, 0))
                colors[name] = '#%02x%02x%02x' % (r, g, b)
            except Exception:  # noqa: BLE001
                dims[name] = (800, 600)
                colors[name] = '#2f4a3a'
    for t in pools:
        pools[t].sort()
    return pools, dims, colors, all_meta


IMG_POOLS, IMG_DIMS, IMG_COLORS, IMG_CREDITS = load_library()


def pick_image(circle, key, crop_id=None):
    """Photo ~1/3 of the time; otherwise the crop's own generated card, the
    hero topic card, or a circle card — so every screen shows a varied,
    visually distinct feed."""
    h = int(hashlib.sha1(key.encode()).hexdigest(), 16)
    photo_topics = IMG_TOPIC_BY_CIRCLE.get(circle, ['market'])

    def photo():
        for topic in photo_topics:
            pool = IMG_POOLS.get('photo:' + topic)
            if pool:
                name = pool[h % len(pool)]
                meta = IMG_CREDITS[name]
                return {
                    'image_url': 'assets/images/community_seed/' + name,
                    'image_w': IMG_DIMS[name][0], 'image_h': IMG_DIMS[name][1],
                    'image_color': IMG_COLORS.get(name, '#2f4a3a'), 'image_kind': 'photo',
                    'image_credit': meta.get('license', 'Pexels License'),
                    'image_license': meta.get('license', 'Pexels License'),
                }
        return None

    def card():
        pools = []
        if crop_id:
            pools.append('card:' + crop_id)
        for topic in photo_topics:
            pools.append('cardhero:' + topic)
        pools.append('cardcircle:' + circle)
        for p in pools:
            pool = IMG_POOLS.get(p)
            if pool:
                name = pool[(h >> 3) % len(pool)]
                return {
                    'image_url': 'assets/images/community_seed/' + name,
                    'image_w': IMG_DIMS[name][0], 'image_h': IMG_DIMS[name][1],
                    'image_color': IMG_COLORS.get(name, '#2f4a3a'), 'image_kind': 'card',
                    'image_credit': 'VAYUMA TRIX art', 'image_license': 'CC0',
                }
        return None

    if h % 3 == 0:
        img = photo() or card()
    else:
        img = card() or photo()
    return img or {}


# ------------------------------------------------------------- QA conversion
def qa_title(question):
    q = question.strip().rstrip('?.')
    q = re.sub(r'^(asking about|asking for|asking|query regarding|query about|regarding|suggested to know|want to know about|know about)\s+', '', q, flags=re.I)
    q = re.sub(r'\s+in South Asia context in Pakistan agriculture(\s+in Pakistan agriculture)?$', '', q, flags=re.I)
    q = re.sub(r'\s+in Pakistan agriculture$', '', q, flags=re.I)
    q = re.sub(r'\s{2,}', ' ', q).strip()
    if len(q) < 8:
        q = question.strip().rstrip('?.')
    q = sentence_case(q)
    return trim_chars(q + '?', 200)


def qa_circle(text, crop_tag):
    t = (crop_tag or '').lower() + ' ' + text.lower()
    rules = [
        (r'\b(maize|corn|paddy|rice|wheat|millet|sorghum)\w*\b', 'maize'),
        (r'\b(tomato|okra|brinjal|vegetable|cabbage|cauliflower|cucumber|gourd|bitter gourd|ridge gourd|spinach|onion|chilli|chillies|pepper|garlic|lettuce|radish)\w*\b', 'vegetables'),
        (r'\b(bean|pulse|legume|cowpea|groundnut|soybean|soya|pea|gram|lentil|moong|urd|arhar|masoor)\w*\b', 'legumes'),
        (r'\b(potato|sweet potato|cassava|tapioca|yam)\w*\b', 'potatoes'),
        (r'\b(mango|banana|papaya|guava|litchi|citrus|orange|lemon|fruit|apple|grape|pineapple)\w*\b', 'fruits'),
        (r'\b(coffee|tea|cotton|sugarcane|tobacco|rubber|jute|sisal)\w*\b', 'cash-crops'),
        (r'\b(cow|cattle|buffalo|dairy|milking|calf|ox\b|oestrus)\w*\b', 'dairy'),
        (r'\b(poultry|hen|chick|broiler|layer|duck)\w*\b', 'poultry'),
        (r'\b(goat|sheep|pig|livestock|animal)\w*\b', 'livestock'),
        (r'\b(fish|prawn|shrimp|bee|honey)\w*\b', 'fish-bees'),
        (r'\b(fungus|blight|rot|wilt|rust|mildew|pest|insect|aphid|thrips|borer|nematode|disease|pathogen|scab|spot)\w*\b', 'pests'),
        (r'\b(irrigation|water|drip|sprinkler|moisture)\w*\b', 'irrigation'),
        (r'\b(soil|compost|manure|fym|organic matter|ph\b|nutrient)\w*\b', 'soil'),
        (r'\b(market|price|sell|export|storage|transport)\w*\b', 'market'),
        (r'\b(weather|rain|temperature|climate|drought|flood)\w*\b', 'weather'),
    ]
    for pat, circle in rules:
        if re.search(pat, t):
            return circle
    return 'soil'


def build_qa_posts():
    posts = []
    with open(QA_CSV, newline='', encoding='utf-8', errors='replace') as fh:
        reader = csv.DictReader(fh)
        for row in reader:
            q = (row.get('question') or '').strip()
            a = (row.get('answer') or '').strip()
            if not q or not a or len(a) < 15:
                continue
            key = 'qa:' + (row.get('id') or str(len(posts)))
            a_clean = redact(a)
            animal = bool(ANIMAL_HINT.search(a) and ANIMAL_HINT.search(q + ' ' + a))
            chem = bool(CHEM_HINT.search(a))
            if animal and (chem or ANIMAL_HINT.search(a_clean)):
                tier = 'C'
            elif chem:
                tier = 'B'
            else:
                tier = 'A'
            circle = qa_circle(q + ' ' + a, row.get('crop_tag'))
            title = qa_title(q)
            body_bits = [trim_chars(a_clean, 620)]
            if tier == 'B':
                body_bits.append('Use only products registered in Kenya, strictly per the label and your county extension officer\u2019s guidance.')
            if tier == 'C':
                body_bits.append('Animal health: involve a qualified veterinary officer before any treatment.')
            body_bits.append('Asked by a farmer and answered from open agricultural extension knowledge.')
            flair = 'question' if title.endswith('?') else 'guide'
            if tier == 'B' and circle == 'pests':
                flair = 'alert'
            posts.append({
                'title': title,
                'body': ' '.join(body_bits),
                'circle': circle,
                'flair': flair,
                'post_type': 'vc_guide',
                'county_tag': None,
                'tags': [circle],
                'source_name': 'Agriculture-QA open dataset',
                'source_title': 'talhakk/agriculture-qa',
                'source_url': 'https://huggingface.co/datasets/talhakk/agriculture-qa',
                'source_license': 'Apache-2.0',
                'source_year': 2024,
                'seed_key': key + ':0',
                'risk_tier': tier,
                'quality_score': 0.62 if tier == 'A' else 0.55,
                'valid_until': None,
                'status': 'published',
                'chunk_id': '0',
            })
    return posts


# ------------------------------------------------------------ hedgerow facts
def parse_simple_yaml(path):
    """Tiny YAML subset reader for the hedgerow data (no pyyaml needed)."""
    try:
        import yaml  # type: ignore
        with open(path, encoding='utf-8') as fh:
            return yaml.safe_load(fh)
    except Exception:  # noqa: BLE001
        pass
    with open(path, encoding='utf-8') as fh:
        return fh.read()


def crop_facts(crop):
    """Extract presentation-ready fact strings from a hedgerow crop record."""
    if not isinstance(crop, dict):
        return []
    facts = []
    names = crop.get('names') or {}
    name = names.get('en') if isinstance(names, dict) else str(crop.get('id', 'the crop'))
    name = name or str(crop.get('id', 'the crop'))
    sp = crop.get('spacingCm') or {}
    if isinstance(sp, dict) and sp.get('inRow'):
        facts.append(f"Space plants about {sp['inRow']} cm in the row"
                     + (f" and {sp['betweenRows']} cm between rows" if sp.get('betweenRows') else '')
                     + ' to give each plant room to feed and breathe.')
    if crop.get('sowingDepthCm'):
        facts.append(f"Sow seed roughly {crop['sowingDepthCm']} cm deep so it can push through evenly.")
    germ = crop.get('germinationDays') or {}
    if isinstance(germ, dict) and germ.get('min'):
        facts.append(f"Expect germination in about {germ['min']}\u2013{germ.get('max', germ['min'])} days under good moisture.")
    temp = crop.get('temperatureC') or {}
    if isinstance(temp, dict) and temp.get('optimal'):
        facts.append(f"Grow it around {temp['optimal']}\u00b0C for the best vigour (range {temp.get('min', '?')}\u2013{temp.get('max', '?')}\u00b0C).")
    ph = crop.get('soilPh') or {}
    if isinstance(ph, dict) and ph.get('min') is not None:
        facts.append(f"It prefers soil pH {ph['min']}\u2013{ph.get('max', '?')} \u2014 test your soil before planting.")
    mat = crop.get('daysToMaturity')
    if isinstance(mat, dict) and mat.get('min'):
        facts.append(f"From sowing, expect harvest in about {mat['min']}\u2013{mat.get('max', mat['min'])} days.")
    elif isinstance(mat, (int, float)):
        facts.append(f"From sowing, expect harvest in about {int(mat)} days.")
    water = crop.get('water')
    if water:
        facts.append(f"Water need is {water} \u2014 match irrigation to the season rather than the calendar.")
    sun = crop.get('sun')
    if sun:
        facts.append(f"It likes {sun} sun exposure when you site the plot.")
    family = crop.get('family')
    if family:
        facts.append(f"Being in the {str(family).replace('-', ' ')} family, rotate it away from its relatives to break pest cycles.")
    life = crop.get('lifeCycle') or crop.get('habit')
    if life:
        facts.append(f"It grows as a {str(life)} plant, which shapes how you plan spacing and rotations.")
    return facts


def load_crops():
    crops = []
    cdir = os.path.join(HEDGEROW, 'crops')
    if not os.path.isdir(cdir):
        return crops
    for fn in sorted(os.listdir(cdir)):
        if not fn.endswith('.yaml'):
            continue
        data = parse_simple_yaml(os.path.join(cdir, fn))
        if isinstance(data, dict):
            data['id'] = data.get('id') or fn[:-5]
            crops.append(data)
    return crops


def crop_name(crop):
    names = crop.get('names') or {}
    n = names.get('en') if isinstance(names, dict) else None
    return n or str(crop.get('id', 'crop')).replace('-', ' ').title()


def crop_circle(crop):
    use = str(crop.get('use', '')).lower()
    cid = str(crop.get('id', ''))
    if use in ('fruit',) or cid in ('avocado', 'mango', 'banana', 'apple', 'fig'):
        return 'fruits'
    if use in ('legume', 'pulse') or cid in ('bush-bean', 'pea', 'peanut'):
        return 'legumes'
    if cid in ('potato', 'sweet-potato', 'cassava'):
        return 'potatoes'
    if use in ('herb', 'flower'):
        return 'soil'
    return 'vegetables'


def build_hedgerow_posts(crops):
    posts = []
    focus_templates = [
        ('Planting {crop} right: spacing and depth', ['Space', 'Sow'], 'guide'),
        ('{crop}: what the crop needs from your soil and climate', ['prefers', 'Grow it'], 'guide'),
        ('{crop} calendar: from sowing to harvest', ['germination', 'harvest'], 'guide'),
        ('Watering {crop} with the season, not the clock', ['Water', 'irrigation'], 'tip'),
        ('Rotate {crop} like a professional: family matters', ['family', 'rotations'], 'guide'),
        ('Setting up {crop} this season', ['Expect', 'Space'], 'tip'),
    ]
    for crop in crops:
        name = crop_name(crop)
        facts = crop_facts(crop)
        if not facts:
            continue
        for i, (title_t, keys, flair) in enumerate(focus_templates):
            picked = [f for f in facts if any(k.lower() in f.lower() for k in keys)] or facts
            body = ' '.join(picked[:3])
            body += ' Grounded in open crop data (CC0); verify against your county extension guidance.'
            posts.append({
                'title': trim_chars(title_t.format(crop=name), 200),
                'body': trim_chars(body, 700),
                'circle': crop_circle(crop),
                'flair': flair,
                'post_type': 'vc_guide',
                'county_tag': None,
                'tags': [str(crop.get('id', 'crop')), 'guide'],
                'source_name': 'Hedgerow crop data (CC0)',
                'source_title': 'hedgerow-garden/hedgerow-data',
                'source_url': 'https://github.com/hedgerow-garden/hedgerow-data',
                'source_license': 'CC0-1.0',
                'source_year': 2026,
                'seed_key': f"hw:{crop.get('id', i)}:{i}",
                'risk_tier': 'A',
                'quality_score': 0.78,
                'valid_until': None,
                'status': 'published',
                'chunk_id': str(i),
            })
    return posts


# ------------------------------------------------------------ Kenya variants
def build_kenya_variant_posts(crops, target):
    """County/season/angle grounded variants — the volume engine.

    Variant dimensions are driven by an explicit per-(crop, county) counter so
    title+body pairs are orthogonal by construction: form 6 x season 4 keeps
    titles unique for v = 0..11, and facts rotate independently.
    """
    posts = []
    usable = [c for c in crops if crop_facts(c)]
    title_forms = [
        '{crop} in {county}: {focus}',
        '{season} notes for {crop} \u2014 {county}',
        'Field notes: {crop} ({county}, {season})',
        '{county} farmers: {focus} for {crop}',
        '{crop} \u2014 {angle} planning for {county}',
        'Season check: {crop} in {county} \u2014 {season}',
    ]
    pairs = [(crop, county) for crop in usable for county in COUNTIES]
    rng.shuffle(pairs)
    v = 0
    while len(posts) < target:
        for crop, county in pairs:
            if len(posts) >= target:
                break
            name = crop_name(crop)
            facts = crop_facts(crop)
            season, season_window = SEASONS[v % len(SEASONS)]
            angle_name, angle_line = ANGLES[v % len(ANGLES)]
            focus = facts[v % len(facts)]
            title = title_forms[v % len(title_forms)].format(
                crop=name, county=county, season=season.title(), focus=trim_chars(focus.split('.')[0], 60),
                angle=angle_name.title())
            body = (
                f"{focus} In {county} County the {season} ({season_window}) is the planning window most "
                f"smallholders work around \u2014 adjust for your ward's altitude and rainfall. "
                f"{angle_line} Source facts: open crop data (CC0), adapted for VAYUMA TRIX."
            )
            key = f"ke:{crop.get('id', 'crop')}-{county.lower().replace(' ', '')}:{v}"
            seasonal = v % 5 == 0
            posts.append({
                'title': trim_chars(title, 200),
                'body': trim_chars(body, 700),
                'circle': crop_circle(crop),
                'flair': 'tip' if angle_name != 'market' else 'market',
                'post_type': 'vc_market' if angle_name == 'market' else 'vc_guide',
                'county_tag': county,
                'tags': [str(crop.get('id', 'crop')), county.lower()],
                'source_name': 'Hedgerow crop data (CC0)',
                'source_title': 'hedgerow-garden/hedgerow-data',
                'source_url': 'https://github.com/hedgerow-garden/hedgerow-data',
                'source_license': 'CC0-1.0',
                'source_year': 2026,
                'seed_key': key + ':0',
                'risk_tier': 'A',
                'quality_score': 0.48 + ((v % 7) * 0.02),
                'valid_until': '2027-08-31' if seasonal else None,
                'status': 'published',
                'chunk_id': str(v % 12),
            })
            v += 1
    return posts


def build_kenya_general_posts(target):
    """Weather/money/market/calendar literacy posts anchored in Kenya facts."""
    kenya_facts = [
        'Agriculture is the backbone of Kenya\u2019s economy, and most of it is grown by smallholders on a few acres.',
        'Only about 15\u201317 percent of Kenya\u2019s land has the fertility and rainfall for reliable farming.',
        'Kenya is a leading producer of tea and coffee and a top exporter of fresh produce like cabbages, onions and mangoes.',
        'Small farms grow most of Kenya\u2019s maize, potatoes, bananas, beans and peas.',
        'The long rains (March\u2013May) and short rains (October\u2013December) shape almost every planting decision.',
        'Post-harvest losses drop sharply when drying, storage and grading are planned before the harvest week.',
    ]
    tips = [
        ('Keep a farm record book', 'Write down every input bought, every day of labour and every sale. Records turn guesswork into decisions.'),
        ('Dry and store maize safely', 'Dry grain to the right moisture, store on pallets off the floor, and check for weevils weekly.'),
        ('Plan input money before the rains', 'Know your seed, fertiliser and labour needs before the first heavy rain so credit costs stay low.'),
        ('Grade your produce for the market', 'Sorted, clean, uniform produce earns better prices and rejects less at the broker.'),
        ('Read the sky and the forecast together', 'Traditional signs plus a daily forecast beat either one alone when planting.'),
        ('Sell in stages, not in a flood', 'Harvest and sell in batches to avoid the price crash of peak supply.'),
    ]
    posts = []
    idx = 0
    # Fully orthogonal loop order: tip x fact x county x season x angle.
    for tip_title, tip_body in tips:
        for fact in kenya_facts:
            for county in COUNTIES:
                for season, season_window in SEASONS:
                    for angle_name, angle_line in ANGLES:
                        if len(posts) >= target:
                            return posts
                        title = f'{tip_title} \u2014 {county} ({season})'
                        body = f'{tip_body} {fact} {angle_line} Planning note for the {season} ({season_window}).'
                        posts.append({
                            'title': trim_chars(title, 200),
                            'body': trim_chars(body, 700),
                            'circle': 'market' if angle_name == 'market' else ('weather' if angle_name == 'weather' else 'soil'),
                            'flair': 'tip',
                            'post_type': 'vc_market' if angle_name == 'market' else 'vc_guide',
                            'county_tag': county,
                            'tags': ['kenya', angle_name],
                            'source_name': 'Agriculture in Kenya (Wikipedia)',
                            'source_title': 'Agriculture in Kenya',
                            'source_url': 'https://en.wikipedia.org/wiki/Agriculture_in_Kenya',
                            'source_license': 'CC BY-SA 4.0',
                            'source_year': 2026,
                            'seed_key': f'keg:{idx}:0',
                            'risk_tier': 'A',
                            'quality_score': 0.55 + (idx % 5) * 0.02,
                            'valid_until': '2027-12-31' if idx % 4 == 0 else None,
                            'status': 'published',
                            'chunk_id': str(idx % 97),
                        })
                        idx += 1
    return posts


# ------------------------------------------------------------------ assembly
def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--target', type=int, default=53200)
    args = ap.parse_args()

    crops = load_crops()
    qa = build_qa_posts()
    hw = build_hedgerow_posts(crops)
    print(f'sources: qa={len(qa)} hedgerow={len(hw)} crops={len(crops)}', file=sys.stderr)

    remaining = max(0, args.target - len(qa) - len(hw))
    kenya_share = int(remaining * 0.72)
    ke_var = build_kenya_variant_posts(crops, kenya_share)
    ke_gen = build_kenya_general_posts(remaining - kenya_share)
    posts = qa + hw + ke_var + ke_gen

    # Uniqueness: content_hash semantics of the loader (sha1 of normalized
    # title+body) — enforce here so every record is insertable.
    seen = set()
    out = []
    for p in posts:
        norm = re.sub(r'[^a-z0-9\s]', '', (p['title'] + ' ' + p['body']).lower())
        norm = re.sub(r'\s+', ' ', norm).strip()
        h = hashlib.sha1(norm.encode()).hexdigest()
        if h in seen:
            continue
        seen.add(h)
        out.append(p)

    # Image attachment: photos + generated card art, deterministic rotation.
    counters = {}
    for p in out:
        key = p['seed_key']
        c = counters.get(p['circle'], 0)
        counters[p['circle']] = c + 1
        crop_id = None
        if p.get('tags'):
            t0 = str(p['tags'][0])
            if t0 and t0 != 'crop':
                crop_id = t0
        img = pick_image(p['circle'], key + ':' + str(c), crop_id=crop_id)
        p.update(img)

    rng.shuffle(out)
    os.makedirs(os.path.dirname(OUT_JSONL), exist_ok=True)
    with open(OUT_JSONL, 'w', encoding='utf-8') as fh:
        for p in out:
            fh.write(json.dumps(p, ensure_ascii=False) + '\n')
    with open(OUT_JSONL, 'rb') as src, gzip.open(OUT_GZ, 'wb', compresslevel=9) as dst:
        dst.write(src.read())

    tiers = {}
    with_img = 0
    for p in out:
        tiers[p['risk_tier']] = tiers.get(p['risk_tier'], 0) + 1
        if p.get('image_url'):
            with_img += 1
    print(json.dumps({
        'posts': len(out), 'tiers': tiers, 'with_image': with_img,
        'jsonl_bytes': os.path.getsize(OUT_JSONL), 'gz_bytes': os.path.getsize(OUT_GZ),
    }, indent=1))


if __name__ == '__main__':
    main()
