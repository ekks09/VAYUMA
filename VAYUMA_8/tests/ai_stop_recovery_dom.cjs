// Synthetic DOM test: Stop never freezes and failures are retryable. No live provider.
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path'),{JSDOM}=require('jsdom');
const tick=(ms=20)=>new Promise(r=>setTimeout(r,ms));
(async()=>{
 const dom=new JSDOM('<!doctype html><html lang="en"><head><meta name="vayuma-ai-csrf" content="csrf"></head><body><div data-ai-page></div></body></html>',{url:'https://example.test/',runScripts:'outside-only',pretendToBeVisual:true});
 const w=dom.window,d=w.document;
 w.HTMLElement.prototype.scrollIntoView=function(){};
 let mode='hang';
 w.fetch=(_,opts)=>{const data=JSON.parse(opts.body);
   if(data.action==='history_save')return Promise.resolve({ok:true,json:async()=>({success:true})});
   if(data.action)return Promise.resolve({ok:true,json:async()=>({success:true,conversations:[],crops:[]})});
   if(mode==='hang')return new Promise((_,reject)=>{opts.signal.addEventListener('abort',()=>reject(new w.DOMException('Aborted','AbortError')));});
   if(mode==='timeout')return Promise.resolve({ok:false,status:504,json:async()=>({success:false,error:'VAYUMA TRIX AI took too long to answer. Please try again.',retryable:true})});
   if(mode==='proxy')return Promise.resolve({ok:false,status:502,json:async()=>{throw new Error('html');}});
   return Promise.resolve({ok:true,json:async()=>({success:true,answer:'Scout maize for fall armyworm today.'})});};
 w.eval(fs.readFileSync(path.join(__dirname,'../vayuma/frontend/js/ai-chat.js'),'utf8'));
 const q=s=>d.querySelector(s),text=q('#vy-prompt-input'),btn=q('#vy-send-btn');
 const send=s=>{text.value=s;text.dispatchEvent(new w.Event('input',{bubbles:true}));q('.vy-composer-pill').dispatchEvent(new w.Event('submit',{bubbles:true,cancelable:true}));};
 const lastTurn=()=>[...d.querySelectorAll('.vy-msg-turn[data-role=assistant]')].pop();

 // 1. A hung request: the button becomes Stop and one tap fully recovers.
 send('Hello?');await tick();
 assert.ok(btn.classList.contains('is-generating'));assert.equal(btn.disabled,false);assert.match(btn.getAttribute('aria-label'),/^Stop/);
 btn.click();await tick();
 assert.equal(btn.classList.contains('is-generating'),false,'Stop resets the button');assert.match(btn.getAttribute('aria-label'),/^Send/);
 assert.equal(lastTurn().classList.contains('is-pending'),false);assert.equal(q('#vy-chat-shell').classList.contains('is-generating'),false);

 // 2. Server timeout: its clean message is shown, with retry, and the composer is usable.
 mode='timeout';send('Second try');await tick(40);
 assert.match(lastTurn().textContent,/took too long to answer\. Please try again\./);
 assert.equal(btn.classList.contains('is-generating'),false);
 assert.ok(lastTurn().querySelector('button'),'a retry/regenerate action is offered');

 // 3. Proxy error page (no JSON): our own message, never raw HTML.
 mode='proxy';send('Third try');await tick(40);
 assert.doesNotMatch(lastTurn().textContent,/html|undefined/i);assert.equal(btn.classList.contains('is-generating'),false);

 // 4. And the next question works normally.
 mode='ok';send('Fourth try');await tick(40);
 assert.match(lastTurn().textContent,/fall armyworm/);assert.equal(btn.classList.contains('is-generating'),false);
 dom.window.close();console.log('PASS Stop resets instantly; timeout/proxy errors are clean and retryable; chat continues');
})().catch(e=>{console.error(e);process.exitCode=1});
