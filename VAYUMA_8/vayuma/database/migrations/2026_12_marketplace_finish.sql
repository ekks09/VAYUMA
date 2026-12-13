-- VAYUMA — Marketplace finish line (2026-12-13 audit: "created but never finished").
-- Delivery of the tables the store UI already feature-detects but no migration
-- ever created, so every buyer action works on a live database:
--   market_quotes       — Make an offer / Accept / Counter / Decline negotiation
--   community_inquiries — Message Seller + the community_inbox.php buyer inbox
--   rfq_requests/rfq_responses — Buy requests tab + rfq.php quote responses
-- Idempotent (CREATE TABLE IF NOT EXISTS), TiDB + MySQL compatible, no AFTER
-- clauses, money types are DECIMAL(12,2). Safe to re-run. Run after
-- 2026_12_marketplace_store.sql (community_inquiries references
-- farmer_circle_posts from the posts repair migration).

USE vayuma_db;

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS market_quotes (
  id BIGINT NOT NULL AUTO_INCREMENT,
  listing_id INT NOT NULL,
  buyer_user_id INT NOT NULL,
  seller_user_id INT NOT NULL,
  quantity DECIMAL(12,2) NULL,
  quote_price DECIMAL(12,2) NOT NULL,
  counter_price DECIMAL(12,2) NULL,
  message VARCHAR(255) NULL,
  status ENUM('pending','accepted','countered','declined','withdrawn') NOT NULL DEFAULT 'pending',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  responded_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_mq_listing (listing_id, status),
  KEY idx_mq_seller (seller_user_id, status),
  KEY idx_mq_buyer (buyer_user_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_inquiries (
  id BIGINT NOT NULL AUTO_INCREMENT,
  from_user_id INT NOT NULL,
  to_user_id INT NOT NULL,
  post_id BIGINT NULL,
  subject VARCHAR(160) NOT NULL,
  message TEXT NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'sent',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_community_inquiries_to (to_user_id, status, created_at),
  KEY idx_community_inquiries_from (from_user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rfq_requests (
  id INT NOT NULL AUTO_INCREMENT,
  buyer_id INT NOT NULL,
  produce_type VARCHAR(120) NOT NULL,
  quantity VARCHAR(40) NOT NULL,
  unit VARCHAR(40) NOT NULL,
  county VARCHAR(120) NOT NULL,
  details TEXT DEFAULT NULL,
  status ENUM('open','fulfilled','closed') NOT NULL DEFAULT 'open',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_rfq_buyer (buyer_id),
  KEY idx_rfq_status (status),
  KEY idx_rfq_county (county)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rfq_responses (
  id INT NOT NULL AUTO_INCREMENT,
  rfq_id INT NOT NULL,
  farmer_id INT NOT NULL,
  quoted_price DECIMAL(12,2) NOT NULL,
  quoted_quantity VARCHAR(40) NOT NULL,
  note TEXT DEFAULT NULL,
  status ENUM('pending','accepted','rejected') NOT NULL DEFAULT 'pending',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_rfq_responses_rfq (rfq_id),
  KEY idx_rfq_responses_farmer (farmer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
