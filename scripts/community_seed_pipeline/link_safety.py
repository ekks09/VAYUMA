#!/usr/bin/env python3
"""Shared zero-external-link safety policy for the community feed pipeline.

The serialized public Community feed must contain zero prohibited external
references:

* link-bearing keys anywhere in the tree (source_url, url, link,
  external_url, guid_url, author_url, source_domain, feed_url, endpoint,
  href, src, target_blank, ...),
* ``target="_blank"`` markup,
* raw, escaped, malformed, percent-encoded or obfuscated scheme references
  for http(s), ftp, mailto, tel, javascript, data and file — including
  protocol-relative ``//host`` and bare ``www.host`` forms, whether they are
  hidden in nested objects, arrays, HTML attributes or Markdown.

Approved first-party media remains valid:

* ``/assets/community-media/...`` seed media (mirrored WebP + circle SVGs),
* the hashed ``community_image.php`` upload endpoint.

Policy: plainly strippable raw link forms are removed while readable text is
preserved; anything obfuscated or encoded is rejected (fail closed) rather
than rewritten. Detection decodes nested encodings the same way the PHP
response sanitizer does so both layers enforce one invariant.
"""
from __future__ import annotations

import html
import re
import urllib.parse
from typing import Any

# Exact key names prohibited anywhere in an artifact or embedded metadata.
PROHIBITED_LINK_KEYS = frozenset({
    "source_url", "url", "link", "external_url", "guid_url", "author_url",
    "source_domain", "feed_url", "endpoint", "href", "src", "target_blank",
})

# Back-compat alias: keys dropped from source records before publication.
SOURCE_URL_KEYS = PROHIBITED_LINK_KEYS

_SOURCE_LINK_KEY_RE = re.compile(r"(?:^|_)(?:source|external)_?(?:url|link)(?:$|_)", re.IGNORECASE)
# Keys whose value must be a first-party path when non-empty (image_url, ...).
_RESOURCE_VALUE_KEY_RE = re.compile(r"(?:url|link|href|src|image_path)$", re.IGNORECASE)

_URL_RE = re.compile(r"(?:https?|ftp)://[^\s<>\"']+", re.IGNORECASE)
_ANCHOR_RE = re.compile(r"<a\s+[^>]*href=[\"']([^\"']+)[\"'][^>]*>(.*?)</a>", re.IGNORECASE | re.DOTALL)
_MARKDOWN_LINK_RE = re.compile(r"\[([^\]]*)\]\([^)]*\)")
_PROTOCOL_RELATIVE_RE = re.compile(
    r"(?<![\w/])//(?:www\.)?(?:[a-z0-9-]+\.)+[a-z]{2,}[^\s<>\"']*", re.IGNORECASE)
_WWW_RE = re.compile(r"(?<![\w@])www\.(?:[a-z0-9-]+\.)+[a-z]{2,}[^\s<>\"']*", re.IGNORECASE)

# Scheme runs tolerated inside diagnostic strings (metadata only), matching
# the PHP sanitizer's control/space-tolerant matcher.
_SCHEME_RUN_RE = re.compile(
    r"(?:h\s*t\s*t\s*p\s*s?|f\s*t\s*p|m\s*a\s*i\s*l\s*t\s*o|t\s*e\s*l"
    r"|j\s*a\s*v\s*a\s*s\s*c\s*r\s*i\s*p\s*t|d\s*a\s*t\s*a|f\s*i\s*l\s*e)"
    r"\s*:\s*/?\s*/?[^\s<>\"']*",
    re.IGNORECASE,
)
# Detection-only scheme matcher (raw text, decoded text, compacted text).
_SCHEME_DETECT_RE = re.compile(r"(?:https?|ftp|mailto|tel|javascript|data|file)\s*:", re.IGNORECASE)
_TARGET_BLANK_RE = re.compile(r"<[^>]*\btarget\s*=\s*[\"']?_blank\b", re.IGNORECASE)
_PROTOCOL_RELATIVE_DETECT_RE = re.compile(
    r"(?:^|[^a-z0-9])//(?:www\.)?(?:[a-z0-9-]+\.)+[a-z]{2,}", re.IGNORECASE)
_WWW_DETECT_RE = re.compile(r"(?:^|[^a-z0-9@])www\.(?:[a-z0-9-]+\.)+[a-z]{2,}", re.IGNORECASE)

_REDACT_RE = re.compile(r"(?:(?:https?|ftp)://[^\s<>\"']+|www\.[^\s<>\"']+)", re.IGNORECASE)

_SEED_MEDIA_RE = re.compile(r"/assets/community-media/[A-Za-z0-9._/-]+")
_UPLOAD_MEDIA_RE = re.compile(
    r"/?community_image\.php\?f=uploads(?:/u)?/\d{4}/\d{2}/[a-f0-9]{40}\.(?:webp|jpe?g|png)",
    re.IGNORECASE,
)


def decode_link_encodings(text: str) -> str:
    """Decode common nested encodings only for detection/sanitization."""
    for _ in range(6):
        before = text
        text = (text.replace("\\/", "/")
                    .replace("\\u002f", "/").replace("\\u002F", "/")
                    .replace("\\u003a", ":").replace("\\u003A", ":"))
        text = re.sub(r"\\u00([0-9a-f]{2})", lambda m: chr(int(m.group(1), 16)), text, flags=re.IGNORECASE)
        text = html.unescape(text)
        text = urllib.parse.unquote(text)
        if text == before:
            break
    return text


def is_local_resource_reference(reference: str) -> bool:
    """True only for a first-party path/reference; external URLs fail closed."""
    ref = decode_link_encodings(reference).strip()
    if not ref or re.search(r"[\x00-\x20\x7f\\]", ref):
        return False
    if ref.startswith("#"):
        return True
    if ref.startswith("//") or re.match(r"^[a-z][a-z0-9+.-]*:", ref, re.IGNORECASE):
        return False
    path = ref.split("?", 1)[0].split("#", 1)[0]
    if any(segment in {".", ".."} for segment in path.split("/")):
        return False
    return True


def is_approved_media_path(reference: str) -> bool:
    """True for seed media under /assets/community-media/ or the hashed upload endpoint."""
    ref = decode_link_encodings(reference).strip()
    if not (ref and (_SEED_MEDIA_RE.fullmatch(ref) or _UPLOAD_MEDIA_RE.fullmatch(ref))):
        return False
    if _SEED_MEDIA_RE.fullmatch(ref) and not is_local_resource_reference(ref):
        return False
    return True


def strip_prohibited_references(text: str) -> str:
    """Remove plainly strippable raw link forms, preserving readable text.

    Applied to record content (titles, bodies, labels). Obfuscated or
    encoded forms are intentionally left for detection to reject.
    """
    if not text:
        return text
    text = _ANCHOR_RE.sub(r"\2", text)
    text = _MARKDOWN_LINK_RE.sub(r"\1", text)
    text = _URL_RE.sub("", text)
    text = _PROTOCOL_RELATIVE_RE.sub("", text)
    text = _WWW_RE.sub("", text)
    return re.sub(r"\s+", " ", text).strip()


def strip_metadata_references(text: str) -> str:
    """Aggressive cleanup for embedded diagnostics (health, pool metadata).

    Also removes scheme runs (mailto:, tel:, space-obfuscated http ://, ...)
    that would otherwise fail the artifact-wide detection.
    """
    if not text:
        return text
    text = strip_prohibited_references(text)
    text = _SCHEME_RUN_RE.sub("", text)
    return re.sub(r"\s+", " ", text).strip()


def _sanitize(value: Any, strip_text, preserve_image_url: bool = False) -> Any:
    if isinstance(value, dict):
        clean = {}
        for key, child in value.items():
            key_text = str(key)
            if key_text.casefold() in PROHIBITED_LINK_KEYS or _SOURCE_LINK_KEY_RE.search(key_text):
                continue
            if preserve_image_url and key_text == "image_url" and isinstance(child, str):
                # image_url is re-resolved locally by the refresh mirror stage
                # (WebP download or circle SVG fallback) before publication;
                # validate_record still rejects anything left external.
                clean[key] = child
                continue
            clean[key] = _sanitize(child, strip_text, preserve_image_url)
        return clean
    if isinstance(value, list):
        return [_sanitize(item, strip_text, preserve_image_url) for item in value]
    if isinstance(value, str):
        return strip_text(value)
    return value


def strip_record_links(value: Any) -> Any:
    """Recursively drop link-bearing keys and raw link forms from a record."""
    return _sanitize(value, strip_prohibited_references, preserve_image_url=True)


def sanitize_metadata(value: Any) -> Any:
    """Recursively drop link-bearing keys and every strippable reference from diagnostics."""
    return _sanitize(value, strip_metadata_references)


def _string_prohibited(text: str, key: str = "") -> bool:
    if key:
        folded = key.casefold()
        if folded in PROHIBITED_LINK_KEYS or _SOURCE_LINK_KEY_RE.search(key):
            return True
        if _RESOURCE_VALUE_KEY_RE.search(key) and text.strip() and not is_local_resource_reference(text):
            return True
    decoded = decode_link_encodings(text)
    compact = re.sub(r"[\x00-\x20\x7f\\]+", "", decoded)
    for candidate in (text, decoded, compact):
        if _TARGET_BLANK_RE.search(candidate) or _SCHEME_DETECT_RE.search(candidate):
            return True
    for candidate in (decoded, compact):
        if _PROTOCOL_RELATIVE_DETECT_RE.search(candidate) or _WWW_DETECT_RE.search(candidate):
            return True
    return False


def contains_prohibited_reference(value: Any, key: str = "") -> bool:
    """Recursively detect any prohibited external reference (fail closed)."""
    if isinstance(value, dict):
        for child_key, child in value.items():
            key_text = str(child_key)
            if (key_text.casefold() in PROHIBITED_LINK_KEYS
                    or _SOURCE_LINK_KEY_RE.search(key_text)
                    or _string_prohibited(key_text)):
                return True
            if contains_prohibited_reference(child, key_text):
                return True
        return False
    if isinstance(value, list):
        return any(contains_prohibited_reference(item, key) for item in value)
    if isinstance(value, str):
        return _string_prohibited(value, key)
    return False


def redact_urls(text: str) -> str:
    """Build-log diagnostics: never print full external URLs."""
    if not text:
        return text
    return _REDACT_RE.sub("[redacted-url]", text)
