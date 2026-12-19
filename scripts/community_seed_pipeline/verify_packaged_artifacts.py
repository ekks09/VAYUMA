#!/usr/bin/env python3
"""Validate a Docker-staged feed pair, rejecting fixture-only, stale,
media-incomplete, or link-unsafe artifacts.

Run by the Docker build immediately after refresh_feed.py. It fails closed
unless the packaged pair is: present together, schema-valid, zero-link safe
(recursive), non-fixture, freshly generated within this build window, and
complete for every referenced first-party media asset.
"""
from __future__ import annotations

import json
import os
import sys
from datetime import datetime, timezone
from pathlib import Path

PIPELINE = Path(__file__).resolve().parent
sys.path.insert(0, str(PIPELINE))
from link_safety import is_approved_media_path  # noqa: E402
from refresh_feed import validate_artifact  # noqa: E402

app_root = Path(os.environ.get("VAYUMA_FEED_APP_ROOT", "/var/www/html/vayuma"))
artifact_dir = app_root / "assets" / "community-feed"
current = artifact_dir / "community_feed_current.json"
pool = artifact_dir / "community_feed_pool.json"

if current.exists() != pool.exists():
    raise SystemExit("current and pool feed artifacts must be packaged together")
if not current.is_file() or not pool.is_file():
    raise SystemExit("a validated non-fixture Community feed artifact pair is required for the web image")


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


def check_media(path: Path, artifact: dict) -> None:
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


current_artifact = load_artifact(current)
pool_artifact = load_artifact(pool)
check_fresh(current, current_artifact)
check_fresh(pool, pool_artifact)
check_media(current, current_artifact)
check_media(pool, pool_artifact)
print("packaged non-fixture Community feed artifacts are fresh, media-complete, and zero-link safe")
