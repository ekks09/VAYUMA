-- VAYUMA — 2026-12-11 agri store category catalog.
--
-- The marketplace is rebuilt as a Kilimall/Jumia-style online store whose
-- categories match ALL agricultural practices — not just produce. The
-- produce categories from categories.sql stay (cereals, vegetables, fruits,
-- livestock, roots, legumes, oil crops, spices) and the farm-input and
-- service practices join them: fertilizers, seeds, agrochemicals, animal
-- feed, veterinary medicines, tools & equipment, irrigation, soil &
-- compost and packaging. Idempotent: keyed on the unique slug.

USE vayuma_db;

INSERT INTO produce_categories (name, slug, description, color_hex, sort_order) VALUES
  ('Fertilizers', 'fertilizers', 'DAP, CAN, NPK, organic manure and other soil nutrients.', '#7a5c2e', 10),
  ('Seeds & Seedlings', 'seeds-seedlings', 'Certified seeds, seedlings, cuttings and planting material.', '#247a3b', 11),
  ('Agrochemicals', 'agrochemicals', 'Pesticides, herbicides, fungicides and crop protection.', '#8a2f2f', 12),
  ('Animal Feed', 'animal-feed', 'Dairy meal, poultry feed, mineral blocks and supplements.', '#5d6e2e', 13),
  ('Veterinary & Medicines', 'veterinary-medicines', 'Vaccines, dewormers, antibiotics and animal health supplies.', '#2f5d8a', 14),
  ('Farm Tools & Equipment', 'farm-tools-equipment', 'Sprayers, hoes, power tillers, milking gear and machinery.', '#4a4a52', 15),
  ('Irrigation & Water', 'irrigation-water', 'Drip kits, pumps, pipes, tanks and water harvesting.', '#2e7d8a', 16),
  ('Soil & Compost', 'soil-compost', 'Compost, lime, gypsum, grow media and soil conditioners.', '#6b4f2e', 17),
  ('Packaging & Storage', 'packaging-storage', 'Bags, crates, cold storage and post-harvest supplies.', '#7a5c2e', 18)
ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description),
  color_hex = VALUES(color_hex), sort_order = VALUES(sort_order);
