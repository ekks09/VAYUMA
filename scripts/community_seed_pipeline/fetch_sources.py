#!/usr/bin/env python3
"""Fetch explicitly configured public agricultural source metadata.

This is a source indexer, not a scraper: it reads RSS/Atom metadata, the
ReliefWeb report API, or explicitly enabled KAMIS HTML tables. It never
follows article links or downloads source images. Weather model providers
(for example Open-Meteo) are deliberately NOT Community post sources —
weather data stays in the app's weather features. Every run emits
per-source health, retry, record, and last-success fields.

TLS: every fetch verifies the publisher strictly against the certifi CA
bundle (see ``pipeline_tls.py``); the manifest can never switch verification
off. A publisher serving an incomplete chain is repaired with a per-source
``ssl_ca_bundle`` PEM, and ``failure_severity: degrade`` keeps that one
publisher from failing an otherwise healthy scheduled run.
"""
from __future__ import annotations

import argparse
import hashlib
import html
import json
import math
import os
import random
import re
import ssl
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import xml.etree.ElementTree as ET
from datetime import datetime, timezone
from email.utils import parsedate_to_datetime
from html.parser import HTMLParser
from pathlib import Path
from typing import Any

from link_safety import redact_urls
from pipeline_tls import (
    CA_BUNDLE_ENV,
    TlsPolicyError,
    build_client_context,
    is_ssl_verification_error,
    policy_summary,
    ssl_remediation_hint,
    validate_source_tls_keys,
)

PIPELINE = Path(__file__).resolve().parent
ROOT = PIPELINE.parents[1]
DEFAULT_SOURCES = PIPELINE / "sources.json"
DEFAULT_OUTPUT = PIPELINE / "artifacts" / "fetched_sources.jsonl"
USER_AGENT = "VayumaCommunitySourceIndex/2.0 (metadata-only; contact: community@vayuma.app)"
MAX_RESPONSE_BYTES = 3_000_000
MAX_EXCERPT_CHARS = 500
REQUEST_DELAY_SECONDS = 1.0
TRACKING_PARAMS = {"fbclid", "gclid", "mc_cid", "mc_eid"}


def utc_now() -> str:
    return datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


# Permanently broken configuration: re-hitting these every run is pointless.
PERMANENT_HTTP_STATUSES = {400, 401, 403, 404, 410, 451}


def failure_cooldown_seconds(consecutive_failures: int, http_status: int | None) -> int:
    """Circuit-breaker window after a failed attempt.

    Permanent 4xx configuration errors cool down for 12 hours. Transient
    failures retry on the next scheduled run for the first failure, then back
    off (30m, 1h, 2h, 4h, capped at 6h) so a persistently failing provider
    is never hammered while healthy providers keep running every cycle.
    """
    if http_status in PERMANENT_HTTP_STATUSES:
        return 43200
    if consecutive_failures <= 1:
        return 0
    return min(21600, 1800 * (2 ** (consecutive_failures - 2)))


def cooldown_until(previous: dict[str, Any]) -> float | None:
    """Epoch time until which a source must not be re-attempted, or None."""
    if str(previous.get("status") or "") not in ("failed", "degraded"):
        return None
    explicit_retry = previous.get("next_retry_at")
    if explicit_retry:
        try:
            retry_dt = datetime.fromisoformat(str(explicit_retry).replace("Z", "+00:00"))
            if retry_dt.tzinfo is None:
                retry_dt = retry_dt.replace(tzinfo=timezone.utc)
            retry_epoch = retry_dt.timestamp()
            if retry_epoch > time.time():
                return retry_epoch
        except (ValueError, TypeError, OverflowError):
            pass
    try:
        last_attempt = datetime.strptime(str(previous.get("last_attempt_at")),
                                         "%Y-%m-%dT%H:%M:%SZ").replace(tzinfo=timezone.utc).timestamp()
    except (ValueError, TypeError):
        return None
    try:
        consecutive = max(1, int(previous.get("consecutive_failures") or 1))
    except (TypeError, ValueError):
        consecutive = 1
    raw_status = previous.get("last_http_status")
    try:
        http_status = int(raw_status) if raw_status is not None else None
    except (TypeError, ValueError):
        http_status = None
    cooldown = failure_cooldown_seconds(consecutive, http_status)
    if cooldown <= 0:
        return None
    return last_attempt + cooldown


def iso_at(epoch: float) -> str:
    return datetime.fromtimestamp(epoch, timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def compute_overall(health: dict[str, Any], attempted_ids: set[str]) -> str:
    """Overall ingestion state from actual provider health and content.

    healthy   — content arrived and no attempted provider failed or cooled down
    degraded  — content arrived with some providers down, OR fetches succeeded
                but yielded no new content (a truthful 'no new content' run)
    unavailable — no attempted provider produced any records this run

    ``degraded`` rows (a failure declared non-blocking through
    ``failure_severity: degrade`` in the manifest) count as a provider being
    down for the overall state — the feed says so honestly — but they never
    fail a run the way a ``failed``/``cooldown`` row does.
    """
    attempted = [row for row in health.get("sources", [])
                 if isinstance(row, dict) and row.get("id") in attempted_ids]
    ok_rows = [row for row in attempted if row.get("status") in ("ok", "empty", "unchanged")]
    down_rows = [row for row in attempted if row.get("status") in ("failed", "cooldown", "degraded")]
    records = int(health.get("total_records_ingested") or 0)
    if records > 0 and not down_rows:
        return "healthy"
    if records > 0:
        return "degraded"
    if ok_rows:
        return "degraded"
    return "unavailable"


def classify_failure(exc: BaseException) -> str:
    """Coarse failure taxonomy for the health report and the admin screen."""
    text = f"{type(exc).__name__}: {exc}"
    if isinstance(exc, ssl.SSLCertVerificationError) or is_ssl_verification_error(text):
        return "ssl_certificate"
    if isinstance(exc, urllib.error.HTTPError):
        return "http_status"
    if isinstance(exc, SourceNotModified):
        return "not_modified"
    if isinstance(exc, ET.ParseError) or "invalid RSS" in text or "invalid ReliefWeb" in text:
        return "parse"
    if isinstance(exc, (TimeoutError,)) or "timed out" in text.lower():
        return "timeout"
    if isinstance(exc, urllib.error.URLError) or isinstance(exc, OSError):
        return "network"
    if "allowed_hosts" in text or "policy" in text.lower():
        return "policy"
    return "unknown"


def sha256_text(text: str) -> str:
    return hashlib.sha256(text.encode("utf-8")).hexdigest()


def canonical_url(url: str) -> str:
    parts = urllib.parse.urlsplit((url or "").strip())
    if parts.scheme.lower() not in {"http", "https"} or not parts.hostname:
        return ""
    host = parts.hostname.lower()
    path = re.sub(r"/{2,}", "/", parts.path or "/")
    if path != "/":
        path = path.rstrip("/")
    query = [(key, value) for key, value in urllib.parse.parse_qsl(parts.query, keep_blank_values=True)
             if not key.lower().startswith("utm_") and key.lower() not in TRACKING_PARAMS]
    query.sort()
    return urllib.parse.urlunsplit((parts.scheme.lower(), host, path,
                                    urllib.parse.urlencode(query, doseq=True), ""))


def clean_text(value: Any, limit: int) -> str:
    text = html.unescape(str(value or ""))
    text = re.sub(r"<[^>]*>", " ", text)
    return re.sub(r"\s+", " ", text).strip()[:limit]


def parse_date(value: str) -> str:
    value = clean_text(value, 100)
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


def load_manifest(path: Path) -> dict[str, Any]:
    data = json.loads(path.read_text(encoding="utf-8"))
    if not isinstance(data, dict) or not isinstance(data.get("sources"), list):
        raise ValueError("source manifest must contain a sources array")
    if data.get("cdn_fallback_enabled") is not False or data.get("image_cdn_allowlist") != []:
        raise ValueError("CDN fallback must be false and image_cdn_allowlist must be empty")
    ids: set[str] = set()
    reliability_classes = data.get("source_reliability_classes", {})
    required = ("name", "endpoint", "type", "parser", "enabled", "category_map",
                "localization", "timeout_sec", "retry_attempts", "retry_backoff_sec", "reliability_class")
    for source in data["sources"]:
        if not isinstance(source, dict) or any(key not in source for key in required):
            raise ValueError("every source must declare endpoint/parser/status/category/localization/timeouts/retries")
        sid = str(source.get("id", ""))
        if not re.fullmatch(r"[a-z0-9_-]{1,64}", sid) or sid in ids:
            raise ValueError(f"invalid or duplicate source id {sid!r}")
        ids.add(sid)
        if source.get("reliability_class") not in reliability_classes:
            raise ValueError(f"unknown source reliability class for {sid}")
        if source.get("allow_cdn_fallback") is not False or source.get("image_fallback") != "local_circle_svg":
            raise ValueError(f"unsafe media policy on source {sid}")
        if source.get("allow_image_mirror") and source.get("image_mirror_format") != "webp":
            raise ValueError(f"mirrorable source {sid} must explicitly select WebP")
        if not isinstance(source["enabled"], bool) or not isinstance(source["category_map"], dict):
            raise ValueError(f"invalid enabled/category_map setting for {sid}")
        try:
            validate_source_tls_keys(source)
        except TlsPolicyError as exc:
            raise ValueError(f"unsafe TLS/failure policy on source {sid}: {exc}") from exc
        source["_config_dir"] = str(path.resolve().parent)
    return data


class SourceFetchError(RuntimeError):
    pass


class SourceNotModified(Exception):
    """Conditional GET returned HTTP 304; source check succeeded unchanged."""


class SafeRedirectHandler(urllib.request.HTTPRedirectHandler):
    def __init__(self, allowed_hosts: set[str]):
        super().__init__()
        self.allowed_hosts = {host.lower() for host in allowed_hosts}

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        parsed = urllib.parse.urlsplit(newurl or "")
        host = (parsed.hostname or "").lower()
        if parsed.scheme.lower() != "https" or host not in self.allowed_hosts:
            raise urllib.error.HTTPError(newurl, code, "redirect host/scheme is not allowlisted", headers, fp)
        return super().redirect_request(req, fp, code, msg, headers, newurl)


_last_request_at = 0.0


def safe_get(source: dict[str, Any], params: dict[str, Any] | None = None) -> bytes:
    """Fetch HTTPS from a manifest-allowlisted host with source retry policy.

    Certificate verification is always strict (see ``pipeline_tls``); the
    context is rebuilt per source so an ``ssl_ca_bundle`` completing an
    incomplete publisher chain can never leak into another source.
    """
    global _last_request_at
    endpoint = str(source["endpoint"])
    parsed = urllib.parse.urlsplit(endpoint)
    host = (parsed.hostname or "").lower()
    allowed = {str(h).lower() for h in source.get("allowed_hosts", [])}
    if parsed.scheme != "https" or host not in allowed:
        raise SourceFetchError("configured HTTPS host is not in allowed_hosts")
    try:
        context, tls_description = build_client_context(source, source.get("_config_dir"))
    except TlsPolicyError as exc:
        source["_failure_kind"] = "policy"
        raise SourceFetchError(f"refused TLS policy for {source.get('id')}: {exc}") from exc
    source["_tls"] = tls_description
    url = endpoint
    if params:
        url += ("&" if "?" in url else "?") + urllib.parse.urlencode(params, doseq=True)
    attempts = max(1, min(6, int(source.get("retry_attempts", 3))))
    timeout = max(2, min(60, int(source.get("timeout_sec", 15))))
    backoff = max(0.1, min(30.0, float(source.get("retry_backoff_sec", 1))))
    source["_attempts_used"] = 0
    source["_last_http_status"] = None
    last_error = "request failed"
    last_failure_kind = "unknown"
    for attempt in range(attempts):
        source["_attempts_used"] = attempt + 1
        wait = REQUEST_DELAY_SECONDS - (time.monotonic() - _last_request_at)
        if wait > 0:
            time.sleep(wait)
        headers = {
            "User-Agent": USER_AGENT,
            "Accept-Language": f"{source.get('content_language', 'en')}, en;q=0.8",
            "Accept": "application/rss+xml, application/atom+xml, application/json, text/html;q=0.8, */*;q=0.2",
        }
        if source.get("_previous_etag"):
            headers["If-None-Match"] = str(source["_previous_etag"])
        if source.get("_previous_last_modified"):
            headers["If-Modified-Since"] = str(source["_previous_last_modified"])
        request = urllib.request.Request(url, headers=headers)
        opener = urllib.request.build_opener(
            SafeRedirectHandler(allowed), urllib.request.HTTPSHandler(context=context))
        try:
            with opener.open(request, timeout=timeout) as response:
                payload = response.read(MAX_RESPONSE_BYTES + 1)
                source["_last_http_status"] = int(getattr(response, "status", 0) or 200)
                source["_response_etag"] = response.headers.get("ETag")
                source["_response_last_modified"] = response.headers.get("Last-Modified")
                _last_request_at = time.monotonic()
                if len(payload) > MAX_RESPONSE_BYTES:
                    source["_failure_kind"] = "policy"
                    raise SourceFetchError(f"response exceeds {MAX_RESPONSE_BYTES} bytes")
                source["_failure_kind"] = None
                return payload
        except urllib.error.HTTPError as exc:
            _last_request_at = time.monotonic()
            source["_last_http_status"] = int(exc.code)
            last_failure_kind = "http_status"
            if exc.code == 304:
                source["_not_modified"] = True
                source["_failure_kind"] = None
                source["_response_etag"] = exc.headers.get("ETag") if exc.headers else None
                source["_response_last_modified"] = exc.headers.get("Last-Modified") if exc.headers else None
                raise SourceNotModified()
            last_error = f"HTTP {exc.code}: {exc.reason}"
            if exc.code not in (408, 425, 429) and exc.code < 500:
                break
            retry_after = exc.headers.get("Retry-After", "") if exc.headers else ""
            if exc.code == 429 and retry_after:
                # Do not retry before the publisher's requested time. Record a
                # bounded next-attempt time instead of sleeping a worker that
                # may be supervised with a shorter execution deadline.
                try:
                    delay = max(0.0, float(retry_after))
                except ValueError:
                    try:
                        retry_at = parsedate_to_datetime(retry_after)
                        if retry_at.tzinfo is None:
                            retry_at = retry_at.replace(tzinfo=timezone.utc)
                        delay = max(0.0, retry_at.timestamp() - time.time())
                    except (TypeError, ValueError, OverflowError):
                        delay = backoff * (2 ** attempt)
                source["_retry_after_epoch"] = time.time() + min(86400.0, delay)
                break
            try:
                delay = min(30.0, max(0.0, float(retry_after))) if retry_after else backoff * (2 ** attempt)
            except ValueError:
                delay = backoff * (2 ** attempt)
            if attempt + 1 < attempts:
                time.sleep(min(30.0, delay))
        except (OSError, TimeoutError, ValueError, urllib.error.URLError) as exc:
            _last_request_at = time.monotonic()
            detail = f"{type(exc).__name__}: {exc}"
            last_failure_kind = classify_failure(exc)
            if last_failure_kind == "ssl_certificate":
                # Name the fix in the record itself: the operator sees this in
                # the admin source table and in the workflow annotations.
                detail = (f"{detail} — {ssl_remediation_hint(source)}"
                          f" (trust store: {tls_description.get('trust', 'system')}, CA_BUNDLE_ENV={CA_BUNDLE_ENV})")
            last_error = detail
            if last_failure_kind == "ssl_certificate":
                # A chain that fails strict verification fails identically on
                # every attempt; retrying only burns the run budget.
                source["_failure_kind"] = last_failure_kind
                break
            if attempt + 1 < attempts:
                time.sleep(min(30.0, backoff * (2 ** attempt)))
        except SourceFetchError:
            source.setdefault("_failure_kind", "policy")
            raise
    source["_last_error"] = last_error
    source["_failure_kind"] = source.get("_failure_kind") or last_failure_kind
    raise SourceFetchError(last_error)


def _local_name(tag: str) -> str:
    return tag.rsplit("}", 1)[-1].split(":")[-1].lower()


def classify_source_category(source: dict[str, Any], title: str, excerpt: str = "") -> str:
    text = f"{title} {excerpt}".casefold()
    for category, keywords in source.get("category_map", {}).items():
        if any(str(word).casefold() in text for word in keywords):
            return str(category)
    return str(source.get("default_category", "peer"))


def _allowed_language(source: dict[str, Any], lang_value: str = "") -> str:
    localization = source.get("localization", {})
    supported = {str(item).split("-")[0].lower() for item in localization.get("supported_languages", ["en"])}
    default = str(source.get("content_language", localization.get("fallback", "en"))).split("-")[0].lower()
    detected = (lang_value or default).split("-")[0].lower()
    return detected if detected in supported else ""


# --- Primary image discovery -------------------------------------------------
# Only a primary content image is kept. Logos, icons, avatars, tracking pixels
# and channel-level images are never candidates. A candidate is still only a
# candidate: the PHP staging writer keeps it only when the source's image rights
# are verified_reusable, and it must sit on the source's own allowed host.
_IMAGE_EXTENSION = re.compile(r"\.(?:jpe?g|png|webp|gif)(?:[?#]|$)", re.IGNORECASE)
_NON_PRIMARY_IMAGE = re.compile(r"(?:^|[/._-])(?:logo|logos|icon|icons|favicon|avatar|sprite|placeholder|spacer|pixel|badge|emoji)(?:[/._-]|$)", re.IGNORECASE)
_IMG_SRC = re.compile(r"<img\b[^>]*?\bsrc\s*=\s*[\"']([^\"']+)[\"']", re.IGNORECASE)
_MIN_IMAGE_WIDTH = 200


def _usable_image_url(url: str) -> str:
    url = (url or "").strip()
    if not url or url.lower().startswith("data:"):
        return ""
    parts = urllib.parse.urlsplit(url)
    if parts.scheme.lower() != "https" or not parts.netloc:
        return ""
    if _NON_PRIMARY_IMAGE.search(parts.path or ""):
        return ""
    return url


def _small_image(attrs: Any) -> bool:
    width = str(attrs.get("width", "") or "").strip()
    return width.isdigit() and int(width) < _MIN_IMAGE_WIDTH


def _entry_image_candidates(entry: ET.Element) -> list[tuple[str, str]]:
    """Ordered (source_kind, url) candidates from one RSS item or Atom entry."""
    media: list[tuple[str, str]] = []
    enclosures: list[tuple[str, str]] = []
    inline: list[tuple[str, str]] = []
    for child in list(entry):
        name = _local_name(child.tag)
        attrs = child.attrib
        url = attrs.get("url", "") or ""
        mime = (attrs.get("type", "") or "").lower()
        if name in {"content", "thumbnail"} and url and not _small_image(attrs):
            medium = (attrs.get("medium", "") or "").lower()
            if name == "thumbnail" or mime.startswith("image/") or medium == "image" or _IMAGE_EXTENSION.search(url):
                media.append(("media_" + name, url))
        elif name == "enclosure" and url and (mime.startswith("image/") or (not mime and _IMAGE_EXTENSION.search(url))):
            enclosures.append(("enclosure", url))
        elif name == "link" and (attrs.get("rel", "") or "").lower() == "enclosure" and attrs.get("href") and mime.startswith("image/"):
            enclosures.append(("atom_enclosure", attrs["href"]))
        elif name in {"description", "summary", "content"}:
            # Escaped HTML arrives as text; real child markup arrives as elements.
            raw = (child.text or "") + "".join(ET.tostring(sub, encoding="unicode") for sub in child)
            for match in _IMG_SRC.finditer(raw):
                inline.append(("inline_img", html.unescape(match.group(1))))
    return media + enclosures + inline


def _pick_entry_image(entry: ET.Element) -> tuple[str, str]:
    """First usable primary image for one entry, with the candidate kind; ('', '') when none."""
    for kind, url in _entry_image_candidates(entry):
        usable = _usable_image_url(url)
        if usable:
            return usable, kind
    return "", ""


def parse_feed_xml(payload: bytes, source: dict[str, Any] | str) -> list[dict[str, Any]]:
    """Parse RSS 2.0 and Atom metadata, preserving supported source language."""
    if isinstance(source, str):
        source = {"id": source, "name": source, "content_language": "en",
                  "localization": {"supported_languages": ["en", "sw"], "fallback": "en"}}
    try:
        root = ET.fromstring(payload)
    except ET.ParseError as exc:
        raise SourceFetchError(f"invalid RSS/Atom XML: {exc}") from exc
    records: list[dict[str, Any]] = []
    entries = [node for node in root.iter() if _local_name(node.tag) in {"item", "entry"}]
    for entry in entries:
        values: dict[str, list[str]] = {}
        item_language = entry.attrib.get("{http://www.w3.org/XML/1998/namespace}lang", "")
        for child in list(entry):
            name = _local_name(child.tag)
            if name == "link":
                href = child.attrib.get("href", "") or " ".join(child.itertext()).strip()
                rel = child.attrib.get("rel", "alternate")
                if href and rel in {"alternate", ""}:
                    values.setdefault("link", []).append(href)
            elif name in {"language"}:
                item_language = " ".join(child.itertext()).strip() or item_language
            else:
                values.setdefault(name, []).append(" ".join(child.itertext()))
        link = canonical_url(next(iter(values.get("link", [])), ""))
        if not link:
            continue
        language = _allowed_language(source, item_language)
        if not language:
            continue
        title = clean_text(next(iter(values.get("title", [])), ""), 300)
        excerpt = clean_text(next(iter(values.get("description", []) or values.get("summary", []) or [])), MAX_EXCERPT_CHARS)
        if not title:
            continue
        published_raw = next(iter(values.get("pubdate", []) or values.get("published", []) or values.get("updated", []) or []), "")
        image_url, image_kind = _pick_entry_image(entry)
        record = {
            "external_id": sha256_text(link), "canonical_content_id": sha256_text(link),
            "_source_id": source["id"], "source_name": source["name"],
            "source_url": link, "title": title, "excerpt": excerpt,
            "published_at": parse_date(published_raw), "harvested_at": utc_now(),
            "image_url": image_url, "image_candidate_kind": image_kind,
            "source_type": source.get("type", "rss"),
            "language": language,
            "category": classify_source_category(source, title, excerpt),
            "circle_slug": source.get("circle_slug", "general"),
            "_source_reliability_class": source.get("reliability_class", "research_org"),
            "_public_feed_eligible": bool(source.get("public_feed_eligible", False)),
        }
        records.append(record)
    return records


def _dedupe_records(records: list[dict[str, Any]], seen: set[str], target: int,
                    source: dict[str, Any] | None = None) -> list[dict[str, Any]]:
    unique: list[dict[str, Any]] = []
    duplicates = 0
    for record in records:
        identity = str(record.get("canonical_content_id") or record.get("external_id") or "")
        if identity and identity in seen:
            duplicates += 1
            continue
        if identity:
            seen.add(identity)
        unique.append(record)
        if len(unique) >= target:
            break
    if source is not None:
        source["_records_parsed"] = len(records)
        source["_duplicates_rejected_fetch"] = duplicates
    return unique


def fetch_rss(source: dict[str, Any], seen: set[str], target: int) -> list[dict[str, Any]]:
    payload = safe_get(source)
    return _dedupe_records(parse_feed_xml(payload, source), seen, target, source)


def fetch_reliefweb(source: dict[str, Any], seen: set[str], target: int) -> list[dict[str, Any]]:
    records: list[dict[str, Any]] = []
    offset = 0
    while len(records) < target:
        page_size = min(100, target - len(records))
        params = {
            "appname": "vayuma-community-metadata",
            "offset": offset,
            "limit": page_size,
            "filter[field]": "country.name",
            "filter[value]": "Kenya",
            "query[value]": "agriculture OR farming OR drought OR food security OR harvest OR livestock",
            "fields[include][]": ["title", "url", "date.created", "language.name", "country.name", "primary_country.name"],
            "sort[]": "date.created:desc",
        }
        payload = safe_get(source, params)
        try:
            data = json.loads(payload).get("data", [])
        except (json.JSONDecodeError, AttributeError) as exc:
            raise SourceFetchError(f"invalid ReliefWeb JSON: {exc}") from exc
        if not isinstance(data, list):
            raise SourceFetchError("ReliefWeb response data is not a list")
        if not data:
            break
        for item in data:
            fields = item.get("fields", {}) if isinstance(item, dict) else {}
            lang = (fields.get("language") or [{}])[0].get("code", "en") if isinstance(fields.get("language", []), list) else "en"
            language = _allowed_language(source, lang)
            if not language:
                continue
            item_url = canonical_url(str(fields.get("url") or ""))
            title = clean_text(fields.get("title", ""), 300)
            if not item_url or not title:
                continue
            identity = sha256_text(item_url)
            records.append({
                "external_id": identity, "canonical_content_id": identity,
                "_source_id": source["id"], "source_name": source["name"],
                "source_url": item_url, "title": title, "excerpt": "",
                "published_at": parse_date(str((fields.get("date") or {}).get("created", ""))),
                "harvested_at": utc_now(), "image_url": "", "source_type": source["type"],
                "language": language, "category": classify_source_category(source, title),
                "circle_slug": source.get("circle_slug", "weather"),
                "_source_reliability_class": source.get("reliability_class", "intergovernmental"),
                "_public_feed_eligible": bool(source.get("public_feed_eligible", False)),
            })
        offset += len(data)
        if len(data) < page_size:
            break
    return _dedupe_records(records, seen, target, source)


class _TableParser(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.tables: list[list[list[str]]] = []
        self._table = False
        self._row = False
        self._cell = False
        self._current_table: list[list[str]] = []
        self._current_row: list[str] = []
        self._cell_text: list[str] = []

    def handle_starttag(self, tag, attrs):
        tag = tag.lower()
        if tag == "table":
            self._table = True
            self._current_table = []
        elif self._table and tag == "tr":
            self._row = True
            self._current_row = []
        elif self._row and tag in {"th", "td"}:
            self._cell = True
            self._cell_text = []

    def handle_data(self, data):
        if self._cell:
            self._cell_text.append(data)

    def handle_endtag(self, tag):
        tag = tag.lower()
        if self._cell and tag in {"th", "td"}:
            self._current_row.append(clean_text(" ".join(self._cell_text), 200))
            self._cell = False
        elif self._row and tag == "tr":
            if self._current_row:
                self._current_table.append(self._current_row)
            self._row = False
        elif self._table and tag == "table":
            if self._current_table:
                self.tables.append(self._current_table)
            self._table = False


def parse_kamis_tables(payload: bytes, source: dict[str, Any]) -> list[dict[str, Any]]:
    parser = _TableParser()
    parser.feed(payload.decode("utf-8", errors="replace"))
    records = []
    for table in parser.tables:
        if len(table) < 2:
            continue
        headers = [cell.casefold() for cell in table[0]]
        def column(*terms: str) -> int | None:
            return next((i for i, head in enumerate(headers) if any(term in head for term in terms)), None)
        commodity_col = column("commodity", "produce", "product", "crop")
        market_col = column("market", "county", "location", "town")
        price_col = column("price", "wholesale", "retail", "kes")
        if commodity_col is None or price_col is None:
            continue
        unit_col = column("unit", "pack", "quantity")
        date_col = column("date", "updated", "week")
        for row in table[1:]:
            if max(commodity_col, price_col, market_col or 0) >= len(row):
                continue
            commodity = clean_text(row[commodity_col], 100)
            market = clean_text(row[market_col], 100) if market_col is not None else "Kenya market"
            raw_price = row[price_col]
            match = re.search(r"\d[\d,]*(?:\.\d+)?", raw_price)
            if not commodity or not match:
                continue
            price = match.group(0).replace(",", "")
            unit = clean_text(row[unit_col], 50) if unit_col is not None and unit_col < len(row) else ""
            date = parse_date(row[date_col]) if date_col is not None and date_col < len(row) else ""
            title = f"{commodity}: KES {price}" + (f" per {unit}" if unit else "")
            excerpt = f"KAMIS bulletin · {market}" + (f" · published {date}" if date else f" · captured {utc_now()} (retrieval time; bulletin date unavailable)")
            canonical = sha256_text(f"kamis|{normalize_key(commodity)}|{normalize_key(market)}|{price}|{unit}|{date}")
            records.append({
                "external_id": canonical, "canonical_content_id": canonical,
                "_source_id": source["id"], "source_name": source["name"],
                "source_url": source["endpoint"], "title": title, "excerpt": excerpt,
                "published_at": date, "harvested_at": utc_now(), "image_url": "",
                "source_type": source["type"], "language": source.get("content_language", "en"),
                "category": "markets", "circle_slug": "market", "county_tag": market,
                "market_price": float(price), "market_unit": unit,
                "_source_reliability_class": "official_api", "_public_feed_eligible": bool(source.get("public_feed_eligible", False)),
            })
    return records


def normalize_key(value: str) -> str:
    return re.sub(r"\s+", " ", value.casefold()).strip()


def fetch_kamis_html(source: dict[str, Any], seen: set[str], target: int) -> list[dict[str, Any]]:
    payload = safe_get(source)
    return _dedupe_records(parse_kamis_tables(payload, source), seen, target, source)


def fetch_local_jsonl(source: dict[str, Any], seen: set[str], target: int) -> list[dict[str, Any]]:
    """Test-only explicit local fixture connector; never a production source."""
    source_path = Path(str(source.get("path", "")))
    if not source_path.is_absolute():
        source_path = Path(source.get("_config_dir", ".")) / source_path
    if not source_path.is_file():
        raise FileNotFoundError(f"local source fixture not found: {source_path}")
    records = []
    source["_rejected_invalid_fetch"] = 0
    for line_no, line in enumerate(source_path.read_text(encoding="utf-8").splitlines(), 1):
        if not line.strip():
            continue
        try:
            row = json.loads(line)
        except json.JSONDecodeError:
            source["_rejected_invalid_fetch"] += 1
            continue
        if not isinstance(row, dict) or not str(row.get("title", "")).strip():
            source["_rejected_invalid_fetch"] += 1
            continue
        item = dict(row)
        item.setdefault("_source_id", source["id"])
        item.setdefault("source_name", source["name"])
        item.setdefault("source_type", "local_jsonl")
        item.setdefault("language", source.get("content_language", "en"))
        item.setdefault("category", classify_source_category(source, str(item["title"]), str(item.get("excerpt", ""))))
        item.setdefault("circle_slug", source.get("circle_slug", "general"))
        item.setdefault("harvested_at", utc_now())
        item.setdefault("canonical_content_id", str(item.get("external_id") or sha256_text(normalize_key(item["title"]))))
        item.setdefault("_public_feed_eligible", bool(source.get("public_feed_eligible", True)))
        records.append(item)
    return _dedupe_records(records, seen, target, source)


FETCHERS = {
    "rss": fetch_rss,
    "atom": fetch_rss,
    "reliefweb_api": fetch_reliefweb,
    "kamis_html": fetch_kamis_html,
    "local_jsonl": fetch_local_jsonl,
}


def atomic_write_json(path: Path, data: Any) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp_name = tempfile.mkstemp(prefix=path.name + ".", suffix=".tmp", dir=path.parent)
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as handle:
            json.dump(data, handle, ensure_ascii=False, indent=2)
            handle.write("\n")
            handle.flush()
            os.fsync(handle.fileno())
        os.replace(tmp_name, path)
    except Exception:
        Path(tmp_name).unlink(missing_ok=True)
        raise


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--sources-file", type=Path, default=DEFAULT_SOURCES)
    parser.add_argument("--limit", type=int, default=2500, help="maximum records per source")
    parser.add_argument("--pool-target", type=int, default=1000)
    parser.add_argument("--circle", type=str, default=None)
    parser.add_argument("--public-feed-only", action="store_true",
                        help="fetch only enabled sources explicitly approved for public feed publication")
    parser.add_argument("--output", type=Path, default=DEFAULT_OUTPUT)
    parser.add_argument("--health-output", type=Path, default=None)
    parser.add_argument("--previous-health", type=Path, default=None,
                        help="persistent prior health state for cooldowns and conditional HTTP validators")
    parser.add_argument("--dry-run", action="store_true", help="fetch and report without writing fetched JSONL")
    args = parser.parse_args(argv)
    if not 1 <= args.limit <= 10000 or not 1 <= args.pool_target <= 5000:
        parser.error("--limit must be 1..10000 and --pool-target 1..5000")
    manifest = load_manifest(args.sources_file)
    sources = manifest["sources"]
    selected = [s for s in sources if s.get("enabled")
                and (not args.public_feed_only or s.get("public_feed_eligible") is True)]
    if args.circle:
        selected = [s for s in selected if s.get("circle_slug") == args.circle or s.get("circle_slug") == "general"]
    health_path = args.health_output or args.output.with_name(manifest.get("health_report", "community_feed_source_health.json"))
    previous_sources: dict[str, dict[str, Any]] = {}
    previous_health_path = args.previous_health or health_path
    if previous_health_path.is_file():
        try:
            previous_health = json.loads(previous_health_path.read_text(encoding="utf-8"))
            previous_sources = {str(row.get("id")): row for row in previous_health.get("sources", []) if isinstance(row, dict)}
        except (json.JSONDecodeError, OSError):
            print(f"[warn] previous source-health report is unreadable: {health_path}", file=sys.stderr)
    health: dict[str, Any] = {"generated_at": utc_now(), "schema_version": manifest.get("health_schema_version", 1), "sources": []}
    records: list[dict[str, Any]] = []
    failed = False
    global_seen: set[str] = set()
    selected_ids = {source["id"] for source in selected}

    for source in sources:
        entry = {
            "id": source["id"], "name": source["name"], "endpoint": source["endpoint"],
            "parser": source["parser"], "enabled": source["enabled"],
            "endpoint_status": source.get("endpoint_status", "unverified"),
            "license_tier": source.get("license_tier"),
            "reliability_class": source.get("reliability_class"),
            "public_feed_eligible": bool(source.get("public_feed_eligible", False)),
            "category_map": source["category_map"], "content_language": source.get("content_language"),
            "localization": source["localization"], "timeout_sec": source["timeout_sec"],
            "retry_attempts": source["retry_attempts"], "status": "disabled",
            "disabled_reason": source.get("disabled_reason"), "records_received": 0,
            "records_ingested": 0, "records_accepted": 0, "duplicates_rejected": 0,
            "last_successful_fetch": previous_sources.get(source["id"], {}).get("last_successful_fetch"),
            "attempts_used": 0, "last_attempt_at": None, "failure": None,
            "last_http_status": previous_sources.get(source["id"], {}).get("last_http_status"),
            "consecutive_failures": int(previous_sources.get(source["id"], {}).get("consecutive_failures") or 0),
            "next_retry_at": None,
            "failure_kind": None,
            "failure_severity": str(source.get("failure_severity") or "blocking"),
            "blocking": str(source.get("failure_severity") or "blocking").strip().lower() != "degrade",
            "remediation": None,
            "tls": None,
            "etag": previous_sources.get(source["id"], {}).get("etag"),
            "last_modified": previous_sources.get(source["id"], {}).get("last_modified"),
        }
        if source["id"] not in selected_ids:
            health["sources"].append(entry)
            continue
        # Circuit breaker: a provider that failed its last attempt inside the
        # cooldown window is skipped (status=cooldown) so permanently broken
        # endpoints are not re-hammered, while every other source still runs.
        previous_row = previous_sources.get(source["id"], {})
        retry_at = cooldown_until(previous_row)
        if retry_at is not None and time.time() < retry_at:
            entry["status"] = "cooldown"
            entry["failure"] = previous_row.get("failure")
            entry["last_attempt_at"] = previous_row.get("last_attempt_at")
            entry["last_http_status"] = previous_row.get("last_http_status")
            entry["failure_kind"] = previous_row.get("failure_kind")
            entry["remediation"] = previous_row.get("remediation")
            entry["tls"] = previous_row.get("tls")
            entry["next_retry_at"] = iso_at(retry_at)
            health["sources"].append(entry)
            print(f"[source:{source['id']}] status=cooldown until {entry['next_retry_at']} "
                  f"(previous failure preserved; no request sent)")
            continue
        fetcher = FETCHERS.get(source["type"])
        per_source_limit = min(args.limit, int(source.get("max_items", args.limit)), args.pool_target)
        source_seen: set[str] = set()
        source.pop("_records_parsed", None)
        source.pop("_duplicates_rejected_fetch", None)
        source.pop("_rejected_invalid_fetch", None)
        entry["last_attempt_at"] = utc_now()
        source["_previous_etag"] = previous_row.get("etag")
        source["_previous_last_modified"] = previous_row.get("last_modified")
        time.sleep(random.uniform(0.0, float(source.get("poll_jitter_seconds", 3))))
        try:
            if fetcher is None:
                raise ValueError(f"unsupported parser type {source['type']}")
            batch = fetcher(source, source_seen, per_source_limit)
            # Cross-source canonical IDs are duplicates, not duplicate content.
            unique_batch = []
            for record in batch:
                identity = str(record.get("canonical_content_id") or record.get("external_id") or "")
                if identity and identity in global_seen:
                    entry["duplicates_rejected"] += 1
                    continue
                if identity:
                    global_seen.add(identity)
                record["_source_reliability_class"] = source.get("reliability_class", record.get("_source_reliability_class", "research_org"))
                record["_source_license_tier"] = source.get("license_tier")
                record["_public_feed_eligible"] = bool(source.get("public_feed_eligible", False))
                record["_source_endpoint"] = source["endpoint"]
                record["_source_parser"] = source["parser"]
                record["_source_category_map"] = source.get("category_map", {})
                records.append(record)
                unique_batch.append(record)
            entry["records_received"] = int(source.get("_records_parsed", len(batch)))
            entry["records_ingested"] = len(unique_batch)
            entry["records_accepted"] = 0  # final acceptance is decided by the curator
            entry["duplicates_rejected"] += int(source.get("_duplicates_rejected_fetch", 0))
            entry["rejected_invalid"] = int(source.get("_rejected_invalid_fetch", 0))
            entry["status"] = "ok" if unique_batch else "empty"
            entry["last_successful_fetch"] = utc_now()
            entry["tls"] = source.get("_tls")
            entry["etag"] = source.get("_response_etag") or entry.get("etag")
            entry["last_modified"] = source.get("_response_last_modified") or entry.get("last_modified")
            entry["attempts_used"] = int(source.get("_attempts_used", 1))
            entry["last_http_status"] = source.get("_last_http_status")
            entry["consecutive_failures"] = 0
            entry["next_retry_at"] = None
            print(f"[source:{source['id']}] status={entry['status']} received={entry['records_received']} accepted={entry['records_accepted']} duplicates={entry['duplicates_rejected']}")
        except SourceNotModified:
            entry["status"] = "unchanged"
            entry["last_http_status"] = 304
            entry["last_successful_fetch"] = utc_now()
            entry["last_attempt_at"] = utc_now()
            entry["attempts_used"] = int(source.get("_attempts_used", 1))
            entry["etag"] = source.get("_response_etag") or entry.get("etag")
            entry["last_modified"] = source.get("_response_last_modified") or entry.get("last_modified")
            entry["consecutive_failures"] = 0
            entry["next_retry_at"] = None
            print(f"[source:{source['id']}] status=unchanged http=304")
        except Exception as exc:
            severity = str(source.get("failure_severity") or "blocking").strip().lower()
            kind = str(source.get("_failure_kind") or classify_failure(exc))
            blocking = severity != "degrade"
            # A source explicitly marked non-blocking is reported honestly as
            # degraded (it IS down) without failing the whole scheduled run —
            # one publisher's broken certificate chain cannot hide the fact
            # that every other provider refreshed successfully.
            entry["status"] = "failed" if blocking else "degraded"
            entry["failure"] = f"{type(exc).__name__}: {exc}"
            entry["failure_kind"] = kind
            entry["blocking"] = blocking
            entry["failure_severity"] = severity
            entry["tls"] = source.get("_tls")
            if kind == "ssl_certificate":
                entry["remediation"] = ssl_remediation_hint(source)
            entry["attempts_used"] = int(source.get("_attempts_used", 0))
            entry["last_http_status"] = source.get("_last_http_status")
            try:
                entry["consecutive_failures"] = int(previous_row.get("consecutive_failures") or 0) + 1
            except (TypeError, ValueError):
                entry["consecutive_failures"] = 1
            raw_status = entry["last_http_status"]
            try:
                status_code = int(raw_status) if raw_status is not None else None
            except (TypeError, ValueError):
                status_code = None
            cooldown = failure_cooldown_seconds(entry["consecutive_failures"], status_code)
            retry_epoch = source.get("_retry_after_epoch")
            if isinstance(retry_epoch, (int, float)):
                entry["next_retry_at"] = iso_at(max(time.time() + cooldown, float(retry_epoch)))
            else:
                entry["next_retry_at"] = iso_at(time.time() + cooldown) if cooldown > 0 else None
            failed = failed or blocking
            # Build logs must never contain full external URLs.
            marker = "source-degraded" if not blocking else "source-error"
            print(f"[{marker}:{source['id']}] {redact_urls(str(entry['failure']))} (attempts={entry['attempts_used']})", file=sys.stderr)
        health["sources"].append(entry)

    health["total_records_received"] = sum(source["records_received"] for source in health["sources"])
    health["total_records_ingested"] = len(records)
    health["total_records_accepted"] = 0  # curator fills this field
    health["sources_failed"] = sum(source["status"] == "failed" for source in health["sources"])
    health["sources_degraded"] = sum(source["status"] == "degraded" for source in health["sources"])
    health["sources_cooling_down"] = sum(source["status"] == "cooldown" for source in health["sources"])
    health["tls_policy"] = policy_summary()
    health["source_attempted_count"] = len(selected)
    health["source_configured_count"] = len(sources)
    health["overall"] = compute_overall(health, selected_ids)
    atomic_write_json(health_path, health)
    if args.dry_run:
        print(f"[dry-run] {len(records)} records fetched; health report: {health_path}")
        return 1 if failed else 0
    if not records:
        print(f"[error] no real source records received; health report retained at {health_path}", file=sys.stderr)
        return 1
    args.output.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp_name = tempfile.mkstemp(prefix=args.output.name + ".", suffix=".tmp", dir=args.output.parent)
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as handle:
            for record in records:
                handle.write(json.dumps(record, ensure_ascii=False) + "\n")
            handle.flush()
            os.fsync(handle.fileno())
        os.replace(tmp_name, args.output)
    except Exception:
        Path(tmp_name).unlink(missing_ok=True)
        raise
    print(f"Wrote {len(records)} source records to {args.output}; health={health_path}; failed_sources={health['sources_failed']}")
    return 1 if failed and not records else 0


if __name__ == "__main__":
    raise SystemExit(main())