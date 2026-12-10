<?php
/**
 * VAYUMA — UI dictionary for the design system, floating dock, trial banner
 * and the agro helper labels (weather conditions, crop stages, JSON API errors).
 *
 * Merged into $translations by includes/language.php. Two languages:
 *   en — English
 *   sw — Kiswahili sanifu (a missing key falls back to English)
 */

$vayumaUiStrings = [
 'en' => [
  'agro_session_expired' => 'Your session expired. Refresh the page and try again.', 'agro_not_open' => 'That activity is not open for changes.',
  'trial_no_plan' => 'No subscription plan', 'trial_no_plan_sub' => 'Contact VAYUMA support to configure your account.', 'dismiss' => 'Dismiss', 'dock_primary' => 'Primary',
  // Floating dock
  'dock_more' => 'More', 'dock_more_title' => 'All services & tools', 'dock_done' => 'Done',
  'nav:Home' => 'Home', 'nav:My Farms' => 'My Farms', 'nav:Calendar' => 'Calendar', 'nav:Intelligence' => 'Insights',
  'nav:Profile' => 'Profile', 'nav:Marketplace' => 'Market', 'nav:My Orders' => 'Orders', 'nav:Deliveries' => 'Deliveries',
  'nav:Requests' => 'Requests', 'nav:Directory' => 'Directory', 'nav:Exchange' => 'Exchange', 'nav:Weather' => 'Weather',
  'nav:Verify' => 'Verify', 'nav:Billing' => 'Billing', 'nav:Library' => 'Library', 'nav:Payments' => 'Payments', 'nav:Categories' => 'Categories', 'nav:Agronomy Rules' => 'Agronomy rules', 'nav:AI Operations' => 'AI operations', 'nav:Marketplace Review' => 'Marketplace review',
  'nav:Notifications' => 'Notifications', 'nav:Market Connect' => 'Market Connect', 'nav:Climate Guidance' => 'Climate Guidance',
  'nav:Soil Analysis' => 'Soil Analysis', 'nav:Crop Calendar' => 'Crop Calendar', 'nav:Disease Helper' => 'Disease Helper',
  'nav:Farming Score' => 'Farming Score', 'nav:Help & Support' => 'Help & Support', 'nav:VAYUMA TRIX AI' => 'VAYUMA TRIX AI',
  'nav:Subscription' => 'Subscription', 'nav:Crops & Enterprises' => 'Crops & Enterprises', 'nav:Farm Profile' => 'Farm Profile',
  'nav:Agricultural Services' => 'Agricultural Services', 'nav:Recommended' => 'Recommended', 'nav:My Buyer Profile' => 'My Buyer Profile',
  'nav:Support Requests' => 'Support Requests', 'nav:Extension Resources' => 'Extension Resources',
  // Greetings
  'dl_view_my_orders' => 'View my orders', 'dl_browse_market' => 'Browse the marketplace',
  'greet_morning' => 'Good morning', 'greet_afternoon' => 'Good afternoon', 'greet_evening' => 'Good evening',
  // Trial / plan banner
  'trial_pill_trial' => 'FREE MONTH', 'trial_pill_active' => 'ACTIVE', 'trial_pill_due' => 'PAYMENT DUE',
  'trial_pill_expired' => 'EXPIRED', 'trial_pill_free' => 'FREE PLAN', 'trial_pill_negotiated' => 'PARTNER PLAN', 'trial_pill_daypass' => '24-HOUR PASS',
  'trial_days_left' => '%d days left', 'trial_day_left' => '1 day left', 'trial_ends_on' => 'Ends %s',
  'trial_title_trial' => 'Your 61 free days are running', 'trial_title_active' => 'Your plan is active',
  'trial_title_due' => 'Renew to keep full access', 'trial_title_expired' => 'Your plan has ended',
  'trial_title_free' => 'Free plan — no payment needed', 'trial_title_negotiated' => 'Partner plan',
  'trial_title_claim' => '61 free days are waiting for you', 'trial_sub_claim' => 'Claim once — no card, no M-Pesa, no automatic charges.',
  'trial_sub_records' => 'Your records are safe. Renew via M-Pesa Paybill to reopen everything.',
  'trial_cta_renew' => 'Renew', 'trial_cta_claim' => 'Claim free plan', 'trial_cta_view' => 'View plan',
  'trial_title_daypass' => 'Dashboard pass active',
  // Agro helpers (labels actually rendered by lib/farm_agro.php; the old
  // agro-weather hero renderer and its strings were removed — see that file)
  'agro_title' => 'Farm weather',
  // Weather conditions (WMO codes)
  'wx_clear' => 'Clear sky', 'wx_partly' => 'Partly cloudy', 'wx_cloudy' => 'Cloudy', 'wx_fog' => 'Mist',
  'wx_drizzle' => 'Drizzle', 'wx_rain' => 'Rain', 'wx_heavy_rain' => 'Heavy rain', 'wx_showers' => 'Showers',
  'wx_thunder' => 'Thunderstorms', 'wx_typical' => 'Typical for the season',
  // Calendar-task + daily-plan JSON APIs (api/calendar_task.php, api/daily_plan.php)
  'agro_save_failed' => 'Could not save. Check your connection and try again.',
  'agro_mark_done' => 'Mark as done', 'agro_mark_open' => 'Mark as not done',
  'stage_establishment' => 'Establishment', 'stage_vegetative' => 'Vegetative', 'stage_flowering' => 'Flowering',
  'stage_fruiting' => 'Yield formation', 'stage_maturity' => 'Maturity', 'stage_harvest' => 'Harvest window',
  'stage_established' => 'Established', 'stage_not_planted' => 'Not planted yet',
  'day_short_1' => 'MON', 'day_short_2' => 'TUE', 'day_short_3' => 'WED', 'day_short_4' => 'THU',
  'day_short_5' => 'FRI', 'day_short_6' => 'SAT', 'day_short_7' => 'SUN',
 ],
 'sw' => [
  'agro_session_expired' => 'Muda wa kikao umeisha. Onyesha upya ukurasa ujaribu tena.', 'agro_not_open' => 'Shughuli hiyo haiwezi kubadilishwa.',
  'trial_no_plan' => 'Hakuna mpango wa usajili', 'trial_no_plan_sub' => 'Wasiliana na VAYUMA kusanidi akaunti yako.', 'dismiss' => 'Ondoa', 'dock_primary' => 'Urambazaji mkuu',
  'dock_more' => 'Zaidi', 'dock_more_title' => 'Huduma na zana zote', 'dock_done' => 'Funga',
  'nav:Home' => 'Nyumbani', 'nav:My Farms' => 'Mashamba', 'nav:Calendar' => 'Kalenda', 'nav:Intelligence' => 'Maarifa',
  'nav:Profile' => 'Wasifu', 'nav:Marketplace' => 'Soko', 'nav:My Orders' => 'Maagizo', 'nav:Deliveries' => 'Usafirishaji',
  'nav:Requests' => 'Maombi', 'nav:Directory' => 'Saraka', 'nav:Exchange' => 'Soko la Wadau', 'nav:Weather' => 'Hali ya Hewa',
  'nav:Verify' => 'Thibitisha', 'nav:Billing' => 'Malipo', 'nav:Library' => 'Maktaba', 'nav:Payments' => 'Malipo ya benki', 'nav:Categories' => 'Aina', 'nav:Agronomy Rules' => 'Kanuni za kilimo', 'nav:AI Operations' => 'Shughuli za AI', 'nav:Marketplace Review' => 'Ukaguzi wa soko',
  'nav:Notifications' => 'Arifa', 'nav:Market Connect' => 'Unganisha na Soko', 'nav:Climate Guidance' => 'Mwongozo wa Tabianchi',
  'nav:Soil Analysis' => 'Uchambuzi wa Udongo', 'nav:Crop Calendar' => 'Kalenda ya Mazao', 'nav:Disease Helper' => 'Msaada wa Magonjwa',
  'nav:Farming Score' => 'Alama ya Kilimo', 'nav:Help & Support' => 'Msaada', 'nav:VAYUMA TRIX AI' => 'VAYUMA TRIX AI',
  'nav:Subscription' => 'Usajili', 'nav:Crops & Enterprises' => 'Mazao na Miradi', 'nav:Farm Profile' => 'Wasifu wa Shamba',
  'nav:Agricultural Services' => 'Huduma za Kilimo', 'nav:Recommended' => 'Mapendekezo', 'nav:My Buyer Profile' => 'Wasifu wa Mnunuzi',
  'nav:Support Requests' => 'Maombi ya Msaada', 'nav:Extension Resources' => 'Rasilimali za Ugani',
  'dl_view_my_orders' => 'Angalia oda zangu', 'dl_browse_market' => 'Tembelea soko',
  'greet_morning' => 'Habari za asubuhi', 'greet_afternoon' => 'Habari za mchana', 'greet_evening' => 'Habari za jioni',
  'trial_pill_trial' => 'MWEZI WA BURE', 'trial_pill_active' => 'UNAENDELEA', 'trial_pill_due' => 'MALIPO YANADAIWA',
  'trial_pill_expired' => 'UMEISHA', 'trial_pill_free' => 'MPANGO WA BURE', 'trial_pill_negotiated' => 'MPANGO WA MSHIRIKA', 'trial_pill_daypass' => 'PASI YA SAA 24',
  'trial_days_left' => 'Siku %d zimebaki', 'trial_day_left' => 'Siku 1 imebaki', 'trial_ends_on' => 'Inaisha %s',
  'trial_title_trial' => 'Siku zako 61 za bure zinaendelea', 'trial_title_active' => 'Mpango wako unaendelea',
  'trial_title_due' => 'Fanya upya ili kuendelea', 'trial_title_expired' => 'Mpango wako umeisha',
  'trial_title_free' => 'Mpango wa bure — hakuna malipo', 'trial_title_negotiated' => 'Mpango wa mshirika',
  'trial_title_claim' => 'Siku 61 za bure zinakusubiri', 'trial_sub_claim' => 'Dai mara moja — hakuna kadi, hakuna M-Pesa, hakuna makato.',
  'trial_sub_records' => 'Rekodi zako ziko salama. Lipa kupitia M-Pesa Paybill kufungua kila kitu.',
  'trial_cta_renew' => 'Fanya upya', 'trial_cta_claim' => 'Dai mpango wa bure', 'trial_cta_view' => 'Angalia mpango',
  'trial_title_daypass' => 'Pasi ya dashibodi inaendelea',
  'agro_title' => 'Hali ya hewa shambani',
  'wx_clear' => 'Anga safi', 'wx_partly' => 'Mawingu kiasi', 'wx_cloudy' => 'Mawingu', 'wx_fog' => 'Ukungu',
  'wx_drizzle' => 'Manyunyu', 'wx_rain' => 'Mvua', 'wx_heavy_rain' => 'Mvua kubwa', 'wx_showers' => 'Mvua za rasharasha',
  'wx_thunder' => 'Radi na mvua', 'wx_typical' => 'Kawaida ya msimu',
  'agro_save_failed' => 'Imeshindwa kuhifadhi. Angalia mtandao kisha ujaribu tena.',
  'agro_mark_done' => 'Weka kama imekamilika', 'agro_mark_open' => 'Weka kama haijakamilika',
  'stage_establishment' => 'Kuota', 'stage_vegetative' => 'Ukuaji wa majani', 'stage_flowering' => 'Kuchanua',
  'stage_fruiting' => 'Kuzaa', 'stage_maturity' => 'Kukomaa', 'stage_harvest' => 'Wakati wa mavuno',
  'stage_established' => 'Imestawi', 'stage_not_planted' => 'Bado haijapandwa',
  'day_short_1' => 'JTT', 'day_short_2' => 'JNN', 'day_short_3' => 'JTN', 'day_short_4' => 'ALH',
  'day_short_5' => 'IJM', 'day_short_6' => 'JMS', 'day_short_7' => 'JPL',
 ],
];

foreach ($vayumaUiStrings as $vayumaUiLang => $vayumaUiDict) {
    $translations[$vayumaUiLang] = ($translations[$vayumaUiLang] ?? []) + $vayumaUiDict;
}
unset($vayumaUiStrings, $vayumaUiLang, $vayumaUiDict);
