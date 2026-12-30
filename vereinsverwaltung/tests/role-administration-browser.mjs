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
async function selectRole(p,s){
 await s.locator('[name="role_choice[role_pick_q]"]').fill('Own assigned role');
 await submit(p,s,'browse');
 await field(s,'role').selectOption(f.data.role);
}
try{
 for(const [i,js]of[true,false].entries()){
  const {c,p}=await client(js);const errors=[];p.on('pageerror',e=>errors.push(e.message));
  p.setDefaultTimeout(10000);
  const query={roles_q:'Own searchable role',role_users_q:'own-role-person-'};
  const roles=p.locator('[data-role-summary]'),people=p.locator('[data-role-user-summary]');
  await p.goto(url(query));
  const names=()=>roles.locator('h3').allTextContents(),accounts=()=>people.locator('strong').allTextContents();
  const first=await names(),users=await accounts();
  check(first.length===25&&users.length===25,'native first role and account pages have 25 items each');
  const next=async(label,key)=>{
   const link=p.locator('.manager-pager[aria-label="'+label+'"] [rel=next]');
   await link.evaluate(a=>a.scrollIntoView({block:'center',inline:'nearest'}));
   const href=await link.getAttribute('href');
   check(new URL(href,p.url()).searchParams.get(key)==='2',label+' targets the exact second page');
   const [response]=await Promise.all([
    p.waitForResponse(r=>r.request().method()==='GET'&&new URL(r.url()).searchParams.get(key)==='2'),
    js?Promise.resolve():p.waitForNavigation({waitUntil:'load'}),
    link.tap()
   ]);
   check(response.status()===200,label+' page accepted by controller');
   await response.finished();
   await p.waitForURL(u=>u.searchParams.get(key)==='2');
   await p.waitForFunction(key=>key==='roles_page'?document.querySelectorAll('[data-role-summary]').length===2:document.querySelectorAll('[data-role-user-summary]').length===3,key);
  };
  await next('Rollenseite','roles_page');
  check(await roles.count()===2&&[...first,...await names()].sort().join('|')===Array.from({length:27},(_,j)=>'Own searchable role '+String(j).padStart(2,'0')).join('|'),'all 27 exact owned roles once');
  await p.goto(url(query));await next('Kontenseite','role_users_page');
  check(await people.count()===3&&[...users,...await accounts()].sort().join('|')===Array.from({length:28},(_,j)=>'own-role-person-'+j).sort().join('|'),'all 28 exact owned accounts once');
  await p.goto(url({...query,roles_page:'2',role_users_page:'2'}));
  check(await roles.count()===2&&await people.count()===3,'both direct pages');
  await p.goto(url({roles_q:'%_!'}));check(await roles.count()===1&&(await roles.innerText()).includes('Literal %_!'),'literal search');
  const user=f.data.users[i],open=()=>p.goto(url({role_user:user})),s=section(p,'role-assign'),board=section(p,'board-grant');
  await open();
  check(await field(s,'version').inputValue()==='0','unassigned account starts at zero');
  check(await p.evaluate(()=>document.querySelector('#role-account').compareDocumentPosition(document.querySelector('[data-role-list]'))&Node.DOCUMENT_POSITION_FOLLOWING),'account before lists');
  for(const width of[320,390,820])for(const scale of[1,2])await fit(p,s,width,scale);
  await p.setViewportSize({width:390,height:1000});await p.evaluate(()=>document.documentElement.style.fontSize='');
  await selectRole(p,s);
  const grant=await save(p,'role-assign');
  check(grant.result.state.version===1&&grant.result.state.role_id===f.data.role,'selected additional role');
  await open();await field(s,'role').selectOption('__base__');
  const reset=await save(p,'role-assign');
  check(reset.result.state.version===2&&reset.result.state.role_id===null,'explicit base reset');
  await open();await stale(p,'role-assign',{action:'settings-role-assign',user_id:user,version:'0',role_id:f.data.role},0,'value="'+f.data.role+'" selected');
  await open();check(await field(s,'version').inputValue()==='2'&&await field(s,'role').inputValue()==='__base__','stale request cannot regrant');
  check(await board.count()===1,'one independent personal vote');
  for(const width of[320,820])await fit(p,board,width,2);
  await p.setViewportSize({width:390,height:1000});await p.evaluate(()=>document.documentElement.style.fontSize='');
  const office=i===0?'1. Vorstand':'2. Vorstand';
  await field(board,'office').selectOption(office);await field(board,'enabled').selectOption('1');
  const voted=await save(p,'board-grant');
  check(voted.result.state.board.version===1&&voted.result.state.board.enabled===1,'board granted independently');
  await open();check(await field(s,'version').inputValue()==='2','assignment version unchanged after vote');
  await stale(p,'board-grant',{action:'admission-grant',user_id:user,version:'0',office,enabled:'1'},0,'value="'+office+'" selected');
  await field(board,'enabled').selectOption('0');
  const withdrawn=await save(p,'board-grant');
  check(withdrawn.result.state.board.version===2&&withdrawn.result.state.board.enabled===0&&withdrawn.input.office===office,'board withdrawn separately');
  await open();check(await field(s,'version').inputValue()==='2','no role change after vote withdrawal');
  const edit=section(p,'role-save');
  await p.goto(url({edit:f.data.role}));
  check(await edit.count()===1&&await field(edit,'id').inputValue()===f.data.role,'selected role editor');
  check(await p.evaluate(()=>document.querySelector('#role-edit').compareDocumentPosition(document.querySelector('[data-role-list]'))&Node.DOCUMENT_POSITION_FOLLOWING),'selected role before native lists');
  check(await p.locator('[data-native-roles] > [data-role-list]').evaluateAll(nodes=>nodes.map(n=>n.tagName+'#'+n.id).join(',')==='SECTION#role-roles,SECTION#role-accounts,DETAILS#role-history'),'all three sibling role sections retain their anchors');
  const history=p.locator('#role-history');
  check(!await history.evaluate(n=>n.open)&&!await history.locator('form').first().isVisible(),'history initially collapsed');
  await history.locator('summary').tap();
  check(await history.locator('form').first().isVisible()&&await history.locator('a.role-native-card').count()>=4,'history opens with four or more original confirmations');
  await history.locator('summary').tap();
  check(!await p.locator('.role-native-matrix').evaluate(n=>n.open),'role matrix stays collapsed');
  for(const width of[320,820])await fit(p,edit,width,2);
  await p.setViewportSize({width:390,height:1000});await p.goto(url({new_role:'1'}));
  const description='Actual original human role description ä🙂';
  await field(edit,'data][description').fill(description);
  check(await submit(p,edit,'preview')===422&&await field(edit,'data][description').inputValue()===description&&await field(edit,'version').inputValue()==='0'&&!await edit.locator('[data-role-accept]').count(),'invalid new role retains original version and full description');
  await field(edit,'data][name').fill('Own actual browser role '+i);
  await field(edit,'data][finance_access').selectOption('read');
  const newRole=await save(p,'role-save');
  await p.goto(url({edit:newRole.result.object_id}));
  check(await field(edit,'version').inputValue()==='1'&&await field(edit,'data][finance_access').inputValue()==='read'&&await field(edit,'data][description').inputValue()===description,'stored role retains finance choice and description');
  check(!errors.length,'no script errors');await c.close();
 }
 const {c,p}=await client(false),open=()=>p.goto(url({role_user:f.data.native_user})),s=section(p,'identity-assign');
 await open();check(await s.count()===1,'single selected personal profile');
 const account=await field(s,'account').inputValue(),version=await field(s,'version').inputValue();
 check(await field(s,'role_version').inputValue()==='2','native reset version');
 await selectRole(p,s);const assigned=await save(p,'identity-assign');
 check(assigned.result.state.role_version===3&&assigned.result.state.role_id===f.data.role,'native assignment');
 await open();await field(s,'role').selectOption('__keep__');const kept=await save(p,'identity-assign');
 check(kept.result.state.role_version===3&&kept.result.state.role_id===f.data.role,'explicit keep preserves legacy blank semantics');
 await open();await field(s,'role').selectOption('__base__');const cleared=await save(p,'identity-assign');
 check(cleared.result.state.role_version===4&&cleared.result.state.role_id===null,'native explicit reset');
 await open();await stale(p,'identity-assign',{action:'identity-assign',account_id:account,version,role_version:'2',role_id:'',enabled:'1'},version,'name="role_input[role_version]" value="2"');
 await p.goto(url({role_user:f.data.foreign_user}));check(!await section(p,'role-assign').count()&&!await s.count(),'no foreign account access');
 await p.goto(url({edit:f.data.foreign_role}));check(!await section(p,'role-save').count(),'no foreign editor');await c.close();
 const limited=await client(false,'reader');await limited.p.goto(url({role_user:f.data.native_user}));
 check(!await limited.p.locator('#role-account,[data-role-compose]').count(),'no reader account or rights form');await limited.c.close();
 console.log(JSON.stringify({browser_checks:checks,actual_form_posts:posts,viewport_states:states,external_actions:0}));
}finally{await browser.close();}
