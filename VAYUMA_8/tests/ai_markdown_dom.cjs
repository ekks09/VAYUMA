// Synthetic DOM; model content is never interpreted as HTML.
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const {JSDOM}=require('jsdom');
(async()=>{
 const dom=new JSDOM('<!doctype html><html lang="en"><head><meta name="vayuma-ai-csrf" content="x"></head><body><div data-ai-page></div></body></html>',{url:'https://example.test/',runScripts:'outside-only'});
 const w=dom.window; w.HTMLElement.prototype.scrollIntoView=function(){};
 w.fetch=async()=>({ok:true,json:async()=>({success:true,answer:'## Steps\n- **First** action\n- Next\n\n1. One\n2. Two\n\n| Week | Task | Input |\n|---|---|---|\n| 1 | Plant | DAP |\n| 3 | Weed | None |\n<img src=x onerror=alert(1)>'})});
 w.eval(fs.readFileSync(path.join(__dirname,'../vayuma/frontend/js/ai-chat.js'),'utf8'));
 const d=w.document;d.querySelector('#vy-prompt-input').value='Explain';d.querySelector('.vy-composer-pill').dispatchEvent(new w.Event('submit',{bubbles:true,cancelable:true}));await new Promise(r=>setTimeout(r,20));
 const msg=d.querySelector('.vy-msg-turn[data-role=assistant] .vy-assistant-body');
 assert.ok(msg.querySelector('.vy-md-h'));assert.equal(msg.querySelector('.vy-md-h').textContent,'Steps');
 assert.equal(msg.querySelectorAll('ul li').length,2);assert.equal(msg.querySelectorAll('ol li').length,2);assert.equal(msg.querySelector('ul strong').textContent,'First');
 // Tables scroll inside their own wrapper.
 const wrap=msg.querySelector('.vy-table-wrap');assert.ok(wrap);assert.equal(wrap.querySelectorAll('thead th').length,3);assert.equal(wrap.querySelectorAll('tbody tr').length,2);
 assert.equal(msg.querySelector('img'),null);assert.match(msg.textContent,/<img/);
 // Prompt chips live in the stream; the composer keeps the 8000-character cap.
 assert.equal(d.querySelector('#vy-prompt-input').maxLength,8000);assert.ok(d.querySelector('#vy-chat-stream').compareDocumentPosition(d.querySelector('.vy-composer-pill'))&w.Node.DOCUMENT_POSITION_FOLLOWING);
 dom.window.close();console.log('PASS safe markdown headings, lists, scrollable tables and prompt flow');
})().catch(e=>{console.error(e);process.exitCode=1});
