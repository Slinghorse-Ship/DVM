import fs from 'node:fs';
const f=JSON.parse(fs.readFileSync(0,'utf8'));
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE);
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE,headless:true,args:['--no-sandbox','--disable-dev-shm-usage']});
let checks=0,posts=0,states=0;
const check=(ok,label)=>{if(!ok)throw new Error(label);checks++;};
const url=(extra={})=>f.origin+'/vereinsverwaltung/?'+new URLSearchParams({view:'settings',tab:'roles',...extra});
async function client(js,role='admin'){
 const c=await browser.newContext({viewport:{width:390,height:1000},hasTouch:true,javaScriptEnabled:js});await c.route('**/*',r=>new URL(r.request().url()).origin===f.origin?r.continue():r.abort('blockedbyclient'));const p=await c.newPage();p.on('request',r=>{if(r.method()==='POST')posts++;});p.on('dialog',d=>d.type()==='beforeunload'?d.accept():d.dismiss());await p.goto(f.origin+'/own-test-enter?role='+role);return{c,p};
}
const section=(p,op)=>p.locator('[data-role-compose="'+op+'"]');
const field=(s,k)=>s.locator('[name="role_input['+k+']"]');
async function submit(p,s,intent){
 const button=s.locator('button[name=role_intent][value="'+intent+'"]').first();
 await button.evaluate(node=>node.dataset.testPreviousForm='1');
 const [r]=await Promise.all([p.waitForResponse(r=>r.request().method()==='POST'&&r.url().includes('/vereinsverwaltung/')),button.tap()]);
 await p.waitForFunction(()=>!document.querySelector('[data-test-previous-form]'));
 await p.waitForLoadState('domcontentloaded');
 await p.waitForFunction(()=>!document.getElementById('main')?.hasAttribute('aria-busy'));
 return r.status();
}
async function save(p,op){
 const s=section(p,op);
 let status=await submit(p,s,'preview');
 if(status===409&&await s.locator('[value=current]').count())status=await submit(p,s,'current');
 check(status===200&&await s.locator('[data-role-review]').isVisible()&&await s.locator('[data-role-accept]').count()===1,op+' separate review '+status+' '+(await s.getByRole('alert').allTextContents()).join(' '));
 const key=await s.locator('[name=role_key]').inputValue();
 await s.locator('[name=role_approved]').check();
 await submit(p,s,'accept');
 await p.locator('[data-role-original="'+key+'"]').waitFor();
 const r=await p.request.get(url({role_original:key}));
 const result=await r.json();
 check(r.status()===200&&result.operation===op&&result.request_key===key&&result.approved===true,op+' exact accepted original');
 return result;
}
async function fit(p,s,width,scale){
 await p.setViewportSize({width,height:1000});
 await p.evaluate(scale=>document.documentElement.style.fontSize=scale===2?'200%':'',scale);
 states++;
 check(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'no horizontal scroll '+width+'/'+scale);
 check((await s.locator('[value=preview]').boundingBox()).height>=44,'touch height '+width+'/'+scale);
}
async function stale(p,op,old,version,extra){
 const csrf=await section(p,op).locator('[name=csrf]').first().inputValue();
 const r=await p.request.post(p.url(),{form:{csrf,...old}});
 const html=await r.text();
 check(r.status()===422&&html.includes('data-role-compose="'+op+'"'),op+' old form is rejected and retained');
 const draft=html.split('data-role-compose="'+op+'"')[1].split('</form>')[0];
 check(draft.includes('name="role_input[version]" value="'+version+'"')&&draft.includes(extra),op+' stale fields and version remain in correct editor');
 const id=draft.match(/data-role-draft="([a-f0-9]{32})"/)[1],back=p.url(),editor=section(p,op);
 await p.goto(url({role_draft:id}));
 const status=await submit(p,editor,'preview');
 check(status===409&&!await editor.locator('[data-role-accept]').count()&&await editor.locator('[value=current]').count()===1,op+' stale version refused '+status);
 await submit(p,editor,'discard');await p.goto(back);
}
try{
 for(const [i,js]of[true,false].entries()){
  const {c,p}=await client(js);const errors=[];p.on('pageerror',e=>errors.push(e.message));p.setDefaultTimeout(10000);
  const user=f.data.locked[i],office=f.data.offices[i],open=()=>p.goto(url({role_user:user}));
  const board=section(p,'board-grant'),assignment=section(p,'role-assign');
  await open();
  const vote=board.locator('select[name="role_input[enabled]"]');
  check(await board.count()===1&&await vote.isDisabled()&&await vote.inputValue()==='0','locked withdrawal cannot enable vote');
  check(await field(assignment,'role').isDisabled()&&await assignment.locator('[value=preview]').isDisabled(),'locked assignment disabled');
  check(await field(board,'office').locator('option').count()===2&&await field(board,'office').inputValue()===office,'only keep or remove office');
  const evidence=p.locator('summary').filter({hasText:'Gespeicherte Vorstandsprüfung'}).locator('..');
  await evidence.locator(':scope > summary').tap();
  const record=await evidence.locator('dd').allTextContents();
  check(record[0]===office&&record[1]?.trim()&&/^\d{4}-\d{2}-\d{2}T/.test(record[2])&&Number.isFinite(Date.parse(record[2])),'stored office confirmation, checking account and time');
  for(const width of[320,390,820])for(const scale of[1,2])await fit(p,board,width,scale);
  await p.setViewportSize({width:390,height:1000});await p.evaluate(()=>document.documentElement.style.fontSize='');
  const withdraw=await save(p,'board-grant');
  check(withdraw.result.state.board.version===2&&withdraw.result.state.board.enabled===0&&withdraw.result.state.board.office===office,'withdrawal retains original office');
  await open();
  await stale(p,'board-grant',{action:'admission-grant',user_id:user,version:'1',office,enabled:'0'},1,'value="'+office+'" selected');
  for(const [who,enabled,position,reason]of[[user,'1',office,'Bei gesperrtem Konto'],[user,'0','1. Vorstand','Bei gesperrtem Konto'],[f.data.foreign,'0',office,'Eigenes Konto auswählen']]){
   await open();
   const form=await board.locator('form[data-native-role-editor]').evaluate(n=>Object.fromEntries(new FormData(n)));
   const res=await c.request.post(p.url(),{form:{...form,role_intent:'preview','role_input[user]':who,'role_input[enabled]':enabled,'role_input[office]':position}});
   const html=await res.text();
   check(res.status()===422&&html.includes(reason)&&!html.includes('data-role-accept'),reason+' '+res.status());
   await p.goto(url({role_draft:form.role_draft,role_user:user}));
   await submit(p,board,'discard');
  }
  await open();check(await field(board,'version').inputValue()==='2'&&await vote.isDisabled(),'rejected attempts preserve version');
  await field(board,'office').selectOption('');
  const removal=await save(p,'board-grant');
  check(removal.result.state.board.version===3&&removal.result.state.board.office===''&&removal.result.state.board.enabled===0,'office removed explicitly');
  await open();check(await vote.isDisabled()&&await field(assignment,'role').isDisabled(),'account stays locked after removal');
  await p.goto(url({role_user:f.data.replacement[i]}));await field(board,'office').selectOption(office);await field(board,'enabled').selectOption('1');
  const next=await save(p,'board-grant');
  check(next.result.state.board.version===1&&next.result.state.board.enabled===1&&next.result.state.board.office===office,'only confirmed active replacement');
  check(!errors.length,'no browser errors');await c.close();
 }
 const limited=await client(false,'reader');await limited.p.goto(url({role_user:f.data.locked[0]}));check(!await section(limited.p,'board-grant').count(),'member reader cannot edit office');await limited.c.close();
 console.log(JSON.stringify({browser_checks:checks,actual_form_posts:posts,viewport_states:states,external_actions:0}));
}finally{await browser.close();}
