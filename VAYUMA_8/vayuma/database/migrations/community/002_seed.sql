-- =============================================================================
-- VAYUMA COMMUNITY REBUILD — 002: seed the 15 circles + official profile
-- Idempotent: safe to re-run. Slug is the circle PK, so ON DUPLICATE KEY UPDATE
-- only refreshes name/description/accent/rules — it never duplicates rows.
-- Never inserts into `users`: @Vayuma_VC is a community_profiles row with
-- user_id = NULL (spec §6).
-- =============================================================================

USE vayuma_db;

SET NAMES utf8mb4;

INSERT INTO community_circles (slug, name, description, accent, rules_json, sort_order) VALUES
('maize','Maize','Planting, top-dressing, pests and harvest for mahindi.','#FBBF24','["Share what you have actually tried on your shamba.","Name the variety and the stage (weeks after planting).","Read the label before using any chemical.","No selling or phone numbers in posts."]',10),
('dairy','Dairy','Maziwa: feeding, breeds, milk hygiene and coops.','#60A5FA','["Say the breed and litres if you are asking about milk.","Feed and drug advice must mention the label or a vet.","Never post another farmer''s photo without permission."]',20),
('poultry','Poultry','Kienyeji and layers: brooding, feeds, vaccination.','#FB923C','["Give the age of the birds in every question.","Vaccination dates must come from a real schedule.","No fake remedies — say if you are not sure."]',30),
('livestock','Goats, Sheep, Pigs & Beef','Breeds, grazing, housing and health.','#F59E0B','["State the animal type, age and weight where it matters.","Health claims need a vet or a cited source.","Be respectful in disagreements."]',40),
('potatoes','Potatoes','Seed, spacing, blight and storage for Irish potatoes.','#C4B5FD','["Certified seed only — say where you got yours.","Include altitude or county when it matters.","No selling in posts."]',50),
('legumes','Beans & Legumes','Beans, groundnuts, pigeon peas and soil fertility.','#F9A8D4','["One practice per post.","Numbers (kg, spacing) must be things you used.","Help beginners without ridicule."]',60),
('vegetables','Vegetables','Onions, tomatoes, sukuma and kitchen gardens.','#4ADE80','["Photos help — one clear photo of the problem.","Use only PCPB-registered products.","Do not post other people''s photos."]',70),
('fruits','Fruits','Mangoes, avocados, bananas and citrus.','#FDA4AF','["Say the variety and stage (flowering, fruiting).","Post-harvest tips must be practical for smallholders.","No brand pushing."]',80),
('cash-crops','Coffee, Tea & Cash Crops','Coffee, tea, pyrethrum and macadamia.','#A3E635','["Quality and timing matter — be specific.","Cooperative and price talk goes to r/market.","Share what actually worked."]',90),
('pests','Pests & Diseases','Scouting, identification and safe control.','#F87171','["A photo of the damage is worth a hundred words.","Name products only if PCPB-registered, and always say read the label.","When unsure, ask your county extension officer."]',100),
('soil','Soil & Fertilizer','Soil tests, manure, lime and fertiliser placement.','#D6A67A','["Say what your soil test showed before asking for rates.","Rates depend on soil — never copy blindly.","Gypsum, lime and fertiliser advice must cite a source or your own test."]',110),
('irrigation','Irrigation & Water','Drip, furrow, water pans and scheduling.','#22D3EE','["Give plot size when asking about water.","Costs must be real quotes you received.","Help with sizing, do not sell."]',120),
('weather','Weather & Seasons','Rain forecasts, planting windows and dry spells.','#38BDF8','["Forecasts must link or cite Kenya Met Department.","Share how you prepared, not just the forecast.","No doom-mongering."]',130),
('market','Market & Prices','Prices, buyers, storage and transport.','#FACC15','["Never send money before you see the produce.","Always say the county and the date of the price.","No phone numbers until your account is 3 days old."]',140),
('fish-bees','Fish & Bees','Fish ponds, beekeeping and honey handling.','#2DD4BF','["Say the scale (number of hives, pond size).","Harvest and handling tips must be safe.","No selling in posts."]',150)
ON DUPLICATE KEY UPDATE
  name = VALUES(name),
  description = VALUES(description),
  accent = VALUES(accent),
  rules_json = VALUES(rules_json),
  sort_order = VALUES(sort_order);

-- Official account: separate profile row, NEVER a users row (spec §6).
INSERT INTO community_profiles (user_id, handle, handle_lc, display_name, bio, county, is_official, onboarded_at)
SELECT NULL,'Vayuma_VC','vayuma_vc','Vayuma Agronomist',
 'Practical Kenyan farming guides adapted from open research by KALRO, ILRI, CIMMYT and icipe. Always check your county extension officer for local advice.',
 'Nairobi',1,NOW()
WHERE NOT EXISTS (SELECT 1 FROM community_profiles WHERE handle_lc='vayuma_vc');

-- Counter sanity: member_count stays 0 until real joins; never fabricate members.
-- Verification (spec §13.3 style):
SELECT COUNT(*) AS circles_seeded FROM community_circles;                    -- expect 15
SELECT id, handle, is_official FROM community_profiles WHERE handle_lc='vayuma_vc';  -- 1 row, user_id NULL
