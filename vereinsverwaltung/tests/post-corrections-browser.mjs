import fs from 'node:fs';
const f=JSON.parse(fs.readFileSync(0,'utf8'));const{chromium}=await import(process.env.PLAYWRIGHT_MODULE);const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true});
let checks=0,posts=0,states=0;const check=(ok,label)=>{if(!ok)throw new Error(label);checks++;console.log('PASS '+label);};
try{
 for(const app of['root','manager'])for(const javascript of[true,false]){
  const flow=app+'-'+(javascript?'js':'basic'),target=f.corrections[flow];const c=await browser.newContext({javaScriptEnabled:javascript,hasTouch:true,viewport:{width:390,height:1000}});const external=[],errors=[];await c.route('**/*',r=>new URL(r.request().url()).origin===f.origin?r.continue():(external.push(r.request().url()),r.abort()));const p=await c.newPage();p.on('pageerror',e=>errors.push(e.message));p.on('request',r=>{if(r.method()==='POST')posts++;});
  await p.goto(f.origin+'/own-test-enter?app='+app);const url=f.origin+(app==='manager'?'/vereinsverwaltung/':'/')+'?'+new URLSearchParams({view:'social',section:'library',q:'Own correction browser',channel:'facebook',page:target.page});await p.goto(url);await p.waitForLoadState('load');
  const panel=()=>p.locator('[data-post-correction="'+target.id+'"]');const form=()=>panel().locator('form').filter({has:p.locator('[name=correction_text]')});
  await panel().locator(':scope > summary').tap();check(await form().locator('[name=correction_text]').inputValue()===target.caption,'actual '+flow+' editor starts from the selected published original');const originalKey=await form().locator('[name=correction_key]').inputValue();const body=target.caption+'\nOwn actual corrected '+flow;await form().locator('[name=correction_text]').fill(body);
  for(const width of[1440,820,390,320])for(const scale of[1,2]){states++;await p.setViewportSize({width,height:1000});await p.evaluate(s=>document.documentElement.style.fontSize=s===2?'200%':'100%',scale);check(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'actual correction page fits '+flow+'/'+width+'/'+scale);check(await form().getByRole('button',{name:'Text ändern',exact:true}).evaluate(b=>b.getBoundingClientRect().height>=44),'actual correction keeps touch action '+flow+'/'+width+'/'+scale);check(await form().locator('[name=correction_confirm]').evaluate(b=>b.closest('label').getBoundingClientRect().height>=44&&parseFloat(getComputedStyle(b.closest('label')).fontSize)>=16),'actual confirmation has a readable full touch label '+flow+'/'+width+'/'+scale);}
  await p.setViewportSize({width:390,height:1000});await p.evaluate(()=>document.documentElement.style.fontSize='100%');const before=posts;await form().getByRole('button',{name:'Text ändern',exact:true}).tap();check(posts===before&&await form().locator('[name=correction_text]').inputValue()===body,'unchecked actual confirmation preserves text and sends no correction '+flow);await form().locator('[name=correction_confirm]').check();
  if(flow==='root-basic'){
   await form().locator('[name=correction_fingerprint]').evaluate(n=>n.value='f'.repeat(64));await Promise.all([p.waitForNavigation({waitUntil:'load'}),form().getByRole('button',{name:'Text ändern',exact:true}).tap()]);check(await form().locator('[name=correction_text]').inputValue()===body&&await form().locator('[name=correction_key]').inputValue()===originalKey,'actual stale original keeps exact human text and original intention without publication');
   await Promise.all([p.waitForNavigation({waitUntil:'load'}),form().getByRole('button',{name:'Originalstand übernehmen',exact:true}).tap()]);check(await form().locator('[name=correction_text]').inputValue()===body&&await form().locator('[name=correction_key]').inputValue()!==originalKey&&!await form().locator('[name=correction_confirm]').isChecked(),'explicit current-original refresh preserves text and requires renewed confirmation');await form().locator('[name=correction_confirm]').check();
  }
  if(flow==='root-js')await c.request.get(f.origin+'/own-test-mode?mode=lost');
  // A tap can finish before the browser has even started the POST.
  // Tie the replay to this exact submission, including on full-page navigation.
  const send=form().getByRole('button',{name:'Text ändern',exact:true});
  const key=await form().locator('[name=correction_key]').inputValue();
  await send.evaluate(b=>b.scrollIntoView({block:'center'}));
  const [request]=await Promise.all([
   p.waitForRequest(r=>r.method()==='POST'&&r.postDataBuffer()?.includes(Buffer.from(key))),
   javascript?Promise.resolve():p.waitForNavigation({waitUntil:'load'}),
   send.tap()
  ]);
  const accepted={url:request.url(),data:request.postDataBuffer(),type:request.headers()['content-type']};
  check(key.length>0&&accepted.data.includes(Buffer.from(target.id)),'exact correction and object submitted '+flow);
  await panel().locator('[data-post-correction-status]').waitFor({state:'attached'});
  if(!await panel().evaluate(n=>n.open))await panel().locator(':scope > summary').tap();
  if(flow==='root-js'){check((await panel().locator('[data-post-correction-status]').innerText())==='Ergebnis unklar','accepted lost provider response shows uncertain actual original');await c.request.get(f.origin+'/own-test-mode?mode=normal');await panel().getByRole('button',{name:'Ergebnis prüfen',exact:true}).tap();await p.waitForFunction(id=>document.querySelector('[data-post-correction="'+id+'"] [data-post-correction-status]')?.textContent==='Facebook bestätigt',target.id);}
  else {const status=await panel().locator('[data-post-correction-status]').innerText();if(status!=='Facebook bestätigt')console.log('Own actual correction diagnostic',flow,status,await panel().innerText());check(status==='Facebook bestätigt','actual '+flow+' change has independent provider confirmation');}
  check(new URL(p.url()).searchParams.get('page')===String(target.page)&&new URL(p.url()).searchParams.get('q')==='Own correction browser','actual '+flow+' correction preserves exact library filter and page');
  const replay=await c.request.post(accepted.url,{data:accepted.data,headers:{'content-type':accepted.type,Origin:f.origin}});check(replay.status()===200,'exact accepted HTTP replay returns its existing correction '+flow);
  await p.goto(url);await p.waitForLoadState('load');await panel().locator(':scope > summary').tap();check(await form().locator('[name=correction_text]').inputValue()===body&&await form().locator('[name=correction_key]').inputValue()!==originalKey,'actual '+flow+' next correction uses saved text and a new identity');
  if(flow==='root-js'){
   const final=body+'\nSecond exact acknowledged correction';await form().locator('[name=correction_text]').fill(final);await form().locator('[name=correction_confirm]').check();const retryKey=await form().locator('[name=correction_key]').inputValue();let lost=false;await p.route('**/*',async r=>{if(!lost&&r.request().method()==='POST'){lost=true;const response=await r.fetch();check(response.status()===200,'actual own post correction commits before lost HTTP acknowledgement');await r.abort('failed');}else await r.fallback();});
   await form().getByRole('button',{name:'Text ändern',exact:true}).tap();await p.waitForFunction(()=>document.querySelector('#notice')?.classList.contains('error'));check(lost&&await form().locator('[name=correction_text]').inputValue()===final&&await form().locator('[name=correction_key]').inputValue()===retryKey,'accepted lost HTTP response retains exact human correction and retry identity');await p.unroute('**/*');await form().getByRole('button',{name:'Text ändern',exact:true}).tap();await p.waitForFunction(id=>document.querySelector('[data-post-correction="'+id+'"] [data-post-correction-status]')?.textContent==='Facebook bestätigt',target.id);
  }
  if(process.env.DVM_BROWSER_ARTIFACT_DIR){fs.mkdirSync(process.env.DVM_BROWSER_ARTIFACT_DIR,{recursive:true,mode:0o700});await p.setViewportSize({width:320,height:1000});await p.evaluate(()=>document.documentElement.style.fontSize='200%');if(!await panel().evaluate(n=>n.open))await panel().locator(':scope > summary').tap();await panel().screenshot({path:process.env.DVM_BROWSER_ARTIFACT_DIR+'/facebook-correction-'+flow+'.png'});}
  check(external.length===0&&errors.length===0,'actual '+flow+' correction has no external browser request or script error');await c.close();
 }
 console.log(JSON.stringify({suite:'post-corrections-browser',checks,posts,viewport_states:states,external_actions:0}));
}finally{await browser.close();}
