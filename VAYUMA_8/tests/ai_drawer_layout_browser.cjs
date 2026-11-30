// Synthetic browser layout test; no real authentication or provider calls.
const assert = require('node:assert/strict');
const fs = require('node:fs'), path = require('node:path');
const puppeteer = require('puppeteer-core');
const root = path.resolve(__dirname, '../vayuma');
(async () => {
 const browser = await puppeteer.launch({executablePath:process.env.VAYUMA_CHROMIUM_PATH, args:['--no-sandbox','--disable-dev-shm-usage']});
 try {
  const page = await browser.newPage();
  for (const [width,height] of [[320,568],[390,844],[768,768],[1280,850]]) {
   await page.setViewport({width,height});
   await page.setContent('<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="vayuma-ai-csrf" content="fixture"></head><body><form><button type="submit">Host</button></form></body></html>');
   for (const f of ['frontend/css/tokens.css','frontend/css/components.css','frontend/css/components_addition.css','frontend/css/extension-workspace.css','frontend/css/ai-chat.css']) await page.addStyleTag({content:fs.readFileSync(path.join(root,f),'utf8')});
   // Simulate inherited full-width button and form-submit rules from a host page.
   await page.addStyleTag({content:'button { width: 100%; } form button[type="submit"] { min-height: 48px; padding: 12px 20px; background: #087d42; }'});
   await page.addScriptTag({content:fs.readFileSync(path.join(root,'frontend/js/ai-chat.js'),'utf8')});
   await page.click('.vayuma-ai-fab');
   await new Promise(r => setTimeout(r, 400)); // let the 260ms open animation finish
   const metrics = await page.evaluate(() => {
    const rect=s=>document.querySelector(s).getBoundingClientRect().toJSON(), cs=s=>getComputedStyle(document.querySelector(s));
    const chips=[...document.querySelectorAll('.vy-prompt-chip')].map(c=>c.getBoundingClientRect().toJSON());
    return {input:rect('#vy-prompt-input'),send:rect('#vy-send-btn'),attach:rect('#vy-attach-btn'),pill:rect('.vy-composer-pill'),dock:rect('.vy-composer-dock'),stream:rect('#vy-chat-stream'),topbar:rect('.vy-chat-topbar'),shell:rect('#vy-chat-shell'),chips,
     sendBg:cs('#vy-send-btn').backgroundColor,sendOpacity:cs('#vy-send-btn').opacity,disabled:document.querySelector('#vy-send-btn').disabled,placeholder:document.querySelector('#vy-prompt-input').placeholder,
     inputFont:parseFloat(cs('#vy-prompt-input').fontSize),streamOverflow:cs('#vy-chat-stream').overflowY,scroll:document.documentElement.scrollWidth};
   });
   const m = JSON.stringify(metrics);
   assert.ok(metrics.input.width>=140 && metrics.inputFont>=16, `${width} input: ${m}`);
   // Toolbar: attach on the left, a 36-40px circular send on the right, both inside the pill.
   assert.ok(metrics.send.width>=36 && metrics.send.width<=40 && Math.abs(metrics.send.width-metrics.send.height)<1 && metrics.attach.right<=metrics.send.left && metrics.send.right<=metrics.pill.right, `${width} send: ${m}`);
   // Host form-submit styling must not leak in: empty state is the muted, disabled button.
   assert.ok(metrics.disabled && metrics.sendBg==='rgb(36, 48, 42)' && Math.abs(parseFloat(metrics.sendOpacity)-0.45)<0.01 && metrics.placeholder, `${width} send state: ${m}`);
   // Flex column: topbar, scrollable stream, composer dock at the bottom of the shell.
   assert.ok(metrics.topbar.bottom<=metrics.stream.top+1 && metrics.stream.bottom<=metrics.dock.top+1 && Math.abs(metrics.dock.bottom-metrics.shell.bottom)<2 && metrics.streamOverflow==='auto', `${width} order: ${m}`);
   // 2x2 prompt chips (four across on wide pages only), none narrower than 120px.
   assert.equal(metrics.chips.length,4); assert.ok(metrics.chips.every(c=>c.width>=120 && c.height>=82), `${width} chips: ${m}`);
   assert.ok(Math.abs(metrics.chips[0].top-metrics.chips[1].top)<1 && metrics.chips[2].top>metrics.chips[0].bottom, `${width} chip grid: ${m}`);
   assert.ok(metrics.shell.height<=height && (width<768 ? Math.abs(metrics.shell.height-height)<2 && Math.abs(metrics.shell.width-width)<2 : metrics.shell.width<=400.5 && Math.abs(metrics.shell.right-width)<2), `${width} drawer size: ${m}`);
   assert.ok(metrics.scroll<=width+1, `${width} horizontal overflow: ${m}`);
   assert.equal(await page.$('[class*="voice"],[class*="mic"]'), null);
  }
  console.log('PASS synthetic AI drawer layout at 320–1280px');
 } finally { await browser.close(); }
})().catch(e=>{console.error(e);process.exitCode=1});
