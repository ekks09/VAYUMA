#!/usr/bin/env python3
"""
VAYUMA Community Seed Pipeline — Step 4: verify_seed.py

Runs post-import SQL checks against vayuma_db and prints a summary table.
"""
from __future__ import annotations

import argparse
import sys
from pathlib import Path
from typing import Any

ROOT = Path(__file__).resolve().parents[3]


def get_conn(args: argparse.Namespace):
    try:
        import pymysql
    except ImportError:
        print("FATAL: pymysql not installed. Run: pip install pymysql", file=sys.stderr)
        sys.exit(1)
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
        print(f"FATAL: Cannot connect to TiDB/MySQL: {exc}", file=sys.stderr)
        sys.exit(1)


def query_one(conn, sql: str, params: tuple = ()) -> Any:
    with conn.cursor() as cur:
        cur.execute(sql, params)
        row = cur.fetchone()
        return row[0] if row else None


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--db-host", required=True, help="TiDB host")
    parser.add_argument("--db-port", type=int, default=4000, help="TiDB port")
    parser.add_argument("--db-user", required=True, help="TiDB user")
    parser.add_argument("--db-password", required=True, help="TiDB password")
    parser.add_argument("--db-name", default="vayuma_db", help="Database name")
    args = parser.parse_args(argv)

    conn = get_conn(args)
    try:
        checks = []

        # 1. Total posts
        total = query_one(conn, "SELECT COUNT(*) FROM community_posts")
        checks.append(("Total community_posts", total, None, ">= 1000"))

        # 2. Published posts
        published = query_one(conn, "SELECT COUNT(*) FROM community_posts WHERE status='published'")
        checks.append(("Published posts", published, None, ">= 1000"))

        # 3. Unique titles
        unique_titles = query_one(conn, "SELECT COUNT(DISTINCT title) FROM community_posts")
        checks.append(("Unique titles", unique_titles, None, "== total"))

        # 4. Unique bodies
        unique_bodies = query_one(conn, "SELECT COUNT(DISTINCT body) FROM community_posts")
        checks.append(("Unique bodies", unique_bodies, None, "== total"))

        # 5. Orphaned posts (author_id not in community_profiles)
        orphaned = query_one(conn, """
            SELECT COUNT(*) FROM community_posts cp
            LEFT JOIN community_profiles u ON u.id = cp.author_id
            WHERE u.id IS NULL
        """)
        checks.append(("Orphaned posts", orphaned, 0, "0"))

        # 6. Duplicate content_hash
        dup_hash = query_one(conn, """
            SELECT COUNT(*) FROM (
                SELECT content_hash FROM community_posts
                WHERE content_hash IS NOT NULL
                GROUP BY content_hash HAVING COUNT(*) > 1
            ) t
        """)
        checks.append(("Duplicate content_hash", dup_hash, 0, "0"))

        # 7. Duplicate seed_key
        dup_seed = query_one(conn, """
            SELECT COUNT(*) FROM (
                SELECT seed_key FROM community_posts
                WHERE seed_key IS NOT NULL
                GROUP BY seed_key HAVING COUNT(*) > 1
            ) t
        """)
        checks.append(("Duplicate seed_key", dup_seed, 0, "0"))

        # 8. Posts per circle
        print("\nPosts per circle:")
        with conn.cursor() as cur:
            cur.execute("""
                SELECT circle_slug, COUNT(*) AS n
                FROM community_posts
                GROUP BY circle_slug
                ORDER BY n DESC
            """)
            for row in cur.fetchall():
                print(f"  {row[0]}: {row[1]}")

        # 9. Posts per author role (if users table has role)
        try:
            with conn.cursor() as cur:
                cur.execute("""
                    SELECT u.role, COUNT(*) AS n
                    FROM community_posts cp
                    JOIN community_profiles u ON u.id = cp.author_id
                    GROUP BY u.role
                    ORDER BY n DESC
                """)
                print("\nPosts per author role:")
                for row in cur.fetchall():
                    print(f"  {row[0]}: {row[1]}")
        except Exception as exc:
            print(f"\n[skip] role breakdown unavailable: {exc}")

        # 10. Seed log latest entries
        print("\nLatest community_seed_log entries:")
        try:
            with conn.cursor() as cur:
                cur.execute("""
                    SELECT seed_key, outcome, post_id, created_at
                    FROM community_seed_log
                    ORDER BY id DESC LIMIT 5
                """)
                for row in cur.fetchall():
                    print(f"  {row[0]} | {row[1]} | post_id={row[2]} | {row[3]}")
        except Exception as exc:
            print(f"\n[skip] seed_log unavailable: {exc}")

        # Print summary table
        print("\n" + "=" * 60)
        print("VERIFICATION SUMMARY")
        print("=" * 60)
        all_pass = True
        for name, value, expected, target in checks:
            status = "PASS"
            if expected is not None and value != expected:
                status = "FAIL"
                all_pass = False
            elif target == ">= 1000" and (value is None or value < 1000):
                status = "FAIL"
                all_pass = False
            print(f"  {name}: {value}  [target: {target}]  [{status}]")
        print("=" * 60)

        return 0 if all_pass else 1
    finally:
        conn.close()


if __name__ == "__main__":
    raise SystemExit(main())
