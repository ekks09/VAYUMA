-- Run ONCE in phpMyAdmin on vayuma_db
USE vayuma_db;

ALTER TABLE orders
    ADD COLUMN produce_listing_id INT NULL,
    ADD COLUMN seller_id INT NULL,
    ADD COLUMN quantity DECIMAL(10,2) NULL,
    ADD COLUMN unit VARCHAR(30) NULL,
    ADD COLUMN price_per_unit DECIMAL(10,2) NULL,
    ADD COLUMN total_amount DECIMAL(12,2) NULL,
    ADD COLUMN status ENUM('pending','accepted','rejected','cancelled','completed') NOT NULL DEFAULT 'pending';
CREATE INDEX idx_orders_produce_listing ON orders (produce_listing_id);
CREATE INDEX idx_orders_seller ON orders (seller_id);
CREATE INDEX idx_orders_buyer ON orders (buyer_id);
