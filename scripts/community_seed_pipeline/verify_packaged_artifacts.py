#!/usr/bin/env python3
"""Validate the packaged application's Community feed assets.

Two modes:

* Default (post-refresh verification): the artifact pair is REQUIRED and must
  have been generated inside the freshness window (VAYUMA_FEED_MAX_AGE_MINUTES,
  default 360). Run right after refresh_feed.py so a stale, half-written or
  fixture-only pair can never ship.

* --offline (Docker image build): image construction never contacts external
  content providers and never generates feed content. The static package is
  validated fail-closed (source manifest schema and media policy, fixture
  catalogue readability, link-safety behaviour, pipeline imports) and, if an
  artifact pair happens to be present, every content-integrity check still
  runs — only the build-window freshness requirement is skipped, because
  freshness is a property of runtime ingestion (cron/community_ingest.php +
  the Community Feed Refresh workflow), not of image construction.

Neither mode may weaken: pair-together, schema, non-fixture, zero-link-safe
or media-completeness checks. Neither mode performs any network I/O.
"""
from __future__ import annotations

import argparse
import json
import os
import sys
from datetime import datetime, timezone
from pathlib import Path

PIPELINE = Path(__file__).resolve().parent
sys.path.insert(0, str(PIPELINE))
from fetch_sources import load_manifest  # noqa: E402
from link_safety import is_approved_media_path  # noqa: E402
from refresh_feed import validate_artifact  # noqa: E402


def _pipeline_dir() -> Path:
    override = os.environ.get("VAYUMA_FEED_PIPELINE_DIR", "")
    return Path(override).resolve() if override else PIPELINE


def _app_root() -> Path:
    return Path(os.environ.get("VAYUMA_FEED_APP_ROOT", "/var/www/html/vayuma"))


def load_artifact(path: Path) -> dict:
    try:
        artifact = json.loads(path.read_text(encoding="utf-8"))
    except Exception as exc:
        raise SystemExit(f"invalid packaged community artifact {path.name}: unreadable JSON: {exc}") from exc
    try:
        validate_artifact(artifact, min_posts=1)
    except Exception as exc:
        raise SystemExit(f"invalid packaged community artifact {path.name}: {exc}") from exc
    if artifact.get("pool_meta", {}).get("content_origin") == "fixture_only":
        raise SystemExit("refusing to package a fixture-only community feed")
    return artifact


def check_fresh(path: Path, artifact: dict) -> None:
    """Reject artifacts that were not generated during this build."""
    stamp = str((artifact.get("pool_meta") or {}).get("generated_at") or artifact.get("updated_at") or "")
    try:
        generated = datetime.strptime(stamp, "%Y-%m-%dT%H:%M:%SZ").replace(tzinfo=timezone.utc)
    except ValueError:
        raise SystemExit(
            f"stale packaged community artifact {path.name}: missing or invalid generated_at timestamp"
        ) from None
    age_minutes = (datetime.now(timezone.utc) - generated).total_seconds() / 60.0
    max_age_minutes = float(os.environ.get("VAYUMA_FEED_MAX_AGE_MINUTES", "360"))
    if age_minutes > max_age_minutes:
        raise SystemExit(
            f"stale packaged community artifact {path.name}: generated {age_minutes:.0f} minutes ago "
            f"(maximum allowed {max_age_minutes:.0f})"
        )
    if age_minutes < -30:
        raise SystemExit(
            f"unverifiable packaged community artifact {path.name}: generated_at is in the future"
        )


def check_media(path: Path, artifact: dict, app_root: Path) -> None:
    """Every referenced first-party media asset must exist in the image.

    Hashed community_image.php upload paths are runtime-managed (written by
    live uploads, never packaged in the image), so their approved form is
    verified here while seed media under /assets/community-media/ must exist.
    """
    for index, post in enumerate(artifact.get("posts", [])):
        image = str(post.get("image_url", ""))
        if not is_approved_media_path(image):
            raise SystemExit(
                f"packaged community artifact {path.name} post {index} references unapproved media"
            )
        if image.startswith("/assets/community-media/"):
            relative = image[len("/assets/community-media/"):]
            if not (app_root / "assets" / "community-media" / relative).is_file():
                raise SystemExit(
                    f"packaged community artifact {path.name} post {index} references missing local media {image}"
                )


def validate_pair(app_root: Path, require_fresh: bool) -> tuple[dict, dict]:
    artifact_dir = app_root / "assets" / "community-feed"
    current = artifact_dir / "community_feed_current.json"
    pool = artifact_dir / "community_feed_pool.json"
    if current.exists() != pool.exists():
        raise SystemExit("current and pool feed artifacts must be packaged together")
    if not current.is_file() or not pool.is_file():
        raise SystemExit("a validated non-fixture Community feed artifact pair is required for the web image")
    current_artifact = load_artifact(current)
    pool_artifact = load_artifact(pool)
    if require_fresh:
        check_fresh(current, current_artifact)
        check_fresh(pool, pool_artifact)
    check_media(current, current_artifact, app_root)
    check_media(pool, pool_artifact, app_root)
    return current_artifact, pool_artifact


def validate_static_package(pipeline_dir: Path) -> None:
    """Fail-closed validation of everything the image must ship besides an
    artifact: source manifest schema + media policy, fixture catalogue
    readability, link-safety behaviour and pipeline imports. No network."""
    manifest_path = pipeline_dir / "sources.json"
    if not manifest_path.is_file() or manifest_path.stat().st_size == 0:
        raise SystemExit("packaged source manifest sources.json is missing or empty")
    try:
        manifest = load_manifest(manifest_path)
    except Exception as exc:
        raise SystemExit(f"packaged source manifest sources.json is invalid: {exc}") from exc
    if not isinstance(manifest.get("sources"), list) or not manifest["sources"]:
        raise SystemExit("packaged source manifest sources.json declares no sources")

    fixture_path = pipeline_dir / "fixtures" / "community_feed_fixture.jsonl"
    if not fixture_path.is_file() or fixture_path.stat().st_size == 0:
        raise SystemExit("packaged fixture catalogue fixtures/community_feed_fixture.jsonl is missing or empty")
    rows = 0
    for line_no, line in enumerate(fixture_path.read_text(encoding="utf-8").splitlines(), 1):
        if not line.strip():
            continue
        try:
            row = json.loads(line)
        except json.JSONDecodeError as exc:
            raise SystemExit(f"packaged fixture catalogue is corrupt at line {line_no}: {exc}") from exc
        if not isinstance(row, dict) or not str(row.get("title", "")).strip():
            raise SystemExit(f"packaged fixture catalogue row {line_no} has no title")
        rows += 1
    if rows < 1:
        raise SystemExit("packaged fixture catalogue contains no records")

    # Link-safety must be operational in the image: approved first-party media
    # paths pass, anything scheme-bearing or external fails closed.
    if is_approved_media_path("javascript:alert(1)") or is_approved_media_path("https://evil.example/x.png"):
        raise SystemExit("link-safety media approval is not failing closed")
    if not is_approved_media_path("/assets/community-media/circles/maize.svg"):
        raise SystemExit("link-safety media approval rejects approved first-party media")
    if not callable(validate_artifact):
        raise SystemExit("refresh_feed.validate_artifact is unavailable in the packaged pipeline")


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--offline", action="store_true",
                        help="Docker build mode: validate the static package only; "
                             "skip build-window freshness (runtime ingestion owns freshness)")
    args = parser.parse_args(argv)
    pipeline_dir = _pipeline_dir()
    app_root = _app_root()

    validate_static_package(pipeline_dir)

    artifact_dir = app_root / "assets" / "community-feed"
    current = artifact_dir / "community_feed_current.json"
    pool = artifact_dir / "community_feed_pool.json"
    pair_present = current.is_file() or pool.is_file()

    if not pair_present:
        if args.offline:
            print("offline package verification passed: source manifest, fixture catalogue and "
                  "link-safety are intact; no feed artifact is packaged (runtime ingestion "
                  "populates the refreshable Community feed cache after deployment)")
            return 0
        raise SystemExit("a validated non-fixture Community feed artifact pair is required for the web image")

    current_artifact, pool_artifact = validate_pair(app_root, require_fresh=not args.offline)
    if args.offline:
        print("offline package verification passed: static package intact and the packaged "
              "artifact pair is schema-valid, non-fixture, media-complete and zero-link safe "
              "(freshness enforced by runtime ingestion, not image construction)")
    else:
        print("packaged non-fixture Community feed artifacts are fresh, media-complete, and zero-link safe")
    # Explicitly reference both loaded artifacts so pair symmetry stays visible
    # to static analysis and future refactors.
    assert isinstance(current_artifact, dict) and isinstance(pool_artifact, dict)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
