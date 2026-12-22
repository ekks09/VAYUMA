#!/usr/bin/env python3
"""Build and atomically publish the local community feed artifacts.

Default execution runs fetch_sources.py and curate_and_dedupe.py in an isolated
work directory. Supplying --input skips those subprocess stages and consumes an
explicit curated JSONL fixture/input. No previous stage output is ever reused.
"""
from __future__ import annotations

import argparse
import contextlib
import fcntl
import hashlib
import io
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request
from pathlib import Path
from typing import Any

try:
    from PIL import Image
    HAS_PIL = True
except ImportError:
    Image = None
    HAS_PIL = False

from link_safety import (  # noqa: E402
    PROHIBITED_LINK_KEYS,
    contains_prohibited_reference,
    is_approved_media_path,
    redact_urls,
    sanitize_metadata,
    strip_prohibited_references as _shared_strip_external_links,
    strip_record_links as _shared_strip_record_links,
)
from pipeline_tls import TlsPolicyError, build_client_context  # noqa: E402

PIPELINE = Path(__file__).resolve().parent
ROOT = PIPELINE.parents[1]
APP_ROOT = Path(os.environ.get("VAYUMA_FEED_APP_ROOT", str(ROOT / "VAYUMA_8" / "vayuma"))).resolve()
ARTIFACTS = PIPELINE / "artifacts"
STAGED_INPUT = ARTIFACTS / "community_feed_staged.jsonl"
CURRENT_ARTIFACT = APP_ROOT / "assets" / "community-feed" / "community_feed_current.json"
POOL_ARTIFACT = APP_ROOT / "assets" / "community-feed" / "community_feed_pool.json"
HEALTH_ARTIFACT = APP_ROOT / "assets" / "community-feed" / "community_feed_source_health.json"
MEDIA_DIR = APP_ROOT / "assets" / "community-media"
CIRCLE_SVG_DIR = MEDIA_DIR / "circles"
IMAGE_MAX_SIZE_BYTES = 2_000_000
REQUEST_TIMEOUT = 15
USER_AGENT = "VayumaSeedMirror/1.0 (metadata+image mirror; metadata@seed.vayuma.app)"

_URL_RE = re.compile(r"https?://[^\s<>\"']+", re.IGNORECASE)
_ANCHOR_RE = re.compile(r"<a\s+[^>]*href=[\"']([^\"']+)[\"'][^>]*>(.*?)</a>", re.IGNORECASE | re.DOTALL)
_SOURCE_URL_KEYS = PROHIBITED_LINK_KEYS
_VALID_CIRCLES = {
    "maize", "dairy", "poultry", "livestock", "potatoes", "legumes", "vegetables",
    "fruits", "cash-crops", "pests", "soil", "irrigation", "weather", "market",
    "fish-bees", "general",
}


def sha256_text(text: str) -> str:
    return hashlib.sha256(text.encode("utf-8")).hexdigest()


def strip_external_links(text: str) -> str:
    return _shared_strip_external_links(text)


def strip_record_links(record: dict[str, Any]) -> dict[str, Any]:
    # Recursive: nested objects/arrays are scrubbed the same way as top level.
    return _shared_strip_record_links(record)


def load_source_config(sources_file: Path) -> tuple[dict[str, dict[str, Any]], list[str]]:
    with sources_file.open("r", encoding="utf-8") as handle:
        data = json.load(handle)
    if not isinstance(data, dict) or data.get("cdn_fallback_enabled", False) is not False:
        raise ValueError("CDN fallback must remain explicitly disabled")
    if data.get("image_cdn_allowlist", []) != []:
        raise ValueError("image CDN allowlist must remain empty")
    sources = data.get("sources", [])
    if not isinstance(sources, list):
        raise ValueError("sources configuration must contain a sources array")
    by_id: dict[str, dict[str, Any]] = {}
    for source in sources:
        if not isinstance(source, dict) or not source.get("id"):
            raise ValueError("every source must have a stable id")
        source_id = str(source["id"])
        if source_id in by_id or source.get("allow_cdn_fallback", False) is not False:
            raise ValueError(f"duplicate source id or prohibited CDN fallback: {source_id}")
        if source.get("image_fallback", "local_circle_svg") != "local_circle_svg":
            raise ValueError(f"source {source_id} must use local circle SVG fallback")
        if source.get("allow_image_mirror", False) and source.get("image_mirror_format") != "webp":
            raise ValueError(f"source {source_id} must explicitly enable WebP mirroring")
        by_id[source_id] = source
    return by_id, []


def mirror_image(image_url: str, circle_slug: str, source_id: str,
                 source_config: dict[str, dict[str, Any]], cdn_allowlist: list[str] | None = None,
                 media_dir: Path = MEDIA_DIR) -> tuple[str, bool, bool]:
    """Mirror only when the source explicitly allows it; otherwise use local SVG.

    CDN URLs are intentionally never emitted: the runtime response contract
    permits only first-party media paths. Third tuple value remains for callers
    of the older helper and is always False.
    """
    circle = circle_slug if circle_slug in _VALID_CIRCLES else "general"
    fallback = f"/assets/community-media/circles/{circle}.svg"
    config = source_config.get(source_id, {})
    if (not image_url or not config.get("allow_image_mirror", False)
            or config.get("image_mirror_format") != "webp" or not HAS_PIL):
        return fallback, False, False
    if not image_url.lower().startswith("https://"):
        return fallback, False, False
    try:
        # Mirrors use the same strict trust policy as feed metadata (certifi
        # bundle, TLS 1.2+, hostname check): publisher imagery is never
        # downloaded over an unverified connection.
        context, _tls = build_client_context({})
    except TlsPolicyError as exc:
        print(f"[image-fallback] {source_id}: refused TLS policy ({exc})", file=sys.stderr)
        return fallback, False, False
    try:
        request = urllib.request.Request(image_url, headers={"User-Agent": USER_AGENT, "Accept": "image/*"})
        with urllib.request.urlopen(request, timeout=REQUEST_TIMEOUT, context=context) as response:
            if not response.headers.get("Content-Type", "").lower().startswith("image/"):
                raise ValueError("response is not an image")
            payload = response.read(IMAGE_MAX_SIZE_BYTES + 1)
        if len(payload) > IMAGE_MAX_SIZE_BYTES:
            raise ValueError("image exceeds size limit")
        image = Image.open(io.BytesIO(payload)).convert("RGB")
        image.thumbnail((1200, 1200))
        output = io.BytesIO()
        image.save(output, format="WEBP", quality=82)
        media_dir.mkdir(parents=True, exist_ok=True)
        name = hashlib.sha256(payload).hexdigest()[:16] + ".webp"
        target = media_dir / name
        fd, temporary = tempfile.mkstemp(prefix=name + ".", suffix=".tmp", dir=media_dir)
        try:
            with os.fdopen(fd, "wb") as handle:
                handle.write(output.getvalue())
                handle.flush()
                os.fsync(handle.fileno())
            os.replace(temporary, target)
        except Exception:
            Path(temporary).unlink(missing_ok=True)
            raise
        return f"/assets/community-media/{name}", True, False
    except Exception as exc:
        print(f"[image-fallback] {source_id}: {redact_urls(str(exc))}", file=sys.stderr)
        return fallback, False, False


def ensure_circle_svgs(media_dir: Path = MEDIA_DIR) -> None:
    circles_dir = media_dir / "circles"
    circles_dir.mkdir(parents=True, exist_ok=True)
    for circle in sorted(_VALID_CIRCLES):
        path = circles_dir / f"{circle}.svg"
        if path.exists():
            continue
        content = (f'<svg xmlns="http://www.w3.org/2000/svg" width="800" height="600" '
                   f'viewBox="0 0 800 600"><rect width="800" height="600" fill="#10B981"/>'
                   f'<text x="50%" y="50%" font-family="sans-serif" font-size="24" '
                   f'fill="#FFFFFF" text-anchor="middle">{circle.title()}</text></svg>')
        fd, temporary = tempfile.mkstemp(prefix=path.name + ".", suffix=".tmp", dir=circles_dir)
        try:
            with os.fdopen(fd, "w", encoding="utf-8") as handle:
                handle.write(content)
                handle.flush()
                os.fsync(handle.fileno())
            os.replace(temporary, path)
        except Exception:
            Path(temporary).unlink(missing_ok=True)
            raise


def _contains_http(value: Any) -> bool:
    if isinstance(value, str):
        return bool(re.search(r"https?://", value, re.IGNORECASE))
    if isinstance(value, dict):
        return any(_contains_http(item) for item in value.values())
    if isinstance(value, list):
        return any(_contains_http(item) for item in value)
    return False


def _contains_forbidden_link_field(value: Any) -> bool:
    # Shared fail-closed detector: forbidden keys, target=_blank, raw and
    # encoded/obfuscated scheme references, protocol-relative and www hosts.
    return contains_prohibited_reference(value)


def validate_record(record: Any) -> bool:
    if not isinstance(record, dict) or _contains_http(record) or _contains_forbidden_link_field(record):
        return False
    paragraphs = record.get("body_paragraphs")
    if not isinstance(paragraphs, list) or not any(isinstance(p, str) and p.strip() for p in paragraphs):
        return False
    key = str(record.get("post_key", ""))
    if not re.fullmatch(r"[a-f0-9]{16,64}", key):
        return False
    image = str(record.get("image_url", ""))
    if not is_approved_media_path(image):
        return False
    return True


def validate_artifact(data: Any, min_posts: int = 1) -> None:
    if not isinstance(data, dict) or not isinstance(data.get("posts"), list):
        raise ValueError("artifact must be an object containing a posts array")
    posts = data["posts"]
    if len(posts) < min_posts:
        raise ValueError(f"artifact has {len(posts)} posts; minimum is {min_posts}")
    if int(data.get("count", len(posts))) != len(posts):
        raise ValueError("artifact count does not match posts length")
    meta = data.get("pool_meta")
    if not isinstance(meta, dict) or int(meta.get("pool_size", -1)) != len(posts):
        raise ValueError("artifact pool_meta.pool_size does not match posts length")
    if _contains_http(data):
        raise ValueError("artifact contains a prohibited external URL reference")
    keys: set[str] = set()
    for index, post in enumerate(posts):
        if not validate_record(post):
            raise ValueError(f"artifact post {index} failed schema or zero-link validation")
        if post["post_key"] in keys:
            raise ValueError(f"artifact contains duplicate post_key {post['post_key']}")
        keys.add(post["post_key"])
    # Artifact-wide pass over metadata (pool_meta, source_health, ...): link
    # keys and encoded/obfuscated references anywhere fail the build closed.
    if contains_prohibited_reference(data):
        raise ValueError("artifact contains a prohibited link field or obfuscated external reference")


def _read_jsonl(path: Path) -> list[dict[str, Any]]:
    records = []
    with path.open("r", encoding="utf-8") as handle:
        for line_no, line in enumerate(handle, 1):
            if not line.strip():
                continue
            try:
                record = json.loads(line)
            except json.JSONDecodeError as exc:
                raise ValueError(f"invalid staged JSON at {path}:{line_no}: {exc}") from exc
            if not isinstance(record, dict):
                raise ValueError(f"staged record at {path}:{line_no} is not an object")
            records.append(record)
    return records


def _read_pool(path: Path) -> tuple[list[dict[str, Any]], dict[str, Any]]:
    """Read current JSON pool format and legacy JSONL header+records."""
    text = path.read_text(encoding="utf-8")
    try:
        data = json.loads(text)
        if isinstance(data, dict) and isinstance(data.get("posts"), list):
            return data["posts"], dict(data.get("pool_meta", {}))
    except json.JSONDecodeError:
        pass
    rows = [json.loads(line) for line in text.splitlines() if line.strip()]
    if rows and isinstance(rows[0], dict) and isinstance(rows[0].get("pool_meta"), dict):
        return rows[1:], rows[0]["pool_meta"]
    raise ValueError(f"unsupported pool serialization in {path}; expected JSON or legacy JSONL")


@contextlib.contextmanager
def _publication_lock(output_path: Path):
    """Serialize refreshes targeting one canonical current artifact."""
    lock_key = hashlib.sha256(str(output_path.resolve()).encode("utf-8")).hexdigest()[:20]
    lock_path = Path(tempfile.gettempdir()) / f"vayuma-community-feed-{lock_key}.lock"
    with lock_path.open("a+") as lock_file:
        fcntl.flock(lock_file.fileno(), fcntl.LOCK_EX)
        try:
            yield
        finally:
            fcntl.flock(lock_file.fileno(), fcntl.LOCK_UN)


def _fsync_directory(directory: Path) -> None:
    fd = os.open(directory, os.O_RDONLY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def _atomic_commit(payloads: dict[Path, dict[str, Any]], min_posts: int) -> None:
    staged: dict[Path, Path] = {}
    backups: dict[Path, Path | None] = {}
    committed: list[Path] = []
    try:
        for destination, data in payloads.items():
            validate_artifact(data, min_posts=min_posts)
            destination.parent.mkdir(parents=True, exist_ok=True)
            fd, temp_name = tempfile.mkstemp(prefix=destination.name + ".", suffix=".tmp", dir=destination.parent)
            temp_path = Path(temp_name)
            staged[destination] = temp_path
            with os.fdopen(fd, "w", encoding="utf-8") as handle:
                json.dump(data, handle, ensure_ascii=False, separators=(",", ":"))
                handle.flush()
                os.fsync(handle.fileno())
            # Parse and validate the bytes actually staged for publication.
            with temp_path.open("r", encoding="utf-8") as handle:
                validate_artifact(json.load(handle), min_posts=min_posts)
            if destination.exists():
                fd, backup_name = tempfile.mkstemp(prefix=destination.name + ".", suffix=".bak", dir=destination.parent)
                os.close(fd)
                backup = Path(backup_name)
                shutil.copy2(destination, backup)
                backups[destination] = backup
            else:
                backups[destination] = None

        for destination, temp_path in staged.items():
            os.replace(temp_path, destination)
            committed.append(destination)
            _fsync_directory(destination.parent)
    except Exception:
        rollback_errors = []
        for destination in reversed(committed):
            backup = backups.get(destination)
            try:
                if backup is None:
                    destination.unlink(missing_ok=True)
                else:
                    os.replace(backup, destination)
                    backups[destination] = None
                _fsync_directory(destination.parent)
            except Exception as exc:
                rollback_errors.append(f"{destination}: {exc}")
        if rollback_errors:
            raise RuntimeError("artifact publication failed and rollback was incomplete: " + "; ".join(rollback_errors))
        raise
    finally:
        for path in staged.values():
            path.unlink(missing_ok=True)
        for backup in backups.values():
            if backup is not None:
                backup.unlink(missing_ok=True)


def _atomic_write_json(path: Path, payload: Any) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp_name = tempfile.mkstemp(prefix=path.name + ".", suffix=".tmp", dir=path.parent)
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as handle:
            json.dump(payload, handle, ensure_ascii=False, indent=2)
            handle.write("\n")
            handle.flush()
            os.fsync(handle.fileno())
        os.replace(tmp_name, path)
    except Exception:
        Path(tmp_name).unlink(missing_ok=True)
        raise


def _read_health(path: Path) -> dict[str, Any]:
    if not path.is_file():
        return {"generated_at": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()), "sources": []}
    data = json.loads(path.read_text(encoding="utf-8"))
    return data if isinstance(data, dict) else {"sources": []}


def _call_stage(command: list[str], label: str) -> bool:
    result = subprocess.run(command, capture_output=True, text=True)
    if result.stdout.strip():
        print(redact_urls(result.stdout.rstrip()))
    if result.returncode != 0:
        detail = result.stderr.strip() or result.stdout.strip() or "no subprocess diagnostics"
        # Build logs must never contain full external URLs.
        print(f"[error] required stage {label} failed (exit {result.returncode}): {redact_urls(detail)[-1500:]}", file=sys.stderr)
        return False
    if result.stderr.strip():
        print(redact_urls(result.stderr.rstrip()), file=sys.stderr)
    return True


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--input", type=Path, default=None,
                        help="explicit curated JSONL input; skips fetch/curate subprocesses")
    parser.add_argument("--fixture", action="store_true",
                        help="publish a clearly marked local fixture artifact; requires --input under the fixtures directory")
    parser.add_argument("--public-feed-only", action="store_true",
                        help="fetch only enabled sources explicitly approved for public feed publication")
    parser.add_argument("--output", type=Path, default=CURRENT_ARTIFACT)
    parser.add_argument("--pool-output", type=Path, default=POOL_ARTIFACT)
    parser.add_argument("--health-output", type=Path, default=None,
                        help="atomic JSON source-health report path (defaults beside current artifact)")
    parser.add_argument("--media-dir", type=Path, default=MEDIA_DIR)
    parser.add_argument("--work-dir", type=Path, default=None,
                        help="isolated stage files directory (defaults to a temporary directory)")
    parser.add_argument("--limit", type=int, default=2500)
    parser.add_argument("--pool-target", type=int, default=1000)
    parser.add_argument("--min-posts", type=int, default=1,
                        help="minimum unique posts required before either artifact can be replaced")
    parser.add_argument("--sources-file", type=Path, default=PIPELINE / "sources.json")
    args = parser.parse_args(argv)
    if args.health_output is None:
        args.health_output = args.output.with_name("community_feed_source_health.json")
    if not 1 <= args.limit <= 10000:
        parser.error("--limit must be between 1 and 10000")
    if not 1 <= args.pool_target <= 5000:
        parser.error("--pool-target must be between 1 and 5000")
    if args.min_posts < 1:
        parser.error("--min-posts must be at least 1")
    if args.output.resolve() == args.pool_output.resolve():
        parser.error("--output and --pool-output must be different paths")
    if args.fixture:
        fixture_root = (PIPELINE / "fixtures").resolve()
        if args.input is None:
            parser.error("--fixture requires --input under scripts/community_seed_pipeline/fixtures/")
        try:
            args.input.resolve().relative_to(fixture_root)
        except ValueError:
            parser.error("--fixture input must be inside scripts/community_seed_pipeline/fixtures/")

    try:
        with _publication_lock(args.output):
            source_config, cdn_allowlist = load_source_config(args.sources_file)
            if args.input is None:
                if args.work_dir is None:
                    with tempfile.TemporaryDirectory(prefix="vayuma-feed-build-") as directory:
                        return _run_stages(args, Path(directory), source_config, cdn_allowlist)
                args.work_dir.mkdir(parents=True, exist_ok=True)
                return _run_stages(args, args.work_dir, source_config, cdn_allowlist)
            if args.fixture:
                return _build_from_staged(args, args.input, None, source_config, cdn_allowlist, fixture_mode=True)
            return _build_from_staged(args, args.input, None, source_config, cdn_allowlist)
    except Exception as exc:
        print(f"[error] community feed refresh failed: {exc}", file=sys.stderr)
        return 1


def _run_stages(args: argparse.Namespace, work_dir: Path,
                source_config: dict[str, dict[str, Any]], cdn_allowlist: list[str]) -> int:
    fetched = work_dir / "fetched_sources.jsonl"
    staged = work_dir / "community_feed_staged.jsonl"
    curated_pool = work_dir / "curated_pool.json"
    report = work_dir / "curation_report.json"
    fetch_health = work_dir / "fetch_health.json"
    curate_health = work_dir / "curate_health.json"
    fetch_cmd = [sys.executable, str(PIPELINE / "fetch_sources.py"),
                 "--sources-file", str(args.sources_file), "--limit", str(args.limit),
                 "--pool-target", str(args.pool_target), "--output", str(fetched),
                 "--health-output", str(fetch_health),
                 "--previous-health", str(args.health_output)]
    if args.public_feed_only:
        fetch_cmd.append("--public-feed-only")
    if not _call_stage(fetch_cmd, "fetch_sources.py"):
        if fetch_health.is_file():
            _atomic_write_json(args.health_output, _read_health(fetch_health))
        return 1
    curate_cmd = [sys.executable, str(PIPELINE / "curate_and_dedupe.py"),
                  "--input", str(fetched), "--output", str(staged),
                  "--pool-output", str(curated_pool), "--report", str(report),
                  "--source-health", str(fetch_health), "--health-output", str(curate_health),
                  "--target", str(args.limit), "--pool-target", str(args.pool_target),
                  "--min-posts", str(args.min_posts)]
    if not _call_stage(curate_cmd, "curate_and_dedupe.py"):
        health_to_publish = curate_health if curate_health.is_file() else fetch_health
        if health_to_publish.is_file():
            _atomic_write_json(args.health_output, _read_health(health_to_publish))
        return 1
    source_health = _read_health(curate_health)
    _atomic_write_json(args.health_output, source_health)
    return _build_from_staged(args, staged, curated_pool, source_config, cdn_allowlist, source_health)


def _build_from_staged(args: argparse.Namespace, input_path: Path, pool_path: Path | None,
                       source_config: dict[str, dict[str, Any]], cdn_allowlist: list[str],
                       source_health: dict[str, Any] | None = None, fixture_mode: bool = False) -> int:
    if not input_path.is_file():
        raise FileNotFoundError(f"explicit fresh staged input not found: {input_path}")
    staged = _read_jsonl(input_path)
    if not staged:
        raise ValueError("staged input contains no source records")
    if pool_path is not None:
        pool_staged, source_pool_meta = _read_pool(pool_path)
    else:
        pool_staged, source_pool_meta = staged, {}
    if not pool_staged:
        raise ValueError("curated pool contains no source records")
    if isinstance(source_pool_meta, dict):
        embedded_health = source_pool_meta.pop("source_health", None)
        if source_health is None:
            source_health = embedded_health if isinstance(embedded_health, dict) else {}
    elif source_health is None:
        source_health = {}

    # Embedded diagnostics are sanitized before publication: link-bearing
    # keys (endpoint, url, ...) and any strippable reference are removed so
    # the artifact satisfies the zero-link invariant. The standalone health
    # report file keeps full operator diagnostics; only what is serialized
    # into the public feed is scrubbed here.
    source_health = sanitize_metadata(source_health) if isinstance(source_health, dict) else {}
    source_pool_meta = sanitize_metadata(source_pool_meta) if isinstance(source_pool_meta, dict) else {}

    ensure_circle_svgs(args.media_dir)
    image_cache: dict[tuple[str, str, str], tuple[str, bool, bool]] = {}
    counts = {"mirrored": 0, "svg_fallback": 0, "invalid_skipped": 0}

    def prepare(records: list[dict[str, Any]], cap: int) -> list[dict[str, Any]]:
        posts: list[dict[str, Any]] = []
        for raw_record in records[:cap]:
            record = strip_record_links(dict(raw_record))
            image_url = str(record.get("image_url", "") or "")
            circle = str(record.get("circle_slug", "general"))
            # Curated posts carry `source_id`; raw staged records carry
            # `_source_id`. Mirror eligibility must work for both.
            source_id = str(record.get("_source_id") or record.get("source_id") or "")
            cache_key = (image_url, circle, source_id)
            if cache_key not in image_cache:
                image_cache[cache_key] = mirror_image(image_url, circle, source_id,
                                                      source_config, cdn_allowlist, args.media_dir)
            local, mirrored, _ = image_cache[cache_key]
            record["image_url"] = local
            if mirrored:
                counts["mirrored"] += 1
            else:
                counts["svg_fallback"] += 1
                # A circle SVG fallback is not a photo: keep attribution honest.
                if str(record.get("image_kind", "")) == "photo":
                    record["image_kind"] = "circle_svg"
                    record["image_credit"] = ""
            if not validate_record(record):
                counts["invalid_skipped"] += 1
                continue
            posts.append(record)
        # IDs must be unique across each independently served artifact.
        unique: list[dict[str, Any]] = []
        seen: set[str] = set()
        for post in posts:
            if post["post_key"] not in seen:
                seen.add(post["post_key"])
                unique.append(post)
        return unique

    current_posts = prepare(staged, args.limit)
    pool_posts = prepare(pool_staged, args.pool_target)
    if len(current_posts) < args.min_posts or len(pool_posts) < args.min_posts:
        raise ValueError(f"insufficient valid unique records after validation: current={len(current_posts)}, pool={len(pool_posts)}, minimum={args.min_posts}")

    generated_at = time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime())
    version = sha256_text("|".join(p["post_key"] for p in pool_posts))[:16]
    if fixture_mode:
        source_health = {
            "generated_at": generated_at,
            "run_mode": "fixture",
            "live_fetch_performed": False,
            "sources": [{
                "id": "local_fixture",
                "status": "fixture_only",
                "attempted_at": generated_at,
                "last_successful_fetch_at": None,
                "records_received": len(staged),
                "records_accepted": len(current_posts),
                "records_rejected": max(0, len(staged) - len(current_posts)),
            }],
        }
    common_meta = {
        "generated_at": generated_at,
        "pool_target": args.pool_target,
        "cursor_version": version,
        "mirrored_images": counts["mirrored"],
        "svg_fallback_images": counts["svg_fallback"],
        "zero_link_enforced": True,
        "content_origin": "fixture_only" if fixture_mode else ("configured_sources" if source_health else "explicit_input"),
        "source_health": source_health if isinstance(source_health, dict) else {},
        "source_pool_meta": source_pool_meta,
    }
    current = {"posts": current_posts,
               "pool_meta": {**common_meta, "pool_size": len(current_posts)},
               "count": len(current_posts), "mirrored_images": counts["mirrored"],
               "svg_fallback_images": counts["svg_fallback"], "updated_at": generated_at}
    pool = {"posts": pool_posts,
            "pool_meta": {**common_meta, "pool_size": len(pool_posts)},
            "count": len(pool_posts), "updated_at": generated_at}
    _atomic_commit({args.output: current, args.pool_output: pool}, args.min_posts)
    if fixture_mode and isinstance(source_health, dict):
        try:
            _atomic_write_json(args.health_output, source_health)
        except OSError as exc:
            print(f"[warning] fixture artifact published but health report was not updated: {exc}", file=sys.stderr)
    referenced_media = {
        str(post.get("image_url", ""))[len("/assets/community-media/"):]
        for post in current_posts + pool_posts
        if str(post.get("image_url", "")).startswith("/assets/community-media/")
        and "/" not in str(post.get("image_url", ""))[len("/assets/community-media/"):]
    }
    removed_media = 0
    for media_file in args.media_dir.glob("*.webp"):
        if media_file.name not in referenced_media:
            media_file.unlink(missing_ok=True)
            removed_media += 1
    artifact_bytes = sum(path.stat().st_size for path in (args.output, args.pool_output) if path.is_file())
    media_bytes = sum(path.stat().st_size for path in args.media_dir.rglob("*") if path.is_file())
    print(f"Published current={args.output} ({len(current_posts)} posts), pool={args.pool_output} ({len(pool_posts)} posts); mirrored={counts['mirrored']}, svg_fallback={counts['svg_fallback']}, invalid_skipped={counts['invalid_skipped']}, stale_media_pruned={removed_media}")
    print(f"Artifact bytes={artifact_bytes}; media bytes={media_bytes}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
