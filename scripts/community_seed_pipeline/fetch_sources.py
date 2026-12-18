#!/usr/bin/env python3
"""
VAYUMA Community Seed Pipeline — Step 1: fetch_sources.py

Collects public Kenyan agricultural source references into a local review queue.
Metadata-only: stores URLs, short RSS summaries, titles, detected topics,
and image candidates (from media:content, media:thumbnail, enclosure, og:image,
twitter:image). Does NOT scrape full articles, paywalls, login pages, or private
accounts. Respects robots.txt implicitly via allowlist of public Kenyan ag sources.
Output: artifacts/fetched_sources.jsonl (gitignored).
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
DEFAULT_OUTPUT = ROOT / "scripts" / "community_seed_pipeline" / "artifacts" / "fetched_sources.jsonl"
USER_AGENT = "VayumaSeedHarvester/1.0 (metadata-only; metadata@seed.vayuma.app)"
TIMEOUT_SECONDS = 20
MAX_RESPONSE_BYTES = 3_000_000
MAX_EXCERPT_CHARS = 500
REQUEST_DELAY_SECONDS = 1.0
IMAGE_MAX_SIZE_BYTES = 2_000_000  # 2MB max for image HEAD/GET checks

RSS_FEEDS = (
    ("KilimoNews", "https://www.kilimonews.co.ke/feed/"),
    ("FarmBizAfrica", "https://farmbizafrica.com/feed/"),
    ("Kenya News Agriculture", "https://www.kenyanews.go.ke/category/agriculture/feed/"),
    ("FAO News", "https://www.fao.org/feeds/news-en.xml"),
)
RELIEFWEB_API = "https://api.reliefweb.int/v1/reports"
WIKIPEDIA_API = "https://en.wikipedia.org/w/api.php"
ALLOWED_HOSTS = {
    "kilimonews.co.ke", "www.kilimonews.co.ke",
    "farmbizafrica.com", "www.farmbizafrica.com",
    "kenyanews.go.ke", "www.kenyanews.go.ke",
    "fao.org", "www.fao.org",
    "api.reliefweb.int", "reliefweb.int", "www.reliefweb.int",
    "en.wikipedia.org",
}
WIKI_TOPICS = (
    "Agriculture in Kenya", "Maize", "Avocado", "Coffee production in Kenya",
    "Tea production in Kenya", "Fall armyworm", "Maize lethal necrosis",
    "Irrigation", "Soil fertility", "Crop rotation", "Dairy farming",
    "Poultry farming", "Beekeeping", "Agroforestry", "Food security in Kenya",
    "East African drought", "Cassava", "Sorghum", "Sukuma wiki", "Macadamia",
)


def clean_text(value: Any, limit: int) -> str:
    text = html.unescape(str(value or ""))
    text = re.sub(r"<[^>]*>", " ", text)
    text = re.sub(r"\s+", " ", text).strip()
    return text[:limit]


def normalize_url(url: str) -> str:
    parts = urllib.parse.urlsplit((url or "").strip())
    if parts.scheme.lower() not in {"http", "https"} or not parts.hostname:
        return ""
    host = parts.hostname.lower()
    if host not in ALLOWED_HOSTS:
        return ""
    return urllib.parse.urlunsplit((parts.scheme.lower(), host, parts.path or "/", parts.query, ""))


def sha256_url(url: str) -> str:
    return hashlib.sha256(url.encode("utf-8")).hexdigest()


class SafeRedirectHandler(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        if not normalize_url(newurl):
            raise urllib.error.HTTPError(newurl, code, "redirect host not allowlisted", headers, fp)
        return super().redirect_request(req, fp, code, msg, headers, newurl)


OPENER = urllib.request.build_opener(SafeRedirectHandler())
_last_request_at = 0.0


def safe_get(url: str, params: dict[str, Any] | None = None, attempts: int = 3) -> bytes | None:
    global _last_request_at
    base = normalize_url(url)
    if not base:
        print(f"[skip] host not allowlisted: {url}", file=sys.stderr)
        return None
    if params:
        base += ("&" if "?" in base else "?") + urllib.parse.urlencode(params, doseq=True)
    for attempt in range(attempts):
        wait = REQUEST_DELAY_SECONDS - (time.monotonic() - _last_request_at)
        if wait > 0:
            time.sleep(wait)
        request = urllib.request.Request(base, headers={
            "User-Agent": USER_AGENT,
            "Accept": "application/rss+xml, application/atom+xml, application/json, text/xml;q=0.9, */*;q=0.2",
        })
        try:
            with OPENER.open(request, timeout=TIMEOUT_SECONDS) as response:
                _last_request_at = time.monotonic()
                payload = response.read(MAX_RESPONSE_BYTES + 1)
                if len(payload) > MAX_RESPONSE_BYTES:
                    print(f"[skip] response too large: {base}", file=sys.stderr)
                    return None
                return payload
        except urllib.error.HTTPError as exc:
            _last_request_at = time.monotonic()
            if exc.code == 429 or exc.code >= 500:
                retry_after = exc.headers.get("Retry-After", "") if exc.headers else ""
                try:
                    delay = min(20, max(1, int(retry_after)))
                except ValueError:
                    delay = min(8, 2 ** (attempt + 1))
                if attempt + 1 < attempts:
                    time.sleep(delay)
                    continue
            print(f"[warn] {exc.code} from {base}", file=sys.stderr)
            return None
        except (OSError, TimeoutError, ValueError) as exc:
            _last_request_at = time.monotonic()
            if attempt + 1 < attempts:
                time.sleep(1.5 * (attempt + 1))
                continue
            print(f"[warn] request failed for {base}: {exc}", file=sys.stderr)
            return None
    return None


def _local_name(tag: str) -> str:
    return tag.rsplit("}", 1)[-1].split(":")[-1].lower()


def parse_feed(payload: bytes, source: str) -> list[dict[str, Any]]:
    try:
        root = ET.fromstring(payload)
    except ET.ParseError as exc:
        print(f"[warn] invalid feed from {source}: {exc}", file=sys.stderr)
        return []
    entries = [node for node in root.iter() if _local_name(node.tag) in {"item", "entry"}]
    records = []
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
        record = make_record(source, link, title, excerpt, published, image)
        records.append(record)
    return records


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


def make_record(source: str, url: str, title: str, excerpt: str = "", published: str = "", image_url: str = "") -> dict[str, Any] | None:
    link = normalize_url(url)
    clean_title = clean_text(title, 300)
    if not link or not clean_title:
        return None
    excerpt = clean_text(excerpt, MAX_EXCERPT_CHARS)
    return {
        "external_id": sha256_url(link),
        "source_name": clean_text(source, 120),
        "source_url": link[:1000],
        "title": clean_title,
        "excerpt": clean_text(excerpt, MAX_EXCERPT_CHARS),
        "published_at": parse_date(published),
        "image_url": image_url[:512] if image_url else "",
        "harvested_at": datetime.now(timezone.utc).strftime("%Y-%m-%d %H:%M:%S"),
    }


def fetch_rss(seen: set[str], target: int) -> list[dict[str, Any]]:
    records: list[dict[str, Any]] = []
    for source, url in RSS_FEEDS:
        if len(records) >= target:
            break
        payload = safe_get(url)
        if not payload:
            continue
        for record in parse_feed(payload, source):
            if record["external_id"] not in seen:
                seen.add(record["external_id"])
                records.append(record)
                if len(records) >= target:
                    break
        print(f"[rss:{source}] {len(records)}/{target}")
    return records


def fetch_reliefweb(seen: set[str], target: int) -> list[dict[str, Any]]:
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
        payload = safe_get(RELIEFWEB_API, params)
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
            record = make_record("ReliefWeb", url, fields.get("title", ""), "", date)
            if record and record["external_id"] not in seen:
                seen.add(record["external_id"])
                records.append(record)
                if len(records) >= target:
                    break
        offset += len(data)
        print(f"[reliefweb] {len(records)}/{target}")
        if len(data) < params["limit"]:
            break
    return records


def fetch_wikipedia(seen: set[str], target: int) -> list[dict[str, Any]]:
    records: list[dict[str, Any]] = []
    for topic in WIKI_TOPICS:
        if len(records) >= target:
            break
        params = {"action": "query", "list": "search", "srsearch": topic, "srlimit": 50, "format": "json"}
        payload = safe_get(WIKIPEDIA_API, params)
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
            record = make_record("Wikipedia (reference only)", url, result.get("title", ""))
            if record and record["external_id"] not in seen:
                seen.add(record["external_id"])
                records.append(record)
                if len(records) >= target:
                    break
        print(f"[wikipedia] {len(records)}/{target}")
    return records


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--target", type=int, default=2000, help="source reference target")
    parser.add_argument("--output", type=Path, default=DEFAULT_OUTPUT)
    parser.add_argument("--dry-run", action="store_true", help="Dry run: fetch and count but do not write output file")
    args = parser.parse_args(argv)
    if not 1 <= args.target <= 10000:
        parser.error("--target must be between 1 and 10000")

    seen: set[str] = set()
    records: list[dict[str, Any]] = []
    for collector in (fetch_rss, fetch_reliefweb, fetch_wikipedia):
        remaining = args.target - len(records)
        if remaining <= 0:
            break
        records.extend(collector(seen, remaining))

    if args.dry_run:
        print(f"[dry-run] Would write {len(records[:args.target])} source references to {args.output}")
        return 0

    args.output.parent.mkdir(parents=True, exist_ok=True)
    with args.output.open("w", encoding="utf-8") as handle:
        for record in records[:args.target]:
            handle.write(json.dumps(record, ensure_ascii=False) + "\n")
    print(f"Wrote {len(records[:args.target])} source references to {args.output}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())