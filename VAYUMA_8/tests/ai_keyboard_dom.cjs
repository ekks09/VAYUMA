// Simulated VisualViewport and keyboard events; real device keyboard behaviour still needs device testing.
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const {JSDOM}=require('jsdom');
const source=fs.readFileSync(path.join(__dirname,'../vayuma/frontend/js/ai-chat.js'),'utf8');
function setup({coarse=false}={}){
 const dom=new JSDOM('<!doctype html><html lang="en"><head><meta name="vayuma-ai-csrf" content="token"></head><body></body></html>',{url:'https://example.test/',runScripts:'outside-only',pretendToBeVisual:true});
 const w=dom.window,d=w.document,events={},sent=[];Object.defineProperty(w,'innerWidth',{value:390,writable:true});
 w.matchMedia=q=>({matches:q==='(pointer: coarse)'?coarse:q==='(pointer: fine)'?!coarse:false,addEventListener(){},removeEventListener(){}});
 const viewport={width:390,height:800,offsetTop:0,offsetLeft:0,addEventListener(n,fn){events[n]=fn;}};
 Object.defineProperty(w,'visualViewport',{value:viewport});w.HTMLElement.prototype.scrollIntoView=function(){};
 w.fetch=async(_,opts)=>{const data=JSON.parse(opts.body);if(!data.action)sent.push(data);return {ok:true,json:async()=>({success:true,answer:'ok',conversations:[],crops:[]})};};
 w.eval(source);return {dom,w,d,events,viewport,sent};
}
(async()=>{
 // Drawer: viewport vars track the visual viewport; keyboard keeps the newest content in view.
 {const {dom,w,d,events,viewport}=setup();
 d.querySelector('.vayuma-ai-fab').click();const overlay=d.querySelector('.vy-chat-overlay'),stream=d.querySelector('#vy-chat-stream');
 assert.equal(d.body.classList.contains('vy-chat-open'),true);assert.equal(overlay.style.getPropertyValue('--vy-vv-height'),'800px');
 Object.defineProperty(stream,'scrollHeight',{value:1200,configurable:true});stream.scrollTop=100;
 d.querySelector('#vy-prompt-input').focus();viewport.height=480;viewport.offsetTop=16;events.resize();
 assert.equal(overlay.style.getPropertyValue('--vy-vv-height'),'480px');assert.equal(overlay.style.getPropertyValue('--vy-vv-top'),'16px');assert.equal(stream.scrollTop,1200);
 viewport.offsetTop=5;events.scroll();assert.equal(overlay.style.getPropertyValue('--vy-vv-top'),'5px');
 w.innerWidth=1000;w.dispatchEvent(new w.Event('resize'));assert.equal(overlay.style.getPropertyValue('--vy-vv-height'),'');
 d.querySelector('.vy-chat-close').click();assert.equal(overlay.hidden,true);assert.equal(d.body.classList.contains('vy-chat-open'),false);dom.window.close();}
 // Fine pointer: Enter sends, Shift+Enter does not.
 {const {dom,w,d,sent}=setup({coarse:false});d.querySelector('.vayuma-ai-fab').click();const input=d.querySelector('#vy-prompt-input');
 assert.equal(input.getAttribute('enterkeyhint'),'send');assert.equal(input.maxLength,8000);assert.equal(input.rows,1);
 input.value='line';input.dispatchEvent(new w.Event('input',{bubbles:true}));
 const shift=new w.KeyboardEvent('keydown',{key:'Enter',shiftKey:true,bubbles:true,cancelable:true});input.dispatchEvent(shift);assert.equal(shift.defaultPrevented,false);
 const enter=new w.KeyboardEvent('keydown',{key:'Enter',bubbles:true,cancelable:true});input.dispatchEvent(enter);assert.equal(enter.defaultPrevented,true);
 await new Promise(r=>setTimeout(r,20));assert.equal(sent.length,1);assert.equal(sent[0].question,'line');dom.window.close();}
 // Coarse pointer: Enter is a newline; Send submits and the keyboard is retracted.
 {const {dom,w,d,sent}=setup({coarse:true});d.querySelector('.vayuma-ai-fab').click();const input=d.querySelector('#vy-prompt-input');
 assert.equal(input.getAttribute('enterkeyhint'),'enter');input.focus();input.value='touch question';input.dispatchEvent(new w.Event('input',{bubbles:true}));
 const enter=new w.KeyboardEvent('keydown',{key:'Enter',bubbles:true,cancelable:true});input.dispatchEvent(enter);assert.equal(enter.defaultPrevented,false);
 await new Promise(r=>setTimeout(r,20));assert.equal(sent.length,0);
 d.querySelector('#vy-send-btn').click();assert.notEqual(d.activeElement,input);
 await new Promise(r=>setTimeout(r,20));assert.equal(sent.length,1);assert.equal(sent[0].question,'touch question');dom.window.close();}
 console.log('PASS synthetic keyboard resize, scrolling, desktop cleanup, Enter policy by pointer type and close');
})().catch(e=>{console.error(e);process.exitCode=1});
