<?php
/**
 * VAYUMA — Shared dashboard UI for every non-farmer workspace.
 *
 * Gives buyer, consumer, transport, researcher, extension, cooperative,
 * finance and the shared stakeholder core the same building blocks as the
 * farmer dashboard:
 *   - farmer-style header (greeting, bell with unread badge, quick links);
 *   - KPI cards (through vayuma_stat_grid; unknown values show "—");
 *   - grouped sections (.vy-dash-group / .fw-section), lists and empty
 *     states with exactly one call to action pointing at a real page;
 *   - per-card fault isolation: vayuma_rd_card() runs one card and, if any
 *     query or helper throws, swaps it for a short notice so a missing or
 *     empty table never blanks the page.
 *
 * Rules: read-only (no farm_notifications writes, no AI calls), every query
 * is prepared and scoped to the signed-in member, every value is escaped
 * with ENT_QUOTES/UTF-8, NULL and 0000-00-00 dates render as "—", "today"
 * is Africa/Nairobi. Strings are English and Kiswahili only.
 */

if (!defined('VAYUMA_RD_TZ')) define('VAYUMA_RD_TZ', 'Africa/Nairobi');

/* ------------------------------------------------------------------ text */

function vayuma_rd_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** Active language ('en' | 'sw'). Pass a value to force it (tests); pass '' to reset. */
function vayuma_rd_lang(?string $force = null): string
{
    static $forced = null;
    if ($force !== null) $forced = ($force === 'sw' || $force === 'en') ? $force : null;
    if ($forced !== null) return $forced;
    return function_exists('vayuma_lang_is_sw') && vayuma_lang_is_sw() ? 'sw' : 'en';
}

function vayuma_rd_dict(): array
{
    return [
        'en' => [
            'bell' => 'Notifications',
            'bell_unread' => 'Notifications, %d unread',
            'quick_label' => 'Quick links',
            'card_unavailable' => 'This section is temporarily unavailable. The rest of your dashboard still works.',
            'view_all' => 'View all',
            'edit' => 'Edit',
            'date_today' => 'Today',
            'date_tomorrow' => 'Tomorrow',
            'date_yesterday' => 'Yesterday',
            'not_set' => 'Not set',
            // statuses
            'st_pending' => 'Pending', 'st_accepted' => 'Accepted', 'st_declined' => 'Declined', 'st_rejected' => 'Declined',
            'st_completed' => 'Completed', 'st_cancelled' => 'Cancelled', 'st_in_progress' => 'In progress', 'st_requested' => 'Open',
            'st_in_transit' => 'In transit', 'st_delivered' => 'Delivered', 'st_planned' => 'Planned', 'st_active' => 'Active',
            'st_paused' => 'Paused', 'st_closed' => 'Closed', 'st_paid' => 'Paid', 'st_verified' => 'Verified',
            'st_unverified' => 'Not verified', 'st_due' => 'Due', 'st_overdue' => 'Overdue', 'st_upcoming' => 'Upcoming',
            // groups
            'grp_orders' => 'Orders & requests', 'grp_saved' => 'Saved produce', 'grp_market' => 'Marketplace',
            'grp_work' => 'Your work', 'grp_exchange' => 'Requests & offers', 'grp_profile' => 'Profile',
            'grp_insights' => 'Insights', 'grp_field' => 'Field work', 'grp_tools' => 'Tools',
            // quick links
            'q_market' => 'Marketplace', 'q_orders' => 'My orders', 'q_deliveries' => 'Deliveries', 'q_profile' => 'Profile',
            'q_plan' => 'My plan', 'q_jobs' => 'Jobs', 'q_vehicle' => 'Vehicle & route', 'q_requests' => 'Requests',
            'q_offers' => 'Offers', 'q_directory' => 'Directory', 'q_support' => 'Support inbox', 'q_visits' => 'Visits',
            'q_reports' => 'Reports', 'q_farmers' => 'Farmers', 'q_add_produce' => 'List produce', 'q_programmes' => 'Programmes',
            'q_browse' => 'Categories',
            // buyer / consumer
            'sec_open_t' => 'Requests awaiting sellers',
            'sec_open_s' => 'Orders you placed that a seller has not answered yet.',
            'sec_open_et' => 'No open requests',
            'sec_open_eb' => 'When you request produce, it waits here until the seller replies.',
            'sec_orders_t' => 'Recent orders',
            'sec_orders_s' => 'Your latest orders and their status.',
            'sec_orders_et' => 'No orders yet',
            'sec_orders_eb' => 'Find produce on Market Connect and place your first order.',
            'sec_saved_t' => 'Saved produce',
            'sec_saved_s' => 'Listings you saved to come back to.',
            'sec_saved_et' => 'Nothing saved yet',
            'sec_saved_eb' => 'Save listings you like on the marketplace to compare them later.',
            'cta_market' => 'Browse marketplace',
            'order_n' => 'Order #%d',
            'seller' => 'Seller: %s',
            'per_unit' => 'KSh %1$s per %2$s',
            // transport
            'sec_jobs_t' => 'Open jobs',
            'sec_jobs_s' => 'Delivery requests waiting for a transporter.',
            'sec_jobs_et' => 'No open jobs right now',
            'sec_jobs_eb' => 'New delivery requests from buyers and farmers appear here.',
            'cta_jobs' => 'Open delivery network',
            'sec_del_t' => 'My deliveries',
            'sec_del_s' => 'Jobs you accepted that are not delivered yet.',
            'sec_del_et' => 'No active deliveries',
            'sec_del_eb' => 'Accept an open job to start a delivery.',
            'cta_del' => 'See open jobs',
            'sec_veh_t' => 'Vehicle & route',
            'sec_veh_s' => 'What buyers and farmers see about your service.',
            'sec_veh_et' => 'Add your vehicle and route',
            'sec_veh_eb' => 'Tell customers what you drive, how much you carry and where you operate.',
            'cta_veh' => 'Update transport profile',
            'route' => '%1$s → %2$s',
            'pickup_on' => 'Pickup %s',
            // exchange
            'sec_in_t' => 'Incoming requests',
            'sec_in_s' => 'Members asking about your offers.',
            'sec_fin_t' => 'Financing requests',
            'sec_fin_s' => 'Farmers and groups asking about your financing offers.',
            'sec_coop_t' => 'Member & group requests',
            'sec_coop_s' => 'Farmers and groups asking about your cooperative offers.',
            'sec_in_et' => 'No requests yet',
            'sec_in_eb' => 'Requests on your offers appear here. Publish an offer so members can reach you.',
            'sec_offers_t' => 'Your offers',
            'sec_offers_s' => 'What you have published on VAYUMA Exchange.',
            'sec_offers_et' => 'No offers published',
            'sec_offers_eb' => 'Publish a service, product or programme so the right members can find you.',
            'cta_offer' => 'Publish an offer',
            'sec_sent_t' => 'Requests you sent',
            'sec_sent_s' => 'Your requests to other members and their replies.',
            'sec_sent_et' => 'No requests sent',
            'sec_sent_eb' => 'Browse the exchange to request data, services or collaboration.',
            'cta_exchange' => 'Browse the exchange',
            'from' => 'From %s',
            'member' => 'Member',
            // insights
            'sec_ins_t' => 'Market insights',
            'sec_ins_s' => 'Produce in demand across VAYUMA in the last 30 days (real order counts).',
            'sec_ins_et' => 'No market activity yet',
            'sec_ins_eb' => 'Demand trends appear once members place orders.',
            'cta_open_market' => 'Open marketplace',
            'ins_orders_1' => '1 order',
            'ins_orders_n' => '%d orders',
            'ins_listings' => '%d available listings',
            // extension
            'sec_sup_t' => 'Support requests',
            'sec_sup_s' => 'Farmers asking you for help, newest first.',
            'sec_sup_et' => 'No support requests',
            'sec_sup_eb' => 'Requests from farmers appear here when they ask for your help.',
            'cta_sup' => 'Open support inbox',
            'sec_vis_t' => 'Upcoming visits',
            'sec_vis_s' => 'Planned farm visits, soonest first.',
            'sec_vis_et' => 'No visits planned',
            'sec_vis_eb' => 'Plan a farm visit to keep track of your field work.',
            'cta_vis' => 'Plan a visit',
            'sec_fu_t' => 'Follow-ups',
            'sec_fu_s' => 'Report follow-up dates that are due or coming up.',
            'sec_fu_et' => 'No follow-ups due',
            'sec_fu_eb' => 'Add a follow-up date to a field report and it will show here.',
            'cta_fu' => 'Open field reports',
            // profile
            'sec_prof_t' => 'Your profile',
            'sec_prof_s' => 'How other members see you.',
            'sec_prof_et' => 'Complete your profile',
            'sec_prof_eb' => 'A complete profile helps farmers and partners trust and find you.',
            'cta_prof' => 'Complete profile',
            'f_vehicle' => 'Vehicle', 'f_capacity' => 'Capacity', 'f_area' => 'Operating area', 'f_status' => 'Verification',
            'f_institution' => 'Institution', 'f_research_area' => 'Research area', 'f_location' => 'Location',
            'f_organization' => 'Organisation', 'f_specialization' => 'Specialisation', 'f_coverage' => 'Coverage area',
            'f_coop_name' => 'Cooperative', 'f_members' => 'Members', 'f_type' => 'Type', 'f_services' => 'Services',
            'f_county' => 'County', 'f_business' => 'Business', 'f_focus' => 'Service focus',
            // role headers
            'k_buyer' => 'Buyer workspace', 'k_consumer' => 'Consumer workspace', 'k_transport_provider' => 'Transport provider',
            'k_researcher' => 'Researcher', 'k_extension_officer' => 'Agricultural extension officer', 'k_cooperative' => 'Cooperative',
            'k_financial_institution' => 'Financial institution', 'k_generic' => '%s workspace',
            'sub_buyer' => 'Your orders, requests and saved produce in one place.',
            'sub_consumer' => 'Track your orders and find fresh produce near you.',
            'sub_transport_provider' => 'Open jobs, your deliveries and your vehicle details at a glance.',
            'sub_researcher' => 'Your requests, market insights and research profile.',
            'sub_extension_officer' => 'Support requests, farm visits and follow-ups that need you.',
            'sub_cooperative' => 'Member requests, your offers and cooperative produce.',
            'sub_financial_institution' => 'Financing requests, your offers and your institution profile.',
            'sub_generic' => 'Requests, offers and the people you work with across VAYUMA.',
            'tool_ai' => 'VAYUMA TRIX AI', 'tool_settings' => 'Profile & settings',
            // marketplace listings (buyer / consumer)
            'sec_listings_t' => 'Fresh on the marketplace',
            'sec_listings_s' => 'The latest produce farmers have listed.',
            'sec_listings_et' => 'No produce available',
            'sec_listings_eb' => 'No produce is currently available. New listings appear here as farmers add them.',
            'sec_listings_err' => 'Produce listings unavailable. Please try again later.',
            'farmer' => 'Farmer: %s',
            'remove' => 'Remove', 'remove_confirm' => 'Remove this saved item?', 'remove_label' => 'Remove %s from saved items',
            'saved_unavailable' => 'Saved items are temporarily unavailable.',
            'orders_unavailable' => 'Recent orders are temporarily unavailable.',
            'review_payment' => 'Review payment',
            // tools
            'sec_short_t' => 'More shortcuts',
            'sec_short_s' => 'Pages you open often.',
            'sec_tools_t' => 'Quick actions',
            'sec_tools_s' => 'Open the tools you use most.',
        ],
        'sw' => [
            'bell' => 'Arifa',
            'bell_unread' => 'Arifa, %d hazijasomwa',
            'quick_label' => 'Viungo vya haraka',
            'card_unavailable' => 'Sehemu hii haipatikani kwa sasa. Sehemu nyingine za dashibodi bado zinafanya kazi.',
            'view_all' => 'Tazama zote',
            'edit' => 'Hariri',
            'date_today' => 'Leo',
            'date_tomorrow' => 'Kesho',
            'date_yesterday' => 'Jana',
            'not_set' => 'Haijawekwa',
            'st_pending' => 'Inasubiri', 'st_accepted' => 'Imekubaliwa', 'st_declined' => 'Imekataliwa', 'st_rejected' => 'Imekataliwa',
            'st_completed' => 'Imekamilika', 'st_cancelled' => 'Imeghairiwa', 'st_in_progress' => 'Inaendelea', 'st_requested' => 'Wazi',
            'st_in_transit' => 'Njiani', 'st_delivered' => 'Imefikishwa', 'st_planned' => 'Imepangwa', 'st_active' => 'Hai',
            'st_paused' => 'Imesitishwa', 'st_closed' => 'Imefungwa', 'st_paid' => 'Imelipwa', 'st_verified' => 'Imethibitishwa',
            'st_unverified' => 'Haijathibitishwa', 'st_due' => 'Inadaiwa', 'st_overdue' => 'Imechelewa', 'st_upcoming' => 'Inakuja',
            'grp_orders' => 'Oda na maombi', 'grp_saved' => 'Mazao uliyohifadhi', 'grp_market' => 'Soko',
            'grp_work' => 'Kazi yako', 'grp_exchange' => 'Maombi na ofa', 'grp_profile' => 'Wasifu',
            'grp_insights' => 'Maarifa', 'grp_field' => 'Kazi za shambani', 'grp_tools' => 'Zana',
            'q_market' => 'Soko', 'q_orders' => 'Oda zangu', 'q_deliveries' => 'Usafirishaji', 'q_profile' => 'Wasifu',
            'q_plan' => 'Mpango wangu', 'q_jobs' => 'Kazi', 'q_vehicle' => 'Gari na njia', 'q_requests' => 'Maombi',
            'q_offers' => 'Ofa', 'q_directory' => 'Saraka', 'q_support' => 'Maombi ya msaada', 'q_visits' => 'Ziara',
            'q_reports' => 'Ripoti', 'q_farmers' => 'Wakulima', 'q_add_produce' => 'Orodhesha mazao', 'q_programmes' => 'Programu',
            'q_browse' => 'Aina za mazao',
            'sec_open_t' => 'Maombi yanayosubiri wauzaji',
            'sec_open_s' => 'Oda ulizoweka ambazo muuzaji bado hajajibu.',
            'sec_open_et' => 'Hakuna maombi yaliyo wazi',
            'sec_open_eb' => 'Ukiomba mazao, ombi lako litasubiri hapa hadi muuzaji ajibu.',
            'sec_orders_t' => 'Oda za karibuni',
            'sec_orders_s' => 'Oda zako za karibuni na hali yake.',
            'sec_orders_et' => 'Bado hakuna oda',
            'sec_orders_eb' => 'Tafuta mazao kwenye Market Connect na uweke oda yako ya kwanza.',
            'sec_saved_t' => 'Mazao uliyohifadhi',
            'sec_saved_s' => 'Matangazo uliyohifadhi ili urudi baadaye.',
            'sec_saved_et' => 'Bado hujahifadhi chochote',
            'sec_saved_eb' => 'Hifadhi matangazo unayopenda sokoni ili uyalinganishe baadaye.',
            'cta_market' => 'Vinjari soko',
            'order_n' => 'Oda #%d',
            'seller' => 'Muuzaji: %s',
            'per_unit' => 'KSh %1$s kwa %2$s',
            'sec_jobs_t' => 'Kazi zilizo wazi',
            'sec_jobs_s' => 'Maombi ya usafirishaji yanayosubiri msafirishaji.',
            'sec_jobs_et' => 'Hakuna kazi zilizo wazi kwa sasa',
            'sec_jobs_eb' => 'Maombi mapya ya usafirishaji kutoka kwa wanunuzi na wakulima yataonekana hapa.',
            'cta_jobs' => 'Fungua mtandao wa usafirishaji',
            'sec_del_t' => 'Usafirishaji wangu',
            'sec_del_s' => 'Kazi ulizokubali ambazo bado hazijafikishwa.',
            'sec_del_et' => 'Hakuna usafirishaji unaoendelea',
            'sec_del_eb' => 'Kubali kazi iliyo wazi ili uanze usafirishaji.',
            'cta_del' => 'Tazama kazi zilizo wazi',
            'sec_veh_t' => 'Gari na njia',
            'sec_veh_s' => 'Kile wanunuzi na wakulima wanaona kuhusu huduma yako.',
            'sec_veh_et' => 'Ongeza gari na njia yako',
            'sec_veh_eb' => 'Waeleze wateja gari unaloendesha, unabeba kiasi gani na unafanya kazi wapi.',
            'cta_veh' => 'Sasisha wasifu wa usafiri',
            'route' => '%1$s → %2$s',
            'pickup_on' => 'Kuchukua %s',
            'sec_in_t' => 'Maombi yanayoingia',
            'sec_in_s' => 'Wanachama wanaouliza kuhusu ofa zako.',
            'sec_fin_t' => 'Maombi ya ufadhili',
            'sec_fin_s' => 'Wakulima na vikundi wanaouliza kuhusu ofa zako za ufadhili.',
            'sec_coop_t' => 'Maombi ya wanachama na vikundi',
            'sec_coop_s' => 'Wakulima na vikundi wanaouliza kuhusu ofa za chama chako.',
            'sec_in_et' => 'Bado hakuna maombi',
            'sec_in_eb' => 'Maombi kuhusu ofa zako yataonekana hapa. Chapisha ofa ili wanachama wakufikie.',
            'sec_offers_t' => 'Ofa zako',
            'sec_offers_s' => 'Ulichochapisha kwenye VAYUMA Exchange.',
            'sec_offers_et' => 'Hakuna ofa zilizochapishwa',
            'sec_offers_eb' => 'Chapisha huduma, bidhaa au programu ili wanachama wanaofaa wakupate.',
            'cta_offer' => 'Chapisha ofa',
            'sec_sent_t' => 'Maombi uliyotuma',
            'sec_sent_s' => 'Maombi yako kwa wanachama wengine na majibu yao.',
            'sec_sent_et' => 'Hujatuma maombi',
            'sec_sent_eb' => 'Vinjari ofa ili uombe data, huduma au ushirikiano.',
            'cta_exchange' => 'Vinjari ofa',
            'from' => 'Kutoka kwa %s',
            'member' => 'Mwanachama',
            'sec_ins_t' => 'Maarifa ya soko',
            'sec_ins_s' => 'Mazao yanayohitajika kote VAYUMA katika siku 30 zilizopita (idadi halisi ya oda).',
            'sec_ins_et' => 'Bado hakuna shughuli sokoni',
            'sec_ins_eb' => 'Mwelekeo wa mahitaji utaonekana wanachama wakianza kuweka oda.',
            'cta_open_market' => 'Fungua soko',
            'ins_orders_1' => 'Oda 1',
            'ins_orders_n' => 'Oda %d',
            'ins_listings' => 'Matangazo %d yanapatikana',
            'sec_sup_t' => 'Maombi ya msaada',
            'sec_sup_s' => 'Wakulima wanaokuomba msaada, mapya kwanza.',
            'sec_sup_et' => 'Hakuna maombi ya msaada',
            'sec_sup_eb' => 'Maombi ya wakulima yataonekana hapa wakiomba msaada wako.',
            'cta_sup' => 'Fungua maombi ya msaada',
            'sec_vis_t' => 'Ziara zijazo',
            'sec_vis_s' => 'Ziara za shambani zilizopangwa, za karibu kwanza.',
            'sec_vis_et' => 'Hakuna ziara zilizopangwa',
            'sec_vis_eb' => 'Panga ziara ya shambani ili ufuatilie kazi yako ya shambani.',
            'cta_vis' => 'Panga ziara',
            'sec_fu_t' => 'Ufuatiliaji',
            'sec_fu_s' => 'Tarehe za ufuatiliaji wa ripoti zinazodaiwa au zinazokuja.',
            'sec_fu_et' => 'Hakuna ufuatiliaji unaodaiwa',
            'sec_fu_eb' => 'Ongeza tarehe ya ufuatiliaji kwenye ripoti ya shambani nayo itaonekana hapa.',
            'cta_fu' => 'Fungua ripoti za shambani',
            'sec_prof_t' => 'Wasifu wako',
            'sec_prof_s' => 'Jinsi wanachama wengine wanavyokuona.',
            'sec_prof_et' => 'Kamilisha wasifu wako',
            'sec_prof_eb' => 'Wasifu kamili huwasaidia wakulima na washirika kukuamini na kukupata.',
            'cta_prof' => 'Kamilisha wasifu',
            'f_vehicle' => 'Gari', 'f_capacity' => 'Uwezo wa kubeba', 'f_area' => 'Eneo la kazi', 'f_status' => 'Uthibitisho',
            'f_institution' => 'Taasisi', 'f_research_area' => 'Eneo la utafiti', 'f_location' => 'Mahali',
            'f_organization' => 'Shirika', 'f_specialization' => 'Utaalamu', 'f_coverage' => 'Eneo la huduma',
            'f_coop_name' => 'Chama', 'f_members' => 'Wanachama', 'f_type' => 'Aina', 'f_services' => 'Huduma',
            'f_county' => 'Kaunti', 'f_business' => 'Biashara', 'f_focus' => 'Huduma kuu',
            'k_buyer' => 'Eneo la mnunuzi', 'k_consumer' => 'Eneo la mlaji', 'k_transport_provider' => 'Mtoa huduma za usafiri',
            'k_researcher' => 'Mtafiti', 'k_extension_officer' => 'Afisa ugani wa kilimo', 'k_cooperative' => 'Chama cha ushirika',
            'k_financial_institution' => 'Taasisi ya fedha', 'k_generic' => 'Eneo la kazi: %s',
            'sub_buyer' => 'Oda zako, maombi na mazao uliyohifadhi mahali pamoja.',
            'sub_consumer' => 'Fuatilia oda zako na upate mazao mabichi karibu nawe.',
            'sub_transport_provider' => 'Kazi zilizo wazi, usafirishaji wako na maelezo ya gari lako kwa haraka.',
            'sub_researcher' => 'Maombi yako, maarifa ya soko na wasifu wako wa utafiti.',
            'sub_extension_officer' => 'Maombi ya msaada, ziara za shambani na ufuatiliaji unaokuhitaji.',
            'sub_cooperative' => 'Maombi ya wanachama, ofa zako na mazao ya chama.',
            'sub_financial_institution' => 'Maombi ya ufadhili, ofa zako na wasifu wa taasisi yako.',
            'sub_generic' => 'Maombi, ofa na watu unaofanya nao kazi kote VAYUMA.',
            'tool_ai' => 'VAYUMA TRIX AI', 'tool_settings' => 'Wasifu na mipangilio',
            'sec_listings_t' => 'Mapya sokoni',
            'sec_listings_s' => 'Mazao ya karibuni yaliyoorodheshwa na wakulima.',
            'sec_listings_et' => 'Hakuna mazao kwa sasa',
            'sec_listings_eb' => 'Hakuna mazao yanayopatikana kwa sasa. Matangazo mapya yataonekana hapa wakulima wakiyaongeza.',
            'sec_listings_err' => 'Matangazo ya mazao hayapatikani. Tafadhali jaribu tena baadaye.',
            'farmer' => 'Mkulima: %s',
            'remove' => 'Ondoa', 'remove_confirm' => 'Ondoa bidhaa hii uliyohifadhi?', 'remove_label' => 'Ondoa %s kwenye bidhaa ulizohifadhi',
            'saved_unavailable' => 'Bidhaa ulizohifadhi hazipatikani kwa sasa.',
            'orders_unavailable' => 'Oda za karibuni hazipatikani kwa sasa.',
            'review_payment' => 'Kagua malipo',
            'sec_short_t' => 'Njia za mkato zaidi',
            'sec_short_s' => 'Kurasa unazofungua mara kwa mara.',
            'sec_tools_t' => 'Vitendo vya haraka',
            'sec_tools_s' => 'Fungua zana unazotumia mara kwa mara.',
        ],
    ];
}

function vayuma_rd_t(string $key, ...$args): string
{
    static $dict = null;
    $dict ??= vayuma_rd_dict();
    $lang = vayuma_rd_lang();
    $text = $dict[$lang][$key] ?? $dict['en'][$key] ?? $key;
    return $args ? sprintf($text, ...$args) : $text;
}

/* ------------------------------------------------------------------ dates */

/** Today in Nairobi (Y-m-d). */
function vayuma_rd_today(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone(VAYUMA_RD_TZ)))->format('Y-m-d');
}

/** A real calendar date (Y-m-d) or null for NULL, '', 0000-00-00 and junk. */
function vayuma_rd_ymd($value): ?string
{
    if (!is_string($value) || strlen($value) < 10) return null;
    $day = substr($value, 0, 10);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m)) return null;
    if ((int)$m[1] < 1900 || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
    return $day;
}

/** Friendly date ("Today", "Tomorrow", "3 Dec 2026") or "—" when unknown. */
function vayuma_rd_date($value, ?string $today = null): string
{
    $day = vayuma_rd_ymd($value);
    if ($day === null) return '—';
    $tz = new DateTimeZone(VAYUMA_RD_TZ);
    $today = vayuma_rd_ymd($today) ?? vayuma_rd_today();
    $diff = (int)(new DateTimeImmutable($today, $tz))->diff(new DateTimeImmutable($day, $tz))->format('%r%a');
    if ($diff === 0) return vayuma_rd_t('date_today');
    if ($diff === 1) return vayuma_rd_t('date_tomorrow');
    if ($diff === -1) return vayuma_rd_t('date_yesterday');
    $d = new DateTimeImmutable($day, $tz);
    return vayuma_rd_lang() === 'sw' ? $d->format('j/n/Y') : $d->format('j M Y');
}

/* ------------------------------------------------------------------ queries */

/** One prepared COUNT(*) AS n query, or null when it cannot run (missing table/column). */
function vayuma_rd_count($conn, string $sql, string $types = '', ...$params): ?int
{
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) return null;
        if ($types !== '') $stmt->bind_param($types, ...$params);
        if (!$stmt->execute()) { $stmt->close(); return null; }
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $stmt->close();
        return is_array($row) && isset($row['n']) ? (int)($row['n'] ?? 0) : null;
    } catch (Throwable $e) {
        error_log('VAYUMA dashboard count skipped (' . get_class($e) . ')');
        return null;
    }
}

/** At most $max rows, or null when the query cannot run. */
function vayuma_rd_rows($conn, string $sql, string $types = '', array $params = [], int $max = 5): ?array
{
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) return null;
        if ($types !== '') $stmt->bind_param($types, ...$params);
        if (!$stmt->execute()) { $stmt->close(); return null; }
        $result = $stmt->get_result();
        if (!$result) { $stmt->close(); return null; }
        $rows = [];
        while (count($rows) < $max && ($row = $result->fetch_assoc())) {
            if (is_array($row)) $rows[] = $row;
        }
        $stmt->close();
        return $rows;
    } catch (Throwable $e) {
        error_log('VAYUMA dashboard rows skipped (' . get_class($e) . ')');
        return null;
    }
}

/** Unread notifications for the bell badge (read-only; 0 when unavailable). */
function vayuma_rd_unread($conn, int $userId): int
{
    if ($userId < 1 || !is_object($conn)) return 0;
    try {
        require_once __DIR__ . '/../lib/farm_notifications.php';
        return max(0, (int)vayuma_notifications_unread_count($conn, $userId));
    } catch (Throwable $e) {
        error_log('VAYUMA dashboard unread count skipped (' . get_class($e) . ')');
        return 0;
    }
}

/* ------------------------------------------------------------------ assets */

/** Stylesheets that give non-farmer dashboards the farmer workspace look. */
function vayuma_rd_assets(): string
{
    static $done = false;
    if ($done) return '';
    $done = true;
    return '<link rel="stylesheet" href="frontend/css/farm-workspace.css?v=4">'
        . '<link rel="stylesheet" href="frontend/css/elevate.css?v=3">'
        . '<link rel="stylesheet" href="assets/css/daily-plan.css?v=1">'
        . '<link rel="stylesheet" href="assets/css/role-dashboard.css?v=1">';
}

/* ------------------------------------------------------------------ components */

function vayuma_rd_icon(string $name, int $size = 20): string
{
    $name = preg_replace('/[^a-z0-9-]/', '', strtolower($name)) ?: 'dashboard';
    return '<svg class="va-icon" width="' . $size . '" height="' . $size . '" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261218#va-icon-' . $name . '"/></svg>';
}

function vayuma_rd_arrow(): string
{
    return '<svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>';
}

/**
 * Farmer-style header. Options:
 *   kicker (role label), title (greeting line, plain text), sub (plain text),
 *   unread (int), quick ([icon, label, href][] — at most five shown),
 *   symbol (optional full icons.svg symbol id shown before the kicker).
 */
function vayuma_rd_header(array $o): string
{
    $unread = max(0, (int)($o['unread'] ?? 0));
    $html = '<header class="fw-header vy-rd-header va-mb-4">';
    if (!empty($o['kicker'])) {
        $html .= '<p class="vy-rd-kicker">';
        if (!empty($o['symbol'])) {
            $html .= '<svg class="va-icon" width="16" height="16" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg#' . vayuma_rd_h($o['symbol']) . '"/></svg> ';
        }
        $html .= vayuma_rd_h($o['kicker']) . '</p>';
    }
    // 'title_html' is for callers that already escaped the title (htmlspecialchars, ENT_QUOTES, UTF-8).
    $html .= '<h1 class="fw-greet">' . (isset($o['title_html']) ? (string)$o['title_html'] : vayuma_rd_h($o['title'] ?? '')) . '</h1>';
    if (!empty($o['sub'])) $html .= '<p class="fw-greet-sub">' . vayuma_rd_h($o['sub']) . '</p>';
    $label = $unread > 0 ? vayuma_rd_t('bell_unread', $unread) : vayuma_rd_t('bell');
    $html .= '<div class="fw-headerrow">'
        . '<a class="m-header--action" href="notifications.php" data-vy-rd-bell aria-label="' . vayuma_rd_h($label) . '" title="' . vayuma_rd_h(vayuma_rd_t('bell')) . '">'
        . vayuma_rd_icon('bell')
        . ($unread > 0 ? '<span class="m-header--badge">' . ($unread > 99 ? '99+' : $unread) . '</span>' : '')
        . '</a></div>';
    $quick = array_slice((array)($o['quick'] ?? []), 0, 5);
    if ($quick) {
        $html .= '<nav class="vy-quick" aria-label="' . vayuma_rd_h(vayuma_rd_t('quick_label')) . '">';
        foreach ($quick as [$icon, $text, $href]) {
            $html .= '<a class="vy-quick__item" href="' . vayuma_rd_h($href) . '"><span class="vy-quick__icon" aria-hidden="true">'
                . vayuma_rd_icon((string)$icon) . '</span><span>' . vayuma_rd_h($text) . '</span></a>';
        }
        $html .= '</nav>';
    }
    return $html . '</header>';
}

/** KPI cards. Values are printed as supplied; null shows "—". */
function vayuma_rd_kpis(array $stats, string $label = ''): string
{
    require_once __DIR__ . '/components/ui_kit.php';
    return vayuma_stat_grid($stats, $label);
}

function vayuma_rd_group(string $id, string $title, string $inner): string
{
    if (trim($inner) === '') return '';
    $id = preg_replace('/[^a-z0-9_-]/', '', strtolower($id));
    return '<div class="vy-dash-group vy-rd-group" id="' . $id . '"><h2 class="vy-dash-group__title">' . vayuma_rd_h($title) . '</h2>'
        . '<div class="vy-rd-grid">' . $inner . '</div></div>';
}

/** One titled section (.fw-section) with an optional "view all" link. */
function vayuma_rd_section(string $id, string $title, string $sub, string $body, string $moreHref = '', string $moreLabel = ''): string
{
    $id = preg_replace('/[^a-z0-9_-]/', '', strtolower($id));
    $html = '<section class="fw-section vy-rd-section" id="' . $id . '" aria-labelledby="' . $id . '-h"><div class="fw-section--head"><div>'
        . '<h2 id="' . $id . '-h">' . vayuma_rd_h($title) . '</h2>'
        . ($sub !== '' ? '<p>' . vayuma_rd_h($sub) . '</p>' : '') . '</div>';
    if ($moreHref !== '') {
        $html .= '<a class="fw-more" href="' . vayuma_rd_h($moreHref) . '">' . vayuma_rd_h($moreLabel !== '' ? $moreLabel : vayuma_rd_t('view_all')) . ' ' . vayuma_rd_arrow() . '</a>';
    }
    return $html . '</div>' . $body . '</section>';
}

/** Empty state with one call to action. */
function vayuma_rd_empty(string $title, string $text, string $ctaLabel, string $ctaHref): string
{
    return '<div class="fw-empty vy-rd-empty"><h3>' . vayuma_rd_h($title) . '</h3><p>' . vayuma_rd_h($text) . '</p>'
        . '<a class="va-btn va-btn--primary va-btn--sm" href="' . vayuma_rd_h($ctaHref) . '">' . vayuma_rd_h($ctaLabel) . '</a></div>';
}

/** Status pill. */
function vayuma_rd_tag(string $status): string
{
    $status = strtolower(trim($status));
    if ($status === '') return '';
    $key = 'st_' . preg_replace('/[^a-z_]/', '', $status);
    $text = vayuma_rd_t($key);
    if ($text === $key) $text = ucfirst(str_replace('_', ' ', $status));
    $tone = in_array($status, ['pending', 'requested', 'due', 'planned', 'paused', 'unverified', 'upcoming'], true) ? ' fw-tag--warn'
        : (in_array($status, ['declined', 'rejected', 'cancelled', 'closed', 'overdue'], true) ? ' vy-rd-tag--bad'
        : (in_array($status, ['accepted', 'completed', 'delivered', 'active', 'paid', 'verified', 'in_transit', 'in_progress'], true) ? '' : ' fw-tag--muted'));
    return '<span class="fw-tag' . $tone . '">' . vayuma_rd_h($text) . '</span>';
}

/**
 * Compact list. Each item: title, meta (string|string[]), href (optional),
 * status (optional), date (optional Y-m-d…).
 */
function vayuma_rd_list(array $items, string $label = '', ?string $today = null): string
{
    $html = '<ul class="vy-rd-list"' . ($label !== '' ? ' aria-label="' . vayuma_rd_h($label) . '"' : '') . '>';
    foreach ($items as $item) {
        $title = trim((string)($item['title'] ?? ''));
        if ($title === '') $title = '—';
        $meta = array_values(array_filter(array_map(static fn($m) => trim((string)$m), (array)($item['meta'] ?? [])), static fn($m) => $m !== ''));
        $href = (string)($item['href'] ?? '');
        $html .= '<li class="vy-rd-item"><div class="vy-rd-item__body">'
            . ($href !== '' ? '<a class="vy-rd-item__title" href="' . vayuma_rd_h($href) . '">' . vayuma_rd_h($title) . '</a>' : '<strong class="vy-rd-item__title">' . vayuma_rd_h($title) . '</strong>')
            . ($meta ? '<span class="vy-rd-item__meta">' . vayuma_rd_h(implode(' · ', $meta)) . '</span>' : '')
            . '</div><div class="vy-rd-item__side">' . vayuma_rd_tag((string)($item['status'] ?? ''));
        if (array_key_exists('date', $item)) {
            $day = vayuma_rd_ymd($item['date']);
            $html .= '<time' . ($day ? ' datetime="' . $day . '"' : '') . '>' . vayuma_rd_h(vayuma_rd_date($item['date'], $today)) . '</time>';
        }
        $html .= '</div></li>';
    }
    return $html . '</ul>';
}

/** Definition list for profile cards; empty values read "Not set". */
function vayuma_rd_facts(array $pairs): string
{
    $html = '<dl class="vy-rd-facts">';
    foreach ($pairs as $label => $value) {
        $value = trim((string)$value);
        $html .= '<div><dt>' . vayuma_rd_h($label) . '</dt><dd' . ($value === '' ? ' class="is-empty"' : '') . '>'
            . vayuma_rd_h($value !== '' ? $value : vayuma_rd_t('not_set')) . '</dd></div>';
    }
    return $html . '</dl>';
}

/** Quick-action grid (same markup as the farmer "Quick actions" section). */
function vayuma_rd_tools(array $actions, string $id = 'rd-tools'): string
{
    if (!$actions) return '';
    require_once __DIR__ . '/workspace_components.php';
    return vayuma_rd_section($id, vayuma_rd_t('sec_tools_t'), vayuma_rd_t('sec_tools_s'), vayuma_workspace_quick_actions($actions));
}

/**
 * Per-card fault isolation. Runs $render (which returns HTML and/or echoes);
 * any Throwable — a missing table, a bad column, a type error from a fake or
 * closed connection — replaces just this card with a short notice.
 */
function vayuma_rd_card(string $id, string $title, callable $render): string
{
    $level = ob_get_level();
    ob_start();
    try {
        $returned = $render();
        $echoed = (string)ob_get_clean();
        return $echoed . (is_string($returned) ? $returned : '');
    } catch (Throwable $e) {
        while (ob_get_level() > $level) ob_end_clean();
        error_log('VAYUMA dashboard card ' . preg_replace('/[^a-z0-9_-]/i', '', $id) . ' unavailable (' . get_class($e) . ')');
        return vayuma_rd_section($id, $title, '', '<p class="fw-errorbox" role="status">' . vayuma_rd_h(vayuma_rd_t('card_unavailable')) . '</p>');
    }
}

/* ------------------------------------------------------------------ role data */

/** Role profile page (real routes only). */
function vayuma_rd_profile_href(string $role): string
{
    $map = [
        'buyer' => 'buyer_profile.php?from=buyer_dashboard.php',
        'consumer' => 'consumer_profile.php?from=consumer_dashboard.php',
        'transport_provider' => 'transport_profile.php',
        'researcher' => 'researcher_profile.php',
        'extension_officer' => 'extension_profile.php?from=extension_dashboard.php',
        'cooperative' => 'cooperative_profile.php',
        'financial_institution' => 'finance_profile.php',
        'strategic_partner' => 'stakeholder_profile.php?from=stakeholder_dashboard.php',
    ];
    if (isset($map[$role])) return $map[$role];
    $role = preg_replace('/[^a-z_]/', '', strtolower($role));
    return $role !== '' ? $role . '_profile.php?from=' . $role . '_dashboard.php' : 'profile.php';
}

/** Header quick links per role — at most five, every href a real page. */
function vayuma_rd_quick(string $role): array
{
    $role = strtolower(trim($role));
    $profile = ['profile', vayuma_rd_t('q_profile'), vayuma_rd_profile_href($role)];
    switch ($role) {
        case 'buyer':
            return [['marketplace', vayuma_rd_t('q_market'), 'market_connect.php'], ['orders', vayuma_rd_t('q_orders'), 'my_orders.php'],
                ['transport', vayuma_rd_t('q_deliveries'), 'deliveries.php'], $profile, ['subscription', vayuma_rd_t('q_plan'), 'subscription.php']];
        case 'consumer':
            return [['marketplace', vayuma_rd_t('q_market'), 'market_connect.php'], ['orders', vayuma_rd_t('q_orders'), 'my_orders.php'],
                ['tag', vayuma_rd_t('q_browse'), 'category.php'], $profile, ['subscription', vayuma_rd_t('q_plan'), 'subscription.php']];
        case 'transport_provider':
            return [['transport', vayuma_rd_t('q_jobs'), 'transport_deliveries.php'], ['marketplace', vayuma_rd_t('q_market'), 'market_connect.php'],
                ['tractor', vayuma_rd_t('q_vehicle'), 'transport_profile.php'], ['subscription', vayuma_rd_t('q_plan'), 'subscription.php']];
        case 'researcher':
            return [['orders', vayuma_rd_t('q_requests'), 'stakeholder_requests.php'], ['tag', vayuma_rd_t('q_offers'), 'stakeholder_offers.php'],
                ['globe', vayuma_rd_t('q_directory'), 'stakeholder_directory.php'], ['marketplace', vayuma_rd_t('q_market'), 'market_connect.php'], $profile];
        case 'extension_officer':
            return [['help', vayuma_rd_t('q_support'), 'agricultural_support_requests.php?view=received'], ['calendar-days', vayuma_rd_t('q_visits'), 'extension_visits.php'],
                ['education', vayuma_rd_t('q_reports'), 'extension_reports.php'], ['farm', vayuma_rd_t('q_farmers'), 'extension_farmers.php'], $profile];
        case 'cooperative':
            return [['orders', vayuma_rd_t('q_requests'), 'stakeholder_requests.php'], ['tag', vayuma_rd_t('q_offers'), 'stakeholder_offers.php?view=manage'],
                ['crops', vayuma_rd_t('q_add_produce'), 'add_produce.php'], ['marketplace', vayuma_rd_t('q_market'), 'market_connect.php'], $profile];
        case 'financial_institution':
            return [['orders', vayuma_rd_t('q_requests'), 'stakeholder_requests.php'], ['tag', vayuma_rd_t('q_offers'), 'stakeholder_offers.php?view=manage'],
                ['globe', vayuma_rd_t('q_directory'), 'stakeholder_directory.php'], $profile, ['subscription', vayuma_rd_t('q_plan'), 'subscription.php']];
        case 'government_officer':
            return [['orders', vayuma_rd_t('q_requests'), 'stakeholder_requests.php'], ['globe', vayuma_rd_t('q_programmes'), 'government_programme_manage.php'],
                ['tag', vayuma_rd_t('q_offers'), 'stakeholder_offers.php?view=manage'], ['globe', vayuma_rd_t('q_directory'), 'stakeholder_directory.php'], $profile];
        case 'veterinary_officer':
            return [['help', vayuma_rd_t('q_support'), 'agricultural_support_requests.php?view=received'], ['orders', vayuma_rd_t('q_requests'), 'stakeholder_requests.php'],
                ['tag', vayuma_rd_t('q_offers'), 'stakeholder_offers.php?view=manage'], ['globe', vayuma_rd_t('q_directory'), 'stakeholder_directory.php'], $profile];
        default:
            return [['orders', vayuma_rd_t('q_requests'), 'stakeholder_requests.php'], ['tag', vayuma_rd_t('q_offers'), 'stakeholder_offers.php?view=manage'],
                ['marketplace', vayuma_rd_t('q_market'), 'market_connect.php'], ['globe', vayuma_rd_t('q_directory'), 'stakeholder_directory.php'], $profile];
    }
}

/** "Requests awaiting sellers" (buyer/consumer pending orders). */
function vayuma_rd_card_open_requests($conn, int $uid): string
{
    return vayuma_rd_card('rd-open-requests', vayuma_rd_t('sec_open_t'), static function () use ($conn, $uid): string {
        // Pending orders live in BOTH tables (checkout writes mp_orders);
        // the shared helper merges them and tags each row's source so the
        // link can point at the page that actually owns that order.
        if (!function_exists('vayuma_mo_buyer_recent_orders')) {
            require_once __DIR__ . '/../lib/market_orders.php';
        }
        $rows = vayuma_mo_buyer_recent_orders($conn, $uid, 'pending', 5);
        if ($rows === null) throw new RuntimeException('open requests unavailable');
        $body = $rows ? vayuma_rd_list(array_map(static fn($r) => [
            'title' => (($r['order_code'] ?? '') !== '' ? (string)$r['order_code'] : ((string)($r['produce_name'] ?? '') !== '' ? (string)$r['produce_name'] : vayuma_rd_t('order_n', (int)($r['id'] ?? 0)))),
            'meta' => [trim(($r['quantity'] ?? '') . ' ' . ($r['unit'] ?? '')), !empty($r['seller_name']) ? vayuma_rd_t('seller', $r['seller_name']) : ''],
            'href' => (($r['source'] ?? '') === 'mp') ? 'marketplace_orders.php' : 'my_orders.php', 'status' => 'pending', 'date' => $r['created_at'] ?? null,
        ], $rows), vayuma_rd_t('sec_open_t'))
            : vayuma_rd_empty(vayuma_rd_t('sec_open_et'), vayuma_rd_t('sec_open_eb'), vayuma_rd_t('cta_market'), 'market_connect.php');
        return vayuma_rd_section('rd-open-requests', vayuma_rd_t('sec_open_t'), vayuma_rd_t('sec_open_s'), $body, $rows ? 'my_orders.php' : '');
    });
}

/** "Recent orders" for consumers (buyers keep their detailed timeline). */
function vayuma_rd_card_recent_orders($conn, int $uid): string
{
    return vayuma_rd_card('rd-recent-orders', vayuma_rd_t('sec_orders_t'), static function () use ($conn, $uid): string {
        if (!function_exists('vayuma_mo_buyer_recent_orders')) {
            require_once __DIR__ . '/../lib/market_orders.php';
        }
        $rows = vayuma_mo_buyer_recent_orders($conn, $uid, null, 5);
        if ($rows === null) throw new RuntimeException('orders unavailable');
        $body = $rows ? vayuma_rd_list(array_map(static fn($r) => [
            'title' => ((($r['order_code'] ?? '') !== '') ? (string)$r['order_code'] : vayuma_rd_t('order_n', (int)($r['id'] ?? 0))) . ((string)($r['produce_name'] ?? '') !== '' ? ' · ' . $r['produce_name'] : ''),
            'meta' => [trim(($r['quantity'] ?? '') . ' ' . ($r['unit'] ?? '')), isset($r['total_amount']) && $r['total_amount'] !== null ? 'KSh ' . number_format((float)$r['total_amount'], 2) : ''],
            'href' => (($r['source'] ?? '') === 'mp') ? 'marketplace_orders.php' : 'my_orders.php', 'status' => (string)($r['status'] ?? ''), 'date' => $r['created_at'] ?? null,
        ], $rows), vayuma_rd_t('sec_orders_t'))
            : vayuma_rd_empty(vayuma_rd_t('sec_orders_et'), vayuma_rd_t('sec_orders_eb'), vayuma_rd_t('cta_market'), 'market_connect.php');
        return vayuma_rd_section('rd-recent-orders', vayuma_rd_t('sec_orders_t'), vayuma_rd_t('sec_orders_s'), $body, $rows ? 'my_orders.php' : '');
    });
}

/** "Saved produce" list (consumers; buyers keep their card grid). */
function vayuma_rd_card_saved($conn, int $uid): string
{
    return vayuma_rd_card('rd-saved', vayuma_rd_t('sec_saved_t'), static function () use ($conn, $uid): string {
        $rows = vayuma_rd_rows($conn, "SELECT si.created_at, pl.id AS listing_id, pl.produce_name, pl.price_per_unit, pl.unit, pl.status FROM saved_items si INNER JOIN produce_listings pl ON pl.id = si.produce_listing_id WHERE si.user_id = ? ORDER BY si.created_at DESC LIMIT 5", 'i', [$uid]);
        if ($rows === null) throw new RuntimeException('saved produce unavailable');
        $body = $rows ? vayuma_rd_list(array_map(static fn($r) => [
            'title' => (string)($r['produce_name'] ?? ''),
            'meta' => [isset($r['price_per_unit']) && $r['price_per_unit'] !== null ? vayuma_rd_t('per_unit', number_format((float)$r['price_per_unit'], 2), (string)($r['unit'] ?? '')) : ''],
            'href' => 'produce_details.php?id=' . (int)($r['listing_id'] ?? 0),
            'status' => ($r['status'] ?? '') === 'available' ? '' : (string)($r['status'] ?? ''),
        ], $rows), vayuma_rd_t('sec_saved_t'))
            : vayuma_rd_empty(vayuma_rd_t('sec_saved_et'), vayuma_rd_t('sec_saved_eb'), vayuma_rd_t('cta_market'), 'market_connect.php');
        return vayuma_rd_section('rd-saved', vayuma_rd_t('sec_saved_t'), vayuma_rd_t('sec_saved_s'), $body);
    });
}

/** Latest available produce on the marketplace (buyer / consumer). */
function vayuma_rd_card_listings($conn): string
{
    return vayuma_rd_card('rd-listings', vayuma_rd_t('sec_listings_t'), static function () use ($conn): string {
        $rows = vayuma_rd_rows($conn, "SELECT pl.id, pl.produce_name, pl.location, pl.quantity, pl.unit, pl.price_per_unit, u.full_name AS farmer_name FROM produce_listings pl LEFT JOIN users u ON pl.farmer_id = u.id WHERE pl.status = 'available' ORDER BY pl.created_at DESC LIMIT 4", '', [], 4);
        if ($rows === null) {
            $body = '<p class="fw-errorbox" role="status">' . vayuma_rd_h(vayuma_rd_t('sec_listings_err')) . '</p>';
        } elseif (!$rows) {
            $body = vayuma_rd_empty(vayuma_rd_t('sec_listings_et'), vayuma_rd_t('sec_listings_eb'), vayuma_rd_t('cta_market'), 'market_connect.php');
        } else {
            $body = vayuma_rd_list(array_map(static fn($r) => [
                'title' => (string)($r['produce_name'] ?? ''),
                'meta' => [
                    trim(($r['quantity'] ?? '') . ' ' . ($r['unit'] ?? '')),
                    isset($r['price_per_unit']) && $r['price_per_unit'] !== null ? vayuma_rd_t('per_unit', number_format((float)$r['price_per_unit'], 2), (string)($r['unit'] ?? '')) : '',
                    (string)($r['location'] ?? ''),
                    !empty($r['farmer_name']) ? vayuma_rd_t('farmer', $r['farmer_name']) : '',
                ],
                'href' => 'produce_details.php?id=' . (int)($r['id'] ?? 0),
            ], $rows), vayuma_rd_t('sec_listings_t'));
        }
        return vayuma_rd_section('rd-listings', vayuma_rd_t('sec_listings_t'), vayuma_rd_t('sec_listings_s'), $body, 'market_connect.php');
    });
}

/** Transport: open jobs on the network. */
function vayuma_rd_card_jobs($conn, int $uid): string
{
    return vayuma_rd_card('rd-jobs', vayuma_rd_t('sec_jobs_t'), static function () use ($conn, $uid): string {
        $rows = vayuma_rd_rows($conn, "SELECT id, pickup_location, delivery_location, requested_date, status FROM delivery_requests WHERE status = 'requested' AND (transport_provider_id IS NULL OR transport_provider_id = ?) ORDER BY created_at DESC LIMIT 5", 'i', [$uid]);
        if ($rows === null) throw new RuntimeException('jobs unavailable');
        $body = $rows ? vayuma_rd_list(array_map(static fn($r) => [
            'title' => vayuma_rd_t('route', (string)($r['pickup_location'] ?? '—'), (string)($r['delivery_location'] ?? '—')),
            'href' => 'transport_deliveries.php', 'status' => 'requested', 'date' => $r['requested_date'] ?? null,
        ], $rows), vayuma_rd_t('sec_jobs_t'))
            : vayuma_rd_empty(vayuma_rd_t('sec_jobs_et'), vayuma_rd_t('sec_jobs_eb'), vayuma_rd_t('cta_jobs'), 'transport_deliveries.php');
        return vayuma_rd_section('rd-jobs', vayuma_rd_t('sec_jobs_t'), vayuma_rd_t('sec_jobs_s'), $body, $rows ? 'transport_deliveries.php' : '');
    });
}

/** Transport: my accepted / in-transit deliveries. */
function vayuma_rd_card_deliveries($conn, int $uid): string
{
    return vayuma_rd_card('rd-deliveries', vayuma_rd_t('sec_del_t'), static function () use ($conn, $uid): string {
        $rows = vayuma_rd_rows($conn, "SELECT id, pickup_location, delivery_location, requested_date, status FROM delivery_requests WHERE transport_provider_id = ? AND status IN ('accepted','in_transit') ORDER BY requested_date IS NULL, requested_date ASC, id DESC LIMIT 5", 'i', [$uid]);
        if ($rows === null) throw new RuntimeException('deliveries unavailable');
        $body = $rows ? vayuma_rd_list(array_map(static fn($r) => [
            'title' => vayuma_rd_t('route', (string)($r['pickup_location'] ?? '—'), (string)($r['delivery_location'] ?? '—')),
            'href' => 'transport_deliveries.php', 'status' => (string)($r['status'] ?? ''), 'date' => $r['requested_date'] ?? null,
        ], $rows), vayuma_rd_t('sec_del_t'))
            : vayuma_rd_empty(vayuma_rd_t('sec_del_et'), vayuma_rd_t('sec_del_eb'), vayuma_rd_t('cta_del'), 'transport_deliveries.php');
        return vayuma_rd_section('rd-deliveries', vayuma_rd_t('sec_del_t'), vayuma_rd_t('sec_del_s'), $body, $rows ? 'transport_deliveries.php' : '');
    });
}

/**
 * Profile card from a role profile table. $fields maps a label key to one or
 * more column names (first non-empty wins). Table names come from code only.
 */
function vayuma_rd_card_profile($conn, int $uid, string $table, array $fields, string $editHref, string $id = 'rd-profile', string $titleKey = 'sec_prof_t', string $subKey = 'sec_prof_s', string $emptyTitleKey = 'sec_prof_et', string $emptyBodyKey = 'sec_prof_eb', string $ctaKey = 'cta_prof'): string
{
    $allowed = ['transport_profiles', 'researcher_profiles', 'extension_profiles', 'cooperative_profiles', 'financial_profiles', 'buyer_profiles', 'consumer_profiles', 'stakeholder_profiles'];
    return vayuma_rd_card($id, vayuma_rd_t($titleKey), static function () use ($conn, $uid, $table, $fields, $editHref, $id, $titleKey, $subKey, $emptyTitleKey, $emptyBodyKey, $ctaKey, $allowed): string {
        if (!in_array($table, $allowed, true)) throw new InvalidArgumentException('unknown profile table');
        $rows = vayuma_rd_rows($conn, 'SELECT * FROM ' . $table . ' WHERE user_id = ? LIMIT 1', 'i', [$uid], 1);
        if ($rows === null) throw new RuntimeException('profile unavailable');
        $row = $rows[0] ?? null;
        if (!$row) {
            return vayuma_rd_section($id, vayuma_rd_t($titleKey), vayuma_rd_t($subKey), vayuma_rd_empty(vayuma_rd_t($emptyTitleKey), vayuma_rd_t($emptyBodyKey), vayuma_rd_t($ctaKey), $editHref));
        }
        $pairs = [];
        foreach ($fields as $labelKey => $columns) {
            $value = '';
            foreach ((array)$columns as $column) {
                if ($column === 'verification_status') {
                    $v = strtolower(trim((string)($row[$column] ?? '')));
                    if ($v !== '') { $value = vayuma_rd_t($v === 'verified' ? 'st_verified' : ($v === 'rejected' ? 'st_rejected' : 'st_unverified')); break; }
                    continue;
                }
                $v = trim((string)($row[$column] ?? ''));
                if ($v !== '') { $value = $v; break; }
            }
            $pairs[vayuma_rd_t($labelKey)] = $value;
        }
        return vayuma_rd_section($id, vayuma_rd_t($titleKey), vayuma_rd_t($subKey), vayuma_rd_facts($pairs), $editHref, vayuma_rd_t('edit'));
    });
}

/** Incoming requests on this member's offers (titles vary by role). */
function vayuma_rd_card_incoming($conn, int $uid, string $titleKey = 'sec_in_t', string $subKey = 'sec_in_s'): string
{
    return vayuma_rd_card('rd-incoming', vayuma_rd_t($titleKey), static function () use ($conn, $uid, $titleKey, $subKey): string {
        $rows = vayuma_rd_rows($conn, "SELECT r.id, r.status, r.created_at, o.title, u.full_name AS requester_name FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id = r.offer_id LEFT JOIN users u ON u.id = r.requester_id WHERE o.provider_id = ? ORDER BY (r.status = 'pending') DESC, r.created_at DESC LIMIT 5", 'i', [$uid]);
        if ($rows === null) throw new RuntimeException('incoming requests unavailable');
        $body = $rows ? vayuma_rd_list(array_map(static fn($r) => [
            'title' => (string)($r['title'] ?? ''),
            'meta' => [vayuma_rd_t('from', (string)($r['requester_name'] ?? '') !== '' ? $r['requester_name'] : vayuma_rd_t('member'))],
            'href' => 'stakeholder_requests.php', 'status' => (string)($r['status'] ?? ''), 'date' => $r['created_at'] ?? null,
        ], $rows), vayuma_rd_t($titleKey))
            : vayuma_rd_empty(vayuma_rd_t('sec_in_et'), vayuma_rd_t('sec_in_eb'), vayuma_rd_t('cta_offer'), 'stakeholder_offers.php?view=manage');
        return vayuma_rd_section('rd-incoming', vayuma_rd_t($titleKey), vayuma_rd_t($subKey), $body, $rows ? 'stakeholder_requests.php' : '');
    });
}

/** This member's published offers. */
function vayuma_rd_card_offers($conn, int $uid): string
{
    return vayuma_rd_card('rd-offers', vayuma_rd_t('sec_offers_t'), static function () use ($conn, $uid): string {
        $rows = vayuma_rd_rows($conn, "SELECT id, title, offer_type, county, status, created_at FROM stakeholder_offers WHERE provider_id = ? ORDER BY created_at DESC LIMIT 5", 'i', [$uid]);
        if ($rows === null) throw new RuntimeException('offers unavailable');
        $body = $rows ? vayuma_rd_list(array_map(static fn($r) => [
            'title' => (string)($r['title'] ?? ''),
            'meta' => [ucfirst(str_replace('_', ' ', (string)($r['offer_type'] ?? ''))), (string)($r['county'] ?? '')],
            'href' => 'stakeholder_offers.php?view=manage', 'status' => (string)($r['status'] ?? ''), 'date' => $r['created_at'] ?? null,
        ], $rows), vayuma_rd_t('sec_offers_t'))
            : vayuma_rd_empty(vayuma_rd_t('sec_offers_et'), vayuma_rd_t('sec_offers_eb'), vayuma_rd_t('cta_offer'), 'stakeholder_offers.php?view=manage');
        return vayuma_rd_section('rd-offers', vayuma_rd_t('sec_offers_t'), vayuma_rd_t('sec_offers_s'), $body, $rows ? 'stakeholder_offers.php?view=manage' : '');
    });
}

/** Requests this member sent to others (researchers). */
function vayuma_rd_card_sent($conn, int $uid): string
{
    return vayuma_rd_card('rd-sent', vayuma_rd_t('sec_sent_t'), static function () use ($conn, $uid): string {
        $rows = vayuma_rd_rows($conn, "SELECT r.id, r.status, r.created_at, o.title, o.provider_role FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id = r.offer_id WHERE r.requester_id = ? ORDER BY r.created_at DESC LIMIT 5", 'i', [$uid]);
        if ($rows === null) throw new RuntimeException('sent requests unavailable');
        $body = $rows ? vayuma_rd_list(array_map(static fn($r) => [
            'title' => (string)($r['title'] ?? ''),
            'meta' => [ucfirst(str_replace('_', ' ', (string)($r['provider_role'] ?? '')))],
            'href' => 'stakeholder_requests.php', 'status' => (string)($r['status'] ?? ''), 'date' => $r['created_at'] ?? null,
        ], $rows), vayuma_rd_t('sec_sent_t'))
            : vayuma_rd_empty(vayuma_rd_t('sec_sent_et'), vayuma_rd_t('sec_sent_eb'), vayuma_rd_t('cta_exchange'), 'stakeholder_offers.php');
        return vayuma_rd_section('rd-sent', vayuma_rd_t('sec_sent_t'), vayuma_rd_t('sec_sent_s'), $body, $rows ? 'stakeholder_requests.php' : '');
    });
}

/** Aggregate market demand (no personal data). */
function vayuma_rd_card_insights($conn): string
{
    return vayuma_rd_card('rd-insights', vayuma_rd_t('sec_ins_t'), static function () use ($conn): string {
        $rows = vayuma_rd_rows($conn, "SELECT pl.produce_name, COUNT(DISTINCT o.id) AS n, (SELECT COUNT(*) FROM produce_listings al WHERE al.produce_name = pl.produce_name AND al.status = 'available') AS listings FROM orders o INNER JOIN produce_listings pl ON pl.id = o.produce_listing_id WHERE o.status IN ('pending','accepted','completed') AND o.created_at > (NOW() - INTERVAL 30 DAY) GROUP BY pl.produce_name ORDER BY n DESC, listings ASC LIMIT 5");
        if ($rows === null) throw new RuntimeException('insights unavailable');
        $body = $rows ? vayuma_rd_list(array_map(static fn($r) => [
            'title' => (string)($r['produce_name'] ?? ''),
            'meta' => [(int)($r['n'] ?? 0) === 1 ? vayuma_rd_t('ins_orders_1') : vayuma_rd_t('ins_orders_n', (int)($r['n'] ?? 0)), vayuma_rd_t('ins_listings', (int)($r['listings'] ?? 0))],
        ], $rows), vayuma_rd_t('sec_ins_t'))
            : vayuma_rd_empty(vayuma_rd_t('sec_ins_et'), vayuma_rd_t('sec_ins_eb'), vayuma_rd_t('cta_open_market'), 'market_connect.php');
        return vayuma_rd_section('rd-insights', vayuma_rd_t('sec_ins_t'), vayuma_rd_t('sec_ins_s'), $body, $rows ? 'market_connect.php' : '');
    });
}

/** Extension: support requests addressed to this officer. */
function vayuma_rd_card_support($conn, int $uid): string
{
    return vayuma_rd_card('rd-support', vayuma_rd_t('sec_sup_t'), static function () use ($conn, $uid): string {
        $rows = vayuma_rd_rows($conn, "SELECT r.id, r.topic, r.county, r.status, r.preferred_date, r.created_at, u.full_name AS requester_name FROM extension_support_requests r LEFT JOIN users u ON u.id = r.requester_id WHERE r.provider_id = ? ORDER BY (r.status = 'pending') DESC, r.created_at DESC LIMIT 5", 'i', [$uid]);
        if ($rows === null) throw new RuntimeException('support requests unavailable');
        $body = $rows ? vayuma_rd_list(array_map(static fn($r) => [
            'title' => (string)($r['topic'] ?? ''),
            'meta' => [vayuma_rd_t('from', (string)($r['requester_name'] ?? '') !== '' ? $r['requester_name'] : vayuma_rd_t('member')), (string)($r['county'] ?? '')],
            'href' => 'agricultural_support_requests.php?view=received', 'status' => (string)($r['status'] ?? ''),
            'date' => vayuma_rd_ymd($r['preferred_date'] ?? null) ?? ($r['created_at'] ?? null),
        ], $rows), vayuma_rd_t('sec_sup_t'))
            : vayuma_rd_empty(vayuma_rd_t('sec_sup_et'), vayuma_rd_t('sec_sup_eb'), vayuma_rd_t('cta_sup'), 'agricultural_support_requests.php?view=received');
        return vayuma_rd_section('rd-support', vayuma_rd_t('sec_sup_t'), vayuma_rd_t('sec_sup_s'), $body, $rows ? 'agricultural_support_requests.php?view=received' : '');
    });
}

/** Extension: planned visits from yesterday onwards (overdue ones flagged). */
function vayuma_rd_card_visits($conn, int $uid, ?string $today = null): string
{
    return vayuma_rd_card('rd-visits', vayuma_rd_t('sec_vis_t'), static function () use ($conn, $uid, $today): string {
        $today = vayuma_rd_ymd($today) ?? vayuma_rd_today();
        $rows = vayuma_rd_rows($conn, "SELECT id, farmer_name_snapshot, county, visit_location, visit_date, purpose, status FROM extension_field_visits WHERE extension_officer_id = ? AND status = 'planned' ORDER BY visit_date ASC LIMIT 5", 'i', [$uid]);
        if ($rows === null) throw new RuntimeException('visits unavailable');
        $body = $rows ? vayuma_rd_list(array_map(static function ($r) use ($today) {
            $day = vayuma_rd_ymd($r['visit_date'] ?? null);
            return [
                'title' => (string)($r['purpose'] ?? ''),
                'meta' => [(string)($r['farmer_name_snapshot'] ?? ''), (string)($r['visit_location'] ?? '') !== '' ? $r['visit_location'] : (string)($r['county'] ?? '')],
                'href' => 'extension_visits.php', 'status' => $day !== null && $day < $today ? 'overdue' : 'planned', 'date' => $r['visit_date'] ?? null,
            ];
        }, $rows), vayuma_rd_t('sec_vis_t'), $today)
            : vayuma_rd_empty(vayuma_rd_t('sec_vis_et'), vayuma_rd_t('sec_vis_eb'), vayuma_rd_t('cta_vis'), 'extension_visits.php');
        return vayuma_rd_section('rd-visits', vayuma_rd_t('sec_vis_t'), vayuma_rd_t('sec_vis_s'), $body, $rows ? 'extension_visits.php' : '');
    });
}

/** Extension: report follow-ups that are due, overdue or coming up. */
function vayuma_rd_card_followups($conn, int $uid, ?string $today = null): string
{
    return vayuma_rd_card('rd-followups', vayuma_rd_t('sec_fu_t'), static function () use ($conn, $uid, $today): string {
        $today = vayuma_rd_ymd($today) ?? vayuma_rd_today();
        $rows = vayuma_rd_rows($conn, "SELECT id, farmer_name_snapshot, report_type, follow_up_date FROM extension_field_reports WHERE extension_officer_id = ? AND follow_up_date IS NOT NULL AND follow_up_date >= '1900-01-01' ORDER BY follow_up_date ASC LIMIT 5", 'i', [$uid]);
        if ($rows === null) throw new RuntimeException('follow-ups unavailable');
        $items = [];
        foreach ($rows as $r) {
            $day = vayuma_rd_ymd($r['follow_up_date'] ?? null);
            if ($day === null) continue;
            $items[] = [
                'title' => (string)($r['report_type'] ?? ''),
                'meta' => [(string)($r['farmer_name_snapshot'] ?? '')],
                'href' => 'extension_reports.php', 'status' => $day < $today ? 'overdue' : ($day === $today ? 'due' : 'upcoming'), 'date' => $day,
            ];
        }
        $body = $items ? vayuma_rd_list($items, vayuma_rd_t('sec_fu_t'), $today)
            : vayuma_rd_empty(vayuma_rd_t('sec_fu_et'), vayuma_rd_t('sec_fu_eb'), vayuma_rd_t('cta_fu'), 'extension_reports.php');
        return vayuma_rd_section('rd-followups', vayuma_rd_t('sec_fu_t'), vayuma_rd_t('sec_fu_s'), $body, $items ? 'extension_reports.php' : '');
    });
}

/**
 * Role-specific groups for the dedicated dashboards and the shared core.
 * Every card is isolated; the groups never query outside the member's scope
 * (insights are aggregate counts only).
 */
function vayuma_rd_role_groups($conn, int $uid, string $role, array $opts = []): string
{
    $role = strtolower(trim($role));
    $today = $opts['today'] ?? null;
    $profileHref = vayuma_rd_profile_href($role);
    switch ($role) {
        case 'buyer':
            return vayuma_rd_group('rd-orders', vayuma_rd_t('grp_orders'), vayuma_rd_card_open_requests($conn, $uid));
        case 'consumer':
            return vayuma_rd_group('rd-orders', vayuma_rd_t('grp_orders'), vayuma_rd_card_open_requests($conn, $uid) . vayuma_rd_card_recent_orders($conn, $uid))
                . vayuma_rd_group('rd-saved-group', vayuma_rd_t('grp_saved'), vayuma_rd_card_saved($conn, $uid));
        case 'transport_provider':
            return vayuma_rd_group('rd-work', vayuma_rd_t('grp_work'), vayuma_rd_card_jobs($conn, $uid) . vayuma_rd_card_deliveries($conn, $uid))
                . vayuma_rd_group('rd-profile-group', vayuma_rd_t('grp_profile'), vayuma_rd_card_profile($conn, $uid, 'transport_profiles', [
                    'f_vehicle' => ['vehicle_type', 'service_type'], 'f_capacity' => ['load_capacity', 'vehicle_capacity'],
                    'f_area' => ['operating_area', 'county'], 'f_status' => ['verification_status'],
                ], 'transport_profile.php', 'rd-vehicle', 'sec_veh_t', 'sec_veh_s', 'sec_veh_et', 'sec_veh_eb', 'cta_veh'));
        case 'researcher':
            return vayuma_rd_group('rd-exchange', vayuma_rd_t('grp_exchange'), vayuma_rd_card_sent($conn, $uid) . vayuma_rd_card_incoming($conn, $uid))
                . vayuma_rd_group('rd-insights-group', vayuma_rd_t('grp_insights'), vayuma_rd_card_insights($conn)
                    . vayuma_rd_card_profile($conn, $uid, 'researcher_profiles', ['f_institution' => ['institution'], 'f_research_area' => ['research_area'], 'f_location' => ['location']], $profileHref));
        case 'extension_officer':
            return vayuma_rd_group('rd-field', vayuma_rd_t('grp_field'), vayuma_rd_card_support($conn, $uid) . vayuma_rd_card_visits($conn, $uid, $today) . vayuma_rd_card_followups($conn, $uid, $today)
                . vayuma_rd_card_profile($conn, $uid, 'extension_profiles', ['f_organization' => ['organization'], 'f_specialization' => ['specialization'], 'f_coverage' => ['coverage_area', 'county', 'location']], $profileHref));
        case 'cooperative':
            return vayuma_rd_group('rd-exchange', vayuma_rd_t('grp_exchange'), vayuma_rd_card_incoming($conn, $uid, 'sec_coop_t', 'sec_coop_s') . vayuma_rd_card_offers($conn, $uid))
                . vayuma_rd_group('rd-profile-group', vayuma_rd_t('grp_profile'), vayuma_rd_card_profile($conn, $uid, 'cooperative_profiles', ['f_coop_name' => ['cooperative_name'], 'f_type' => ['cooperative_type'], 'f_members' => ['member_count'], 'f_location' => ['location']], $profileHref));
        case 'financial_institution':
            return vayuma_rd_group('rd-exchange', vayuma_rd_t('grp_exchange'), vayuma_rd_card_incoming($conn, $uid, 'sec_fin_t', 'sec_fin_s') . vayuma_rd_card_offers($conn, $uid))
                . vayuma_rd_group('rd-profile-group', vayuma_rd_t('grp_profile'), vayuma_rd_card_profile($conn, $uid, 'financial_profiles', ['f_institution' => ['institution_name'], 'f_type' => ['institution_type'], 'f_services' => ['services'], 'f_location' => ['location']], $profileHref));
        default:
            return vayuma_rd_group('rd-exchange', vayuma_rd_t('grp_exchange'), vayuma_rd_card_incoming($conn, $uid) . vayuma_rd_card_offers($conn, $uid));
    }
}
