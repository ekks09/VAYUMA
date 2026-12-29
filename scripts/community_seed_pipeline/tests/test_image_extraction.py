"""Deterministic image-discovery tests for RSS and Atom parsing (fixtures only, no network)."""
import sys
import unittest
from pathlib import Path

PIPELINE = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(PIPELINE))
import fetch_sources as fs  # noqa: E402

SOURCE = {
    "id": "fixture_source", "name": "Fixture Source", "type": "rss",
    "content_language": "en", "reliability_class": "research_org",
    "public_feed_eligible": True,
    "localization": {"supported_languages": ["en", "sw"], "fallback": "en"},
}


def rss(item_inner: str, channel_extra: str = "") -> bytes:
    return (
        '<?xml version="1.0" encoding="UTF-8"?>'
        '<rss version="2.0" xmlns:media="http://search.yahoo.com/mrss/" xmlns:atom="http://www.w3.org/2005/Atom">'
        '<channel><title>Fixture</title><link>https://example.org/</link>' + channel_extra +
        '<item><title>Farmers adopt drought-tolerant maize in Kenya</title>'
        '<link>https://example.org/news/maize-1</link>'
        '<description>Smallholder maize trials show higher yields.</description>'
        '<pubDate>Mon, 28 Dec 2026 06:00:00 GMT</pubDate>'
        + item_inner +
        '</item></channel></rss>'
    ).encode("utf-8")


def first(payload: bytes) -> dict:
    records = fs.parse_feed_xml(payload, SOURCE)
    if not records:
        raise AssertionError("no records parsed")
    return records[0]


class ImageDiscoveryTests(unittest.TestCase):
    def test_enclosure_jpeg_is_discovered(self):
        r = first(rss('<enclosure url="https://example.org/img/maize.jpg" type="image/jpeg" length="1234"/>'))
        self.assertEqual(r["image_url"], "https://example.org/img/maize.jpg")
        self.assertEqual(r["image_candidate_kind"], "enclosure")

    def test_media_content_with_image_medium_is_discovered(self):
        r = first(rss('<media:content url="https://example.org/img/maize-800.webp" medium="image" width="800"/>'))
        self.assertEqual(r["image_url"], "https://example.org/img/maize-800.webp")
        self.assertEqual(r["image_candidate_kind"], "media_content")

    def test_media_thumbnail_is_discovered(self):
        r = first(rss('<media:thumbnail url="https://example.org/img/thumb.png"/>'))
        self.assertEqual(r["image_url"], "https://example.org/img/thumb.png")
        self.assertEqual(r["image_candidate_kind"], "media_thumbnail")

    def test_media_content_video_is_not_an_image(self):
        r = first(rss('<media:content url="https://example.org/video.mp4" medium="video" type="video/mp4"/>'))
        self.assertEqual(r["image_url"], "")

    def test_atom_enclosure_link_is_discovered(self):
        atom = (
            '<?xml version="1.0" encoding="UTF-8"?>'
            '<feed xmlns="http://www.w3.org/2005/Atom"><title>F</title>'
            '<entry><title>Dairy feeding guide published</title>'
            '<link rel="alternate" href="https://example.org/a/dairy"/>'
            '<link rel="enclosure" type="image/png" href="https://example.org/img/dairy.png"/>'
            '<summary>Dairy cattle feed ration guidance.</summary>'
            '<updated>2026-12-27T10:00:00Z</updated></entry></feed>'
        ).encode("utf-8")
        r = first(atom)
        self.assertEqual(r["image_url"], "https://example.org/img/dairy.png")
        self.assertEqual(r["image_candidate_kind"], "atom_enclosure")

    def test_image_inside_description_html_is_discovered(self):
        escaped = '&lt;p&gt;Trial results&lt;/p&gt;&lt;img src="https://example.org/img/plot.jpg" alt=""/&gt;'
        r = first(rss('<description>' + escaped + '</description>'))
        self.assertEqual(r["image_url"], "https://example.org/img/plot.jpg")
        self.assertEqual(r["image_candidate_kind"], "inline_img")

    def test_logo_and_icon_urls_are_never_candidates(self):
        for url in ("https://example.org/images/logo.png", "https://example.org/icons/share.jpg",
                    "https://example.org/assets/favicon.png", "https://example.org/avatar/author.jpg"):
            with self.subTest(url=url):
                r = first(rss(f'<enclosure url="{url}" type="image/png"/>'))
                self.assertEqual(r["image_url"], "")

    def test_plain_http_image_is_rejected(self):
        r = first(rss('<enclosure url="http://example.org/img/maize.jpg" type="image/jpeg"/>'))
        self.assertEqual(r["image_url"], "")

    def test_data_uri_is_rejected(self):
        r = first(rss('<media:thumbnail url="data:image/png;base64,iVBORw0KGgo="/>'))
        self.assertEqual(r["image_url"], "")

    def test_tiny_media_image_is_rejected(self):
        r = first(rss('<media:content url="https://example.org/img/pixel.jpg" medium="image" width="120"/>'))
        self.assertEqual(r["image_url"], "")

    def test_untyped_enclosure_without_image_extension_is_rejected(self):
        r = first(rss('<enclosure url="https://example.org/download?id=7"/>'))
        self.assertEqual(r["image_url"], "")

    def test_channel_level_image_is_never_used_for_items(self):
        payload = rss("", channel_extra='<image><url>https://example.org/img/channel-logo.png</url></image>')
        r = first(payload)
        self.assertEqual(r["image_url"], "")

    def test_first_usable_candidate_wins_in_priority_order(self):
        r = first(rss(
            '<enclosure url="http://example.org/bad.jpg" type="image/jpeg"/>'
            '<media:content url="https://example.org/img/good.jpg" medium="image"/>'
        ))
        self.assertEqual(r["image_url"], "https://example.org/img/good.jpg")

    def test_no_image_returns_empty_string_not_placeholder(self):
        r = first(rss(""))
        self.assertEqual(r["image_url"], "")
        self.assertEqual(r["image_candidate_kind"], "")

    def test_query_string_image_with_extension_is_accepted(self):
        r = first(rss('<enclosure url="https://example.org/img/maize.jpg?w=800&amp;q=80" type="image/jpeg"/>'))
        self.assertEqual(r["image_url"], "https://example.org/img/maize.jpg?w=800&q=80")

    def test_title_and_excerpt_regression(self):
        r = first(rss('<enclosure url="https://example.org/img/maize.jpg" type="image/jpeg"/>'))
        self.assertEqual(r["title"], "Farmers adopt drought-tolerant maize in Kenya")
        self.assertEqual(r["source_url"], "https://example.org/news/maize-1")
        self.assertIn("Smallholder maize trials", r["excerpt"])
        self.assertEqual(r["published_at"], "2026-12-28 06:00:00")


if __name__ == "__main__":
    unittest.main()
