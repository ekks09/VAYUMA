-- ============================================================================
-- VAYUMA — Rollback for 2026_12_farm_intelligence.sql (TiDB / MySQL).
-- Drops the six intelligence tables in reverse dependency order. Run with:
-- php run_migration.php database/migrations/2026_12_farm_intelligence_rollback.sql
-- ============================================================================

USE vayuma_db;

DROP TABLE IF EXISTS intelligence_feedback_events;
DROP TABLE IF EXISTS intelligence_nudges;
DROP TABLE IF EXISTS daily_farm_todos;
DROP TABLE IF EXISTS agronomy_checklist_rules;
DROP TABLE IF EXISTS enterprise_stage_states;
DROP TABLE IF EXISTS farmer_intelligence_profiles;
