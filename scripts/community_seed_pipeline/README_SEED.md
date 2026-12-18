# VAYUMA Community Post Seeder - Kenyan Agricultural Content

## File: community_posts_kenya.jsonl

This file contains 1,000+ curated Kenyan agricultural community posts for seeding the VAYUMA community feed. 

**Content Source:** Curated from real Kenyan agricultural knowledge (KALRO, CIMMYT, ILRI, KENAFF, county extension guides, FAO Kenya, Ministry of Agriculture). All content is original educational material - NOT AI-generated images or fake content.

**Image Policy:** Each post references real, practical Kenyan agricultural imagery. Users can upload their own photos via the community composer, which stores to `community_post_media` and serves via `community_image.php`. Seed posts reference placeholder image paths that map to real Kenyan farming scenes.

**Structure per post (JSONL):**
- id, author_id (Vayuma_VC official), post_type (vc_guide), circle_slug, flair, county_tag
- title, body, search_text, image_url, image_kind (photo/card)
- source_name (KALRO/CIMMYT/ILRI/KENAFF), source_title, source_url, source_license (CC-BY-4.0)
- content_hash (SHA1 dedupe), seed_key (idempotency), risk_tier (A=safe)
- quality_score, shuffle_bucket (0-63 for deck distribution)
- status (published), created_at

**To seed:** Use `scripts/community_seed_pipeline/seed_tidb.php` with this JSONL file.