<?php
/**
 * VAYUMA TRIX language service — English and Kiswahili.
 * Add future Kenyan languages by extending the supported list and dictionaries.
 * A missing Kiswahili string falls back to English, so it never breaks a page.
 * The retired 'sheng' option (old sessions, bookmarked ?lang=sheng links)
 * is read as Kiswahili.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$supported_languages = ['en', 'sw'];
if (($_SESSION['vayuma_language'] ?? null) === 'sheng') {
    $_SESSION['vayuma_language'] = 'sw';
}
if (!isset($_SESSION['vayuma_language']) || !in_array($_SESSION['vayuma_language'], $supported_languages, true)) {
    $_SESSION['vayuma_language'] = 'en';
}

// Render the selected language on this request too. A redirect here can lose
// the preference when a preview iframe or browser blocks session cookies.
// Other query parameters stay intact; the session remembers the choice when
// cookies are available for subsequent pages.
if (isset($_GET['lang']) && is_string($_GET['lang'])) {
    $requested = strtolower(trim($_GET['lang']));
    if ($requested === 'sheng') $requested = 'sw';
    if (in_array($requested, $supported_languages, true)) {
        $_SESSION['vayuma_language'] = $requested;
    }
}

$current_language = $_SESSION['vayuma_language'];

$translations = [
 'en' => [
  'language'=>'Language', 'english'=>'English', 'swahili'=>'Kiswahili',
  'welcome'=>'Welcome', 'welcome_back'=>'Welcome Back', 'dashboard'=>'Dashboard',
  'home'=>'Home', 'profile'=>'Profile', 'settings'=>'Settings', 'logout'=>'Logout',
  'login'=>'Login', 'register'=>'Register', 'create_account'=>'Create Account',
  'save'=>'Save', 'cancel'=>'Cancel', 'submit'=>'Submit', 'search'=>'Search',
  'marketplace'=>'Marketplace', 'orders'=>'Orders', 'payments'=>'Payments',
  'notifications'=>'Notifications', 'help'=>'Help', 'contact'=>'Contact Us',
  'crop_advice'=>'Crop Advice', 'soil_analysis'=>'Soil Analysis',
  'weather'=>'Weather Guidance', 'disease_helper'=>'Disease Helper',
  'livestock'=>'Livestock', 'farm_planner'=>'Farm Planner', 'market_prices'=>'Market Prices',
  'ask_ai'=>'Ask VAYUMA TRIX AI', 'send'=>'Send', 'clear_chat'=>'Clear Conversation',
  'produce'=>'Produce', 'add_produce'=>'Add Produce', 'buy'=>'Buy', 'sell'=>'Sell',
  'view_produce'=>'View Produce', 'success'=>'Operation completed successfully.',
  'error'=>'Something went wrong. Please try again.', 'no_results'=>'No results found.',
  'login_intro'=>'Sign in to continue your agricultural journey.',
  'email_phone'=>'Email or Phone Number', 'enter_email_phone'=>'Enter email or phone number',
  'password'=>'Password', 'enter_password'=>'Enter your password',
  'forgot_password'=>'Forgot password?', 'sign_in'=>'Sign In',
  'no_account'=>"Don't have a VAYUMA TRIX account?", 'secure_account'=>'Your account is securely protected',
  'account_deactivated'=>'This account has been deactivated. Contact VAYUMA support if you think this is a mistake.',
  'invalid_login'=>'Invalid email/phone or password.', 'fill_required'=>'Please fill in all required fields.',
  'complete_profile'=>'Please complete your profile first.', 'login_failed'=>'Unable to login. Please try again.',
  'tagline'=>'Connecting Agriculture. Empowering Every Harvest.',
  'future_agriculture'=>'The Future of Smart Agriculture Begins Here.',
  'climate_guidance'=>'Climate Guidance', 'climate_desc'=>'Explore forecasts and rainfall for a place you select.',
  'soil_intelligence'=>'Soil Intelligence', 'soil_desc'=>'Record soil tests and understand your results safely.',
  'ai_guidance'=>'Ask about your selected data and VAYUMA TRIX tools.',
  'market_connect'=>'Market Connect', 'market_desc'=>'Connect produce with verified buyers.',
  'welcome_intro'=>'Connecting Agriculture. Empowering Every Harvest. Bringing people and opportunity into one smart ecosystem.',
  'welcome_title'=>'The Future of Smart Agriculture Begins Here.',
  'ecosystem_intro'=>'VAYUMA TRIX AGRITECH INNOVATIONS KENYA brings farmers, buyers, consumers, transport providers, researchers, extension officers, cooperatives, and financial partners together in one integrated smart agricultural ecosystem.'
 ],
 'sw' => [
  'language'=>'Lugha', 'english'=>'Kiingereza', 'swahili'=>'Kiswahili',
  'welcome'=>'Karibu', 'welcome_back'=>'Karibu Tena', 'dashboard'=>'Dashibodi',
  'home'=>'Nyumbani', 'profile'=>'Wasifu', 'settings'=>'Mipangilio', 'logout'=>'Ondoka',
  'login'=>'Ingia', 'register'=>'Jisajili', 'create_account'=>'Fungua Akaunti',
  'save'=>'Hifadhi', 'cancel'=>'Ghairi', 'submit'=>'Wasilisha', 'search'=>'Tafuta',
  'marketplace'=>'Soko', 'orders'=>'Maagizo', 'payments'=>'Malipo',
  'notifications'=>'Arifa', 'help'=>'Msaada', 'contact'=>'Wasiliana Nasi',
  'crop_advice'=>'Ushauri wa Mazao', 'soil_analysis'=>'Uchambuzi wa Udongo',
  'weather'=>'Mwongozo wa Hali ya Hewa', 'disease_helper'=>'Msaada wa Magonjwa',
  'livestock'=>'Mifugo', 'farm_planner'=>'Mpangaji wa Kilimo', 'market_prices'=>'Bei za Soko',
  'ask_ai'=>'Uliza VAYUMA TRIX AI', 'send'=>'Tuma', 'clear_chat'=>'Futa Mazungumzo',
  'produce'=>'Mazao', 'add_produce'=>'Ongeza Mazao', 'buy'=>'Nunua', 'sell'=>'Uza',
  'view_produce'=>'Tazama Mazao', 'success'=>'Operesheni imekamilika kikamilifu.',
  'error'=>'Hitilafu imetokea. Tafadhali jaribu tena.', 'no_results'=>'Hakuna matokeo yaliyopatikana.',
  'login_intro'=>'Ingia ili kuendelea na safari yako ya kilimo.',
  'email_phone'=>'Barua pepe au Nambari ya Simu', 'enter_email_phone'=>'Weka barua pepe au nambari ya simu',
  'password'=>'Nenosiri', 'enter_password'=>'Weka nenosiri lako',
  'forgot_password'=>'Umesahau nenosiri?', 'sign_in'=>'Ingia',
  'no_account'=>'Huna akaunti ya VAYUMA TRIX?', 'secure_account'=>'Akaunti yako imelindwa kwa usalama',
  'account_deactivated'=>'Akaunti hii imezimwa. Wasiliana na msaada wa VAYUMA ikiwa unadhani ni kosa.',
  'invalid_login'=>'Barua pepe/simu au nenosiri si sahihi.', 'fill_required'=>'Tafadhali jaza sehemu zote zinazohitajika.',
  'complete_profile'=>'Tafadhali kamilisha wasifu wako kwanza.', 'login_failed'=>'Imeshindikana kuingia. Tafadhali jaribu tena.',
  'tagline'=>'Kuunganisha Kilimo. Kuwezesha Kila Mavuno.',
  'future_agriculture'=>'Mustakabali wa Kilimo Bora Una Anza Hapa.',
  'climate_guidance'=>'Mwongozo wa Hali ya Hewa', 'climate_desc'=>'Tazama utabiri na mvua kwa eneo unalochagua.',
  'soil_intelligence'=>'Taarifa za Udongo', 'soil_desc'=>'Hifadhi vipimo vya udongo na uelewe matokeo kwa usalama.',
  'ai_guidance'=>'Uliza kuhusu taarifa ulizochagua na huduma za VAYUMA TRIX.',
  'market_connect'=>'Unganisha na Soko', 'market_desc'=>'Unganisha mazao na wanunuzi waliothibitishwa.',
  'welcome_intro'=>'Kuunganisha Kilimo. Kuwezesha Kila Mavuno. Kuleta watu na fursa katika mfumo mmoja mahiri wa kilimo.',
  'welcome_title'=>'Mustakabali wa Kilimo Bora Una Anza Hapa.',
  'ecosystem_intro'=>'VAYUMA TRIX AGRITECH INNOVATIONS KENYA inawaleta wakulima, wanunuzi, watumiaji, wasafirishaji, watafiti, maafisa ugani, vyama vya ushirika na washirika wa kifedha pamoja katika mfumo mmoja wa kilimo.'
 ]
];

// Authentication copy is translated server-side so it also works without JavaScript.
$translations['en'] += [
 'auth_tagline' => 'Connecting Agriculture. Empowering Every Harvest.',
 'register_brand_message' => 'One platform for smarter farming, better markets and stronger agricultural communities.',
 'register_step' => 'STEP 1 OF 3', 'register_title' => 'Create Your Account',
 'register_intro' => 'Join the VAYUMA TRIX AGRITECH INNOVATIONS KENYA.', 'full_name' => 'Full Name',
 'enter_full_name' => 'Enter your full name', 'phone_number' => 'Phone Number',
 'phone_example' => 'e.g. 0712345678', 'phone_hint' => 'Use the phone number you will use for VAYUMA TRIX services.',
 'email_address' => 'Email Address', 'optional' => 'Optional', 'confirm_password' => 'Confirm Password',
 'create_password' => 'Create a strong password', 'confirm_password_placeholder' => 'Confirm your password',
 'password_hint' => 'Use at least 8 characters.', 'weak_password' => 'Weak password.',
 'moderate_password' => 'Moderate password.', 'strong_password' => 'Strong password.',
 'very_strong_password' => 'Very strong password.', 'passwords_match' => 'Passwords match.',
 'passwords_differ' => 'Passwords do not match.', 'password_minimum' => 'Password must contain at least 8 characters.',
 'show_password' => 'Show password', 'hide_password' => 'Hide password',
 'agree_terms' => 'I agree to the VAYUMA TRIX', 'terms_of_service' => 'Terms of Service',
 'and' => 'and', 'privacy_policy' => 'Privacy Policy', 'continue' => 'Continue',
 'already_account' => 'Already have a VAYUMA TRIX account?', 'login_brand_title' => 'Growing opportunity, together.',
 'login_brand_copy' => 'A connected place for farmers, buyers and agricultural partners to build a stronger food system.',
 'market_access' => 'Market access', 'farm_insights' => 'Farm insights', 'trusted_connections' => 'Trusted connections',
 'member_sign_in' => 'MEMBER SIGN IN', 'password_recovery_unavailable' => 'Password recovery is not available yet.', 'or' => 'OR',
];
/* Onboarding funnel, activation checklist and trial reminders (Step: journey). */
$translations['en'] += [
 'join_tag' => '1 MONTH FREE · NEW MEMBERS',
 'join_title' => 'Getting started',
 'join_hero' => 'Join Kenya\'s connected farming network. Choose your category, add your details and you are ready to go.',
 'join_new_title' => 'Create your free account',
 'join_new_sub' => 'For farmers, buyers and every agricultural partner.',
 'join_perk_fast' => 'About 1 minute',
 'join_perk_docs' => 'No documents needed',
 'join_perk_trial' => '1 free month on paid plans',
 'join_have_account' => 'Already have an account?',
 'join_proceed_login' => 'Proceed to Login',
 'join_plans_link' => 'Plan details',
 'join_new_cta' => 'Start for free',
 'join_existing_sub' => 'Pick up where you left off — your farm, orders and subscription are waiting.',
 'join_fineprint' => 'New members on paid categories can claim one 30-day free access period, once per account. Free and negotiated categories do not use trials.',
 'intro_pill' => '1 MONTH FREE · NEW MEMBERS',
 'intro_s1_title' => 'Agriculture, connected.',
 'intro_s1_copy' => 'Your agricultural journey starts here. Discover a smarter way to organise your farm and connect with the agricultural ecosystem.',
 'intro_s2_title' => 'Know your farm. Plan with confidence.',
 'intro_s2_copy' => 'Register your farms and crops, record activities on your calendar, and keep every agricultural record in one place.',
 'intro_s3_title' => 'Sell more. Buy better.',
 'intro_s3_copy' => 'List your produce on the VAYUMA marketplace, receive buyer requests, and respond with one tap — your contacts stay private until you accept.',
 'intro_s4_title' => 'Start free. Get full access.',
 'intro_s4_copy' => 'Claim your one-time 30-day free access on paid categories — registered to your account, no payment details needed for the trial.',
 'intro_skip' => 'Skip', 'intro_next' => 'Next', 'intro_back' => 'Back',
 'intro_start' => 'Getting Started', 'intro_slide_of' => 'Slide %1$d of %2$d',
 'claim_cta' => 'Claim your %1$d-day free access',
 'claim_note' => 'Claim it now and your category dashboard opens immediately — no payment details needed for the trial.',
 'trial_active_copy' => 'Your %1$d-day trial is active. Everything in your category is open — jump in and get started.',
 'get_started_cta' => 'Get started — go to your %1$s dashboard',
 'start_free' => 'Start for free',
 'role_farmer_question' => 'Are you a farmer? Get started',
 'checklist_title' => 'Getting started',
 'checklist_step_profile' => 'Set up your farm profile',
 'checklist_step_claim' => 'Claim your one-time free access',
 'checklist_step_crop' => 'Add your first crop',
 'checklist_step_listing' => 'List produce on the marketplace',
 'checklist_step_save' => 'Save produce you are interested in',
 'checklist_step_request' => 'Request produce from the marketplace',
 'checklist_all_done' => 'All set — your farm workspace is fully active.',
 'onboard_saved_claim' => 'Your farm profile is ready. Claim your one-time free access on this page — it is registered to your account.',
 'onboard_id_skipped_key' => 'Your profile was saved without a National ID. You can add it any time from your profile to enable identity features.',
 'onboard_id_unconfigured' => 'Your profile was saved, but your National ID could not be updated because ID encryption is not configured on this server. It can be added later once the administrator enables it.',
 'registered_login_to_continue' => 'Your VAYUMA account was created. Log in to choose your category and claim your one-time free access.',
 'trial_started_notice' => 'Your %1$d-day free access has started. It ends on %2$s.',
 'trial_unavailable_notice' => 'A free access period is not available for this account.',
 'trial_temporarily_unavailable' => 'Trial activation is temporarily unavailable. Please try again later.',
 'trial_remind_soon_title' => 'Your free access ends in %1$d days',
 'trial_remind_soon_body' => 'Your free access period ends on %1$s. Renew on the Billing page to keep your dashboard, records and marketplace tools without interruption.',
 'trial_remind_last_title' => 'Your free access ends tomorrow',
 'trial_remind_last_body' => 'Tomorrow (%1$s) your free access period ends. Renew on the Billing page to keep full access.',
 'trial_ended_title' => 'Your free access has ended',
 'trial_ended_body' => 'Your 30-day free access has ended. Renew on the Billing page to restore full dashboard access. VAYUMA TRIX AI remains available to signed-in members.',
 'value_title' => 'What your plan gives you',
 'value_farmer_1' => 'Farm and crop records for every farm you manage',
 'value_farmer_2' => 'Farm calendar with activity planning and reminders',
 'value_farmer_3' => 'Marketplace listings with buyer requests and order management',
 'value_farmer_4' => 'Weather and agronomic guidance when eligible',
 'value_buyer_1' => 'Search and discover produce from farmers',
 'value_buyer_2' => 'Save produce and compare what interests you',
 'value_buyer_3' => 'Request produce and track your orders',
 'value_buyer_4' => 'In-app notifications for request updates',
 'value_transport_1' => 'Delivery requests from the marketplace workflow',
 'value_transport_2' => 'Delivery history in your workspace',
 'value_transport_3' => 'In-app notifications',
 'value_generic_1' => 'Your category dashboard and workspace',
 'value_generic_2' => 'VAYUMA TRIX AI assistance',
 'value_generic_3' => 'In-app notifications',
 'value_generic_4' => 'Billing history and receipts',
 'value_note' => 'Feature access depends on your category and plan.',
 'eval_listing_opportunity_title' => 'List %1$s on the marketplace',
 'eval_listing_opportunity_body' => 'You registered %1$s but it is not listed yet. Creating a listing lets buyers discover and request it — nothing is published automatically.',
 'eval_listing_opportunity_action' => 'Review and prepare a listing from Add Produce — you confirm everything before it goes live.',
 'eval_order_followup_title' => 'Follow up on produce request #%1$d',
 'eval_order_followup_body' => 'You accepted this request. Arrange delivery and confirm payment details through My Orders.',
 'eval_order_followup_action' => 'Open My Orders to manage the accepted request.',
 'prefs_title' => 'Notification preferences',
 'prefs_intro' => 'Choose when VAYUMA may notify you. Urgent alerts always reach you.',
 'prefs_quiet_start' => 'Quiet hours start (optional)',
 'prefs_quiet_end' => 'Quiet hours end (optional)',
 'prefs_cap' => 'Maximum notifications per day',
 'prefs_save' => 'Save preferences',
 'signal_paused_title' => 'Requests are waiting on your paused %1$s listing',
 'signal_paused_body' => '%2$d produce request(s) arrived while your %1$s listing was paused. Reactivate it if stock allows, or respond to the requests so buyers are not left waiting.',
 'signal_paused_action' => 'Open My Produce to reactivate the listing or manage the requests.',
 'signal_demand_title' => 'Buyers are requesting %1$s',
 'signal_demand_body' => '%2$d requests for %1$s (pending or accepted) appeared on the marketplace in the last %3$d days, and you have no active listing for it. The count comes from real orders on the marketplace.',
 'signal_demand_action' => 'Prepare a listing from Add Produce when you have stock — you confirm everything before it goes live.',
];
$translations['sw'] += [
 'join_tag' => 'MWEZI 1 BURE · WANACHAMA WAPYA',
 'join_title' => 'Kuanza',
 'join_hero' => 'Jiunge na mtandao wa kilimo uliounganishwa wa Kenya. Chagua aina ya akaunti, weka maelezo yako na uko tayari kuanza.',
 'join_new_title' => 'Fungua akaunti yako ya bure',
 'join_new_sub' => 'Kwa wakulima, wanunuzi na kila mdau wa kilimo.',
 'join_perk_fast' => 'Takriban dakika 1',
 'join_perk_docs' => 'Hakuna hati zinazohitajika',
 'join_perk_trial' => 'Mwezi 1 bure kwa mipango ya kulipia',
 'join_have_account' => 'Una akaunti tayari?',
 'join_proceed_login' => 'Endelea Kuingia',
 'join_plans_link' => 'Maelezo ya mipango',
 'join_new_cta' => 'Anza bila malipo',
 'join_existing_sub' => 'Endelea ulipoachia — shamba lako, maagizo na usajili wako vinakusubiri.',
 'join_fineprint' => 'Wanachama wapya wa makundi ya kulipia wanaweza kupata siku 30 za bure mara moja kwa kila akaunti. Makundi ya bure na yaliyokubaliwa hayatumii kipindi cha majaribio.',
 'intro_pill' => 'MWEZI 1 BURE · WANACHAMA WAPYA',
 'intro_s1_title' => 'Kilimo, kilichounganishwa.',
 'intro_s1_copy' => 'Safari yako ya kilimo inaanza hapa. Gundua njia bora ya kupanga shamba lako na kuungana na mfumo wa kilimo.',
 'intro_s2_title' => 'Fahamu shamba lako. Panga kwa uhakika.',
 'intro_s2_copy' => 'Sajili mashamba yako na mazao, rekodi shughuli kwenye kalenda yako, na weka kumbukumbu zote za kilimo mahali pamoja.',
 'intro_s3_title' => 'Uza zaidi. Nunua vizuri.',
 'intro_s3_copy' => 'Weka mazao yako sokoni, pokea maombi ya wanunuzi, na yajibu kwa kubofya mara moja — mawasiliano yako yanabaki faragha hadi ukubali.',
 'intro_s4_title' => 'Anza bila malipo. Pata ufikiaji kamili.',
 'intro_s4_copy' => 'Dai kipindi chako cha bure cha siku 30 cha mara moja kwenye makundi ya kulipa — kimefungamanishwa na akaunti yako, hakuna maelezo ya malipo yanayohitajika.',
 'intro_skip' => 'Ruka', 'intro_next' => 'Endelea', 'intro_back' => 'Nyuma',
 'intro_start' => 'Kuanza', 'intro_slide_of' => 'Mwongozo %1$d kati ya %2$d',
 'claim_cta' => 'Dai ufikiaji wako wa bure wa siku %1$d',
 'claim_note' => 'Dai sasa na dashibodi yako itafunguka mara moja — hakuna maelezo ya malipo yanayohitajika kwa kipindi cha jaribio.',
 'trial_active_copy' => 'Kipindi chako cha siku %1$d kinaendelea. Kila kitu katika aina yako kimefunguliwa — anza kazi.',
 'get_started_cta' => 'Anza — nenda kwenye dashibodi yako ya %1$s',
 'start_free' => 'Anza bila malipo',
 'role_farmer_question' => 'Wewe ni mkulima? Anza',
 'checklist_title' => 'Kuanza',
 'checklist_step_profile' => 'Kamilisha wasifu wa shamba lako',
 'checklist_step_claim' => 'Dai ufikiaji wako wa bure wa mara moja',
 'checklist_step_crop' => 'Ongeza zao lako la kwanza',
 'checklist_step_listing' => 'Weka mazao sokoni',
 'checklist_all_done' => 'Umekamilika — eneo lako la kazi la shamba limeanza kikamilifu.',
 'onboard_saved_claim' => 'Wasifu wa shamba lako uko tayari. Dai ufikiaji wako wa bure wa mara moja kwenye ukurasa huu — umesajiliwa kwa akaunti yako.',
 'onboard_id_skipped_key' => 'Wasifu wako umehifadhiwa bila nambari ya kitambulisho. Unaweza kuiongeza wakati wowote kutoka kwa wasifu wako.',
 'onboard_id_unconfigured' => 'Wasifu wako umehifadhiwa, lakini nambari yako ya kitambulisho haikuweza kuhifadhiwa kwa sababu usimbaji wa ID hujawekwa kwenye seva hii. Inaweza kuongezwa baadaye.',
 'registered_login_to_continue' => 'Akaunti yako ya VAYUMA imefunguliwa. Ingia ili kuchagua aina yako na kudai ufikiaji wako wa bure wa mara moja.',
 'trial_started_notice' => 'Ufikiaji wako wa bure wa siku %1$d umeanza. Unaisha %2$s.',
 'trial_unavailable_notice' => 'Kipindi cha bure hakipatikani kwa akaunti hii.',
 'trial_temporarily_unavailable' => 'Kuhifadhi kipindi cha hakuna-malipo hakupatikani kwa sasa. Tafadhali jaribu tena baadaye.',
 'trial_remind_soon_title' => 'Ufikiaji wako wa bure unaishia katika siku %1$d',
 'trial_remind_soon_body' => 'Kipindi chako cha bure kinaisha %1$s. Lipa kwenye ukurasa wa Malipo ili kuendelea kutumia dashibodi na zana zako bila kukatika.',
 'trial_remind_last_title' => 'Ufikiaji wako wa bure unaisha kesho',
 'trial_remind_last_body' => 'Kesho (%1$s) kipindi chako cha bure kinaisha. Lipa kwenye ukurasa wa Malipo ili kuendelea na ufikiaji kamili.',
 'trial_ended_title' => 'Ufikiaji wako wa bure umeisha',
 'trial_ended_body' => 'Siku 30 zako za bure zimeisha. Lipa kwenye ukurasa wa Malipo ili kurejesha ufikiaji kamili. VAYUMA TRIX AI inabaki kupatikana kwa wanachama walioingia.',
 'checklist_step_save' => 'Hifadhi mazao unayovutia nayo',
 'checklist_step_request' => 'Omba mazao kutoka sokoni',
 'value_title' => 'Pale ambayo mpango wako unakupa',
 'value_farmer_1' => 'Kumbukumbu za mashamba na mazao kwa kila shamba unaloshughulikia',
 'value_farmer_2' => 'Kalenda ya shamba na kupanga shughuli na arifa',
 'value_farmer_3' => 'Mauzo sokoni na maombi ya wanunuzi na usimamizi wa oda',
 'value_farmer_4' => 'Mwongozo wa hali ya hewa na kilimo ulipofaa',
 'value_buyer_1' => 'Tafuta na gundua mazao kutoka kwa wakulima',
 'value_buyer_2' => 'Hifadhi mazao na linganisha unayovutia nayo',
 'value_buyer_3' => 'Omba mazao na fuatiliza oda zako',
 'value_buyer_4' => 'Arifa za ndani kwa mabadiliko ya maombi',
 'value_transport_1' => 'Maombi ya usafirishaji kutoka kwenye mtiririko wa soko',
 'value_transport_2' => 'Historia ya usafirishaji kwenye eneo lako la kazi',
 'value_transport_3' => 'Arifa za ndani',
 'value_generic_1' => 'Dashibodi na eneo lako la kazi la aina yako',
 'value_generic_2' => 'Msaada wa VAYUMA TRIX AI',
 'value_generic_3' => 'Arifa za ndani',
 'value_generic_4' => 'Historia ya malipo na risiti',
 'value_note' => 'Ufikiaji wa huduma unategemea aina yako ya akaunti na mfumo.',
 'eval_listing_opportunity_title' => 'Weka %1$s sokoni',
 'eval_listing_opportunity_body' => 'Umesajili %1$s lakini baiado haijawekwa sokoni. Kuweka listing kunawawezesha wanunuzi kuipata na kuomba — hakuna kinachochapishwa kiotomatiki.',
 'eval_listing_opportunity_action' => 'Kagua na aandaa listing kutoka Ongeza Mazao — unathibitisha kila kitu kabla ya kuwachapisha.',
 'eval_order_followup_title' => 'Fuatilia ombi la mazao #%1$d',
 'eval_order_followup_body' => 'Umekubali ombi hili. Panga usafirishaji na uthibitishe maelezo ya malipo kupitia Maagizo Yangu.',
 'eval_order_followup_action' => 'Fungua Maagizo Yangu ili kusimamia ombi lililokubaliwa.',
 'prefs_title' => 'Mipangilio ya arifa',
 'prefs_intro' => 'Chagua wakati VAYUMA inaweza kukuarifu. Arifa za dharura hufika kila wakati.',
 'prefs_quiet_start' => 'Muda wa utulivu unaanza (si lazima)',
 'prefs_quiet_end' => 'Muda wa utulivu unaisha (si lazima)',
 'prefs_cap' => 'Idadi ya juu ya arifa kwa siku',
 'prefs_save' => 'Hifadhi mipangilio',
 'signal_paused_title' => 'Maombi yanasubiri kwenye listing yako ya %1$s iliyosimamishwa',
 'signal_paused_body' => 'Maombi %2$d ya mazao yamefika wakati listing yako ya %1$s ilikuwa imesimamishwa. Iendeshe upya ukiwa na mazao ya kutosha, au jibu maombi ili wanunuzi wasisubiri.',
 'signal_paused_action' => 'Fungua Mazao Yangu kuendesha listing upya au kusimamia maombi.',
 'signal_demand_title' => 'Wanunuzi wanaomba %1$s',
 'signal_demand_body' => 'Maombi %2$d ya %1$s (yanasubiri au yamekubaliwa) yameonekana sokoni katika siku %3$d zilizopita, na huuna listing inayotumika kwayo. Idadi imetoka kwenye maombi halisi ya sokoni.',
 'signal_demand_action' => 'Andaa listing kutoka Ongeza Mazao ukiwa na mazao — unathibitisha kila kitu kabla ya kuchapishwa.',
];

$translations['sw'] += [
 'auth_tagline' => 'Kuunganisha Kilimo. Kuwezesha Kila Mavuno.',
 'register_brand_message' => 'Jukwaa moja kwa kilimo bora, masoko bora na jamii imara za kilimo.',
 'register_step' => 'HATUA YA 1 KATI YA 3', 'register_title' => 'Fungua Akaunti Yako',
 'register_intro' => 'Jiunge na Mfumo Mahiri wa VAYUMA TRIX.', 'full_name' => 'Jina Kamili',
 'enter_full_name' => 'Weka jina lako kamili', 'phone_number' => 'Nambari ya Simu',
 'phone_example' => 'mf. 0712345678', 'phone_hint' => 'Tumia nambari ya simu utakayotumia kwa huduma za VAYUMA TRIX.',
 'email_address' => 'Barua Pepe', 'optional' => 'Si lazima', 'confirm_password' => 'Thibitisha Nenosiri',
 'create_password' => 'Tengeneza nenosiri imara', 'confirm_password_placeholder' => 'Thibitisha nenosiri lako',
 'password_hint' => 'Tumia angalau herufi 8.', 'weak_password' => 'Nenosiri dhaifu.',
 'moderate_password' => 'Nenosiri la wastani.', 'strong_password' => 'Nenosiri imara.',
 'very_strong_password' => 'Nenosiri imara sana.', 'passwords_match' => 'Manenosiri yanalingana.',
 'passwords_differ' => 'Manenosiri hayalingani.', 'password_minimum' => 'Nenosiri lazima liwe na angalau herufi 8.',
 'show_password' => 'Onyesha nenosiri', 'hide_password' => 'Ficha nenosiri',
 'agree_terms' => 'Nakubali', 'terms_of_service' => 'Masharti ya Huduma ya VAYUMA TRIX',
 'and' => 'na', 'privacy_policy' => 'Sera ya Faragha', 'continue' => 'Endelea',
 'already_account' => 'Tayari una akaunti ya VAYUMA TRIX?', 'login_brand_title' => 'Kukuza fursa, pamoja.',
 'login_brand_copy' => 'Mahali pa wakulima, wanunuzi na washirika wa kilimo kujenga mfumo imara wa chakula.',
 'market_access' => 'Ufikiaji wa soko', 'farm_insights' => 'Taarifa za kilimo', 'trusted_connections' => 'Mahusiano ya kuaminika',
 'member_sign_in' => 'INGIA KAMA MWANACHAMA', 'password_recovery_unavailable' => 'Kurejesha nenosiri hakupatikani kwa sasa.', 'or' => 'AU',
];

require __DIR__ . '/lang_ui.php';
require __DIR__ . '/lang_farm.php';
require __DIR__ . '/lang_ai_prefs.php';
require __DIR__ . '/lang_notifications.php';
require __DIR__ . '/lang_today.php';
require __DIR__ . '/lang_dashboard.php';

function t(string $key): string {
    global $translations, $current_language;
    return $translations[$current_language][$key] ?? $translations['en'][$key] ?? $key;
}

/** True when the interface is in Kiswahili. Pages with inline bilingual copy
 * use this to pick the Kiswahili text. */
function vayuma_lang_is_sw(): bool {
    global $current_language;
    return ($current_language ?? 'en') === 'sw';
}

/** Valid BCP-47 value for <html lang>. */
function vayuma_html_lang(): string {
    global $current_language;
    return vayuma_lang_is_sw() ? 'sw' : 'en';
}

/** Translate a navigation label defined in includes/workspace_nav.php. */
/** Time-of-day greeting in Nairobi time, through the dictionary (en/sw). */
function vayuma_greeting(): string {
    $hour = (int)(new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('G');
    $key = $hour < 12 ? 'greet_morning' : ($hour < 17 ? 'greet_afternoon' : 'greet_evening');
    $text = t($key);
    return $text === $key ? 'Good day' : $text;
}

function vayuma_nav_label(string $label): string {
    $translated = t('nav:' . $label);
    return $translated === 'nav:' . $label ? $label : $translated;
}

function vayuma_language_url(string $language): string {
    $params = $_GET;
    unset($params['lang']);
    $params['lang'] = $language;
    $path = strtok($_SERVER['REQUEST_URI'] ?? '/', '?');
    return $path . '?' . http_build_query($params);
}

/**
 * English / Kiswahili switch. $compact = true is the top-bar variant (short
 * EN / SW pills, its own landmark label); the stylesheet and helper script
 * are printed once per page even when both variants render.
 */
function vayuma_language_selector(bool $compact = false): void {
    global $current_language;
    static $assetsPrinted = false;
    if ($compact) {
        $printAssets = !$assetsPrinted;
        $assetsPrinted = true;
        ?>
    <nav class="va-language-selector va-language-selector--compact" aria-label="<?= htmlspecialchars(t('language'), ENT_QUOTES, 'UTF-8') ?> (English / Kiswahili)">
        <a href="<?= htmlspecialchars(vayuma_language_url('en'), ENT_QUOTES, 'UTF-8') ?>" lang="en" hreflang="en" title="English" class="<?= $current_language === 'en' ? 'active' : '' ?>"<?= $current_language === 'en' ? ' aria-current="true"' : '' ?>>EN</a>
        <a href="<?= htmlspecialchars(vayuma_language_url('sw'), ENT_QUOTES, 'UTF-8') ?>" lang="sw" hreflang="sw" title="Kiswahili" class="<?= $current_language === 'sw' ? 'active' : '' ?>"<?= $current_language === 'sw' ? ' aria-current="true"' : '' ?>>SW</a>
    </nav>
    <style>
    .va-language-selector--compact { display: inline-flex; align-items: center; gap: 4px; padding: 0; margin-left: auto; font-size: 12px; position: relative; z-index: 2; }
    .va-language-selector--compact a { display: inline-flex; align-items: center; justify-content: center; min-width: 40px; min-height: 36px; padding: 0 10px; border: 1px solid var(--va-border, rgba(255,255,255,.12)); border-radius: 999px; text-decoration: none; font-weight: 700; letter-spacing: .04em; color: var(--va-text-secondary, #9CAFA4); background: transparent; }
    .va-language-selector--compact a.active { background: var(--va-primary, #10B981); border-color: var(--va-primary, #10B981); color: #fff; }
    .va-language-selector--compact a:focus-visible { outline: 3px solid var(--va-primary, #10B981); outline-offset: 2px; }
    .va-language-selector--compact + .va-topbar--user { margin-left: 8px; }
    </style>
        <?php if ($printAssets): ?><script src="assets/js/vayuma-language.js?v=language-3" defer></script><?php endif;
        return;
    }
    $printAssets = !$assetsPrinted;
    $assetsPrinted = true;
    ?>
    
<style>
.va-language-selector {
  display: flex; align-items: center; justify-content: flex-start; gap: var(--va-space-2);
  flex-wrap: nowrap; padding: var(--va-space-2) var(--va-space-3);
  font-size: var(--va-font-size-sm); position: relative; z-index: 1000;
}
.va-language-selector span { font-weight: var(--va-font-weight-semibold); }
.va-language-selector a {
  display: inline-block; padding: var(--va-space-2) var(--va-space-3);
  border: 1px solid var(--va-border); border-radius: var(--va-radius-full);
  text-decoration: none; color: var(--va-text-secondary); font-weight: var(--va-font-weight-semibold);
  background: var(--va-surface);
}
.va-language-selector a.active {
  background: var(--va-primary); color: #fff; border-color: var(--va-primary);
}
.va-language-selector a:focus-visible { outline: 3px solid var(--va-primary); outline-offset: 2px; }
@media (max-width: 600px) { .va-language-selector { justify-content: flex-start; gap: var(--va-space-1); } }

.va-location-fields {
  border: 1px solid var(--va-border); border-radius: var(--va-radius-md);
  padding: var(--va-space-4); margin: var(--va-space-5) 0;
}
.va-location-fields legend {
  font-weight: var(--va-font-weight-bold); padding: 0 var(--va-space-2);
  color: var(--va-primary);
}
.va-location-grid {
  display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: var(--va-space-4);
}
.va-location-grid label {
  display: flex; flex-direction: column; gap: var(--va-space-1);
  font-weight: var(--va-font-weight-semibold);
}
.va-location-grid input, .va-location-grid select {
  width: 100%; padding: var(--va-space-3); border: 1px solid var(--va-border);
  border-radius: var(--va-radius); font: inherit; background: #fff;
}
.va-location-note {
  font-size: var(--va-font-size-xs); color: var(--va-text-muted);
  margin: var(--va-space-3) 0 0;
}
@media (max-width: 650px) { .va-location-grid { grid-template-columns: 1fr; } }
</style>
    <nav class="va-language-selector" aria-label="Language selection">
        <span><?= htmlspecialchars(t('language'), ENT_QUOTES, 'UTF-8') ?>:</span>
        <a href="<?= htmlspecialchars(vayuma_language_url('en'), ENT_QUOTES, 'UTF-8') ?>" lang="en" hreflang="en" class="<?= $current_language === 'en' ? 'active' : '' ?>"<?= $current_language === 'en' ? ' aria-current="true"' : '' ?>>English</a>
        <a href="<?= htmlspecialchars(vayuma_language_url('sw'), ENT_QUOTES, 'UTF-8') ?>" lang="sw" hreflang="sw" class="<?= $current_language === 'sw' ? 'active' : '' ?>"<?= $current_language === 'sw' ? ' aria-current="true"' : '' ?>>Kiswahili</a>
    </nav>
    <?php if ($printAssets): ?><script src="assets/js/vayuma-language.js?v=language-3" defer></script><?php endif; ?>
    <?php
}
