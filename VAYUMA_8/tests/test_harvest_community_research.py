import importlib.util
import json
import tempfile
import unittest
from pathlib import Path

SCRIPT = Path(__file__).resolve().parents[1] / "scripts" / "harvest_community_research.py"
spec = importlib.util.spec_from_file_location("research_harvester", SCRIPT)
assert spec and spec.loader
harvester = importlib.util.module_from_spec(spec)
spec.loader.exec_module(harvester)


class ResearchHarvesterTests(unittest.TestCase):
    def test_records_are_staging_only_and_rights_are_unverified(self):
        record = harvester.make_record(
            "FAO", "https://www.fao.org/news/article/en/c/123/", "Kenya maize harvest",
            "<p>Farmers discuss maize harvest and markets.</p>",
            "2026-12-17T10:30:00Z", "https://cdn.example.org/farm.jpg",
        )
        self.assertIsNotNone(record)
        self.assertEqual(record["public_feed_eligible"], "0")
        self.assertEqual(record["editorial_status"], "needs_review")
        self.assertEqual(record["source_terms_status"], "unknown")
        self.assertEqual(record["image_rights_status"], "unverified")
        self.assertEqual(record["source_image_url"], "https://cdn.example.org/farm.jpg")
        self.assertNotIn("body", record)
        self.assertEqual(record["category"], "markets")
        self.assertIn("Include county", record["discussion_prompt"])

    def test_fetch_allowlist_rejects_unapproved_hosts_and_private_urls(self):
        self.assertEqual(harvester.normalize_url("https://example.com/article"), "")
        self.assertEqual(harvester.normalize_url("file:///etc/passwd"), "")
        self.assertEqual(harvester.normalize_url("https://api.reliefweb.int/v1/reports"), "https://api.reliefweb.int/v1/reports")
        self.assertEqual(harvester.normalize_external_url("javascript:alert(1)"), "")
        self.assertEqual(harvester.normalize_external_url("https://cdn.example.org/photo.jpg"), "https://cdn.example.org/photo.jpg")

    def test_rss_parser_keeps_short_reference_metadata_and_deduplicable_ids(self):
        payload = b'''<?xml version="1.0"?><rss version="2.0"><channel><item>
          <title>Kenya farmers prepare maize harvest</title>
          <link>https://www.fao.org/news/article/en/c/123/</link>
          <description><![CDATA[<p>Maize farmers discuss harvest and market access.</p>]]></description>
          <pubDate>Thu, 17 Dec 2026 10:30:00 GMT</pubDate>
          <enclosure url="https://cdn.example.org/maize.jpg" type="image/jpeg"/>
        </item></channel></rss>'''
        records = harvester.parse_feed(payload, "FAO")
        self.assertEqual(len(records), 1)
        self.assertEqual(records[0]["title"], "Kenya farmers prepare maize harvest")
        self.assertLessEqual(len(records[0]["excerpt"]), 500)
        self.assertEqual(records[0]["image_rights_status"], "unverified")
        self.assertEqual(records[0]["external_id"], harvester.sha256_url(records[0]["source_url"]))

    def test_outputs_are_csv_and_jsonl_not_public_feed_sql(self):
        record = harvester.make_record("FAO", "https://www.fao.org/news/article/en/c/123/", "Maize harvest")
        self.assertIsNotNone(record)
        with tempfile.TemporaryDirectory() as temp:
            harvester.write_outputs([record], Path(temp))
            root = Path(temp)
            rows = [json.loads(line) for line in (root / "community_research_sources.jsonl").read_text().splitlines()]
            self.assertEqual(rows[0]["public_feed_eligible"], "0")
            self.assertIn("discussion_prompt", rows[0])
            self.assertTrue((root / "community_research_sources.csv").exists())
            self.assertFalse(any(root.glob("*.sql")))

    def test_database_purge_is_scoped_to_seeded_official_posts_and_confirmation_is_off(self):
        purge = (SCRIPT.parents[1] / "vayuma/database/operations/community_seed_purge.sql").read_text()
        self.assertIn("SET @confirm_seed_purge := 0", purge)
        self.assertIn("a.handle_lc = 'vayuma_vc'", purge)
        self.assertIn("p.seed_key IS NOT NULL", purge)
        self.assertNotIn("DELETE FROM users", purge)


if __name__ == "__main__":
    unittest.main()
