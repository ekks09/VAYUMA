<?php
/**
 * VAYUMA — UI dictionary for the Proactive Farm Intelligence Engine:
 * "Check out / New updates" strip, daily farm To-Dos, Explore prompts,
 * spray verdicts and engine API messages. (Knowledge-base task copy lives
 * with the rules in lib/farm_intel_kb.php.)
 *
 * Merged into $translations by includes/language.php. Two languages:
 *   en — English
 *   sw — Kiswahili sanifu (a missing key falls back to English)
 */

$vayumaIntelStrings = [
 'en' => [
  // Check-out strip
  'intel_strip_title' => 'Check out · New updates',
  'intel_dismiss' => 'Dismiss',
  // Daily To-Dos card
  'intel_todos_title' => 'Farm To-Dos for today',
  'intel_todos_sub' => 'Picked for your crops, livestock and today’s weather.',
  'intel_progress' => '%d open · %d done',
  'intel_done_all' => 'All farm tasks done — nice work!',
  'intel_rest_day' => 'Rest day — no farm tasks due. Enjoy it!',
  'intel_todos_empty_crops' => 'No crops or livestock yet — add your first enterprise and daily tasks picked for it will appear here.',
  'intel_todos_empty_day' => 'Nothing due today. New tasks appear as your crops grow and the weather changes.',
  'intel_todos_empty_cta_crops' => 'Add a crop or livestock',
  'intel_todos_empty_cta_calendar' => 'Open calendar',
  'intel_snooze' => 'Snooze to tomorrow',
  'intel_snoozed_until' => 'Snoozed until %s',
  'intel_reopen' => 'Reopen',
  'intel_ask_ai' => 'Ask AI',
  'intel_unpersisted_note' => 'Task ticking needs the latest update — showing read-only.',
  // Task target-route links
  'intel_go_calendar' => 'Open calendar', 'intel_go_crop_health' => 'Crop health',
  'intel_go_weather' => 'Weather', 'intel_go_add_produce' => 'List produce',
  'intel_go_market' => 'Marketplace', 'intel_go_enterprises' => 'Crops & Livestock',
  'intel_go_ai' => 'VAYUMA TRIX AI',
  // Explore footer
  'intel_explore_title' => 'Explore next',
  // Experience detail control
  'intel_exp_label' => 'Detail',
  'intel_exp_beginner' => 'Guide me', 'intel_exp_intermediate' => 'Balanced', 'intel_exp_experienced' => 'Brief',
  // Spray verdicts & weather notes (numbers filled in by the engine)
  'intel_spray_hold' => 'Hold sprays — wind %d km/h',
  'intel_spray_hold_rain' => 'Hold sprays — rain likely (%d%%)',
  'intel_spray_hold_rain_mm' => 'Hold sprays — %d mm of rain expected',
  'intel_spray_window' => 'Calm dry window — spray early or late',
  'intel_spray_unknown' => 'Wind unknown — check before spraying',
  'intel_humid_note' => 'Humidity %d%%', 'intel_heat_note' => '%d°C heat',
  'intel_wind_note' => 'Wind %d km/h', 'intel_rain_note' => 'Rain %d%%',
  // Extra stage labels (crop stages reuse stage_* keys in lang_ui.php)
  'intel_stage_planned' => 'Planned', 'intel_stage_routine' => 'Daily routine',
  'intel_stage_brooding' => 'Brooding', 'intel_stage_lactation' => 'Lactation',
  'intel_stage_gestation' => 'In-calf', 'intel_stage_dry' => 'Dry period',
  // Check-out nudge copy
  'intel_co_spray_hold_t' => 'Hold foliar sprays today',
  'intel_co_spray_hold_b' => 'Wind %d km/h with %d%% rain chance — sprays would drift or wash off. Scout instead.',
  'intel_co_spray_hold_wind_b' => 'Wind %d km/h — sprays would drift off target. Scout instead.',
  'intel_co_spray_hold_rain_b' => 'Rain likely (%d%%) — sprays would wash off. Scout instead.',
  'intel_co_spray_window_t' => 'Good spray window today',
  'intel_co_spray_window_b' => 'Wind %d km/h and low rain chance. Spray early morning or late evening.',
  'intel_co_blight_t' => 'Disease pressure is high',
  'intel_co_blight_b' => 'Humidity %d%% favours blight on %s. Scout lower leaves this morning.',
  'intel_co_heat_t' => 'Heat alert for livestock',
  'intel_co_heat_b' => '%d°C expected. Give %s extra clean water and shade.',
  'intel_co_calendar_t' => '%s calendar is ready to generate',
  'intel_co_calendar_b' => 'You set a planting date for %s. Generate the season plan so tasks follow automatically.',
  'intel_co_market_t' => '%s is ready to list',
  'intel_co_market_b' => 'Your %s is in the harvest window with no active listing. List early for the best buyers.',
  'intel_cta_weather' => 'Check weather', 'intel_cta_health' => 'Scout crop health',
  'intel_cta_calendar' => 'Generate calendar', 'intel_cta_list' => 'List produce',
  'intel_cta_market' => 'Open marketplace', 'intel_cta_ai' => 'Ask VAYUMA TRIX AI',
  // Explore nudge copy
  'intel_ex_calendar_t' => 'Generate your farm calendar',
  'intel_ex_calendar_b' => 'Turn planting dates into dated tasks and reminders.',
  'intel_ex_health_t' => 'Scout crop health',
  'intel_ex_health_b' => 'Check today’s pest and disease watches for %s.',
  'intel_ex_market_t' => 'See market demand',
  'intel_ex_market_b' => '%s is maturing — check buyers before harvest.',
  'intel_ex_weather_t' => 'Check the spray window',
  'intel_ex_weather_b' => 'Wind and rain decide today’s spraying.',
  'intel_ex_ai_t' => 'Ask VAYUMA TRIX AI',
  'intel_ex_ai_b' => 'Get guidance on %s (%s).',
  // Engine API messages
  'intel_err_not_found' => 'Task not found.',
  'intel_err_invalid' => 'Invalid request.',
  'intel_err_unavailable' => 'Intelligence tables are updating. Try again shortly.',
  'intel_saved' => 'Saved.',
  // Smart groups
  'intel_sg_weather_t' => 'Weather & spray this week',
  'intel_sg_weather_b' => 'Spray windows and spray tasks grouped — act once, cover all your crops.',
  'intel_sg_harvest_t' => 'Harvest & market this week',
  'intel_sg_harvest_b' => 'Harvest-ready crops paired with market actions — list before prices dip.',
  'intel_sg_calendar_t' => 'Calendar & planting this week',
  'intel_sg_calendar_b' => 'Planting tasks and calendar generation grouped — dates become dated tasks automatically.',
  // Cross-enterprise
  'intel_ce_harvest_t' => 'Multiple harvests at once',
  'intel_ce_harvest_b' => '%s all reach harvest together — plan your market listing early to avoid price dips.',
  'intel_ce_planting_t' => 'Several crops need planting',
  'intel_ce_planting_b' => '%s need planting dates — generate your season calendar now.',
  'intel_ce_topdress_t' => 'Multiple crops need top-dressing',
  'intel_ce_topdress_b' => '%d crops reach top-dress stage together — budget inputs ahead.',
  // Seasonal
  'intel_season_long_rains_t' => 'Long rains planting window',
  'intel_season_long_rains_b' => 'March–May is the main planting season. Set planting dates so tasks follow automatically.',
  'intel_season_short_rains_t' => 'Short rains planting window',
  'intel_season_short_rains_b' => 'October–December is the second planting window. Prepare inputs and calendar early.',
  'intel_season_dry_t' => 'Dry season input procurement',
  'intel_season_dry_b' => 'January–February is ideal for sourcing seeds, fertiliser and tools before the season.',
  'intel_season_harvest_t' => 'Peak harvest season',
  'intel_season_harvest_b' => 'June–August is peak harvest. List produce early for the best buyers.',
  // Yield prediction
  'intel_yield_t' => 'Estimated yield',
  'intel_yield_b' => '%s on %.1f ac: expected %.1f %s by harvest.',
  // Spray windows (multi-day)
  'intel_sw_spray_window_t' => 'Spray window: %s',
  'intel_sw_spray_window_b' => 'Wind %d km/h, rain %d%% — good day to spray.',
  'intel_sw_spray_hold_t' => 'Hold sprays: %s',
  'intel_sw_spray_hold_b' => 'Wind %d km/h or rain %d%% — wait for a clearer day.',
 ],
 'sw' => [
  // Check-out strip
  'intel_strip_title' => 'Angalia · Taarifa mpya',
  'intel_dismiss' => 'Ondoa',
  // Daily To-Dos card
  'intel_todos_title' => 'Kazi za shamba leo',
  'intel_todos_sub' => 'Zimechaguliwa kwa mazao na mifugo yako na hali ya hewa ya leo.',
  'intel_progress' => '%d hazijafanywa · %d zimekamilika',
  'intel_done_all' => 'Kazi zote za shamba zimekamilika — hongera!',
  'intel_rest_day' => 'Siku ya mapumziko — hakuna kazi za shamba. Furahia!',
  'intel_todos_empty_crops' => 'Hakuna mazao au mifugo bado — ongeza zao lako la kwanza na kazi za kila siku zitakuja hapa.',
  'intel_todos_empty_day' => 'Hakuna kazi leo. Kazi mpya huja kadri mazao yanavyokua na hali ya hewa inavyobadilika.',
  'intel_todos_empty_cta_crops' => 'Ongeza zao au mifugo',
  'intel_todos_empty_cta_calendar' => 'Fungua kalenda',
  'intel_snooze' => 'Ahisha hadi kesho',
  'intel_snoozed_until' => 'Imeahirishwa hadi %s',
  'intel_reopen' => 'Fungua tena',
  'intel_ask_ai' => 'Uliza AI',
  'intel_unpersisted_note' => 'Kuweka alama kunahitaji sasisho — inaonyesha tu.',
  // Task target-route links
  'intel_go_calendar' => 'Fungua kalenda', 'intel_go_crop_health' => 'Afya ya mazao',
  'intel_go_weather' => 'Hali ya hewa', 'intel_go_add_produce' => 'Tangaza mazao',
  'intel_go_market' => 'Soko', 'intel_go_enterprises' => 'Mazao na mifugo',
  'intel_go_ai' => 'VAYUMA TRIX AI',
  // Explore footer
  'intel_explore_title' => 'Chunguza',
  // Experience detail control
  'intel_exp_label' => 'Maelezo',
  'intel_exp_beginner' => 'Niongoze', 'intel_exp_intermediate' => 'Wastani', 'intel_exp_experienced' => 'Kifupi',
  // Spray verdicts & weather notes (numbers filled in by the engine)
  'intel_spray_hold' => 'Usinyunyize — upepo %d km/h',
  'intel_spray_hold_rain' => 'Usinyunyize — mvua inatarajiwa (%d%%)',
  'intel_spray_hold_rain_mm' => 'Usinyunyize — mvua ya mm %d inatarajiwa',
  'intel_spray_window' => 'Wakati mtulivu — nyunyiza asubuhi au jioni',
  'intel_spray_unknown' => 'Upepo haujulikani — angalia kabla ya kunyunyiza',
  'intel_humid_note' => 'Unyevu %d%%', 'intel_heat_note' => 'Joto %d°C',
  'intel_wind_note' => 'Upepo %d km/h', 'intel_rain_note' => 'Mvua %d%%',
  // Extra stage labels (crop stages reuse stage_* keys in lang_ui.php)
  'intel_stage_planned' => 'Imepangwa', 'intel_stage_routine' => 'Ratiba ya kila siku',
  'intel_stage_brooding' => 'Kulea vifaranga', 'intel_stage_lactation' => 'Kutoa maziwa',
  'intel_stage_gestation' => 'Mimba', 'intel_stage_dry' => 'Kipindi cha kupumzika',
  // Check-out nudge copy
  'intel_co_spray_hold_t' => 'Usinyunyize dawa leo',
  'intel_co_spray_hold_b' => 'Upepo %d km/h na uwezekano wa mvua %d%% — dawa ingepeperushwa au kuoshwa. Peleleza badala yake.',
  'intel_co_spray_hold_wind_b' => 'Upepo %d km/h — dawa ingepeperushwa mbali. Peleleza badala yake.',
  'intel_co_spray_hold_rain_b' => 'Mvua inatarajiwa (%d%%) — dawa ingeoshwa. Peleleza badala yake.',
  'intel_co_spray_window_t' => 'Wakati mzuri wa kunyunyiza leo',
  'intel_co_spray_window_b' => 'Upepo %d km/h na mvua kidogo. Nyunyiza asubuhi mapema au jioni.',
  'intel_co_blight_t' => 'Shinikizo la magonjwa liko juu',
  'intel_co_blight_b' => 'Unyevu %d%% unafaa blight kwenye %s. Peleleza majani ya chini asubuhi.',
  'intel_co_heat_t' => 'Tahadhari ya joto kwa mifugo',
  'intel_co_heat_b' => 'Joto %d°C linatarajiwa. Patia %s maji safi ya ziada na kivuli.',
  'intel_co_calendar_t' => 'Kalenda ya %s iko tayari kutengenezwa',
  'intel_co_calendar_b' => 'Umeweka tarehe ya kupanda kwa %s. Tengeneza mpango wa msimu ili kazi zifuate zenyewe.',
  'intel_co_market_t' => '%s iko tayari kutangazwa',
  'intel_co_market_b' => '%s yako iko kwenye wakati wa mavuno bila tangazo. Tangaza mapema kupata wanunuzi bora.',
  'intel_cta_weather' => 'Angalia hali ya hewa', 'intel_cta_health' => 'Peleleza afya ya mazao',
  'intel_cta_calendar' => 'Tengeneza kalenda', 'intel_cta_list' => 'Tangaza mazao',
  'intel_cta_market' => 'Fungua soko', 'intel_cta_ai' => 'Uliza VAYUMA TRIX AI',
  // Explore nudge copy
  'intel_ex_calendar_t' => 'Tengeneza kalenda ya shamba',
  'intel_ex_calendar_b' => 'Geuza tarehe za kupanda kuwa kazi na vikumbusho.',
  'intel_ex_health_t' => 'Peleleza afya ya mazao',
  'intel_ex_health_b' => 'Angalia uangalizi wa wadudu na magonjwa wa leo kwa %s.',
  'intel_ex_market_t' => 'Angalia mahitaji ya soko',
  'intel_ex_market_b' => '%s inakaribia kuiva — angalia wanunuzi kabla ya mavuno.',
  'intel_ex_weather_t' => 'Angalia wakati wa kunyunyiza',
  'intel_ex_weather_b' => 'Upepo na mvua huamua unyunyiziaji wa leo.',
  'intel_ex_ai_t' => 'Uliza VAYUMA TRIX AI',
  'intel_ex_ai_b' => 'Pata mwongozo kuhusu %s (%s).',
  // Engine API messages
  'intel_err_not_found' => 'Kazi haikupatikana.',
  'intel_err_invalid' => 'Ombi si sahihi.',
  'intel_err_unavailable' => 'Jedwali za ufahamu zinasasishwa. Jaribu tena baadaye.',
  'intel_saved' => 'Imehifadhiwa.',
  // Smart groups
  'intel_sg_weather_t' => 'Hali ya hewa na kunyunyiza wiki hii',
  'intel_sg_weather_b' => 'Wakati wa kunyunyiza na kazi za kunyunyiza zimepangwa — ingiza moja, oletee mazao yote.',
  'intel_sg_harvest_t' => 'Mavuno na soko wiki hii',
  'intel_sg_harvest_b' => 'Mazao yenye mavuno zimeangaziwa pamoja na mada za soko — tangaza kabla ya bei kuingia.',
  'intel_sg_calendar_t' => 'Kalenda na kupanda wiki hii',
  'intel_sg_calendar_b' => 'Kazi za kupanda na kuunda kalenda zimepangwa — tarehe hufanywa kazi za tarehe.',
  // Cross-enterprise
  'intel_ce_harvest_t' => 'Mavuno mengi pamoja',
  'intel_ce_harvest_b' => '%s yote hufika wakati wa mavuno pamoja — angeuka tangazo la soko mapema ili kuweka bei.',
  'intel_ce_planting_t' => 'Mazao mengi husisitaji kupanda',
  'intel_ce_planting_b' => '%s husisitaji tarehe za kupanda — uweke kalenda ya msimu sasa.',
  'intel_ce_topdress_t' => 'Mazao mengi husisitaji mbolea ya juu',
  'intel_ce_topdress_b' => 'Mazao %d hufika hatua ya mbolea ya juu pamoja — weka budget za inputs mapema.',
  // Seasonal
  'intel_season_long_rains_t' => 'Msimu wa mvua nyingi',
  'intel_season_long_rains_b' => 'Aprili–Mei ni msimu kuu wa kupanda. Weka tarehe za kupanda ili kazi zifuate.',
  'intel_season_short_rains_t' => 'Msimu wa mvua puo',
  'intel_season_short_rains_b' => 'Octob–Desemba ni msimu wa pili wa kupanda. Geuza inputs na kalenda mapema.',
  'intel_season_dry_t' => 'Uzembe wa inputs kiishi',
  'intel_season_dry_b' => 'Januari–Febriari ni wakati nzuri wa kupata mbegu, mbolea na zana kabla ya msimu.',
  'intel_season_harvest_t' => 'Msimu kuu wa mavuno',
  'intel_season_harvest_b' => 'Juni–Agosti ni msimu kuu wa mavuno. Tangaza mapema kupata wanunuzi bora.',
  // Yield prediction
  'intel_yield_t' => 'Mpangilio wa mazao',
  'intel_yield_b' => '%s kwenye ac %.1f: mpangilio %.1f %s kwa wakati wa mavuno.',
  // Spray windows (multi-day)
  'intel_sw_spray_window_t' => 'Wakati wa kunyunyiza: %s',
  'intel_sw_spray_window_b' => 'Upepo %d km/h, mvua %d%% — siku nzuri ya kunyunyiza.',
  'intel_sw_spray_hold_t' => 'Usubiri kunyunyiza: %s',
  'intel_sw_spray_hold_b' => 'Upepo %d km/h au mvua %d%% — subiri siku inayotegemeza zaidi.',
]];

foreach ($vayumaIntelStrings as $vayumaIntelLang => $vayumaIntelDict) {
    $translations[$vayumaIntelLang] = ($translations[$vayumaIntelLang] ?? []) + $vayumaIntelDict;
}
unset($vayumaIntelStrings, $vayumaIntelLang, $vayumaIntelDict);
