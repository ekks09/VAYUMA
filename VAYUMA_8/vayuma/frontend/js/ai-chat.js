/* VAYUMA TRIX AI — Gemini-style chat shell for the full page (ai_advisor.php)
 * and the floating drawer on every signed-in page.
 *
 * Layout: fixed top bar, one scrolling stream, composer dock. Mobile keyboards
 * are handled with dynamic viewport units plus the VisualViewport API, so the
 * composer rides above the keyboard and the stream is never covered.
 *
 * Behaviour:
 * - Text + photo input only. There is no microphone, speech or read-aloud
 *   surface anywhere in this component.
 * - Sending appends the member's turn immediately, clears the composer,
 *   retracts the keyboard on touch devices and pins the new question near the
 *   top so the answer unfolds below it. The stream only follows new content
 *   while the member has not scrolled away; otherwise a "Latest" pill appears.
 * - Photos (up to 3) are compressed on the device to 1280px / JPEG 0.82
 *   before upload, with a progress ring per thumbnail. The server re-checks
 *   the real type and strips EXIF/GPS.
 * - Model and provider text is never rendered as HTML: DOM text nodes only.
 */
(() => {
  'use strict';

  const MAX_IMAGES = 3;
  const MAX_IMAGE_BYTES = 4 * 1024 * 1024;
  const MAX_SOURCE_BYTES = 30 * 1024 * 1024;
  const MAX_EDGE_PX = 1280;
  const JPEG_QUALITY = 0.82;
  const MAX_CHARS = 8000;
  const INPUT_MAX_HEIGHT = 132;
  const FOLLOW_THRESHOLD = 80;
  // Slightly above the server's provider deadline (45s by default), so the
  // server's own clean message normally arrives first.
  const REQUEST_TIMEOUT_MS = 75000;
  const ATTACH_MARK = /(?:^|\n\n)\[Attached: ([^\]\n]{1,400})\]$/;

  const words = {
    en: {
      appName: 'VAYUMA TRIX AI', general: 'General',
      openSettings: 'Chat settings: crop focus, mode and language', settings: 'Chat settings', closeSettings: 'Close settings',
      cropFocus: 'Crop focus', cropNone: 'No specific crop', cropOther: 'Type another crop', cropUse: 'Use',
      cropHint: 'Only the crop name is shared with the AI, and only while it is selected.',
      mode: 'Mode', modeGeneral: 'General', modeAgri: 'Agri-Pro', lang: 'Language',
      recent: 'Recent chats', emptyHistory: 'No saved chats in this session yet.', sessionNotice: 'Chats are saved for this sign-in session only.',
      saveError: 'This chat could not be saved in this session.', deleteChat: 'Delete saved chat', historyError: 'Saved chats could not be loaded.',
      newChat: 'New chat', back: 'Back to dashboard', backPrev: 'Go back', close: 'Close chat', open: 'Open VAYUMA TRIX AI',
      welcomeTitle: 'How can I help today?',
      welcome: 'Ask about crops, livestock, markets or your VAYUMA account. Attach a photo of a leaf, pest or animal for a closer look.',
      chips: [
        { icon: 'sprout', title: 'Plan my planting', sub: 'For the coming rains', prompt: 'Help me plan what to plant and when for the coming rains in my area, with a simple step-by-step schedule.' },
        { icon: 'camera', title: 'Check a crop photo', sub: 'Pests, disease, deficiency', action: 'photo' },
        { icon: 'layers', title: 'Improve my soil', sub: 'Low-cost steps', prompt: 'How can I improve my soil fertility at low cost? Give practical steps I can start this week.' },
        { icon: 'tag', title: 'Get better prices', sub: 'Selling on VAYUMA', prompt: 'How can I get better prices for my produce, and how do I use VAYUMA to reach buyers?' }
      ],
      placeholder: 'Ask VAYUMA anything…', placeholderPhotos: 'Ask about your photos (optional)…', inputLabel: 'Message VAYUMA TRIX AI',
      attach: 'Photo', attachAria: 'Attach photos from camera or gallery',
      send: 'Send message', stop: 'Stop generating',
      caption: 'Questions, photos and your account category go to an external AI service. Verify important advice.',
      captionShort: 'AI can make mistakes. Verify important advice.',
      thinking: 'Thinking…', looking: 'Analyzing your photo…', lookingMany: 'Analyzing your photos…', slow: 'Still working — photos can take a little longer.',
      contextUsed: 'What this answer used',
      error: 'Unable to get a response. Please try again.', timeout: 'That took too long. Please try again.',
      offline: 'You appear to be offline. Your question and photos are kept — send them when you are back online.',
      stopped: 'Response stopped.', retry: 'Try again', regenerate: 'Regenerate', copy: 'Copy', copied: 'Copied', copyError: 'Copy failed',
      jump: 'Latest', remove: 'Remove photo', retryUpload: 'Retry upload', preparing: 'Compressing', uploading: 'Uploading', ready: 'Ready', failed: 'Failed',
      tooMany: 'You can attach up to 3 photos per message.', badType: 'is not a supported photo. Use JPEG, PNG or WebP.',
      tooLarge: 'That photo is too large even after compression (4 MB limit).',
      waitUploads: 'Finishing photo uploads…', fixUploads: 'Remove or retry the photos that failed to upload.', uploadError: 'Upload failed. Please try again.',
      visionUnavailable: 'Your photo could not be analysed on this server, so this answer is based on your text only. Describe what you see for better advice.',
      filesMissing: 'Some photos were no longer available and were skipped.',
      photoAlt: 'Your photo', openPhoto: 'Open photo', closePhoto: 'Close photo', dropHint: 'Drop photos to attach', chars: 'characters',
      links: 'VAYUMA links'
    },
    sw: {
      appName: 'VAYUMA TRIX AI', general: 'Jumla',
      openSettings: 'Mipangilio: zao lengwa, aina na lugha', settings: 'Mipangilio ya mazungumzo', closeSettings: 'Funga mipangilio',
      cropFocus: 'Zao lengwa', cropNone: 'Hakuna zao maalum', cropOther: 'Andika zao lingine', cropUse: 'Tumia',
      cropHint: 'Jina la zao pekee ndilo hutumwa kwa AI, na tu likiwa limechaguliwa.',
      mode: 'Aina', modeGeneral: 'Jumla', modeAgri: 'Agri-Pro', lang: 'Lugha',
      recent: 'Mazungumzo ya karibuni', emptyHistory: 'Bado hakuna mazungumzo yaliyohifadhiwa katika kipindi hiki.', sessionNotice: 'Mazungumzo huhifadhiwa katika kipindi hiki cha kuingia pekee.',
      saveError: 'Mazungumzo haya hayakuhifadhiwa katika kipindi hiki.', deleteChat: 'Futa mazungumzo yaliyohifadhiwa', historyError: 'Mazungumzo yaliyohifadhiwa hayakupakiwa.',
      newChat: 'Mazungumzo mapya', back: 'Rudi kwenye dashibodi', backPrev: 'Rudi ulipotoka', close: 'Funga mazungumzo', open: 'Fungua VAYUMA TRIX AI',
      welcomeTitle: 'Nikusaidie nini leo?',
      welcome: 'Habari! Uliza kuhusu mazao, mifugo, masoko au akaunti yako ya VAYUMA. Ambatisha picha ya jani, mdudu au mnyama kwa uchunguzi wa karibu.',
      chips: [
        { icon: 'sprout', title: 'Panga upanzi wangu', sub: 'Kwa mvua zijazo', prompt: 'Nisaidie kupanga nipande nini na lini kwa mvua zijazo katika eneo langu, kwa ratiba rahisi ya hatua kwa hatua.' },
        { icon: 'camera', title: 'Kagua picha ya zao', sub: 'Wadudu, magonjwa, upungufu', action: 'photo' },
        { icon: 'layers', title: 'Boresha udongo wangu', sub: 'Hatua za gharama nafuu', prompt: 'Ninawezaje kuboresha rutuba ya udongo wangu kwa gharama nafuu? Nipe hatua ninazoweza kuanza wiki hii.' },
        { icon: 'tag', title: 'Pata bei bora', sub: 'Kuuza kupitia VAYUMA', prompt: 'Ninawezaje kupata bei bora kwa mazao yangu, na nitumieje VAYUMA kuwafikia wanunuzi?' }
      ],
      placeholder: 'Uliza VAYUMA chochote…', placeholderPhotos: 'Uliza kuhusu picha (si lazima)…', inputLabel: 'Andika ujumbe kwa VAYUMA TRIX AI',
      attach: 'Picha', attachAria: 'Ambatisha picha kutoka kamera au matunzio',
      send: 'Tuma ujumbe', stop: 'Simamisha jibu',
      caption: 'Maswali, picha na aina ya akaunti yako hutumwa kwa huduma ya AI ya nje. Thibitisha ushauri muhimu.',
      captionShort: 'AI inaweza kukosea. Thibitisha ushauri muhimu.',
      thinking: 'Inafikiri…', looking: 'Inachambua picha yako…', lookingMany: 'Inachambua picha zako…', slow: 'Bado inaendelea — picha huchukua muda kidogo zaidi.',
      contextUsed: 'Jibu hili lilitumia nini',
      error: 'Jibu halijapatikana. Tafadhali jaribu tena.', timeout: 'Imechukua muda mrefu mno. Tafadhali jaribu tena.',
      offline: 'Hauna mtandao kwa sasa. Swali na picha zako zimehifadhiwa — zitume ukirudi mtandaoni.',
      stopped: 'Jibu limesimamishwa.', retry: 'Jaribu tena', regenerate: 'Jibu tena', copy: 'Nakili', copied: 'Imenakiliwa', copyError: 'Kunakili kumeshindikana',
      jump: 'Mpya zaidi', remove: 'Ondoa picha', retryUpload: 'Pakia tena', preparing: 'Inabana', uploading: 'Inapakia', ready: 'Tayari', failed: 'Imeshindikana',
      tooMany: 'Unaweza kuambatisha hadi picha 3 kwa ujumbe mmoja.', badType: 'si picha inayokubalika. Tumia JPEG, PNG au WebP.',
      tooLarge: 'Picha ni kubwa mno hata baada ya kubanwa (kikomo MB 4).',
      waitUploads: 'Inamaliza kupakia picha…', fixUploads: 'Ondoa au pakia tena picha zilizoshindikana.', uploadError: 'Kupakia kumeshindikana. Tafadhali jaribu tena.',
      visionUnavailable: 'Picha yako haikuweza kuchambuliwa kwenye seva hii, hivyo jibu hili linategemea maandishi yako tu. Eleza unachoona kwa ushauri bora.',
      filesMissing: 'Baadhi ya picha hazikupatikana tena na zimerukwa.',
      photoAlt: 'Picha yako', openPhoto: 'Fungua picha', closePhoto: 'Funga picha', dropHint: 'Achia picha hapa kuambatisha', chars: 'herufi',
      links: 'Viungo vya VAYUMA'
    },
    sheng: {
      appName: 'VAYUMA TRIX AI', general: 'Kawaida',
      openSettings: 'Settings: crop, mode na lugha', settings: 'Settings za chat', closeSettings: 'Funga settings',
      cropFocus: 'Crop ya focus', cropNone: 'Hakuna crop special', cropOther: 'Andika crop ingine', cropUse: 'Tumia',
      cropHint: 'Jina ya crop pekee ndio hutumwa kwa AI, na tu ikiwa imechaguliwa.',
      mode: 'Mode', modeGeneral: 'Kawaida', modeAgri: 'Agri-Pro', lang: 'Lugha',
      recent: 'Chats za juzi', emptyHistory: 'Hakuna chats zimesaviwa kwa session hii bado.', sessionNotice: 'Chats zinasaviwa kwa session hii pekee.',
      saveError: 'Chat hii haikusaviwa kwa session hii.', deleteChat: 'Futa chat', historyError: 'Chats zilizosaviwa hazikuload.',
      newChat: 'Chat mpya', back: 'Rudi dashboard', backPrev: 'Rudi ulipokuwa', close: 'Funga chat', open: 'Fungua VAYUMA TRIX AI',
      welcomeTitle: 'Nikusaidie aje leo?',
      welcome: 'Niaje! Uliza kuhusu crops, mifugo, soko ama account yako ya VAYUMA. Tuma picha ya jani, mdudu ama mnyama tucheki poa.',
      chips: [
        { icon: 'sprout', title: 'Panga planting yangu', sub: 'Kwa mvua zinakuja', prompt: 'Nisaidie kupanga nipande nini na lini kwa mvua zinakuja area yangu, na schedule simple ya step by step.' },
        { icon: 'camera', title: 'Cheki picha ya crop', sub: 'Wadudu, magonjwa, upungufu', action: 'photo' },
        { icon: 'layers', title: 'Improve udongo yangu', sub: 'Steps za bei poa', prompt: 'Naeza improve fertility ya udongo yangu aje kwa bei poa? Nipe steps naeza anza wiki hii.' },
        { icon: 'tag', title: 'Pata bei poa', sub: 'Kuuza kwa VAYUMA', prompt: 'Naeza pata bei poa aje kwa mazao yangu, na nitumie VAYUMA aje kufikia buyers?' }
      ],
      placeholder: 'Uliza VAYUMA chochote…', placeholderPhotos: 'Uliza kuhusu picha (si lazima)…', inputLabel: 'Andika message kwa VAYUMA TRIX AI',
      attach: 'Picha', attachAria: 'Attach picha kutoka camera ama gallery',
      send: 'Tuma message', stop: 'Stop jibu',
      caption: 'Maswali, picha na category ya account yako hutumwa kwa AI service ya nje. Confirm advice muhimu.',
      captionShort: 'AI inaeza kosea. Confirm advice muhimu.',
      thinking: 'Inafikiria…', looking: 'Inacheki picha yako…', lookingMany: 'Inacheki picha zako…', slow: 'Bado iko kazi — picha huchukua time kidogo.',
      contextUsed: 'Jibu hii ilitumia nini',
      error: 'Jibu haijapatikana. Jaribu tena.', timeout: 'Imechukua time mingi sana. Jaribu tena.',
      offline: 'Uko offline saa hii. Swali na picha zako ziko safe — tuma ukirudi online.',
      stopped: 'Jibu limestopiwa.', retry: 'Jaribu tena', regenerate: 'Jibu upya', copy: 'Copy', copied: 'Imecopy', copyError: 'Copy imefail',
      jump: 'Mpya', remove: 'Toa picha', retryUpload: 'Upload tena', preparing: 'Inabana', uploading: 'Ina-upload', ready: 'Iko tayari', failed: 'Imefail',
      tooMany: 'Unaweza attach picha 3 pekee kwa message moja.', badType: 'si picha inakubalika. Tumia JPEG, PNG ama WebP.',
      tooLarge: 'Picha ni kubwa sana hata baada ya kubanwa (limit MB 4).',
      waitUploads: 'Inamaliza ku-upload picha…', fixUploads: 'Toa ama upload tena picha zimefail.', uploadError: 'Upload imefail. Jaribu tena.',
      visionUnavailable: 'Picha yako haikuweza kucheckiwa kwa server hii, so jibu hii ni ya text yako pekee. Eleza unaona nini upate advice poa.',
      filesMissing: 'Picha zingine hazikupatikana na zimerukwa.',
      photoAlt: 'Picha yako', openPhoto: 'Fungua picha', closePhoto: 'Funga picha', dropHint: 'Wachilia picha hapa', chars: 'herufi',
      links: 'Links za VAYUMA'
    }
  };

  /* Waiting copy: what the server is really doing while it prepares an answer
     (ai_chat_api.php gathers the account summary, saved weather, soil records
     and any photos before the model writes). Labels stay short for 360px. */
  const loadingWords = {
    en: {
      connect: 'Connecting to TRIX AI', photo: 'Studying your photo', photos: 'Studying your photos',
      photoDetail: 'Checking for pest and disease signs', profile: 'Reading your farm profile',
      weather: 'Checking your local weather', soil: 'Looking at your soil records', crop: 'Focusing on {crop}',
      agri: 'Applying agronomy guidance', think: 'Thinking it through', write: 'Writing your answer',
      longer: 'Still working on it', almost: 'Almost there',
      noteLonger: 'Detailed answers can take a little longer.',
      noteSlow: 'Taking longer than usual. You can keep waiting or tap Stop.',
      tipLabel: 'While you wait',
      tips: [
        'Scout your crop early in the morning: pests are easiest to spot before the heat.',
        'Spray only when wind is below 15 km/h so the mix lands on your crop.',
        'A clear, close photo of one leaf, top and underside, gives the best diagnosis.',
        'Plant once the rains settle and the top soil stays moist.',
        'Keep a simple record of inputs and costs. It makes every season easier to plan.'
      ]
    },
    sw: {
      connect: 'Inaunganisha na TRIX AI', photo: 'Inachunguza picha yako', photos: 'Inachunguza picha zako',
      photoDetail: 'Inatafuta dalili za wadudu na magonjwa', profile: 'Inasoma wasifu wa shamba lako',
      weather: 'Inakagua hali ya hewa ya eneo lako', soil: 'Inaangalia rekodi za udongo wako', crop: 'Inazingatia {crop}',
      agri: 'Inatumia mwongozo wa kilimo', think: 'Inafikiria kwa makini', write: 'Inaandika jibu lako',
      longer: 'Bado inaendelea', almost: 'Karibu tayari',
      noteLonger: 'Majibu ya kina huchukua muda kidogo zaidi.',
      noteSlow: 'Inachukua muda zaidi ya kawaida. Unaweza kusubiri au kubonyeza Simamisha.',
      tipLabel: 'Ukisubiri',
      tips: [
        'Kagua zao lako asubuhi mapema: wadudu huonekana kwa urahisi kabla ya joto.',
        'Nyunyiza dawa upepo ukiwa chini ya km 15 kwa saa ili dawa ibaki kwenye zao lako.',
        'Picha wazi ya karibu ya jani moja, juu na chini, hutoa utambuzi bora zaidi.',
        'Panda mvua zikishatulia na udongo wa juu ukiwa na unyevu.',
        'Weka rekodi rahisi ya pembejeo na gharama. Inarahisisha kupanga kila msimu.'
      ]
    },
    sheng: {
      connect: 'Ina-connect na TRIX AI', photo: 'Inacheki picha yako', photos: 'Inacheki picha zako',
      photoDetail: 'Inatafuta signs za wadudu na magonjwa', profile: 'Inasoma profile ya shamba yako',
      weather: 'Inacheki weather ya area yako', soil: 'Inacheki records za udongo', crop: 'Ina-focus kwa {crop}',
      agri: 'Inatumia guidance ya kilimo', think: 'Inafikiria poa', write: 'Inaandika jibu yako',
      longer: 'Bado iko kazi', almost: 'Karibu inamaliza',
      noteLonger: 'Jibu ya detail huchukua time kidogo.',
      noteSlow: 'Inachukua time kuliko kawaida. Unaweza wait ama ubonyeze Stop.',
      tipLabel: 'Ukingoja',
      tips: [
        'Cheki crop yako asubuhi mapema: wadudu huonekana fiti kabla jua ikali.',
        'Spray tu wind ikiwa chini ya 15 km/h, dawa ishikane na crop yako.',
        'Picha clear ya jani moja karibu, juu na chini, inasaidia diagnosis poa.',
        'Panda mvua ikishasettle na udongo wa juu uko na unyevu.',
        'Andika inputs na gharama zako. Inakusaidia kupanga kila msimu.'
      ]
    }
  };

  const paths = {
    back: '<path d="M19 12H5M11 6l-6 6 6 6"/>',
    close: '<path d="M6 6l12 12M18 6 6 18"/>',
    compose: '<path d="M11 4H6a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-5"/><path d="M18.4 2.6a2 2 0 0 1 2.9 2.9L12 14.8l-4 1 1-4z"/>',
    chevron: '<path d="M6 9l6 6 6-6"/>',
    image: '<rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="9" cy="9" r="2"/><path d="M21 15l-5-5L5 21"/>',
    camera: '<path d="M3 8a2 2 0 0 1 2-2h2l2-2h6l2 2h2a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><circle cx="12" cy="13" r="4"/>',
    sprout: '<path d="M12 20v-8"/><path d="M12 12C12 8 9 5 4 5c0 4 3 7 8 7z"/><path d="M12 14c0-3 2.5-6 8-6 0 3.5-3 6-8 6z"/>',
    layers: '<path d="M12 3l9 5-9 5-9-5z"/><path d="M3 13l9 5 9-5"/>',
    tag: '<path d="M20.6 13.4l-7.2 7.2a2 2 0 0 1-2.8 0L3 13V3h10l7.6 7.6a2 2 0 0 1 0 2.8z"/><circle cx="7.5" cy="7.5" r="1.5"/>',
    send: '<path d="M12 19V5"/><path d="M5 12l7-7 7 7"/>',
    copy: '<rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
    check: '<path d="M5 12l5 5L20 7"/>',
    retry: '<path d="M20 11a8 8 0 1 0-2.3 5.7"/><path d="M20 4v7h-7"/>',
    arrowDown: '<path d="M12 5v14M5 12l7 7 7-7"/>',
    alert: '<circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16h.01"/>',
    trash: '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 12a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2l1-12M9 7V4h6v3"/>',
    leaf: '<path d="M5 19c0-8 5-13 14-14 0 9-5 14-13 14z"/><path d="M5 19l8-8"/>',
    link: '<path d="M5 12h14M13 6l6 6-6 6"/>'
  };
  const svg = (name, size = 18, cls = 'vy-ico') => `<svg class="${cls}" viewBox="0 0 24 24" width="${size}" height="${size}" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">${paths[name]}</svg>`;
  const STOP_ICON = '<svg class="vy-ico vy-ico--stop" viewBox="0 0 14 14" width="14" height="14" fill="currentColor" aria-hidden="true" focusable="false"><rect x="1" y="1" width="12" height="12" rx="2.5"/></svg>';

  const csrf = document.querySelector('meta[name="vayuma-ai-csrf"]')?.content;
  if (!csrf) return;
  const page = document.querySelector('[data-ai-page]');
  const uiLang = (document.querySelector('meta[name="vayuma-ui-lang"]')?.content || document.documentElement.lang || 'en').toLowerCase();
  let language = uiLang === 'sheng' ? 'sheng' : (uiLang.startsWith('sw') ? 'sw' : 'en');
  const t = () => words[language];
  const media = q => !!(window.matchMedia && window.matchMedia(q).matches);
  const isTouch = () => media('(pointer: coarse)');
  const reducedMotion = () => media('(prefers-reduced-motion: reduce)');

  /* ---------- Shell ---------- */
  const shell = document.createElement('div');
  shell.id = 'vy-chat-shell';
  shell.className = page ? 'vy-chat-shell vy-chat-shell--page' : 'vy-chat-shell vy-chat-shell--drawer';
  // Back target is validated server-side (vayuma_workspace_return_navigation);
  // it is the dashboard unless the member arrived with an allow-listed return_to.
  const clean = v => String(v || '').replace(/["<>]/g, '');
  const dashboardHref = clean(document.body.dataset.dashboard) || 'role.php';
  const returnHref = clean(document.body.dataset.return) || dashboardHref;
  const leading = page
    ? `<a class="vy-chat-icon-btn vy-chat-back" href="${returnHref}" data-aria="${returnHref === dashboardHref ? 'back' : 'backPrev'}">${svg('back', 20)}</a>`
    : `<button type="button" class="vy-chat-icon-btn vy-chat-close" data-aria="close">${svg('close', 20)}</button>`;
  shell.innerHTML = `
  <header class="vy-chat-topbar">
    ${leading}
    <button type="button" class="vy-chat-model-pill" aria-haspopup="dialog" aria-expanded="false" aria-controls="vy-chat-sheet" data-aria="openSettings">
      <span class="vy-chat-model-dot" aria-hidden="true"></span><span class="vy-chat-model-name"><span class="vy-chat-model-full" data-text="appName"></span><span class="vy-chat-model-short">TRIX AI</span></span><span class="vy-chat-model-sep" aria-hidden="true"></span><span class="vy-chat-model-crop"></span>${svg('chevron', 16, 'vy-ico vy-chat-model-chevron')}
    </button>
    <button type="button" class="vy-chat-icon-btn vy-chat-new" data-aria="newChat">${svg('compose', 19)}</button>
  </header>
  <main id="vy-chat-stream" class="vy-chat-stream" role="log" aria-live="polite" aria-relevant="additions">
    <div id="vy-chat-stream-inner" class="vy-chat-stream-inner"><div id="vy-scroll-anchor" aria-hidden="true"></div></div>
  </main>
  <button type="button" id="vy-jump-bottom" class="vy-jump-bottom" hidden>${svg('arrowDown', 15)}<span data-text="jump"></span></button>
  <footer class="vy-composer-dock">
    <p class="vy-composer-status" role="status" aria-live="polite"></p>
    <form class="vy-composer-pill" novalidate>
      <div id="vy-attachment-strip" class="vy-attachment-strip" aria-live="polite"></div>
      <label class="vy-sr" for="vy-prompt-input" data-text="inputLabel"></label>
      <textarea id="vy-prompt-input" class="vy-prompt-input" name="question" rows="1" maxlength="8000" autocomplete="off"></textarea>
      <div class="vy-composer-toolbar">
        <button type="button" id="vy-attach-btn" class="vy-attach-btn" data-aria="attachAria">${svg('image', 17)}<span data-text="attach"></span></button>
        <span class="vy-count" hidden></span>
        <button type="submit" id="vy-send-btn" class="vy-send-btn" data-aria="send">${svg('send', 18, 'vy-ico vy-ico--send')}${STOP_ICON}</button>
      </div>
      <input type="file" id="vy-image-input" class="vy-file-input" accept="image/jpeg,image/png,image/webp,image/*" multiple hidden>
    </form>
    <p class="vy-composer-caption"></p>
  </footer>
  <div class="vy-sheet-layer" hidden>
    <div class="vy-sheet-backdrop"></div>
    <section id="vy-chat-sheet" class="vy-sheet" role="dialog" aria-modal="true" aria-labelledby="vy-sheet-title">
      <div class="vy-sheet-handle" aria-hidden="true"></div>
      <div class="vy-sheet-head"><h2 id="vy-sheet-title" data-text="settings"></h2><button type="button" class="vy-chat-icon-btn vy-sheet-close" data-aria="closeSettings">${svg('close', 18)}</button></div>
      <div class="vy-sheet-body">
        <section class="vy-sheet-section" aria-labelledby="vy-crop-label">
          <h3 id="vy-crop-label" data-text="cropFocus"></h3>
          <div class="vy-choice-row vy-crop-options" role="group" aria-labelledby="vy-crop-label"></div>
          <form class="vy-crop-form" novalidate><label class="vy-sr" for="vy-crop-input" data-text="cropOther"></label><input id="vy-crop-input" type="text" maxlength="60" autocomplete="off" enterkeyhint="done"><button type="submit" class="vy-chip-btn" data-text="cropUse"></button></form>
          <p class="vy-sheet-hint" data-text="cropHint"></p>
        </section>
        <section class="vy-sheet-section" aria-labelledby="vy-mode-label">
          <h3 id="vy-mode-label" data-text="mode"></h3>
          <div class="vy-segment" role="group" aria-labelledby="vy-mode-label"><button type="button" data-mode="general" data-text="modeGeneral"></button><button type="button" data-mode="agri-pro" data-text="modeAgri"></button></div>
        </section>
        <section class="vy-sheet-section" aria-labelledby="vy-lang-label">
          <h3 id="vy-lang-label" data-text="lang"></h3>
          <div class="vy-segment" role="group" aria-labelledby="vy-lang-label"><button type="button" data-lang="en">English</button><button type="button" data-lang="sw">Kiswahili</button><button type="button" data-lang="sheng">Sheng</button></div>
        </section>
        <section class="vy-sheet-section" aria-labelledby="vy-recent-label">
          <h3 id="vy-recent-label" data-text="recent"></h3>
          <div class="vy-history-list"></div>
          <p class="vy-sheet-hint vy-history-note" data-text="sessionNotice"></p>
        </section>
        <p class="vy-sheet-hint vy-sheet-disclosure" data-text="caption"></p>
      </div>
    </section>
  </div>
  <div class="vy-lightbox" role="dialog" aria-modal="true" hidden>
    <button type="button" class="vy-chat-icon-btn vy-lightbox-close" data-aria="closePhoto">${svg('close', 20)}</button>
    <img alt="">
  </div>
  <div class="vy-drop" hidden aria-hidden="true">${svg('image', 30)}<span data-text="dropHint"></span></div>`;

  const by = s => shell.querySelector(s);
  const stream = by('#vy-chat-stream'), streamInner = by('#vy-chat-stream-inner'), anchor = by('#vy-scroll-anchor');
  const jumpBtn = by('#vy-jump-bottom'), dock = by('.vy-composer-dock'), form = by('.vy-composer-pill');
  const strip = by('#vy-attachment-strip'), input = by('#vy-prompt-input'), attachBtn = by('#vy-attach-btn');
  const fileInput = by('#vy-image-input'), sendBtn = by('#vy-send-btn'), counter = by('.vy-count');
  const statusLine = by('.vy-composer-status'), caption = by('.vy-composer-caption');
  const pill = by('.vy-chat-model-pill'), sheetLayer = by('.vy-sheet-layer'), sheet = by('.vy-sheet');
  const historyList = by('.vy-history-list'), cropOptions = by('.vy-crop-options'), cropInput = by('#vy-crop-input');
  const lightbox = by('.vy-lightbox'), drop = by('.vy-drop');

  let controller = null, requestId = 0, active = null, uploadWait = null;
  let isUserScrolledUp = false, latest = null; // latest: {user, assistant, question, attachments, inHistory}
  let history = [], conversation = [], chatId = newChatId(), saveChain = Promise.resolve();
  let pending = []; // composer photos: {key,file,name,size,status,id,error,preview,progress,promise,xhr}
  let fileKey = 0, crops = null, launcher = null, overlay = null, lastFocus = null, sheetReturn = null, lightboxReturn = null;
  let mode = 'general', crop = '';
  try { const prefs = JSON.parse(sessionStorage.getItem('vayuma-ai-prefs') || '{}'); if (prefs.mode === 'agri-pro') mode = 'agri-pro'; if (typeof prefs.crop === 'string') crop = prefs.crop.slice(0, 60); } catch (_) {}

  function newChatId() { const b = new Uint8Array(16); window.crypto.getRandomValues(b); return [...b].map(n => n.toString(16).padStart(2, '0')).join(''); }
  function apiCall(data, signal) { return fetch('ai_chat_api.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify(data), signal }); }
  function el(tag, cls, txt) { const e = document.createElement(tag); if (cls) e.className = cls; if (txt != null) e.textContent = txt; return e; }
  function clip(s, n) { return Array.from(s).slice(0, n).join(''); }
  function savePrefs() { try { sessionStorage.setItem('vayuma-ai-prefs', JSON.stringify({ mode, crop })); } catch (_) {} }
  function setStatus(msg, isError = false) { statusLine.textContent = msg || ''; statusLine.classList.toggle('is-error', !!(msg && isError)); }
  function busy() { return controller !== null; }

  /* ---------- Language ---------- */
  function translate() {
    const w = t();
    shell.querySelectorAll('[data-text]').forEach(e => { e.textContent = w[e.dataset.text] || ''; });
    shell.querySelectorAll('[data-aria]').forEach(e => { const v = w[e.dataset.aria] || ''; e.setAttribute('aria-label', v); e.title = v; });
    shell.querySelectorAll('[data-lang]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.lang === language)));
    shell.querySelectorAll('[data-mode]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.mode === mode)));
    cropInput.placeholder = w.cropOther;
    lightbox.setAttribute('aria-label', w.photoAlt);
    updatePill(); updateCaption(); updatePlaceholder(); renderCropOptions();
    const welcome = streamInner.querySelector('.vy-chat-welcome');
    if (welcome) welcome.replaceWith(welcomeNode());
    if (launcher) { launcher.setAttribute('aria-label', w.open); launcher.querySelector('.vy-fab-tip').textContent = w.appName; }
    if (overlay) shell.setAttribute('aria-label', w.appName);
    pending.forEach(renderThumb);
    updateComposerState();
  }
  function updatePill() { by('.vy-chat-model-crop').textContent = crop || t().general; }
  function updateCaption() { caption.textContent = shell.classList.contains('is-started') ? t().captionShort : t().caption; }
  function updatePlaceholder() { input.placeholder = pending.length ? t().placeholderPhotos : t().placeholder; }

  /* ---------- Empty state ---------- */
  function welcomeNode() {
    const w = t();
    const box = el('section', 'vy-chat-welcome');
    box.append(el('h1', 'vy-chat-welcome-title', w.welcomeTitle), el('p', 'vy-chat-welcome-sub', w.welcome));
    const grid = el('div', 'vy-prompt-chips');
    w.chips.forEach(chip => {
      const b = el('button', 'vy-prompt-chip'); b.type = 'button';
      if (chip.action) b.dataset.action = chip.action; else b.dataset.prompt = chip.prompt;
      const icon = el('span', 'vy-prompt-chip-icon'); icon.innerHTML = svg(chip.icon, 18);
      const label = el('span', 'vy-prompt-chip-text'); label.append(el('strong', '', chip.title), el('small', '', chip.sub));
      b.append(icon, label);
      grid.appendChild(b);
    });
    box.appendChild(grid);
    return box;
  }

  /* ---------- Composer ---------- */
  function resizeTextarea() {
    input.style.height = 'auto';
    input.style.height = Math.min(input.scrollHeight, INPUT_MAX_HEIGHT) + 'px';
    input.style.overflowY = input.scrollHeight > INPUT_MAX_HEIGHT ? 'auto' : 'hidden';
    const n = input.value.length;
    counter.hidden = n < MAX_CHARS - 1000;
    counter.textContent = n.toLocaleString() + ' / ' + MAX_CHARS.toLocaleString();
    counter.classList.toggle('is-limit', n >= MAX_CHARS);
    counter.setAttribute('aria-label', n + ' / ' + MAX_CHARS + ' ' + t().chars);
  }
  /** Empty -> disabled muted; Ready -> emerald arrow; Generating -> stop square. */
  function updateComposerState() {
    const generating = busy() || uploadWait !== null;
    const hasContent = input.value.trim().length > 0 || pending.some(p => p.status !== 'error');
    sendBtn.classList.toggle('is-generating', generating);
    sendBtn.classList.toggle('is-ready', !generating && hasContent);
    sendBtn.disabled = !generating && !hasContent;
    const label = generating ? t().stop : t().send;
    sendBtn.setAttribute('aria-label', label); sendBtn.title = label;
    attachBtn.disabled = pending.length >= MAX_IMAGES;
    input.setAttribute('enterkeyhint', isTouch() ? 'enter' : 'send');
  }
  /* Drafts stay on this device only (localStorage) and are restored into the
     box on the next visit. Never auto-submitted: the member always presses Send. */
  const draftKey = 'vayuma-ai-composer-draft';
  function saveDraft() { try { if (input.value) localStorage.setItem(draftKey, input.value.slice(0, MAX_CHARS)); else localStorage.removeItem(draftKey); } catch (_) {} }
  function clearDraft() { try { localStorage.removeItem(draftKey); } catch (_) {} }

  /* ---------- Photos: pick, compress, upload ---------- */
  function addFiles(list) {
    const files = [...(list || [])];
    if (!files.length) return;
    setStatus('');
    for (const file of files) {
      if (pending.length >= MAX_IMAGES) { setStatus(t().tooMany, true); break; }
      if (!(file.type || '').startsWith('image/')) { setStatus(`${file.name || 'File'} ${t().badType}`, true); continue; }
      if (file.size > MAX_SOURCE_BYTES) { setStatus(t().tooLarge, true); continue; }
      const item = { key: ++fileKey, file, name: file.name || 'photo.jpg', size: file.size, status: 'preparing', id: null, error: '', progress: 0, preview: URL.createObjectURL(file) };
      pending.push(item);
      startUpload(item);
    }
    updatePlaceholder(); updateComposerState();
  }
  function removeItem(item) {
    if (item.xhr) item.xhr.abort();
    pending = pending.filter(p => p !== item);
    strip.querySelector(`[data-key="${item.key}"]`)?.remove();
    setStatus(''); updatePlaceholder(); updateComposerState();
    input.focus({ preventScroll: true });
  }
  function renderThumb(item) {
    let thumb = strip.querySelector(`[data-key="${item.key}"]`);
    if (!thumb) { thumb = el('div', 'vy-att-thumb'); thumb.dataset.key = String(item.key); strip.appendChild(thumb); }
    const w = t();
    thumb.className = 'vy-att-thumb is-' + item.status;
    const stateLabel = item.status === 'uploading' ? `${w.uploading} ${Math.round(item.progress * 100)}%` : item.status === 'preparing' ? w.preparing : item.status === 'error' ? (item.error || w.failed) : w.ready;
    thumb.setAttribute('role', 'group');
    thumb.setAttribute('aria-label', `${item.name}: ${stateLabel}`);
    thumb.title = item.status === 'error' ? stateLabel : item.name;
    thumb.replaceChildren();
    const img = el('img'); img.src = item.preview; img.alt = ''; img.decoding = 'async'; thumb.appendChild(img);
    if (item.status === 'preparing' || item.status === 'uploading') {
      const ring = el('span', 'vy-att-ring' + (item.status === 'preparing' ? ' is-indeterminate' : ''));
      const dash = (100 * (item.status === 'preparing' ? 0.28 : Math.max(0.04, item.progress))).toFixed(1);
      ring.innerHTML = `<svg viewBox="0 0 36 36" width="30" height="30" aria-hidden="true" focusable="false"><circle cx="18" cy="18" r="15.9" pathLength="100" class="vy-att-ring-track"/><circle cx="18" cy="18" r="15.9" pathLength="100" class="vy-att-ring-bar" stroke-dasharray="${dash} 100"/></svg>`;
      thumb.appendChild(ring);
    }
    if (item.status === 'error') {
      const retry = el('button', 'vy-att-retry'); retry.type = 'button'; retry.innerHTML = svg('retry', 18);
      retry.setAttribute('aria-label', `${w.retryUpload}: ${item.name}`); retry.title = stateLabel;
      retry.addEventListener('click', () => startUpload(item));
      thumb.appendChild(retry);
    }
    const remove = el('button', 'vy-att-remove'); remove.type = 'button'; remove.innerHTML = svg('close', 12);
    remove.setAttribute('aria-label', `${w.remove}: ${item.name}`);
    remove.addEventListener('click', () => removeItem(item));
    thumb.appendChild(remove);
  }
  async function decode(file) {
    if (window.createImageBitmap) {
      try { return await createImageBitmap(file, { imageOrientation: 'from-image' }); } catch (_) { /* fall back to <img> */ }
    }
    return new Promise((resolve, reject) => {
      const url = URL.createObjectURL(file), img = new Image();
      img.onload = () => { URL.revokeObjectURL(url); resolve(img); };
      img.onerror = () => { URL.revokeObjectURL(url); reject(new Error('decode')); };
      img.src = url;
    });
  }
  /** Downscale to 1280px on the longest edge and re-encode as JPEG 0.82 so a
      typical phone photo travels at ~150–300 KB over 3G/4G. */
  async function compressImage(file) {
    const okType = /^image\/(jpeg|png|webp)$/.test(file.type);
    let source;
    try { source = await decode(file); }
    catch (_) { if (okType && file.size <= MAX_IMAGE_BYTES) return file; throw new Error(`${file.name || ''} ${t().badType}`.trim()); }
    const w0 = source.width || source.naturalWidth, h0 = source.height || source.naturalHeight;
    if (okType && Math.max(w0, h0) <= MAX_EDGE_PX && file.size <= 600 * 1024) { source.close?.(); return file; }
    const scale = Math.min(1, MAX_EDGE_PX / Math.max(w0, h0));
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(w0 * scale)); canvas.height = Math.max(1, Math.round(h0 * scale));
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#ffffff'; ctx.fillRect(0, 0, canvas.width, canvas.height); // flatten PNG transparency
    ctx.drawImage(source, 0, 0, canvas.width, canvas.height);
    source.close?.();
    const blob = await new Promise(res => canvas.toBlob(res, 'image/jpeg', JPEG_QUALITY));
    if (!blob) { if (okType && file.size <= MAX_IMAGE_BYTES) return file; throw new Error(t().uploadError); }
    return new File([blob], (file.name || 'photo').replace(/\.[a-z0-9]+$/i, '') + '.jpg', { type: 'image/jpeg' });
  }
  function startUpload(item) {
    item.status = 'preparing'; item.error = ''; item.progress = 0; item.id = null;
    renderThumb(item); updateComposerState();
    item.promise = (async () => {
      let file;
      try { file = await compressImage(item.file); }
      catch (err) { item.status = 'error'; item.error = err.message || t().uploadError; renderThumb(item); updateComposerState(); return; }
      if (!pending.includes(item)) return;
      if (file.size > MAX_IMAGE_BYTES) { item.status = 'error'; item.error = t().tooLarge; renderThumb(item); updateComposerState(); return; }
      if (file !== item.file) { URL.revokeObjectURL(item.preview); item.preview = URL.createObjectURL(file); }
      item.size = file.size; item.status = 'uploading'; renderThumb(item);
      await new Promise(resolve => {
        const fd = new FormData(); fd.append('file', file, file.name || item.name); fd.append('csrf_token', csrf); fd.append('language', language);
        const xhr = new XMLHttpRequest(); item.xhr = xhr;
        xhr.open('POST', 'ai_chat_upload.php'); xhr.withCredentials = true; xhr.setRequestHeader('X-CSRF-Token', csrf); xhr.responseType = 'json'; xhr.timeout = 90000;
        let lastPaint = 0;
        xhr.upload.onprogress = e => {
          if (!e.lengthComputable) return;
          item.progress = e.loaded / e.total;
          const now = performance.now(); if (now - lastPaint < 100) return; lastPaint = now;
          const bar = strip.querySelector(`[data-key="${item.key}"] .vy-att-ring-bar`);
          if (bar) bar.setAttribute('stroke-dasharray', `${(100 * Math.max(0.04, item.progress)).toFixed(1)} 100`); else renderThumb(item);
        };
        const fail = msg => { item.status = 'error'; item.error = msg || t().uploadError; };
        xhr.onload = () => {
          const r = xhr.response;
          if (xhr.status === 200 && r && r.success === true && typeof r.attachment_id === 'string') { item.status = 'ready'; item.id = r.attachment_id; item.progress = 1; if (typeof r.name === 'string') item.name = r.name; }
          else fail(r && typeof r.error === 'string' ? r.error : '');
          resolve();
        };
        xhr.onerror = xhr.ontimeout = () => { fail(navigator.onLine ? '' : t().offline); resolve(); };
        xhr.onabort = () => resolve();
        xhr.send(fd);
      });
      item.xhr = null;
      if (pending.includes(item)) { renderThumb(item); updateComposerState(); if (item.status === 'error') setStatus(item.error, true); }
    })();
    return item.promise;
  }
  function openPicker() { if (pending.length >= MAX_IMAGES) { setStatus(t().tooMany, true); return; } fileInput.click(); }

  /* ---------- Scroll: pin, follow, jump ---------- */
  function distanceFromBottom() { return stream.scrollHeight - stream.scrollTop - stream.clientHeight; }
  function onStreamScroll() {
    isUserScrolledUp = distanceFromBottom() > FOLLOW_THRESHOLD;
    jumpBtn.hidden = !isUserScrolledUp;
  }
  stream.addEventListener('scroll', onStreamScroll, { passive: true });
  jumpBtn.addEventListener('click', () => {
    isUserScrolledUp = false;
    stream.scrollTo({ top: stream.scrollHeight, behavior: reducedMotion() ? 'auto' : 'smooth' });
    jumpBtn.hidden = true;
  });
  /* Reserve room under the newest question so it can sit at the top of the
     viewport while the answer unfolds below (no jump to the very bottom). */
  function sizeLatestTurn() {
    if (!latest || !latest.assistant || !latest.user || !latest.assistant.isConnected) return;
    const gap = parseFloat(getComputedStyle(streamInner).rowGap) || 22;
    const pad = getComputedStyle(stream);
    const room = stream.clientHeight - (parseFloat(pad.paddingTop) || 0) - (parseFloat(pad.paddingBottom) || 0) - latest.user.offsetHeight - anchor.offsetHeight - gap * 2 - 14;
    latest.assistant.style.minHeight = Math.max(0, Math.round(room)) + 'px';
  }
  function pinTurn(turnEl) {
    isUserScrolledUp = false;
    jumpBtn.hidden = true;
    const run = () => { sizeLatestTurn(); turnEl.scrollIntoView({ behavior: reducedMotion() ? 'auto' : 'smooth', block: 'start' }); };
    if (window.requestAnimationFrame) requestAnimationFrame(run); else run();
  }
  /* Follow growing content only while the member has not scrolled away, and
     never scroll the pinned question above the top edge. */
  function followLatest() {
    if (isUserScrolledUp || !latest || !latest.user) { onStreamScroll(); return; }
    const limit = Math.max(0, stream.scrollTop + latest.user.getBoundingClientRect().top - stream.getBoundingClientRect().top - 14);
    const target = Math.min(stream.scrollHeight - stream.clientHeight, limit);
    if (target > stream.scrollTop) stream.scrollTop = target;
    onStreamScroll();
  }

  /* ---------- Markdown (safe subset, DOM nodes only) ---------- */
  function inline(element, value) {
    value.split(/(\*\*[^*\n]+\*\*|`[^`\n]+`)/g).forEach(part => {
      if (part.startsWith('**') && part.endsWith('**') && part.length > 4) element.appendChild(el('strong', '', part.slice(2, -2)));
      else if (part.startsWith('`') && part.endsWith('`') && part.length > 2) element.appendChild(el('code', '', part.slice(1, -1)));
      else if (part) element.appendChild(document.createTextNode(part));
    });
  }
  function renderMarkdown(container, content) {
    const lines = content.replace(/\r\n?/g, '\n').split('\n');
    let list = null, para = null;
    const cells = row => row.trim().replace(/^\||\|$/g, '').split('|').map(c => c.trim());
    for (let i = 0; i < lines.length; i++) {
      const line = lines[i];
      // Tables: header row, |---| separator, body rows. Wrapped so wide
      // schedules scroll sideways instead of breaking a 360px screen.
      if (/^\s*\|.*\|\s*$/.test(line) && i + 1 < lines.length && /^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)*\|?\s*$/.test(lines[i + 1])) {
        list = null; para = null;
        const wrap = el('div', 'vy-table-wrap'); wrap.tabIndex = 0;
        const table = el('table'), thead = el('thead'), tbody = el('tbody'), hr = el('tr');
        cells(line).forEach(c => { const th = el('th'); inline(th, c); hr.appendChild(th); });
        thead.appendChild(hr); i += 1;
        while (i + 1 < lines.length && /^\s*\|.*\|\s*$/.test(lines[i + 1])) {
          i += 1; const tr = el('tr'); cells(lines[i]).forEach(c => { const td = el('td'); inline(td, c); tr.appendChild(td); }); tbody.appendChild(tr);
        }
        table.append(thead, tbody); wrap.appendChild(table); container.appendChild(wrap);
        continue;
      }
      const bullet = line.match(/^\s*([-*•]|\d+[.)])\s+(.+)$/);
      if (bullet) {
        para = null;
        const tag = /^\d/.test(bullet[1]) ? 'ol' : 'ul';
        if (!list || list.tagName.toLowerCase() !== tag) { list = document.createElement(tag); container.appendChild(list); }
        const li = document.createElement('li'); inline(li, bullet[2]); list.appendChild(li);
        continue;
      }
      list = null;
      if (!line.trim()) { para = null; continue; }
      if (/^\s*(-{3,}|\*{3,}|_{3,})\s*$/.test(line)) { para = null; container.appendChild(el('hr')); continue; }
      const heading = line.match(/^#{1,4}\s+(.+)$/);
      if (heading) { para = null; const h = el('h3', 'vy-md-h'); inline(h, heading[1]); container.appendChild(h); continue; }
      const quote = line.match(/^\s*>\s?(.*)$/);
      if (quote) { para = null; const q = el('blockquote'); inline(q, quote[1]); container.appendChild(q); continue; }
      if (para) { para.appendChild(document.createElement('br')); inline(para, line); }
      else { para = el('p'); inline(para, line); container.appendChild(para); }
    }
  }

  /* ---------- Turns ---------- */
  function withAttachNote(question, files) {
    if (!files.length) return question;
    const note = `[Attached: ${files.map(f => f.name.replace(/[\]\n]/g, '')).join(', ')}]`;
    return question ? `${question}\n\n${note}` : note;
  }
  function openLightbox(src, alt) {
    lightboxReturn = document.activeElement;
    const img = lightbox.querySelector('img'); img.src = src; img.alt = alt || t().photoAlt;
    lightbox.hidden = false;
    lightbox.querySelector('.vy-lightbox-close').focus({ preventScroll: true });
  }
  function closeLightbox() {
    if (lightbox.hidden) return;
    lightbox.hidden = true; lightbox.querySelector('img').removeAttribute('src');
    if (lightboxReturn && lightboxReturn.isConnected) lightboxReturn.focus({ preventScroll: true });
  }
  function appendUserTurn(question, attachments) {
    streamInner.querySelector('.vy-chat-welcome')?.remove();
    shell.classList.add('is-started'); updateCaption();
    const turn = el('article', 'vy-msg-turn'); turn.dataset.role = 'user';
    let body = question, files = attachments;
    if (!files.length) {
      const m = ATTACH_MARK.exec(question); // restored from history: show the note as chips
      if (m) { body = question.replace(ATTACH_MARK, ''); files = m[1].split(', ').map(name => ({ name })); }
    }
    if (files.length) {
      const row = el('div', 'vy-user-images');
      files.forEach(f => {
        if (f.preview) {
          const b = el('button', 'vy-user-image'); b.type = 'button'; b.setAttribute('aria-label', `${t().openPhoto}: ${f.name}`);
          const img = el('img'); img.src = f.preview; img.alt = f.name; img.decoding = 'async'; b.appendChild(img);
          b.addEventListener('click', () => openLightbox(f.preview, f.name));
          row.appendChild(b);
        } else {
          const chip = el('span', 'vy-user-file'); chip.innerHTML = svg('image', 14); chip.appendChild(el('span', '', f.name)); row.appendChild(chip);
        }
      });
      turn.appendChild(row);
    }
    if (body.trim()) turn.appendChild(el('div', 'vy-user-bubble', body));
    streamInner.insertBefore(turn, anchor);
    return turn;
  }
  function appendAssistantPlaceholder(attachments = [], question = '') {
    const w = t();
    const turn = el('article', 'vy-msg-turn is-pending'); turn.dataset.role = 'assistant'; turn.setAttribute('aria-busy', 'true');
    const head = el('div', 'vy-assistant-head');
    const avatar = el('span', 'vy-assistant-avatar is-thinking'); avatar.setAttribute('aria-hidden', 'true'); avatar.innerHTML = svg('leaf', 14);
    const status = el('span', 'vy-assistant-status');
    const live = el('span', 'vy-sr vy-loader-live', attachments.length ? (attachments.length > 1 ? w.lookingMany : w.looking) : w.thinking);
    live.setAttribute('role', 'status');
    head.append(avatar, status, live);
    const body = el('div', 'vy-assistant-body');
    const bars = el('div', 'vy-thinking-bars'); bars.setAttribute('aria-hidden', 'true');
    for (let i = 0; i < 3; i++) bars.appendChild(el('div', 'vy-thinking-bar'));
    body.appendChild(bars);
    turn.append(head, body);
    streamInner.insertBefore(turn, anchor);
    startLoader(turn, question, attachments);
    return turn;
  }

  /* ---------- Waiting experience ----------
     Answers can take 10-40 s. The pending turn narrates the steps the server
     really takes, ticks finished steps off, shows a clock, adds an honest
     note on long waits and a farming tip to read meanwhile. Nothing claims the
     answer is ready before it is, and Stop is always one tap away. */
  const STEP_GAPS_MS = [900, 1400, 1700, 2000, 2300, 2600, 3000, 3400, 3800];
  const LATE_STEPS = [[25000, 'longer', 'noteLonger'], [40000, 'almost', 'noteLonger'], [55000, 'almost', 'noteSlow']];
  const TIP_AFTER_MS = 9000, TIP_EVERY_MS = 8000, TRAIL_MAX = 3;
  function loadingPlan(question, attachments) {
    const plan = ['connect'];
    if (attachments.length) plan.push(attachments.length > 1 ? 'photos' : 'photo', 'photoDetail');
    plan.push('profile', 'weather');
    if (mode === 'agri-pro' || /soil|udongo|mbolea|fertili[sz]|manure|samadi|\bph\b/i.test(question)) plan.push('soil');
    if (crop) plan.push('crop');
    if (mode === 'agri-pro') plan.push('agri');
    plan.push('think', 'write');
    return plan;
  }
  function stepStartsAt(i) { let ms = 0; for (let k = 0; k < i; k++) ms += STEP_GAPS_MS[Math.min(k, STEP_GAPS_MS.length - 1)]; return ms; }
  function formatElapsed(sec) { return sec < 60 ? `${sec}s` : `${Math.floor(sec / 60)}:${String(sec % 60).padStart(2, '0')}`; }
  function startLoader(turn, question, attachments) {
    const plan = loadingPlan(question, attachments);
    const status = turn.querySelector('.vy-assistant-status'), live = turn.querySelector('.vy-loader-live');
    const body = turn.querySelector('.vy-assistant-body');
    const label = el('span', 'vy-loader-label'), clock = el('span', 'vy-loader-clock');
    clock.hidden = true;
    status.replaceChildren(label, clock);
    const trail = el('ol', 'vy-loader-trail'); trail.setAttribute('aria-hidden', 'true');
    const note = el('p', 'vy-loader-note'); note.hidden = true;
    const tip = el('p', 'vy-loader-tip'); tip.hidden = true;
    const tipLabel = el('strong', ''), tipText = el('span', '');
    tip.innerHTML = svg('sprout', 15); tip.append(tipLabel, tipText);
    body.prepend(trail); body.append(note, tip);
    const started = Date.now();
    let done = 0, shownKey = '', shownNote = '', shownLang = '', tipIndex = -1, tipAt = 0;
    const lw = () => loadingWords[language] || loadingWords.en;
    const say = key => {
      if (key === 'crop') return lw().crop.replace('{crop}', crop);
      if (key === 'noteLonger' && attachments.length) return t().slow;
      return lw()[key] || '';
    };
    function tick() {
      if (!turn.isConnected || !turn.classList.contains('is-pending')) { stop(); return; }
      const ms = Date.now() - started;
      let step = 0;
      while (step + 1 < plan.length && ms >= stepStartsAt(step + 1)) step++;
      let key = plan[step], noteKey = '';
      LATE_STEPS.forEach(([at, k, n]) => { if (ms >= at) { key = k; noteKey = n; } });
      const langChanged = shownLang !== language; shownLang = language;
      // Finished steps are ticked off; only the newest few stay visible.
      while (done < step) {
        const li = el('li', ''); li.dataset.key = plan[done];
        li.innerHTML = svg('check', 13); li.appendChild(el('span', '', say(plan[done])));
        trail.appendChild(li);
        while (trail.children.length > TRAIL_MAX) trail.firstElementChild.remove();
        done++;
      }
      if (langChanged) trail.querySelectorAll('li').forEach(li => { li.lastElementChild.textContent = say(li.dataset.key); });
      if (key !== shownKey || langChanged) {
        label.textContent = say(key);
        if (key !== shownKey) { label.classList.remove('is-in'); void label.offsetWidth; label.classList.add('is-in'); }
        shownKey = key;
      }
      if (noteKey !== shownNote || langChanged) {
        note.textContent = noteKey ? say(noteKey) : ''; note.hidden = !noteKey;
        if (noteKey === 'noteSlow' && shownNote !== 'noteSlow') live.textContent = say('noteSlow');
        shownNote = noteKey;
      }
      const sec = Math.floor(ms / 1000);
      clock.hidden = sec < 3; clock.textContent = formatElapsed(sec);
      if (ms >= TIP_AFTER_MS) {
        const tips = lw().tips, due = tipIndex < 0 || ms - tipAt >= TIP_EVERY_MS;
        if (due) {
          tipIndex = tipIndex < 0 ? Math.floor(Math.random() * tips.length) : (tipIndex + 1) % tips.length;
          tipAt = ms; tip.hidden = false;
          tip.classList.remove('is-in'); void tip.offsetWidth; tip.classList.add('is-in');
        }
        if (due || langChanged) { tipLabel.textContent = lw().tipLabel; tipText.textContent = tips[tipIndex % tips.length]; }
      }
    }
    const timer = setInterval(tick, 400);
    function stop() { clearInterval(timer); }
    turn.vyStopLoader = stop;
    tick();
  }
  function stopLoader(turn) {
    if (typeof turn.vyStopLoader === 'function') { turn.vyStopLoader(); delete turn.vyStopLoader; }
    turn.querySelector('.vy-loader-live')?.remove();
  }
  function copyButton(content) {
    const w = t();
    const b = el('button', 'vy-msg-action-btn'); b.type = 'button'; b.dataset.action = 'copy';
    const paint = (icon, label) => { b.innerHTML = svg(icon, 15); b.appendChild(el('span', '', label)); };
    paint('copy', w.copy);
    b.addEventListener('click', async () => {
      try { await navigator.clipboard.writeText(content); paint('check', t().copied); b.classList.add('is-done'); }
      catch (_) { paint('alert', t().copyError); }
      setTimeout(() => { paint('copy', t().copy); b.classList.remove('is-done'); }, 1800);
    });
    return b;
  }
  function regenerateButton(label) {
    const b = el('button', 'vy-msg-action-btn'); b.type = 'button'; b.dataset.action = 'regenerate';
    b.innerHTML = svg('retry', 15); b.appendChild(el('span', '', label));
    b.addEventListener('click', regenerate);
    return b;
  }
  // Navigation comes from the app's server-side catalogue, never parsed from
  // model text. Reject external URLs and anything outside known local routes.
  function navigationNode(links) {
    if (!Array.isArray(links)) return null;
    const allowed = /^(?:profile\.php|role\.php|dashboard\.php|[a-z0-9_]+_dashboard\.php|[a-z0-9_]+_profile\.php|profile_setup\.php|subscription\.php|market_connect\.php|my_orders\.php|stakeholder_offers\.php|stakeholder_requests\.php|stakeholder_directory\.php|feature_access\.php\?feature=(?:climate|soil)|budget_planner\.php|crop_calendar\.php|disease_helper\.php|onboarding\.php|claim_account\.php)$/;
    const nav = el('nav', 'vy-assistant-links'); nav.setAttribute('aria-label', t().links);
    links.slice(0, 4).forEach(item => {
      if (!item || typeof item.label !== 'string' || item.label.length > 100 || typeof item.href !== 'string' || !allowed.test(item.href)) return;
      const link = document.createElement('a'); link.href = item.href; link.textContent = item.label;
      link.insertAdjacentHTML('beforeend', svg('link', 13));
      nav.appendChild(link);
    });
    return nav.childElementCount ? nav : null;
  }
  /** state: answer | error | stopped. */
  function finalizeAssistantTurn(turn, state, content, reply = null) {
    const w = t();
    stopLoader(turn);
    turn.classList.remove('is-pending'); turn.removeAttribute('aria-busy');
    turn.querySelector('.vy-assistant-avatar')?.classList.remove('is-thinking');
    // Idempotent: a turn finalised twice (e.g. Stop racing a reply) is rebuilt, never half-updated.
    turn.querySelectorAll(':scope > .vy-assistant-actions, :scope > .vy-assistant-notice, :scope > .vy-assistant-context, :scope > nav').forEach(n => n.remove());
    const head = turn.querySelector('.vy-assistant-head');
    const oldStatus = head && head.querySelector('.vy-assistant-status');
    const context = reply && Array.isArray(reply.context_used) ? reply.context_used.filter(x => typeof x === 'string').slice(0, 8) : [];
    let status;
    if (context.length) {
      status = el('button', 'vy-assistant-status is-collapsible'); status.type = 'button'; status.setAttribute('aria-expanded', 'false');
      status.appendChild(el('span', '', w.appName)); status.insertAdjacentHTML('beforeend', svg('chevron', 14));
      status.setAttribute('aria-label', `${w.appName}: ${w.contextUsed}`);
      const details = el('ul', 'vy-assistant-context'); details.hidden = true;
      context.forEach(item => details.appendChild(el('li', '', item)));
      status.addEventListener('click', () => { const open = details.hidden; details.hidden = !open; status.setAttribute('aria-expanded', String(open)); });
      if (head) head.after(details);
    } else status = el('span', 'vy-assistant-status', w.appName);
    if (oldStatus) oldStatus.replaceWith(status); else if (head) head.appendChild(status);

    const body = turn.querySelector('.vy-assistant-body');
    body.replaceChildren();
    if (state === 'answer') renderMarkdown(body, content);
    else if (state === 'error') { const p = el('p', 'vy-assistant-error'); p.innerHTML = svg('alert', 16); p.appendChild(el('span', '', content)); body.appendChild(p); }
    else body.appendChild(el('p', 'vy-assistant-stopped', w.stopped));

    if (reply) {
      const notes = [];
      if (latest && latest.attachments.length && reply.vision_status && !['analyzed', 'none'].includes(reply.vision_status)) notes.push(w.visionUnavailable);
      if (reply.attachments_missing > 0) notes.push(w.filesMissing);
      notes.forEach(n => { const p = el('p', 'vy-assistant-notice'); p.innerHTML = svg('alert', 15); p.appendChild(el('span', '', n)); body.before(p); });
      const nav = navigationNode(reply.navigation_links);
      if (nav) body.after(nav);
    }
    // Reveal blocks top-down (opacity/transform only; instant with reduced motion).
    [...body.children].forEach((child, i) => { if (i < 12) { child.classList.add('vy-reveal'); child.style.setProperty('--i', String(i)); } });

    const actions = el('div', 'vy-assistant-actions');
    if (state === 'answer') actions.appendChild(copyButton(content));
    actions.appendChild(regenerateButton(state === 'error' ? w.retry : w.regenerate));
    turn.appendChild(actions);
    followLatest();
  }
  /* Regenerate exists on the newest answer only. */
  function dropOlderRegenerate() {
    streamInner.querySelectorAll('.vy-msg-turn[data-role="assistant"] [data-action="regenerate"]').forEach(b => { if (!latest || !latest.assistant.contains(b)) b.remove(); });
  }

  /* ---------- Sending ---------- */
  function setGenerating(on) {
    shell.classList.toggle('is-generating', on);
    updateComposerState();
  }
  function stopGenerating() {
    if (uploadWait) { uploadWait.cancelled = true; uploadWait = null; setStatus(''); updateComposerState(); return; }
    if (!controller) { setGenerating(false); return; }
    const c = controller, ctx = active;
    c.vyReason = 'user'; requestId++; controller = null; active = null;
    // Reset the button first: Stop must respond instantly whatever happens next.
    setGenerating(false);
    try { c.abort(); } catch (_) { /* already settled */ }
    try { if (ctx) finalizeAssistantTurn(ctx.turn, 'stopped', ''); } catch (_) { /* the composer is already usable */ }
  }

  /** Send one question. attachments: [{id,name,preview}] already uploaded.
      display=false re-asks the newest question in place (regenerate/retry). */
  async function ask(question, attachments, { display = true } = {}) {
    if (busy()) return false;
    if (!navigator.onLine) { setStatus(t().offline, true); return false; }
    let userTurn;
    if (display) {
      if (latest && latest.assistant) latest.assistant.style.minHeight = '';
      userTurn = appendUserTurn(question, attachments);
    } else {
      userTurn = latest.user;
      latest.assistant.remove(); // links and context details live inside the turn
    }
    const turn = appendAssistantPlaceholder(attachments, question);
    latest = { user: userTurn, assistant: turn, question, attachments, inHistory: false };
    dropOlderRegenerate();
    pinTurn(userTurn);

    const id = ++requestId;
    const myController = new AbortController(); controller = myController;
    active = { id, turn };
    const timer = setTimeout(() => { myController.vyReason = 'timeout'; myController.abort(); }, REQUEST_TIMEOUT_MS);
    setGenerating(true);
    const data = { question, language, mode, history: history.slice(-6) };
    if (crop) data.crop = crop;
    if (attachments.length) data.attachments = attachments.map(a => ({ id: a.id, name: a.name }));
    try {
      const res = await apiCall(data, myController.signal);
      let reply = null; try { reply = await res.json(); } catch (_) {}
      if (id !== requestId) return false;
      if (!res.ok || !reply || reply.success !== true || typeof reply.answer !== 'string') {
        const issue = new Error('AI request failed');
        // Server messages are already clean and retryable; a proxy page (no JSON) gets our own.
        issue.userMessage = reply && typeof reply.error === 'string' ? reply.error : ((res.status === 504 || res.status === 524) ? t().timeout : t().error);
        throw issue;
      }
      finalizeAssistantTurn(turn, 'answer', reply.answer, reply);
      const userText = withAttachNote(question, attachments);
      history.push({ role: 'user', content: clip(userText, 2000) }, { role: 'assistant', content: clip(reply.answer, 2000) });
      history = history.slice(-6);
      conversation.push({ role: 'user', content: clip(userText, MAX_CHARS) }, { role: 'assistant', content: clip(reply.answer, MAX_CHARS) });
      conversation = conversation.slice(-20);
      latest.inHistory = true;
      const snapshot = { action: 'history_save', id: chatId, turns: conversation.slice() };
      saveChain = saveChain.then(async () => { const r = await apiCall(snapshot); if (!r.ok) throw new Error(); }).catch(() => { by('.vy-history-note').textContent = t().saveError; });
      return true;
    } catch (err) {
      if (id !== requestId) return false;
      const timedOut = myController.vyReason === 'timeout';
      const message = timedOut ? t().timeout : (err && err.userMessage ? err.userMessage : t().error);
      try { finalizeAssistantTurn(turn, 'error', message); } catch (_) { /* the composer still resets below */ }
      return false;
    } finally {
      clearTimeout(timer);
      if (id === requestId) { controller = null; active = null; setGenerating(false); }
    }
  }
  function regenerate() {
    if (busy() || !latest) return;
    if (latest.inHistory) { history.splice(-2); conversation.splice(-2); }
    ask(latest.question, latest.attachments, { display: false });
  }

  async function submitMessage() {
    if (busy()) { stopGenerating(); return; }
    const typed = input.value.trim();
    if (!typed && !pending.length) return;
    if (uploadWait) { stopGenerating(); return; }
    if (pending.some(p => p.status === 'uploading' || p.status === 'preparing')) {
      // The button turns into Stop while photos finish, so the wait can be cancelled.
      const wait = { cancelled: false }; uploadWait = wait;
      setStatus(t().waitUploads); updateComposerState();
      await Promise.all(pending.map(p => p.promise).filter(Boolean));
      if (uploadWait === wait) uploadWait = null;
      updateComposerState();
      if (wait.cancelled) return;
      setStatus('');
    }
    if (pending.some(p => p.status === 'error')) { setStatus(t().fixUploads, true); updateComposerState(); return; }
    if (!navigator.onLine) { setStatus(t().offline, true); updateComposerState(); return; }
    const attachments = pending.filter(p => p.status === 'ready' && p.id).map(p => ({ id: p.id, name: p.name, preview: p.preview }));
    if (!typed && !attachments.length) { updateComposerState(); return; }
    // Reset the composer first; on touch devices retract the keyboard so the
    // answer gets the whole screen.
    pending = []; strip.replaceChildren(); setStatus('');
    input.value = ''; clearDraft(); resizeTextarea(); updatePlaceholder();
    if (isTouch()) input.blur();
    await ask(typed, attachments);
  }

  /* ---------- Chat lifecycle ---------- */
  function resetStream() {
    streamInner.querySelectorAll(':scope > :not(#vy-scroll-anchor)').forEach(n => n.remove());
    streamInner.insertBefore(welcomeNode(), anchor);
    shell.classList.remove('is-started'); updateCaption();
    latest = null; isUserScrolledUp = false; jumpBtn.hidden = true; stream.scrollTop = 0;
  }
  function clearChat() {
    if (controller) { const c = controller; c.vyReason = 'reset'; requestId++; controller = null; active = null; c.abort(); }
    setGenerating(false); clearDraft();
    pending.forEach(p => p.xhr && p.xhr.abort()); pending = []; strip.replaceChildren(); setStatus('');
    conversation = []; history = []; chatId = newChatId();
    closeSheet(false); closeLightbox();
    resetStream(); input.value = ''; resizeTextarea(); updatePlaceholder(); updateComposerState();
    if (!isTouch()) input.focus({ preventScroll: true });
  }
  function loadConversation(c) {
    if (controller) { const ctl = controller; ctl.vyReason = 'reset'; requestId++; controller = null; active = null; ctl.abort(); setGenerating(false); }
    history = []; conversation = c.turns.slice(); chatId = c.id;
    streamInner.querySelectorAll(':scope > :not(#vy-scroll-anchor)').forEach(n => n.remove());
    latest = null;
    let previous = null;
    c.turns.forEach(turn => {
      if (turn.role === 'user') previous = { el: appendUserTurn(turn.content, []), question: turn.content.replace(ATTACH_MARK, '') };
      else {
        const a = appendAssistantPlaceholder([]);
        latest = { user: previous ? previous.el : a, assistant: a, question: previous ? previous.question : '', attachments: [], inHistory: true };
        finalizeAssistantTurn(a, 'answer', turn.content);
        a.querySelectorAll('.vy-reveal').forEach(x => x.classList.remove('vy-reveal'));
      }
      history.push({ role: turn.role, content: clip(turn.content, 2000) });
    });
    history = history.slice(-6);
    if (!c.turns.length) resetStream();
    dropOlderRegenerate();
    closeSheet(false);
    stream.scrollTop = stream.scrollHeight; onStreamScroll();
  }

  /* ---------- Settings sheet ---------- */
  function renderCropOptions() {
    const w = t();
    cropOptions.replaceChildren();
    const names = [''].concat(crops || []);
    if (crop && !names.some(n => n.toLowerCase() === crop.toLowerCase())) names.push(crop);
    names.forEach(name => {
      const b = el('button', 'vy-choice', name || w.cropNone); b.type = 'button'; b.dataset.crop = name;
      b.setAttribute('aria-pressed', String(name.toLowerCase() === crop.toLowerCase()));
      b.addEventListener('click', () => setCrop(name));
      cropOptions.appendChild(b);
    });
  }
  function setCrop(name) {
    crop = (name || '').replace(/\s+/g, ' ').trim().slice(0, 60);
    savePrefs(); updatePill(); renderCropOptions();
  }
  async function loadCrops() {
    if (crops !== null) return;
    crops = [];
    try {
      const res = await apiCall({ action: 'crop_options' }); const data = await res.json();
      if (res.ok && data && data.success && Array.isArray(data.crops)) crops = data.crops.filter(c => typeof c === 'string' && c.length <= 60).slice(0, 12);
    } catch (_) { crops = []; }
    renderCropOptions();
  }
  async function loadHistory() {
    historyList.replaceChildren();
    try {
      const res = await apiCall({ action: 'history_list' }); const data = await res.json();
      if (!res.ok || !data.success || !Array.isArray(data.conversations)) throw new Error();
      if (!data.conversations.length) { historyList.appendChild(el('p', 'vy-sheet-empty', t().emptyHistory)); return; }
      data.conversations.slice().reverse().forEach(c => {
        if (!c || !Array.isArray(c.turns)) return;
        const first = c.turns.find(x => x.role === 'user');
        const label = first ? (first.content.replace(ATTACH_MARK, '').trim() || first.content.replace(/^\[Attached: |\]$/g, '')) : t().newChat;
        const row = el('div', 'vy-history-row');
        const open = el('button', 'vy-history-item', label.slice(0, 80)); open.type = 'button';
        if (c.id === chatId) open.setAttribute('aria-current', 'true');
        open.addEventListener('click', () => loadConversation(c));
        const remove = el('button', 'vy-chat-icon-btn vy-history-delete'); remove.type = 'button'; remove.innerHTML = svg('trash', 16);
        remove.setAttribute('aria-label', `${t().deleteChat}: ${label.slice(0, 40)}`);
        remove.addEventListener('click', async () => {
          try {
            await saveChain; const r = await apiCall({ action: 'history_delete', id: c.id }); const d = await r.json();
            if (!r.ok || !d.success) throw new Error();
            row.remove(); if (!historyList.childElementCount) historyList.appendChild(el('p', 'vy-sheet-empty', t().emptyHistory));
          } catch (_) { setStatus(t().error, true); }
        });
        row.append(open, remove); historyList.appendChild(row);
      });
    } catch (_) { historyList.appendChild(el('p', 'vy-sheet-empty', t().historyError)); }
  }
  function openSheet() {
    sheetReturn = document.activeElement;
    sheetLayer.hidden = false; pill.setAttribute('aria-expanded', 'true');
    loadCrops(); loadHistory();
    sheet.querySelector('.vy-sheet-close').focus({ preventScroll: true });
  }
  function closeSheet(restoreFocus = true) {
    if (sheetLayer.hidden) return;
    sheetLayer.hidden = true; pill.setAttribute('aria-expanded', 'false');
    if (restoreFocus && sheetReturn && sheetReturn.isConnected) sheetReturn.focus({ preventScroll: true });
  }

  /* ---------- Events ---------- */
  pill.addEventListener('click', () => { if (sheetLayer.hidden) openSheet(); else closeSheet(); });
  by('.vy-sheet-close').addEventListener('click', () => closeSheet());
  by('.vy-sheet-backdrop').addEventListener('click', () => closeSheet());
  by('.vy-crop-form').addEventListener('submit', e => { e.preventDefault(); if (cropInput.value.trim()) { setCrop(cropInput.value); cropInput.value = ''; } });
  shell.querySelectorAll('[data-lang]').forEach(b => b.addEventListener('click', () => { language = b.dataset.lang; translate(); }));
  shell.querySelectorAll('[data-mode]').forEach(b => b.addEventListener('click', () => { mode = b.dataset.mode === 'agri-pro' ? 'agri-pro' : 'general'; savePrefs(); translate(); }));
  by('.vy-chat-new').addEventListener('click', clearChat);
  lightbox.querySelector('.vy-lightbox-close').addEventListener('click', closeLightbox);
  lightbox.addEventListener('click', e => { if (e.target === lightbox) closeLightbox(); });

  streamInner.addEventListener('click', e => {
    const chip = e.target.closest('.vy-prompt-chip');
    if (!chip) return;
    if (chip.dataset.action === 'photo') { openPicker(); return; }
    if (busy()) return;
    input.value = chip.dataset.prompt || chip.textContent.trim();
    resizeTextarea(); updateComposerState();
    submitMessage();
  });

  attachBtn.addEventListener('click', openPicker);
  fileInput.addEventListener('change', () => { if (fileInput.files && fileInput.files.length) addFiles(fileInput.files); fileInput.value = ''; });

  try { const saved = localStorage.getItem(draftKey); if (saved) input.value = saved.slice(0, MAX_CHARS); } catch (_) {}
  input.addEventListener('input', () => { saveDraft(); resizeTextarea(); updateComposerState(); });
  // Desktop / hardware keyboards: Enter sends, Shift+Enter adds a line.
  // Touch keyboards: Enter always adds a line; the Send button submits.
  input.addEventListener('keydown', e => {
    if (e.key !== 'Enter' || e.shiftKey || e.isComposing || isTouch()) return;
    e.preventDefault();
    if (!busy() && !sendBtn.disabled) submitMessage();
  });
  input.addEventListener('paste', e => {
    const items = [...(e.clipboardData?.items || [])];
    const images = items.filter(i => i.kind === 'file' && (i.type || '').startsWith('image/')).map(i => i.getAsFile()).filter(Boolean);
    const files = images.length ? images : [...(e.clipboardData?.files || [])].filter(f => (f.type || '').startsWith('image/'));
    if (files.length) { e.preventDefault(); addFiles(files); }
  });
  form.addEventListener('submit', e => { e.preventDefault(); submitMessage(); });

  // Drag and drop photos anywhere on the chat surface.
  let dragDepth = 0;
  const hasFiles = e => [...(e.dataTransfer?.types || [])].includes('Files');
  shell.addEventListener('dragenter', e => { if (!hasFiles(e)) return; e.preventDefault(); dragDepth++; drop.hidden = false; });
  shell.addEventListener('dragover', e => { if (hasFiles(e)) e.preventDefault(); });
  shell.addEventListener('dragleave', () => { dragDepth = Math.max(0, dragDepth - 1); if (!dragDepth) drop.hidden = true; });
  shell.addEventListener('drop', e => { if (!hasFiles(e)) return; e.preventDefault(); dragDepth = 0; drop.hidden = true; addFiles(e.dataTransfer.files); });

  // Escape closes the innermost layer first: photo, settings, running answer.
  shell.addEventListener('keydown', e => {
    if (e.key !== 'Escape') return;
    if (!lightbox.hidden) { e.preventDefault(); e.stopPropagation(); closeLightbox(); }
    else if (!sheetLayer.hidden) { e.preventDefault(); e.stopPropagation(); closeSheet(); }
    else if (busy()) { e.preventDefault(); e.stopPropagation(); stopGenerating(); }
  });

  // Keep the "Latest" pill 12px above the composer, whatever its height.
  if (window.ResizeObserver) new ResizeObserver(() => { shell.style.setProperty('--vy-dock-h', dock.offsetHeight + 'px'); sizeLatestTurn(); }).observe(dock);

  /* ---------- Keyboard-safe viewport ---------- */
  const viewport = window.visualViewport;
  function syncViewport(target, scrollForKeyboard, previous) {
    if (!viewport || window.innerWidth >= 768) { ['--vy-vv-height', '--vy-vv-width', '--vy-vv-top', '--vy-vv-left'].forEach(p => target.style.removeProperty(p)); return previous; }
    const height = viewport.height;
    target.style.setProperty('--vy-vv-height', height + 'px'); target.style.setProperty('--vy-vv-width', viewport.width + 'px');
    target.style.setProperty('--vy-vv-top', viewport.offsetTop + 'px'); target.style.setProperty('--vy-vv-left', viewport.offsetLeft + 'px');
    // Keyboard opened while typing: keep the newest content visible unless
    // the member scrolled up to read something earlier.
    if (scrollForKeyboard && height < previous && shell.contains(document.activeElement) && document.activeElement.matches('textarea,input') && !isUserScrolledUp) {
      stream.scrollTop = stream.scrollHeight; onStreamScroll();
    }
    sizeLatestTurn();
    return height;
  }

  /* ---------- Mounting ---------- */
  resetStream();
  if (page) {
    page.appendChild(shell);
    document.documentElement.classList.add('vy-chat-viewport');
    document.body.classList.add('vy-chat-viewport');
    let previous = viewport ? viewport.height : 0;
    const sync = (kb = false) => { previous = syncViewport(shell, kb, previous); };
    if (viewport) { viewport.addEventListener('resize', () => sync(true)); viewport.addEventListener('scroll', () => sync()); }
    window.addEventListener('resize', () => sync()); sync();
  } else {
    launcher = document.createElement('button'); launcher.type = 'button'; launcher.className = 'vayuma-ai-fab';
    launcher.setAttribute('aria-expanded', 'false'); launcher.setAttribute('aria-controls', 'vy-chat-shell');
    launcher.innerHTML = '<img src="assets/images/brand/app-icon-192.png" alt=""><span class="vy-fab-tip">VAYUMA TRIX AI</span>';
    overlay = document.createElement('div'); overlay.className = 'vy-chat-overlay'; overlay.hidden = true; overlay.innerHTML = '<div class="vy-chat-backdrop"></div>';
    shell.setAttribute('role','dialog'); shell.setAttribute('aria-modal', 'true'); shell.setAttribute('tabindex', '-1');
    overlay.appendChild(shell); document.body.append(launcher, overlay);
    let previous = viewport ? viewport.height : 0;
    const sync = (kb = false) => { if (!overlay.hidden) previous = syncViewport(overlay, kb, previous); };
    if (viewport) { viewport.addEventListener('resize', () => sync(true)); viewport.addEventListener('scroll', () => sync()); }
    window.addEventListener('resize', () => sync());
    const close = () => {
      closeSheet(false); closeLightbox();
      overlay.hidden = true; document.body.classList.remove('vy-chat-open'); launcher.setAttribute('aria-expanded', 'false');
      if (lastFocus) lastFocus.focus({ preventScroll: true });
    };
    launcher.addEventListener('click', () => {
      lastFocus = document.activeElement; overlay.hidden = false; document.body.classList.add('vy-chat-open'); launcher.setAttribute('aria-expanded', 'true');
      if (viewport) previous = viewport.height;
      sync();
      // Touch: focus the dialog itself (announced, no keyboard pop-up, no ring on a control).
      if (!isTouch()) input.focus({ preventScroll: true }); else shell.focus({ preventScroll: true });
    });
    by('.vy-chat-close').addEventListener('click', close);
    overlay.querySelector('.vy-chat-backdrop').addEventListener('click', close);
    overlay.addEventListener('keydown', e => {
      if (e.key === 'Escape' && !e.defaultPrevented) { e.preventDefault(); close(); }
      else if (e.key === 'Tab') {
        const scope = !lightbox.hidden ? lightbox : !sheetLayer.hidden ? sheet : shell;
        const focus = [...scope.querySelectorAll('button:not([disabled]),textarea,input:not([hidden]):not([type="file"]),select,a[href],[tabindex="0"]')].filter(x => x.getClientRects().length);
        if (!focus.length) return; const first = focus[0], last = focus[focus.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); } else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
      }
    });
  }
  translate();
  resizeTextarea();
  updateComposerState();
})();
