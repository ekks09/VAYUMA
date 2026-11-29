-- VAYUMA consolidated TiDB schema review and repeatable additions.
-- MANUAL ONLY: select the intended database and back it up first. Never run blindly.
-- Review the first result sets before continuing. DDL commits independently; stop on error.
-- IF NOT EXISTS avoids repeat creation, but does not repair or validate existing schemas.
-- Existing incompatible tables, columns, indexes or foreign keys require individual review.
-- users.id must be INT; identity generated columns and unique indexes are delivered by 15_account_signup_tidb_READY.sql. Do not apply the identity/onboarding blocks here as a substitute.
-- Password recovery uses the separate review-only schema 14_password_recovery_REVIEW.sql; it is not created by this script.
USE `vayuma_db`;
SELECT DATABASE() AS selected_database, VERSION() AS tidb_version;
SELECT table_name, table_type FROM information_schema.tables
 WHERE table_schema=DATABASE() AND table_name IN ('users','ai_daily_usage','user_avatars','soil_test_records','onboarding_records','onboarding_phone_locks','onboarding_unlock_limits') ORDER BY table_name;
SELECT table_name, column_name, column_type, is_nullable, column_default, extra, generation_expression
 FROM information_schema.columns WHERE table_schema=DATABASE()
 AND table_name IN ('users','ai_daily_usage','user_avatars','soil_test_records','onboarding_records','onboarding_phone_locks','onboarding_unlock_limits') ORDER BY table_name, ordinal_position;
SELECT table_name, index_name, non_unique, seq_in_index, column_name
 FROM information_schema.statistics WHERE table_schema=DATABASE()
 AND table_name IN ('users','ai_daily_usage','user_avatars','soil_test_records','onboarding_records','onboarding_phone_locks','onboarding_unlock_limits') ORDER BY table_name,index_name,seq_in_index;
SELECT table_name, constraint_name, constraint_type FROM information_schema.table_constraints
 WHERE table_schema=DATABASE() AND table_name IN ('user_avatars','soil_test_records','ai_daily_usage','onboarding_records','onboarding_unlock_limits') ORDER BY table_name,constraint_name;
-- Legacy phone rows containing dots need review. This query reads the source
-- column so it is safe before migration 15 adds phone_identity. No identities are printed.
SELECT COUNT(*) AS legacy_phone_rows_with_dots FROM users WHERE phone LIKE '%.%';
-- Confirm selected_database and compatibility above BEFORE continuing.
ALTER TABLE users ADD COLUMN IF NOT EXISTS avatar_url VARCHAR(255) NULL;
CREATE TABLE IF NOT EXISTS user_avatars (
 user_id INT NOT NULL PRIMARY KEY, jpeg_bytes MEDIUMBLOB NOT NULL,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 CONSTRAINT fk_user_avatars_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS soil_test_records (
 id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL,
 sample_date DATE NOT NULL, location VARCHAR(160) NOT NULL, depth_cm DECIMAL(6,2) NOT NULL,
 laboratory VARCHAR(160) NOT NULL, method VARCHAR(255) NOT NULL, results_json TEXT NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX idx_soil_records_user_date (user_id,sample_date),
 CONSTRAINT fk_soil_record_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS ai_daily_usage (
 user_id INT NOT NULL, usage_date DATE NOT NULL, request_count INT NOT NULL DEFAULT 0,
 PRIMARY KEY (user_id,usage_date),
 CONSTRAINT fk_ai_usage_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
-- Onboarding schema is owned by 15_account_signup_tidb_READY.sql. Do not
-- duplicate it here. Run 15 before enabling VAYUMA_ONBOARDING_ENABLED, then
-- inspect the resulting columns, indexes and foreign keys below.
-- An existing table is not automatically given missing foreign keys or other indexes.
-- Check the actual resulting shapes; IF NOT EXISTS never verifies an existing definition.
SELECT table_name, column_name, column_type, is_nullable, extra
 FROM information_schema.columns WHERE table_schema=DATABASE()
 AND table_name IN ('users','ai_daily_usage','user_avatars','soil_test_records','onboarding_records','onboarding_phone_locks','onboarding_unlock_limits') ORDER BY table_name,ordinal_position;
SELECT table_name,index_name,non_unique,seq_in_index,column_name FROM information_schema.statistics
 WHERE table_schema=DATABASE() AND table_name IN ('users','ai_daily_usage','user_avatars','soil_test_records','onboarding_records','onboarding_phone_locks','onboarding_unlock_limits') ORDER BY table_name,index_name,seq_in_index;
