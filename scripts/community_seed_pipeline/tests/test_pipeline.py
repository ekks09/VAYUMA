import io
import json
import os
import tempfile
import threading
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest import mock

import sys
PIPELINE = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(PIPELINE))
import curate_and_dedupe
import fetch_sources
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
        self.assertIn("--public-feed-only --min-posts 1", dockerfile)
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

    def test_rss_relief_kamis_and_open_meteo_parsers_use_fixture_payloads(self):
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

        weather = {
            "daily": {
                "time": ["2026-12-19"],
                "temperature_2m_max": [25.5],
                "temperature_2m_min": [None],
                "precipitation_sum": [None],
                "et0_fao_evapotranspiration": [4.2],
                "wind_speed_10m_max": [17],
            }
        }
        daily = fetch_sources.parse_open_meteo_daily(weather, sources["open_meteo_agriculture"],
            {"name": "Nakuru", "latitude": -0.3, "longitude": 36.08})
        self.assertEqual(len(daily), 1)
        self.assertIn("25.5 °C", daily[0]["excerpt"])
        self.assertIn("4.2 mm", daily[0]["excerpt"])
        self.assertNotIn("rainfall", daily[0]["excerpt"].lower())
        self.assertIn("not a farm observation", daily[0]["excerpt"])
        self.assertEqual(daily[0]["category"], "weather")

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


if __name__ == "__main__":
    unittest.main(verbosity=2)
