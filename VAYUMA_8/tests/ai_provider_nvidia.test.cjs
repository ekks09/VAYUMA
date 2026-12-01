// NVIDIA provider contract: request body, reasoning handling, retries/timeouts,
// GD photo compression and the single AI on/off switch. curl is replaced by a
// scripted mock, so no network call is ever made.
const {test}=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),os=require('node:os'),path=require('node:path'),{spawnSync}=require('node:child_process');
const root=path.resolve(__dirname,'../vayuma'),php=process.env.VAYUMA_PHP||'php';
function run(code,env={}){const r=spawnSync(php,['-d','display_errors=0','-r',code],{encoding:'utf8',env:{...process.env,...env}});assert.equal(r.status,0,r.stderr+r.stdout);return r.stdout;}

/** Copy provider + config into a temp tree with curl_* swapped for a scripted mock. */
function withProvider(fn){
  const d=fs.mkdtempSync(path.join(os.tmpdir(),'vayuma-provider-'));
  try{
    fs.mkdirSync(path.join(d,'lib/ai'),{recursive:true});fs.mkdirSync(path.join(d,'config'));
    fs.copyFileSync(path.join(root,'config/ai.php'),path.join(d,'config/ai.php'));
    const src=fs.readFileSync(path.join(root,'lib/ai/provider.php'),'utf8')
      .replace(/\bcurl_init\(/g,'mock_init(').replace(/\bcurl_setopt_array\(/g,'mock_opts(').replace(/\bcurl_exec\(/g,'mock_exec(')
      .replace(/\bcurl_errno\(/g,'mock_errno(').replace(/\bcurl_getinfo\(/g,'mock_info(').replace(/\bcurl_close\(/g,'mock_close(');
    fs.writeFileSync(path.join(d,'lib/ai/provider.php'),src);
    return fn(path.join(d,'lib/ai/provider.php'));
  }finally{fs.rmSync(d,{recursive:true,force:true});}
}
/** Run vayuma_ai_complete against scripted replies: [{http, body}|{errno}] in order. */
function complete(model,task,payload,replies,extraEnv={}){
  return withProvider(file=>{
    const code=`
      $GLOBALS['replies']=json_decode(getenv('REPLIES'),true); $GLOBALS['sent']=[]; $GLOBALS['cur']=null;
      function mock_init($u){return $u;}
      function mock_opts($c,$o){$GLOBALS['sent'][]=['body'=>json_decode($o[CURLOPT_POSTFIELDS],true),'timeout'=>$o[CURLOPT_TIMEOUT]];$GLOBALS['cur']=array_shift($GLOBALS['replies']);return true;}
      function mock_exec($c){$r=$GLOBALS['cur'];return isset($r['errno'])?false:json_encode($r['body']);}
      function mock_errno($c){return (int)($GLOBALS['cur']['errno']??0);}
      function mock_info($c,$i){return (int)($GLOBALS['cur']['http']??0);}
      function mock_close($c){}
      require ${JSON.stringify(file)};
      $res=vayuma_ai_complete(mysqli_init(), getenv('TASK'), json_decode(getenv('PAYLOAD'),true));
      echo json_encode(['res'=>$res,'sent'=>$GLOBALS['sent']]);`;
    return JSON.parse(run(code,{NVIDIA_API_KEY:'test-only-not-a-secret',NVIDIA_MODEL:model,TASK:task,PAYLOAD:JSON.stringify(payload),REPLIES:JSON.stringify(replies),...extraEnv}));
  });
}
const ok=(content,extra={})=>({http:200,body:{choices:[{finish_reason:'stop',message:{role:'assistant',content,...extra}}],usage:{prompt_tokens:10,completion_tokens:5}}});
const OMNI='nvidia/nemotron-3-nano-omni-30b-a3b-reasoning';
const photo='data:image/jpeg;base64,'+Buffer.from('jpeg-bytes').toString('base64');
const chatPayload={messages:[{role:'system',content:'You are VAYUMA TRIX AI.'},{role:'user',content:[{type:'text',text:'What is wrong with this leaf?'},{type:'image_url',image_url:{url:photo}}]}],temperature:0.2,max_tokens:2048,user_id:7};

test('omni reasoning model: non-streaming, capped tokens, small reasoning budget, photos inside messages[i].content',()=>{
  const {res,sent}=complete(OMNI,'chat',chatPayload,[ok('Looks like early blight.')]);
  assert.equal(res.ok,true);assert.equal(res.text,'Looks like early blight.');assert.equal(sent.length,1);
  const b=sent[0].body;
  assert.equal(b.model,OMNI);assert.equal(b.stream,false);assert.equal(b.max_tokens,2048);assert.equal(b.reasoning_budget,512);
  assert.deepEqual(b.chat_template_kwargs,{enable_thinking:true});
  assert.deepEqual(b.messages[1].content[1],{type:'image_url',image_url:{url:photo}});
  assert.ok(sent[0].timeout<=45&&sent[0].timeout>=40,'whole-call deadline from config');
  // Structured tasks keep room for the answer after the reasoning.
  const plan=complete(OMNI,'daily_plan',{system:'s',user:'u',max_tokens:700},[ok('[]')]).sent[0].body;
  assert.equal(plan.max_tokens,700+512);assert.equal(plan.reasoning_budget,512);
});

test('other models: no reasoning_budget, max_tokens never above 2048',()=>{
  const {sent}=complete('meta/llama-3.1-70b-instruct','chat',{...chatPayload,max_tokens:9000},[ok('Hi')]);
  const b=sent[0].body;assert.equal(b.stream,false);assert.equal(b.max_tokens,2048);assert.equal(b.reasoning_budget,undefined);assert.equal(b.chat_template_kwargs,undefined);
  const env=complete(OMNI,'chat',chatPayload,[ok('Hi')],{NVIDIA_REASONING_BUDGET:'256'}).sent[0].body;assert.equal(env.reasoning_budget,256);
});

test('only choices[0].message.content is shown: reasoning fields and <think> traces never leak',()=>{
  let r=complete(OMNI,'chat',chatPayload,[ok('Water at the base in the morning.',{reasoning_content:'SECRET CHAIN',reasoning:'SECRET CHAIN'})]).res;
  assert.equal(r.text,'Water at the base in the morning.');
  r=complete(OMNI,'chat',chatPayload,[ok('<think>SECRET CHAIN of thought</think>\n\nPlant after the first rains.')]).res;assert.equal(r.text,'Plant after the first rains.');
  r=complete(OMNI,'chat',chatPayload,[ok('SECRET opened in template</think>Use certified seed.')]).res;assert.equal(r.text,'Use certified seed.');
  for(const x of [r]) assert.doesNotMatch(JSON.stringify(x),/SECRET/);
});

test('reasoning that uses the whole budget gets one direct-answer retry, never the raw reasoning',()=>{
  const cut={http:200,body:{choices:[{finish_reason:'length',message:{content:'<think>SECRET still thinking',reasoning_content:'SECRET'}}]}};
  const {res,sent}=complete(OMNI,'daily_plan',{system:'s',user:'u',max_tokens:700},[cut,ok('[{"title":"Scout for fall armyworm","why":"Maize at 3 weeks."}]')]);
  assert.equal(res.ok,true);assert.match(res.text,/fall armyworm/);assert.equal(sent.length,2);
  assert.deepEqual(sent[1].body.chat_template_kwargs,{enable_thinking:false});assert.equal(sent[1].body.reasoning_budget,undefined);assert.equal(sent[1].body.max_tokens,700);
  const both=complete(OMNI,'chat',chatPayload,[cut,cut]);assert.equal(both.res.ok,false);assert.equal(both.res.status,'validation_failed');assert.equal(both.res.text,null);assert.equal(both.sent.length,2);
});

test('timeouts are not retried; 5xx retried once; 429 and 4xx never',()=>{
  let x=complete(OMNI,'chat',chatPayload,[{errno:28},ok('late')]);assert.equal(x.res.status,'timeout');assert.equal(x.sent.length,1);
  x=complete(OMNI,'chat',chatPayload,[{http:502,body:{}},ok('second try')]);assert.equal(x.res.ok,true);assert.equal(x.sent.length,2);
  x=complete(OMNI,'chat',chatPayload,[{http:503,body:{}},{http:503,body:{}},ok('never')]);assert.equal(x.res.status,'provider_error');assert.equal(x.sent.length,2);
  x=complete(OMNI,'chat',chatPayload,[{http:429,body:{}},ok('never')]);assert.equal(x.res.error_code,'http_429');assert.equal(x.sent.length,1);
  // With the fallback switched off, a 4xx is final (never retried as-is).
  x=complete(OMNI,'chat',chatPayload,[{http:400,body:{error:'bad'}},ok('never')],{NVIDIA_FALLBACK_MODEL:'0'});assert.equal(x.res.error_code,'http_400');assert.equal(x.sent.length,1);
  // 401 (key rejected) never switches model.
  x=complete(OMNI,'chat',chatPayload,[{http:401,body:{detail:'Authentication failed'}},ok('never')]);assert.equal(x.res.error_code,'http_401');assert.equal(x.sent.length,1);
  x=complete(OMNI,'chat',chatPayload,[{errno:7},ok('reconnected')]);assert.equal(x.res.ok,true);assert.equal(x.sent.length,2);
});

test('uploaded photos are GD-compressed to a JPEG data URL before sending',()=>{
  const helper=path.join(root,'lib/ai/attachments.php');
  const code=`require ${JSON.stringify(helper)};
    $f=tempnam(sys_get_temp_dir(),'vyimg'); $im=imagecreatetruecolor(3000,1500); imagesavealpha($im,true);
    imagefill($im,0,0,imagecolorallocatealpha($im,0,128,0,60)); imagepng($im,$f); imagedestroy($im);
    $url=vayuma_ai_image_data_url($f,'image/png'); unlink($f);
    $raw=base64_decode(substr($url,strlen('data:image/jpeg;base64,'))); $size=getimagesizefromstring($raw);
    echo json_encode(['prefix'=>substr($url,0,23),'w'=>$size[0],'h'=>$size[1],'mime'=>$size['mime'],'missing'=>vayuma_ai_image_data_url('/nope/missing.jpg','image/jpeg')]);`;
  const r=JSON.parse(run(code));
  assert.equal(r.prefix,'data:image/jpeg;base64,');assert.equal(r.mime,'image/jpeg');assert.equal(r.w,1280);assert.equal(r.h,640);assert.equal(r.missing,null);
  const api=fs.readFileSync(path.join(root,'ai_chat_api.php'),'utf8');assert.match(api,/vayuma_ai_image_data_url\(\$attPath, \$att\['mime'\]\)/);
});

test('one AI switch: unset flag + key = on, 0 = off, odd values and missing key fail closed',()=>{
  const helper=path.join(root,'lib/ai/enabled.php');const code=`require ${JSON.stringify(helper)}; echo json_encode(vayuma_ai_external_enabled());`;
  const base={NVIDIA_API_KEY:'test-only-not-a-secret',NVIDIA_MODEL:OMNI};
  assert.equal(JSON.parse(run(code,{...base,VAYUMA_AI_EXTERNAL_ENABLED:''})),true);
  assert.equal(JSON.parse(run(code,{...base,VAYUMA_AI_EXTERNAL_ENABLED:'1'})),true);
  assert.equal(JSON.parse(run(code,{...base,VAYUMA_AI_EXTERNAL_ENABLED:'0'})),false);
  // Common dashboard spellings work; only explicit "off" words disable AI.
  for(const v of ['yes','true','TRUE','on',' 1 ','"1"'])assert.equal(JSON.parse(run(code,{...base,VAYUMA_AI_EXTERNAL_ENABLED:v})),true,v);
  for(const v of ['false','no','off','OFF'])assert.equal(JSON.parse(run(code,{...base,VAYUMA_AI_EXTERNAL_ENABLED:v})),false,v);
  assert.equal(JSON.parse(run(code,{VAYUMA_AI_EXTERNAL_ENABLED:'1',NVIDIA_API_KEY:'',NVIDIA_MODEL:OMNI})),false);
  // A bad NVIDIA_MODEL falls back to the default model instead of switching AI off.
  assert.equal(JSON.parse(run(code,{...base,NVIDIA_MODEL:'bad model; rm'})),true);
  const cfg=f=>JSON.parse(run(`echo json_encode((require ${JSON.stringify(path.join(root,'config/ai.php'))}));`,f));
  assert.equal(cfg({NVIDIA_MODEL:'bad model; rm'}).model,OMNI);
  // Pasted quotes / spaces / "Bearer " are cleaned; the key never keeps them.
  const c=cfg({NVIDIA_API_KEY:'  "Bearer nvapi-abc123"\n',NVIDIA_MODEL:"'meta/llama-3.3-70b-instruct' "});
  assert.equal(c.api_key,'nvapi-abc123');assert.equal(c.model,'meta/llama-3.3-70b-instruct');
  assert.equal(cfg({}).fallback_model,'meta/llama-3.3-70b-instruct');assert.equal(cfg({NVIDIA_FALLBACK_MODEL:'0'}).fallback_model,'');
  // Default model when NVIDIA_MODEL is unset.
  assert.equal(JSON.parse(run(`echo json_encode((require ${JSON.stringify(path.join(root,'config/ai.php'))})['model']);`,{NVIDIA_MODEL:''})),OMNI);
  for(const f of ['lib/farm_daily_plan.php','lib/ai_suggestion_service.php','lib/ai_advisor.php','intelligence.php','includes/recommendations_drawer.php','ai_chat_api.php']){
    const s=fs.readFileSync(path.join(root,f),'utf8');assert.match(s,/vayuma_ai_external_enabled\(\)/,f);assert.doesNotMatch(s,/getenv\('VAYUMA_AI_EXTERNAL_ENABLED'\)/,f);
  }
});

test('chat failures return a clean, retryable message; the Stop button can never stay frozen',()=>{
  const api=fs.readFileSync(path.join(root,'ai_chat_api.php'),'utf8');
  assert.match(api,/took too long to answer\. Please try again\./);assert.match(api,/'retryable'=>/);assert.doesNotMatch(api,/'error'=>\$chatResult\[/);
  const js=fs.readFileSync(path.join(root,'frontend/js/ai-chat.js'),'utf8');
  assert.match(js,/REQUEST_TIMEOUT_MS = 75000/);
  const stop=js.slice(js.indexOf('function stopGenerating()'),js.indexOf('/** Send one question.'));
  assert.ok(stop.indexOf('setGenerating(false)')<stop.indexOf('c.abort()'),'button resets before anything that could throw');
  assert.match(stop,/try \{ if \(ctx\) finalizeAssistantTurn/);assert.match(stop,/uploadWait\.cancelled = true/);
  assert.match(js,/if \(oldStatus\) oldStatus\.replaceWith\(status\)/);
});

test('missing ai_daily_usage table self-heals or falls back to a session cap; other DB errors still fail closed',()=>{
  const helper=path.join(root,'includes/nvidia_advisor.php');
  const code=`require ${JSON.stringify(helper)};
    class St {public $affected_rows=1; function bind_param($t,&...$a){} function execute(){return true;} function close(){}}
    class Missing { public $errno=0; public $created=false; public $canCreate; function __construct($c){$this->canCreate=$c;}
      function prepare($q){ if(!$this->created) throw new mysqli_sql_exception("Table 'ai_daily_usage' doesn't exist",1146); return new St(); }
      function query($q){ if(!$this->canCreate) throw new mysqli_sql_exception('denied',1142); $this->created=true; return true; } }
    class Other { function prepare($q){ throw new mysqli_sql_exception('gone away',2006); } }
    session_start();
    $healed=new Missing(true); $out=['healed'=>vayuma_reserve_ai_request($healed,7),'created'=>$healed->created];
    $noPriv=new Missing(false); $caps=[]; for($i=0;$i<201;$i++) $caps[]=vayuma_reserve_ai_request($noPriv,7);
    $out['cap_first']=$caps[0]; $out['cap_200']=$caps[199]; $out['cap_201']=$caps[200]; $out['other']=vayuma_reserve_ai_request(new Other(),7);
    echo json_encode($out);`;
  assert.deepEqual(JSON.parse(run(code)),{healed:true,created:true,cap_first:true,cap_200:true,cap_201:false,other:false});
  // Schema/permission errors on an existing table (FK 1452, INSERT denied 1142) use the session cap instead of blocking AI.
  const fk=`require ${JSON.stringify(helper)};
    class Fk { public $errno=0; function prepare($q){ throw new mysqli_sql_exception('Cannot add or update a child row',1452); } }
    session_start(); $o=[]; for($i=0;$i<201;$i++) $o[]=vayuma_reserve_ai_request(new Fk(),7); echo json_encode([$o[0],$o[199],$o[200]]);`;
  assert.deepEqual(JSON.parse(run(fk)),[true,true,false]);
});

test('legacy NVIDIA helper strips reasoning and budgets omni thinking',()=>{
  const helper=path.join(root,'includes/nvidia_advisor.php');
  const r=JSON.parse(run(`require ${JSON.stringify(helper)}; echo json_encode([vayuma_nvidia_answer(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'<think>SECRET</think>Mulch now.']]]]),vayuma_nvidia_answer(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'<think>SECRET']]]]),vayuma_nvidia_payload('${OMNI}','q','en','')]);`));
  assert.equal(r[0],'Mulch now.');assert.equal(r[1],null);assert.equal(r[2].stream,false);assert.equal(r[2].reasoning_budget,512);assert.equal(r[2].max_tokens,2048);
});

test('model rejected (400/404): one text-only retry with the fallback model, photos described not sent',()=>{
  for(const http of [400,404]){
    const {res,sent}=complete(OMNI,'chat',chatPayload,[{http,body:{detail:'Function not found for account'}},ok('Answer from fallback')]);
    assert.equal(res.ok,true);assert.equal(res.text,'Answer from fallback');assert.equal(sent.length,2);
    assert.equal(sent[0].body.model,OMNI);assert.equal(sent[1].body.model,'meta/llama-3.3-70b-instruct');
    assert.equal(sent[1].body.reasoning_budget,undefined);assert.equal(sent[1].body.stream,false);
    assert.equal(typeof sent[1].body.messages[1].content,'string');assert.match(sent[1].body.messages[1].content,/What is wrong with this leaf\?[\s\S]*photo/);
  }
  // Fallback is used once only; vision_interpret never falls back.
  let x=complete(OMNI,'chat',chatPayload,[{http:404,body:{}},{http:404,body:{}},ok('never')]);assert.equal(x.res.ok,false);assert.equal(x.sent.length,2);
  x=complete(OMNI,'vision_interpret',chatPayload,[{http:404,body:{}},ok('never')],{NVIDIA_VISION_MODEL:OMNI});assert.equal(x.sent.length,1);
});
