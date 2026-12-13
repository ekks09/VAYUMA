-- VAYUMA Community — composer strip-down (2026-12-13).
-- The New Post composer no longer asks for a circle; posts auto-tag from
-- caption keywords and everything untagged lands in r/general.
-- Additive + idempotent (ON DUPLICATE KEY UPDATE name only). TiDB-safe.
-- Apply in the TiDB SQL editor or via mysql client.

USE vayuma_db;

INSERT INTO community_circles (slug, name, description, accent, rules_json, sort_order) VALUES
  ('general', 'General', 'Anything else from the shamba — daily updates, photos and quick questions.', '#34D399', '["Share what is happening on your farm.","Photos help — one clear photo.","Be kind to beginners."]', 5)
ON DUPLICATE KEY UPDATE
  name = VALUES(name),
  description = VALUES(description);
