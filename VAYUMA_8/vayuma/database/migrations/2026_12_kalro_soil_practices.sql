-- ============================================================================
-- VAYUMA — KALRO-aligned soil intelligence & day-to-day practice knowledge.
--
-- Extends the agro_knowledge_records seed set with cross-crop records that
-- apply to ALL Kenyan cultivations: soil management, daily farm practices,
-- livestock routine, and smallholder climate-smart agriculture.
--
-- Ingestion policy (docs/ai_knowledge_ingestion_governance.md): every row is a
-- curated summary written for VAYUMA — not copied source text — carrying an
-- explicit source institution, document pointer, URL and verification status.
-- KALRO = Kenya Agricultural and Livestock Research Organization (kalro.org,
-- keep.kalro.org institutional repository, navcdp.kalro.org). Admins edit
-- these via admin_agro_knowledge.php; edits create revisions and INSERT IGNORE
-- never overwrites them. Idempotent: safe to re-run.
-- ============================================================================

INSERT IGNORE INTO agro_knowledge_records
  (slug, title, category, crop_name, crop_category, growth_stage, agroecological_context,
   content, recommendation, prerequisites, warnings, source_institution, source_document,
   source_url, source_date, verification_status, version)
VALUES

-- ---------------------------------------------------------------- soil (4) --
('soil-testing-ph', 'Soil testing and pH management (Kenya)', 'soil', NULL, NULL, NULL, 'Kenya highland and lowland farms',
 'Soil testing is the starting point of soil intelligence: a soil sample sent to an accredited laboratory (or county/NARL office) reveals pH and available nutrients that no calendar can guess. In Kenya many highland soils are acidic (pH below 5.5), which locks up phosphorus and aluminium toxicity even when fertiliser is applied. Lime (dolomite or agricultural lime) corrects acidity gradually; corrective rates depend on the buffer pH of the soil, so apply only from test results. Re-test every 2-3 seasons.',
 'Take a composite soil sample (10-15 sub-samples across the field, 0-20 cm depth) before the season, and let the pH result decide whether lime is needed before any fertiliser plan.',
 'A clean spade, clean bucket and a labelled sample; contact your county extension office or an accredited lab for sampling and interpretation support.',
 'Do not apply lime or fertiliser rates copied from another farm; rates depend on your soil test, crop and local guidance.',
 'KALRO-cited Kenyan soil fertility extension guidance', 'KALRO soil fertility and fertiliser use extension guidance',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

('soil-organic-matter', 'Building soil organic matter with manure and compost', 'soil', NULL, NULL, NULL, 'All Kenyan agro-ecological zones',
 'Soil organic matter is the foundation of soil health: it improves water holding, nutrient supply, and root growth, especially on sandy or degraded soils. Well-decomposed farmyard manure and compost are the cheapest sources for most smallholders. Apply manure during land preparation or as a top-dress mulch placement, and always let it decompose first — fresh manure can burn seedlings and introduce weed seeds. Green manure crops (e.g., desmodium, lablab, mucuna) and retaining crop residues build organic matter while fixing or recycling nitrogen.',
 'Plan one organic-matter input per season (compost, well-decomposed manure, or a green manure/rotation crop) and keep soil covered with residue mulch between seasons.',
 'A compost pit or manure store sited away from the water source; basic hygiene (gloves) when handling manure.',
 'Never apply fresh poultry manure directly to seedlings; it is strong and can scorch roots. Keep manure away from wells and streams.',
 'KALRO-cited Kenyan extension guidance', 'KALRO/FAO integrated soil fertility management guidance',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

('conservation-agriculture', 'Conservation agriculture: minimum tillage, mulch, rotation', 'soil', NULL, NULL, NULL, 'Medium to semi-arid Kenya',
 'Conservation agriculture (CA), promoted in Kenya through KALRO and partner programmes, rests on three linked practices: minimum soil disturbance (rip or plant into previous stubble instead of repeated ploughing), permanent organic soil cover (residue mulch or cover crops), and crop rotation with legumes. On smallholder farms CA reduces erosion and runoff, builds organic matter, and buffers crops in dry spells because mulched soil loses far less moisture. Benefits build over several seasons rather than one.',
 'Start with one plot: plant into rip-lines, leave 30%+ residue cover, and rotate cereals with a legume each season.',
 'A ripping tool or planting hoe; agreement with livestock owners if crop residues are normally grazed (plan an alternative fodder source).',
 'Minimum tillage with poor weed control in the first season can raise weed pressure; plan a weeding round soon after planting.',
 'KALRO', 'KALRO conservation agriculture extension guidance (KALRO-CA programme)',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

('soil-water-conservation', 'Water harvesting and erosion control for smallholders', 'soil', NULL, NULL, NULL, 'Sloping and semi-arid farms',
 'On sloping or semi-arid land, water that runs off is both lost moisture and lost soil. Simple structures — contour bunds and fanya-juu terraces, tied ridges, mulch cover, and small water-harvesting pans — slow runoff so water soaks in and soil stays put. Fanya-juu (throw soil uphill to form a terrace riser) is widely used in Kenyan highlands; tied ridging helps in dryland maize. Zai pits and planting basins concentrate scarce rain at the root zone in very dry areas.',
 'Match the structure to the slope: contours and fanya-juu on slopes, tied ridges on flat dryland fields, mulch everywhere; maintain structures before each rainy season.',
 'Labour for bund/terrace maintenance; basic training from extension on contour alignment.',
 'Poorly aligned terraces can concentrate water and cause gullies; never divert large flows onto a neighbour''s shamba.',
 'KALRO-cited Kenyan extension guidance', 'KALRO soil and water conservation guidance',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

-- ------------------------------------------------------ day-to-day (6) --
('daily-field-routine', 'The daily farm walk: a scouting routine for every crop', 'practice', NULL, NULL, NULL, 'All Kenyan cultivations',
 'A short daily walk through the shamba is the cheapest intelligence tool in farming. Walk at the same time each morning and look, in order: crop colour and height changes, leaf damage or spots (check undersides), pests and beneficial insects, soil moisture at finger depth, weed flushes, and fence/water-point condition. Morning is best because night-active pests and fresh damage are visible, and sprays (if any) dry safely. Small problems found early are cheap; the same problems found a week later are expensive.',
 'Give every plot 5-10 minutes each morning with a notebook or the VAYUMA daily plan; record anything unusual and check it again the next day.',
 'A notebook or the VAYUMA daily plan; knowing each plot''s normal appearance so changes stand out.',
 'Do not wait for visible damage across the whole field before acting; by then yield is already lost.',
 'KALRO-cited Kenyan extension guidance', 'KALRO integrated pest management extension guidance',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

('weed-management-timing', 'Weed management timing (all crops)', 'practice', NULL, NULL, NULL, 'All Kenyan cultivations',
 'Weeds compete hardest while crops are young: the first 3-6 weeks after emergence decide most of the yield loss from weeds. Plan at least one clean weeding round in that window (hand-hoe, ox-plough, or herbicide label-cleared for the crop), and a second before canopy closure. Weeding after rain, while soil is moist, pulls roots out completely; weeding dry soil leaves regrowth. Keep field edges and bunds clean — they seed the whole plot.',
 'Schedule the first weeding within 2-3 weeks of emergence and a second before the crop closes; weed edges with the field.',
 'Labour or equipment planned in advance for the critical window; a sharp hoe or cleared herbicide with its label.',
 'Never spray herbicide in wind or without a shield near young crops; follow the product label exactly.',
 'KALRO-cited Kenyan extension guidance', 'Kenyan weed management extension guidance',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

('spray-discipline', 'Spray discipline: windows, calibration, buffers, re-entry', 'practice', NULL, NULL, NULL, 'All Kenyan cultivations',
 'Safe, effective spraying follows routine: spray in the cool early morning or late evening when winds are calm (below about 15 km/h) and bees are less active; never spray before expected rain; calibrate the knapsack (know litres per plot at walking speed); mix only what you need; wear gloves, mask and long sleeves; keep a buffer strip from water points and homesteads; observe the pre-harvest interval on the label before harvest; and lock chemicals away from children and food. Spray records should note date, product, plot, pest and rate.',
 'Before every spray: check the wind, the rain forecast (use the VAYUMA spray weather check), the label rate, and your protective clothing; record the spray afterwards.',
 'A calibrated sprayer, protective clothing, the product label, and the VAYUMA weather check for the spray window.',
 'Pesticide poisoning is a real risk: never eat, drink or smoke while spraying; wash thoroughly afterwards; seek medical help immediately if anyone feels dizzy or nauseous after spraying.',
 'KALRO-cited Kenyan extension guidance', 'KALRO/FAO pesticide safety and IPM guidance (extends VAYUMA chemical-safety-general)',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

('irrigation-scheduling', 'Irrigation scheduling from soil moisture and forecast', 'practice', NULL, NULL, NULL, 'Irrigated and kitchen-garden plots',
 'Irrigation intelligence is simple to practise: water when the root zone needs it, not on a fixed calendar. Push a finger or stick 5-10 cm into the soil near the root zone: if it is still moist, skip the round; if dry, water slowly and deeply so moisture reaches the roots. Check the forecast first — skip a round when meaningful rain is expected, and irrigate early morning or late evening to cut evaporation. Mulched beds need far less water.',
 'Base each irrigation round on a soil-moisture feel test plus the VAYUMA rain forecast; prefer deep, less-frequent watering over light daily sprinkles.',
 'A water source, watering can or hose with a gentle flow, and mulch for beds.',
 'Waterlogging invites root disease; never leave plants standing in stagnant water.',
 'VAYUMA (KALRO-aligned practice)', 'VAYUMA irrigation practice guidance',
 'https://www.kalro.org/', NULL, 'vayuma_authored', 1),

('postharvest-hygiene', 'Postharvest hygiene and handling (all produce)', 'practice', NULL, NULL, NULL, 'All Kenyan cultivations',
 'Much of a season''s income is lost after harvest. Universal rules: harvest into clean, dry containers (never onto bare soil), handle produce gently to avoid bruises that rot, sort out damaged items immediately, dry grains and pulses thoroughly before storage (maize to about 13% moisture), and store on pallets or shelves against a dry, ventilated wall — not on the floor. Keep stores clean, inspect them weekly, and rotate old stock out first. For fresh produce, harvest in the cool morning and market the same day where possible.',
 'Adopt a clean-container rule and a drying-to-target step for every harvest; inspect stores weekly.',
 'Dry storage space, clean crates or sacks, and a moisture checker or proven drying practice for grain.',
 'Damp grain stored even for a few days can develop aflatoxin, which is a serious health hazard and may be rejected at market.',
 'KALRO-cited Kenyan extension guidance', 'KALRO postharvest and aflatoxin management guidance',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

('farm-records-review', 'Farm records and the season review routine', 'practice', NULL, NULL, NULL, 'All Kenyan cultivations',
 'Record-keeping is farm intelligence that compounds: note each operation (date, plot, activity, input, cost), each sale (buyer, quantity, price), and each rainfall or irrigation event. At the end of every season, review three questions with the records: which plot gave the best margin, which input or timing made the difference, and what will I change next season. Simple notebooks work; VAYUMA keeps expenses, sales and activities for you.',
 'Update your records weekly (activities, inputs, sales) and hold one season-review hour after each harvest.',
 'A notebook or VAYUMA account; ten honest minutes a week.',
 'Estimating from memory at season end consistently misleads; record at the moment it happens.',
 'VAYUMA', 'VAYUMA farm management guidance',
 'crop_calendar.php', NULL, 'vayuma_authored', 1),

-- ------------------------------------------------------- livestock (2) --
('dairy-feeding-water', 'Dairy feeding and water routine (Kenya)', 'livestock', NULL, 'livestock', NULL, 'Kenya dairy smallholders',
 'Milk is made at the feeding trough: a dairy cow needs a balanced ration (roughly 60-70% forage such as Napier, Boma Rhodes or silage, with concentrate for high yielders), clean water freely available (a milking cow drinks 40-80 litres a day, more in hot weather), and mineral supplementation where local deficiencies are known. Feed at consistent times, offer forage in a clean rack or trough (not the ground), and adjust concentrate to milk yield per the advice of your extension or cooperative. Record daily milk yield — it is the quickest signal that feeding or health has changed.',
 'Keep feeding and milking times consistent, provide water at all times, and track daily milk yield alongside feed changes.',
 'Reliable forage production or supply, clean water, and a feeding record.',
 'Sudden feed changes upset the rumen and drop milk yield; change rations gradually. Never feed mouldy forage — it can abort cows.',
 'KALRO-cited Kenyan livestock extension guidance', 'KALRO livestock (dairy) extension guidance',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

('poultry-biosecurity', 'Poultry biosecurity daily routine (Kenya)', 'livestock', NULL, 'livestock', NULL, 'Kenya poultry keepers',
 'Poultry flocks are protected by daily routine, not by medicine after an outbreak: keep houses clean and dry with litter changed regularly, control visitors and footbaths at the house entrance, isolate any sick or new bird for at least two weeks before joining the flock, vaccinate against Newcastle disease on schedule (the vaccine is cheap and widely available in Kenya), provide clean water and feed off the ground, and dispose of dead birds by deep burial — never in the open. Wash hands and change clothes/shoes after visiting other flocks or markets.',
 'Run the daily check (feed, water, droppings, bird behaviour), isolate new or sick birds immediately, and keep the vaccination schedule current.',
 'A separate isolation pen, foot dip or dedicated shoes for the house, and a vaccination calendar.',
 'Newcastle disease can kill a whole flock within days; vaccinate before the risky seasons and never sell or move sick birds.',
 'KALRO-cited Kenyan livestock extension guidance', 'KALRO livestock (poultry) extension guidance',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

-- ------------------------------------------------- agriculture life (3) --
('kitchen-garden-year-round', 'The year-round kitchen garden', 'practice', NULL, NULL, NULL, 'Homestead kitchen gardens',
 'A small kitchen garden stabilises family nutrition and cash flow across the year. Rotate beds of sukuma wiki (collard greens), spinach, traditional leafy vegetables, tomato, onion and carrot; interplant quick crops (radish, amaranth) between slower ones; compost kitchen waste into the beds; water consistently and mulch heavily; and sow small rounds every 2-3 weeks rather than one big planting so harvests never stop. Indigenous vegetables (managu, terere, saga) are nutritious, drought-tolerant and fetch good prices in many markets.',
 'Split the garden into beds, sow a small round every few weeks, mulch, and feed the beds with compost rather than buying fertiliser for greens.',
 'A fenced plot near the kitchen water source; seed of mixed vegetables; compost space.',
 'Keep manure and compost handling hygienic; wash vegetables with clean water before eating, especially where the garden is near livestock.',
 'KALRO-cited Kenyan horticulture extension guidance', 'KALRO horticulture (vegetables) extension guidance',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1),

('climate-smart-smallholder', 'Climate-smart practice set for Kenyan smallholders', 'general', NULL, NULL, NULL, 'All Kenyan agro-ecological zones',
 'Climate-smart farming for Kenyan smallholders is a stack of low-cost practices that work together: early-maturing and drought-tolerant varieties matched to the area, planting on time with the first reliable rains, soil cover and conservation agriculture to hold moisture, water harvesting on slopes and drylands, diversified enterprises (crops plus a small livestock or poultry component) to spread risk, and using seasonal forecasts as planning input rather than certainty. KALRO research stations and county extension offices advise on varieties and practices suited to each zone.',
 'Choose varieties for your zone and season length, plant with the first reliable rains, keep soil covered, and use the VAYUMA forecast and advisories as planning inputs each week.',
 'Access to certified seed of zone-suiting varieties; contact with your county extension office or nearest KALRO centre.',
 'Seasonal forecasts are probabilities, not promises; never commit the whole season on one forecast.',
 'KALRO / FAO-cited Kenyan guidance', 'KALRO climate-smart agriculture guidance; FAO Kenya country brief',
 'https://www.kalro.org/', NULL, 'reviewed_extension', 1);
