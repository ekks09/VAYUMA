// Synthetic DOM integration test; no live provider, microphone or browser layout.
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path'),{JSDOM}=require('jsdom');
const tick=(ms=20)=>new Promise(r=>setTimeout(r,ms));
(async()=>{
 const dom=new JSDOM('<!doctype html><html lang="en"><head><meta name="vayuma-ai-csrf" content="csrf"></head><body><div data-ai-page></div></body></html>',{url:'https://example.test/',runScripts:'outside-only',pretendToBeVisual:true});
 const w=dom.window,d=w.document,requests=[],saved={},scrolls=[];
 w.HTMLElement.prototype.scrollIntoView=function(options){scrolls.push({node:this,options});};
 // Speech APIs exist in the browser, but the chat must never use them.
 let speechUsed=false; w.SpeechRecognition=function(){speechUsed=true;}; w.speechSynthesis={speak(){speechUsed=true;},cancel(){}};
 w.fetch=async(_,opts)=>{const data=JSON.parse(opts.body);requests.push(data);if(data.action==='history_save'){saved[data.id]={id:data.id,turns:data.turns};return {ok:true,json:async()=>({success:true})};}if(data.action==='history_list')return {ok:true,json:async()=>({success:true,conversations:Object.values(saved)})};if(data.action==='crop_options')return {ok:true,json:async()=>({success:true,crops:['Maize','Beans']})};return {ok:true,json:async()=>({success:true,answer:'**Practical** advice\n- First',context_used:['Account category']})};};
 w.eval(fs.readFileSync(path.join(__dirname,'../vayuma/frontend/js/ai-chat.js'),'utf8'));
 const q=s=>d.querySelector(s),text=q('#vy-prompt-input');
 assert.equal(q('.vy-chat-model-crop').textContent,'General');assert.equal(q('#vy-image-input').accept.includes('image/jpeg'),true);
 // Settings sheet: member crops, Agri-Pro mode.
 q('.vy-chat-model-pill').click();await tick();assert.equal(q('.vy-sheet-layer').hidden,false);
 assert.deepEqual([...d.querySelectorAll('.vy-crop-options [data-crop]')].map(b=>b.dataset.crop),['','Maize','Beans']);
 q('[data-crop="Maize"]').click();q('[data-mode="agri-pro"]').click();assert.equal(q('.vy-chat-model-crop').textContent,'Maize');
 q('.vy-sheet-close').click();assert.equal(q('.vy-sheet-layer').hidden,true);
 text.focus();text.value='Leaf spots';q('.vy-composer-pill').dispatchEvent(new w.Event('submit',{bubbles:true,cancelable:true}));
 assert.equal(text.value,'');assert.ok(q('#vy-chat-shell').classList.contains('is-started'));
 await tick();const ask=requests.find(r=>!r.action);assert.equal(ask.mode,'agri-pro');assert.equal(ask.crop,'Maize');
 assert.equal(scrolls[0].node,q('.vy-msg-turn[data-role=user]'));assert.equal(scrolls[0].options.block,'start');assert.equal(Object.keys(saved).length,1);
 // Status collapses to the app name; the context it used is one tap away.
 const status=q('.vy-assistant-status.is-collapsible');assert.ok(status);assert.match(status.textContent,/VAYUMA TRIX AI/);assert.equal(q('.vy-assistant-context').hidden,true);status.click();assert.equal(q('.vy-assistant-context').hidden,false);
 // New chat, then restore from session history.
 q('.vy-chat-new').click();assert.equal(d.querySelectorAll('.vy-msg-turn').length,0);
 q('.vy-chat-model-pill').click();await tick();assert.ok(q('.vy-history-item'));q('.vy-history-item').click();
 assert.equal(d.querySelectorAll('.vy-msg-turn').length,2);assert.equal(q('.vy-sheet-layer').hidden,true);assert.equal(q('.vy-user-bubble').textContent,'Leaf spots');
 assert.equal(speechUsed,false);assert.equal(d.querySelector('[class*="voice"],[class*="mic"]'),null);
 dom.window.close();console.log('PASS synthetic send, pinned scroll, crop focus, mode, collapsible status, session history and no speech APIs');
})().catch(e=>{console.error(e);process.exitCode=1});
