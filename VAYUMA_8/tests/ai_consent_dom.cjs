// Synthetic DOM checks for the shared vy chat (drawer + page); requires jsdom on NODE_PATH. No network or provider access.
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const {JSDOM}=require('jsdom');
const source=fs.readFileSync(path.join(__dirname,'../vayuma/frontend/js/ai-chat.js'),'utf8');
const tick=(ms=20)=>new Promise(r=>setTimeout(r,ms));
async function run(page){
 const dom=new JSDOM(`<!doctype html><html lang="en"><head><meta name="vayuma-ai-csrf" content="test-csrf"></head><body>${page?'<div data-ai-page></div>':''}</body></html>`,{url:'https://example.test/',runScripts:'outside-only',pretendToBeVisual:true});
 const w=dom.window,doc=w.document,requests=[],scrolls=[];
 let copied=''; Object.defineProperty(w.navigator,'clipboard',{value:{writeText:async value=>{copied=value;}}});
 w.HTMLElement.prototype.scrollIntoView=function(options){scrolls.push({element:this,options});}; w.HTMLElement.prototype.scrollTo=function(options){this.__scrollTo=options;};
 w.fetch=async(url,opts)=>{const data=JSON.parse(opts.body);if(data.action)return {ok:true,json:async()=>({success:true,conversations:[],crops:[]})};requests.push({url,opts,data});return {ok:true,json:async()=>({success:true,answer:'<img src=x onerror=alert(1)> Example answer\n\n'+('Long paragraph. '.repeat(100))})};};
 w.eval(source);
 const q=s=>doc.querySelector(s);
 if(!page){assert.ok(q('.vayuma-ai-fab'));q('.vayuma-ai-fab').click();assert.equal(q('.vy-chat-overlay').hidden,false);assert.equal(q('#vy-chat-shell').getAttribute('role'),'dialog');}
 else assert.equal(q('[data-ai-page] > #vy-chat-shell').classList.contains('vy-chat-shell--page'),true);
 // Disclosure before the first turn; no voice surface anywhere.
 assert.match(q('.vy-composer-caption').textContent,/external AI service/);
 assert.equal(doc.querySelector('[class*="voice"],[class*="mic"],[data-action="speak"],[data-action="listen"]'),null);
 assert.equal(q('#vy-send-btn').disabled,true);
 q('#vy-prompt-input').value='What next?';q('#vy-prompt-input').dispatchEvent(new w.Event('input',{bubbles:true}));assert.equal(q('#vy-send-btn').disabled,false);assert.ok(q('#vy-send-btn').classList.contains('is-ready'));
 q('.vy-composer-pill').dispatchEvent(new w.Event('submit',{bubbles:true,cancelable:true}));
 assert.equal(q('#vy-prompt-input').value,'');assert.equal(q('#vy-attachment-strip').children.length,0);
 await tick();
 assert.equal(requests.length,1);assert.equal(requests[0].url,'ai_chat_api.php');assert.equal(requests[0].opts.headers['X-CSRF-Token'],'test-csrf');assert.deepEqual(requests[0].data,{question:'What next?',language:'en',mode:'general',history:[]});
 // The user's turn is pinned to the top of the stream.
 const userTurn=q('.vy-msg-turn[data-role=user]'); const pin=scrolls.find(s=>s.element===userTurn); assert.ok(pin);assert.equal(pin.options.block,'start');assert.equal(pin.options.behavior,'smooth');
 assert.equal(q('.vy-user-bubble').textContent,'What next?');
 const answer=q('.vy-msg-turn[data-role=assistant]');assert.equal(answer.classList.contains('is-pending'),false);assert.equal(answer.querySelector('.vy-assistant-status').textContent,'VAYUMA TRIX AI');
 // Model output is never interpreted as HTML.
 assert.equal(answer.querySelector('img'),null);assert.match(answer.textContent,/<img/);
 // Copy and Regenerate only.
 assert.deepEqual([...answer.querySelectorAll('.vy-msg-action-btn')].map(b=>b.dataset.action),['copy','regenerate']);
 answer.querySelector('[data-action=copy]').click();await tick(0);assert.match(copied,/Long paragraph/);assert.match(answer.querySelector('[data-action=copy]').textContent,/Copied/);
 // Jump pill scrolls the stream to the bottom smoothly.
 q('#vy-jump-bottom').hidden=false;q('#vy-jump-bottom').click();assert.equal(q('#vy-chat-stream').__scrollTo.behavior,'smooth');assert.equal(q('#vy-jump-bottom').hidden,true);
 // Follow-up carries bounded history; Regenerate stays on the newest answer only.
 q('#vy-prompt-input').value='Tell me more';q('.vy-composer-pill').dispatchEvent(new w.Event('submit',{bubbles:true,cancelable:true}));await tick();
 assert.equal(requests[1].data.history.length,2);assert.equal(requests[1].data.history[0].content,'What next?');assert.equal(requests[1].data.history[1].role,'assistant');
 assert.equal(doc.querySelectorAll('[data-action=regenerate]').length,1);assert.equal(q('.vy-composer-caption').textContent,'AI can make mistakes. Verify important advice.');
 // Language switch (settings sheet) and new chat.
 q('[data-lang=sw]').click();assert.equal(q('.vy-composer-caption').textContent,'AI inaweza kukosea. Thibitisha ushauri muhimu.');assert.equal(q('[data-lang=sw]').getAttribute('aria-pressed'),'true');
 q('.vy-chat-new').click();assert.equal(doc.querySelectorAll('.vy-msg-turn').length,0);assert.match(q('.vy-chat-welcome').textContent,/Habari/);assert.equal(doc.querySelectorAll('.vy-prompt-chip').length,4);
 if(!page){q('.vy-chat-close').click();assert.equal(q('.vy-chat-overlay').hidden,true);assert.equal(doc.body.classList.contains('vy-chat-open'),false);}
 dom.window.close();
}
(async()=>{await run(false);await run(true);console.log('PASS synthetic shared drawer/page, external disclosure, text+photo-only input, pinned turn, safe output, copy, language and reset');})().catch(e=>{console.error(e);process.exitCode=1});
