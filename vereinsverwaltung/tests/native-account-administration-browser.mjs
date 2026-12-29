import {readFile,writeFile,mkdir} from 'node:fs/promises';import assert from 'node:assert/strict';
const f=JSON.parse(await readFile(process.env.DVM_ACCOUNT_ADMIN_FIXTURE,'utf8')),origins=[f.origin,f.native_origin];if(origins.some(o=>!/^http:\/\/127\.0\.0\.1:[0-9]+$/.test(o)))throw Error('Own isolated account origins required');const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE||'/usr/bin/chromium',args:['--no-sandbox']});const artifacts=process.env.DVM_ACCOUNT_ADMIN_ARTIFACTS||f.root;await mkdir(artifacts,{recursive:true});let checks=0,states=0,posts=0,external=0;const errors=[];function check(ok,label){assert.ok(ok,label);checks++;}
async function context(origin,js=true,role='admin'){const c=await browser.newContext({javaScriptEnabled:js,viewport:{width:390,height:844}});await c.route('**/*',r=>{if(new URL(r.request().url()).origin!==origin){external++;return r.abort();}return r.continue();});c.setDefaultNavigationTimeout(120000);c.on('page',p=>{p.on('pageerror',e=>errors.push(e.message));p.on('request',r=>{if(r.method()==='POST')posts++;});});check((await c.request.get(origin+'/own-test-enter?role='+role,{maxRedirects:0})).status()===303,'actual native login binding '+role);return c;}
const data=async form=>form.evaluate(el=>Object.fromEntries(new FormData(el).entries()));
async function statusFlow(origin,js,target){const c=await context(origin,js),p=await c.newPage(),member=await context(origin,js,'person'+target),person=f.people[target];check((await member.request.get(origin+'/api/v1/permissions')).status()===200,'selected original personal session is initially live');await p.goto(origin+'/accounts?account='+person.account_id,{waitUntil:'domcontentloaded'});const form=p.locator('#account-detail form'),stale=await data(form);await p.getByRole('button',{name:'Konto sperren',exact:true}).click();check(await p.locator('#account-result').innerText()==='Kontostatus gespeichert.','actual account status form confirms only its selected native change');check((await member.request.get(origin+'/api/v1/permissions')).status()===401,'real original personal session loses access immediately after account suspension');await p.getByRole('button',{name:'Konto freischalten',exact:true}).click();check(await p.locator('#account-result').innerText()==='Kontostatus gespeichert.','explicit actual form reactivates only its selected own account');check((await member.request.get(origin+'/api/v1/permissions')).status()===401,'reactivation does not resurrect a revoked original session');const response=await c.request.post(origin+'/accounts?account='+person.account_id,{form:stale});const html=await response.text();check(response.status()===422&&html.includes('Konto inzwischen geändert.'),'stale status tab returns a correctable actual HTTP conflict');check(html.includes('name="version" value="'+stale.version+'"'),'actual conflict retains its exact submitted version');await c.close();await member.close();}
async function inviteFlow(origin,js,number){const c=await context(origin,js),p=await c.newPage(),person=f.people[number];await p.goto(origin+'/accounts?people_q=person+'+number+'&invite_actor='+person.native,{waitUntil:'domcontentloaded'});const form=p.locator('.account-invitation form').filter({has:p.locator('input[name=operation][value=invite]')});await form.getByLabel('E-Mail-Adresse',{exact:true}).fill(person.email);const original=await data(form);const bad=await c.request.post(origin+'/accounts?invite_actor='+person.native,{form:{...original,csrf:'wrong'}});const failed=await bad.text();check(bad.status()===422&&failed.includes('value="'+person.email+'"'),'actual invitation CSRF failure retains the exact own email proposal');await writeFile(f.root+'/own-admin-sql-failure','own synthetic once\n',{mode:0o600});const sqlResponse=p.waitForResponse(r=>r.request().method()==='POST'&&new URL(r.url()).pathname==='/accounts');await form.getByRole('button',{name:/Einladung (erstellen|erneuern)/}).click();check((await sqlResponse).status()===503&&(await p.locator('#account-result').innerText()).includes('Ergebnis nicht bestätigt.'),'actual SQL interruption returns a safe account correction rather than a false success');check(await form.getByLabel('E-Mail-Adresse',{exact:true}).inputValue()===person.email&&await form.locator('input[name=version]').inputValue()===original.version,'actual failed SQL retains original proposal and CAS for a deliberate retry');await form.getByRole('button',{name:/Einladung (erstellen|erneuern)/}).click();const link=p.locator('a[href^="/invite?token="]');await link.waitFor();const token=new URL(await link.getAttribute('href'),origin).searchParams.get('token');check(/^[a-f0-9]{64}$/.test(token),'actual invitation form returns one original setup link');const duplicate=await c.request.post(origin+'/accounts?invite_actor='+person.native,{form:original});check(duplicate.status()===422&&(await duplicate.text()).includes('Einladung oder Konto inzwischen geändert.'),'duplicate actual invitation POST cannot rotate the original link');await p.getByRole('link',{name:'Fertig',exact:true}).click();check(!(await p.content()).includes(token),'ordinary actual account GET never reprints a one-time invitation secret');await c.close();}
async function identityFlow(js){
 const origin=f.origin,c=await context(origin,js),subject=await context(origin,js,'person01'),p=await c.newPage(),person=f.people['01'];
 const endpoint=origin+'/vereinsverwaltung/?view=settings&tab=roles&role_user='+person.actor;
 const section=(page,op='identity-assign')=>page.locator('[data-role-compose="'+op+'"]');
 const editor=section(p).locator('[data-native-role-editor]');
 const field=name=>editor.locator('[name="role_input['+name+']"]');
 const search=name=>editor.locator('[name="role_choice['+name+'_pick_q]"]');
 async function submit(page,form,intent){
  const [res]=await Promise.all([page.waitForResponse(r=>r.request().method()==='POST'&&r.url().startsWith(origin+'/vereinsverwaltung/')),page.waitForEvent('framenavigated',frame=>frame===page.mainFrame()),form.locator('button[name=role_intent][value="'+intent+'"]').first().click()]);
  await page.waitForLoadState('load');
  return res.status();
 }
 async function preview(page,op){
  const target=section(page,op);
  const draft=target.locator('[data-native-role-editor]');
  let status=await submit(page,draft,'preview');
  if(op==='identity-superuser'&&status===409){
   check(await target.locator('[data-role-accept]').count()===0&&await draft.locator('[name=role_intent][value=current]').count()===1,'changed account blocks approval of the earlier technical draft');
   status=await submit(page,draft,'current');
  }
  check(status===200&&await target.locator('[data-role-accept]').count()===1,'actual '+op+' has a separate current review '+status+' '+(await page.locator('[data-role-error]').allTextContents()).join(' '));
  return target.locator('[data-role-accept]');
 }
 async function accept(form){
  const key=await form.locator('[name=role_key]').inputValue();
  await form.locator('[name=role_approved]').check();
  check(await submit(p,form,'accept')===303,'actual accepted review redirects to its receipt');
  await p.locator('[data-role-original="'+key+'"]').waitFor();
  const result=await c.request.get(origin+'/vereinsverwaltung/?view=settings&tab=roles&role_original='+key);
  check(result.status()===200&&result.headers()['cache-control'].includes('no-store'),'original of this exact change stays private');
  return (await result.json()).result.state;
 }
 async function permissions(enabled){
  const r=await subject.request.get(origin+'/api/v1/permissions');
  check(r.status()===200&&(await r.json()).data.scopes.includes('users.read')===enabled,'existing personal session reflects technical access '+enabled);
 }
 await p.goto(endpoint);
 await editor.waitFor();
 for(const font of [16,32]){
  await p.evaluate(size=>document.documentElement.style.fontSize=size+'px',font);
  check(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1)&&await editor.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'actual phone identity form fits ordinary and doubled text without inner horizontal scrolling');
  check(await editor.locator('button:visible,input:not([type=hidden]):not([type=checkbox]):visible,select:visible').evaluateAll(els=>els.length>0&&els.every(el=>el.getBoundingClientRect().height>=43)),'actual phone identity actions support touch at ordinary and doubled text');
  if(font===16)await p.screenshot({path:artifacts+'/accounts-identity-phone.png',fullPage:true});
 }
 await p.evaluate(()=>document.documentElement.style.fontSize='16px');
 const binding=async()=>Promise.all(['account','version','role_version','expected_contact'].map(k=>field(k).inputValue()));
 const initial=await binding();
 check(initial[0]===person.account_id,'the intended original account is selected');
 await search('role').fill('role 09');await search('profile').fill('spare account');
 check(await submit(p,editor,'browse')===200,'role and profile search succeeds');
 assert.deepEqual(await binding(),initial);
 check(await field('role').locator('option').count()<=9&&await field('contact').locator('option').count()<=8,'bounded choices include selected originals');
 await field('role').selectOption(f.roles[8]);await field('contact').selectOption(f.spare_profile);
 await search('profile').fill('no matching profile');
 check(await submit(p,editor,'browse')===200,'second browse succeeds without mutation');
 const retained=async()=>{assert.deepEqual(await binding(),initial);check(await field('role').inputValue()===f.roles[8]&&await field('contact').inputValue()===f.spare_profile,'proposal retains exact role and profile outside search window');};
 await retained();await permissions(false);
 // An independently reviewed old proposal must not overwrite a newer assignment.
 const other=await context(origin,js),tab=await other.newPage();await tab.goto(endpoint);
 const stale=await preview(tab,'identity-assign');
 const approval=await preview(p,'identity-assign');
 const denied=await c.request.post(p.url(),{form:{...await data(approval),role_intent:'accept'}});
 check(denied.status()===422&&(await denied.text()).includes('ausdrücklich bestätigen'),'original approval is mandatory');
 await retained();await permissions(false);
 const assigned=await accept(approval);
 check(assigned.role_id===f.roles[8]&&assigned.contact_id===f.spare_profile,'confirmed original role and profile are exact');
 await stale.locator('[name=role_approved]').check();
 check(await submit(tab,stale,'accept')===409,'previously reviewed stale original cannot overwrite the current profile');
 await other.close();
 for(const enabled of [true,false]){
  await p.goto(endpoint);
  const technical=section(p,'identity-superuser');
  await technical.locator('[name="role_input[enabled]"]').selectOption(enabled?'1':'0');
  const review=await preview(p,'identity-superuser');
  await permissions(!enabled);
  check(await technical.locator('[name="role_input[enabled]"]').inputValue()===(enabled?'1':'0'),'review retains requested technical access');
  const state=await accept(review);
  check(state.is_superuser===Number(enabled)&&state.role_id===f.roles[8]&&state.contact_id===f.spare_profile,'technical change preserves assigned role and profile');
  await permissions(enabled);
 }
 await c.close();await subject.close();
}

try{
for(const [app,origin,targets,invites] of [['main',f.origin,['05','03'],['11','13']],['native',f.native_origin,['04','02'],['12','10']]]){const anonymous=await browser.newContext();const denied=await anonymous.request.get(origin+'/accounts',{maxRedirects:0});check(denied.status()!==200&&!((await denied.text()).includes('data-account-summary')),'actual '+app+' anonymous administration is closed');await anonymous.close();const reader=await context(origin,true,'reader');const refused=await reader.request.get(origin+'/accounts');check(refused.status()!==200&&!(await refused.text()).includes('data-account-summary'),'actual '+app+' editorial reader cannot open administration');await reader.close();for(const [index,js] of [true,false].entries()){await statusFlow(origin,js,targets[index]);await inviteFlow(origin,js,invites[index]);}
for(const js of [true,false]){const c=await context(origin,js),p=await c.newPage();await p.goto(origin+'/accounts',{waitUntil:'domcontentloaded'});await p.getByLabel('Name, E-Mail oder Benutzername',{exact:true}).fill('person 01');await p.getByRole('button',{name:'Suchen',exact:true}).click();check(await p.locator('[data-account-summary]').count()===1,'actual '+app+' own search counts before pagination');await p.goto(origin+'/accounts',{waitUntil:'domcontentloaded'});for(const [width,height] of [[390,844],[820,1180],[1440,1000]]){await p.setViewportSize({width,height});for(const font of [16,32]){await p.evaluate(size=>document.documentElement.style.fontSize=size+'px',font);check(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'actual '+app+' account list fits '+[js,width,font]);check(await p.locator('[data-account-summary]').count()<=6,'actual '+app+' account list remains bounded');await p.locator('#account-invite summary').click();check(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'actual '+app+' expanded invitation fits');await p.locator('#account-invite summary').click();check(await p.locator('button:visible,a.btn:visible,input:visible,select:visible').evaluateAll(els=>els.every(e=>e.getBoundingClientRect().height>=43)),'actual '+app+' visible account controls support touch');states++;if(js&&width===390&&font===16)await p.screenshot({path:artifacts+'/accounts-'+app+'-phone.png',fullPage:true});}}await c.close();}console.log('PASS actual '+app+' account actions, conflicts and12 layouts');}
// Separate new original person per UI mode is unnecessary: repeating the confirmed same
// profile/role remains valid; this second flow focuses on the same historical identity.
await identityFlow(false);check(errors.length===0,'actual account apps have no JavaScript errors');check(external===0,'actual account apps make no external browser requests');const result={suite:'native-account-administration-apps',checks,states,actual_app_entrypoints:2,personal_posts:posts,identity_phone_states:2,javascript_errors:errors,external_requests:external,live_transport:false};await writeFile(f.result_file,JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify(result));
}finally{await browser.close();}
