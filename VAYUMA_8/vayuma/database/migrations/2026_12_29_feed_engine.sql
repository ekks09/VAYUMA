-- ============================================================================
-- VAYUMA — Community feed engine (TiDB). Additive and idempotent.
-- Nothing is dropped, nothing is backfilled from legacy tables, and no row in
-- an existing table is changed. Re-running is safe (CREATE TABLE IF NOT EXISTS).
--
--   feed_sources            one row per approved connector; policy lives here
--   feed_items              one row per ingested item (canonical_hash is unique)
--   feed_source_daily_usage per-source, per-UTC-day accepted count (daily cap)
--   feed_ingestion_runs     one row per ingestion run (telemetry)
--   feed_ingestion_locks    lease lock so two runs never overlap
--
-- Items reach users only when feed_items.status = 'published' AND the source
-- is policy_status = 'approved' (checked again on read, see feed.php).
-- ============================================================================

CREATE TABLE IF NOT EXISTS feed_sources (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  source_key VARCHAR(120) NOT NULL,
  display_name VARCHAR(255) NOT NULL,
  connector_type ENUM('rss', 'atom', 'openalex', 'crossref') NOT NULL,
  endpoint_url TEXT NOT NULL,
  page_size INT UNSIGNED NOT NULL DEFAULT 50,
  max_pages INT UNSIGNED NOT NULL DEFAULT 1,
  terms_reviewed_at DATETIME NULL,
  policy_status ENUM('pending', 'approved', 'suspended', 'rejected') NOT NULL DEFAULT 'pending',
  auto_publish TINYINT(1) NOT NULL DEFAULT 0,
  default_image_rights ENUM('verified_reusable', 'unverified', 'restricted', 'none') NOT NULL DEFAULT 'none',
  daily_cap INT UNSIGNED NOT NULL DEFAULT 50,
  rate_limit_rpm INT UNSIGNED NOT NULL DEFAULT 20,
  etag VARCHAR(255) NULL,
  last_modified VARCHAR(255) NULL,
  consecutive_failures INT UNSIGNED NOT NULL DEFAULT 0,
  last_error VARCHAR(2000) NULL,
  last_fetched_at DATETIME NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_feed_sources_key (source_key),
  KEY idx_feed_sources_active (enabled, policy_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS feed_items (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  source_id BIGINT UNSIGNED NOT NULL,
  item_kind ENUM('external', 'research', 'community') NOT NULL DEFAULT 'external',
  external_id VARCHAR(255) NOT NULL,
  canonical_hash CHAR(64) NOT NULL,
  title VARCHAR(500) NOT NULL,
  body_text TEXT NOT NULL,
  source_name VARCHAR(255) NOT NULL,
  source_url VARCHAR(2048) NOT NULL,
  image_url VARCHAR(2048) NULL,
  image_rights_status ENUM('verified_reusable', 'unverified', 'restricted', 'none') NOT NULL DEFAULT 'none',
  image_credit VARCHAR(255) NULL,
  status ENUM('published', 'pending_review', 'rejected', 'archived') NOT NULL DEFAULT 'pending_review',
  published_at DATETIME NULL,
  ingested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_feed_items_canonical_hash (canonical_hash),
  KEY idx_feed_items_status_pub (status, published_at, id),
  KEY idx_feed_items_source_kind (source_id, item_kind),
  CONSTRAINT fk_feed_items_source FOREIGN KEY (source_id) REFERENCES feed_sources (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS feed_source_daily_usage (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  source_id BIGINT UNSIGNED NOT NULL,
  usage_date DATE NOT NULL,
  fetched_count INT UNSIGNED NOT NULL DEFAULT 0,
  accepted_count INT UNSIGNED NOT NULL DEFAULT 0,
  skipped_cap_count INT UNSIGNED NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_feed_source_usage_day (source_id, usage_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS feed_ingestion_runs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  run_id CHAR(36) NOT NULL,
  trigger_type ENUM('cron', 'cli', 'admin') NOT NULL DEFAULT 'cron',
  status ENUM('running', 'success', 'partial', 'failed') NOT NULL DEFAULT 'running',
  total_fetched INT UNSIGNED NOT NULL DEFAULT 0,
  total_published INT UNSIGNED NOT NULL DEFAULT 0,
  total_pending_review INT UNSIGNED NOT NULL DEFAULT 0,
  total_skipped_cap INT UNSIGNED NOT NULL DEFAULT 0,
  total_errors INT UNSIGNED NOT NULL DEFAULT 0,
  error_summary TEXT NULL,
  started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_feed_ingestion_run_id (run_id),
  KEY idx_feed_ingestion_runs_status_started (status, started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS feed_ingestion_locks (
  lock_name VARCHAR(100) NOT NULL,
  owner_run_id CHAR(36) NOT NULL,
  expires_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (lock_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
