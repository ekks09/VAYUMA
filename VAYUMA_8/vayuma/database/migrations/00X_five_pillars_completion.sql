-- ============================================================================
-- VAYUMA TRIX — Five Pillars Completion Migration
-- Idempotent (MySQL / TiDB Cloud compatible).
-- Pillar 1: role-native onboarding state
-- Pillar 3: community trust (reputation, endorsements, produce provenance)
-- Pillar 4: predictive intelligence alerts
-- Pillar 5: emotional design milestones
-- ============================================================================

-- ---------------------------------------------------------------------------
-- 1. Role-aware onboarding state (Pillar 1)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS user_onboarding_state (
  id                  BIGINT       NOT NULL AUTO_INCREMENT,
  user_id             INT          NOT NULL,
  role                VARCHAR(60)  NOT NULL,
  current_step        VARCHAR(80)  NOT NULL DEFAULT 'start',
  completed_steps     TEXT         NULL,
  skipped_steps       TEXT         NULL,
  completion_percent  TINYINT      NOT NULL DEFAULT 0,
  status              ENUM('not_started','in_progress','completed') NOT NULL DEFAULT 'not_started',
  updated_at          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  created_at          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_onboarding_user (user_id, role),
  KEY idx_onboarding_role (role, status),
  CONSTRAINT fk_onboarding_user FOREIGN KEY (user_id)
    REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 2. Stakeholder reputation & delivery reliability (Pillar 3)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS stakeholder_reputation (
  id                     BIGINT         NOT NULL AUTO_INCREMENT,
  user_id                INT            NOT NULL,
  overall_score          DECIMAL(5,2)   NOT NULL DEFAULT 0.00,
  delivery_reliability_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  transaction_count      INT            NOT NULL DEFAULT 0,
  dispute_rate           DECIMAL(5,2)   NOT NULL DEFAULT 0.00,
  last_calculated_at     DATETIME       NULL,
  created_at             TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at             TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_reputation_user (user_id),
  KEY idx_reputation_score (overall_score),
  CONSTRAINT fk_reputation_user FOREIGN KEY (user_id)
    REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 3. Cooperative endorsements (Pillar 3)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS cooperative_endorsements (
  id                BIGINT       NOT NULL AUTO_INCREMENT,
  cooperative_id    INT          NOT NULL,
  endorsed_user_id  INT          NOT NULL,
  endorsement_type  VARCHAR(60)  NOT NULL DEFAULT 'trusted_partner',
  notes             VARCHAR(255) NULL,
  status            ENUM('active','revoked') NOT NULL DEFAULT 'active',
  created_at        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_endorsement (cooperative_id, endorsed_user_id, endorsement_type),
  KEY idx_endorsement_user (endorsed_user_id, status),
  KEY idx_endorsement_coop (cooperative_id, status),
  CONSTRAINT fk_endorsement_coop FOREIGN KEY (cooperative_id)
    REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_endorsement_user FOREIGN KEY (endorsed_user_id)
    REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 4. Verified produce provenance records (Pillar 3)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS produce_provenance_records (
  id                 BIGINT       NOT NULL AUTO_INCREMENT,
  batch_code         VARCHAR(40)  NOT NULL,
  farmer_id          INT          NOT NULL,
  crop_type          VARCHAR(80)  NOT NULL,
  harvest_date       DATE         NULL,
  farm_location      VARCHAR(150) NULL,
  input_logs_json    TEXT         NULL,
  verification_hash  CHAR(64)     NULL,
  status             ENUM('pending','verified','rejected') NOT NULL DEFAULT 'pending',
  created_at         TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_provenance_batch (batch_code),
  KEY idx_provenance_farmer (farmer_id, status),
  KEY idx_provenance_crop (crop_type),
  CONSTRAINT fk_provenance_farmer FOREIGN KEY (farmer_id)
    REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 5. Predictive alerts (Pillar 4)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS predictive_alerts (
  id                      BIGINT       NOT NULL AUTO_INCREMENT,
  user_id                 INT          NOT NULL,
  region                  VARCHAR(100) NULL,
  crop_type               VARCHAR(80)  NULL,
  alert_category          ENUM('pest_risk','yield_prediction','market_price','rainfall_risk','disease_outbreak') NOT NULL,
  severity                ENUM('low','medium','high') NOT NULL DEFAULT 'medium',
  prediction_payload_json TEXT         NULL,
  valid_until             DATETIME     NULL,
  is_dismissed            TINYINT(1)   NOT NULL DEFAULT 0,
  created_at              TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_predictive_user (user_id, is_dismissed, created_at),
  KEY idx_predictive_category (alert_category, severity),
  CONSTRAINT fk_predictive_user FOREIGN KEY (user_id)
    REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 6. Farm milestones (Pillar 5)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS farm_milestones (
  id                 BIGINT       NOT NULL AUTO_INCREMENT,
  user_id            INT          NOT NULL,
  milestone_type     VARCHAR(80)  NOT NULL,
  metric_value       DECIMAL(12,2) NULL,
  comparison_baseline DECIMAL(12,2) NULL,
  headline_text      VARCHAR(255) NOT NULL,
  celebrated_at      DATETIME     NULL,
  created_at         TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_milestones_user (user_id, created_at),
  KEY idx_milestones_type (milestone_type),
  CONSTRAINT fk_milestones_user FOREIGN KEY (user_id)
    REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
