-- VAYUMA Marketplace — online store completion (2026-12-13 spec: VAYUMA_MARKETPLACE_SPEC.md)
-- Additive only (spec rule 5): new mp_* tables + category top-up. Nothing
-- existing is altered or dropped. TiDB / MySQL compatible:
--   * utf8mb4, AUTO_INCREMENT primary keys
--   * no FOREIGN KEY constraints (relationships enforced in code, spec §6)
--   * CREATE TABLE IF NOT EXISTS everywhere — safe to re-run
-- Apply in the TiDB SQL editor (starts with USE vayuma_db) or via mysql client.

USE vayuma_db;

-- 1) Seller / shop profile (spec §6). One per user; created on first listing.
CREATE TABLE IF NOT EXISTS mp_seller_profiles (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL UNIQUE,
  shop_name VARCHAR(120) NOT NULL,
  bio VARCHAR(500) NULL,
  phone VARCHAR(20) NOT NULL,
  whatsapp VARCHAR(20) NULL,
  county VARCHAR(60) NOT NULL,
  town VARCHAR(80) NULL,
  logo_url VARCHAR(255) NULL,
  is_verified TINYINT(1) NOT NULL DEFAULT 0,
  rating_avg DECIMAL(3,2) NOT NULL DEFAULT 0,
  rating_count INT NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2) Orders (spec §6/§8): Request-to-Buy engine with price snapshot,
--    order_code, fulfilment and the pending/accepted/declined/completed/
--    cancelled state machine. Listings stay in produce_listings (existing
--    store table) — listing_id references produce_listings.id.
CREATE TABLE IF NOT EXISTS mp_orders (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_code VARCHAR(16) NOT NULL UNIQUE,
  listing_id BIGINT UNSIGNED NOT NULL,
  buyer_id BIGINT UNSIGNED NOT NULL,
  seller_id BIGINT UNSIGNED NOT NULL,
  quantity DECIMAL(10,2) NOT NULL,
  unit_price DECIMAL(10,2) NOT NULL,
  total_amount DECIMAL(12,2) NOT NULL,
  unit VARCHAR(30) NOT NULL DEFAULT 'kg',
  fulfilment ENUM('pickup','delivery') NOT NULL DEFAULT 'pickup',
  delivery_address VARCHAR(255) NULL,
  buyer_note VARCHAR(300) NULL,
  status ENUM('pending','accepted','declined','completed','cancelled') NOT NULL DEFAULT 'pending',
  payment_status ENUM('unpaid','paid','refunded') NOT NULL DEFAULT 'unpaid',
  payment_method ENUM('cash','mpesa') NOT NULL DEFAULT 'cash',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_seller_status (seller_id, status),
  INDEX idx_buyer (buyer_id, status),
  INDEX idx_listing (listing_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3) Per-listing store extras (spec §7.8 optional fields) — 1:1 with
--    produce_listings.id (kept separate so no existing table is altered).
CREATE TABLE IF NOT EXISTS mp_listing_meta (
  listing_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  min_order_qty DECIMAL(10,2) NOT NULL DEFAULT 1,
  delivery_option ENUM('pickup','delivery','both') NOT NULL DEFAULT 'pickup',
  is_organic TINYINT(1) NOT NULL DEFAULT 0,
  views INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4) Extra listing photos (spec §6/§7.4) — produce_listings.image stays the
--    cover for compatibility; this table powers the detail gallery.
CREATE TABLE IF NOT EXISTS mp_listing_images (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  listing_id BIGINT UNSIGNED NOT NULL,
  image_url VARCHAR(255) NOT NULL,
  thumb_url VARCHAR(255) NULL,
  sort_order TINYINT NOT NULL DEFAULT 0,
  INDEX idx_listing (listing_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5) Reports / moderation (spec §14).
CREATE TABLE IF NOT EXISTS mp_reports (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  listing_id BIGINT UNSIGNED NOT NULL,
  reporter_id BIGINT UNSIGNED NOT NULL,
  reason VARCHAR(60) NOT NULL,
  details VARCHAR(300) NULL,
  status ENUM('open','reviewed','actioned') NOT NULL DEFAULT 'open',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_status (status),
  INDEX idx_listing (listing_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6) In-app notifications (spec §15 MVP): new order, order status changes.
CREATE TABLE IF NOT EXISTS mp_notifications (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  type VARCHAR(40) NOT NULL,
  message VARCHAR(255) NOT NULL,
  link VARCHAR(255) NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_user_read (user_id, is_read)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7) M-Pesa (Phase 2, spec §11): Daraja STK Push receipts. Created now so
--    the payment callback lands in a real table later; keys stay in env vars.
CREATE TABLE IF NOT EXISTS mp_payments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  merchant_request_id VARCHAR(64) NULL,
  checkout_request_id VARCHAR(64) NULL,
  mpesa_receipt_number VARCHAR(32) NULL,
  phone VARCHAR(20) NULL,
  amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  status ENUM('pending','success','failed') NOT NULL DEFAULT 'pending',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_order (order_id),
  INDEX idx_checkout (checkout_request_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8) Category top-up (spec §6 seed list) — idempotent via slug.
INSERT IGNORE INTO produce_categories (name, slug, description, color_hex, sort_order) VALUES
  ('Vegetables', 'vegetables', 'Leafy greens, tomatoes, onions, cabbage, kale and other vegetables.', '#0a8746', 2),
  ('Fruits', 'fruits', 'Mangoes, oranges, bananas, avocados, pineapples and other fruits.', '#0b9950', 3),
  ('Cereals & Grains', 'cereals-grains', 'Maize, wheat, rice, sorghum, millet and other cereal crops.', '#247a3b', 1),
  ('Legumes', 'legumes', 'Beans, green grams, groundnuts, pigeon peas and other pulses.', '#2f7a3a', 4),
  ('Tubers & Roots', 'tubers-roots', 'Potatoes, sweet potatoes, cassava, yams and arrowroot.', '#7a5c2e', 5),
  ('Dairy', 'dairy', 'Milk, yoghurt, cheese and other dairy produce.', '#3d6e8f', 6),
  ('Eggs & Poultry', 'eggs-poultry', 'Chicken, eggs, ducks and other poultry products.', '#8f6b3d', 7),
  ('Livestock', 'livestock', 'Cattle, goats, sheep and other live animals.', '#6b4f2e', 8),
  ('Fish', 'fish', 'Fresh and dried fish from farms and lakes.', '#2e6b7a', 9),
  ('Honey', 'honey', 'Raw and processed honey and bee products.', '#a5771b', 10),
  ('Herbs & Spices', 'herbs-spices', 'Coriander, chillies, garlic, ginger, mint and spices.', '#4b7a2e', 11),
  ('Seeds & Seedlings', 'seeds-seedlings', 'Certified seeds, seedlings, cuttings and planting material.', '#247a3b', 12),
  ('Flowers', 'flowers', 'Cut flowers, ornamentals and seedlings.', '#8f3d6e', 13),
  ('Farm Inputs', 'farm-inputs', 'Fertilizers, tools, irrigation equipment and other inputs.', '#5c5c5c', 14);
