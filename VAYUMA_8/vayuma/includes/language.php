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
    // Fallback chain: session -> cookie (set on explicit choice) -> DB
    // preference when a connection is already available -> 'en'.
    $cookieLang = isset($_COOKIE['vayuma_lang']) && is_string($_COOKIE['vayuma_lang']) ? strtolower(trim($_COOKIE['vayuma_lang'])) : '';
    if ($cookieLang === 'sheng') $cookieLang = 'sw';
    if (in_array($cookieLang, $supported_languages, true)) {
        $_SESSION['vayuma_language'] = $cookieLang;
    } else {
        $_SESSION['vayuma_language'] = 'en';
        if (isset($conn) && $conn instanceof mysqli && !empty($_SESSION['user_id'])) {
            try {
                $uid = (int)$_SESSION['user_id'];
                $chk = $conn->query("SELECT preferred_lang FROM users WHERE id = " . $uid . " LIMIT 1");
                if ($chk && ($row = $chk->fetch_assoc()) && in_array((string)($row['preferred_lang'] ?? ''), $supported_languages, true)) {
                    $_SESSION['vayuma_language'] = (string)$row['preferred_lang'];
                }
            } catch (Throwable $e) {
                // Column may not exist yet (migration pending) — stay on 'en'.
            }
        }
    }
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
        // Remember across sessions/devices: 30-day cookie here, DB write via
        // api/preference.php (fired by vayuma-language.js), localStorage there too.
        if (!headers_sent()) {
            setcookie('vayuma_lang', $requested, [
                'expires' => time() + 2592000,
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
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
  'welcome_title'=>'Everything farming needs, in one place.',
  'ecosystem_intro'=>'VAYUMA TRIX AGRITECH INNOVATIONS KENYA brings farmers, buyers, consumers, transport providers, researchers, extension officers, cooperatives, and financial partners together in one integrated smart agricultural ecosystem.',
/* Next steps / immersive guidance (EN) */
'ns_title' => 'Your next step',
'ns_then' => 'Then',
'ns_label' => 'Next steps in VAYUMA',
'ns_progress' => 'Progress',
'ns_resume' => 'Resume where you left off',
'ns_audio' => 'Listen to guidance',
'ns_later' => 'Later',
'claim_trial' => 'Claim your 2-month free plan (61 free days)',
'claim_trial_detail' => 'KES 0 today. Full access for 61 free days, then the standard monthly fee. Cancel anytime.',
'trial_ending' => 'Free trial ends in %d days',
'trial_ending_detail' => 'Renew before you are charged.',
'renew' => 'Renew your plan',
'renew_detail' => 'Keep the calendar, weather alerts and marketplace active.',
'weather_to_calendar' => 'Turn today\'s forecast into a farm schedule',
'weather_to_calendar_detail' => 'You check the weather often. Turn today\'s forecast into a scheduled farm activity.',
'buyer_first_save' => 'Save produce you want',
'buyer_first_save_detail' => 'You browse the marketplace often. Save produce so reordering is one tap.',
'transporter_register_corridor' => 'Register your route corridor',
'transporter_register_corridor_detail' => 'Farmers and buyers can assign you haulage jobs.',
'extension_weather_triage' => 'High-priority weather advisory',
'extension_weather_triage_detail' => 'Prioritize farms whose activities clash with today\'s forecast.',
'input_seasonal_stock' => 'Stock seasonal inputs',
'input_seasonal_stock_detail' => 'Planting rains are near. List seed and fertiliser for farmers.',
],
'sw' => [
  'language'=>'Lugha', 'english'=>'Kiingereza', 'swahili'=>'Kiswahili',
  'welcome'=>'Karibu', 'welcome_back'=>'Karibu Tena', 'dashboard'=>'Dashibodi',
  'home'=>'Nyumbani', 'profile'=>'Wasifu', 'settings'=>'Mipangilio', 'logout'=>'Ondoka',
  'nav:Overview'=>'Muhtasari', 'nav:Dashboard'=>'Muhtasari', 'nav:Enterprises'=>'Mazao na Mifugo',
  'nav:Market'=>'Soko', 'nav:Marketplace'=>'Soko', 'nav:Tasks'=>'Kazi na Dawa', 'nav:Ledger'=>'Leja ya Fedha',
  'nav:Community'=>'Taarifa za Karibu', 'nav:Gov Schemes'=>'Miradi ya Serikali', 'nav:My Farms'=>'Mashamba Yangu',
  'nav:Tasks & Spray'=>'Kazi na Dawa', 'nav:Cashbook'=>'Leja ya Fedha', 'nav:Local Pulse'=>'Taarifa za Karibu', 'nav:+ Log'=>'+ Rekodi', 'nav:Log'=>'+ Rekodi', 'nav:Inbox'=>'Kikasha',
  'nav:Crops & Livestock'=>'Mazao na Mifugo', 'nav:Farm'=>'Shamba', 'nav:Market & Finance'=>'Soko na Fedha',
  'nav:Community & Advisory'=>'Jamii na Ushauri', 'nav:Account & Tools'=>'Akaunti na Zana', 'nav:List Produce'=>'Tangaza Mazao Sokoni',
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
/* Ledger: expense tracker (Phase 8) + recorded sales (Phase A). */
$translations['en'] += [
 'expense_title' => 'Expense Tracker',
 'expense_heading' => 'Farm Expenses',
        'expense_lead' => 'Log input costs and sales income by farm, plot and crop. Farm cashflow is all recorded sales minus all recorded expenses.',
 'expense_select_farm' => 'Select a farm to log expenses and sales.',
 'expense_select_farm_label' => 'Select your farm',
 'expense_add' => 'Add expense',
 'expense_cancel' => 'Cancel',
 'expense_name' => 'Expense name',
 'expense_name_placeholder' => 'e.g. DAP fertiliser',
 'expense_category' => 'Category',
 'expense_amount' => 'Amount',
 'expense_currency' => 'KES',
 'dashboard' => 'Dashboard',
 'expense_date' => 'Date',
 'expense_crop' => 'Crop (optional)',
 'expense_no_crop' => 'None',
 'expense_plot' => 'Plot (optional)',
 'expense_no_plot' => 'None',
 'expense_notes' => 'Notes',
 'expense_notes_placeholder' => 'Supplier, quantity, purpose…',
 'expense_total_expenses' => 'Total expenses',
 'expense_revenue' => 'Recorded sales',
 'expense_profit' => 'Profit',
 'expense_count' => 'Items logged',
        'expense_summary_unavailable' => 'Farm totals are temporarily unavailable. Your recorded transactions are unchanged.',
 'expense_no_expenses' => 'No expenses yet',
        'expense_no_expenses_body' => 'Log your first input cost to start tracking recorded farm expenses and cashflow.',
 'expense_delete' => 'Delete',
 'expense_delete_confirm' => 'Delete this expense?',
 'sale_title' => 'Recorded Sales',
 'sale_heading' => 'Sales & Income',
 'sale_lead' => 'Record cash received for each sale. Sales appear in the all-time farm cashflow summary.',
 'sale_add' => 'Add sale',
 'sale_name' => 'Sale name',
 'sale_name_placeholder' => 'e.g. Maize to NCPB',
 'sale_category' => 'Category',
 'sale_category_produce' => 'Produce',
 'sale_category_livestock' => 'Livestock',
 'sale_category_other' => 'Other income',
 'sale_amount' => 'Amount (KSh)',
 'sale_date' => 'Date',
 'sale_quantity' => 'Quantity (optional)',
 'sale_unit' => 'Unit',
 'sale_unit_none' => 'None',
 'sale_crop' => 'Crop (optional)',
 'sale_no_crop' => 'None',
 'sale_plot' => 'Plot (optional)',
 'sale_no_plot' => 'None',
 'sale_notes' => 'Notes',
 'sale_notes_placeholder' => 'Buyer, bags, price…',
 'sale_total' => 'Total sales',
 'sale_count' => 'Sales logged',
 'sale_no_sales' => 'No sales yet',
 'sale_no_sales_body' => 'Record your first sale so your farm cashflow reflects real income.',
 'sale_delete' => 'Delete',
 'sale_delete_confirm' => 'Delete this sale?',
];
/* Onboarding funnel, activation checklist and trial reminders (Step: journey). */
$translations['en'] += [
 'join_tag' => '2 MONTHS FREE · NEW MEMBERS',
 'join_title' => 'Getting started',
 'join_hero' => 'Accounts are created through VAYUMA staff onboarding. Claim yours with your National ID and phone number, register your sign-in, then activate your 61 free days.',
 'join_new_title' => 'Claim your account',
 'join_new_sub' => 'For staff-onboarded farmers, buyers and every agricultural partner.',
 'join_perk_fast' => 'Quick ID + phone check',
 'join_perk_docs' => 'No documents to upload',
 'join_perk_trial' => '61 free days on paid plans',
 'join_have_account' => 'Already have an account?',
 'join_proceed_login' => 'Proceed to Login',
 'join_plans_link' => 'Plan details',
 'join_new_cta' => 'Claim your account',
 'join_existing_sub' => 'Pick up where you left off — your farm, orders and subscription are waiting.',
 'join_fineprint' => 'New members on paid categories can claim one 61-day free access period, once per account. Free and negotiated categories do not use trials.',
 'intro_pill' => '2 MONTHS FREE · NEW MEMBERS',
 'intro_s1_title' => 'Welcome to VAYUMA TRIX',
 'intro_s1_copy' => 'Agriculture, connected. Your farm workspace, markets and agricultural services — one installed app for your phone.',
 'intro_s2_title' => 'Claim your account',
 'intro_s2_copy' => 'Accounts are created through VAYUMA staff onboarding. Verify with the National ID and phone number recorded by staff — it takes under a minute.',
 'intro_s3_title' => 'Register your sign-in',
 'intro_s3_copy' => 'Set the email address and password you will use when signing in. A 6-digit verification code is sent to your email to confirm it.',
 'intro_s4_title' => 'Activate 61 free days',
 'intro_s4_copy' => 'Claim your one-time 61-day free plan in Subscriptions & Billing — registered to your account, no payment details needed.',
 'intro_skip' => 'Skip', 'intro_next' => 'Next', 'intro_back' => 'Back',
 'intro_start' => 'Getting Started', 'intro_slide_of' => 'Tile %1$d of %2$d',
 'intro_step' => 'Step %1$d of %2$d',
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
 'registered_login_to_continue' => 'Your VAYUMA account is ready. Sign in to activate your one-time 61-day free plan.',
 'trial_started_notice' => 'Your %1$d-day free access has started. It ends on %2$s.',
 'trial_unavailable_notice' => 'A free access period is not available for this account.',
 'trial_temporarily_unavailable' => 'Trial activation is temporarily unavailable. Please try again later.',
 'trial_remind_soon_title' => 'Your free access ends in %1$d days',
 'trial_remind_soon_body' => 'Your free access period ends on %1$s. Renew on the Billing page to keep your dashboard, records and marketplace tools without interruption.',
 'trial_remind_last_title' => 'Your free access ends tomorrow',
 'trial_remind_last_body' => 'Tomorrow (%1$s) your free access period ends. Renew on the Billing page to keep full access.',
 'trial_ended_title' => 'Your free access has ended',
 'trial_ended_body' => 'Your 61-day free access has ended. Renew on the Billing page to restore full dashboard access. VAYUMA TRIX AI remains available to signed-in members.',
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
/* Subscribe / trial (Weather Intelligence & Smart Calendar spec) */
'subscribe_title' => 'Grow with VAYUMA',
'subscribe_copy' => 'Weather intelligence, smart calendar, AI agronomic advice and marketplace tools — one plan for your farm.',
'subscribe_plan' => 'Your plan',
'subscribe_price_note' => 'Billed every 30 days. Cancel anytime.',
'subscribe_trial_badge' => '61 days free',
'subscribe_free_trial' => 'Free trial',
'subscribe_zero_due' => 'KES 0 due today',
'subscribe_free_copy' => 'First 61 days FREE, then KES %1$s/month starting %2$s. Cancel anytime.',
'subscribe_thirty_days' => '61 days from now',
'claim_free_plan' => 'Claim 2-Month Free Plan',
'subscribe_trial_note' => 'One-time trial per account. No payment details needed. You will be reminded before it ends.',
'subscribe_trial_left' => 'Free trial: %1$d days left',
'subscribe_trial_ends' => 'Standard billing of KES %1$s/month starts %2$s',
'subscribe_trial_active' => 'Your free trial is already active. It ends on %1$s.',
'subscribe_not_eligible' => 'The free trial is not available for this account.',
'subscribe_subscribe_now' => 'Subscribe Now — KES %1$s/mo',
'subscribe_contact_support' => 'Contact VAYUMA support to activate a paid plan.',
'subscribe_no_plan' => 'No plan is configured for your category yet. Please contact VAYUMA support.',
'subscribe_monthly' => 'Monthly',
'subscribe_seasonal' => 'Seasonal',
'subscribe_trial_timeline' => 'Trial timeline',
'subscribe_step_today' => 'Today',
'subscribe_step_today_copy' => 'Full access to Weather, Calendar & AI Advisory — KES 0.00',
'subscribe_step_day23' => 'Day 23',
'subscribe_step_day23_copy' => 'Reminder sent before your trial ends',
'subscribe_step_day30' => 'Day 30',
'subscribe_step_day30_copy' => 'Standard KES %1$s/month billing starts unless canceled',
'manage' => 'Manage plan',
'go_to_dashboard' => 'Go to Dashboard',
'faq' => 'Frequently asked questions',
'faq_cancel' => 'Can I cancel anytime?',
'faq_cancel_answer' => 'Yes. Cancel before day 30 and you will not be charged. Your trial runs to its end date.',
'faq_trial_ends' => 'What happens when the trial ends?',
'faq_trial_ends_answer' => 'Standard billing of KES %1$s/month begins automatically unless you cancel.',
'faq_payment' => 'Which payment methods are supported?',
'faq_payment_answer' => 'M-Pesa STK Push, Airtel Money and debit/credit card via VAYUMA’s billing engine.',
'read_more' => 'Read more',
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

 	/* Conversational onboarding (Phase 2 — one question per screen). */
 	'onboarding_title' => 'VAYUMA TRIX',
 	'onboarding_welcome_heading' => 'Welcome back, {name}',
 	'onboarding_welcome_lead' => 'Choose your language, then we’ll set up your farm one step at a time.',
 	'onboarding_language' => 'Language',
 	'onboarding_get_started' => 'Get started',
 	'onboarding_go_dashboard' => 'Go to dashboard',
 	'onboarding_identity_heading' => 'What is your farm called?',
 	'onboarding_identity_lead' => 'Give your farm or shamba a name. You can add more farms later.',
 	'onboarding_farm_name' => 'Farm / shamba name',
 	'onboarding_back' => 'Back',
 	'onboarding_continue' => 'Continue',
 	'onboarding_already_heading' => 'You already have farms',
 	'onboarding_already_lead' => 'Your farm records are saved. You can manage them anytime from your dashboard.',
 	'onboarding_crops_heading' => 'What do you grow?',
 	'onboarding_crops_lead' => 'Pick your main crop first, then add any others you keep. This shapes your calendar and advice.',
 	'onboarding_crops_seasonal' => 'Seasonal crops',
 	'onboarding_crops_perennial' => 'Perennial crops',
 	'onboarding_crops_livestock' => 'Livestock',
 	'onboarding_crops_hint' => 'Tap a crop to select it. Choose one as your main enterprise.',
 	'onboarding_need_farm_first' => 'Please name your farm first.',
 	'onboarding_go_farm_name' => 'Go to farm name',
 	'onboarding_location_heading' => 'Where is your farm?',
 	'onboarding_location_lead' => 'Choose your county and sub-county so we can show local weather and market prices.',
 	'onboarding_select_county' => 'Select your county',
 	'onboarding_sub_county' => 'Sub-county',
 	'onboarding_ward' => 'Ward',
 	'onboarding_ward_optional' => '(optional)',
 	'onboarding_value_heading' => 'Your farm is ready',
 	'onboarding_value_lead' => 'Here’s what VAYUMA knows about your farm so far.',
 	'onboarding_location_not_set' => 'Location not set',
 	'onboarding_crops_count' => '{count} enterprise(s) recorded',
 	'onboarding_no_crops' => 'No crop recorded yet',
 	'onboarding_weather_heading' => 'Weather for your county',
 	'onboarding_weather_body' => 'Open the Weather card on your dashboard for today’s forecast and spray advisory.',
 	'onboarding_view_weather' => 'View weather',

 		/* Market map (Phase 4 — county/ward browse). */
 		'market_map_title' => 'Market Map',
 		'market_map_heading' => 'Find produce near you',
 		'market_map_lead' => 'Browse available produce by county, sub-county and ward.',
 		'market_map_county' => 'County',
 		'market_map_sub_county' => 'Sub-county',
 		'market_map_ward' => 'Ward',
 		'market_map_search' => 'Search produce',
 		'market_map_all_counties' => 'All counties',
 		'market_map_any_sub_county' => 'Any sub-county',
 		'market_map_any_ward' => 'Any ward',
 		'market_map_search_placeholder' => 'maize, beans, tomatoes…',
 		'market_map_browse' => 'Browse',
 		'market_map_clear' => 'Clear',
 		'market_map_counties' => 'Counties',
 		'market_map_available' => 'Available produce',
 		'market_map_listing' => 'listing(s)',
 		'market_map_all_listings' => 'All listings',
 		'market_map_none_found' => 'No produce found',
 		'market_map_none_body' => 'Try adjusting your county, sub-county or search.',
 		'market_map_clear_filters' => 'Clear filters',
 		'market_map_no_listings' => 'No produce listed yet',
 		'market_map_no_listings_body' => 'Farmers in your county haven’t listed any produce. Check back soon.',

 		/* RFQ (Phase 4 — request for quote). */
 		'rfq_title' => 'Request a Quote',
 		'rfq_heading' => 'What produce do you need?',
 		'rfq_lead' => 'Tell us what you’re looking for and farmers in your county can respond with quotes.',
 		'rfq_produce' => 'Produce type',
 		'rfq_produce_placeholder' => 'e.g. maize, beans, tomatoes',
 		'rfq_quantity' => 'Quantity',
 		'rfq_quantity_placeholder' => 'e.g. 500',
 		'rfq_unit' => 'Unit',
 		'rfq_unit_kg' => 'kg',
 		'rfq_unit_bag' => 'bag',
 		'rfq_unit_ton' => 'ton',
 		'rfq_unit_tonne' => 'tonne',
 		'rfq_unit_piece' => 'piece',
 		'rfq_unit_liter' => 'liter',
 		'rfq_county' => 'Your county',
 		'rfq_select_county' => 'Select your county',
 		'rfq_details' => 'Additional details (optional)',
 		'rfq_details_placeholder' => 'e.g. needed by Friday, organic preferred',
 		'rfq_post' => 'Post request',
 		'rfq_posted' => 'Your request has been posted. Farmers in your county will be notified.',
 		'rfq_my_requests' => 'My quote requests',
 		'rfq_no_requests' => 'You haven’t posted any quote requests yet.',
 		'rfq_respond' => 'Respond with quote',
 		'rfq_responses' => 'Responses',
 		'rfq_no_responses' => 'No responses yet.',
 		'rfq_nearby' => 'Quote requests near you',
 		'rfq_nearby_body' => 'Open requests from buyers. Respond with a quote to start a conversation.',
 		'rfq_back' => 'Back',
 		'rfq_view_market' => 'View marketplace',
 		];
$translations['sw'] += [
 'join_tag' => 'MIEZI 2 BURE · WANACHAMA WAPYA',
 'join_title' => 'Kuanza',
 'join_hero' => 'Akaunti hufunguliwa kupitia usajili wa wafanyakazi wa VAYUMA. Dai yako kwa nambari ya kitambulisho na simu, sajili kuingia kwako, kisha anzisha siku zako 61 za bure.',
 'join_new_title' => 'Dai akaunti yako',
 'join_new_sub' => 'Kwa wakulima, wanunuzi na kila mdau wa kilimo waliosajiliwa na wafanyakazi.',
 'join_perk_fast' => 'Ukaguzi wa haraka wa kitambulisho na simu',
 'join_perk_docs' => 'Hakuna nyaraka za kupakia',
 'join_perk_trial' => 'Siku 61 za bure kwa mipango ya kulipia',
 'join_have_account' => 'Una akaunti tayari?',
 'join_proceed_login' => 'Endelea Kuingia',
 'join_plans_link' => 'Maelezo ya mipango',
 'join_new_cta' => 'Dai akaunti yako',
 'join_existing_sub' => 'Endelea ulipoachia — shamba lako, maagizo na usajili wako vinakusubiri.',
 'join_fineprint' => 'Wanachama wapya wa makundi ya kulipia wanaweza kupata siku 61 za bure mara moja kwa kila akaunti. Makundi ya bure na yaliyokubaliwa hayatumii kipindi cha majaribio.',
 'intro_pill' => 'MIEZI 2 BURE · WANACHAMA WAPYA',
 'intro_s1_title' => 'Karibu VAYUMA TRIX',
 'intro_s1_copy' => 'Kilimo, kilichounganishwa. Eneo lako la kazi la shamba, masoko na huduma za kilimo — programu moja iliyosakinishwa kwenye simu yako.',
 'intro_s2_title' => 'Dai akaunti yako',
 'intro_s2_copy' => 'Akaunti hufunguliwa kupitia usajili wa wafanyakazi wa VAYUMA. Thibitisha kwa nambari ya kitambulisho na simu iliyorekodiwa na mfanyakazi — huchukua chini ya dakika moja.',
 'intro_s3_title' => 'Sajili kuingia kwako',
 'intro_s3_copy' => 'Weka anwani ya barua pepe na nenosiri utakayotumia kuingia. Msimbo wa tarakimu 6 wa uthibitisho hutumwa kwa barua pepe yako kuithibitisha.',
 'intro_s4_title' => 'Anzisha siku 61 za bure',
 'intro_s4_copy' => 'Dai mpango wako wa bure wa siku 61 mara moja kwenye Usajili na Malipo — umeunganishwa na akaunti yako, hakuna maelezo ya malipo yanayohitajika.',
 'intro_skip' => 'Ruka', 'intro_next' => 'Endelea', 'intro_back' => 'Nyuma',
 'intro_start' => 'Kuanza', 'intro_slide_of' => 'Kadi %1$d kati ya %2$d',
 'intro_step' => 'Hatua %1$d kati ya %2$d',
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
 'registered_login_to_continue' => 'Akaunti yako ya VAYUMA iko tayari. Ingia ili kuwasha mpango wako wa bure wa siku 61.',
 'trial_started_notice' => 'Ufikiaji wako wa bure wa siku %1$d umeanza. Unaisha %2$s.',
 'trial_unavailable_notice' => 'Kipindi cha bure hakipatikani kwa akaunti hii.',
 'trial_temporarily_unavailable' => 'Kuhifadhi kipindi cha hakuna-malipo hakupatikani kwa sasa. Tafadhali jaribu tena baadaye.',
 'trial_remind_soon_title' => 'Ufikiaji wako wa bure unaishia katika siku %1$d',
 'trial_remind_soon_body' => 'Kipindi chako cha bure kinaisha %1$s. Lipa kwenye ukurasa wa Malipo ili kuendelea kutumia dashibodi na zana zako bila kukatika.',
 'trial_remind_last_title' => 'Ufikiaji wako wa bure unaisha kesho',
 'trial_remind_last_body' => 'Kesho (%1$s) kipindi chako cha bure kinaisha. Lipa kwenye ukurasa wa Malipo ili kuendelea na ufikiaji kamili.',
 'trial_ended_title' => 'Ufikiaji wako wa bure umeisha',
 'trial_ended_body' => 'Siku zako 61 za bure zimeisha. Lipa kwenye ukurasa wa Malipo ili kurejesha ufikiaji kamili. VAYUMA TRIX AI inabaki kupatikana kwa wanachama walioingia.',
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
/* Subscribe / trial (Swahili) */
'subscribe_title' => 'Okoa na VAYUMA',
'subscribe_copy' => 'Mwongozo wa hewa, kalenda ya shamba, ushauri wa kilimo wa AI na zaidi ya zana za sokoni — mfumo mmoja wa shamba lako.',
'subscribe_plan' => 'Mpango wako',
'subscribe_price_note' => 'Lipwa kila siku 30. Utaweza kutegema wakati wowote.',
'subscribe_trial_badge' => 'Siku 30 za bure',
'subscribe_free_trial' => 'Kipindi cha bure',
'subscribe_zero_due' => 'KES 0 leo',
'subscribe_free_copy' => 'Siku 30 za kwanza za bure, tena KES %1$s/kwa mwezi kuanza %2$s. Teka wakati wowote.',
'subscribe_thirty_days' => 'kwa siku 30 kutoka sasa',
'claim_free_plan' => 'Dai Miezi Miwili Ya Bure',
'subscribe_trial_note' => 'Kipindi moja tu kwa akaunti. Hakuna maelezo ya malipo hushitaji. Atafanywa arifa kabla ya kumwisha.',
'subscribe_trial_left' => 'Kipindi cha bure: siku %1$d zimebaki',
'subscribe_trial_ends' => 'Malipo ya KES %1$s/kwa mwezi yataanza %2$s',
'subscribe_trial_active' => 'Kipindi chako cha bure kimeanzisha. Huchukua %1$s.',
'subscribe_not_eligible' => 'Kipindi cha bure hakiwezekani kwa akaunti hii.',
'subscribe_subscribe_now' => 'Inajesha Sasa — KES %1$s/kwa mwezi',
'subscribe_contact_support' => 'Wasiliana na msaada wa VAYUMA ili kuendesha mpango wa kulipa.',
'subscribe_no_plan' => 'Hakuna mpango uliowekwa kwa aina yako ya akaunti tafadhali wasiliana na msaada wa VAYUMA.',
'subscribe_monthly' => 'Kila mwezi',
'subscribe_seasonal' => 'Kila msimu',
'subscribe_trial_timeline' => 'Mpango wa kipindi',
'subscribe_step_today' => 'Leo',
'subscribe_step_today_copy' => 'Ufikiaji kamili wa hewa, kalenda na ushauri wa kilimo wa AI — KES 0.00',
'subscribe_step_day23' => 'Siku 23',
'subscribe_step_day23_copy' => 'Arifa itapigwa kabla ya kipindi kumwisha',
'subscribe_step_day30' => 'Siku 30',
'subscribe_step_day30_copy' => 'Malipo ya KES %1$s/kwa mwezi itaanza kwa kiotomatiki isipotegezwa',
'manage' => 'Simamia mpango',
'go_to_dashboard' => 'Nenda kwenye Dashibodi',
'faq' => 'Maswali yaliyoulizwa mara nyingi',
'faq_cancel' => 'Tunaweza kuteka wakati wowote?',
'faq_cancel_answer' => 'Ndiyo. Teke kabla ya siku 30 na hutaachwa malipo. Kipindi chako cha bure itakwenda mwisho wake.',
'faq_trial_ends' => 'Nini inapotokea kipindi cha bure kumwisha?',
'faq_trial_ends_answer' => 'Malipo ya KES %1$s/kwa mwezi itaanza kwa kiotomatiki isipotegezwa.',
'faq_payment' => 'Namba ya malipo yote ni zipi?',
'faq_payment_answer' => 'M-Pesa STK Push, Airtel Money na kadi ya kopa/kilele kupitia engu za malipo za VAYUMA.',
'read_more' => 'Elea zaidi',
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

 	/* Conversational onboarding (Phase 2 — one question per screen). */
 	'onboarding_title' => 'VAYUMA TRIX',
 	'onboarding_welcome_heading' => 'Karibu tena, {name}',
 	'onboarding_welcome_lead' => 'Chagua lugha yako, kisha tutaangalia shamba lako hatua kwa hatua.',
 	'onboarding_language' => 'Lugha',
 	'onboarding_get_started' => 'Anza',
 	'onboarding_go_dashboard' => 'Nenda kwenye dashibodi',
 	'onboarding_identity_heading' => 'Shamba lako linaitwa nani?',
 	'onboarding_identity_lead' => 'Panga jina la shamba au shamba lako. Unaweza kuongeza mashamba zaidi baadaye.',
 	'onboarding_farm_name' => 'Jina la shamba',
 	'onboarding_back' => 'Rudi',
 	'onboarding_continue' => 'Endelea',
 	'onboarding_already_heading' => 'Una mashamba tayari',
 	'onboarding_already_lead' => 'Rekodi za shamba zako zimesajiliwa. Unaweza kuhusu walitali baadaye kutoka kwenye dashibodi yako.',
 	'onboarding_crops_heading' => 'Unapenda nini?',
 	'onboarding_crops_lead' => 'Chagua zao kuu yako kwanza, kisha ongeze zao nyingine unachonunua. Hii itaangalia kalenda yako na ushauri.',
 	'onboarding_crops_seasonal' => 'Mazao ya Msimu',
 	'onboarding_crops_perennial' => 'Mazao ya Msimu Mrefu',
 	'onboarding_crops_livestock' => 'Mifugo',
 	'onboarding_crops_hint' => 'Piga kwenye zao ili kuchagua. Chagua mmoja kama kuu.',
 	'onboarding_need_farm_first' => 'Tafadhali jina shamba lako kwanza.',
 	'onboarding_go_farm_name' => 'Nenda kwenye jina la shamba',
 	'onboarding_location_heading' => 'Shamba lako uko wapi?',
 	'onboarding_location_lead' => 'Chagua kaunti na wilaya yako tuone hali ya hewa na bei za soko ya karibu.',
 	'onboarding_select_county' => 'Chagua kaunti yako',
 	'onboarding_sub_county' => 'Wilaya',
 	'onboarding_ward' => 'Baraza',
 	'onboarding_ward_optional' => '(si lazima)',
 	'onboarding_value_heading' => 'Shamba lako liko tayari',
 	'onboarding_value_lead' => 'Hapa ni kitambulisho cha VAYUMA kuhusu shamba lako mpaka sasa.',
 	'onboarding_location_not_set' => 'Eneo halijatolewa',
 	'onboarding_crops_count' => '{count} miradi yaliyopimwa',
 	'onboarding_no_crops' => 'Hakuna zao ziliopimwa',
 	'onboarding_weather_heading' => 'Hali ya hewa ya kaunti yako',
 	'onboarding_weather_body' => 'Fungua card ya Hali ya hewa kwenye dashibodi yako kwa utabiri wa lewa na ushauri wa kupigwa dawa.',
 	'onboarding_view_weather' => 'Angalia hali ya hewa',

 	/* Market map (Phase 4 — county/ward browse). */
 	'market_map_title' => 'Ramani ya Soko',
 	'market_map_heading' => 'Pata mazao karibu na wewe',
 	'market_map_lead' => 'Tembelea mazao yaliyopatikana kama ya kaunti, wilaya na baraza.',
 	'market_map_county' => 'Kaunti',
 	'market_map_sub_county' => 'Wilaya',
 	'market_map_ward' => 'Baraza',
 	'market_map_search' => 'Tafuta mazao',
 	'market_map_all_counties' => 'Kaunti zote',
 	'market_map_any_sub_county' => 'Wilaya yoyote',
 	'market_map_any_ward' => 'Baraza yoyote',
 	'market_map_search_placeholder' => 'maize, beans, tomatoes…',
 	'market_map_browse' => 'Tembelea',
 	'market_map_clear' => 'Futa',
 	'market_map_counties' => 'Kaunti',
 	'market_map_available' => 'Mazao yaliyopatikana',
 	'market_map_listing' => 'fichezi',
 	'market_map_all_listings' => 'Fichezi zote',
 	'market_map_none_found' => 'Hakuna mazao yaliyopatikana',
 	'market_map_none_body' => 'Jaribu kubadilika kaunti, wilaya au tafuta.',
 	'market_map_clear_filters' => 'Futa screens',
 	'market_map_no_listings' => 'Hakuna mazao yalisajiliwa',
 	'market_map_no_listings_body' => 'Wakulima katika kaunti yako hawalisajili mazao yoyote. Angalia baadaye.',

 	/* RFQ (Phase 4 — request for quote). */
 	'rfq_title' => 'Omba Bei',
 	'rfq_heading' => 'Unahitaji mazao nini?',
 	'rfq_lead' => 'Tuelewe unahitaji nini na wakulima katika kaunti yako wataweza kuwa na malipo.',
 	'rfq_produce' => 'Aina ya mazao',
 	'rfq_produce_placeholder' => 'mf. mahindi, minji, nyanya',
 	'rfq_quantity' => 'Kiasi',
 	'rfq_quantity_placeholder' => 'mf. 500',
 	'rfq_unit' => 'Kifao',
 	'rfq_unit_kg' => 'kg',
 	'rfq_unit_bag' => 'bao',
 	'rfq_unit_ton' => 'tonne',
 	'rfq_unit_tonne' => 'tonne',
 	'rfq_unit_piece' => 'sehemu',
 	'rfq_unit_liter' => 'lita',
 	'rfq_county' => 'Kaunti yako',
 	'rfq_select_county' => 'Chagua kaunti yako',
 	'rfq_details' => 'Maelezo yingine (si lazima)',
 	'rfq_details_placeholder' => 'mf. inahitaji Juma, organic',
 	'rfq_post' => 'Ieleze ombi',
 	'rfq_posted' => 'Ombi yako imelelewa. Wakulima katika kaunti yako watapatikana.',
 	'rfq_my_requests' => 'Ombi yangu za bei',
 	'rfq_no_requests' => 'Bado umeeleza ombi yoyote.',
 	'rfq_respond' => 'Jibu na bei',
 	'rfq_responses' => 'Majibu',
 	'rfq_no_responses' => 'Hakuna majibu tena.',
 	'rfq_nearby' => 'Ombi za bei karibu na wewe',
 	'rfq_nearby_body' => 'Ombi zilizo na vipande kutoka kwa wanunuzi. Jibu na bei ili kuanzia mazungumzo.',
 	'rfq_back' => 'Rudi',
 	'rfq_view_market' => 'Tembelea soko',

 	/* Offline-first data entry (Phase 5). */
 	'offline_status_checking' => 'Inaangalia mtandao…',
 	'offline_status_offline' => 'Hauna mtandao — mabadiliko yamehifadhiwa kwenye kifaa hiki',
 	'offline_status_all_synced' => 'Mabadiliko yote yamesawazishwa',
 	'offline_status_last_synced' => 'Imesawazishwa mwisho',
 	'offline_sync_queue' => 'Foleni ya kusawazisha',
 	'offline_sync_now' => 'Sawazisha sasa',
 	'offline_clear_all' => 'Futa yote',
 	'offline_nothing_waiting' => 'Hakuna kinachosubiri kusawazishwa',
 	'offline_all_synced' => 'Kila kitu kimesawazishwa.',
 	'offline_saved_locally' => 'Imehifadhiwa kwenye kifaa hiki. Itasawazishwa ukiwa na mtandao.',
 	'offline_synced_success' => '%d itemi zimesawazishwa.',
 	'offline_sync_failed' => 'Baadhi ya vitu havikusawazishwa. Tutajaribu tena ukiwa na mtandao.',

 	/* Expense tracker (Phase 8). */
 	'expense_title' => 'Expense Tracker',
 	'expense_heading' => 'Farm Expenses',
        'expense_lead' => 'Log input costs and sales income by farm, plot and crop. Farm cashflow is all recorded sales minus all recorded expenses.',
 	'expense_select_farm' => 'Select a farm to log expenses and sales.',
 	'expense_select_farm_label' => 'Select your farm',
 	'expense_add' => 'Add expense',
 	'expense_cancel' => 'Cancel',
 	'expense_name' => 'Expense name',
 	'expense_name_placeholder' => 'e.g. DAP fertiliser',
 	'expense_category' => 'Category',
 	'expense_amount' => 'Amount',
 	'expense_currency' => 'KES',
 	'dashboard' => 'Muhtasari',
 	'expense_date' => 'Date',
 	'expense_crop' => 'Crop (optional)',
 	'expense_no_crop' => 'None',
 	'expense_plot' => 'Plot (optional)',
 	'expense_no_plot' => 'None',
 	'expense_notes' => 'Notes',
 	'expense_notes_placeholder' => 'Supplier, quantity, purpose…',
 	'expense_total_expenses' => 'Total expenses',
 	'expense_revenue' => 'Recorded sales',
 	'expense_profit' => 'Profit',
 	'expense_count' => 'Items logged',
        'expense_summary_unavailable' => 'Farm totals are temporarily unavailable. Your recorded transactions are unchanged.',
 	'expense_no_expenses' => 'No expenses yet',
        'expense_no_expenses_body' => 'Log your first input cost to start tracking recorded farm expenses and cashflow.',
 	'expense_delete' => 'Delete',
 	'expense_delete_confirm' => 'Delete this expense?',

 /* Recorded sales (Phase A). English until a full translation lands. */
 'sale_title' => 'Recorded Sales',
 'sale_heading' => 'Sales & Income',
 'sale_lead' => 'Record cash received for each sale. Sales appear in the all-time farm cashflow summary.',
 'sale_add' => 'Add sale',
 'sale_name' => 'Sale name',
 'sale_name_placeholder' => 'e.g. Maize to NCPB',
 'sale_category' => 'Category',
 'sale_category_produce' => 'Produce',
 'sale_category_livestock' => 'Livestock',
 'sale_category_other' => 'Other income',
 'sale_amount' => 'Amount (KSh)',
 'sale_date' => 'Date',
 'sale_quantity' => 'Quantity (optional)',
 'sale_unit' => 'Unit',
 'sale_unit_none' => 'None',
 'sale_crop' => 'Crop (optional)',
 'sale_no_crop' => 'None',
 'sale_plot' => 'Plot (optional)',
 'sale_no_plot' => 'None',
 'sale_notes' => 'Notes',
 'sale_notes_placeholder' => 'Buyer, bags, price…',
 'sale_total' => 'Total sales',
 'sale_count' => 'Sales logged',
 'sale_no_sales' => 'No sales yet',
 'sale_no_sales_body' => 'Record your first sale so your farm cashflow reflects real income.',
 'sale_delete' => 'Delete',
 'sale_delete_confirm' => 'Delete this sale?',

 	/* Government schemes (Phase 8). */
 	'scheme_title' => 'Government Schemes',
 	'scheme_heading' => 'Government Support',
 	'scheme_lead' => 'Check your eligibility for subsidised fertiliser, seed, credit and other government programmes.',
 	'scheme_checker_heading' => 'Check your eligibility',
 	'scheme_checker_lead' => 'Tell us about your farm and we match you to programmes you qualify for.',
 	'scheme_farm_size' => 'Farm size (acres)',
 	'scheme_farm_size_placeholder' => 'e.g. 2.5',
 	'scheme_county' => 'County',
 	'scheme_select_county' => 'Select your county',
 	'scheme_crop_type' => 'Main crop type',
 	'scheme_crop_type_placeholder' => 'e.g. Maize, Dairy',
 	'scheme_farmer_type' => 'Farmer type',
 	'scheme_farmer_type_smallholder' => 'Smallholder',
 	'scheme_farmer_type_commercial' => 'Commercial',
 	'scheme_youth' => 'Youth farmer (under 35)',
 	'scheme_women' => 'Women farmer',
 	'scheme_disability' => 'Person with disability',
 	'scheme_check' => 'Check matches',
 	'scheme_match' => 'Match',
 	'scheme_match_percent' => '% match',
 	'scheme_no_match' => 'No matches yet. Adjust your answers to see more programmes.',
 	'scheme_apply' => 'Apply',
 	'scheme_more_info' => 'More info',

 	/* Seasonal task planner (Phase 8). */
 	'season_title' => 'Seasonal Task Planner',
 	'season_heading' => 'Seasonal Tasks',
 	'season_lead' => 'Stage-based tasks for your crops: land prep, planting, tending, harvest.',
 	'season_land_prep' => 'Land preparation',
 	'season_planting' => 'Planting',
 	'season_tending' => 'Tending',
 	'season_harvest' => 'Harvest',
 	'season_current' => 'Current season',
 	'season_no_crops' => 'No crops with planting dates yet. Add crops to see stage-based tasks.',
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
 /* Next steps / immersive guidance (SW) */
 'ns_title' => 'Hatua yako inayofuata',
 'ns_then' => 'Kisha',
 'ns_label' => 'Hatua zinazofuata kwenye VAYUMA',
 'ns_progress' => 'Usekeseji',
 'ns_resume' => 'Geuza unapoamka',
 'ns_audio' => 'Sikiliza ushauri',
 'ns_later' => 'Baadaye',
 'claim_trial' => 'Dai mpango wako wa bure wa miezi miwili (siku 61)',
 'claim_trial_detail' => 'KES 0 leo. Ufikiaji kamili kwa siku 61 za bure, kisha ada ya kawaida ya kila mwezi.',
 'trial_ending' => 'Mwezi wa bure unaisha siku %d',
 'trial_ending_detail' => 'Badowa kabla ya kuwa na malipo.',
 'renew' => 'Badowa mpango wako',
 'renew_detail' => 'Ukiwa na malipo, utaweza kuweka kalenda na hewa.',
 'weather_to_calendar' => 'Badilisha eneo la hewa kuwa shughuli',
 'weather_to_calendar_detail' => 'Umeangalia hali ya hewa mara nyingi. Geuza ulinganisho wa mvua kwenye kalenda yako ya shamba.',
 'buyer_first_save' => 'Hifadhi mazao unayotaka',
 'buyer_first_save_detail' => 'Umeangalia soko mara nyingi. Hifadhi mazao ili kuagiza tena kwa mguso mmoja.',
 'transporter_register_corridor' => 'Weka corridori yako ya safari',
 'transporter_register_corridor_detail' => 'Wakulima na wanunuzi wanaweza kukupa kazi ya usafiri.',
 'extension_weather_triage' => 'Ushauri wa hechuni wa hali ya hewa',
 'extension_weather_triage_detail' => 'Hebu kuzingatia mali ya kilimo ambayo hali ya hewa ibambi.',
 'input_seasonal_stock' => 'Hifadhi vipande vya msimu',
 'input_seasonal_stock_detail' => 'Mvuke ni ya karibu. Nenepa mbegu na mbolea kwa wakulima.',
 ];

$translations['en'] += [
	/* Offline-first status (Phase 5) — EN source strings (missing EN keys
	   previously surfaced raw identifiers like offline_status_all_synced). */
	'offline_status_checking' => 'Checking connection…',
	'offline_status_offline' => 'You are offline — changes are saved on this device',
	'offline_status_all_synced' => 'All changes synced',
	'offline_status_last_synced' => 'Last synced',
	'offline_sync_queue' => 'Sync queue',
	'offline_sync_now' => 'Sync now',
	'offline_clear_all' => 'Clear all',
	'offline_nothing_waiting' => 'Nothing waiting to sync',
	'offline_all_synced' => 'Everything is synced.',
	'offline_saved_locally' => 'Saved on this device. It will sync when you are back online.',
	'offline_synced_success' => '%d item(s) synced successfully.',
	'offline_sync_failed' => 'Some items could not sync. We will retry when you are back online.',
	/* Add Produce quick-select chips + photo card */
	'produce_chips_crops' => 'Quick select crop',
	'produce_chips_units' => 'Quick select unit',
	'produce_chip_maize' => 'Maize',
	'produce_chip_beans' => 'Beans',
	'produce_chip_potatoes' => 'Potatoes',
	'produce_chip_tomatoes' => 'Tomatoes',
	'produce_chip_kale' => 'Kale / Sukuma Wiki',
	'produce_chip_cabbage' => 'Cabbage',
	'produce_chip_avocado' => 'Avocado',
	'produce_chip_milk' => 'Milk',
	'produce_chip_eggs' => 'Eggs',
	'produce_unit_bag90' => '90kg Bag',
	'produce_unit_bag50' => '50kg Bag',
	'produce_unit_crate' => 'Crate',
	'produce_unit_kg' => 'Kg',
	'produce_unit_litres' => 'Litres',
	'produce_unit_trays' => 'Trays',
	'produce_unit_bunch' => 'Bunch',
	'produce_availability' => 'Availability',
	'produce_photo_title' => 'Camera / Upload Photo',
	'produce_photo_hint' => 'Tap to take or choose a clear photo of your produce. JPG, PNG or WEBP, up to 5MB.',
	'produce_photo_remove' => 'Remove photo',
	'produce_photo_invalid' => 'Tafadhali chagua picha ya JPG, PNG au WEBP isiyozidi 5MB.',
	'mkt_search_ph' => 'Tafuta mahindi, maharagwe, nyanya, mahali...',
	'mkt_location_ph' => 'Mahali',
	'mkt_min_price' => 'Bei ya chini (KES)',
	'mkt_max_price' => 'Bei ya juu (KES)',
	'mkt_all_categories' => 'Kategoria zote',
	'mkt_availability' => 'Upatikanaji',
	'mkt_avail_all' => 'Upatikanaji wote',
	'mkt_avail_ready' => 'Tayari Sasa',
	'mkt_avail_preharvest' => 'Kabla ya Kuvuna',
	'mkt_avail_bulk' => 'Jumla / Kwingi',
	'mkt_verified_only' => 'Wauzaji waliothibitishwa tu',
	'mkt_verified_required_title' => 'Orodhesha sokoni wazi',
	'mkt_verified_required_body' => 'Mkulima yeyote anaweza kuorodhesha mazao yake sokoni wazi — yanaonekana mara moja unapochapisha. Wasifu uliokamilika unapata beji ya Uthibitisho wateja wanachuja kwayo.',
	'mkt_verified_required_cta' => 'Kamilisha wasifu wako',
	'mkt_view_details' => 'Tazama Maelezo',
	'mkt_order_reserve' => 'Agiza / Hifadhi',
	'mkt_message_seller' => 'Tuma Ujumbe kwa Muuzaji',
	'mkt_your_listing' => 'Bidhaa Yako',
	'mkt_manage_listing' => 'Dhibiti Bidhaa',
	'msg_seller_title' => 'Tuma ujumbe kwa muuzaji',
	'msg_seller_ph' => 'Uliza kuhusu wingi, kuchukua au kusafirisha...',
	'msg_seller_send' => 'Tuma Ujumbe',
	'msg_seller_sent' => 'Ujumbe umetumwa. Muuzaji atauona kwenye kikasha chake.',
	'msg_seller_gate' => 'Kamilisha usanidi wa wasifu wako ili kuwatumia wauzaji ujumbe.',
	'mkt_search_title' => 'Tafuta Soko la VAYUMA',
	'mkt_search_btn' => 'Tafuta',
	'mkt_clear' => 'Safisha',
	'mkt_sort_latest' => 'Mpya kwanza',
	'mkt_sort_price_low' => 'Bei: chini hadi juu',
	'mkt_sort_price_high' => 'Bei: juu hadi chini',
	'mkt_sort_name' => 'Jina: A hadi Z',
	'mkt_quantity' => 'Kiasi',
	'mkt_price' => 'Bei',
	'mkt_seller' => 'Muuzaji',
	'mkt_available_badge' => 'Inapatikana',
	'mkt_fresh_title' => 'Mazao Mapya ya Wakulima',
	'mkt_empty_feed' => 'Bado hakuna mazao sokoni. Kuwa mkulima wa kwanza — gusa + Uza ili kuuza mazao yako.',
	'mkt_field_guides' => 'Miongozo ya Shamba',
	'mkt_empty_search' => 'Hatukupata bidhaa zinazofanana na utafutaji wako. Jaribu lingine.',
	'mkt_empty_none' => 'Wakulima bado hawajataja mazao kwenye VAYUMA.',
	'mkt_filter_counties' => 'Kaunti zote',
	'mkt_filter_verified' => 'Waliothibitishwa',
	'mkt_filter_more' => 'Vichujio Zaidi',
	'mkt_filter_clear' => 'Ondoa Vyote',
	'mkt_filter_apply' => 'Tumia',
	'mkt_listings' => 'matangazo',
	'mkt_promo_title' => 'Soko la Moja kwa Moja — Mkulima kwa Mnunuzi',
	'mkt_promo_sub' => 'Hakuna madalali • Bei za wazi',
	'mkt_empty_title' => 'Bado hakuna mazao sokoni',
	'mkt_empty_desc' => 'Orodhesha mazao yako ya kwanza na wanunuzi watayaona mara moja — weka bei kwa kipimo na uonyeshe iko tayari, kabla ya mavuno au jumla.',
	'mkt_list_produce' => 'Orodhesha Mazao',
	'mkt_tab_store' => 'Duka',
	'mkt_tab_wanted' => 'Maombi ya Ununuzi',
	'mkt_tab_orders' => 'Oda Zangu',
	'mkt_load_more' => 'Pakia Zaidi',
	'mkt_search_crops' => 'Tafuta mazao...',
	'mkt_sell' => '+ Uza',
	'mkt_cat_cereals' => 'Nafaka',
	'mkt_cat_veggies' => 'Mboga',
	'mkt_cat_fruits' => 'Matunda',
	'mkt_cat_dairy' => 'Maziwa',
	'mkt_cat_animals' => 'Wanyama',
	'mkt_cat_seeds' => 'Mbegu',
	'mkt_cat_inputs' => 'Pembejeo',
	'mkt_cat_all' => 'Zote',
	'mkt_wanted_title' => 'Maombi ya ununuzi kutoka wanunuzi',
	'mkt_wanted_lead' => 'Wanunuzi wanachapisha mazao wanayohitaji. Jibu na stoki yako, bei na masharti ya kufikisha.',
	'mkt_wanted_cta' => 'Tangaza ombi la ununuzi',
	'mkt_wanted_empty_title' => 'Bado hakuna maombi ya ununuzi',
	'mkt_wanted_empty_desc' => 'Tangaza unachohitaji na wakulima wa kaunti yako watataarifiwa — au tazama kinachouzwa sasa hivi.',
	'mkt_wanted_browse' => 'Tazama kinachouzwa',
	'mkt_quote_respond' => 'Jibu na bei',
	'mkt_my_quotes' => 'Nukuu Zangu',
	'mkt_my_quotes_lead' => 'Ofa za wanunuzi na majibu yako — yote hufanyika hapa VAYUMA.',
	'mkt_quote_accept' => 'Kubali',
	'mkt_quote_counter' => 'Ofa Nyingine',
	'mkt_quote_decline' => 'Kataa',
	'mkt_quote_withdraw' => 'Ondoa',
	'mkt_quote_saving' => 'Inahifadhi…',
	'mkt_quote_from' => 'Kutoka ',
	'mkt_quote_to' => 'Kwa ',
	'mkt_quote_buyer' => 'mnunuzi',
	'mkt_quote_seller' => 'muuzaji',
	'mkt_quote_listing' => 'Orodha',
	'mkt_quote_counter_ph' => 'Ofa Yako (KES)',
	];

$translations['sw'] += [
	'produce_chips_crops' => 'Chagua mazao haraka',
	'produce_chips_units' => 'Chagua kipimo haraka',
	'produce_chip_maize' => 'Mahindi',
	'produce_chip_beans' => 'Maharagwe',
	'produce_chip_potatoes' => 'Viazi',
	'produce_chip_tomatoes' => 'Nyanya',
	'produce_chip_kale' => 'Sukuma Wiki',
	'produce_chip_cabbage' => 'Kabichi',
	'produce_chip_avocado' => 'Parachichi',
	'produce_chip_milk' => 'Maziwa',
	'produce_chip_eggs' => 'Mayai',
	'produce_unit_bag90' => 'Begi ya 90kg',
	'produce_unit_bag50' => 'Begi ya 50kg',
	'produce_unit_crate' => 'Kreti',
	'produce_unit_kg' => 'Kg',
	'produce_unit_litres' => 'Lita',
	'produce_unit_trays' => 'Trela',
	'produce_unit_bunch' => 'Mgongo',
	'produce_availability' => 'Upatikanaji',
	'produce_photo_title' => 'Kamera / Pakia Picha',
	'produce_photo_hint' => 'Gusa kuchukua au kuchagua picha wazi ya mazao yako. JPG, PNG au WEBP, isiyozidi 5MB.',
	'produce_photo_remove' => 'Ondoa picha',
	'produce_photo_invalid' => 'Please choose a JPG, PNG or WEBP image no larger than 5MB.',
	'mkt_search_ph' => 'Search maize, beans, tomatoes, location...',
	'mkt_location_ph' => 'Location',
	'mkt_min_price' => 'Min KES',
	'mkt_max_price' => 'Max KES',
	'mkt_all_categories' => 'All categories',
	'mkt_availability' => 'Availability',
	'mkt_avail_all' => 'All availability',
	'mkt_avail_ready' => 'Ready Now',
	'mkt_avail_preharvest' => 'Pre-Harvest',
	'mkt_avail_bulk' => 'Bulk / Wholesale',
	'mkt_verified_only' => 'Verified sellers only',
	'mkt_verified_required_title' => 'List to the open market',
	'mkt_verified_required_body' => 'Any farmer can list their produce on the open market — it goes live the moment you publish. A completed profile earns the Verified badge that buyers filter by.',
	'mkt_verified_required_cta' => 'Complete your profile',
	'mkt_view_details' => 'View Details',
	'mkt_order_reserve' => 'Order / Reserve',
	'mkt_message_seller' => 'Message Seller',
	'mkt_your_listing' => 'Your Listing',
	'mkt_manage_listing' => 'Manage Listing',
	'msg_seller_title' => 'Message the seller',
	'msg_seller_ph' => 'Ask about quantity, pickup or delivery...',
	'msg_seller_send' => 'Send Message',
	'msg_seller_sent' => 'Message sent. The seller will see it in their inbox.',
	'msg_seller_gate' => 'Complete your profile setup to message sellers.',
	'mkt_search_title' => 'Search VAYUMA Market',
	'mkt_search_btn' => 'Search',
	'mkt_clear' => 'Clear',
	'mkt_sort_latest' => 'Newest first',
	'mkt_sort_price_low' => 'Price: low to high',
	'mkt_sort_price_high' => 'Price: high to low',
	'mkt_sort_name' => 'Name: A to Z',
	'mkt_quantity' => 'Quantity',
	'mkt_price' => 'Price',
	'mkt_seller' => 'Seller',
	'mkt_available_badge' => 'Available',
	'mkt_fresh_title' => 'Fresh Farmer Produce',
	'mkt_empty_feed' => 'No produce listed yet. Be the first farmer — tap + Sell to list your harvest.',
	'mkt_field_guides' => 'Field guides',
	'mkt_empty_search' => 'We could not find any active listings matching your search. Try another search.',
	'mkt_empty_none' => 'Farmers have not listed any produce on VAYUMA yet.',
	'mkt_filter_counties' => 'All Counties',
	'mkt_filter_verified' => 'Verified',
	'mkt_filter_more' => 'More filters',
	'mkt_filter_clear' => 'Clear all',
	'mkt_filter_apply' => 'Apply',
	'mkt_listings' => 'listings',
	'mkt_promo_title' => 'Direct Farm-to-Buyer Market',
	'mkt_promo_sub' => 'Zero middlemen • Transparent pricing',
	'mkt_empty_title' => 'No produce listed yet',
	'mkt_empty_desc' => 'List your first product and buyers can find it straight away — set your price per unit and mark it ready, pre-harvest or bulk.',
	'mkt_list_produce' => 'List Produce',
	'mkt_tab_store' => 'Store',
	'mkt_tab_wanted' => 'Buy requests',
	'mkt_tab_orders' => 'My Orders',
	'mkt_load_more' => 'Load more products',
	'mkt_search_crops' => 'Search crops...',
	'mkt_sell' => '+ Sell',
	'mkt_cat_cereals' => 'Cereals',
	'mkt_cat_veggies' => 'Veggies',
	'mkt_cat_fruits' => 'Fruits',
	'mkt_cat_dairy' => 'Dairy',
	'mkt_cat_animals' => 'Animals',
	'mkt_cat_seeds' => 'Seeds',
	'mkt_cat_inputs' => 'Inputs',
	'mkt_cat_all' => 'All',
	'mkt_wanted_title' => 'Buy requests from buyers',
	'mkt_wanted_lead' => 'Buyers post the produce they need. Respond with your stock, price and delivery terms.',
	'mkt_wanted_cta' => 'Post a buyer request',
	'mkt_wanted_empty_title' => 'No open buyer requests yet',
	'mkt_wanted_empty_desc' => 'Post what you need and farmers in your county are notified — or browse what is for sale right now.',
	'mkt_wanted_browse' => 'Browse what is for sale',
	'mkt_quote_respond' => 'Respond with a quote',
	'mkt_my_quotes' => 'My Quotes',
	'mkt_my_quotes_lead' => 'Buyer offers and your responses — all handled right here in VAYUMA.',
	'mkt_quote_accept' => 'Accept',
	'mkt_quote_counter' => 'Counter',
	'mkt_quote_decline' => 'Decline',
	'mkt_quote_withdraw' => 'Withdraw',
	'mkt_quote_saving' => 'Saving…',
	'mkt_quote_from' => 'From ',
	'mkt_quote_to' => 'To ',
	'mkt_quote_buyer' => 'buyer',
	'mkt_quote_seller' => 'seller',
	'mkt_quote_listing' => 'Listing',
	'mkt_quote_counter_ph' => 'Counter (KES)',
	];

require __DIR__ . '/lang_ui.php';
require __DIR__ . '/lang_farm.php';
require __DIR__ . '/lang_ai_prefs.php';
require __DIR__ . '/lang_notifications.php';
require __DIR__ . '/lang_today.php';
require __DIR__ . '/lang_dashboard.php';
require __DIR__ . '/lang_intel.php';
require __DIR__ . '/lang_setup.php';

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
    .va-language-selector--compact { display: inline-flex; align-items: center; gap: 2px; height: 32px; padding: 2px; margin-left: auto; font-size: 11px; position: relative; z-index: 2; border: 1px solid var(--border-subtle, rgba(255,255,255,.12)); border-radius: 9999px; background: var(--bg-surface-elevated, rgba(23,34,28,.9)); }
    .va-language-selector--compact a { display: inline-flex; align-items: center; justify-content: center; min-width: 34px; height: 26px; min-height: 26px; padding: 0 10px; border: 1px solid transparent; border-radius: 9999px; text-decoration: none; font-weight: 700; letter-spacing: .04em; color: var(--text-secondary, #9CAFA5); background: transparent; transition: background-color .15s ease, color .15s ease; }
    .va-language-selector--compact a.active { background: var(--accent-primary, #10B981); border-color: var(--accent-primary, #10B981); color: #03140D; }
    .va-language-selector--compact a:focus-visible { outline: 3px solid var(--accent-primary, #10B981); outline-offset: 2px; }
    .va-language-selector--compact + .va-topbar--user { margin-left: 8px; }
    </style>
        <?php if ($printAssets): ?><script src="assets/js/vayuma-language.js?v=language-4" defer></script><?php endif;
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
    <?php if ($printAssets): ?><script src="assets/js/vayuma-language.js?v=language-4" defer></script><?php endif; ?>
    <?php
}
