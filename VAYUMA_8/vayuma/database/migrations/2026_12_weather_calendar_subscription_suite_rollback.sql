-- =============================================================================
-- VAYUMA · Rollback Script for 2026_12_weather_calendar_subscription_suite.sql
-- Target:  TiDB Cloud & MySQL 8.0+
-- Safety:  Drops ONLY the additive suite tables created by the 2026_12 suite
--          migration. Never drops user_subscriptions trial columns because
--          those belong to VAYUMA's core commercial billing engine.
-- =============================================================================

USE vayuma_db;

SET NAMES utf8mb4;

DROP TABLE IF EXISTS farm_activity_recommendations;
DROP TABLE IF EXISTS farm_event_reminders;
DROP TABLE IF EXISTS farm_calendar_events;
DROP TABLE IF EXISTS farm_weather_cache;
