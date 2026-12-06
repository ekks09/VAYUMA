// Synthetic DOM test: the waiting experience narrates real steps, keeps a clock,
// is honest on long waits, follows the language switch and never outlives the turn.
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path'),{JSDOM}=require('jsdom');
const tick=(ms=460)=>new Promise(r=>setTimeout(r,ms));
(async()=>{
 const dom=new JSDOM('<!doctype html><html lang="en"><head><meta name="vayuma-ai-csrf" content="csrf"></head><body><div data-ai-page></div></body></html>',{url:'https://example.test/',runScripts:'outside-only',pretendToBeVisual:true});
 const w=dom.window,d=w.document;
 w.HTMLElement.prototype.scrollIntoView=function(){};
 // A controllable clock: the loader reads Date.now(); timers stay real.
 const realNow=w.Date.now.bind(w.Date);let shift=0;w.Date.now=()=>realNow()+shift;
 let mode='hang';
 w.fetch=(_,opts)=>{const data=JSON.parse(opts.body);
   if(data.action==='history_save')return Promise.resolve({ok:true,json:async()=>({success:true})});
   if(data.action)return Promise.resolve({ok:true,json:async()=>({success:true,conversations:[],crops:[]})});
   if(mode==='hang')return new Promise((_,reject)=>{opts.signal.addEventListener('abort',()=>reject(new w.DOMException('Aborted','AbortError')));});
   return Promise.resolve({ok:true,json:async()=>({success:true,answer:'Add well-rotted manure before planting.'})});};
 w.eval(fs.readFileSync(path.join(__dirname,'../vayuma/frontend/js/ai-chat.js'),'utf8'));
 const q=s=>d.querySelector(s),text=q('#vy-prompt-input'),btn=q('#vy-send-btn');
 const send=s=>{text.value=s;text.dispatchEvent(new w.Event('input',{bubbles:true}));q('.vy-composer-pill').dispatchEvent(new w.Event('submit',{bubbles:true,cancelable:true}));};
 const turn=()=>[...d.querySelectorAll('.vy-msg-turn[data-role=assistant]')].pop();
 const label=()=>turn().querySelector('.vy-loader-label');
 const advance=async ms=>{shift+=ms;await tick();};

 // 1. Instantly: a narrated first step, an accessible status, no clock or tip yet.
 send('How do I improve my soil?');await tick(30);
 assert.equal(turn().getAttribute('aria-busy'),'true');
 assert.equal(label().textContent,'Uplinking to TRIX core…');
 assert.equal(turn().querySelector('.vy-loader-live').getAttribute('role'),'status');
 assert.equal(turn().querySelector('.vy-loader-clock').hidden,true);
 assert.equal(turn().querySelector('.vy-loader-tip').hidden,true);
 assert.equal(turn().querySelectorAll('.vy-loader-trail li').length,0);

 // 2. Steps advance and finished ones are ticked off (soil question adds the soil step).
 await advance(5000);
 assert.equal(label().textContent,'Hygric-probing soil thresholds…');
 const done=[...turn().querySelectorAll('.vy-loader-trail li')].map(li=>li.textContent);
 assert.deepEqual(done,['Uplinking to TRIX core…','Phenology-mapping your farm vectors…','Barometric-scanning & anemometric-gauging…']);
 assert.ok(turn().querySelector('.vy-loader-trail li svg'),'done steps carry a check icon');
 assert.match(turn().querySelector('.vy-loader-clock').textContent,/^[5-6]s$/);
 assert.equal(turn().querySelector('.vy-loader-clock').hidden,false);

 // 3. The trail stays short; a farming tip appears on longer waits.
 await advance(6000);
 assert.equal(label().textContent,'Crystallizing your answer matrix…');
 assert.ok(turn().querySelectorAll('.vy-loader-trail li').length<=3,'only the newest steps stay visible');
 const tip=turn().querySelector('.vy-loader-tip');
 assert.equal(tip.hidden,false);assert.match(tip.textContent,/^While you wait/);

 // 4. Honest long-wait copy, never "done": still working, then the Stop hint.
 await advance(15000);
 assert.equal(label().textContent,'Synthesizing high-order matrices…');
 assert.match(turn().querySelector('.vy-loader-note').textContent,/Detailed answers/);
 await advance(35000);
 assert.equal(label().textContent,'Vector-aligning final coordinates…');
 assert.match(turn().querySelector('.vy-loader-note').textContent,/tap Stop/);
 assert.match(turn().querySelector('.vy-loader-live').textContent,/tap Stop/,'the slow notice is announced');
 assert.match(turn().querySelector('.vy-loader-clock').textContent,/^1:0\d$/);

 // 5. Switching language mid-wait re-labels the loader.
 q('[data-lang="sw"]').click();await tick();
 assert.equal(label().textContent,'Kuweka kuratibu za mwisho…');
 assert.match(turn().querySelector('.vy-loader-note').textContent,/Simamisha/);
 assert.match(turn().querySelector('.vy-loader-tip').textContent,/^Ukisubiri/);
 q('[data-lang="en"]').click();await tick();

 // 6. Stop ends the loader at once: no loader parts left, no ticking afterwards.
 btn.click();await tick(30);
 const stopped=turn();
 assert.equal(stopped.classList.contains('is-pending'),false);
 assert.equal(stopped.querySelector('[class*="vy-loader"]'),null);
 await advance(5000);
 assert.equal(stopped.querySelector('[class*="vy-loader"]'),null,'the interval is cleared');

 // 7. A real answer replaces every loader part.
 mode='ok';shift=0;send('Is this maize healthy?');await tick(60);
 const answered=turn();
 assert.match(answered.textContent,/well-rotted manure/);
 assert.equal(answered.querySelector('[class*="vy-loader"]'),null);
 assert.equal(answered.querySelector('.vy-assistant-status').textContent,'VAYUMA TRIX AI');
 assert.equal(btn.classList.contains('is-generating'),false);

 const js=fs.readFileSync(path.join(__dirname,'../vayuma/frontend/js/ai-chat.js'),'utf8');
 for(const lang of ['en','sw'])assert.match(js,new RegExp(`\\n    ${lang}: \\{\\n      connect: '`),`loading copy exists for ${lang}`);
 assert.doesNotMatch(js,/\bsheng\b/i,'Sheng is retired from the chat');
 const css=fs.readFileSync(path.join(__dirname,'../vayuma/frontend/css/ai-chat.css'),'utf8');
 assert.match(css,/prefers-reduced-motion[\s\S]*\.vy-loader-label/,'loader motion is removed under reduced motion');
 console.log('ai_loading_dom: all checks passed');
 w.close();
})().catch(e=>{console.error(e);process.exit(1);});
