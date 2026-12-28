/* VAYUMA bilingual interface helper (English / Kiswahili).
 * This translates common interface labels and attributes without changing
 * form actions, database values, URLs, or application logic.
 */
(function () {
  'use strict';
  if (window.__vayumaLanguageInitialized) return;
  window.__vayumaLanguageInitialized = true;
  // Page-specific strings are rendered server-side through t().
  const language = String(document.documentElement.lang || 'en').toLowerCase().startsWith('sw') ? 'sw' : 'en';
  // The server-rendered document language is canonical for every shared shell.
  document.querySelectorAll('.va-language-selector a[lang]').forEach(function (link) {
    const active = link.getAttribute('lang') === language;
    link.classList.toggle('active', active);
    if (active) link.setAttribute('aria-current', 'true');
    else link.removeAttribute('aria-current');
  });
  // Persist the choice: localStorage always, DB (users.preferred_lang) via
  // api/preference.php when signed in. Clicks on the toggle fire the POST;
  // normal navigation (session + cookie) still applies.
  try { localStorage.setItem('vayuma_lang', language); } catch (e) { /* private mode */ }
  document.addEventListener('click', function (ev) {
    var link = ev.target.closest ? ev.target.closest('.va-language-selector a[lang]') : null;
    if (!link) return;
    var chosen = link.getAttribute('lang') === 'sw' ? 'sw' : 'en';
    try { localStorage.setItem('vayuma_lang', chosen); } catch (e) { /* ignore */ }
    var csrfEl = document.querySelector('[data-csrf]');
    var csrfInput = document.querySelector('input[name="csrf_token"], input[name="_token"]');
    var token = (csrfEl && csrfEl.getAttribute('data-csrf')) || (csrfInput && csrfInput.value) || '';
    if (!token || !window.fetch) return;
    var body = new URLSearchParams();
    body.append('lang', chosen);
    body.append('csrf_token', token);
    fetch('api/preference.php', { method: 'POST', body: body, credentials: 'same-origin' }).catch(function () { /* session/cookie still persist */ });
  });
  if (language !== 'sw') return;

  const dictionary = {
    'Dashboard':'Dashibodi','Home':'Nyumbani','Welcome':'Karibu','Welcome Back':'Karibu Tena',
    'Profile':'Wasifu','My Profile':'Wasifu Wangu','Settings':'Mipangilio','Logout':'Ondoka',
    'Log Out':'Ondoka','Login':'Ingia','Log In':'Ingia','Register':'Jisajili','Sign Up':'Jisajili',
    'Create Account':'Fungua Akaunti','Save':'Hifadhi','Save Changes':'Hifadhi Mabadiliko',
    'Cancel':'Ghairi','Submit':'Wasilisha','Search':'Tafuta','Search...':'Tafuta...',
    'Back':'Rudi','Back to Dashboard':'Rudi kwenye Dashibodi','Return to Dashboard':'Rudi kwenye Dashibodi',
    'Marketplace':'Soko','Market Connect':'Unganisha na Soko','Orders':'Maagizo','My Orders':'Maagizo Yangu',
    'Payments':'Malipo','Payment':'Malipo','Notifications':'Arifa','Help':'Msaada','Contact Us':'Wasiliana Nasi',
    'Add Produce':'Ongeza Mazao','Add Product':'Ongeza Bidhaa','View Produce':'Tazama Mazao',
    'View Details':'Tazama Maelezo','Buy':'Nunua','Sell':'Uza','Contact Farmer':'Wasiliana na Mkulima',
    'Crop Advice':'Ushauri wa Mazao','Soil Analysis':'Uchambuzi wa Udongo','Soil Health':'Afya ya Udongo',
    'Weather':'Hali ya Hewa','Weather Guidance':'Mwongozo wa Hali ya Hewa','Climate Guidance':'Mwongozo wa Hali ya Hewa',
    'Disease Helper':'Msaada wa Magonjwa','Crop Calendar':'Kalenda ya Mazao','Crop Opportunities':'Fursa za Mazao',
    'Farming Score':'Alama ya Kilimo','Budget Planner':'Mpangaji wa Bajeti','Livestock':'Mifugo',
    'Ask VAYUMA TRIX AI':'Uliza VAYUMA TRIX AI','Send':'Tuma','Clear Conversation':'Futa Mazungumzo',
    'Name':'Jina','Full Name':'Jina Kamili','Email':'Barua Pepe','Phone':'Simu','Phone Number':'Nambari ya Simu',
    'Email or Phone Number':'Barua Pepe au Nambari ya Simu','Password':'Nenosiri','Confirm Password':'Thibitisha Nenosiri',
    'Location':'Eneo','County':'Kaunti','Sub-county':'Kaunti Ndogo','Address':'Anwani',
    'Description':'Maelezo','Quantity':'Kiasi','Price':'Bei','Amount':'Kiasi cha Pesa',
    'Status':'Hali','Date':'Tarehe','Actions':'Vitendo','Update':'Sasisha','Edit':'Hariri','Delete':'Futa',
    'View':'Tazama','Download':'Pakua','Upload':'Pakia','Choose File':'Chagua Faili',
    'No results found':'Hakuna matokeo yaliyopatikana','No records found':'Hakuna rekodi zilizopatikana',
    'Loading...':'Inapakia...','Please wait...':'Tafadhali subiri...','Success':'Imefanikiwa',
    'Error':'Hitilafu','Something went wrong. Please try again.':'Hitilafu imetokea. Tafadhali jaribu tena.',
    'Are you sure?':'Una uhakika?','Required':'Inahitajika','Optional':'Si lazima',
    'Farmer':'Mkulima','Buyer':'Mnunuzi','Consumer':'Mtumiaji','Transporter':'Msafirishaji',
    'Researcher':'Mtafiti','Extension Officer':'Afisa Ugani','Cooperative':'Ushirika',
    'Manufacturer':'Mtengenezaji','Retailer':'Muuzaji wa Rejareja','Finance':'Fedha',
    'Insurance Provider':'Mtoa Bima','Government Officer':'Afisa wa Serikali',
    'English':'Kiingereza','Kiswahili':'Kiswahili','Language':'Lugha',
    'Pending':'Inasubiri','Approved':'Imeidhinishwa','Rejected':'Imekataliwa','Completed':'Imekamilika',
    'Paid':'Imelipwa','Unpaid':'Haijalipwa','Available':'Inapatikana','Unavailable':'Haipatikani',
    'Farmer Dashboard':'Dashibodi ya Mkulima',
    "Today's Action Hub":'Kazi za Leo Shambani','GO · Good Spray Window':'SAWA · Muda Mzuri wa Kupiga Dawa',
    'HOLD · Rain Risk — Delay Spray':'SUBIRI · Mvua Inatarajiwa — Ahirisha Dawa',
    'Vegetative / Top-Dressing':'Ukuaji / Kuweka Mbolea ya Kukuzia','Harvest Ready':'Tayari Kuvunwa',
    'Pin Exact Farm GPS':'Weka Alama ya GPS ya Shamba','List Produce':'Tangaza Mazao Sokoni',
    'Farm Expenses':'Gharama za Shamba','Recorded Sales':'Mauzo Yaliyorekodiwa','Buyer Dashboard':'Dashibodi ya Mnunuzi',
    'Consumer Dashboard':'Dashibodi ya Mtumiaji','Cooperative Dashboard':'Dashibodi ya Ushirika',
    'Researcher Dashboard':'Dashibodi ya Mtafiti','Extension Dashboard':'Dashibodi ya Afisa Ugani',
    'Transport Dashboard':'Dashibodi ya Msafirishaji','Finance Dashboard':'Dashibodi ya Fedha',
    'Manufacturer Dashboard':'Dashibodi ya Mtengenezaji','Retailer Dashboard':'Dashibodi ya Muuzaji wa Rejareja',
    'Insurance Provider Dashboard':'Dashibodi ya Mtoa Bima','Government Officer Dashboard':'Dashibodi ya Afisa wa Serikali',
    'Agribusiness Dashboard':'Dashibodi ya Biashara ya Kilimo',
    'Agricultural Service Provider Dashboard':'Dashibodi ya Mtoa Huduma za Kilimo',
    'Warehouse Provider Dashboard':'Dashibodi ya Mtoa Huduma za Ghala',
    'Veterinary Officer Dashboard':'Dashibodi ya Afisa wa Mifugo',
    'Input Supplier Dashboard':'Dashibodi ya Msambazaji wa Pembejeo',
    'NGO Partner Dashboard':'Dashibodi ya Mshirika wa Shirika Lisilo la Kiserikali',
    'Stakeholder Dashboard':'Dashibodi ya Mdau','Your workspace':'Eneo Lako la Kazi',
    'Published offers':'Matoleo Yaliyochapishwa','Pending incoming requests':'Maombi Mapya Yanayosubiri',
    'Verified stakeholders available':'Wadau Waliothibitishwa Wanaopatikana',
    'Edit profile':'Hariri Wasifu','Manage requests':'Simamia Maombi','Browse directory':'Vinjari Orodha',
    'Open marketplace':'Fungua Soko','Open deliveries':'Fungua Usafirishaji','View orders':'Tazama Maagizo',
    'Welcome to VAYUMA':'Karibu VAYUMA','Smart Agricultural Ecosystem':'Mfumo Mahiri wa Kilimo',
    'Connect with farmers and buyers':'Ungana na wakulima na wanunuzi',
    'My Produce':'Mazao Yangu','My Listings':'Matangazo Yangu','Manage Orders':'Simamia Maagizo',
    'Delivery':'Uwasilishaji','Deliveries':'Usafirishaji','Request Delivery':'Omba Usafirishaji',
    'Bank Transfer':'Uhamisho wa Benki','M-Pesa':'M-Pesa','Pay Now':'Lipa Sasa',
    'Payment History':'Historia ya Malipo','Transaction Reference':'Nambari ya Muamala',
    /* 2026-12-19 Phase 3 — header/profile menu + Verification Centre. */
    'Staff Accounts':'Akaunti za Wafanyakazi','Change account category':'Badilisha aina ya akaunti',
    'Profile & Settings':'Wasifu na Mipangilio','Manage subscription':'Simamia usajili',
    'Verified':'Imethibitishwa','Verification Centre':'Kituo cha Uthibitisho',
    'Approve / Verify':'Idhinisha / Thibitisha','Reject':'Kataa',
    'Return to pending (reconsideration)':'Rudi kwenye inasubiri (kufikiria upya)',
    'Revoke verification':'Ondoa uthibitisho','Review & decide':'Kagua na uamue',
    'Eligibility complete':'Mahitaji yamekamilika',
    'Eligibility: complete':'Mahitaji: yamekamilika',
    'Eligibility: incomplete':'Mahitaji: hayajakamilika',
    'Review history':'Historia ya uamuzi','Application history':'Historia ya maombi',
    'Submitted documents':'Hati zilizowasilishwa','Organisation':'Shirika','Applicant':'Mwombaji',
    'Search organisations or applicants':'Tafuta mashirika au wawombaji',
    'Decision note — required when rejecting':'Dokezo la uamuzi — linahitajika unapokataa',
    'Reason (recorded in the review history)':'Sababu (imeandikwa kwenye historia ya uamuzi)',
    'No applications match this filter.':'Hakuna maombi yanayolingana na kichujio hiki.',
    'Nothing needs a decision right now.':'Hakuna kitu kinachohitaji uamuzi sasa hivi.',
    'No applications yet — new submissions land here.':'Bado hakuna maombi — maombi mapya yataonekana hapa.',
    'No decisions recorded yet.':'Bado hakuna maamuzi yaliyorekodiwa.',
    'Submitted':'Imewasilishwa','Updated':'Imesasishwa',
    'Market':'Soko','Accounts':'Akaunti','Community':'Jamii','More':'Zaidi','Cart':'Kikapu',
    'Subscriptions':'Usajili','Details':'Maelezo','Documents':'Hati',
    'Back to Admin Control Room':'Rudi kwenye Chumba cha Udhibiti cha Msimamizi'
  };

  const normalized = new Map(Object.entries(dictionary).map(([a,b]) => [a.toLocaleLowerCase(), b]));
  function translateTextNode(node) {
    if (!node || !node.nodeValue || !node.nodeValue.trim()) return;
    const original = node.nodeValue;
    const trimmed = original.trim();
    const translated = normalized.get(trimmed.toLocaleLowerCase());
    if (translated) node.nodeValue = original.replace(trimmed, translated);
  }
  function translateElement(root) {
    if (!root) return;
    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, {
      acceptNode(node) {
        const parent = node.parentElement;
        if (!parent || parent.closest('script,style,textarea,code,pre,noscript')) return NodeFilter.FILTER_REJECT;
        return NodeFilter.FILTER_ACCEPT;
      }
    });
    let node;
    while ((node = walker.nextNode())) translateTextNode(node);
    if (root.querySelectorAll) {
      root.querySelectorAll('[placeholder],[title],[aria-label],input[type="submit"],input[type="button"]').forEach(el => {
        ['placeholder','title','aria-label'].forEach(attr => {
          if (!el.hasAttribute(attr)) return;
          const value = el.getAttribute(attr);
          const result = normalized.get((value || '').trim().toLocaleLowerCase());
          if (result) el.setAttribute(attr, result);
        });
      });
      root.querySelectorAll('input[type="submit"],input[type="button"]').forEach(el => {
        const result = normalized.get((el.value || '').trim().toLocaleLowerCase());
        if (result) el.value = result;
      });
    }
  }
  document.documentElement.lang = 'sw';
  translateElement(document.body);
  const observer = new MutationObserver(records => records.forEach(record => {
    record.addedNodes.forEach(node => {
      if (node.nodeType === Node.TEXT_NODE) translateTextNode(node);
      else if (node.nodeType === Node.ELEMENT_NODE) translateElement(node);
    });
  }));
  observer.observe(document.body, {childList:true, subtree:true});
})();
