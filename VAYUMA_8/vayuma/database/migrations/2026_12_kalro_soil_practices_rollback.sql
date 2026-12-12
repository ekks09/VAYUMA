-- Rollback for 2026_12_kalro_soil_practices.sql
-- Removes only the seed slugs introduced by that migration, and only when the
-- row is still in its original seeded state (version = 1 and not edited).
-- Admin-edited rows are kept: their revision history belongs to the platform.

USE vayuma_db;

DELETE FROM agro_knowledge_records
WHERE version = 1
  AND slug IN (
    'soil-testing-ph', 'soil-organic-matter', 'conservation-agriculture',
    'soil-water-conservation', 'daily-field-routine', 'weed-management-timing',
    'spray-discipline', 'irrigation-scheduling', 'postharvest-hygiene',
    'farm-records-review', 'dairy-feeding-water', 'poultry-biosecurity',
    'kitchen-garden-year-round', 'climate-smart-smallholder'
  );
