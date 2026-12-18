#!/usr/bin/env python3
"""
VAYUMA Community Seed Pipeline — Step 3: refresh_feed.py (orchestrator).

Orchestrates scheduled/manual refresh:
    fetch_sources  ->  curate_and_dedupe  ->  mirror images  ->  atomic artifact swap
    ->  community_seed_log

Writes to artifacts/community_feed.tmp.json, validates schema + zero-link
invariant + non-empty body_paragraphs, then atomically replaces
artifacts/community_feed_current.json consumed by api/community/feed.php.

Image mirroring: downloads approved HTTPS images (size cap 2 MB,
Content-Type: image/*), converts/resizes to WebP under
assets/community-media/<sha256>.webp. On failure/timeout/hotlink block, falls
back to assets/community-media/circles/<circle_slug>.svg (never stores binary
blobs in TiDB).

Supports --dry-run, --limit, --sources-file flags.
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

ROOT = Path(__file__).resolve().parents[3]  # repo root
PIPELINE = ROOT / "scripts" / "community_seed_pipeline"
ARTIFACTS = PIPELINE / "artifacts"
STAGED_INPUT = ARTIFACTS / "community_feed_staged.jsonl"
CURRENT_ARTIFACT = ARTIFACTS / "community_feed_current.json"
TMP_ARTIFACT = ARTIFACTS / "community_feed.tmp.json"
MEDIA_DIR = ROOT / "assets" / "community-media"
CIRCLE_SVG_DIR = MEDIA_DIR / "circles"
IMAGE_MAX_SIZE_BYTES = 2_000_000  # 2 MB cap
REQUEST_TIMEOUT = 15
USER_AGENT = "VayumaSeedMirror/1.0 (metadata+image mirror; metadata@seed.vayuma.app)"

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


def mirror_image(image_url: str, circle_slug: str) -> str:
    """
    Download + convert image to WebP under assets/community-media/<sha256>.webp.
    Returns the local web path (e.g. /assets/community-media/<hash>.webp) or
    the circle SVG fallback path on any failure.
    """
    if not image_url or not HAS_PIL:
        return f"/assets/community-media/circles/{circle_slug}.svg"
    try:
        req = urllib.request.Request(image_url, headers={
            "User-Agent": USER_AGENT,
            "Accept": "image/*",
        })
        with urllib.request.urlopen(req, timeout=REQUEST_TIMEOUT) as response:
            content_type = response.headers.get("Content-Type", "")
            if not content_type.lower().startswith("image/"):
                return f"/assets/community-media/circles/{circle_slug}.svg"
            payload = response.read(IMAGE_MAX_SIZE_BYTES + 1)
            if len(payload) > IMAGE_MAX_SIZE_BYTES:
                return f"/assets/community-media/circles/{circle_slug}.svg"
    except (urllib.error.URLError, urllib.error.HTTPError, OSError, TimeoutError, ValueError):
        return f"/assets/community-media/circles/{circle_slug}.svg"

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
        return f"/assets/community-media/{out_name}"
    except Exception:
        return f"/assets/community-media/circles/{circle_slug}.svg"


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

    # --- Step 1: fetch ---
    from fetch_sources import main as fetch_main
    # Reuse fetch_sources by importing its logic; here we call its entry path.
    # Simpler: invoke fetch_sources.py as a subprocess for isolation.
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
                  "--output", str(args.input),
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
    fallback = 0
    current: list[dict[str, Any]] = []
    for record in staged[:args.limit]:
        record = strip_record_links(record)
        image_url = record.get("image_url", "") or ""
        circle = record.get("circle_slug", "general")
        if image_url and image_url.startswith("http"):
            local = mirror_image(image_url, circle)
            if local.startswith("/assets/community-media/") and "circles/" not in local:
                mirrored += 1
            else:
                fallback += 1
            record["image_url"] = local
        elif not image_url:
            record["image_url"] = f"/assets/community-media/circles/{circle}.svg"
            fallback += 1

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
        "fallback_images": fallback,
        "zero_link_enforced": True,
    }
    with args.tmp.open("w", encoding="utf-8") as handle:
        json.dump({"posts": current, "pool_meta": pool_meta,
                   "count": len(current), "mirrored_images": mirrored,
                   "fallback_images": fallback,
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
    print(f"Atomically swapped {args.output} ({len(current)} posts; mirrored={mirrored}, fallback={fallback})")

    # Write pool artifact (copy from pool_output if it exists, else build from staged)
    pool_tmp = args.tmp.with_name("community_feed_pool.tmp.json")
    pool_out = args.pool_output
    if args.pool_output.exists():
        # Pool was already written by curate_and_dedupe.py; just ensure it's valid
        with args.pool_output.open("r", encoding="utf-8") as handle:
            pool_data = json.load(handle)
        if "pool_meta" in pool_data and "posts" in pool_data:
            print(f"Pool artifact already valid at {args.pool_output} ({len(pool_data.get('posts', []))} posts)")
    else:
        # Build pool from staged (up to pool_target)
        pool_posts = []
        for record in staged[:args.pool_target]:
            record = strip_record_links(record)
            image_url = record.get("image_url", "") or ""
            circle = record.get("circle_slug", "general")
            if image_url and image_url.startswith("http"):
                local = mirror_image(image_url, circle)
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
            "fallback_images": fallback,
            "zero_link_enforced": True,
        }
        pool_tmp.parent.mkdir(parents=True, exist_ok=True)
        with pool_tmp.open("w", encoding="utf-8") as handle:
            json.dump({"pool_meta": pool_meta_full, "posts": pool_posts},
                      handle, ensure_ascii=False)
        os.replace(pool_tmp, pool_out)
        print(f"Atomically swapped {pool_out} ({len(pool_posts)} pool posts)")

    # --- Step 4: seed log ---
    try:
        run_id = sha256_text(time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()) + str(len(current)))
        # Best-effort: log via a small SQL-free append if DB unavailable
        log_path = ARTIFACTS / "community_seed_log.jsonl"
        with log_path.open("a", encoding="utf-8") as handle:
            handle.write(json.dumps({
                "run_id": run_id,
                "source_count": len(staged),
                "items_staged": len(current),
                "mirrored_images": mirrored,
                "status": "ok",
                "error_summary": "",
                "artifact_path": str(args.output),
            }) + "\n")
    except Exception as exc:
        print(f"[warn] seed log write failed: {exc}", file=sys.stderr)

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
