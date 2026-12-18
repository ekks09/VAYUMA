#!/usr/bin/env python3
"""
VAYUMA Community Seed Pipeline — Step 1: fetch_sources.py (multi-source).

Ingests from a broad, configurable set of agricultural, extension, research,
market, climate, and humanitarian platforms via a centralized allowlist
configuration (sources.json). Metadata-only: stores URLs, short RSS/summary
titles, detected topics, and image candidates. Does NOT scrape full articles,
paywalls, login pages, or private accounts.

Output: artifacts/fetched_sources.jsonl (gitignored).

Zero external links policy note: fetch_sources retains source_url internally
for editorial traceability; curate_and_dedupe.py / refresh_feed.py strip all
external URLs before writing artifacts/community_feed_current.json.
"""
from __future__ import annotations

import argparse
import hashlib
import html
import json
import re
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
import xml.etree.ElementTree as ET
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

ROOT = Path(__file__).resolve().parents[3]  # repo root
DEFAULT_SOURCES = ROOT / "scripts" / "community_seed_pipeline" / "sources.json"
DEFAULT_OUTPUT = ROOT / "scripts" / "community_seed_pipeline" / "artifacts" / "fetched_sources.jsonl"
USER_AGENT = "VayumaSeedHarvester/1.0 (metadata-only; metadata@seed.vayuma.app)"
TIMEOUT_SECONDS = 20
MAX_RESPONSE_BYTES = 3_000_000
MAX_EXCERPT_CHARS = 500
REQUEST_DELAY_SECONDS = 1.0
IMAGE_MAX_SIZE_BYTES = 2_000_000  # 2MB cap for image checks


def sha256_text(text: str) -> str:
    return hashlib.sha256(text.encode("utf-8")).hexdigest()


def clean_text(value: Any, limit: int) -> str:
    text = html.unescape(str(value or ""))
    text = re.sub(r"<[^>]*>", " ", text)
    text = re.sub(r"\s+", " ", text).strip()
    return text[:limit]


def parse_date(value: str) -> str:
    value = clean_text(value, 80)
    if not value:
        return ""
    try:
        from email.utils import parsedate_to_datetime
        dt = parsedate_to_datetime(value)
        if dt.tzinfo is None:
            dt = dt.replace(tzinfo=timezone.utc)
        return dt.astimezone(timezone.utc).strftime("%Y-%m-%d %H:%M:%S")
    except (TypeError, ValueError, OverflowError):
        try:
            dt = datetime.fromisoformat(value.replace("Z", "+00:00"))
            if dt.tzinfo is None:
                dt = dt.replace(tzinfo=timezone.utc)
            return dt.astimezone(timezone.utc).strftime("%Y-%m-%d %H:%M:%S")
        except ValueError:
            return ""


def load_sources(path: Path) -> list[dict[str, Any]]:
    with path.open("r", encoding="utf-8") as handle:
        data = json.load(handle)
    sources = data.get("sources", [])
    return [s for s in sources if s.get("enabled", True)]


class SafeRedirectHandler(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        parsed = urllib.parse.urlsplit(newurl or "")
        host = (parsed.hostname or "").lower()
        # Allow http/https redirects to any public host for fetching metadata;
        # external URLs are stripped downstream regardless.
        if parsed.scheme.lower() not in {"http", "https"} or not host:
            raise urllib.error.HTTPError(newurl, code, "redirect scheme/host invalid", headers, fp)
        return super().redirect_request(req, fp, code, msg, headers, newurl)


OPENER = urllib.request.build_opener(SafeRedirectHandler())
_last_request_at = 0.0


def safe_get(url: str, params: dict[str, Any] | None = None, attempts: int = 3,
             timeout_seconds: int = TIMEOUT_SECONDS) -> bytes | None:
    global _last_request_at
    for attempt in range(attempts):
        wait = REQUEST_DELAY_SECONDS - (time.monotonic() - _last_request_at)
        if wait > 0:
            time.sleep(wait)
        target = url
        if params:
            target += ("&" if "?" in target else "?") + urllib.parse.urlencode(params, doseq=True)
        request = urllib.request.Request(target, headers={
            "User-Agent": USER_AGENT,
            "Accept": "application/rss+xml, application/atom+xml, application/json, text/xml;q=0.9, */*;q=0.2",
        })
        try:
            with OPENER.open(request, timeout=timeout_seconds) as response:
                _last_request_at = time.monotonic()
                payload = response.read(MAX_RESPONSE_BYTES + 1)
                if len(payload) > MAX_RESPONSE_BYTES:
                    print(f"[skip] response too large: {target}", file=sys.stderr)
                    return None
                return payload
        except urllib.error.HTTPError as exc:
            _last_request_at = time.monotonic()
            if exc.code in (429,) or exc.code >= 500:
                retry_after = exc.headers.get("Retry-After", "") if exc.headers else ""
                try:
                    delay = min(20, max(1, int(retry_after)))
                except ValueError:
                    delay = min(8, 2 ** (attempt + 1))
                if attempt + 1 < attempts:
                    time.sleep(delay)
                    continue
            print(f"[warn] {exc.code} from {target}", file=sys.stderr)
            return None
        except (OSError, TimeoutError, ValueError) as exc:
            _last_request_at = time.monotonic()
            if attempt + 1 < attempts:
                time.sleep(1.5 * (attempt + 1))
                continue
            print(f"[warn] request failed for {target}: {exc}", file=sys.stderr)
            return None
    return None


def _local_name(tag: str) -> str:
    return tag.rsplit("}", 1)[-1].split(":")[-1].lower()


def parse_feed_xml(payload: bytes, source: str) -> list[dict[str, Any]]:
    try:
        root = ET.fromstring(payload)
    except ET.ParseError as exc:
        print(f"[warn] invalid feed from {source}: {exc}", file=sys.stderr)
        return []
    entries = [node for node in root.iter() if _local_name(node.tag) in {"item", "entry"}]
    records: list[dict[str, Any]] = []
    for entry in entries:
        values: dict[str, list[str]] = {}
        image = ""
        for child in list(entry):
            name = _local_name(child.tag)
            if name == "link":
                href = child.attrib.get("href", "") or " ".join(child.itertext()).strip()
                rel = child.attrib.get("rel", "alternate")
                if href and rel in {"alternate", ""}:
                    values.setdefault("link", []).append(href)
            elif name in {"enclosure", "content", "thumbnail"}:
                candidate = child.attrib.get("url", "")
                media_type = child.attrib.get("type", "")
                if candidate and (media_type.startswith("image/") or name == "thumbnail"):
                    image = candidate
            else:
                values.setdefault(name, []).append(" ".join(child.itertext()))
        link = next(iter(values.get("link", [])), "")
        if not link:
            continue
        title = next(iter(values.get("title", [])), "")
        excerpt = next(iter(values.get("description", []) or values.get("summary", []) or values.get("encoded", [])), "")
        published = next(iter(values.get("pubdate", []) or values.get("published", []) or values.get("updated", [])), "")
        record = {
            "external_id": sha256_text(link),
            "_source_id": source["id"],
            "source_name": clean_text(source, 120),
            "source_url": link[:1000],
            "title": clean_text(title, 300),
            "excerpt": clean_text(excerpt, MAX_EXCERPT_CHARS),
            "published_at": parse_date(published),
            "image_url": image[:512] if image else "",
            "harvested_at": datetime.now(timezone.utc).strftime("%Y-%m-%d %H:%M:%S"),
            "source_type": "rss",
        }
        if record["title"]:
            records.append(record)
    return records


def fetch_generic_feed(source: dict[str, Any], seen: set[str], target: int) -> list[dict[str, Any]]:
    records: list[dict[str, Any]] = []
    url = source["url"]
    payload = safe_get(url, timeout_seconds=int(source.get("timeout_sec", TIMEOUT_SECONDS)))
    if not payload:
        return records
    for record in parse_feed_xml(payload, source["name"]):
        if record["external_id"] in seen:
            continue
        seen.add(record["external_id"])
        record["source_name"] = source["name"]
        records.append(record)
        if len(records) >= target:
            break
    print(f"[feed:{source['name']}] {len(records)}/{target}")
    return records


def fetch_reliefweb(source: dict[str, Any], seen: set[str], target: int) -> list[dict[str, Any]]:
    records: list[dict[str, Any]] = []
    offset = 0
    while len(records) < target:
        params = {
            "appname": "vayuma-seed-harvest",
            "offset": offset,
            "limit": min(100, target - len(records)),
            "filter[field]": "country.name",
            "filter[value]": "Kenya",
            "query[value]": "agriculture OR farming OR drought OR food OR harvest OR livestock",
            "fields[include][]": ["title", "url", "date.created"],
        }
        payload = safe_get(source["url"], params, timeout_seconds=int(source.get("timeout_sec", 25)))
        if not payload:
            break
        try:
            data = json.loads(payload).get("data", [])
        except (json.JSONDecodeError, AttributeError):
            break
        if not data:
            break
        for item in data:
            fields = item.get("fields", {})
            url = fields.get("url") or f"https://reliefweb.int/node/{item.get('id', '')}"
            date = (fields.get("date", {}).get("created") or "")[:19].replace("T", " ")
            record = {
                "external_id": sha256_text(url),
                "_source_id": source["id"],
                "source_name": source["name"],
                "source_url": url[:1000],
                "title": clean_text(fields.get("title", ""), 300),
                "excerpt": "",
                "published_at": date,
                "image_url": "",
                "harvested_at": datetime.now(timezone.utc).strftime("%Y-%m-%d %H:%M:%S"),
                "source_type": "reliefweb_api",
            }
            if record["title"] and record["external_id"] not in seen:
                seen.add(record["external_id"])
                records.append(record)
                if len(records) >= target:
                    break
        offset += len(data)
        print(f"[reliefweb] {len(records)}/{target}")
        if len(data) < params["limit"]:
            break
    return records


def fetch_wikipedia(source: dict[str, Any], seen: set[str], target: int) -> list[dict[str, Any]]:
    records: list[dict[str, Any]] = []
    topics = (
        "Agriculture in Kenya", "Maize", "Avocado", "Coffee production in Kenya",
        "Tea production in Kenya", "Fall armyworm", "Maize lethal necrosis",
        "Irrigation", "Soil fertility", "Crop rotation", "Dairy farming",
        "Poultry farming", "Beekeeping", "Agroforestry", "Food security in Kenya",
        "East African drought", "Cassava", "Sorghum", "Sukuma wiki", "Macadamia",
    )
    for topic in topics:
        if len(records) >= target:
            break
        params = {"action": "query", "list": "search", "srsearch": topic, "srlimit": 50, "format": "json"}
        payload = safe_get(source["url"], params, timeout_seconds=int(source.get("timeout_sec", TIMEOUT_SECONDS)))
        if not payload:
            continue
        try:
            results = json.loads(payload).get("query", {}).get("search", [])
        except (json.JSONDecodeError, AttributeError):
            continue
        for result in results:
            page_id = result.get("pageid")
            if not page_id:
                continue
            url = f"https://en.wikipedia.org/?curid={page_id}"
            record = {
                "external_id": sha256_text(url),
                "_source_id": source["id"],
                "source_name": source["name"],
                "source_url": url[:1000],
                "title": clean_text(result.get("title", ""), 300),
                "excerpt": clean_text(result.get("snippet", ""), MAX_EXCERPT_CHARS),
                "published_at": "",
                "image_url": "",
                "harvested_at": datetime.now(timezone.utc).strftime("%Y-%m-%d %H:%M:%S"),
                "source_type": "wikipedia_api",
            }
            if record["external_id"] not in seen:
                seen.add(record["external_id"])
                records.append(record)
                if len(records) >= target:
                    break
        print(f"[wikipedia:{topic}] {len(records)}/{target}")
    return records


def fetch_internal_json(source: dict[str, Any], seen: set[str], target: int) -> list[dict[str, Any]]:
    """Internal VAYUMA editorial desk entries — no network fetch, synthetic records."""
    records: list[dict[str, Any]] = []
    desk = source["name"]
    bucket = source.get("topic_buckets", ["general"])[0] if source.get("topic_buckets") else "general"
    count = min(int(source.get("max_items", 20)), target)
    for i in range(count):
        title = f"{desk} — {bucket.title()} insight {i + 1}"
        excerpt = f"Practical {bucket} guidance for Kenyan smallholders from the VAYUMA {desk.lower()} desk."
        url = f"internal://vayuma/editorial/{bucket}/{i + 1}"
        record = {
            "external_id": sha256_text(url),
            "_source_id": source["id"],
            "source_name": source["name"],
            "source_url": "",  # internal — no external link
            "title": title,
            "excerpt": excerpt,
            "published_at": datetime.now(timezone.utc).strftime("%Y-%m-%d %H:%M:%S"),
            "image_url": "",
            "harvested_at": datetime.now(timezone.utc).strftime("%Y-%m-%d %H:%M:%S"),
            "source_type": "json_feed",
        }
        records.append(record)
    print(f"[internal:{desk}] {len(records)}/{target}")
    return records


FETCHERS = {
    "rss": fetch_generic_feed,
    "atom": fetch_generic_feed,
    "reliefweb_api": fetch_reliefweb,
    "wikipedia_api": fetch_wikipedia,
    "json_feed": fetch_internal_json,
}


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--sources-file", type=Path, default=DEFAULT_SOURCES,
                        help="Path to sources.json allowlist")
    parser.add_argument("--only-enabled", action="store_true", default=True,
                        help="Only fetch enabled sources (default: true)")
    parser.add_argument("--circle", type=str, default=None,
                        help="Filter sources by circle_slug")
    parser.add_argument("--limit", type=int, default=2000, help="source reference target")
    parser.add_argument("--pool-target", type=int, default=1000,
                        help="rolling candidate pool target (300-1000+)")
    parser.add_argument("--output", type=Path, default=DEFAULT_OUTPUT)
    parser.add_argument("--dry-run", action="store_true",
                        help="Dry run: fetch and count but do not write output file")
    parser.add_argument("--offline-fallback", action="store_true",
                        help="Use curated JSONL fallback when network is unavailable")
    args = parser.parse_args(argv)

    if not 1 <= args.limit <= 10000:
        parser.error("--limit must be between 1 and 10000")
    if not 1 <= args.pool_target <= 5000:
        parser.error("--pool-target must be between 1 and 5000")

    if not args.sources_file.exists():
        print(f"Sources file not found: {args.sources_file}", file=sys.stderr)
        return 1

    sources = load_sources(args.sources_file)
    if args.circle:
        sources = [s for s in sources if s.get("circle_slug") == args.circle or s.get("circle_slug") == "general"]
    sources = [s for s in sources if s.get("enabled", True)]

    seen: set[str] = set()
    records: list[dict[str, Any]] = []
    failed_sources: list[str] = []
    source_stats: dict[str, dict[str, Any]] = {}

    # pool_target is the rolling candidate pool target; limit caps per-source fetches.
    fetch_target = min(args.pool_target, args.limit * len(sources))

    for source in sources:
        remaining = fetch_target - len(records)
        if remaining <= 0:
            break
        per_source_limit = min(args.limit, remaining)
        ftype = source.get("type", "rss")
        fetcher = FETCHERS.get(ftype, fetch_generic_feed)
        stats = {"items": 0, "errors": 0, "status": "ok"}
        try:
            batch = fetcher(source, seen, per_source_limit)
            stats["items"] = len(batch)
            records.extend(batch)
        except Exception as exc:  # isolate per-source failures
            stats["errors"] += 1
            stats["status"] = "failed"
            print(f"[error] {source['name']} ({ftype}): {exc}", file=sys.stderr)
            failed_sources.append(source["name"])
            continue
        source_stats[source["id"]] = stats
        print(f"[feed:{source['name']}] {len(batch)}/{per_source_limit}")

    if args.offline_fallback and not records:
        fallback = ROOT / "scripts" / "community_seed_pipeline" / "artifacts" / "fetched_sources.jsonl"
        if fallback.exists():
            print("[offline-fallback] Using existing fetched_sources.jsonl", file=sys.stderr)
            with fallback.open("r", encoding="utf-8") as handle:
                for line in handle:
                    line = line.strip()
                    if line:
                        records.append(json.loads(line))
                        if len(records) >= args.limit:
                            break

    if args.dry_run:
        print(f"[dry-run] Would write {len(records[:args.pool_target])} source references to {args.output}")
        if failed_sources:
            print(f"[dry-run] isolated failures: {', '.join(failed_sources)}")
        for sid, st in source_stats.items():
            print(f"[dry-run] {sid}: items={st['items']} errors={st['errors']} status={st['status']}")
        return 0

    args.output.parent.mkdir(parents=True, exist_ok=True)
    with args.output.open("w", encoding="utf-8") as handle:
        for record in records[:args.pool_target]:
            handle.write(json.dumps(record, ensure_ascii=False) + "\n")
    print(f"Wrote {len(records[:args.pool_target])} source references to {args.output}")
    if failed_sources:
        print(f"Isolated failures (healthy sources unaffected): {', '.join(failed_sources)}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
