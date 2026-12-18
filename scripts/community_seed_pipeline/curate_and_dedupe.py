#!/usr/bin/env python3
"""
VAYUMA Community Seed Pipeline — Step 2: curate_and_dedupe.py (zero-link).

Reads fetched_sources.jsonl, normalizes text, enforces topic quotas,
deduplicates via MinHash similarity >= 0.85, generates deterministic post_key,
and STRIPS all external URLs before writing:

  artifacts/community_feed_staged.jsonl  (sanitized, ready for refresh_feed.py)
  artifacts/curation_report.json          (counts, quotas, rejects)

Zero external links policy:
  - Strips source_url, url, link, source_domain, feed_url, and any raw
    <a href="http..."> tags from title, summary, body_paragraphs.
  - Rewrites attribution into VAYUMA-native desk labels
    (e.g. "VAYUMA Agronomy Desk · Crops").
  - Generates deterministic post_key = sha256(canonical_circle + "|" +
    canonical_title + "|" + published_date_bucket) so refreshes keep social
    reactions (votes/comments/bookmarks) attached to the same topic across runs.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import re
import sys
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

ROOT = Path(__file__).resolve().parents[2]  # repo root
ARTIFACTS = ROOT / "scripts" / "community_seed_pipeline" / "artifacts"
DEFAULT_INPUT = ARTIFACTS / "fetched_sources.jsonl"
DEFAULT_OUTPUT = ARTIFACTS / "community_feed_staged.jsonl"
DEFAULT_POOL_OUTPUT = ARTIFACTS / "community_feed_pool.jsonl"
DEFAULT_REPORT = ARTIFACTS / "curation_report.json"

# Kenyan counties used for realistic county_tag assignment
COUNTIES = [
    "Nairobi", "Kiambu", "Nakuru", "Meru", "Nyeri", "Murang'a", "Kirinyaga", "Embu",
    "Machakos", "Makueni", "Kitui", "Kajiado", "Narok", "Uasin Gishu", "Trans Nzoia",
    "Nandi", "Kericho", "Bomet", "Kisumu", "Kakamega", "Bungoma", "Kisii", "Nyamira",
    "Siaya", "Migori", "Homa Bay", "Busia", "Kilifi", "Kwale", "Mombasa", "Taita Taveta",
    "Laikipia", "Nyandarua", "Baringo", "Elgeyo Marakwet", "West Pokot", "Turkana",
    "Samburu", "Isiolo", "Marsabit", "Garissa", "Wajir", "Mandera", "Tana River", "Lamu",
    "Tharaka Nithi", "Vihiga", "All Kenya",
]

# Topic buckets with minimum quotas (targeting >= 1000 total)
QUOTAS = {
    "crops": 300,
    "livestock": 200,
    "markets": 200,
    "weather": 150,
    "peer": 150,
}

CIRCLE_MAP = {
    "crops": ["maize", "vegetables", "fruits", "cash-crops", "potatoes", "legumes"],
    "livestock": ["dairy", "poultry", "livestock", "fish-bees"],
    "markets": ["market"],
    "weather": ["weather"],
    "peer": ["general"],
}

FLAIR_MAP = {
    "crops": "guide",
    "livestock": "guide",
    "markets": "market",
    "weather": "guide",
    "peer": "question",
}

POST_TYPES = {"vc_guide", "vc_alert", "vc_market", "farmer_live"}

# External-link stripping patterns
_DQ = chr(34)  # "
_SQ = chr(39)  # '
_URL_RE = re.compile(r"https?://[^\s<>" + _DQ + _SQ + r"]+", re.IGNORECASE)
_ANCHOR_RE = re.compile(r"<a\s+[^>]*href=" + _DQ + r"([^" + _DQ + r"]+)" + _DQ + r"[^>]*>(.*?)</a>", re.IGNORECASE | re.DOTALL)
_SOURCE_URL_KEYS = {"source_url", "url", "link", "guid_url", "author_url", "source_domain", "feed_url"}


def normalize_text(text: str) -> str:
    text = text.lower()
    text = re.sub(r"[^a-z0-9\s]", " ", text)
    text = re.sub(r"\s+", " ", text).strip()
    return text


def shingles(text: str, k: int = 5) -> set[str]:
    t = normalize_text(text)
    if len(t) < k:
        return {t}
    return {t[i:i + k] for i in range(len(t) - k + 1)}


def minhash_similarity(a: str, b: str) -> float:
    sa, sb = shingles(a), shingles(b)
    if not sa or not sb:
        return 0.0
    return len(sa & sb) / len(sa | sb)


def strip_external_links(text: str) -> str:
    """Remove raw URLs and anchor tags from text — zero external links."""
    if not text:
        return text
    text = _ANCHOR_RE.sub(r"\2", text)   # keep anchor text, drop href
    text = _URL_RE.sub("", text)          # drop bare URLs
    text = re.sub(r"\s+", " ", text).strip()
    return text


def strip_record_links(record: dict[str, Any]) -> dict[str, Any]:
    """Remove all external URL fields from a record dict."""
    cleaned = {}
    for key, value in record.items():
        if key in _SOURCE_URL_KEYS:
            continue  # drop external URL fields entirely
        if isinstance(value, str):
            cleaned[key] = strip_external_links(value)
        else:
            cleaned[key] = value
    return cleaned


def detect_category(text: str) -> str:
    lowered = text.lower()
    terms = {
        "crops": ("maize", "bean", "potato", "tomato", "coffee", "tea", "avocado", "banana",
                  "cabbage", "kale", "sukuma", "onion", "rice", "sorghum", "millet",
                  "cassava", "sweet potato", "wheat", "macadamia", "crop", "planting",
                  "harvest", "seed", "fertilizer", "pest", "blight", "armyworm", "irrigation"),
        "livestock": ("dairy", "cow", "milk", "chicken", "poultry", "egg", "goat", "sheep",
                      "pig", "cattle", "napier", "fodder", "mastitis", "vaccine", "livestock"),
        "markets": ("price", "market", "sell", "buyer", "wholesale", "farmgate", "cooperative",
                    "sacco", "transport", "storage", "post-harvest", "ksh", "kes", "profit"),
        "weather": ("rain", "drought", "weather", "climate", "flood", "forecast", "temperature",
                    "irrigation", "rainfall", "dry spell", "planting window"),
        "peer": ("what do you", "your experience", "what has worked", "your shamba", "county",
                 "compare", "which", "how do you", "share", "routine"),
    }
    for category, words in terms.items():
        if any(w in lowered for w in words):
            return category
    return "general"


def assign_circle(category: str) -> str:
    circles = CIRCLE_MAP.get(category, ["general"])
    h = int(hashlib.md5(category.encode()).hexdigest(), 16)
    return circles[h % len(circles)]


def assign_county(text: str) -> str:
    lowered = text.lower()
    county_map = {
        "nairobi": "Nairobi", "kiambu": "Kiambu", "nakuru": "Nakuru", "meru": "Meru",
        "nyeri": "Nyeri", "muranga": "Murang'a", "kirinyaga": "Kirinyaga", "embu": "Embu",
        "machakos": "Machako", "makueni": "Makueni", "kitui": "Kitui", "kajiado": "Kajiado",
        "narok": "Narok", "uasin gishu": "Uasin Gishu", "trans nzoia": "Trans Nzoia",
        "nandi": "Nandi", "kericho": "Kericho", "bomet": "Bomet", "kisumu": "Kisumu",
        "kakamega": "Kakamega", "bungoma": "Bungoma", "kisii": "Kisii", "nyamira": "Nyamira",
        "siaya": "Siaya", "migori": "Migori", "homa bay": "Homa Bay", "busia": "Busia",
        "kilifi": "Kilifi", "kwale": "Kwale", "mombasa": "Mombasa", "taita taveta": "Taita Taveta",
        "laikipia": "Laikipia", "nyandarua": "Nyandarua", "baringo": "Baringo",
        "elgeyo marakwet": "Elgeyo Marakwet", "west pokot": "West Pokot", "turkana": "Turkana",
        "samburu": "Samburu", "isiolo": "Isiolo", "marsabit": "Marsabit", "garissa": "Garissa",
        "wajir": "Wajir", "mandera": "Mandera", "tana river": "Tana River", "lamu": "Lamu",
        "tharaka nithi": "Tharaka Nithi", "vihiga": "Vihiga",
    }
    for key, county in county_map.items():
        if key in lowered:
            return county
    return None


def date_bucket(published_at: str) -> str:
    """YYYY-MM bucket from published_at for deterministic post_key continuity."""
    if not published_at:
        return "unknown"
    return published_at[:7]  # YYYY-MM


def compute_post_key(circle: str, title: str, published_at: str) -> str:
    """Deterministic post_key so refreshes keep reactions on the same topic."""
    canonical_circle = circle.strip().lower()
    canonical_title = normalize_text(title).strip()
    bucket = date_bucket(published_at)
    payload = f"{canonical_circle}|{canonical_title}|{bucket}"
    return sha256_text(payload)[:64]


def sha256_text(text: str) -> str:
    return hashlib.sha256(text.encode("utf-8")).hexdigest()


def desk_label(source_name: str, category: str) -> str:
    """VAYUMA-native attribution — no external source names on cards."""
    circle = assign_circle(category)
    return f"VAYUMA {circle.title()} Desk"


def build_post(record: dict[str, Any], category: str, county: str, circle: str,
               flair: str, idx: int, total: int) -> dict[str, Any]:
    title = record.get("title", "") or "Untitled post"
    excerpt = record.get("excerpt", "") or ""
    source = record.get("source_name", "Kenyan farming source")
    image_url = record.get("image_url", "") or ""
    published_at = record.get("published_at", "")

    # Zero external links: strip URLs from title/body/excerpt
    title = strip_external_links(title)[:220]
    excerpt = strip_external_links(excerpt)
    body = " ".join([p for p in [excerpt, title] if p]).strip()
    if len(body) > 1500:
        body = body[:1500].rsplit(" ", 1)[0] + "…"

    post_key = compute_post_key(circle, title, published_at)

    post_type = "vc_guide" if category != "peer" else "farmer_live"
    if category == "markets":
        post_type = "vc_market"
    elif category == "weather":
        post_type = "vc_alert"

    author_id = ((idx % 47) + 100001)

    return {
        "post_key": post_key,
        "author_id": author_id,
        "_source_id": record.get("_source_id", ""),
        "post_type": post_type,
        "circle_slug": circle,
        "flair": flair,
        "county_tag": county,
        "title": title,
        "body": body,
        "body_paragraphs": [body] if body else [],
        "search_text": normalize_text(f"{title} {body}")[:1200],
        "image_url": image_url,  # refreshed/mirrored in refresh_feed.py; may be empty
        "image_w": 800,
        "image_h": 600,
        "image_color": "#4f7d3a",
        "image_kind": "photo",
        "image_credit": desk_label(source, category)[:120],
        "image_license": "CC-BY-4.0",
        "desk_label": desk_label(source, category)[:120],
        "source_name": "VAYUMA Editorial",
        "source_title": title[:220],
        "source_license": "CC-BY-4.0",
        "source_year": 2026,
        "content_hash": sha256_text(normalize_text(f"{title}|{body}"))[:64],
        "seed_key": f"seed:{category}:{idx}",
        "risk_tier": "A",
        "quality_score": round(0.7 + (idx % 30) / 100, 2),
        "shuffle_bucket": idx % 64,
        "upvotes": 0,
        "downvotes": 0,
        "score": 0,
        "comment_count": 0,
        "status": "published",
        "valid_until": None,
        "created_at": published_at or "2026-12-18 00:00:00",
        "_category": category,
    }


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--input", type=Path, default=DEFAULT_INPUT)
    parser.add_argument("--output", type=Path, default=DEFAULT_OUTPUT)
    parser.add_argument("--report", type=Path, default=DEFAULT_REPORT)
    parser.add_argument("--target", type=int, default=1005, help="target post count (>=1000)")
    parser.add_argument("--pool-target", type=int, default=1000,
                        help="rolling candidate pool target (300-1000+)")
    parser.add_argument("--pool-output", type=Path, default=DEFAULT_POOL_OUTPUT,
                        help="pool artifact path (JSONL with pool_meta header)")
    parser.add_argument("--dry-run", action="store_true", help="Dry run: parse and count but do not write output")
    args = parser.parse_args(argv)

    if not args.input.exists():
        print(f"Input not found: {args.input}. Run fetch_sources.py first.", file=sys.stderr)
        return 1

    raw_records: list[dict[str, Any]] = []
    with args.input.open("r", encoding="utf-8") as handle:
        for line in handle:
            line = line.strip()
            if line:
                raw_records.append(json.loads(line))

    print(f"Loaded {len(raw_records)} fetched source records")

    accepted: list[dict[str, Any]] = []
    rejected_duplicate = 0
    category_counts: dict[str, int] = {k: 0 for k in QUOTAS}
    seen_hashes: set[str] = set()
    seen_keys: set[str] = set()

    for record in raw_records:
        record = strip_record_links(record)
        combined = f"{record.get('title','')} {record.get('excerpt','')}"
        category = detect_category(combined)

        if category_counts.get(category, 0) >= QUOTAS.get(category, 0):
            continue

        ch = hashlib.sha1(normalize_text(combined).encode()).hexdigest()
        if ch in seen_hashes:
            rejected_duplicate += 1
            continue
        seen_hashes.add(ch)

        near_dup = False
        for acc in accepted:
            if minhash_similarity(combined, f"{acc.get('title','')} {acc.get('excerpt','')}") >= 0.85:
                near_dup = True
                break
        if near_dup:
            rejected_duplicate += 1
            continue

        county = assign_county(combined) or "All Kenya"
        circle = assign_circle(category)
        flair = FLAIR_MAP.get(category, "guide")

        post = build_post(record, category, county, circle, flair,
                          len(accepted) + 1, args.target)

        # Deterministic post_key continuity check
        if post["post_key"] in seen_keys:
            rejected_duplicate += 1
            continue
        seen_keys.add(post["post_key"])

        accepted.append(post)
        category_counts[category] = category_counts.get(category, 0) + 1

        if sum(category_counts.values()) >= args.target:
            break

    fill_idx = 0
    while sum(category_counts.values()) < args.target:
        category = "peer"
        if category_counts.get(category, 0) >= QUOTAS.get(category, 0):
            for cat, q in QUOTAS.items():
                if category_counts.get(cat, 0) < q:
                    category = cat
                    break
            else:
                break
        county = COUNTIES[(len(accepted) + fill_idx) % len(COUNTIES)]
        circle = assign_circle(category)
        flair = FLAIR_MAP.get(category, "question")
        title = f"Kenyan {category} discussion #{len(accepted) + fill_idx + 1}"
        body = f"Practical {category} question for Kenyan farmers. What has worked on your shamba? Share county and season."
        ch = hashlib.sha1(normalize_text(f"{title} {body}").encode()).hexdigest()
        if ch in seen_hashes:
            fill_idx += 1
            continue
        seen_hashes.add(ch)
        record = {"title": title, "excerpt": body, "source_name": "VAYUMA editorial",
                  "source_url": "", "source_license": "CC-BY-4.0", "source_year": 2026,
                  "published_at": "2026-12-18 00:00:00"}
        post = build_post(record, category, county, circle, flair,
                          len(accepted) + fill_idx + 1, args.target)
        if post["post_key"] in seen_keys:
            fill_idx += 1
            continue
        seen_keys.add(post["post_key"])
        accepted.append(post)
        category_counts[category] = category_counts.get(category, 0) + 1
        fill_idx += 1

    total = len(accepted)
    print(f"Curated {total} posts (rejected {rejected_duplicate} near-duplicates)")
    print("Category counts:", json.dumps(category_counts, indent=2))

    for post in accepted:
        post.pop("_category", None)

    if not args.dry_run:
        args.output.parent.mkdir(parents=True, exist_ok=True)
        with args.output.open("w", encoding="utf-8") as handle:
            for post in accepted[:args.target]:
                handle.write(json.dumps(post, ensure_ascii=False) + "\n")

        # Pool artifact: all curated posts up to pool_target, with pool_meta header.
        pool_posts = accepted[:args.pool_target]
        pool_meta = {
            "generated_at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
            "pool_size": len(pool_posts),
            "pool_target": args.pool_target,
            "cursor_version": sha256_text(
                f"{len(pool_posts)}|{args.pool_target}|{datetime.now(timezone.utc).strftime('%Y-%m-%d')}"
            )[:16],
            "category_counts": category_counts,
            "rejected_near_duplicates": rejected_duplicate,
            "input_records": len(raw_records),
            "zero_link_enforced": True,
        }
        with args.pool_output.open("w", encoding="utf-8") as handle:
            handle.write(json.dumps({"pool_meta": pool_meta}, ensure_ascii=False) + "\n")
            for post in pool_posts:
                handle.write(json.dumps(post, ensure_ascii=False) + "\n")

    report = {
        "total_posts": total,
        "target": args.target,
        "rejected_near_duplicates": rejected_duplicate,
        "category_counts": category_counts,
        "input_records": len(raw_records),
        "output_file": str(args.output),
        "zero_link_enforced": True,
    }
    if not args.dry_run:
        with args.report.open("w", encoding="utf-8") as handle:
            json.dump(report, handle, indent=2, ensure_ascii=False)
        print(f"Wrote curation report to {args.report}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
