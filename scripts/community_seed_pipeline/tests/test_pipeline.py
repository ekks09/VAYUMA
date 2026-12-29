import contextlib
import http.server
import io
import json
import os
import shutil
import ssl
import subprocess
import tempfile
import threading
import time
import unittest
import urllib.error
from pathlib import Path
from types import SimpleNamespace
from unittest import mock

import sys
PIPELINE = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(PIPELINE))
import curate_and_dedupe
import fetch_sources
import pipeline_tls
import refresh_feed


class FakeHeaders(dict):
    pass


class FakeResponse:
    headers = FakeHeaders({"Content-Type": "image/png"})
    def __enter__(self): return self
    def __exit__(self, *args): return False
    def read(self, size=-1): return b"fixture-image-bytes"


class FakeImage:
    def convert(self, mode): return self
    def thumbnail(self, size): pass
    def save(self, output, format, quality): output.write(b"webp-fixture")


class PipelineTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.root = Path(self.tmp.name)
        self.media = self.root / "media"

    def tearDown(self):
        self.tmp.cleanup()

    def test_source_manifest_and_docker_artifact_contract(self):
        manifest = json.loads((PIPELINE / "sources.json").read_text(encoding="utf-8"))
        self.assertIs(manifest.get("cdn_fallback_enabled"), False)
        self.assertEqual(manifest.get("image_cdn_allowlist"), [])
        self.assertEqual(manifest.get("image_fallback"), "local_circle_svg")
        self.assertTrue(manifest["sources"])
        for source in manifest["sources"]:
            self.assertIs(source.get("allow_cdn_fallback"), False)
            self.assertEqual(source.get("image_fallback"), "local_circle_svg")
            if source.get("allow_image_mirror"):
                self.assertEqual(source.get("image_mirror_format"), "webp")
        self.assertEqual(refresh_feed.CURRENT_ARTIFACT,
                         PIPELINE.parents[1] / "VAYUMA_8/vayuma/assets/community-feed/community_feed_current.json")
        render = (PIPELINE.parents[1] / "render.yaml").read_text(encoding="utf-8")
        dockerfile = (PIPELINE.parents[1] / "VAYUMA_8/Dockerfile").read_text(encoding="utf-8")
        dockerignore = (PIPELINE.parents[1] / ".dockerignore").read_text(encoding="utf-8")
        self.assertIn("dockerContext: .", render)
        self.assertIn("COPY VAYUMA_8/vayuma/", dockerfile)
        self.assertIn("COPY scripts/community_seed_pipeline/", dockerfile)
        self.assertIn("python3 python3-pil", dockerfile)
        self.assertIn("community_seed_pipeline/artifacts", dockerignore)
        self.assertIn("VAYUMA_8/vayuma/assets/community-feed/*.json", dockerignore,
                      "runtime feed cache must never leak into the build context")
        # Deterministic build contract: no live ingestion during image construction.
        self.assertNotIn("refresh_feed.py", dockerfile,
                         "the Docker build must not fetch external content providers")
        self.assertNotIn("--public-feed-only", dockerfile)
        self.assertIn("verify_packaged_artifacts.py --offline", dockerfile)
        self.assertIn("python3 /opt/vayuma/community_seed_pipeline/verify_packaged_artifacts.py", dockerfile)
        self.assertIn("fixture-only community feed", (PIPELINE / "verify_packaged_artifacts.py").read_text(encoding="utf-8"))
        self.assertTrue((PIPELINE / "verify_packaged_artifacts.py").is_file())

    def test_offline_fixture_publication_marks_artifact_and_failed_refresh_preserves_it(self):
        fixture = PIPELINE / "fixtures" / "community_feed_fixture.jsonl"
        current = self.root / "community_feed_current.json"
        pool = self.root / "community_feed_pool.json"
        health = self.root / "community_feed_source_health.json"
        common = ["--fixture", "--input", str(fixture), "--sources-file", str(PIPELINE / "sources.json"),
                  "--output", str(current), "--pool-output", str(pool), "--health-output", str(health),
                  "--media-dir", str(self.media), "--limit", "3", "--pool-target", "3"]
        self.assertEqual(refresh_feed.main(common + ["--min-posts", "3"]), 0)
        current_data = json.loads(current.read_text(encoding="utf-8"))
        pool_data = json.loads(pool.read_text(encoding="utf-8"))
        health_data = json.loads(health.read_text(encoding="utf-8"))
        self.assertEqual(current_data["count"], 3)
        self.assertEqual(pool_data["count"], 3)
        self.assertEqual(current_data["pool_meta"]["content_origin"], "fixture_only")
        self.assertFalse(health_data["live_fetch_performed"])
        self.assertEqual(health_data["sources"][0]["status"], "fixture_only")
        before = current.read_bytes(), pool.read_bytes()
        self.assertEqual(refresh_feed.main(common + ["--min-posts", "4"]), 1)
        self.assertEqual((current.read_bytes(), pool.read_bytes()), before,
                         "insufficient fixture rows must not replace last-known-good files")

    def test_public_feed_only_mode_does_not_fetch_nonpublic_enabled_sources(self):
        sources = [
            {"id": "eligible", "name": "Eligible", "endpoint": "https://allowed.test/", "type": "test", "parser": "test",
             "enabled": True, "public_feed_eligible": True, "category_map": {}, "localization": {},
             "timeout_sec": 2, "retry_attempts": 1, "reliability_class": "test"},
            {"id": "review_only", "name": "Review only", "endpoint": "https://allowed.test/", "type": "test", "parser": "test",
             "enabled": True, "public_feed_eligible": False, "category_map": {}, "localization": {},
             "timeout_sec": 2, "retry_attempts": 1, "reliability_class": "test"},
        ]
        output = self.root / "public.jsonl"
        health = self.root / "health.json"
        calls = []
        def fake_fetch(source, seen, limit):
            calls.append(source["id"])
            source["_attempts_used"] = 1
            return [{"external_id": "1", "title": "Actual forecast summary"}]
        with (
            mock.patch.object(fetch_sources, "load_manifest", return_value={"sources": sources, "health_report": "health.json"}),
            mock.patch.dict(fetch_sources.FETCHERS, {"test": fake_fetch}),
        ):
            status = fetch_sources.main(["--sources-file", str(self.root / "manifest.json"),
                "--public-feed-only", "--output", str(output), "--health-output", str(health)])
        self.assertEqual(status, 0)
        self.assertEqual(calls, ["eligible"])
        report = json.loads(health.read_text(encoding="utf-8"))
        states = {row["id"]: row["status"] for row in report["sources"]}
        self.assertEqual(states["eligible"], "ok")
        self.assertEqual(states["review_only"], "disabled")

    def test_packaging_rejects_missing_or_fixture_feed_pair(self):
        verifier = PIPELINE / "verify_packaged_artifacts.py"
        env = dict(os.environ, VAYUMA_FEED_APP_ROOT=str(self.root / "empty-app"))
        result = __import__("subprocess").run([sys.executable, str(verifier)], env=env,
            capture_output=True, text=True)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("artifact pair is required", result.stderr)

    def test_rss_relief_and_kamis_parsers_use_fixture_payloads(self):
        manifest = json.loads((PIPELINE / "sources.json").read_text(encoding="utf-8"))
        sources = {row["id"]: row for row in manifest["sources"]}
        rss = b'''<rss version="2.0"><channel><item><title>Kenya maize harvest outlook</title><link>https://www.fao.org/news/a?utm_source=feed</link><description>Updated crop and rainfall outlook for Kenyan farmers.</description><pubDate>Thu, 17 Dec 2026 10:00:00 GMT</pubDate></item></channel></rss>'''
        parsed_rss = fetch_sources.parse_feed_xml(rss, sources["fao_news_en"])
        self.assertEqual(len(parsed_rss), 1)
        self.assertEqual(parsed_rss[0]["source_url"], "https://www.fao.org/news/a")
        self.assertEqual(parsed_rss[0]["category"], "crops")
        self.assertEqual(parsed_rss[0]["language"], "en")

        relief = dict(sources["reliefweb_kenya_agriculture"], public_feed_eligible=False)
        relief_payload = json.dumps({"data": [{"id": "report-1", "fields": {
            "title": "Kenya drought impacts maize harvest and food security",
            "url": "https://reliefweb.int/report/kenya/report-1?utm_source=feed",
            "date": {"created": "2026-12-17T08:00:00+00:00"},
            "language": [{"code": "en"}],
        }}]}).encode()
        with mock.patch.object(fetch_sources, "safe_get", return_value=relief_payload):
            parsed_relief = fetch_sources.fetch_reliefweb(relief, set(), 10)
        self.assertEqual(len(parsed_relief), 1)
        self.assertEqual(parsed_relief[0]["category"], "weather")
        self.assertEqual(parsed_relief[0]["_public_feed_eligible"], False)
        self.assertEqual(parsed_relief[0]["published_at"], "2026-12-17 08:00:00")

        # Open-Meteo is weather data, never a Community post source: the
        # connector and its parser must not exist in this pipeline any more.
        self.assertNotIn("open_meteo_daily", fetch_sources.FETCHERS)
        self.assertNotIn("open_meteo_agriculture", sources)

        kamis_html = b'''<table><tr><th>Commodity</th><th>Market</th><th>Wholesale Price</th><th>Unit</th><th>Date</th></tr><tr><td>Maize</td><td>Nakuru</td><td>KES 3,400</td><td>90 kg bag</td><td>2026-12-17</td></tr></table>'''
        market = fetch_sources.parse_kamis_tables(kamis_html, sources["kamis_market_bulletins"])
        self.assertEqual(len(market), 1)
        self.assertIn("KES 3400", market[0]["title"])
        self.assertEqual(market[0]["category"], "markets")
        self.assertEqual(market[0]["county_tag"], "Nakuru")

    def test_source_health_records_real_attempts_and_preserves_last_success(self):
        fixture = self.root / "feed.xml"
        fixture.write_bytes(b'''<rss><channel><item><title>Kenya maize crop report</title><link>https://fixture.invalid/item/1</link><description>Crop report for Kenyan maize farmers.</description><pubDate>Thu, 17 Dec 2026 10:00:00 GMT</pubDate></item></channel></rss>''')
        manifest_path = self.root / "sources.json"
        source = {"id": "fixture_rss", "name": "Fixture RSS", "endpoint": "https://fixture.invalid/feed.xml",
            "type": "rss", "parser": "rss_atom_metadata", "enabled": True,
            "allowed_hosts": ["fixture.invalid"], "circle_slug": "general",
            "category_map": {"crops": ["maize", "crop"]}, "content_language": "en",
            "localization": {"policy": "preserve_source_language", "supported_languages": ["en", "sw"], "fallback": "en"},
            "timeout_sec": 2, "retry_attempts": 2, "retry_backoff_sec": 0.1, "max_items": 10,
            "reliability_class": "research_org", "public_feed_eligible": True,
            "allow_cdn_fallback": False, "allow_image_mirror": False, "image_mirror_format": None,
            "image_fallback": "local_circle_svg"}
        disabled = dict(source, id="disabled_kamis", name="Disabled KAMIS", enabled=False,
                        disabled_reason="terms verification required")
        manifest_path.write_text(json.dumps({"cdn_fallback_enabled": False, "image_cdn_allowlist": [],
            "health_schema_version": 1, "source_reliability_classes": {"research_org": 0.9},
            "sources": [source, disabled]}), encoding="utf-8")
        health_path = self.root / "health.json"
        health_path.write_text(json.dumps({"sources": [{"id": "fixture_rss", "last_successful_fetch": "2026-12-01T00:00:00Z"}]}))
        output = self.root / "records.jsonl"
        args = ["--sources-file", str(manifest_path), "--output", str(output),
                "--health-output", str(health_path), "--dry-run"]
        with mock.patch.object(fetch_sources, "safe_get", return_value=fixture.read_bytes()):
            self.assertEqual(fetch_sources.main(args), 0)
        healthy = json.loads(health_path.read_text())
        result = {row["id"]: row for row in healthy["sources"]}
        self.assertEqual(result["fixture_rss"]["status"], "ok")
        self.assertEqual(result["fixture_rss"]["records_received"], 1)
        self.assertEqual(result["fixture_rss"]["records_ingested"], 1)
        self.assertEqual(result["fixture_rss"]["records_accepted"], 0)  # curation owns publication acceptance
        self.assertNotEqual(result["fixture_rss"]["last_successful_fetch"], "2026-12-01T00:00:00Z")
        self.assertEqual(result["disabled_kamis"]["status"], "disabled")

        with mock.patch.object(fetch_sources, "safe_get", side_effect=fetch_sources.SourceFetchError("blocked egress")):
            self.assertEqual(fetch_sources.main(args), 1)
        failed = json.loads(health_path.read_text())
        failed_source = next(row for row in failed["sources"] if row["id"] == "fixture_rss")
        self.assertEqual(failed_source["status"], "failed")
        self.assertEqual(failed_source["last_successful_fetch"], result["fixture_rss"]["last_successful_fetch"])
        self.assertIn("blocked egress", failed_source["failure"])

    def test_curator_orders_candidates_by_quality_before_category_caps(self):
        now = curate_and_dedupe.datetime.now(curate_and_dedupe.timezone.utc)
        recent = self.source_record("Maize rainfall planting advisory for farmers", "Maize farmers should prepare fields before forecast rainfall.", "recent")
        recent["published_at"] = now.strftime("%Y-%m-%d %H:%M:%S")
        recent["_source_reliability_class"] = "official_api"
        older = self.source_record("Maize planting reference note", "A reference for crop planting and soil preparation.", "older")
        older["published_at"] = "2020-01-01 00:00:00"
        older["_source_reliability_class"] = "research_org"
        staged = self.root / "ranked.jsonl"
        self.write_jsonl(staged, [older, recent])
        output, pool, report = self.root / "ranked.jsonl.out", self.root / "ranked.pool.json", self.root / "ranked.report.json"
        code = curate_and_dedupe.main(["--input", str(staged), "--output", str(output), "--pool-output", str(pool),
            "--report", str(report), "--target", "5", "--pool-target", "5", "--min-posts", "1"])
        self.assertEqual(code, 0)
        curated = [json.loads(line) for line in output.read_text().splitlines()]
        self.assertEqual(curated[0]["title"], recent["title"])
        self.assertGreater(curated[0]["quality_score"], curated[1]["quality_score"])

    def test_candidate_score_uses_real_relevance_freshness_and_source_class(self):
        now = curate_and_dedupe.datetime(2026, 12, 18, tzinfo=curate_and_dedupe.timezone.utc)
        recent = {"title": "Maize planting and rainfall for farmers", "excerpt": "Crop report", "published_at": "2026-12-17 08:00:00", "_source_reliability_class": "official_api"}
        old = {"title": "Maize planting and rainfall for farmers", "excerpt": "Crop report", "published_at": "2024-01-01 08:00:00", "_source_reliability_class": "national_news"}
        recent_score = curate_and_dedupe.candidate_score(recent, "crops", now)
        old_score = curate_and_dedupe.candidate_score(old, "crops", now)
        self.assertGreater(recent_score["freshness"], old_score["freshness"])
        self.assertGreater(recent_score["source_reliability"], old_score["source_reliability"])
        self.assertGreater(recent_score["quality_score"], old_score["quality_score"])
        self.assertEqual(curate_and_dedupe.normalized_title_hash("maize", " Maize: Planting! "),
                         curate_and_dedupe.normalized_title_hash("maize", "maize planting"))
        self.assertNotEqual(curate_and_dedupe.normalized_title_hash("maize", "maize planting"),
                            curate_and_dedupe.normalized_title_hash("dairy", "maize planting"))

    def source_record(self, title, excerpt, external_id, image_url=""):
        return {"title": title, "excerpt": excerpt, "external_id": external_id,
                "source_name": "Fixture Extension", "source_url": "https://source.invalid/item",
                "image_url": image_url, "published_at": "2026-11-10 12:00:00"}

    def write_jsonl(self, path, records):
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text("".join(json.dumps(row) + "\n" for row in records), encoding="utf-8")

    def sources_config(self, records_path):
        config = self.root / "sources.json"
        config.write_text(json.dumps({"sources": [{"id": "fixture", "name": "fixture", "type": "local_jsonl",
            "parser": "local_jsonl_records", "endpoint": str(records_path), "path": str(records_path),
            "enabled": True, "category_map": {}, "localization": {"policy": "preserve_source_language"},
            "timeout_sec": 2, "retry_attempts": 1, "retry_backoff_sec": 0.1,
            "reliability_class": "research_org", "license_tier": "metadata_review_required", "public_feed_eligible": True,
            "max_items": 20, "allow_image_mirror": False, "image_mirror_format": None,
            "allow_cdn_fallback": False, "image_fallback": "local_circle_svg"}],
            "cdn_fallback_enabled": False, "image_cdn_allowlist": [],
            "source_reliability_classes": {"research_org": 0.9}}), encoding="utf-8")
        return config

    def artifacts(self, post_key="a" * 64):
        post = {"post_key": post_key, "body_paragraphs": ["A valid test post."],
                "image_url": "/assets/community-media/circles/maize.svg"}
        meta = {"pool_size": 1}
        return {"posts": [post], "count": 1, "pool_meta": meta}

    def test_end_to_end_valid_local_ingestion_invalid_and_duplicate_records(self):
        feed = self.root / "source.jsonl"
        records = [
            self.source_record("Maize planting spacing in Kiambu", "Farmers compare maize row spacing before the rains.", "maize-1"),
            self.source_record("Dairy milk hygiene for small farms", "Clean milk handling reduces contamination on dairy farms.", "dairy-1"),
            self.source_record("Market price transport costs", "Compare market prices and transport costs before selling produce.", "market-1"),
            self.source_record("Maize planting spacing in Kiambu", "Different wording but repeated source identity.", "maize-1"),
            {"title": "", "excerpt": "invalid source row", "external_id": "invalid"},
        ]
        self.write_jsonl(feed, records)
        config = self.sources_config(feed)
        out_current, out_pool = self.root / "current.json", self.root / "pool.json"
        code = refresh_feed.main(["--sources-file", str(config), "--output", str(out_current),
            "--pool-output", str(out_pool), "--media-dir", str(self.media), "--work-dir", str(self.root / "work"),
            "--limit", "20", "--pool-target", "20", "--min-posts", "2"])
        self.assertEqual(code, 0)
        current = json.loads(out_current.read_text())
        pool = json.loads(out_pool.read_text())
        self.assertEqual(current["count"], 3)
        self.assertEqual(pool["pool_meta"]["pool_size"], 3)
        self.assertTrue(all(p["image_url"].startswith("/assets/community-media/circles/") for p in pool["posts"]))
        self.assertTrue(all(p["source_id"] == "fixture" for p in pool["posts"]))
        self.assertTrue(all(p["source_name"] == "Fixture Extension" for p in pool["posts"]))
        self.assertTrue(all(p["source_license_tier"] == "metadata_review_required" for p in pool["posts"]))
        self.assertTrue(all(p["source_published_at"] == "2026-11-10 12:00:00" for p in pool["posts"]))
        self.assertTrue(all(p["ingested_at"] for p in pool["posts"]))
        self.assertFalse(any("discussion #" in p["title"].lower() for p in pool["posts"]))
        self.assertTrue((self.media / "circles" / "maize.svg").is_file())

    def test_curator_does_not_fabricate_posts_and_fails_minimum(self):
        staged = self.root / "few.jsonl"
        self.write_jsonl(staged, [self.source_record("Maize planting spacing guide", "Plant maize at the start of rains using suitable spacing.", "only")])
        output, pool, report = self.root / "out.jsonl", self.root / "pool.json", self.root / "report.json"
        output.write_text("old staged remains\n")
        code = curate_and_dedupe.main(["--input", str(staged), "--output", str(output), "--pool-output", str(pool),
            "--report", str(report), "--target", "5", "--pool-target", "5", "--min-posts", "2"])
        self.assertEqual(code, 1)
        self.assertEqual(output.read_text(), "old staged remains\n")
        self.assertFalse(pool.exists())
        self.assertFalse(report.exists())

    def test_curator_rejects_invalid_and_duplicate_records_without_filling_target(self):
        staged = self.root / "input.jsonl"
        rows = [
            self.source_record("Maize planting spacing guide", "Plant maize at the start of rains using suitable spacing.", "same"),
            self.source_record("Maize spacing alternative wording", "A different maize planting and spacing report from one source id.", "same"),
            {"title": "", "excerpt": "missing title"},
        ]
        self.write_jsonl(staged, rows)
        output, pool, report = self.root / "posts.jsonl", self.root / "pool.json", self.root / "report.json"
        code = curate_and_dedupe.main(["--input", str(staged), "--output", str(output), "--pool-output", str(pool),
            "--report", str(report), "--target", "10", "--pool-target", "10", "--min-posts", "1"])
        self.assertEqual(code, 0)
        curated = [json.loads(line) for line in output.read_text().splitlines()]
        self.assertEqual(len(curated), 1)
        self.assertNotIn("discussion #", curated[0]["title"].lower())
        self.assertEqual(json.loads(report.read_text())["rejected_invalid"], 1)
        self.assertEqual(json.loads(pool.read_text())["pool_meta"]["pool_size"], 1)

    def test_pool_json_and_legacy_jsonl_are_both_readable(self):
        json_path = self.root / "pool.json"
        data = {"pool_meta": {"pool_size": 1}, "posts": [{"post_key": "a" * 64}]}
        json_path.write_text(json.dumps(data))
        posts, meta = refresh_feed._read_pool(json_path)
        self.assertEqual((len(posts), meta["pool_size"]), (1, 1))
        jsonl_path = self.root / "pool.jsonl"
        jsonl_path.write_text(json.dumps({"pool_meta": {"pool_size": 1}}) + "\n" + json.dumps(data["posts"][0]) + "\n")
        posts, meta = refresh_feed._read_pool(jsonl_path)
        self.assertEqual((len(posts), meta["pool_size"]), (1, 1))

    def test_required_subprocess_failure_never_reuses_old_stage_or_artifacts(self):
        current, pool = self.root / "current.json", self.root / "pool.json"
        current.write_text(json.dumps(self.artifacts()))
        pool.write_text(json.dumps(self.artifacts("b" * 64)))
        before = (current.read_bytes(), pool.read_bytes())
        config = self.root / "sources.json"
        config.write_text('{"sources":[],"image_cdn_allowlist":[]}')
        with mock.patch.object(refresh_feed.subprocess, "run", return_value=SimpleNamespace(returncode=17, stdout="", stderr="fixture failure")):
            code = refresh_feed.main(["--sources-file", str(config), "--output", str(current), "--pool-output", str(pool),
                "--work-dir", str(self.root / "work")])
        self.assertEqual(code, 1)
        self.assertEqual((current.read_bytes(), pool.read_bytes()), before)

        # A successful fetch followed by a failed curator must likewise abort.
        results = [SimpleNamespace(returncode=0, stdout="fetch staged fixture", stderr=""),
                   SimpleNamespace(returncode=9, stdout="", stderr="curator fixture failure")]
        with mock.patch.object(refresh_feed.subprocess, "run", side_effect=results) as runner:
            code = refresh_feed.main(["--sources-file", str(config), "--output", str(current), "--pool-output", str(pool),
                "--work-dir", str(self.root / "work2")])
        self.assertEqual(code, 1)
        self.assertEqual(runner.call_count, 2)
        self.assertEqual((current.read_bytes(), pool.read_bytes()), before)

    def test_image_mirror_respects_source_toggle_and_failed_or_missing_images_fallback(self):
        config = {
            "allowed": {"allow_image_mirror": True, "image_mirror_format": "webp"},
            "blocked": {"allow_image_mirror": False, "image_mirror_format": None},
        }
        with mock.patch.object(refresh_feed, "HAS_PIL", True), mock.patch.object(refresh_feed, "Image") as image_module, \
             mock.patch.object(refresh_feed.urllib.request, "urlopen", return_value=FakeResponse()) as urlopen:
            image_module.open.return_value = FakeImage()
            disabled = refresh_feed.mirror_image("https://img.invalid/a", "maize", "blocked", config, [], self.media)
            self.assertEqual(disabled, ("/assets/community-media/circles/maize.svg", False, False))
            urlopen.assert_not_called()
            mirrored = refresh_feed.mirror_image("https://img.invalid/a", "maize", "allowed", config, [], self.media)
            self.assertTrue(mirrored[0].startswith("/assets/community-media/"))
            self.assertTrue(mirrored[1])
            urlopen.assert_called_once()
        missing = refresh_feed.mirror_image("", "maize", "allowed", config, [], self.media)
        self.assertEqual(missing, ("/assets/community-media/circles/maize.svg", False, False))
        with mock.patch.object(refresh_feed, "HAS_PIL", True), mock.patch.object(refresh_feed.urllib.request, "urlopen", side_effect=OSError("offline")):
            failed = refresh_feed.mirror_image("https://img.invalid/missing", "dairy", "allowed", config, [], self.media)
        self.assertEqual(failed, ("/assets/community-media/circles/dairy.svg", False, False))

    def test_corrupt_artifact_is_rejected_before_commit(self):
        corrupt = {"posts": [], "count": 4, "pool_meta": {"pool_size": 0}}
        with self.assertRaisesRegex(ValueError, "count does not match"):
            refresh_feed.validate_artifact(corrupt, min_posts=0)
        linked = self.artifacts()
        linked["posts"][0]["title"] = "not allowed https://bad.invalid"
        with self.assertRaisesRegex(ValueError, "external URL"):
            refresh_feed.validate_artifact(linked)
        linked = self.artifacts()
        linked["posts"][0]["title"] = '<a href="/safe" target="_blank">open</a>'
        with self.assertRaisesRegex(ValueError, "zero-link validation"):
            refresh_feed.validate_artifact(linked)
        linked = self.artifacts()
        linked["posts"][0]["external_url"] = "/relative"
        with self.assertRaisesRegex(ValueError, "zero-link validation"):
            refresh_feed.validate_artifact(linked)

    def test_refresh_publication_lock_serializes_competing_builders(self):
        entered = threading.Event()
        target = self.root / "current.json"
        def contender():
            with refresh_feed._publication_lock(target):
                entered.set()
        with refresh_feed._publication_lock(target):
            worker = threading.Thread(target=contender, daemon=True)
            worker.start()
            self.assertFalse(entered.wait(0.15), "second builder must wait for the publication lock")
        self.assertTrue(entered.wait(2), "waiting builder should proceed after lock release")
        worker.join(timeout=2)

    def test_atomic_second_file_failure_rolls_back_first_and_preserves_old_artifacts(self):
        current, pool = self.root / "current.json", self.root / "pool.json"
        old_current, old_pool = json.dumps(self.artifacts()).encode(), json.dumps(self.artifacts("b" * 64)).encode()
        current.write_bytes(old_current)
        pool.write_bytes(old_pool)
        new_current = self.artifacts("c" * 64)
        new_pool = self.artifacts("d" * 64)
        original_replace = os.replace
        failed = {"done": False}
        def fail_pool_once(src, dst):
            if Path(dst) == pool and str(src).endswith(".tmp") and not failed["done"]:
                failed["done"] = True
                raise OSError("simulated second rename failure")
            return original_replace(src, dst)
        with mock.patch.object(refresh_feed.os, "replace", side_effect=fail_pool_once):
            with self.assertRaisesRegex(OSError, "second rename"):
                refresh_feed._atomic_commit({current: new_current, pool: new_pool}, 1)
        self.assertEqual(current.read_bytes(), old_current)
        self.assertEqual(pool.read_bytes(), old_pool)
        self.assertFalse(list(self.root.glob("*.tmp")))
        self.assertFalse(list(self.root.glob("*.bak")))

    def test_insufficient_source_records_do_not_replace_valid_artifacts(self):
        feed = self.root / "source.jsonl"
        self.write_jsonl(feed, [self.source_record("Maize planting spacing guide", "Plant maize at the start of rains using suitable spacing.", "one")])
        config = self.sources_config(feed)
        current, pool = self.root / "current.json", self.root / "pool.json"
        current.write_text(json.dumps(self.artifacts()))
        pool.write_text(json.dumps(self.artifacts("b" * 64)))
        before = current.read_bytes(), pool.read_bytes()
        code = refresh_feed.main(["--sources-file", str(config), "--output", str(current), "--pool-output", str(pool),
            "--media-dir", str(self.media), "--work-dir", str(self.root / "work"), "--min-posts", "2"])
        self.assertEqual(code, 1)
        self.assertEqual((current.read_bytes(), pool.read_bytes()), before)

    # ------------------------------------------------------------------
    # Zero-external-link invariant and Docker step #11 regressions
    # ------------------------------------------------------------------

    def https_endpoint_sources_config(self, records_path):
        config = self.root / "sources.json"
        config.write_text(json.dumps({"sources": [{"id": "fixture", "name": "fixture", "type": "local_jsonl",
            "parser": "local_jsonl_records", "endpoint": "https://www.fao.org/feeds/news-en.xml",
            "path": str(records_path),
            "enabled": True, "category_map": {}, "localization": {"policy": "preserve_source_language"},
            "timeout_sec": 2, "retry_attempts": 1, "retry_backoff_sec": 0.1,
            "reliability_class": "research_org", "license_tier": "metadata_review_required",
            "public_feed_eligible": True, "max_items": 20, "allow_image_mirror": False,
            "image_mirror_format": None, "allow_cdn_fallback": False,
            "image_fallback": "local_circle_svg"}],
            "cdn_fallback_enabled": False, "image_cdn_allowlist": [],
            "source_reliability_classes": {"research_org": 0.9}}), encoding="utf-8")
        return config

    def test_public_feed_build_sanitizes_health_endpoint_metadata(self):
        """Regression for the Render Docker step #11 failure.

        The fetch/curate health report carries each source's https endpoint;
        it must never be serialized into the published artifact, while the
        standalone health report keeps it for operator diagnostics.
        """
        feed = self.root / "source.jsonl"
        self.write_jsonl(feed, [
            self.source_record("Maize planting spacing in Kiambu", "Farmers compare maize row spacing before the rains.", "m1"),
            self.source_record("Dairy milk hygiene for small farms", "Clean milk handling reduces contamination on dairy farms.", "d1"),
            self.source_record("Market price transport costs", "Compare market prices and transport costs before selling produce.", "k1"),
        ])
        config = self.https_endpoint_sources_config(feed)
        current, pool = self.root / "current.json", self.root / "pool.json"
        health = self.root / "health.json"
        code = refresh_feed.main(["--sources-file", str(config), "--output", str(current),
            "--pool-output", str(pool), "--health-output", str(health),
            "--media-dir", str(self.media), "--work-dir", str(self.root / "work"),
            "--limit", "20", "--pool-target", "20", "--min-posts", "1"])
        self.assertEqual(code, 0, "https endpoint metadata must not fail the artifact build")
        text = current.read_text(encoding="utf-8")
        self.assertNotIn("https://", text)
        self.assertNotIn("http://", text)
        data = json.loads(text)
        for entry in data["pool_meta"]["source_health"]["sources"]:
            self.assertNotIn("endpoint", entry, "link-bearing keys must be scrubbed from embedded health")
            self.assertIn("endpoint_status", entry, "non-link diagnostics must survive")
        self.assertEqual(data["pool_meta"]["content_origin"], "configured_sources")
        # The operator health report keeps full diagnostics (it is not the feed).
        report = json.loads(health.read_text(encoding="utf-8"))
        self.assertEqual(report["sources"][0]["endpoint"], "https://www.fao.org/feeds/news-en.xml")
        # Re-injecting the endpoint into an artifact must fail validation closed.
        data["pool_meta"]["source_health"]["sources"][0]["endpoint"] = "https://www.fao.org/feeds/news-en.xml"
        with self.assertRaisesRegex(ValueError, "external URL"):
            refresh_feed.validate_artifact(data)

    def test_every_prohibited_link_key_fails_closed(self):
        keys = ("source_url", "url", "link", "external_url", "endpoint", "href", "src",
                "guid_url", "author_url", "feed_url", "source_domain", "target_blank")
        for key in keys:
            data = self.artifacts()
            data["posts"][0][key] = True if key == "target_blank" else "/local/relative"
            with self.assertRaises(ValueError, msg=f"post key {key} must be rejected"):
                refresh_feed.validate_artifact(data)
            data = self.artifacts()
            data["pool_meta"][key] = True if key == "target_blank" else "/local/relative"
            with self.assertRaises(ValueError, msg=f"metadata key {key} must be rejected"):
                refresh_feed.validate_artifact(data)

    def test_nested_encoded_and_obfuscated_references_fail_closed(self):
        hostile_metadata = [
            ("nested endpoint", {"source_health": {"sources": [{"endpoint": "https://api.bad.example/v1"}]}}),
            ("percent encoded", {"note": "Info https%3A%2F%2Fbad.example/path"}),
            ("unicode escaped", {"note": "Info https\\u003a\\u002f\\u002f bad.example"}),
            ("space obfuscated", {"note": "Info h t t p : / /bad.example today"}),
            ("protocol relative", {"note": "See //cdn.bad.example/x.png now"}),
            ("www host", {"note": "See www.bad.example/x now"}),
            ("target blank", {"note": '<a href="/local" target="_blank">open</a>'}),
            ("mailto scheme", {"note": "Write mailto:person@bad.example now"}),
            ("markdown link", {"note": "[Guide](https://bad.example/x)"}),
        ]
        for name, extra in hostile_metadata:
            data = self.artifacts()
            data["pool_meta"].update(extra)
            with self.assertRaises(ValueError, msg=f"metadata must reject {name}"):
                refresh_feed.validate_artifact(data)
        hostile_posts = [
            {"attribution": {"url": "https://bad.example"}},
            {"references": ["https://bad.example/x"]},
            {"title": "[Guide](https://bad.example/x)"},
            {"title": 'Open <a href="https://bad.example" target="_blank">this</a>'},
            {"title": "plain https://bad.example/x"},
        ]
        for patch in hostile_posts:
            data = self.artifacts()
            data["posts"][0].update(patch)
            with self.assertRaises(ValueError, msg=f"post must reject {patch}"):
                refresh_feed.validate_artifact(data)

    def test_strip_removes_raw_link_forms_but_obfuscated_forms_are_rejected(self):
        cases = {
            'Read <a href="https://bad.example">the guide</a> now': "Read the guide now",
            "Check https://bad.example/path today": "Check today",
            "[Guide](https://bad.example/x) details": "Guide details",
            "Visit www.bad.example/path now": "Visit now",
            "See //cdn.bad.example/img.png now": "See now",
            "Mail ftp://files.bad.example/x.txt now": "Mail now",
        }
        for raw, expected in cases.items():
            cleaned = refresh_feed.strip_external_links(raw)
            self.assertEqual(cleaned, expected, raw)
            self.assertFalse(refresh_feed._contains_forbidden_link_field(cleaned), cleaned)
        # Obfuscated/encoded forms are never rewritten into safety: they fail closed.
        for hostile in ("Info h t t p : / /bad.example", "Info https%3A%2F%2Fbad.example",
                        "Info https\\u003a\\u002f\\u002f bad.example"):
            self.assertTrue(refresh_feed._contains_forbidden_link_field(hostile), hostile)

    def test_validate_record_media_policy_allows_only_approved_local_media(self):
        base = {"post_key": "c" * 64, "body_paragraphs": ["Body text for media validation."]}
        self.assertTrue(refresh_feed.validate_record(
            dict(base, image_url="/assets/community-media/circles/maize.svg")))
        hashed = "community_image.php?f=uploads/2026/12/" + "a" * 40 + ".webp"
        self.assertTrue(refresh_feed.validate_record(dict(base, image_url=hashed)))
        self.assertTrue(refresh_feed.validate_record(dict(base, image_url="/" + hashed)))
        for bad in ("", "https://cdn.bad.example/x.webp", "//cdn.bad.example/x.webp",
                    "/assets/community-media/../uploads/x.webp", "/uploads/x.webp"):
            self.assertFalse(refresh_feed.validate_record(dict(base, image_url=bad)), bad)

    def test_mirror_stage_localizes_external_images_and_verification_passes(self):
        feed = self.root / "source.jsonl"
        self.write_jsonl(feed, [
            dict(self.source_record("Maize planting spacing in Kiambu",
                                    "Farmers compare maize row spacing before the rains.", "m1"),
                 image_url="https://img.invalid/maize.jpg"),
            dict(self.source_record("Dairy milk hygiene for small farms",
                                    "Clean milk handling reduces contamination on dairy farms.", "d1"),
                 image_url="https://img.invalid/dairy.jpg"),
        ])
        config = self.sources_config(feed)
        app = self.root / "app"
        current = app / "assets" / "community-feed" / "community_feed_current.json"
        pool = app / "assets" / "community-feed" / "community_feed_pool.json"
        media = app / "assets" / "community-media"
        # 1) Mirror disabled: external images fall back to local circle SVGs and
        #    the photo attribution is corrected, never an external URL.
        code = refresh_feed.main(["--sources-file", str(config), "--output", str(current),
            "--pool-output", str(pool), "--media-dir", str(media), "--work-dir", str(self.root / "work1"),
            "--limit", "10", "--pool-target", "10", "--min-posts", "1"])
        self.assertEqual(code, 0)
        data = json.loads(current.read_text(encoding="utf-8"))
        self.assertNotIn("img.invalid", json.dumps(data))
        for post in data["posts"]:
            self.assertTrue(post["image_url"].startswith("/assets/community-media/circles/"))
            self.assertEqual(post["image_kind"], "circle_svg")
            self.assertEqual(post["image_credit"], "")
        # 2) Mirror enabled with a successful download: local WebP is written
        #    and referenced; packaged media verification then passes.
        mirror_config = self.root / "mirror-sources.json"
        config_data = json.loads(config.read_text(encoding="utf-8"))
        config_data["sources"][0]["allow_image_mirror"] = True
        config_data["sources"][0]["image_mirror_format"] = "webp"
        mirror_config.write_text(json.dumps(config_data), encoding="utf-8")
        with mock.patch.object(refresh_feed, "HAS_PIL", True), \
             mock.patch.object(refresh_feed, "Image") as image_module, \
             mock.patch.object(refresh_feed.urllib.request, "urlopen", return_value=FakeResponse()):
            image_module.open.return_value = FakeImage()
            code = refresh_feed.main(["--sources-file", str(mirror_config), "--output", str(current),
                "--pool-output", str(pool), "--media-dir", str(media), "--work-dir", str(self.root / "work2"),
                "--limit", "10", "--pool-target", "10", "--min-posts", "1"])
        self.assertEqual(code, 0)
        data = json.loads(current.read_text(encoding="utf-8"))
        self.assertNotIn("img.invalid", json.dumps(data))
        for post in data["posts"]:
            self.assertTrue(post["image_url"].startswith("/assets/community-media/"))
            self.assertTrue(post["image_url"].endswith(".webp"))
            self.assertEqual(post["image_kind"], "photo")
            relative = post["image_url"][len("/assets/community-media/"):]
            self.assertTrue((media / relative).is_file(), "mirrored media file must exist on disk")
        # 3) The packaged-artifact verifier accepts this freshly built pair.
        env = dict(os.environ, VAYUMA_FEED_APP_ROOT=str(app))
        result = __import__("subprocess").run([sys.executable, str(PIPELINE / "verify_packaged_artifacts.py")],
            env=env, capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("fresh, media-complete, and zero-link safe", result.stdout)

    def test_verify_packaged_artifacts_rejects_stale_missing_media_and_unsafe_content(self):
        import subprocess
        from datetime import datetime, timedelta, timezone
        app = self.root / "app"
        feed_dir = app / "assets" / "community-feed"
        media_dir = app / "assets" / "community-media" / "circles"
        feed_dir.mkdir(parents=True, exist_ok=True)
        media_dir.mkdir(parents=True, exist_ok=True)
        (media_dir / "maize.svg").write_text("<svg/>", encoding="utf-8")

        def write_pair(generated_at, image_url="/assets/community-media/circles/maize.svg",
                       origin="configured_sources", pool_meta_extra=None):
            post = {"post_key": "f" * 64, "body_paragraphs": ["A valid packaged post."],
                    "image_url": image_url}
            meta = {"pool_size": 1, "generated_at": generated_at, "content_origin": origin}
            if pool_meta_extra:
                meta.update(pool_meta_extra)
            payload = json.dumps({"posts": [post], "count": 1, "pool_meta": meta})
            (feed_dir / "community_feed_current.json").write_text(payload, encoding="utf-8")
            (feed_dir / "community_feed_pool.json").write_text(payload, encoding="utf-8")

        def run_verify(extra_env=None):
            env = dict(os.environ, VAYUMA_FEED_APP_ROOT=str(app))
            env.update(extra_env or {})
            return subprocess.run([sys.executable, str(PIPELINE / "verify_packaged_artifacts.py")],
                env=env, capture_output=True, text=True)

        now = datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
        write_pair(now)
        result = run_verify()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("fresh, media-complete, and zero-link safe", result.stdout)

        write_pair((datetime.now(timezone.utc) - timedelta(hours=9)).strftime("%Y-%m-%dT%H:%M:%SZ"))
        result = run_verify()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("stale", result.stderr)

        write_pair("")
        result = run_verify()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("missing or invalid generated_at", result.stderr)

        write_pair((datetime.now(timezone.utc) + timedelta(hours=2)).strftime("%Y-%m-%dT%H:%M:%SZ"))
        result = run_verify()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("future", result.stderr)

        write_pair(now, image_url="/assets/community-media/does-not-exist.webp")
        result = run_verify()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("missing local media", result.stderr)

        write_pair(now, pool_meta_extra={"source_health": {"sources": [
            {"id": "fixture", "endpoint": "https://www.fao.org/feeds/news-en.xml"}]}})
        result = run_verify()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("prohibited external URL", result.stderr)

        write_pair(now, origin="fixture_only")
        result = run_verify()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("fixture-only", result.stderr)

        # Age window is configurable but must remain fail-closed by default.
        write_pair((datetime.now(timezone.utc) - timedelta(minutes=40)).strftime("%Y-%m-%dT%H:%M:%SZ"))
        result = run_verify({"VAYUMA_FEED_MAX_AGE_MINUTES": "10"})
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("stale", result.stderr)

    def test_offline_build_verification_is_deterministic_and_fail_closed(self):
        """Docker build mode (--offline): no artifact required, no freshness
        window, but every content-integrity and static-package check stays
        fail-closed and no network is used."""
        import subprocess
        from datetime import datetime, timedelta, timezone
        app = self.root / "offline-app"
        feed_dir = app / "assets" / "community-feed"
        media_dir = app / "assets" / "community-media" / "circles"
        feed_dir.mkdir(parents=True, exist_ok=True)
        media_dir.mkdir(parents=True, exist_ok=True)
        (media_dir / "maize.svg").write_text("<svg/>", encoding="utf-8")
        verifier = str(PIPELINE / "verify_packaged_artifacts.py")

        def run(args, pipeline_dir=None):
            env = dict(os.environ, VAYUMA_FEED_APP_ROOT=str(app))
            if pipeline_dir is not None:
                env["VAYUMA_FEED_PIPELINE_DIR"] = str(pipeline_dir)
            return subprocess.run([sys.executable, verifier, *args], env=env,
                                  capture_output=True, text=True)

        def write_pair(generated_at, origin="configured_sources",
                       image_url="/assets/community-media/circles/maize.svg"):
            post = {"post_key": "e" * 64, "body_paragraphs": ["A packaged post."],
                    "image_url": image_url}
            meta = {"pool_size": 1, "generated_at": generated_at, "content_origin": origin}
            payload = json.dumps({"posts": [post], "count": 1, "pool_meta": meta})
            (feed_dir / "community_feed_current.json").write_text(payload, encoding="utf-8")
            (feed_dir / "community_feed_pool.json").write_text(payload, encoding="utf-8")

        def clear_pair():
            for name in ("community_feed_current.json", "community_feed_pool.json"):
                (feed_dir / name).unlink(missing_ok=True)

        now = datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
        stale = (datetime.now(timezone.utc) - timedelta(hours=9)).strftime("%Y-%m-%dT%H:%M:%SZ")

        # No artifact at all: offline passes (runtime ingestion owns the cache);
        # the post-refresh default mode still fails closed.
        clear_pair()
        result = run(["--offline"])
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn("offline package verification passed", result.stdout)
        result = run([])
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("artifact pair is required", result.stderr)

        # A stale pair passes offline (freshness is a runtime property) but
        # still fails the default post-refresh mode.
        write_pair(stale)
        result = run(["--offline"])
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        result = run([])
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("stale", result.stderr)

        # Content-integrity checks stay fail-closed even offline.
        write_pair(now, image_url="/assets/community-media/does-not-exist.webp")
        result = run(["--offline"])
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("missing local media", result.stderr)
        write_pair(now, origin="fixture_only")
        result = run(["--offline"])
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("fixture-only", result.stderr)

        # A half-written pair is corruption in every mode.
        write_pair(now)
        (feed_dir / "community_feed_pool.json").unlink()
        result = run(["--offline"])
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("packaged together", result.stderr)
        clear_pair()

        # Static package: missing source manifest fails closed offline.
        empty_dir = self.root / "empty-pipeline"
        empty_dir.mkdir(parents=True, exist_ok=True)
        result = run(["--offline"], pipeline_dir=empty_dir)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("sources.json is missing", result.stderr)

        # Static package: corrupt fixture catalogue fails closed offline.
        bad_pipeline = self.root / "bad-pipeline"
        (bad_pipeline / "fixtures").mkdir(parents=True, exist_ok=True)
        (bad_pipeline / "sources.json").write_text(
            (PIPELINE / "sources.json").read_text(encoding="utf-8"), encoding="utf-8")
        (bad_pipeline / "fixtures" / "community_feed_fixture.jsonl").write_text(
            "{not-json\n", encoding="utf-8")
        result = run(["--offline"], pipeline_dir=bad_pipeline)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("corrupt", result.stderr)

    def test_curator_output_formats_match_refresh_consumers(self):
        staged_in = self.root / "input.jsonl"
        self.write_jsonl(staged_in, [
            self.source_record("Maize planting spacing guide", "Plant maize at the start of rains using suitable spacing.", "a"),
            self.source_record("Dairy milk hygiene for small farms", "Clean milk handling reduces contamination on dairy farms.", "b"),
        ])
        out_jsonl = self.root / "staged.jsonl"
        out_pool = self.root / "pool.json"
        out_report = self.root / "report.json"
        code = curate_and_dedupe.main(["--input", str(staged_in), "--output", str(out_jsonl),
            "--pool-output", str(out_pool), "--report", str(out_report),
            "--target", "10", "--pool-target", "10", "--min-posts", "1"])
        self.assertEqual(code, 0)
        # staged output is JSONL (one JSON object per line) for _read_jsonl
        records = refresh_feed._read_jsonl(out_jsonl)
        self.assertEqual(len(records), 2)
        for record in records:
            self.assertRegex(record["post_key"], r"^[a-f0-9]{16,64}$")
        # pool output is a single JSON object for _read_pool
        raw = json.loads(out_pool.read_text(encoding="utf-8"))
        self.assertIn("posts", raw)
        self.assertIn("pool_meta", raw)
        posts, meta = refresh_feed._read_pool(out_pool)
        self.assertEqual(len(posts), 2)
        self.assertEqual(int(meta["pool_size"]), 2)
        self.assertEqual(len(posts), int(meta["pool_size"]))
        # The canonical-URL sidecar exists, carries publication metadata, and
        # never leaks external links into the served artifacts themselves.
        out_index = self.root / "source_index.json"
        code = curate_and_dedupe.main(["--input", str(staged_in), "--output", str(out_jsonl),
            "--pool-output", str(out_pool), "--report", str(out_report), "--source-index", str(out_index),
            "--target", "10", "--pool-target", "10", "--min-posts", "1"])
        self.assertEqual(code, 0)
        index = json.loads(out_index.read_text(encoding="utf-8"))
        self.assertIn("entries", index)
        for key, entry in index["entries"].items():
            self.assertRegex(key, r"^[a-f0-9]{16,64}$")
            self.assertTrue(entry["canonical_url"].startswith("https://"))
            self.assertIn(entry["license_tier"], {"metadata_only_attribution_required", "metadata_review_required", "attribution"})
        for record in refresh_feed._read_jsonl(out_jsonl):
            self.assertNotIn("source_url", record)

    def test_failed_subprocess_diagnostics_never_print_external_urls(self):
        config = self.root / "sources.json"
        config.write_text('{"sources":[],"image_cdn_allowlist":[]}', encoding="utf-8")
        current, pool = self.root / "current.json", self.root / "pool.json"
        hostile = ("fetch failed for https://www.fao.org/feeds/news-en.xml?x=1 "
                   "after redirect to www.bad.example/path")
        stdout, stderr = io.StringIO(), io.StringIO()
        with mock.patch.object(refresh_feed.subprocess, "run",
                               return_value=SimpleNamespace(returncode=7, stdout="", stderr=hostile)):
            with contextlib.redirect_stdout(stdout), contextlib.redirect_stderr(stderr):
                code = refresh_feed.main(["--sources-file", str(config), "--output", str(current),
                    "--pool-output", str(pool), "--work-dir", str(self.root / "work")])
        self.assertEqual(code, 1)
        combined = stdout.getvalue() + stderr.getvalue()
        self.assertNotIn("www.fao.org", combined)
        self.assertNotIn("bad.example", combined)
        self.assertIn("[redacted-url]", combined)

    def test_docker_build_step_validates_static_package_without_live_ingestion(self):
        dockerfile = (PIPELINE.parents[1] / "VAYUMA_8/Dockerfile").read_text(encoding="utf-8")
        self.assertNotIn("--fixture", dockerfile, "the build must never publish a fixture artifact")
        self.assertNotIn("refresh_feed.py", dockerfile,
                         "image construction must not run live external ingestion")
        self.assertNotIn("--min-posts", dockerfile,
                         "image construction must not depend on minimum live-post counts")
        self.assertIn("--offline", dockerfile)
        self.assertIn("test -s /opt/vayuma/community_seed_pipeline/sources.json", dockerfile)
        self.assertIn("test -s /opt/vayuma/community_seed_pipeline/fixtures/community_feed_fixture.jsonl", dockerfile)
        self.assertIn("verify_packaged_artifacts.py", dockerfile)
        self.assertIn("VAYUMA_FEED_APP_ROOT=/var/www/html/vayuma", dockerfile)
        # Runtime ingestion must remain packaged: endpoint, cron worker and pipeline.
        app_root = PIPELINE.parents[1] / "VAYUMA_8/vayuma"
        self.assertTrue((app_root / "cron" / "community_ingest.php").is_file(),
                        "server-side runtime ingestion endpoint must ship in the image")
        self.assertTrue((app_root / "cron" / "refresh_community_feed.php").is_file(),
                        "CLI ingestion worker must ship in the image")
        verify_src = (PIPELINE / "verify_packaged_artifacts.py").read_text(encoding="utf-8")
        self.assertIn("VAYUMA_FEED_MAX_AGE_MINUTES", verify_src)
        self.assertIn("missing local media", verify_src)
        self.assertIn("fixture-only community feed", verify_src)
        refresh_src = (PIPELINE / "refresh_feed.py").read_text(encoding="utf-8")
        self.assertNotIn("generate_main", refresh_src)
        self.assertNotIn("generate_posts", refresh_src)
        self.assertIn("sanitize_metadata", refresh_src)
        # The protected stage patch stays byte-for-byte unchanged.
        patch_path = PIPELINE.parents[1] / "community_pipeline_stage.patch"
        if patch_path.is_file():
            import hashlib
            digest = hashlib.sha256(patch_path.read_bytes()).hexdigest()
            self.assertEqual(digest, "7b892828eba3dc1298268db6b8081dbb09888ba3edf3e20dbf06859fbd8b989a")


class SourceNetworkV3Tests(unittest.TestCase):
    """Priority 2/4 contracts: verified endpoints, 10-category organisation,
    cross-run cooldown (no endless 404/410 retries) and honest overall state."""

    MANIFEST = PIPELINE / "sources.json"

    def test_manifest_breakage_removed_and_replacements_verified(self):
        manifest = fetch_sources.load_manifest(self.MANIFEST)
        endpoints = [source["endpoint"] for source in manifest["sources"]]
        for broken in ("https://www.fao.org/feeds/news-en.xml",
                       "https://cgiar.org/news/rss.xml",
                       "https://ilri.org/news/rss",
                       "https://api.reliefweb.int/v1/reports"):
            self.assertNotIn(broken, endpoints, f"broken endpoint remains: {broken}")
        self.assertIn("https://www.fao.org/feeds/fao-newsroom-rss", endpoints)
        self.assertIn("https://www.cgiar.org/rss.xml", endpoints)
        self.assertIn("https://www.ilri.org/rss", endpoints)
        self.assertIn("https://api.reliefweb.int/v2/reports", endpoints)
        by_id = {source["id"]: source for source in manifest["sources"]}
        self.assertTrue(by_id["kalro_official_feed"]["enabled"])
        self.assertEqual(by_id["kalro_official_feed"]["endpoint_status"], "verified_live")
        for sid in ("kilimo_news", "safic_strathmore_news", "asareca_news", "kmd_cap_alerts"):
            self.assertIn(sid, by_id)
            self.assertTrue(by_id[sid]["enabled"], sid)
            self.assertEqual(by_id[sid]["endpoint_status"], "verified_live", sid)
            self.assertEqual(by_id[sid]["verification"]["method"], "live_fetch", sid)
        self.assertFalse(by_id["kamis_market_bulletins"]["enabled"],
                         "KAMIS stays disabled while reuse terms are unconfirmed")
        self.assertEqual(len(manifest["category_catalog"]), 10)
        self.assertGreaterEqual(len(manifest["discovery_log"]), 5)
        self.assertFalse(manifest["cdn_fallback_enabled"])
        self.assertEqual(manifest["image_cdn_allowlist"], [])

    def test_failure_cooldown_is_permanent_for_404_and_bounded_for_transient(self):
        # First transient failure retries on the next scheduled run.
        self.assertEqual(fetch_sources.failure_cooldown_seconds(1, None), 0)
        # Persistent transient failures back off: 30m, 1h, 2h, 4h, capped at 6h.
        self.assertEqual(fetch_sources.failure_cooldown_seconds(2, None), 1800)
        self.assertEqual(fetch_sources.failure_cooldown_seconds(3, None), 3600)
        self.assertEqual(fetch_sources.failure_cooldown_seconds(4, None), 7200)
        self.assertEqual(fetch_sources.failure_cooldown_seconds(9, None), 21600)
        # Permanently broken configuration cools down for 12 hours.
        for status in (400, 401, 403, 404, 410, 451):
            self.assertEqual(fetch_sources.failure_cooldown_seconds(1, status), 43200, status)

    def test_cooldown_until_only_parks_recently_failed_sources(self):
        import time
        from datetime import datetime, timezone
        now = datetime.now(timezone.utc)
        recent = now.strftime("%Y-%m-%dT%H:%M:%SZ")
        parked = fetch_sources.cooldown_until({
            "status": "failed", "last_attempt_at": recent,
            "consecutive_failures": 3, "last_http_status": 404,
        })
        self.assertIsNotNone(parked)
        self.assertGreater(parked, time.time())
        self.assertIsNone(fetch_sources.cooldown_until({
            "status": "ok", "last_attempt_at": recent, "consecutive_failures": 0,
        }))
        self.assertIsNone(fetch_sources.cooldown_until({}))  # no history: never park
        self.assertIsNone(fetch_sources.cooldown_until({
            "status": "failed", "last_attempt_at": "not-a-date",
        }))

    def test_compute_overall_reports_healthy_degraded_unavailable(self):
        def health(rows, records):
            return {"sources": rows, "total_records_ingested": records}
        attempted = {"a", "b"}
        self.assertEqual(fetch_sources.compute_overall(
            health([{"id": "a", "status": "ok"}, {"id": "b", "status": "ok"}], 5),
            attempted), "healthy")
        self.assertEqual(fetch_sources.compute_overall(
            health([{"id": "a", "status": "ok"}, {"id": "b", "status": "failed"}], 5),
            attempted), "degraded")
        # Successful fetch with zero new content is truthful degraded, not healthy.
        self.assertEqual(fetch_sources.compute_overall(
            health([{"id": "a", "status": "empty"}, {"id": "b", "status": "ok"}], 0),
            attempted), "degraded")
        self.assertEqual(fetch_sources.compute_overall(
            health([{"id": "a", "status": "failed"}, {"id": "b", "status": "cooldown"}], 0),
            attempted), "unavailable")

    def test_404_source_is_parked_and_never_refetched_while_healthy_source_runs(self):
        """End-to-end: a 404 source fails once with a 12h cooldown, is skipped
        (no HTTP attempt) on the next run, and cannot block a healthy source."""
        import urllib.error
        fixture = Path(tempfile.mkdtemp()) / "feed.xml"
        fixture.write_bytes(b"<rss><channel><item><title>Healthy maize update</title>"
                              b"<link>https://fixture.invalid/item/1</link>"
                              b"<description>Maize agronomy note for farmers.</description>"
                              b"<pubDate>Thu, 17 Dec 2026 10:00:00 GMT</pubDate>"
                              b"</item></channel></rss>")
        manifest_path = fixture.parent / "sources.json"
        base = {"type": "rss", "parser": "rss_atom_metadata", "enabled": True,
                "circle_slug": "general",
                "category_map": {"crops": ["maize", "crop"]}, "content_language": "en",
                "localization": {"policy": "preserve_source_language",
                                 "supported_languages": ["en", "sw"], "fallback": "en"},
                "timeout_sec": 2, "retry_attempts": 2, "retry_backoff_sec": 0.1,
                "max_items": 10, "reliability_class": "research_org",
                "public_feed_eligible": True, "allow_cdn_fallback": False,
                "allow_image_mirror": False, "image_mirror_format": None,
                "image_fallback": "local_circle_svg"}
        healthy = dict(base, id="healthy_rss", name="Healthy RSS",
                       endpoint="https://fixture.invalid/feed.xml",
                       allowed_hosts=["fixture.invalid"])
        broken = dict(base, id="broken_404", name="Broken 404",
                      endpoint="https://fixture.invalid/missing.xml",
                      allowed_hosts=["fixture.invalid"])
        manifest_path.write_text(json.dumps({
            "cdn_fallback_enabled": False, "image_cdn_allowlist": [],
            "health_schema_version": 2,
            "source_reliability_classes": {"research_org": 0.9},
            "sources": [healthy, broken],
        }), encoding="utf-8")
        health_path = fixture.parent / "health.json"
        output = fixture.parent / "records.jsonl"
        args = ["--sources-file", str(manifest_path), "--output", str(output),
                "--health-output", str(health_path)]
        attempts = {"healthy_rss": 0, "broken_404": 0}

        def fake_safe_get(source, params=None):
            attempts[source["id"]] += 1
            if source["id"] == "broken_404":
                source["_last_http_status"] = 404
                raise urllib.error.HTTPError(source["endpoint"], 404, "Not Found", None, None)
            return fixture.read_bytes()

        with mock.patch.object(fetch_sources, "safe_get", side_effect=fake_safe_get):
            self.assertEqual(fetch_sources.main(args), 0)
        report = json.loads(health_path.read_text())
        rows = {r["id"]: r for r in report["sources"]}
        self.assertEqual(rows["broken_404"]["status"], "failed")
        self.assertEqual(rows["broken_404"]["last_http_status"], 404)
        self.assertEqual(rows["broken_404"]["consecutive_failures"], 1)
        self.assertIsNotNone(rows["broken_404"]["next_retry_at"])
        self.assertEqual(rows["healthy_rss"]["status"], "ok")
        self.assertEqual(report["overall"], "degraded")
        self.assertEqual(attempts["broken_404"], 1)

        # Second run inside the 12h cooldown: zero HTTP attempts for the 404
        # source, health still reports the parked state, healthy source runs.
        with mock.patch.object(fetch_sources, "safe_get", side_effect=fake_safe_get):
            self.assertEqual(fetch_sources.main(args), 0)
        report = json.loads(health_path.read_text())
        rows = {r["id"]: r for r in report["sources"]}
        self.assertEqual(rows["broken_404"]["status"], "cooldown")
        self.assertEqual(attempts["broken_404"], 1, "cooldown must send no request")
        self.assertTrue(rows["broken_404"]["failure"], "previous failure preserved")
        self.assertEqual(attempts["healthy_rss"], 2, "healthy source keeps running")
        self.assertEqual(rows["healthy_rss"]["status"], "ok")

    def test_conditional_304_is_a_successful_unchanged_check(self):
        import email.message
        source = {"endpoint": "https://feed.example.test/rss", "allowed_hosts": ["feed.example.test"],
                  "timeout_sec": 4, "retry_attempts": 1, "retry_backoff_sec": 0.1,
                  "_previous_etag": '"v1"', "_previous_last_modified": "Sun, 20 Dec 2026 00:00:00 GMT"}
        headers = email.message.Message()
        headers["ETag"] = '"v1"'
        headers["Last-Modified"] = "Sun, 20 Dec 2026 00:00:00 GMT"
        error = fetch_sources.urllib.error.HTTPError(source["endpoint"], 304, "Not Modified", headers, None)
        class FakeOpener:
            def open(self, request, timeout):
                self.request = request
                raise error
        opener = FakeOpener()
        with mock.patch.object(fetch_sources.urllib.request, "build_opener", return_value=opener):
            with mock.patch.object(fetch_sources.time, "sleep"):
                with self.assertRaises(fetch_sources.SourceNotModified):
                    fetch_sources.safe_get(source)
        self.assertEqual(source["_last_http_status"], 304)
        self.assertEqual(source["_response_etag"], '"v1"')
        self.assertEqual(opener.request.get_header("If-none-match"), '"v1"')
        self.assertEqual(opener.request.get_header("If-modified-since"), "Sun, 20 Dec 2026 00:00:00 GMT")

    def test_429_retry_after_is_persisted_without_early_retry(self):
        import email.message
        source = {"endpoint": "https://feed.example.test/rss", "allowed_hosts": ["feed.example.test"],
                  "timeout_sec": 4, "retry_attempts": 3, "retry_backoff_sec": 0.1}
        headers = email.message.Message(); headers["Retry-After"] = "3600"
        error = fetch_sources.urllib.error.HTTPError(source["endpoint"], 429, "Too Many Requests", headers, None)
        class FakeOpener:
            def open(self, request, timeout):
                raise error
        with mock.patch.object(fetch_sources.urllib.request, "build_opener", return_value=FakeOpener()):
            with mock.patch.object(fetch_sources.time, "sleep") as sleep:
                with self.assertRaises(fetch_sources.SourceFetchError):
                    fetch_sources.safe_get(source)
        self.assertEqual(source["_last_http_status"], 429)
        self.assertGreaterEqual(source["_retry_after_epoch"] - fetch_sources.time.time(), 3598)
        self.assertEqual(sleep.call_count, 0, "do not retry before Retry-After")

class ExternalPostIdentityTests(unittest.TestCase):
    """P3: external post IDs are stable deterministic fingerprints, never
    array indexes — interactions survive artifact refreshes."""

    def test_post_key_is_deterministic_per_identity_and_changes_with_identity(self):
        key1 = curate_and_dedupe.compute_post_key("general", "Maize prices rise in Nakuru", "2026-12-01T09:00:00Z")
        key2 = curate_and_dedupe.compute_post_key("general", "Maize prices rise in Nakuru", "2026-12-01T23:59:59Z")
        key3 = curate_and_dedupe.compute_post_key("general", "Maize prices rise in Nakuru", "2026-11-01T09:00:00Z")
        key4 = curate_and_dedupe.compute_post_key("general", "Wheat outlook for Narok", "2026-12-01T09:00:00Z")
        self.assertRegex(key1, r"^[a-f0-9]{64}$")
        # Same identity (circle + title + publication month) -> same key.
        self.assertEqual(key1, key2)
        # Different month, title or circle -> different key.
        self.assertNotEqual(key1, key3)
        self.assertNotEqual(key1, key4)
        self.assertNotEqual(
            key1, curate_and_dedupe.compute_post_key("livestock", "Maize prices rise in Nakuru", "2026-12-01T09:00:00Z"))


# --- fixtures for CommunityTlsPolicyTests -----------------------------------
# A minimal RSS body served over a local HTTPS listener. The listener is
# configured with a leaf certificate whose issuing CA is NOT in the client's
# trust store, which reproduces the exact production symptom (publisher serves
# an incomplete chain) without contacting any external host.
TLS_RSS_BODY = (b'<?xml version="1.0"?><rss version="2.0"><channel><title>TLS fixture</title>'
                b'<item><title>Maize prices steady</title>'
                b'<link>https://localhost/item/1</link>'
                b'<description>Maize market note.</description>'
                b'<pubDate>Thu, 17 Dec 2026 10:00:00 GMT</pubDate></item></channel></rss>')


class TLSFixtureHandler(http.server.BaseHTTPRequestHandler):
    def do_GET(self):  # noqa: N802 - http.server API
        body = TLS_RSS_BODY
        self.send_response(200)
        self.send_header("Content-Type", "application/rss+xml")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, *args):
        pass


class CommunityTlsPolicyTests(unittest.TestCase):
    """TLS trust policy contracts (2026-12-22).

    Background: the Community Feed Refresh canaries failed
    `safic_strathmore_news` with
    `[SSL: CERTIFICATE_VERIFY_FAILED] ... unable to get local issuer
    certificate` because that publisher serves a leaf without its
    intermediate. These tests pin the replacement behaviour: verification is
    always strict, an incomplete chain is repaired with a per-source
    `ssl_ca_bundle`, and one flaky publisher cannot fail a whole run
    (`failure_severity: degrade`).

    A local HTTPS server presenting ONLY a leaf certificate reproduces the
    real failure; no external host is contacted.
    """

    @classmethod
    def setUpClass(cls):
        if shutil.which("openssl") is None:
            raise unittest.SkipTest("openssl is required for the TLS chain fixtures")
        cls.work = Path(tempfile.mkdtemp(prefix="vayuma-tls-"))
        common = ["-subj"]
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-sha256", "-days", "2",
                        "-nodes", "-keyout", str(cls.work / "ca.key"), "-out", str(cls.work / "ca.pem"),
                        *common, "/CN=Vayuma Test CA", "-addext", "basicConstraints=critical,CA:TRUE"],
                       check=True, capture_output=True)
        subprocess.run(["openssl", "req", "-newkey", "rsa:2048", "-nodes",
                        "-keyout", str(cls.work / "leaf.key"), "-out", str(cls.work / "leaf.csr"),
                        *common, "/CN=localhost"], check=True, capture_output=True)
        (cls.work / "leaf.ext").write_text("subjectAltName=DNS:localhost,IP:127.0.0.1\nbasicConstraints=CA:FALSE\n")
        subprocess.run(["openssl", "x509", "-req", "-in", str(cls.work / "leaf.csr"),
                        "-CA", str(cls.work / "ca.pem"), "-CAkey", str(cls.work / "ca.key"),
                        "-CAcreateserial", "-days", "2", "-out", str(cls.work / "leaf.pem"),
                        "-extfile", str(cls.work / "leaf.ext")], check=True, capture_output=True)
        # The server presents ONLY the leaf: exactly the incomplete-chain
        # situation reported for safic.strathmore.edu on GitHub runners.
        cls.server = http.server.HTTPServer(("127.0.0.1", 0), TLSFixtureHandler)
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.load_cert_chain(str(cls.work / "leaf.pem"), str(cls.work / "leaf.key"))
        cls.server.socket = context.wrap_socket(cls.server.socket, server_side=True)
        cls.thread = threading.Thread(target=cls.server.serve_forever, daemon=True)
        cls.thread.start()
        cls.port = cls.server.server_address[1]

    @classmethod
    def tearDownClass(cls):
        cls.server.shutdown()
        cls.server.server_close()
        shutil.rmtree(cls.work, ignore_errors=True)

    def setUp(self):
        patcher = mock.patch.dict(os.environ, {}, clear=False)
        patcher.start()
        self.addCleanup(patcher.stop)
        os.environ.pop(pipeline_tls.CA_BUNDLE_ENV, None)
        pipeline_tls._CONTEXT_CACHE.clear()
        self.addCleanup(pipeline_tls._CONTEXT_CACHE.clear)
        delay = mock.patch.object(fetch_sources, "REQUEST_DELAY_SECONDS", 0)
        delay.start()
        self.addCleanup(delay.stop)

    def source(self, **extra):
        base = {"id": "tls_probe", "endpoint": f"https://localhost:{self.port}/feed/",
                "allowed_hosts": ["localhost"], "timeout_sec": 6, "retry_attempts": 1,
                "retry_backoff_sec": 0.1, "_config_dir": str(self.work)}
        base.update(extra)
        return base

    def test_certifi_is_the_default_trust_store(self):
        # certifi is declared in requirements.txt, so a correctly provisioned
        # host resolves to it; where it is genuinely absent the pipeline must
        # still verify against the system store rather than skip verification.
        present = pipeline_tls.certifi_ca_bundle()
        self.assertEqual(pipeline_tls.trusted_ca_bundle(),
                         (present, "certifi") if present else (None, "system"))
        with mock.patch.object(pipeline_tls, "certifi_ca_bundle", return_value=str(self.work / "ca.pem")):
            cafile, origin = pipeline_tls.trusted_ca_bundle()
            self.assertEqual((cafile, origin), (str(self.work / "ca.pem"), "certifi"))
        with mock.patch.dict(os.environ, {pipeline_tls.CA_BUNDLE_ENV: str(self.work / "ca.pem")}):
            self.assertEqual(pipeline_tls.trusted_ca_bundle()[1], "env")
        with mock.patch.dict(os.environ, {pipeline_tls.CA_BUNDLE_ENV: str(self.work / "missing.pem")}):
            with self.assertRaises(pipeline_tls.TlsPolicyError):
                pipeline_tls.trusted_ca_bundle()

    def test_context_is_always_strict(self):
        context, description = pipeline_tls.build_client_context(self.source(), str(self.work))
        self.assertEqual(context.verify_mode, ssl.CERT_REQUIRED)
        self.assertTrue(context.check_hostname)
        self.assertEqual(context.minimum_version, ssl.TLSVersion.TLSv1_2)
        self.assertEqual(description["verify"], "strict")

    def test_verification_can_never_be_disabled(self):
        for policy in ("none", "insecure", "off", "false", "skip", "no-verify", "weird"):
            with self.subTest(policy=policy):
                with self.assertRaises(pipeline_tls.TlsPolicyError):
                    pipeline_tls.build_client_context(self.source(ssl_verify=policy), str(self.work))
        manifest = json.loads((PIPELINE / "sources.json").read_text(encoding="utf-8"))
        manifest["sources"][0]["ssl_verify"] = "none"
        path = self.work / "insecure_sources.json"
        path.write_text(json.dumps(manifest), encoding="utf-8")
        with self.assertRaises(ValueError) as caught:
            fetch_sources.load_manifest(path)
        self.assertIn("TLS/failure policy", str(caught.exception))

    def test_incomplete_chain_is_repaired_by_ssl_ca_bundle(self):
        with self.assertRaises(fetch_sources.SourceFetchError) as caught:
            fetch_sources.safe_get(self.source())
        self.assertEqual("ssl_certificate", fetch_sources.classify_failure(caught.exception))
        self.assertIn("ssl_ca_bundle", str(caught.exception))
        source = self.source(ssl_ca_bundle="ca.pem")
        payload = fetch_sources.safe_get(source)
        self.assertIn(b"Maize prices steady", payload)
        self.assertEqual(["ca.pem"], source["_tls"]["extra_bundles"])
        self.assertEqual("strict", source["_tls"]["verify"])

    def test_bundle_paths_stay_inside_the_manifest_directory(self):
        for bundle in ("/etc/hosts", "../secrets.pem", "absent.pem"):
            with self.subTest(bundle=bundle):
                source = self.source(ssl_ca_bundle=bundle)
                with self.assertRaises(fetch_sources.SourceFetchError) as caught:
                    fetch_sources.safe_get(source)
                self.assertIn("refused TLS policy", str(caught.exception))
                self.assertEqual("policy", source["_failure_kind"])

    def _degrade_manifest(self, work: Path, severity: str) -> Path:
        base = {"type": "rss", "parser": "rss_atom_metadata", "enabled": True,
                "circle_slug": "general", "category_map": {"crops": ["maize"]},
                "content_language": "en",
                "localization": {"policy": "preserve_source_language",
                                 "supported_languages": ["en"], "fallback": "en"},
                "timeout_sec": 4, "retry_attempts": 1, "retry_backoff_sec": 0.1,
                "max_items": 10, "reliability_class": "research_org",
                "public_feed_eligible": True, "allow_cdn_fallback": False,
                "allow_image_mirror": False, "image_mirror_format": None,
                "image_fallback": "local_circle_svg"}
        flaky = dict(base, id="flaky_tls", name="Flaky TLS publisher",
                     endpoint="https://flaky.test/feed/", allowed_hosts=["flaky.test"],
                     ssl_verify="strict", failure_severity=severity)
        steady = dict(base, id="steady_rss", name="Steady publisher",
                      endpoint="https://steady.test/feed/", allowed_hosts=["steady.test"])
        manifest_path = work / "sources.json"
        manifest_path.write_text(json.dumps({
            "cdn_fallback_enabled": False, "image_cdn_allowlist": [],
            "health_schema_version": 2,
            "source_reliability_classes": {"research_org": 0.9},
            "sources": [flaky, steady],
        }), encoding="utf-8")
        return manifest_path

    @staticmethod
    def _ssl_failure(source, params=None):
        if source["id"] == "flaky_tls":
            raise fetch_sources.SourceFetchError(
                "URLError: <urlopen error [SSL: CERTIFICATE_VERIFY_FAILED] certificate verify failed: "
                "unable to get local issuer certificate (_ssl.c:1018)>")
        return TLS_RSS_BODY

    def test_degrade_severity_keeps_a_run_healthy_for_other_sources(self):
        work = Path(tempfile.mkdtemp())
        manifest_path = self._degrade_manifest(work, "degrade")
        health_path = work / "health.json"
        output = work / "records.jsonl"
        args = ["--sources-file", str(manifest_path), "--output", str(output),
                "--health-output", str(health_path), "--public-feed-only"]
        with mock.patch.object(fetch_sources, "safe_get", side_effect=self._ssl_failure):
            with mock.patch.object(fetch_sources.time, "sleep"):
                self.assertEqual(0, fetch_sources.main(args))
                # Dry-run exits non-zero on any failure, so it proves the
                # scheduled workflow no longer dies on this one publisher.
                self.assertEqual(0, fetch_sources.main(args + ["--dry-run"]))
        report = json.loads(health_path.read_text(encoding="utf-8"))
        rows = {row["id"]: row for row in report["sources"]}
        self.assertEqual("degraded", rows["flaky_tls"]["status"])
        self.assertFalse(rows["flaky_tls"]["blocking"])
        self.assertEqual("degrade", rows["flaky_tls"]["failure_severity"])
        self.assertEqual("ssl_certificate", rows["flaky_tls"]["failure_kind"])
        self.assertIn("ssl_ca_bundle", rows["flaky_tls"]["remediation"])
        self.assertEqual("ok", rows["steady_rss"]["status"])
        self.assertEqual(1, report["sources_degraded"])
        self.assertEqual(0, report["sources_failed"])
        self.assertEqual("degraded", report["overall"])
        self.assertEqual("strict", report["tls_policy"]["verification"])
        self.assertEqual(1, len(output.read_text(encoding="utf-8").strip().splitlines()))

    def test_blocking_severity_still_fails_closed(self):
        work = Path(tempfile.mkdtemp())
        manifest_path = self._degrade_manifest(work, "blocking")
        health_path = work / "health.json"
        args = ["--sources-file", str(manifest_path), "--output", str(work / "records.jsonl"),
                "--health-output", str(health_path), "--public-feed-only", "--dry-run"]
        with mock.patch.object(fetch_sources, "safe_get", side_effect=self._ssl_failure):
            with mock.patch.object(fetch_sources.time, "sleep"):
                self.assertEqual(1, fetch_sources.main(args),
                                 "a blocking source failure must stay visible as a failed run")
        report = json.loads(health_path.read_text(encoding="utf-8"))
        rows = {row["id"]: row for row in report["sources"]}
        self.assertEqual("failed", rows["flaky_tls"]["status"])
        self.assertTrue(rows["flaky_tls"]["blocking"])
        self.assertEqual(1, report["sources_failed"])

    def test_degraded_sources_are_parked_by_the_circuit_breaker(self):
        """A degraded publisher keeps its cooldown so the next run skips it."""
        parked = fetch_sources.cooldown_until({
            "status": "degraded",
            "last_attempt_at": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
            "consecutive_failures": 2, "last_http_status": None})
        self.assertIsNotNone(parked)
        self.assertGreater(parked, time.time())
        self.assertIsNone(fetch_sources.cooldown_until({
            "status": "ok", "last_attempt_at": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime())}))

    def test_manifest_and_requirements_document_the_policy(self):
        manifest = json.loads((PIPELINE / "sources.json").read_text(encoding="utf-8"))
        self.assertEqual("strict_always", manifest["tls_policy"]["verification"])
        safic = {s["id"]: s for s in manifest["sources"]}["safic_strathmore_news"]
        self.assertTrue(safic["enabled"], "the source stays enabled")
        self.assertEqual("strict", safic["ssl_verify"])
        self.assertEqual("degrade", safic["failure_severity"])
        self.assertIn("ssl_ca_bundle", safic["ssl_note"])
        requirements = (PIPELINE / "requirements.txt").read_text(encoding="utf-8")
        self.assertIn("certifi", requirements)

    def test_manifest_cannot_independently_authorise_publication(self):
        """Release 2026-12-28: the Python manifest's auto_publish flag never publishes content.

        Publication is decided only by the PHP editorial gate. This pins the manifest so an
        auto_publish: true flag cannot be re-added without a reviewed policy change.
        """
        manifest = json.loads((PIPELINE / "sources.json").read_text(encoding="utf-8"))
        self.assertIn("publication_authority", manifest)
        self.assertIn("editorial gate", manifest["publication_authority"])
        for source in manifest["sources"]:
            self.assertIsNot(source.get("auto_publish"), True,
                             f"{source['id']} must not declare auto_publish: true")
        fao = {s["id"]: s for s in manifest["sources"]}["fao_news_en"]
        self.assertIs(fao.get("auto_publish"), False)
        self.assertEqual("reviewed_allowed", fao.get("terms_status"))


if __name__ == "__main__":
    unittest.main(verbosity=2)
