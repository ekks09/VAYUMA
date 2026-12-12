-- VAYUMA Phase A — Season foundations.
-- Per-crop season columns on farm_crops plus the farm_sales and
-- farm_harvests tables. Fully idempotent: every statement checks first, so
-- the file is safe to run on fresh and existing databases alike. (The PHP
-- runtime also self-heals via lib/farm_season.php and lib/farm_sales.php,
-- so manual application is optional.)

-- farm_crops.variety — seed/breed variety name.
USE vayuma_db;

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farm_crops' AND column_name = 'variety');
SET @s := IF(@i = 0, 'ALTER TABLE farm_crops ADD COLUMN variety VARCHAR(120) NULL', 'SELECT "variety exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- farm_crops.acreage — allocated acreage for this enterprise.
SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farm_crops' AND column_name = 'acreage');
SET @s := IF(@i = 0, 'ALTER TABLE farm_crops ADD COLUMN acreage DECIMAL(10,4) NULL', 'SELECT "acreage exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- farm_crops.harvest_start — expected harvest window start.
SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farm_crops' AND column_name = 'harvest_start');
SET @s := IF(@i = 0, 'ALTER TABLE farm_crops ADD COLUMN harvest_start DATE NULL', 'SELECT "harvest_start exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- farm_crops.harvest_end — expected harvest window end.
SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farm_crops' AND column_name = 'harvest_end');
SET @s := IF(@i = 0, 'ALTER TABLE farm_crops ADD COLUMN harvest_end DATE NULL', 'SELECT "harvest_end exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- farm_crops.target_yield — target yield quantity.
SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farm_crops' AND column_name = 'target_yield');
SET @s := IF(@i = 0, 'ALTER TABLE farm_crops ADD COLUMN target_yield DECIMAL(12,2) NULL', 'SELECT "target_yield exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- farm_crops.target_yield_unit — kg, bags, tonnes, crates, litres or units.
SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farm_crops' AND column_name = 'target_yield_unit');
SET @s := IF(@i = 0, 'ALTER TABLE farm_crops ADD COLUMN target_yield_unit VARCHAR(12) NULL', 'SELECT "target_yield_unit exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- farm_sales — recorded income (mirrors farm_expenses conventions).
CREATE TABLE IF NOT EXISTS farm_sales (
    id INT NOT NULL AUTO_INCREMENT,
    farm_id INT NOT NULL,
    user_id INT NOT NULL,
    crop_id INT NULL,
    plot_id INT NULL,
    sale_category ENUM("produce","livestock","other") NOT NULL DEFAULT "produce",
    sale_name VARCHAR(120) NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    currency VARCHAR(8) NOT NULL DEFAULT "KES",
    quantity DECIMAL(12,2) NULL,
    quantity_unit VARCHAR(12) NULL,
    sale_date DATE NOT NULL,
    notes TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_sale_farm (farm_id),
    KEY idx_sale_user (user_id),
    KEY idx_sale_date (sale_date),
    KEY idx_sale_category (sale_category),
    CONSTRAINT fk_sale_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE,
    CONSTRAINT fk_sale_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_sale_crop FOREIGN KEY (crop_id) REFERENCES farm_crops(id) ON DELETE SET NULL,
    CONSTRAINT fk_sale_plot FOREIGN KEY (plot_id) REFERENCES farm_plots(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- farm_harvests — harvest yield log per crop.
CREATE TABLE IF NOT EXISTS farm_harvests (
    id INT NOT NULL AUTO_INCREMENT,
    farm_id INT NOT NULL,
    user_id INT NOT NULL,
    crop_id INT NULL,
    plot_id INT NULL,
    quantity DECIMAL(12,2) NOT NULL,
    quantity_unit VARCHAR(12) NOT NULL,
    harvest_date DATE NOT NULL,
    notes TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_harvest_farm (farm_id),
    KEY idx_harvest_user (user_id),
    KEY idx_harvest_crop (crop_id),
    KEY idx_harvest_date (harvest_date),
    CONSTRAINT fk_harvest_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE,
    CONSTRAINT fk_harvest_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_harvest_crop FOREIGN KEY (crop_id) REFERENCES farm_crops(id) ON DELETE SET NULL,
    CONSTRAINT fk_harvest_plot FOREIGN KEY (plot_id) REFERENCES farm_plots(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
