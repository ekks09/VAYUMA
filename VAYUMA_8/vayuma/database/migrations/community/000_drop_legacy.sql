-- =============================================================================
-- VAYUMA COMMUNITY REBUILD — 000: drop the legacy community design
-- =============================================================================
-- *** DESTRUCTIVE: this removes the OLD community screens' tables. ***
-- Export/backup first (TiDB: "Export data" in the console, or SELECT each
-- table you care about before running). The old tables carried the previous
-- screen's rows; the rebuild keeps NOTHING from them by design ("drop existing
-- design"). Farmers' Vayuma accounts (users and everything non-community) are
-- untouched.
--
-- Safe to re-run. Children are dropped before parents and FK checks are
-- disabled for the batch (legacy tables carried FOREIGN KEY constraints to
-- users; the new design has none).
-- =============================================================================

USE vayuma_db;

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- community_inquiries + community_connections are KEPT: they serve the
-- marketplace buyer-inquiry inbox (community_inbox.php) and the profile
-- follow graph, not the dropped community screen.
-- legacy children -------------------------------------------------------------
DROP TABLE IF EXISTS community_post_reactions;
DROP TABLE IF EXISTS community_post_media;
DROP TABLE IF EXISTS community_post_votes;
DROP TABLE IF EXISTS community_comments;
DROP TABLE IF EXISTS farmer_circle_comments;
DROP TABLE IF EXISTS community_votes;
DROP TABLE IF EXISTS community_presence;

-- legacy parents --------------------------------------------------------------
DROP TABLE IF EXISTS community_posts;
DROP TABLE IF EXISTS farmer_circle_posts;
DROP TABLE IF EXISTS farmer_circle_group_buys;
DROP TABLE IF EXISTS farmer_circle_members;
DROP TABLE IF EXISTS farmer_circles;

SET FOREIGN_KEY_CHECKS = 1;

-- Re-run note: 001_core.sql / 002_seed.sql recreate the new community_* design.
