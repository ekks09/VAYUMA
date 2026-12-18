#!/usr/bin/env python3
"""Validate a Docker-staged feed pair, rejecting fixture-only content."""
from __future__ import annotations

import json
import os
import sys
from pathlib import Path

PIPELINE = Path(__file__).resolve().parent
sys.path.insert(0, str(PIPELINE))
from refresh_feed import validate_artifact  # noqa: E402

app_root = Path(os.environ.get("VAYUMA_FEED_APP_ROOT", "/var/www/html/vayuma"))
artifact_dir = app_root / "assets" / "community-feed"
current = artifact_dir / "community_feed_current.json"
pool = artifact_dir / "community_feed_pool.json"
if current.exists() != pool.exists():
    raise SystemExit("current and pool feed artifacts must be packaged together")
if not current.is_file() or not pool.is_file():
    raise SystemExit("a validated non-fixture Community feed artifact pair is required for the web image")
for path in (current, pool):
    if not path.exists():
        continue
    try:
        artifact = json.loads(path.read_text(encoding="utf-8"))
        validate_artifact(artifact, min_posts=1)
    except Exception as exc:
        raise SystemExit(f"invalid packaged community artifact {path.name}: {exc}") from exc
    if artifact.get("pool_meta", {}).get("content_origin") == "fixture_only":
        raise SystemExit("refusing to package a fixture-only community feed")
print("packaged non-fixture Community feed artifacts are valid")
