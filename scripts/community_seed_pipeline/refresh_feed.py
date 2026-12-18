#!/usr/bin/env python3
"""
VAYUMA Community Seed Pipeline — Step 3: refresh_feed.py (orchestrator).

Orchestrates scheduled/manual refresh:
    fetch_sources  ->  curate_and_dedupe  ->  mirror images  ->  atomic artifact swap
    ->  community_seed_log

Mirror-first policy: build-time download + WebP optimization to
assets/community-media/<sha256>.webp is attempted FIRST for every external
image. Only if mirroring fails AND the source explicitly enables
`allow_cdn_fallback: true` AND the image URL hostname matches
`image_cdn_allowlist` (from sources.json) is the original CDN URL emitted.
Otherwise, fall back to the local circle SVG
(/assets/community-media/circles/<circle_slug>.svg).

Zero `LONGBLOB` / binary image columns in TiDB — images are never stored in
the database.

Retention/pruning: unreferenced WebP files older than 7 days are pruned;
total assets/community-media/ disk size is reported in community_seed_log.

Supports --dry-run, --limit, --pool-target, --sources-file flags.
"""
from __future__ import annotations

import argparse
import hashlib
import io
import json
import os
import re
import sys
import time
import urllib.error
import urllib.request
from pathlib import Path
from typing import Any
from xml.etree import ElementTree as ET

try:
    from PIL import Image
    HAS_PIL = True
except ImportError:
    HAS_PIL = False

ROOT = Path(__file__).resolve().parents[2]  # repo root
PIPELINE = ROOT / "scripts" / "community_seed_pipeline"
ARTIFACTS = PIPELINE / "artifacts"
STAGED_INPUT = ARTIFACTS / "community_feed_staged.jsonl"
CURRENT_ARTIFACT = ARTIFACTS / "community_feed_current.json"
TMP_ARTIFACT = ARTIFACTS / "community_feed.tmp.json"
MEDIA_DIR = ROOT / "VAYUMA_8" / "vayuma" / "assets" / "community-media"
CIRCLE_SVG_DIR = MEDIA_DIR / "circles"
IMAGE_MAX_SIZE_BYTES = 2_000_000  # 2 MB cap
REQUEST_TIMEOUT = 15
USER_AGENT = "VayumaSeedMirror/1.0 (metadata+image mirror; metadata@seed.vayuma.app)"
PRUNE_OLDER_DAYS = 7

_DQ = chr(34)  # "
_SQ = chr(39)  # '
_URL_RE = re.compile(r"https?://[^\s<>" + _DQ + _SQ + r"]+", re.IGNORECASE)
_ANCHOR_RE = re.compile(r"<a\s+[^>]*href=" + _DQ + r"([^" + _DQ + r"]+)" + _DQ + r"[^>]*>(.*?)</a>", re.IGNORECASE | re.DOTALL)
_SOURCE_URL_KEYS = {"source_url", "url", "link", "guid_url", "author_url", "source_domain", "feed_url"}


def sha256_file(path: Path) -> str:
    h = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(65536), b""):
            h.update(chunk)
    return h.hexdigest()


def sha256_text(text: str) -> str:
    return hashlib.sha256(text.encode("utf-8")).hexdigest()


def strip_external_links(text: str) -> str:
    if not text:
        return text
    text = _ANCHOR_RE.sub(r"\2", text)
    text = _URL_RE.sub("", text)
    text = re.sub(r"\s+", " ", text).strip()
    return text


def strip_record_links(record: dict[str, Any]) -> dict[str, Any]:
    cleaned = {}
    for key, value in record.items():
        if key in _SOURCE_URL_KEYS:
            continue
        if isinstance(value, str):
            cleaned[key] = strip_external_links(value)
        else:
            cleaned[key] = value
    return cleaned


def load_source_config(sources_file: Path) -> tuple[dict[str, dict[str, Any]], list[str]]:
    """
    Load sources.json and return:
      (source_id -> source config, image_cdn_allowlist)
    """
    with sources_file.open("r", encoding="utf-8") as handle:
        data = json.load(handle)
    sources = data.get("sources", [])
    by_id = {s["id"]: s for s in sources if "id" in s}
    cdn_allowlist = data.get("image_cdn_allowlist", []) or []
    return by_id, cdn_allowlist


def hostname_of(url: str) -> str:
    try:
        from urllib.parse import urlparse
        return urlparse(url).hostname or ""
    except Exception:
        return ""


def mirror_image(
    image_url: str,
    circle_slug: str,
    source_id: str,
    source_config: dict[str, dict[str, Any]],
    cdn_allowlist: list[str],
) -> tuple[str, bool, bool]:
    """
    Mirror-first image handling.

    Returns (local_path, mirrored, cdn_fallback):
      - local_path: "/assets/community-media/<hash>.webp" or
                    "/assets/community-media/circles/<slug>.svg" or
                    original CDN URL (if fallback allowed)
      - mirrored: True if successfully mirrored to local WebP
      - cdn_fallback: True if emitted the original CDN URL
    """
    if not image_url or not HAS_PIL:
        return f"/assets/community-media/circles/{circle_slug}.svg", False, False

    src = source_config.get(source_id, {})
    allow_cdn_fallback = bool(src.get("allow_cdn_fallback", False))

    # --- Step 1: attempt build-time mirror ---
    try:
        req = urllib.request.Request(image_url, headers={
            "User-Agent": USER_AGENT,
            "Accept": "image/*",
        })
        with urllib.request.urlopen(req, timeout=REQUEST_TIMEOUT) as response:
            content_type = response.headers.get("Content-Type", "")
            if not content_type.lower().startswith("image/"):
                raise ValueError(f"not an image: {content_type}")
            payload = response.read(IMAGE_MAX_SIZE_BYTES + 1)
            if len(payload) > IMAGE_MAX_SIZE_BYTES:
                raise ValueError("file too large")
    except (urllib.error.URLError, urllib.error.HTTPError, OSError, TimeoutError, ValueError):
        payload = None

    if payload is not None:
        try:
            img = Image.open(io.BytesIO(payload))
            img = img.convert("RGB")
            img.thumbnail((1200, 1200))
            digest = sha256_text(image_url + str(len(payload)))
            out_name = f"{digest[:16]}.webp"
            out_path = MEDIA_DIR / out_name
            MEDIA_DIR.mkdir(parents=True, exist_ok=True)
            buffer = io.BytesIO()
            img.save(buffer, format="WEBP", quality=82)
            out_path.write_bytes(buffer.getvalue())
            return f"/assets/community-media/{out_name}", True, False
        except Exception:
            pass

    # --- Step 2: mirror failed — consider CDN fallback ---
    host = hostname_of(image_url)
    if allow_cdn_fallback and host and host in cdn_allowlist:
        return image_url, False, True

    # --- Step 3: circle SVG fallback ---
    return f"/assets/community-media/circles/{circle_slug}.svg", False, False


def ensure_circle_svgs() -> None:
    """Create minimal circle fallback SVGs if missing."""
    CIRCLE_SVG_DIR.mkdir(parents=True, exist_ok=True)
    circles = [
        "maize", "dairy", "poultry", "livestock", "potatoes", "legumes",
        "vegetables", "fruits", "cash-crops", "pests", "soil", "irrigation",
        "weather", "market", "fish-bees", "general",
    ]
    for circle in circles:
        svg_path = CIRCLE_SVG_DIR / f"{circle}.svg"
        if not svg_path.exists():
            svg_path.write_text(
                f'<svg xmlns="http://www.w3.org/2000/svg" width="800" height="600" '
                f'viewBox="0 0 800 600"><rect width="800" height="600" fill="#10B981"/>'
                f'<text x="50%" y="50%" font-family="sans-serif" font-size="24" '
                f'fill="#FFFFFF" text-anchor="middle">{circle.title()}</text></svg>',
                encoding="utf-8",
            )


def media_dir_size_bytes() -> int:
    """Total bytes of all files under assets/community-media/."""
    total = 0
    if MEDIA_DIR.exists():
        for f in MEDIA_DIR.rglob("*"):
            if f.is_file():
                try:
                    total += f.stat().st_size
                except OSError:
                    pass
    return total


def prune_unreferenced_media(referenced_hashes: set[str]) -> int:
    """Remove WebP files under assets/community-media/ that are not referenced
    and older than PRUNE_OLDER_DAYS. Circle SVGs are never pruned."""
    pruned = 0
    cutoff = time.time() - (PRUNE_OLDER_DAYS * 86400)
    if not MEDIA_DIR.exists():
        return 0
    for f in list(MEDIA_DIR.rglob("*.webp")):
        name = f.name
        # Extract hash prefix from filename <hash>.webp
        hash_prefix = name[:-5] if name.endswith(".webp") else ""
        if hash_prefix in referenced_hashes:
            continue
        try:
            if f.stat().st_mtime < cutoff:
                f.unlink()
                pruned += 1
        except OSError:
            pass
    return pruned


def validate_record(record: dict[str, Any]) -> bool:
    """Zero-link invariant: no http(s):// in any field, non-empty body_paragraphs."""
    payload = json.dumps(record, ensure_ascii=False)
    if "http://" in payload or "https://" in payload:
        return False
    if not record.get("body_paragraphs") or not any(p.strip() for p in record["body_paragraphs"]):
        return False
    if not record.get("post_key") or not re.fullmatch(r"[a-f0-9]{16,64}", record["post_key"]):
        return False
    return True


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--input", type=Path, default=STAGED_INPUT)
    parser.add_argument("--output", type=Path, default=CURRENT_ARTIFACT)
    parser.add_argument("--tmp", type=Path, default=TMP_ARTIFACT)
    parser.add_argument("--media-dir", type=Path, default=MEDIA_DIR)
    parser.add_argument("--limit", type=int, default=2500,
                        help="max posts in active feed window")
    parser.add_argument("--pool-target", type=int, default=1000,
                        help="rolling candidate pool target (300-1000+)")
    parser.add_argument("--pool-output", type=Path,
                        default=ARTIFACTS / "community_feed_pool.json",
                        help="pool artifact path (JSON)")
    parser.add_argument("--dry-run", action="store_true",
                        help="Dry run: fetch/curate/mirror but do not swap artifact")
    parser.add_argument("--sources-file", type=Path,
                        default=PIPELINE / "sources.json")
    args = parser.parse_args(argv)

    if not 1 <= args.limit <= 10000:
        parser.error("--limit must be between 1 and 10000")
    if not 1 <= args.pool_target <= 5000:
        parser.error("--pool-target must be between 1 and 5000")

    # --- Load source config for CDN fallback decisions ---
    source_config, cdn_allowlist = load_source_config(args.sources_file)

    # --- Step 1: fetch ---
    from fetch_sources import main as fetch_main
    import subprocess
    fetch_cmd = [sys.executable, str(PIPELINE / "fetch_sources.py"),
                 "--sources-file", str(args.sources_file),
                 "--limit", str(args.limit), "--pool-target", str(args.pool_target),
                 "--output", str(ARTIFACTS / "fetched_sources.jsonl")]
    if args.dry_run:
        fetch_cmd.append("--dry-run")
    fetch_result = subprocess.run(fetch_cmd, capture_output=True, text=True)
    if fetch_result.returncode != 0 and not args.dry_run:
        print(f"[warn] fetch_sources exited {fetch_result.returncode}: {fetch_result.stderr[-500:]}", file=sys.stderr)

    # --- Step 2: curate ---
    curate_cmd = [sys.executable, str(PIPELINE / "curate_and_dedupe.py"),
                  "--input", str(ARTIFACTS / "fetched_sources.jsonl"),
                  "--pool-output", str(args.pool_output),
                  "--report", str(ARTIFACTS / "curation_report.json"),
                  "--target", str(args.limit), "--pool-target", str(args.pool_target)]
    if args.dry_run:
        curate_cmd.append("--dry-run")
    curate_result = subprocess.run(curate_cmd, capture_output=True, text=True)
    if curate_result.returncode != 0 and not args.dry_run:
        print(f"[warn] curate_and_dedupe exited {curate_result.returncode}: {curate_result.stderr[-500:]}", file=sys.stderr)

    if args.dry_run:
        print("[dry-run] fetch + curate complete; not swapping artifact.")
        return 0

    # --- Step 3: mirror images + build current artifact ---
    if not args.input.exists():
        print(f"Staged input not found: {args.input}", file=sys.stderr)
        return 1

    ensure_circle_svgs()

    staged: list[dict[str, Any]] = []
    with args.input.open("r", encoding="utf-8") as handle:
        for line in handle:
            line = line.strip()
            if line:
                staged.append(json.loads(line))

    mirrored = 0
    cdn_fallback = 0
    svg_fallback = 0
    current: list[dict[str, Any]] = []
    referenced_hashes: set[str] = set()
    for record in staged[:args.limit]:
        record = strip_record_links(record)
        image_url = record.get("image_url", "") or ""
        circle = record.get("circle_slug", "general")
        source_id = record.get("_source_id", "")

        if image_url and image_url.startswith("http"):
            local, was_mirrored, was_cdn = mirror_image(
                image_url, circle, source_id, source_config, cdn_allowlist
            )
            if was_mirrored:
                mirrored += 1
                # Track hash for pruning
                hash_prefix = local.split("/")[-1][:16]
                referenced_hashes.add(hash_prefix)
            elif was_cdn:
                cdn_fallback += 1
            else:
                svg_fallback += 1
            record["image_url"] = local
        elif not image_url:
            record["image_url"] = f"/assets/community-media/circles/{circle}.svg"
            svg_fallback += 1

        if validate_record(record):
            current.append(record)

    # Atomic swap: write tmp, validate, then replace current artifact
    args.tmp.parent.mkdir(parents=True, exist_ok=True)
    pool_meta = {
        "generated_at": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
        "pool_size": len(current),
        "pool_target": args.pool_target,
        "cursor_version": sha256_text(
            f"{len(current)}|{args.pool_target}|{time.strftime('%Y-%m-%d', time.gmtime())}"
        )[:16],
        "mirrored_images": mirrored,
        "cdn_fallback_images": cdn_fallback,
        "svg_fallback_images": svg_fallback,
        "zero_link_enforced": True,
    }
    with args.tmp.open("w", encoding="utf-8") as handle:
        json.dump({"posts": current, "pool_meta": pool_meta,
                   "count": len(current), "mirrored_images": mirrored,
                   "cdn_fallback_images": cdn_fallback,
                   "svg_fallback_images": svg_fallback,
                   "updated_at": pool_meta["generated_at"]},
                  handle, ensure_ascii=False)

    # Validate tmp before swap
    with args.tmp.open("r", encoding="utf-8") as handle:
        tmp_data = json.load(handle)
    tmp_posts = tmp_data.get("posts", [])
    if not all(validate_record(p) for p in tmp_posts):
        print("[error] tmp artifact failed zero-link validation; not swapping.", file=sys.stderr)
        args.tmp.unlink(missing_ok=True)
        return 1

    os.replace(args.tmp, args.output)
    print(f"Atomically swapped {args.output} ({len(current)} posts; "
          f"mirrored={mirrored}, cdn_fallback={cdn_fallback}, svg_fallback={svg_fallback})")

    # Write pool artifact (copy from pool_output if it exists, else build from staged)
    pool_tmp = args.tmp.with_name("community_feed_pool.tmp.json")
    pool_out = args.pool_output
    if args.pool_output.exists():
        with args.pool_output.open("r", encoding="utf-8") as handle:
            pool_data = json.load(handle)
        if "pool_meta" in pool_data and "posts" in pool_data:
            print(f"Pool artifact already valid at {args.pool_output} ({len(pool_data.get('posts', []))} posts)")
    else:
        pool_posts = []
        for record in staged[:args.pool_target]:
            record = strip_record_links(record)
            image_url = record.get("image_url", "") or ""
            circle = record.get("circle_slug", "general")
            source_id = record.get("_source_id", "")
            if image_url and image_url.startswith("http"):
                local, _, _ = mirror_image(image_url, circle, source_id, source_config, cdn_allowlist)
                record["image_url"] = local
            elif not image_url:
                record["image_url"] = f"/assets/community-media/circles/{circle}.svg"
            if validate_record(record):
                pool_posts.append(record)
        pool_meta_full = {
            "generated_at": pool_meta["generated_at"],
            "pool_size": len(pool_posts),
            "pool_target": args.pool_target,
            "cursor_version": pool_meta["cursor_version"],
            "mirrored_images": mirrored,
            "cdn_fallback_images": cdn_fallback,
            "svg_fallback_images": svg_fallback,
            "zero_link_enforced": True,
        }
        pool_tmp.parent.mkdir(parents=True, exist_ok=True)
        with pool_tmp.open("w", encoding="utf-8") as handle:
            json.dump({"pool_meta": pool_meta_full, "posts": pool_posts},
                      handle, ensure_ascii=False)
        os.replace(pool_tmp, pool_out)
        print(f"Atomically swapped {pool_out} ({len(pool_posts)} pool posts)")

    # --- Retention: prune unreferenced media older than PRUNE_OLDER_DAYS ---
    pruned = prune_unreferenced_media(referenced_hashes)
    media_size = media_dir_size_bytes()
    if pruned:
        print(f"Pruned {pruned} unreferenced WebP files; media dir size: {media_size} bytes")

    # --- Step 4: seed log ---
    try:
        run_id = sha256_text(time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()) + str(len(current)))
        log_path = ARTIFACTS / "community_seed_log.jsonl"
        with log_path.open("a", encoding="utf-8") as handle:
            handle.write(json.dumps({
                "run_id": run_id,
                "source_count": len(staged),
                "items_staged": len(current),
                "mirrored_images": mirrored,
                "cdn_fallback_images": cdn_fallback,
                "svg_fallback_images": svg_fallback,
                "pruned_files": pruned,
                "media_size_bytes": media_size,
                "status": "ok",
                "error_summary": "",
                "artifact_path": str(args.output),
            }) + "\n")
    except Exception as exc:
        print(f"[warn] seed log write failed: {exc}", file=sys.stderr)

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
