#!/usr/bin/env python3
"""
VAYUMA Community Seed Pipeline — Step 2: source curation and deduplication.

Produces sanitized, first-party feed artifacts from configured real sources.
It never invents posts or engagement metrics. Deduplication is keyed by the
normalized circle plus normalized-title hash; post_key remains deterministic.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import os
import re
import tempfile
import sys
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

PIPELINE = Path(__file__).resolve().parent
ROOT = PIPELINE.parents[1]
ARTIFACTS = PIPELINE / "artifacts"
DEFAULT_INPUT = ARTIFACTS / "fetched_sources.jsonl"
DEFAULT_OUTPUT = ARTIFACTS / "community_feed_staged.jsonl"
DEFAULT_POOL_OUTPUT = ARTIFACTS / "community_feed_pool.json"
DEFAULT_REPORT = ARTIFACTS / "curation_report.json"
# Canonical source links and publication metadata live in a sidecar index:
# the served feed artifacts are zero-external-link by contract, but dedup,
# attribution auditing and licensing still need the original URLs.
DEFAULT_SOURCE_INDEX = ARTIFACTS / "community_feed_source_index.json"

COUNTIES = [
    "Nairobi", "Kiambu", "Nakuru", "Meru", "Nyeri", "Murang'a", "Kirinyaga", "Embu",
    "Machakos", "Makueni", "Kitui", "Kajiado", "Narok", "Uasin Gishu", "Trans Nzoia",
    "Nandi", "Kericho", "Bomet", "Kisumu", "Kakamega", "Bungoma", "Kisii", "Nyamira",
    "Siaya", "Migori", "Homa Bay", "Busia", "Kilifi", "Kwale", "Mombasa", "Taita Taveta",
    "Laikipia", "Nyandarua", "Baringo", "Elgeyo Marakwet", "West Pokot", "Turkana",
    "Samburu", "Isiolo", "Marsabit", "Garissa", "Wajir", "Mandera", "Tana River", "Lamu",
    "Tharaka Nithi", "Vihiga", "All Kenya",
]
QUOTAS = {"crops": 300, "livestock": 200, "markets": 200, "weather": 150, "peer": 150}
CIRCLE_MAP = {
    "crops": ["maize", "vegetables", "fruits", "cash-crops", "potatoes", "legumes"],
    "livestock": ["dairy", "poultry", "livestock", "fish-bees"],
    "markets": ["market"],
    "weather": ["weather"],
    "peer": ["general"],
}
VALID_CIRCLES = {item for groups in CIRCLE_MAP.values() for item in groups} | {
    "pests", "soil", "irrigation", "general"
}
FLAIR_MAP = {"crops": "guide", "livestock": "guide", "markets": "market", "weather": "guide", "peer": "question"}

from link_safety import (  # noqa: E402
    PROHIBITED_LINK_KEYS,
    contains_prohibited_reference,
    strip_prohibited_references,
    strip_record_links as _shared_strip_record_links,
)

_SOURCE_URL_KEYS = PROHIBITED_LINK_KEYS


def atomic_write_text(path: Path, text: str) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp_name = tempfile.mkstemp(prefix=path.name + ".", suffix=".tmp", dir=path.parent)
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as handle:
            handle.write(text)
            handle.flush()
            os.fsync(handle.fileno())
        os.replace(tmp_name, path)
    except Exception:
        try:
            os.unlink(tmp_name)
        except FileNotFoundError:
            pass
        raise


def normalize_text(text: str) -> str:
    text = text.casefold()
    text = re.sub(r"[^\w\s]", " ", text, flags=re.UNICODE)
    return re.sub(r"\s+", " ", text).strip()


def sha256_text(text: str) -> str:
    return hashlib.sha256(text.encode("utf-8")).hexdigest()


def shingles(text: str, k: int = 5) -> set[str]:
    normalized = normalize_text(text)
    if len(normalized) < k:
        return {normalized} if normalized else set()
    return {normalized[i:i + k] for i in range(len(normalized) - k + 1)}


def minhash_similarity(a: str, b: str) -> float:
    sa, sb = shingles(a), shingles(b)
    if not sa or not sb:
        return 0.0
    return len(sa & sb) / len(sa | sb)


def strip_external_links(text: str) -> str:
    return strip_prohibited_references(text)


def strip_record_links(record: dict[str, Any]) -> dict[str, Any]:
    # Recursive: nested objects/arrays are scrubbed the same way as top level.
    return _shared_strip_record_links(record)


def detect_category(text: str) -> str:
    lowered = text.casefold()
    terms = {
        "crops": ("maize", "bean", "potato", "tomato", "coffee", "tea", "avocado", "banana", "cabbage", "kale", "sukuma", "onion", "rice", "sorghum", "millet", "cassava", "sweet potato", "wheat", "macadamia", "crop", "planting", "harvest", "seed", "fertilizer", "pest", "blight", "armyworm", "irrigation"),
        "livestock": ("dairy", "cow", "milk", "chicken", "poultry", "egg", "goat", "sheep", "pig", "cattle", "napier", "fodder", "mastitis", "vaccine", "livestock"),
        "markets": ("price", "market", "sell", "buyer", "wholesale", "farmgate", "cooperative", "sacco", "transport", "storage", "post-harvest", "ksh", "kes", "profit"),
        "weather": ("rain", "drought", "weather", "climate", "flood", "forecast", "temperature", "rainfall", "dry spell", "planting window"),
        "peer": ("what do you", "your experience", "what has worked", "your shamba", "county", "compare", "which", "how do you", "share", "routine"),
    }
    for category, words in terms.items():
        if any(word in lowered for word in words):
            return category
    return "general"


def assign_circle(category: str) -> str:
    circles = CIRCLE_MAP.get(category, ["general"])
    return circles[int(hashlib.sha256(category.encode()).hexdigest()[:8], 16) % len(circles)]


def normalized_circle(record: dict[str, Any], category: str) -> str:
    proposed = str(record.get("circle_slug", "")).casefold().strip()
    proposed = re.sub(r"[^a-z0-9_-]+", "-", proposed).strip("-")
    if proposed in VALID_CIRCLES and proposed != "general":
        return proposed
    return assign_circle(category)


def normalized_title_hash(circle: str, title: str) -> str:
    return sha256_text(f"{circle.casefold().strip()}|{normalize_text(title)}")


RELIABILITY_WEIGHT = {
    "official_api": 0.95,
    "intergovernmental": 0.92,
    "research_org": 0.90,
    "national_news": 0.80,
}
AGRICULTURE_TERMS = {
    "maize", "beans", "bean", "crop", "crops", "seed", "planting", "harvest", "yield",
    "soil", "irrigation", "pest", "disease", "dairy", "livestock", "poultry", "fodder",
    "market", "price", "farm", "farmer", "rainfall", "rain", "weather", "drought",
    "climate", "precipitation", "evapotranspiration", "commodity", "produce", "extension",
}


def candidate_score(record: dict[str, Any], category: str, now: datetime | None = None) -> dict[str, float]:
    """Transparent source-quality score from observed content/provenance only."""
    now = now or datetime.now(timezone.utc)
    text_tokens = set(normalize_text(f"{record.get('title', '')} {record.get('excerpt', '')}").split())
    relevance = min(1.0, len(text_tokens & AGRICULTURE_TERMS) / 4.0)
    if category in {"crops", "livestock", "markets", "weather"}:
        relevance = max(relevance, 0.45)
    published = str(record.get("published_at", "")).strip()
    freshness = 0.35  # undated records are not falsely treated as new
    if published:
        try:
            dt = datetime.fromisoformat(published.replace("Z", "+00:00"))
            if dt.tzinfo is None:
                dt = dt.replace(tzinfo=timezone.utc)
            age_days = max(0.0, (now - dt.astimezone(timezone.utc)).total_seconds() / 86400)
            freshness = max(0.0, min(1.0, 1.0 / (1.0 + age_days / 14.0)))
        except ValueError:
            pass
    reliability_class = str(record.get("_source_reliability_class", "research_org"))
    reliability = RELIABILITY_WEIGHT.get(reliability_class, 0.75)
    return {
        "agricultural_relevance": round(relevance, 4),
        "freshness": round(freshness, 4),
        "source_reliability": round(reliability, 4),
        "quality_score": round(0.45 * relevance + 0.30 * freshness + 0.25 * reliability, 4),
    }


def assign_county(text: str) -> str:
    lowered = normalize_text(text)
    county_map = {
        "nairobi": "Nairobi", "kiambu": "Kiambu", "nakuru": "Nakuru", "meru": "Meru", "nyeri": "Nyeri",
        "muranga": "Murang'a", "kirinyaga": "Kirinyaga", "embu": "Embu", "machakos": "Machakos", "makueni": "Makueni",
        "kitui": "Kitui", "kajiado": "Kajiado", "narok": "Narok", "uasin gishu": "Uasin Gishu", "trans nzoia": "Trans Nzoia",
        "nandi": "Nandi", "kericho": "Kericho", "bomet": "Bomet", "kisumu": "Kisumu", "kakamega": "Kakamega",
        "bungoma": "Bungoma", "kisii": "Kisii", "nyamira": "Nyamira", "siaya": "Siaya", "migori": "Migori",
        "homa bay": "Homa Bay", "busia": "Busia", "kilifi": "Kilifi", "kwale": "Kwale", "mombasa": "Mombasa",
        "taita taveta": "Taita Taveta", "laikipia": "Laikipia", "nyandarua": "Nyandarua", "baringo": "Baringo",
        "elgeyo marakwet": "Elgeyo Marakwet", "west pokot": "West Pokot", "turkana": "Turkana", "samburu": "Samburu",
        "isiolo": "Isiolo", "marsabit": "Marsabit", "garissa": "Garissa", "wajir": "Wajir", "mandera": "Mandera",
        "tana river": "Tana River", "lamu": "Lamu", "tharaka nithi": "Tharaka Nithi", "vihiga": "Vihiga",
    }
    for key, county in county_map.items():
        if key in lowered:
            return county
    return "All Kenya"


def date_bucket(published_at: str) -> str:
    return published_at[:7] if published_at else "unknown"


def compute_post_key(circle: str, title: str, published_at: str) -> str:
    payload = f"{circle.strip().casefold()}|{normalize_text(title)}|{date_bucket(published_at)}"
    return sha256_text(payload)


def desk_label(source_name: str, circle: str) -> str:
    return f"VAYUMA {circle.replace('-', ' ').title()} Desk"


def build_post(record: dict[str, Any], category: str, county: str, circle: str, flair: str) -> dict[str, Any]:
    title = strip_external_links(str(record.get("title", ""))).strip()[:220]
    excerpt = strip_external_links(str(record.get("excerpt", ""))).strip()
    body = " ".join(part for part in (excerpt, title) if part).strip()[:1500]
    published_at = str(record.get("published_at") or record.get("harvested_at") or "").strip()
    post_key = compute_post_key(circle, title, published_at)
    desk = desk_label(str(record.get("source_name", "")), circle)
    image_url = str(record.get("image_url") or "").strip()
    scores = candidate_score(record, category)
    return {
        "post_key": post_key,
        "post_type": "vc_market" if category == "markets" else ("vc_alert" if category == "weather" else "vc_guide"),
        "circle_slug": circle,
        "flair": flair,
        "county_tag": county,
        "title": title,
        "body": body,
        "body_paragraphs": [body] if body else [],
        "search_text": normalize_text(f"{title} {body}")[:1200],
        "image_url": image_url,
        "image_w": 800,
        "image_h": 600,
        "image_color": "#4f7d3a",
        "image_kind": "photo" if image_url else "circle_svg",
        "image_credit": desk if image_url else "",
        "desk_label": desk,
        # Keep traceable attribution in the artifact. Source URLs remain omitted
        # by strip_record_links() and the PHP API continues to enforce its
        # zero-external-link response contract.
        "source_id": str(record.get("_source_id", "")).strip()[:80],
        "source_name": strip_external_links(str(record.get("source_name") or record.get("_source_id") or "").strip())[:120],
        "source_title": strip_external_links(str(record.get("source_title") or title).strip())[:220],
        "source_license_tier": str(record.get("_source_license_tier", "")).strip()[:80],
        "source_type": str(record.get("source_type", "")).strip()[:40],
        "source_published_at": str(record.get("published_at", "")).strip()[:40] or None,
        "ingested_at": str(record.get("harvested_at", "")).strip()[:40] or None,
        "content_hash": sha256_text(normalize_text(f"{circle}|{title}|{body}")),
        "seed_key": f"feed:{post_key}",
        "risk_tier": "A",
        "quality_score": scores["quality_score"],
        "agricultural_relevance": scores["agricultural_relevance"],
        "freshness_score": scores["freshness"],
        "source_reliability_score": scores["source_reliability"],
        "shuffle_bucket": int(post_key[:8], 16) % 64,
        "status": "published",
        "valid_until": None,
        "created_at": published_at,
    }


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--input", type=Path, default=DEFAULT_INPUT)
    parser.add_argument("--output", type=Path, default=DEFAULT_OUTPUT)
    parser.add_argument("--report", type=Path, default=DEFAULT_REPORT)
    parser.add_argument("--source-health", type=Path, default=None, help="fetch stage source health JSON")
    parser.add_argument("--health-output", type=Path, default=None, help="curation-enriched source health JSON")
    parser.add_argument("--target", type=int, default=1005, help="maximum curated post count")
    parser.add_argument("--pool-target", type=int, default=1000, help="maximum rolling candidate pool size")
    parser.add_argument("--pool-output", type=Path, default=DEFAULT_POOL_OUTPUT,
                        help="pool artifact path (JSON object containing pool_meta and posts)")
    parser.add_argument("--min-posts", type=int, default=1,
                        help="fail without writing outputs if fewer unique valid records are curated")
    parser.add_argument("--source-index", type=Path, default=DEFAULT_SOURCE_INDEX,
                        help="sidecar JSON mapping post_key -> canonical source URL + publication metadata")
    parser.add_argument("--dry-run", action="store_true", help="validate and report without writing output")
    args = parser.parse_args(argv)
    if args.min_posts < 1:
        parser.error("--min-posts must be at least 1")
    if not args.input.exists():
        print(f"Input not found: {args.input}. Run fetch_sources.py first.", file=sys.stderr)
        return 1

    source_health: dict[str, Any] = {"generated_at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"), "sources": []}
    if args.source_health and args.source_health.is_file():
        try:
            loaded_health = json.loads(args.source_health.read_text(encoding="utf-8"))
            if isinstance(loaded_health, dict) and isinstance(loaded_health.get("sources"), list):
                source_health = loaded_health
        except json.JSONDecodeError as exc:
            print(f"[error] invalid source health report: {exc}", file=sys.stderr)
            return 1
    source_stats = {str(source.get("id")): source for source in source_health.get("sources", []) if isinstance(source, dict)}

    raw_records: list[dict[str, Any]] = []
    with args.input.open("r", encoding="utf-8") as handle:
        for line_no, line in enumerate(handle, 1):
            if not line.strip():
                continue
            try:
                record = json.loads(line)
            except json.JSONDecodeError as exc:
                print(f"[error] invalid JSON at {args.input}:{line_no}: {exc}", file=sys.stderr)
                return 1
            if isinstance(record, dict):
                raw_records.append(record)

    accepted: list[dict[str, Any]] = []
    source_index: dict[str, dict[str, Any]] = {}
    rejected_duplicate = rejected_invalid = 0
    seen_external_ids: set[str] = set()
    seen_title_hashes: set[str] = set()
    category_counts = {key: 0 for key in QUOTAS}
    for source in source_stats.values():
        source["records_accepted"] = 0
        source.setdefault("records_received", 0)
        source.setdefault("duplicates_rejected", 0)
        source.setdefault("rejected_invalid", 0)
        source.setdefault("rejected_policy", 0)
    # Deterministically rank before quota and duplicate selection; PHP still applies
    # per-user preferences, exposure decay, HMAC jitter, exploration and MMR ordering.
    raw_records = sorted(
        raw_records,
        key=lambda row: candidate_score(row, str(row.get("category", "general"))).get("quality_score", 0.0),
        reverse=True,
    )
    for raw in raw_records:
        source_id = str(raw.get("_source_id", "unknown"))
        stats = source_stats.setdefault(source_id, {
            "id": source_id, "name": str(raw.get("source_name", source_id)),
            "endpoint": str(raw.get("_source_endpoint", "")), "status": "fixture",
            "records_received": 0, "records_accepted": 0, "duplicates_rejected": 0,
            "rejected_invalid": 0, "rejected_policy": 0, "last_successful_fetch": None,
        })
        if stats.get("status") == "fixture":
            stats["records_received"] += 1
        record = strip_record_links(raw)
        if record.get("_public_feed_eligible") is False:
            stats["rejected_policy"] += 1
            continue
        title = str(record.get("title", "")).strip()
        excerpt = str(record.get("excerpt", "")).strip()
        combined = f"{title} {excerpt}".strip()
        if not title or len(normalize_text(combined)) < 12:
            rejected_invalid += 1
            stats["rejected_invalid"] += 1
            continue
        requested_category = str(record.get("category", "")).casefold()
        category = requested_category if requested_category in QUOTAS else detect_category(combined)
        if category == "general":
            category = "peer"
        circle = normalized_circle(record, category)
        title_hash = normalized_title_hash(circle, title)
        external_id = str(record.get("external_id", "")).strip()
        canonical_id = str(record.get("canonical_content_id", external_id)).strip()
        if title_hash in seen_title_hashes or (canonical_id and canonical_id in seen_external_ids):
            rejected_duplicate += 1
            stats["duplicates_rejected"] += 1
            continue
        if category_counts[category] >= QUOTAS[category]:
            continue
        near_dup = any(
            accepted_circle == circle and minhash_similarity(combined, f"{accepted_post['title']} {accepted_post['body']}") >= 0.85
            for accepted_post, accepted_circle in ((p, p["circle_slug"]) for p in accepted)
        )
        if near_dup:
            rejected_duplicate += 1
            stats["duplicates_rejected"] += 1
            continue
        post = build_post(record, category, assign_county(combined), circle, FLAIR_MAP.get(category, "guide"))
        if not post["title"] or not post["body"]:
            rejected_invalid += 1
            stats["rejected_invalid"] += 1
            continue
        # Fail closed on every prohibited reference except image_url, which the
        # refresh stage re-resolves locally (WebP mirror or circle SVG fallback)
        # before publication. An external image URL never reaches the artifact.
        image_ref = str(post.get("image_url", "") or "")
        probe = dict(post)
        if image_ref:
            probe["image_url"] = ""
        if contains_prohibited_reference(probe):
            rejected_invalid += 1
            stats["rejected_invalid"] += 1
            continue
        seen_title_hashes.add(title_hash)
        if canonical_id:
            seen_external_ids.add(canonical_id)
        if external_id:
            seen_external_ids.add(external_id)
        accepted.append(post)
        # Sidecar: keep the canonical source URL + publication metadata out of
        # the zero-link served artifact but durably recorded for attribution,
        # dedup auditing and licence compliance.
        canonical_url = str(raw.get("source_url", "")).strip()
        if canonical_url.startswith(("http://", "https://")):
            source_index[post["post_key"]] = {
                "source_id": post["source_id"] or str(raw.get("_source_id", "")).strip(),
                "source_name": post["source_name"],
                "canonical_url": canonical_url,
                "source_title": post["source_title"],
                "published_at": post["source_published_at"],
                "license_tier": post["source_license_tier"] or "metadata_review_required",
                "ingested_at": post["ingested_at"],
            }
        stats["records_accepted"] += 1
        category_counts[category] += 1
        if len(accepted) >= args.target:
            break

    source_health["generated_at"] = datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
    source_health["total_records_accepted"] = len(accepted)
    source_health["total_duplicates_rejected"] = rejected_duplicate
    source_health["total_rejected_invalid"] = rejected_invalid
    source_health["sources"] = sorted(source_stats.values(), key=lambda item: str(item.get("id", "")))
    health_output = args.health_output or args.report.with_name("community_feed_source_health.json")
    if not args.dry_run:
        atomic_write_text(health_output, json.dumps(source_health, indent=2, ensure_ascii=False))
    if len(accepted) < args.min_posts:
        print(f"[error] only {len(accepted)} eligible unique source posts; minimum required is {args.min_posts}. Existing feed artifacts were left untouched; source health: {health_output}", file=sys.stderr)
        return 1
    print(f"Curated {len(accepted)} source posts (rejected {rejected_duplicate} duplicates; {rejected_invalid} invalid)")
    if args.dry_run:
        return 0

    output_text = "".join(json.dumps(post, ensure_ascii=False) + "\n" for post in accepted[:args.target])
    atomic_write_text(args.output, output_text)
    pool_posts = accepted[:args.pool_target]
    generated_at = datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
    pool_meta = {
        "generated_at": generated_at,
        "pool_size": len(pool_posts),
        "pool_target": args.pool_target,
        "cursor_version": sha256_text(f"{len(pool_posts)}|{args.pool_target}|{generated_at[:10]}")[:16],
        "category_counts": category_counts,
        "rejected_duplicates": rejected_duplicate,
        "rejected_invalid": rejected_invalid,
        "input_records": len(raw_records),
        "zero_link_enforced": True,
    }
    atomic_write_text(args.pool_output, json.dumps({"pool_meta": pool_meta, "posts": pool_posts}, ensure_ascii=False))
    atomic_write_text(args.source_index, json.dumps({
        "generated_at": generated_at,
        "note": "Sidecar only: canonical source links are never serialized into served feed artifacts.",
        "entries": source_index,
    }, indent=2, ensure_ascii=False))
    report = {
        "total_posts": len(accepted), "target": args.target,
        "rejected_duplicates": rejected_duplicate, "rejected_invalid": rejected_invalid,
        "category_counts": category_counts, "input_records": len(raw_records),
        "output_file": str(args.output), "zero_link_enforced": True,
        "source_health": source_health,
        "source_health_file": str(health_output),
    }
    atomic_write_text(args.report, json.dumps(report, indent=2, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())