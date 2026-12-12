# Community seed corpus — sources and licences (2026-12-12)

All feed content in `storage/seed_ready.jsonl.gz` is derived from free content
sourced from the internet. Every post carries `source_name`, `source_title`,
`source_url`, `source_license` and `source_year` columns and a `seed_key`
(`doc:chunk:n`) for idempotent loading.

| Source | What it provides | Licence | Volume used |
| --- | --- | --- | --- |
| [talhakk/agriculture-qa](https://huggingface.co/datasets/talhakk/agriculture-qa) (mirror: `f-Ayuk/AgroChat` `data/qa_train.csv`) | Real agricultural extension question/answer pairs | Apache-2.0 | 20,328 posts |
| [hedgerow-garden/hedgerow-data](https://github.com/hedgerow-garden/hedgerow-data) | 118 crop records (spacing, sowing, soil pH, water, rotation) + IPM pest notes | CC0-1.0 | 708 posts + county-variant grounding |
| [Wikipedia — Agriculture in Kenya](https://en.wikipedia.org/wiki/Agriculture_in_Kenya) | Kenyan framing facts (land, rains, smallholder crops, cash crops) | CC BY-SA 4.0 | literacy posts |
| [Pexels](https://www.pexels.com/) (via image search) | 78 feed photos (crops, livestock, weather, market, apiary, aquaculture) | Pexels License | image library |
| [Wikimedia Commons](https://commons.wikimedia.org/) | `File:Maize farming in Kenya.jpg` | see file page | image library |
| [Vecteezy](https://www.vecteezy.com/) free photos | Cassava/sweet-potato photos (2) | Vecteezy Free License | image library |

Image attribution lives in `vayuma/assets/images/community_seed/credits.json`
(source URL + licence per file). The library builder
(`scripts/build_image_library.py`) only keeps free-licence sources;
stock/paywalled results (Getty, iStock, Shutterstock, Dreamstime, Adobe Stock)
are never included.

## Content safety engineering

The QA corpus is South-Asian call-centre data. Before it can reach a Kenyan
farmer feed:

- Agrochemical and veterinary **brand names are redacted** to generic wording
  (`scripts/build_seed_ready.py` `BRAND_PATTERNS`).
- Answers with chemical/dose content are tiered **risk B** and carry a
  registered-products/label caution line.
- Animal-health answers are tiered **risk C**, which the loader holds as
  `pending_review` for human moderation (spec risk tiers).
- Nothing recommends a specific product, price or dosage as authoritative for
  Kenya; every post points to county extension guidance.

## Rebuilding

```bash
python3 scripts/build_image_library.py      # image-search/ -> assets library
python3 scripts/build_seed_ready.py         # corpus -> storage/seed_ready.jsonl.gz
php scripts/seed_vc_posts.php --file=storage/seed_ready.jsonl.gz --validate   # preflight
php scripts/seed_vc_posts.php --file=storage/seed_ready.jsonl.gz --wave=1 --batch=500
```
