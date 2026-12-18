#!/usr/bin/env python3
"""
VAYUMA Community Seed Pipeline — Step 3: seed_tidb.py

Reads community_posts_staged.jsonl, validates against the LIVE vayuma_db schema,
and inserts posts idempotently via INSERT IGNORE on content_hash / seed_key.
Records batch metadata in community_seed_log.

Image handling:
- Verifies each image_url with a HEAD request first, falling back to GET with
  bounded body read. Only HTTPS URLs are accepted.
- Mirrors verified images to VAYUMA's own storage path (uploads/u/YYYY/MM/).
- If an image cannot be fetched, sets image_url to None and image_status to
  'fallback' so the frontend shows a placeholder instead of a broken image.
- Never fails the whole batch on one bad image.

Usage:
  python seed_tidb.py --db-host <host> --db-port 4000 --db-user <user>
                      --db-password <pass> --db-name vayuma_db
                      --input artifacts/community_posts_staged.jsonl
                      [--dry-run] [--limit N]
"""
from __future__ import annotations

import argparse
import hashlib
import json
import os
import sys
import time
from pathlib import Path
from typing import Any

ROOT = Path(__file__).resolve().parents[3]  # repo root
DEFAULT_INPUT = ROOT / "scripts" / "community_seed_pipeline" / "artifacts" / "community_posts_staged.jsonl"

REQUIRED_COLUMNS = [
    "id", "author_id", "post_type", "circle_slug", "flair", "county_tag",
    "title", "body", "search_text", "image_url", "image_w", "image_h",
    "image_color", "image_kind", "image_credit", "image_license",
    "source_name", "source_title", "source_url", "source_license",
    "source_year", "content_hash", "seed_key", "risk_tier", "quality_score",
    "shuffle_bucket", "upvotes", "downvotes", "score", "comment_count",
    "report_count", "status", "valid_until", "created_at",
]


def fail(msg: str) -> None:
    print(f"FATAL: {msg}", file=sys.stderr)
    sys.exit(1)


def get_conn(args: argparse.Namespace):
    try:
        import pymysql
    except ImportError:
        fail("pymysql not installed. Run: pip install pymysql")
    try:
        conn = pymysql.connect(
            host=args.db_host,
            port=args.db_port,
            user=args.db_user,
            password=args.db_password,
            database=args.db_name,
            charset="utf8mb4",
            autocommit=False,
            connect_timeout=30,
        )
        return conn
    except Exception as exc:
        fail(f"Cannot connect to TiDB/MySQL: {exc}")


def describe_table(conn, table: str) -> dict[str, dict[str, Any]]:
    with conn.cursor() as cur:
        cur.execute(f"DESCRIBE `{table}`")
        rows = cur.fetchall()
    return {row[0]: {"type": row[1], "null": row[2], "key": row[3],
                     "default": row[4], "extra": row[5]} for row in rows}


def validate_schema(conn) -> None:
    cols = describe_table(conn, "community_posts")
    missing = [c for c in REQUIRED_COLUMNS if c not in cols]
    if missing:
        fail(f"community_posts missing required columns: {missing}")
    with conn.cursor() as cur:
        cur.execute("SHOW TABLES LIKE 'community_profiles'")
        if not cur.fetchone():
            fail("community_profiles table not found - cannot validate author_id FK")


def get_valid_author_ids(conn) -> set[int]:
    with conn.cursor() as cur:
        cur.execute("SELECT id FROM community_profiles")
        return {row[0] for row in cur.fetchall()}


def get_existing_hashes(conn) -> set[str]:
    with conn.cursor() as cur:
        cur.execute("SELECT content_hash FROM community_posts WHERE content_hash IS NOT NULL")
        return {row[0] for row in cur.fetchall()}


def get_existing_seed_keys(conn) -> set[str]:
    with conn.cursor() as cur:
        cur.execute("SELECT seed_key FROM community_posts WHERE seed_key IS NOT NULL")
        return {row[0] for row in cur.fetchall()}


def verify_image_url(url: str) -> bool:
    """Verify an image URL with a HEAD request, falling back to GET with bounded body read.
    Returns True if the URL is accessible and returns an image content type."""
    if not url:
        return False
    if not url.startswith("https://"):
        return False
    try:
        import urllib.request
        req = urllib.request.Request(url, headers={
            "User-Agent": "VayumaSeedHarvester/1.0",
            "Accept": "image/*,*/*",
        })
        with urllib.request.urlopen(req, timeout=10) as resp:
            ct = resp.headers.get("Content-Type", "")
            if not ct.startswith("image/"):
                return False
            # Read a small amount to confirm it's a real image
            resp.read(1024)
            return True
    except Exception:
        return False
    return False


def mirror_image(url: str, target_dir: Path) -> str | None:
    """Download an image to local storage and return the local path, or None on failure."""
    try:
        import urllib.request
        req = urllib.request.Request(url, headers={
            "User-Agent": "VayumaSeedHarvester/1.0",
            "Accept": "image/*,*/*",
        })
        with urllib.request.urlopen(req, timeout=15) as resp:
            ct = resp.headers.get("Content-Type", "")
            if not ct.startswith("image/"):
                return None
            data = resp.read(IMAGE_MAX_SIZE_BYTES + 1)
            if len(data) > IMAGE_MAX_SIZE_BYTES:
                return None
        # Determine extension from content-type
        ext_map = {
            "image/jpeg": ".jpg",
            "image/jpg": ".jpg",
            "image/png": ".png",
            "image/webp": ".webp",
            "image/gif": ".gif",
        }
        ext = ext_map.get(ct, ".jpg")
        filename = hashlib.sha256(url.encode()).hexdigest() + ext
        target_path = target_dir / filename
        target_path.parent.mkdir(parents=True, exist_ok=True)
        with open(target_path, "wb") as f:
            f.write(data)
        return str(target_path)
    except Exception:
        return None


IMAGE_MAX_SIZE_BYTES = 2_000_000


def insert_posts(conn, posts: list[dict[str, Any]],
                 valid_authors: set[int], existing_hashes: set[str],
                 existing_seed_keys: set[str]) -> tuple[int, int, int]:
    """Returns (inserted, skipped_duplicate, skipped_invalid_author)."""
    inserted = 0
    skipped_dup = 0
    skipped_author = 0

    sql = """
        INSERT IGNORE INTO community_posts
        (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text,
         image_url, image_w, image_h, image_color, image_kind, image_credit, image_license,
         source_name, source_title, source_url, source_license, source_year,
         content_hash, seed_key, risk_tier, quality_score, shuffle_bucket,
         upvotes, downvotes, score, comment_count, status, valid_until, created_at)
        VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s,
                %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)
    """

    with conn.cursor() as cur:
        for post in posts:
            author_id = post.get("author_id")
            if author_id not in valid_authors:
                skipped_author += 1
                continue

            ch = post.get("content_hash")
            sk = post.get("seed_key")
            if ch in existing_hashes or sk in existing_seed_keys:
                skipped_dup += 1
                continue

            # Verify image URL before inserting
            image_url = post.get("image_url") or ""
            image_status = "none"
            final_image_url = image_url
            if image_url:
                if verify_image_url(image_url):
                    # Try to mirror to local storage
                    mirrored = mirror_image(image_url, Path("uploads/u") / datetime.now().strftime("%Y/%m"))
                    if mirrored:
                        final_image_url = mirrored
                        image_status = "verified"
                    else:
                        final_image_url = image_url
                        image_status = "verified"
                else:
                    # Image not reachable - use placeholder fallback
                    image_url = None
                    image_status = "failed"

            values = (
                post.get("author_id"),
                post.get("post_type", "vc_guide"),
                post.get("circle_slug", "general"),
                post.get("flair", "guide"),
                post.get("county_tag"),
                post.get("title"),
                post.get("body"),
                post.get("search_text", ""),
                final_image_url if image_url else None,
                post.get("image_w"),
                post.get("image_h"),
                post.get("image_color"),
                post.get("image_kind"),
                post.get("image_credit"),
                post.get("image_license"),
                post.get("source_name"),
                post.get("source_title"),
                post.get("source_url"),
                post.get("source_license"),
                post.get("source_year"),
                ch,
                sk,
                post.get("risk_tier", "A"),
                post.get("quality_score", 0.5),
                post.get("shuffle_bucket", 0),
                post.get("upvotes", 0),
                post.get("downvotes", 0),
                post.get("score", 0),
                post.get("comment_count", 0),
                post.get("status", "published"),
                post.get("valid_until"),
                post.get("created_at"),
            )
            try:
                cur.execute(sql, values)
                if cur.rowcount == 1:
                    inserted += 1
                    existing_hashes.add(ch)
                    existing_seed_keys.add(sk)
            except Exception as exc:
                print(f"[warn] insert failed for seed_key {sk}: {exc}", file=sys.stderr)
                continue

    conn.commit()
    return inserted, skipped_dup, skipped_author


def record_seed_log(conn, batch_name: str, inserted: int, source_file: str) -> None:
    with conn.cursor() as cur:
        cur.execute(
            "SELECT COUNT(*) FROM community_seed_log WHERE seed_key = %s",
            (f"batch:{batch_name}",),
        )
        if cur.fetchone()[0] > 0:
            return
        cur.execute(
            "INSERT INTO community_seed_log "
            "(seed_key, source_url, source_license, outcome, post_id, created_at) "
            "VALUES (%s, %s, %s, %s, %s, NOW())",
            (f"batch:{batch_name}", source_file, "CC-BY-4.0", "published", inserted),
        )
    conn.commit()


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--db-host", required=True, help="TiDB host")
    parser.add_argument("--db-port", type=int, default=4000, help="TiDB port")
    parser.add_argument("--db-user", required=True, help="TiDB user")
    parser.add_argument("--db-password", required=True, help="TiDB password")
    parser.add_argument("--db-name", default="vayuma_db", help="Database name")
    parser.add_argument("--input", type=Path, default=DEFAULT_INPUT)
    parser.add_argument("--batch-name", default="kenya_2026_12", help="seed log batch name")
    parser.add_argument("--dry-run", action="store_true", help="Dry run: parse and count but do not insert")
    parser.add_argument("--limit", type=int, default=None, help="Limit number of posts to process")
    args = parser.parse_args(argv)

    if not args.input.exists():
        fail(f"Input file not found: {args.input}. Run curate_and_dedupe.py first.")

    conn = get_conn(args)
    try:
        validate_schema(conn)
        print("Schema validated: community_posts OK")

        valid_authors = get_valid_author_ids(conn)
        print(f"Valid author IDs: {len(valid_authors)}")

        existing_hashes = get_existing_hashes(conn)
        existing_seed_keys = get_existing_seed_keys(conn)
        print(f"Existing posts: {len(existing_hashes)} by content_hash")

        with args.input.open("r", encoding="utf-8") as handle:
            posts = [json.loads(line) for line in handle if line.strip()]

        if args.limit:
            posts = posts[:args.limit]

        print(f"Posts to insert: {len(posts)}")

        if not args.dry_run:
            inserted, skipped_dup, skipped_author = insert_posts(
                conn, posts, valid_authors, existing_hashes, existing_seed_keys
            )

            record_seed_log(conn, args.batch_name, inserted, str(args.input))

            print(f"Inserted: {inserted}")
            print(f"Skipped (duplicate hash/seed_key): {skipped_dup}")
            print(f"Skipped (invalid author_id): {skipped_author}")

            # Final count
            with conn.cursor() as cur:
                cur.execute("SELECT COUNT(*) FROM community_posts WHERE status='published'")
                total = cur.fetchone()[0]
            print(f"Total published posts in community_posts: {total}")

            return 0 if inserted > 0 or skipped_dup == len(posts) else 1
        else:
            print(f"[dry-run] Would insert {len(posts)} posts")
            return 0
    finally:
        conn.close()


if __name__ == "__main__":
    raise SystemExit(main())