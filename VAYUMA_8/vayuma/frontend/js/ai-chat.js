/* VAYUMA TRIX AI — shared full-page and drawer chat.
 *
 * - Never renders provider or user text as HTML (DOM text nodes only).
 * - Attachments: photos go to the multimodal chat model; documents (PDF,
 *   Word, TXT, CSV, Markdown) are read server-side. Photos are shrunk in the
 *   browser first so uploads stay light on 3G.
 * - Controls: stop a running answer, edit and resend, retry, regenerate
 *   (with the same attachments), copy, feedback, mode, EN / SW / Sheng.
 * - Voice / read-aloud was removed by product decision.
 */
(() => {
  'use strict';

  const MAX_FILES = 4;
  const MAX_FILE_BYTES = 8 * 1024 * 1024;
  const MAX_CHARS = 8000;
  const IMAGE_EDGE = 1600;
  const REQUEST_TIMEOUT_MS = 120000;
  const DOC_EXT = ['pdf', 'docx', 'txt', 'csv', 'md'];
  const ATTACH_MARK = /\n\n\[Attached: ([^\]\n]{1,400})\]$/;

  const words = {
    en: {
      title: 'VAYUMA TRIX AI', subtitle: 'Photos and documents supported',
      welcomeTitle: 'How can I help today?',
      welcome: 'Hello! Ask me about farming, business, everyday questions or using VAYUMA.',
      capAsk: 'Ask anything', capPhoto: 'Send crop or animal photos', capDoc: 'Share PDFs, Word and spreadsheets',
      prompts: ['Crop advice', 'Soil health', 'Pest & disease', 'Business ideas', 'Help with VAYUMA', 'General questions'],
      placeholder: 'Ask VAYUMA anything…', placeholderFiles: 'Ask about these files…',
      send: 'Send', stop: 'Stop answer', clear: 'Clear chat', close: 'Close chat', back: 'Back to dashboard', open: 'Open VAYUMA TRIX AI',
      lang: 'Language', mode: 'Mode', modeGeneral: 'General', modeAgri: 'Agri-Pro',
      caption: 'Questions, attached files and your account category go to an external AI service. Chats are saved for this session. Verify important advice.',
      thinking: 'Thinking…', looking: 'Looking at your photos…', reading: 'Reading your documents…', slow: 'Still working — files can take a little longer.',
      error: 'Unable to get a response. Please try again.', timeout: 'That took too long. Please try again.',
      offline: 'You appear to be offline. Your question and files are kept — send them when you are back online.',
      bottom: 'Latest', copy: 'Copy', copied: 'Copied', copyError: 'Copy failed', edit: 'Edit and resend', retry: 'Try again', regenerate: 'Regenerate',
      up: 'Helpful', down: 'Not helpful', feedbackError: 'Feedback could not be saved.', refine: 'Modify response',
      refineOptions: ['Make it shorter', 'Explain in simple terms', 'Translate to Kiswahili', 'Give a step-by-step action plan'],
      stopped: 'Answer stopped.',
      history: 'Chat history', closeHistory: 'Close history', newChat: 'New chat', emptyHistory: 'No saved conversations in this session.',
      sessionNotice: 'Chats are saved for this sign-in session only.', saveError: 'Chat could not be saved in this session.', deleteChat: 'Delete saved chat',
      attach: 'Attach files', takePhoto: 'Take a photo', choosePhotos: 'Photos', chooseFiles: 'Documents',
      fileTypes: 'PDF, Word, TXT, CSV', remove: 'Remove', retryUpload: 'Retry upload', uploading: 'Uploading', preparing: 'Preparing',
      ready: 'Ready', failed: 'Failed', dropHint: 'Drop files to attach',
      tooMany: 'You can attach up to 4 files per message.', tooLarge: 'is larger than 8 MB.', badType: 'is not a supported file. Use photos, PDF, Word, TXT or CSV.',
      waitUploads: 'Finishing uploads…', fixUploads: 'Remove or retry the files that failed to upload.', uploadError: 'Upload failed. Please try again.',
      defaultFileQuestion: 'Please look at the attached file(s), tell me what you see and what I should do.',
      visionUnavailable: 'Your photo could not be analysed on this server, so this answer is based on your text only. Describe what you see for better advice.',
      filesMissing: 'Some attached files were no longer available and were skipped.',
      chars: 'characters', yourFiles: 'Attached files'
    },
    sw: {
      title: 'VAYUMA TRIX AI', subtitle: 'Picha na hati zinakubalika',
      welcomeTitle: 'Nikusaidie nini leo?',
      welcome: 'Habari! Uliza kuhusu kilimo, biashara, maswali ya kila siku au kutumia VAYUMA.',
      capAsk: 'Uliza chochote', capPhoto: 'Tuma picha za mazao au mifugo', capDoc: 'Shiriki PDF, Word na jedwali',
      prompts: ['Ushauri wa mazao', 'Afya ya udongo', 'Wadudu na magonjwa', 'Mawazo ya biashara', 'Msaada wa VAYUMA', 'Maswali ya jumla'],
      placeholder: 'Uliza swali…', placeholderFiles: 'Uliza kuhusu faili hizi…',
      send: 'Tuma', stop: 'Simamisha jibu', clear: 'Futa mazungumzo', close: 'Funga mazungumzo', back: 'Rudi kwenye dashibodi', open: 'Fungua VAYUMA TRIX AI',
      lang: 'Lugha', mode: 'Aina', modeGeneral: 'Jumla', modeAgri: 'Agri-Pro',
      caption: 'Maswali, faili ulizoambatisha na aina ya akaunti hutumwa kwa huduma ya AI ya nje. Mazungumzo huhifadhiwa katika kipindi hiki. Thibitisha ushauri muhimu.',
      thinking: 'Inafikiri…', looking: 'Inaangalia picha zako…', reading: 'Inasoma hati zako…', slow: 'Bado inaendelea — faili huchukua muda kidogo zaidi.',
      error: 'Jibu halijapatikana. Tafadhali jaribu tena.', timeout: 'Imechukua muda mrefu mno. Tafadhali jaribu tena.',
      offline: 'Hauna mtandao kwa sasa. Swali na faili zako zimehifadhiwa — zitume ukirudi mtandaoni.',
      bottom: 'Mpya zaidi', copy: 'Nakili', copied: 'Imenakiliwa', copyError: 'Kunakili kumeshindikana', edit: 'Hariri na utume tena', retry: 'Jaribu tena', regenerate: 'Jibu tena',
      up: 'Imesaidia', down: 'Haijasaidia', feedbackError: 'Maoni hayakuhifadhiwa.', refine: 'Badili jibu',
      refineOptions: ['Fupisha jibu', 'Eleza kwa lugha rahisi', 'Tafsiri kwa Kiswahili', 'Toa hatua za kufuata'],
      stopped: 'Jibu limesimamishwa.',
      history: 'Historia ya mazungumzo', closeHistory: 'Funga historia', newChat: 'Mazungumzo mapya', emptyHistory: 'Hakuna mazungumzo yaliyohifadhiwa katika kipindi hiki.',
      sessionNotice: 'Mazungumzo huhifadhiwa katika kipindi hiki cha kuingia pekee.', saveError: 'Mazungumzo hayajahifadhiwa katika kipindi hiki.', deleteChat: 'Futa mazungumzo yaliyohifadhiwa',
      attach: 'Ambatisha faili', takePhoto: 'Piga picha', choosePhotos: 'Picha', chooseFiles: 'Hati',
      fileTypes: 'PDF, Word, TXT, CSV', remove: 'Ondoa', retryUpload: 'Pakia tena', uploading: 'Inapakia', preparing: 'Inaandaa',
      ready: 'Tayari', failed: 'Imeshindikana', dropHint: 'Achia faili hapa kuambatisha',
      tooMany: 'Unaweza kuambatisha hadi faili 4 kwa ujumbe mmoja.', tooLarge: 'ni kubwa kuliko MB 8.', badType: 'si faili inayokubalika. Tumia picha, PDF, Word, TXT au CSV.',
      waitUploads: 'Inamaliza kupakia…', fixUploads: 'Ondoa au pakia tena faili zilizoshindikana.', uploadError: 'Kupakia kumeshindikana. Tafadhali jaribu tena.',
      defaultFileQuestion: 'Tafadhali angalia faili nilizoambatisha, nieleze unachoona na nifanye nini.',
      visionUnavailable: 'Picha yako haikuweza kuchambuliwa kwenye seva hii, hivyo jibu hili linategemea maandishi yako tu. Eleza unachoona kwa ushauri bora.',
      filesMissing: 'Baadhi ya faili hazikupatikana tena na zimerukwa.',
      chars: 'herufi', yourFiles: 'Faili zilizoambatishwa'
    },
    sheng: {
      title: 'VAYUMA TRIX AI', subtitle: 'Picha na docs ziko sawa',
      welcomeTitle: 'Nikusaidie aje leo?',
      welcome: 'Niaje! Niulize kuhusu shamba, biashara, maswali ya kawaida ama kutumia VAYUMA.',
      capAsk: 'Uliza chochote', capPhoto: 'Tuma picha za crops ama mifugo', capDoc: 'Share PDF, Word na spreadsheets',
      prompts: ['Advice ya crops', 'Udongo iko aje', 'Wadudu na magonjwa', 'Ideas za biashara', 'Help na VAYUMA', 'Maswali zingine'],
      placeholder: 'Uliza VAYUMA chochote…', placeholderFiles: 'Uliza kuhusu hizi files…',
      send: 'Tuma', stop: 'Stop jibu', clear: 'Futa chat', close: 'Funga chat', back: 'Rudi dashboard', open: 'Fungua VAYUMA TRIX AI',
      lang: 'Lugha', mode: 'Mode', modeGeneral: 'Kawaida', modeAgri: 'Agri-Pro',
      caption: 'Maswali, files na category ya account yako hutumwa kwa AI service ya nje. Chats zinasaviwa kwa session hii. Confirm advice muhimu.',
      thinking: 'Inafikiria…', looking: 'Inacheki picha zako…', reading: 'Inasoma docs zako…', slow: 'Bado iko kazi — files huchukua time kidogo.',
      error: 'Jibu haijapatikana. Jaribu tena.', timeout: 'Imechukua time mingi sana. Jaribu tena.',
      offline: 'Uko offline saa hii. Swali na files zako ziko safe — tuma ukirudi online.',
      bottom: 'Mpya', copy: 'Copy', copied: 'Imecopy', copyError: 'Copy imefail', edit: 'Edit na utume tena', retry: 'Jaribu tena', regenerate: 'Jibu upya',
      up: 'Imesaidia', down: 'Haijasaidia', feedbackError: 'Feedback haikusaviwa.', refine: 'Badilisha jibu',
      refineOptions: ['Fupisha', 'Eleza simple', 'Tafsiri kwa Kiswahili', 'Nipe steps za kufuata'],
      stopped: 'Jibu limestopiwa.',
      history: 'History ya chat', closeHistory: 'Funga history', newChat: 'Chat mpya', emptyHistory: 'Hakuna chats zimesaviwa kwa session hii.',
      sessionNotice: 'Chats zinasaviwa kwa session hii pekee.', saveError: 'Chat haikusaviwa kwa session hii.', deleteChat: 'Futa chat',
      attach: 'Attach files', takePhoto: 'Piga picha', choosePhotos: 'Picha', chooseFiles: 'Docs',
      fileTypes: 'PDF, Word, TXT, CSV', remove: 'Toa', retryUpload: 'Upload tena', uploading: 'Ina-upload', preparing: 'Inapanga',
      ready: 'Iko tayari', failed: 'Imefail', dropHint: 'Wachilia files hapa',
      tooMany: 'Unaweza attach files 4 pekee kwa message moja.', tooLarge: 'ni kubwa kuliko MB 8.', badType: 'haiwezi. Tumia picha, PDF, Word, TXT ama CSV.',
      waitUploads: 'Inamaliza ku-upload…', fixUploads: 'Toa ama upload tena files zimefail.', uploadError: 'Upload imefail. Jaribu tena.',
      defaultFileQuestion: 'Tafadhali cheki files nimeattach, niambie unaona nini na nifanye aje.',
      visionUnavailable: 'Picha yako haikuweza kucheckiwa kwa server hii, so jibu hii ni ya text yako pekee. Eleza unaona nini upate advice poa.',
      filesMissing: 'Files zingine hazikupatikana na zimerukwa.',
      chars: 'herufi', yourFiles: 'Files ulizoattach'
    }
  };

  const paths = {
    menu: '<path d="M4 7h16M4 12h16M4 17h10"/>',
    compose: '<path d="M11 4H6a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-5"/><path d="M18.4 2.6a2 2 0 0 1 2.9 2.9L12 14.8l-4 1 1-4z"/>',
    close: '<path d="M6 6l12 12M18 6 6 18"/>',
    trash: '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 12a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2l1-12M9 7V4h6v3"/>',
    clip: '<path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/>',
    camera: '<path d="M3 8a2 2 0 0 1 2-2h2l2-2h6l2 2h2a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><circle cx="12" cy="13" r="4"/>',
    image: '<rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="9" cy="9" r="2"/><path d="M21 15l-5-5L5 21"/>',
    file: '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M9 13h6M9 17h4"/>',
    send: '<path d="M12 19V5M5 12l7-7 7 7"/>',
    stop: '<rect x="7" y="7" width="10" height="10" rx="2" fill="currentColor" stroke="none"/>',
    copy: '<rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15V5a2 2 0 0 1 2-2h10"/>',
    check: '<path d="M5 12l5 5L20 7"/>',
    edit: '<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="M14 6l4 4"/>',
    retry: '<path d="M20 11a8 8 0 1 0-2.3 5.7"/><path d="M20 4v7h-7"/>',
    up: '<path d="M14 9V5a3 3 0 0 0-3-3l-4 9v11h11.28a2 2 0 0 0 2-1.7l1.38-9a2 2 0 0 0-2-2.3zM7 22H4a2 2 0 0 1-2-2v-7a2 2 0 0 1 2-2h3"/>',
    down: '<path d="M10 15v4a3 3 0 0 0 3 3l4-9V2H5.72a2 2 0 0 0-2 1.7l-1.38 9a2 2 0 0 0 2 2.3zm7-13h2.67A2.31 2.31 0 0 1 22 4v7a2.31 2.31 0 0 1-2.33 2H17"/>',
    sparkle: '<path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9z"/><path d="M19 15l.9 2.1L22 18l-2.1.9L19 21l-.9-2.1L16 18l2.1-.9z"/>',
    arrowDown: '<path d="M12 5v14M5 12l7 7 7-7"/>',
    alert: '<circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16h.01"/>',
    chat: '<path d="M4 5h16v11H9l-5 4z"/>',
    leaf: '<path d="M5 19c0-8 5-13 14-14 0 9-5 14-13 14z"/><path d="M5 19l8-8"/>'
  };
  const svg = (name, size = 18) => `<svg class="vai-ico" viewBox="0 0 24 24" width="${size}" height="${size}" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">${paths[name]}</svg>`;

  const csrf = document.querySelector('meta[name="vayuma-ai-csrf"]')?.content;
  if (!csrf) return;
  const page = document.querySelector('[data-ai-page]');
  const uiLang = (document.querySelector('meta[name="vayuma-ui-lang"]')?.content || document.documentElement.lang || 'en').toLowerCase();
  let language = uiLang === 'sheng' ? 'sheng' : (uiLang.startsWith('sw') ? 'sw' : 'en');
  const t = () => words[language];

  const root = document.createElement('div');
  root.className = page ? 'vayuma-chat vayuma-chat--page' : 'vayuma-chat vayuma-chat--drawer';
  const closeControl = page
    ? `<a class="vai-icon-btn vai-close-page" href="${(document.body.dataset.dashboard || 'role.php').replace(/"/g, '')}" data-aria="back">${svg('close', 20)}</a>`
    : `<button type="button" class="vai-icon-btn vai-close" data-aria="close">${svg('close', 20)}</button>`;
  root.innerHTML = `
  <header class="vai-head">
    <button type="button" class="vai-icon-btn vai-history-toggle" data-aria="history" aria-expanded="false">${svg('menu', 20)}</button>
    <div class="vai-head-title"><span class="vai-head-mark" aria-hidden="true">${svg('leaf', 16)}</span><span class="vai-head-text"><strong data-text="title"></strong><small data-text="subtitle"></small></span></div>
    <div class="vai-actions">
      <button type="button" class="vai-icon-btn vai-new" data-aria="newChat">${svg('compose', 19)}</button>
      ${closeControl}
    </div>
  </header>
  <div class="vai-toolbar">
    <label class="vai-mode-wrap"><span class="vai-sr" data-text="mode"></span><select id="vayuma-ai-mode" class="vai-mode" data-aria="mode"><option value="general" data-text="modeGeneral"></option><option value="agri-pro" data-text="modeAgri"></option></select></label>
    <div class="vai-lang" role="group" data-aria="lang"><button type="button" data-lang="en">EN</button><button type="button" data-lang="sw">SW</button><button type="button" data-lang="sheng">SH</button></div>
    <button type="button" class="vai-icon-btn vai-icon-btn--sm vai-clear" data-aria="clear">${svg('trash', 17)}</button>
  </div>
  <aside class="vai-history" hidden>
    <div class="vai-history-head"><strong data-text="history"></strong><button type="button" class="vai-icon-btn vai-history-close" data-aria="closeHistory">${svg('close', 18)}</button></div>
    <button type="button" class="vai-history-new">${svg('compose', 16)}<span data-text="newChat"></span></button>
    <p class="vai-history-note" data-text="sessionNotice"></p>
    <div class="vai-history-list"></div>
  </aside>
  <div class="vai-main">
    <div class="vai-messages" role="log" aria-live="polite" aria-relevant="additions"></div>
    <button type="button" class="vai-bottom" hidden>${svg('arrowDown', 15)}<span data-text="bottom"></span></button>
  </div>
  <div class="vai-compose">
    <div class="vai-typing" hidden role="status"><span class="vai-dots" aria-hidden="true"><i></i><i></i><i></i></span><b class="vai-typing-label"></b></div>
    <div class="vai-prompts"></div>
    <form class="vai-form" novalidate>
      <div class="vai-tray" hidden></div>
      <div class="vai-row">
        <div class="vai-attach-wrap">
          <button type="button" class="vai-icon-btn vai-attach" data-aria="attach" aria-haspopup="menu" aria-expanded="false">${svg('clip', 19)}</button>
          <div class="vai-attach-menu" role="menu" hidden>
            <button type="button" role="menuitem" data-pick="camera">${svg('camera')}<span data-text="takePhoto"></span></button>
            <button type="button" role="menuitem" data-pick="photos">${svg('image')}<span data-text="choosePhotos"></span></button>
            <button type="button" role="menuitem" data-pick="files">${svg('file')}<span><span data-text="chooseFiles"></span><small data-text="fileTypes"></small></span></button>
          </div>
        </div>
        <label class="vai-sr" for="vayuma-ai-question" data-text="placeholder"></label>
        <textarea id="vayuma-ai-question" name="question" rows="1" maxlength="8000" enterkeyhint="send"></textarea>
        <button type="submit" class="vai-send" data-aria="send">${svg('send', 19)}${svg('stop', 19)}</button>
      </div>
      <input type="file" class="vai-file" data-input="camera" accept="image/*" capture="environment" hidden>
      <input type="file" class="vai-file" data-input="photos" accept="image/jpeg,image/png,image/webp,image/*" multiple hidden>
      <input type="file" class="vai-file" data-input="files" accept=".pdf,.docx,.txt,.csv,.md,application/pdf,text/plain,text/csv,text/markdown,application/vnd.openxmlformats-officedocument.wordprocessingml.document" multiple hidden>
    </form>
    <div class="vai-compose-meta"><p class="vai-attach-status" role="status" aria-live="polite"></p><span class="vai-count" hidden></span></div>
    <p class="vai-caption" data-text="caption"></p>
  </div>
  <div class="vai-drop" hidden aria-hidden="true">${svg('clip', 28)}<span data-text="dropHint"></span></div>`;

  const by = s => root.querySelector(s);
  const messages = by('.vai-messages'), prompts = by('.vai-prompts'), text = by('textarea'), form = by('.vai-form');
  const typing = by('.vai-typing'), typingLabel = by('.vai-typing-label'), send = by('.vai-send'), bottom = by('.vai-bottom');
  const tray = by('.vai-tray'), attachBtn = by('.vai-attach'), attachMenu = by('.vai-attach-menu'), status = by('.vai-attach-status');
  const counter = by('.vai-count'), historyPanel = by('.vai-history'), drop = by('.vai-drop');

  let controller = null, requestId = 0, slowTimer = 0, launcher = null, overlay = null, lastFocus = null;
  let history = [], conversation = [], chatId = newChatId(), saveChain = Promise.resolve();
  let pending = []; // composer attachments: {key,file,name,kind,size,status,id,error,preview,progress,promise,xhr}
  let fileKey = 0;

  function newChatId() { const b = new Uint8Array(16); window.crypto.getRandomValues(b); return [...b].map(n => n.toString(16).padStart(2, '0')).join(''); }
  function apiCall(data) { return fetch('ai_chat_api.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify(data) }); }
  function el(tag, cls, txt) { const e = document.createElement(tag); if (cls) e.className = cls; if (txt != null) e.textContent = txt; return e; }
  function iconButton(cls, icon, label) { const b = el('button', cls); b.type = 'button'; b.innerHTML = svg(icon, 16); b.setAttribute('aria-label', label); b.title = label; return b; }
  function formatBytes(n) { return n >= 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB'; }
  function fileExt(name) { const m = /\.([a-z0-9]+)$/i.exec(name || ''); return m ? m[1].toLowerCase() : ''; }
  function clip(s, n) { return Array.from(s).slice(0, n).join(''); }
  function setStatus(msg, isError = false) { status.textContent = msg || ''; status.classList.toggle('is-error', !!(msg && isError)); }

  /* ---------- Language ---------- */
  function translate() {
    const w = t();
    root.querySelectorAll('[data-text]').forEach(e => { e.textContent = w[e.dataset.text] || ''; });
    root.querySelectorAll('[data-aria]').forEach(e => { const v = w[e.dataset.aria] || ''; e.setAttribute('aria-label', v); e.title = v; });
    root.querySelectorAll('[data-lang]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.lang === language)));
    updatePlaceholder();
    if (launcher) { launcher.setAttribute('aria-label', w.open); launcher.querySelector('.vai-tooltip').textContent = w.title; }
    if (root.getAttribute('role') === 'dialog') root.setAttribute('aria-label', w.title);
    prompts.replaceChildren();
    w.prompts.slice(0, 6).forEach(label => { const b = el('button', '', label); b.type = 'button'; b.addEventListener('click', () => { text.value = label; resize(); text.focus(); }); prompts.appendChild(b); });
    pending.forEach(renderChip);
    updateSend();
  }
  function updatePlaceholder() { text.placeholder = pending.length ? t().placeholderFiles : t().placeholder; }

  /* ---------- Welcome ---------- */
  function welcomeNode() {
    const box = el('div', 'vai-welcome');
    const head = el('strong', 'vai-welcome-title'); head.dataset.text = 'welcomeTitle';
    const p = el('p'); p.dataset.text = 'welcome';
    const caps = el('ul', 'vai-caps');
    [['chat', 'capAsk'], ['camera', 'capPhoto'], ['file', 'capDoc']].forEach(([icon, key]) => { const li = el('li'); li.innerHTML = svg(icon, 16); const s = el('span'); s.dataset.text = key; li.appendChild(s); caps.appendChild(li); });
    box.append(head, p, caps);
    return box;
  }

  /* ---------- Composer ---------- */
  function resize() { text.style.height = 'auto'; text.style.height = Math.min(text.scrollHeight, 132) + 'px'; updateCount(); updateSend(); }
  function updateCount() { const n = text.value.length; counter.hidden = n < MAX_CHARS - 1000; counter.textContent = n.toLocaleString() + ' / ' + MAX_CHARS.toLocaleString(); counter.classList.toggle('is-limit', n >= MAX_CHARS); }
  function busy() { return controller !== null; }
  function updateSend() {
    const hasContent = text.value.trim() !== '' || pending.some(p => p.status !== 'error');
    send.classList.toggle('is-stop', busy());
    const label = busy() ? t().stop : t().send;
    send.setAttribute('aria-label', label); send.title = label;
    send.disabled = !busy() && !hasContent;
  }
  /* Drafts stay on this device only (localStorage) and are restored into the
     box on the next visit. Never auto-submitted: the member always presses Send. */
  const draftKey = 'vayuma-ai-composer-draft';
  function saveDraft() { try { if (text.value) localStorage.setItem(draftKey, text.value.slice(0, MAX_CHARS)); else localStorage.removeItem(draftKey); } catch (_) {} }
  function clearDraft() { try { localStorage.removeItem(draftKey); } catch (_) {} }

  /* ---------- Attachments ---------- */
  function kindOf(file) {
    if ((file.type || '').startsWith('image/')) return 'image';
    if (DOC_EXT.includes(fileExt(file.name))) return 'document';
    return null;
  }
  function addFiles(list) {
    const files = [...(list || [])];
    if (!files.length) return;
    setStatus('');
    for (const file of files) {
      if (pending.length >= MAX_FILES) { setStatus(t().tooMany, true); break; }
      const kind = kindOf(file);
      if (!kind) { setStatus(`${file.name} ${t().badType}`, true); continue; }
      if (kind === 'document' && file.size > MAX_FILE_BYTES) { setStatus(`${file.name} ${t().tooLarge}`, true); continue; }
      const item = { key: ++fileKey, file, name: file.name || (kind === 'image' ? 'photo.jpg' : 'document'), kind, size: file.size, status: 'preparing', id: null, error: '', progress: 0, preview: kind === 'image' ? URL.createObjectURL(file) : '' };
      pending.push(item);
      renderChip(item);
      startUpload(item);
    }
    tray.hidden = pending.length === 0;
    updatePlaceholder(); updateSend();
  }
  function removeItem(item) {
    if (item.xhr) item.xhr.abort();
    pending = pending.filter(p => p !== item);
    tray.querySelector(`[data-key="${item.key}"]`)?.remove();
    tray.hidden = pending.length === 0;
    setStatus(''); updatePlaceholder(); updateSend(); text.focus();
  }
  function renderChip(item) {
    let chip = tray.querySelector(`[data-key="${item.key}"]`);
    if (!chip) { chip = el('div', 'vai-chip'); chip.dataset.key = String(item.key); tray.appendChild(chip); }
    chip.className = 'vai-chip vai-chip--' + item.kind + ' is-' + item.status;
    chip.replaceChildren();
    const media = el('span', 'vai-chip-media');
    if (item.preview) { const img = el('img'); img.src = item.preview; img.alt = ''; img.decoding = 'async'; media.appendChild(img); }
    else { media.innerHTML = svg('file', 18); const ext = el('b', 'vai-chip-ext', fileExt(item.name).toUpperCase() || 'DOC'); media.appendChild(ext); }
    const info = el('span', 'vai-chip-info');
    info.appendChild(el('span', 'vai-chip-name', item.name));
    const w = t();
    const meta = item.status === 'uploading' ? `${w.uploading} ${Math.round(item.progress * 100)}%`
      : item.status === 'preparing' ? w.preparing
      : item.status === 'error' ? (item.error || w.failed)
      : formatBytes(item.size);
    info.appendChild(el('span', 'vai-chip-meta', meta));
    chip.append(media, info);
    if (item.status === 'uploading' || item.status === 'preparing') {
      const bar = el('span', 'vai-chip-bar'); bar.style.transform = `scaleX(${Math.max(0.04, item.progress)})`; chip.appendChild(bar);
    }
    if (item.status === 'error') { const r = iconButton('vai-chip-btn', 'retry', w.retryUpload); r.addEventListener('click', () => startUpload(item)); chip.appendChild(r); }
    const x = iconButton('vai-chip-btn', 'close', `${w.remove} ${item.name}`); x.addEventListener('click', () => removeItem(item)); chip.appendChild(x);
  }
  /* Shrink large photos on the device: saves data on 3G and keeps uploads
     under server limits. The server re-encodes again (and strips EXIF). */
  async function preparePhoto(file) {
    const okType = /^image\/(jpeg|png|webp)$/.test(file.type);
    if (okType && file.size <= 1200 * 1024) return file;
    let bitmap;
    try { bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' }); }
    catch (_) { if (okType && file.size <= MAX_FILE_BYTES) return file; throw new Error(t().badType); }
    const scale = Math.min(1, IMAGE_EDGE / Math.max(bitmap.width, bitmap.height));
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(bitmap.width * scale)); canvas.height = Math.max(1, Math.round(bitmap.height * scale));
    canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    bitmap.close?.();
    const blob = await new Promise(res => canvas.toBlob(res, 'image/jpeg', 0.85));
    if (!blob) { if (okType && file.size <= MAX_FILE_BYTES) return file; throw new Error(t().uploadError); }
    return new File([blob], (file.name || 'photo').replace(/\.[a-z0-9]+$/i, '') + '.jpg', { type: 'image/jpeg' });
  }
  function startUpload(item) {
    item.status = 'preparing'; item.error = ''; item.progress = 0; item.id = null; renderChip(item); updateSend();
    item.promise = (async () => {
      let file = item.file;
      try { if (item.kind === 'image') file = await preparePhoto(item.file); }
      catch (err) { item.status = 'error'; item.error = err.message || t().uploadError; renderChip(item); updateSend(); return; }
      if (!pending.includes(item)) return;
      if (file.size > MAX_FILE_BYTES) { item.status = 'error'; item.error = t().tooLarge.replace(/^is |^ni /, ''); renderChip(item); updateSend(); return; }
      item.size = file.size; item.status = 'uploading'; renderChip(item);
      await new Promise(resolve => {
        const fd = new FormData(); fd.append('file', file, file.name || item.name); fd.append('csrf_token', csrf); fd.append('language', language);
        const xhr = new XMLHttpRequest(); item.xhr = xhr;
        xhr.open('POST', 'ai_chat_upload.php'); xhr.withCredentials = true; xhr.setRequestHeader('X-CSRF-Token', csrf); xhr.responseType = 'json'; xhr.timeout = 90000;
        let lastPaint = 0;
        xhr.upload.onprogress = e => { if (!e.lengthComputable) return; item.progress = e.loaded / e.total; const now = performance.now(); if (now - lastPaint > 120) { lastPaint = now; renderChip(item); } };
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
      if (pending.includes(item)) { renderChip(item); updateSend(); if (item.status === 'error') setStatus(item.error, true); }
    })();
    return item.promise;
  }
  function openPicker(which) { closeAttachMenu(); by(`[data-input="${which}"]`).click(); }
  function openAttachMenu() { attachMenu.hidden = false; attachBtn.setAttribute('aria-expanded', 'true'); attachMenu.querySelector('button').focus({ preventScroll: true }); }
  function closeAttachMenu(focusButton = false) { if (attachMenu.hidden) return; attachMenu.hidden = true; attachBtn.setAttribute('aria-expanded', 'false'); if (focusButton) attachBtn.focus({ preventScroll: true }); }

  /* ---------- Messages ---------- */
  // Render a small, safe subset of common model formatting using DOM nodes only.
  function assistantContent(container, content) {
    const inline = (element, value) => {
      value.split(/(\*\*[^*\n]+\*\*|`[^`\n]+`)/g).forEach(part => {
        if (part.startsWith('**') && part.endsWith('**') && part.length > 4) element.appendChild(el('strong', '', part.slice(2, -2)));
        else if (part.startsWith('`') && part.endsWith('`') && part.length > 2) element.appendChild(el('code', '', part.slice(1, -1)));
        else element.appendChild(document.createTextNode(part));
      });
    };
    let list = null;
    content.split(/\r?\n/).forEach(line => {
      const bullet = line.match(/^\s*([-*•]|\d+[.)])\s+(.+)$/);
      if (bullet) {
        const tag = /^\d/.test(bullet[1]) ? 'ol' : 'ul';
        if (!list || list.tagName.toLowerCase() !== tag) { list = document.createElement(tag); container.appendChild(list); }
        const li = document.createElement('li'); inline(li, bullet[2]); list.appendChild(li); return;
      }
      list = null;
      if (!line.trim()) return;
      const heading = line.match(/^#{1,4}\s+(.+)$/);
      const p = el(heading ? 'strong' : 'p', heading ? 'vai-md-h' : ''); inline(p, heading ? heading[1] : line); container.appendChild(p);
    });
  }
  function updateBottom() { bottom.hidden = messages.scrollHeight - messages.scrollTop - messages.clientHeight < 80; }
  messages.addEventListener('scroll', updateBottom, { passive: true });
  bottom.addEventListener('click', () => messages.scrollTo({ top: messages.scrollHeight, behavior: 'smooth' }));

  function attachmentStrip(files) {
    const strip = el('div', 'vai-msg-files'); strip.setAttribute('aria-label', t().yourFiles);
    files.forEach(f => {
      if (f.preview) { const img = el('img', 'vai-msg-thumb'); img.src = f.preview; img.alt = f.name; img.decoding = 'async'; strip.appendChild(img); }
      else { const c = el('span', 'vai-msg-file'); c.innerHTML = svg(f.kind === 'image' ? 'image' : 'file', 14); c.appendChild(el('span', '', f.name)); strip.appendChild(c); }
    });
    return strip;
  }
  function withAttachNote(question, files) { return files.length ? `${question}\n\n[Attached: ${files.map(f => f.name.replace(/[\]\n]/g, '')).join(', ')}]` : question; }

  function copyButton(content) {
    const b = iconButton('vai-act', 'copy', t().copy);
    b.addEventListener('click', async () => {
      try { await navigator.clipboard.writeText(content); b.innerHTML = svg('check', 16); b.setAttribute('aria-label', t().copied); }
      catch (_) { b.setAttribute('aria-label', t().copyError); }
      setTimeout(() => { b.innerHTML = svg('copy', 16); b.setAttribute('aria-label', t().copy); }, 1800);
    });
    return b;
  }

  /** kind: user | assistant | error | note. opts: {files, messageId, question, attachments} */
  function addMessage(content, kind, opts = {}) {
    let files = opts.files || [];
    let body = content;
    if (kind === 'user' && !files.length) {
      const m = ATTACH_MARK.exec(content); // restored from history: show the note as file chips
      if (m) { body = content.replace(ATTACH_MARK, ''); files = m[1].split(', ').map(name => ({ name, kind: /\.(jpe?g|png|webp|gif|heic)$/i.test(name) ? 'image' : 'document' })); }
    }
    const wrap = el('div', 'vai-turn vai-turn--' + kind);
    const item = el('div', 'vai-message vai-message--' + kind);
    if (kind === 'assistant') assistantContent(item, content);
    else if (kind === 'error' || kind === 'note') { item.innerHTML = svg(kind === 'error' ? 'alert' : 'alert', 16); item.appendChild(el('span', '', content)); }
    else {
      if (files.length) item.appendChild(attachmentStrip(files));
      if (body.trim()) item.appendChild(el('span', 'vai-message-text', body));
    }
    wrap.appendChild(item);

    const actions = el('div', 'vai-response-actions');
    if (kind === 'assistant') {
      actions.appendChild(copyButton(content));
      if (opts.messageId) {
        const fb = el('span', 'vai-feedback-status'); fb.setAttribute('role', 'status');
        ['up', 'down'].forEach(rating => {
          const b = iconButton('vai-act', rating, t()[rating]); b.dataset.rating = rating; b.setAttribute('aria-pressed', 'false');
          b.addEventListener('click', async () => {
            const value = b.getAttribute('aria-pressed') === 'true' ? 'clear' : rating;
            try {
              const res = await apiCall({ action: 'feedback', message_id: opts.messageId, rating: value }); const result = await res.json();
              if (!res.ok || !result.success) throw new Error();
              actions.querySelectorAll('[data-rating]').forEach(x => x.setAttribute('aria-pressed', 'false'));
              if (value !== 'clear') b.setAttribute('aria-pressed', 'true'); fb.textContent = '';
            } catch (_) { fb.textContent = t().feedbackError; }
          });
          actions.appendChild(b);
        });
        actions.appendChild(fb);
      }
      const modify = el('details', 'vai-modify'); const summary = el('summary'); summary.innerHTML = svg('sparkle', 16); summary.setAttribute('aria-label', t().refine); summary.title = t().refine; modify.appendChild(summary);
      const menu = el('div', 'vai-modify-menu');
      t().refineOptions.forEach((label, index) => {
        const b = el('button', '', label); b.type = 'button';
        b.addEventListener('click', () => { modify.open = false; if (index === 2) { language = 'sw'; translate(); } ask(label, []); });
        menu.appendChild(b);
      });
      modify.appendChild(menu); actions.appendChild(modify);
      if (opts.question) {
        const r = iconButton('vai-act', 'retry', t().regenerate);
        r.addEventListener('click', () => ask(opts.question, opts.attachments || [], { display: false }));
        actions.appendChild(r);
      }
    } else if (kind === 'user' && body.trim()) {
      actions.appendChild(copyButton(body));
      const e = iconButton('vai-act', 'edit', t().edit);
      e.addEventListener('click', () => {
        if (busy()) stopAnswer(false);
        text.value = body; resize(); saveDraft();
        (opts.attachments || []).forEach(a => { if (pending.length < MAX_FILES && !pending.some(p => p.id === a.id)) { const item = { ...a, key: ++fileKey, status: 'ready', progress: 1 }; pending.push(item); renderChip(item); } });
        tray.hidden = pending.length === 0; updatePlaceholder(); updateSend();
        text.focus(); text.setSelectionRange(text.value.length, text.value.length);
      });
      actions.appendChild(e);
    } else if (kind === 'error' && opts.retry) {
      const r = el('button', 'vai-act vai-act--text'); r.type = 'button'; r.innerHTML = svg('retry', 15); r.appendChild(el('span', '', t().retry));
      r.addEventListener('click', () => { wrap.remove(); opts.retry(); });
      actions.appendChild(r);
    }
    if (actions.childElementCount) wrap.appendChild(actions);
    messages.appendChild(wrap);
    if (kind === 'user') wrap.scrollIntoView({ behavior: 'smooth', block: 'end' });
    updateBottom();
    return wrap;
  }

  // Navigation comes from the app's server-side catalogue, never parsed from
  // model text. Reject external URLs and anything outside known local routes.
  function addNavigation(links) {
    if (!Array.isArray(links)) return;
    const allowed = /^(?:profile\.php|role\.php|dashboard\.php|[a-z0-9_]+_dashboard\.php|[a-z0-9_]+_profile\.php|profile_setup\.php|subscription\.php|market_connect\.php|my_orders\.php|stakeholder_offers\.php|stakeholder_requests\.php|stakeholder_directory\.php|feature_access\.php\?feature=(?:climate|soil)|budget_planner\.php|crop_calendar\.php|disease_helper\.php|onboarding\.php|claim_account\.php)$/;
    const nav = el('nav', 'vai-navigation');
    nav.setAttribute('aria-label', language === 'en' ? 'VAYUMA links' : 'Viungo vya VAYUMA');
    links.slice(0, 4).forEach(item => {
      if (!item || typeof item.label !== 'string' || item.label.length > 100 || typeof item.href !== 'string' || !allowed.test(item.href)) return;
      const link = document.createElement('a'); link.href = item.href; link.textContent = item.label; nav.appendChild(link);
    });
    if (nav.childElementCount) messages.appendChild(nav);
  }

  /* ---------- Sending ---------- */
  function setBusy(on, files = []) {
    clearTimeout(slowTimer);
    typing.hidden = !on;
    if (on) {
      const hasImage = files.some(f => f.kind === 'image'), hasDoc = files.some(f => f.kind === 'document');
      typingLabel.textContent = hasImage ? t().looking : hasDoc ? t().reading : t().thinking;
      slowTimer = setTimeout(() => { typingLabel.textContent = t().slow; }, files.length ? 12000 : 20000);
    }
    root.classList.toggle('vai-busy', on);
    updateSend();
  }
  function stopAnswer(showNote = true) {
    if (!controller) return;
    requestId++; controller.abort(); controller = null; setBusy(false);
    if (showNote) addMessage(t().stopped, 'note');
  }

  /** Send one question. attachments: [{id,name,kind,preview}] already uploaded. */
  async function ask(question, attachments, { display = true } = {}) {
    if (busy()) return false;
    if (!navigator.onLine) { addMessage(t().offline, 'error'); return false; }
    if (display) addMessage(question, 'user', { files: attachments, attachments });
    root.classList.add('vai-conversation-started');
    const id = ++requestId; controller = new AbortController();
    const myController = controller;
    const timeout = setTimeout(() => myController.abort('timeout'), REQUEST_TIMEOUT_MS);
    setBusy(true, attachments);
    const data = { question, language, mode: by('.vai-mode').value, history: history.slice(-6) };
    if (attachments.length) data.attachments = attachments.map(a => ({ id: a.id, name: a.name }));
    try {
      const res = await fetch('ai_chat_api.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify(data), signal: myController.signal });
      let reply = null; try { reply = await res.json(); } catch (_) {}
      if (id !== requestId) return false;
      if (!res.ok || !reply || reply.success !== true || typeof reply.answer !== 'string') {
        const issue = new Error('AI request failed'); issue.userMessage = reply && typeof reply.error === 'string' ? reply.error : t().error; throw issue;
      }
      const userTurn = withAttachNote(question, attachments);
      const aiMessage = addMessage(reply.answer, 'assistant', { messageId: reply.message_id || '', question, attachments });
      addNavigation(reply.navigation_links);
      if (attachments.some(a => a.kind === 'image') && reply.vision_status && !['analyzed', 'none'].includes(reply.vision_status)) addMessage(t().visionUnavailable, 'note');
      if (reply.attachments_missing > 0) addMessage(t().filesMissing, 'note');
      history.push({ role: 'user', content: clip(userTurn, 2000) }, { role: 'assistant', content: clip(reply.answer, 2000) });
      history = history.slice(-6);
      conversation.push({ role: 'user', content: clip(userTurn, MAX_CHARS) }, { role: 'assistant', content: clip(reply.answer, MAX_CHARS) });
      conversation = conversation.slice(-20);
      const snapshot = { action: 'history_save', id: chatId, turns: conversation.slice() };
      saveChain = saveChain.then(async () => { const r = await apiCall(snapshot); if (!r.ok) throw new Error(); }).catch(() => { by('.vai-history-note').textContent = t().saveError; });
      aiMessage.scrollIntoView({ behavior: 'smooth', block: 'start' });
      updateBottom();
      return true;
    } catch (err) {
      if (id !== requestId) return false;
      const timedOut = myController.signal.aborted && myController.signal.reason === 'timeout';
      if (err.name === 'AbortError' && !timedOut) return false;
      addMessage(timedOut ? t().timeout : (err && err.userMessage ? err.userMessage : t().error), 'error', { retry: () => ask(question, attachments, { display: false }) });
      return false;
    } finally {
      clearTimeout(timeout);
      if (id === requestId) { controller = null; setBusy(false); }
    }
  }

  async function submitComposer() {
    if (busy()) return;
    const typed = text.value.trim();
    if (!typed && !pending.length) return;
    if (pending.some(p => p.status === 'uploading' || p.status === 'preparing')) {
      setStatus(t().waitUploads); send.disabled = true;
      await Promise.all(pending.map(p => p.promise).filter(Boolean));
      setStatus('');
    }
    if (pending.some(p => p.status === 'error')) { setStatus(t().fixUploads, true); updateSend(); return; }
    if (!navigator.onLine) { addMessage(t().offline, 'error'); updateSend(); return; }
    const attachments = pending.filter(p => p.status === 'ready' && p.id).map(p => ({ id: p.id, name: p.name, kind: p.kind, preview: p.preview }));
    const question = typed || t().defaultFileQuestion;
    pending = []; tray.replaceChildren(); tray.hidden = true; setStatus('');
    text.value = ''; clearDraft(); resize(); updatePlaceholder();
    if (window.matchMedia('(max-width: 767px)').matches) text.blur();
    await ask(question, attachments);
  }

  /* ---------- Chat lifecycle ---------- */
  function resetMessages() { messages.replaceChildren(welcomeNode()); }
  function clear() {
    if (controller) { requestId++; controller.abort(); controller = null; }
    setBusy(false); clearDraft();
    pending.forEach(p => p.xhr && p.xhr.abort()); pending = []; tray.replaceChildren(); tray.hidden = true; setStatus('');
    prompts.hidden = false; root.classList.remove('vai-conversation-started');
    conversation = []; history = []; chatId = newChatId();
    historyPanel.hidden = true; by('.vai-history-toggle').setAttribute('aria-expanded', 'false'); bottom.hidden = true;
    resetMessages(); text.value = ''; resize(); translate(); text.focus();
  }
  by('.vai-clear').addEventListener('click', clear);
  by('.vai-new').addEventListener('click', clear);
  by('.vai-history-new').addEventListener('click', clear);

  function closeHistory() { historyPanel.hidden = true; by('.vai-history-toggle').setAttribute('aria-expanded', 'false'); by('.vai-history-toggle').focus(); }
  by('.vai-history-close').addEventListener('click', closeHistory);
  by('.vai-history-toggle').addEventListener('click', async () => {
    if (!historyPanel.hidden) { closeHistory(); return; }
    historyPanel.hidden = false; by('.vai-history-toggle').setAttribute('aria-expanded', 'true');
    const list = by('.vai-history-list'); list.replaceChildren(); list.removeAttribute('aria-label');
    try {
      const res = await apiCall({ action: 'history_list' }), data = await res.json();
      if (!res.ok || !data.success) throw new Error();
      if (!data.conversations.length) { list.textContent = t().emptyHistory; return; }
      data.conversations.slice().reverse().forEach(c => {
        const first = c.turns.find(x => x.role === 'user');
        const b = el('button', 'vai-history-item', first ? first.content.replace(ATTACH_MARK, '').slice(0, 70) : t().newChat); b.type = 'button';
        b.addEventListener('click', () => {
          if (controller) { requestId++; controller.abort(); controller = null; setBusy(false); }
          history = []; conversation = c.turns.slice(); chatId = c.id; messages.replaceChildren();
          let previous = '';
          c.turns.forEach(turn => {
            if (turn.role === 'user') { previous = turn.content.replace(ATTACH_MARK, ''); addMessage(turn.content, 'user'); }
            else addMessage(turn.content, 'assistant', { question: previous });
            history.push({ role: turn.role, content: clip(turn.content, 2000) });
          });
          history = history.slice(-6);
          root.classList.toggle('vai-conversation-started', c.turns.length > 0);
          historyPanel.hidden = true; by('.vai-history-toggle').setAttribute('aria-expanded', 'false');
          messages.scrollTop = messages.scrollHeight; updateBottom();
        });
        const row = el('div', 'vai-history-row'); row.appendChild(b);
        const remove = iconButton('vai-icon-btn vai-icon-btn--sm vai-history-delete', 'trash', t().deleteChat);
        remove.addEventListener('click', async () => {
          try {
            await saveChain; const r = await apiCall({ action: 'history_delete', id: c.id }); const d = await r.json();
            if (!r.ok || !d.success) throw new Error();
            row.remove(); if (!list.childElementCount) list.textContent = t().emptyHistory;
          } catch (_) { list.setAttribute('aria-label', t().error); }
        });
        row.appendChild(remove); list.appendChild(row);
      });
    } catch (_) { list.textContent = t().error; }
  });

  /* ---------- Events ---------- */
  root.querySelectorAll('[data-lang]').forEach(button => button.addEventListener('click', () => { language = button.dataset.lang; translate(); }));
  attachBtn.addEventListener('click', () => { if (attachMenu.hidden) openAttachMenu(); else closeAttachMenu(true); });
  attachMenu.querySelectorAll('[data-pick]').forEach(b => b.addEventListener('click', () => openPicker(b.dataset.pick)));
  attachMenu.addEventListener('keydown', e => {
    const items = [...attachMenu.querySelectorAll('button')]; const i = items.indexOf(document.activeElement);
    if (e.key === 'ArrowDown') { e.preventDefault(); items[(i + 1) % items.length].focus(); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); items[(i - 1 + items.length) % items.length].focus(); }
  });
  document.addEventListener('pointerdown', e => { if (!attachMenu.hidden && !e.target.closest('.vai-attach-wrap')) closeAttachMenu(); });
  root.querySelectorAll('.vai-file').forEach(input => input.addEventListener('change', () => { addFiles(input.files); input.value = ''; text.focus({ preventScroll: true }); }));

  try { const saved = localStorage.getItem(draftKey); if (saved) { text.value = saved.slice(0, MAX_CHARS); } } catch (_) {}
  text.addEventListener('input', () => { saveDraft(); resize(); });
  text.addEventListener('keydown', e => { if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); if (!busy()) submitComposer(); } });
  text.addEventListener('paste', e => { const files = [...(e.clipboardData?.files || [])]; if (files.length) { e.preventDefault(); addFiles(files); } });
  form.addEventListener('submit', e => { e.preventDefault(); if (busy()) stopAnswer(); else submitComposer(); });

  // Drag and drop anywhere on the chat surface.
  let dragDepth = 0;
  const hasFiles = e => [...(e.dataTransfer?.types || [])].includes('Files');
  root.addEventListener('dragenter', e => { if (!hasFiles(e)) return; e.preventDefault(); dragDepth++; drop.hidden = false; });
  root.addEventListener('dragover', e => { if (hasFiles(e)) e.preventDefault(); });
  root.addEventListener('dragleave', () => { dragDepth = Math.max(0, dragDepth - 1); if (!dragDepth) drop.hidden = true; });
  root.addEventListener('drop', e => { if (!hasFiles(e)) return; e.preventDefault(); dragDepth = 0; drop.hidden = true; addFiles(e.dataTransfer.files); });

  // Escape closes the innermost layer first: menu, history, running answer.
  root.addEventListener('keydown', e => {
    if (e.key !== 'Escape') return;
    if (!attachMenu.hidden) { e.preventDefault(); e.stopPropagation(); closeAttachMenu(true); }
    else if (!historyPanel.hidden) { e.preventDefault(); e.stopPropagation(); closeHistory(); }
    else if (busy()) { e.preventDefault(); e.stopPropagation(); stopAnswer(); }
  });

  /* ---------- Mounting ---------- */
  resetMessages();
  if (page) {
    page.appendChild(root);
    // Keep the dedicated AI page within the visual viewport on mobile too.
    const viewport = window.visualViewport; let previousHeight = viewport ? viewport.height : 0;
    const syncPage = (scrollForKeyboard = false) => {
      if (!viewport || window.innerWidth >= 768) { ['--vai-vv-height', '--vai-vv-width', '--vai-vv-top', '--vai-vv-left'].forEach(prop => root.style.removeProperty(prop)); return; }
      const height = viewport.height;
      root.style.setProperty('--vai-vv-height', height + 'px'); root.style.setProperty('--vai-vv-width', viewport.width + 'px');
      root.style.setProperty('--vai-vv-top', viewport.offsetTop + 'px'); root.style.setProperty('--vai-vv-left', viewport.offsetLeft + 'px');
      if (scrollForKeyboard && height < previousHeight && root.contains(document.activeElement) && document.activeElement.matches('textarea,input')) { messages.scrollTop = messages.scrollHeight; updateBottom(); }
      previousHeight = height;
    };
    if (viewport) { viewport.addEventListener('resize', () => syncPage(true)); viewport.addEventListener('scroll', () => syncPage()); }
    window.addEventListener('resize', () => syncPage()); syncPage();
  } else {
    launcher = document.createElement('button'); launcher.type = 'button'; launcher.className = 'vayuma-ai-fab';
    launcher.setAttribute('aria-expanded', 'false'); launcher.setAttribute('aria-controls', 'vayuma-ai-drawer');
    launcher.innerHTML = '<img src="assets/images/brand/app-icon-192.png" alt=""><span class="vai-tooltip">VAYUMA TRIX AI</span>';
    overlay = document.createElement('div'); overlay.className = 'vai-overlay'; overlay.hidden = true; overlay.innerHTML = '<div class="vai-backdrop"></div>';
    root.id = 'vayuma-ai-drawer'; root.setAttribute('role', 'dialog'); root.setAttribute('aria-modal', 'true');
    overlay.appendChild(root); document.body.append(launcher, overlay);
    // Dynamic viewport units cover normal browser chrome. VisualViewport also
    // tracks keyboards and offset visual viewports on older mobile browsers.
    const viewport = window.visualViewport; let previousHeight = viewport ? viewport.height : 0;
    const syncViewport = (scrollForKeyboard = false) => {
      if (overlay.hidden) return;
      if (!viewport || window.innerWidth >= 768) { ['--vai-vv-height', '--vai-vv-width', '--vai-vv-top', '--vai-vv-left'].forEach(prop => overlay.style.removeProperty(prop)); return; }
      const height = viewport.height;
      overlay.style.setProperty('--vai-vv-height', height + 'px'); overlay.style.setProperty('--vai-vv-width', viewport.width + 'px');
      overlay.style.setProperty('--vai-vv-top', viewport.offsetTop + 'px'); overlay.style.setProperty('--vai-vv-left', viewport.offsetLeft + 'px');
      if (scrollForKeyboard && height < previousHeight && root.contains(document.activeElement) && document.activeElement.matches('textarea,input')) { messages.scrollTop = messages.scrollHeight; updateBottom(); }
      previousHeight = height;
    };
    if (viewport) { viewport.addEventListener('resize', () => syncViewport(true)); viewport.addEventListener('scroll', () => syncViewport()); }
    window.addEventListener('resize', () => syncViewport());
    const close = () => { closeAttachMenu(); overlay.hidden = true; document.body.classList.remove('vai-dialog-open'); launcher.setAttribute('aria-expanded', 'false'); if (lastFocus) lastFocus.focus({ preventScroll: true }); };
    launcher.addEventListener('click', () => { lastFocus = document.activeElement; overlay.hidden = false; document.body.classList.add('vai-dialog-open'); launcher.setAttribute('aria-expanded', 'true'); if (viewport) previousHeight = viewport.height; syncViewport(); text.focus({ preventScroll: true }); });
    by('.vai-close').addEventListener('click', close); overlay.querySelector('.vai-backdrop').addEventListener('click', close);
    overlay.addEventListener('keydown', e => {
      if (e.key === 'Escape' && !e.defaultPrevented) { e.preventDefault(); close(); }
      else if (e.key === 'Tab') {
        const focus = [...root.querySelectorAll('button:not([disabled]),textarea,input:not([hidden]),select,summary,a[href]')].filter(x => x.getClientRects().length);
        if (!focus.length) return; const first = focus[0], last = focus[focus.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); } else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
      }
    });
  }
  translate();
  resize();
})();
