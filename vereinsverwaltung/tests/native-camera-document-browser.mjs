import {readFile,writeFile} from 'node:fs/promises';
import {createReadStream} from 'node:fs';
import {createHash,randomBytes} from 'node:crypto';
import assert from 'node:assert/strict';
const f=JSON.parse(await readFile(process.env.DVM_CAMERA_DOCUMENT_FIXTURE,'utf8'));
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE||'/usr/bin/chromium',args:['--no-sandbox']});
let checks=0,external=0;const errors=[],documents=[],chat=[];const check=(ok,label)=>{assert.ok(ok,label);checks++;console.log('PASS '+label);};
const key=()=>randomBytes(16).toString('hex');const hash=bytes=>createHash('sha256').update(bytes).digest('hex');
const raw=f.app+'/tests/fixtures/photo-import/own-camera.dng',heic=f.app+'/tests/fixtures/photo-import/own-camera.heic';
const origins=Object.values(f.origins);for(const origin of origins)assert.match(origin,/^http:\/\/127\.0\.0\.1:[0-9]+$/);
const chatUrl=(app)=>f.origins[app]+(app==='native'?'/?view=chat&item=':'/vereinsverwaltung/?view=chat&native_item=')+f.data.thread;
const documentUrl=f.origins.integrated+'/vereinsverwaltung/?view=documents&new_document=1';
const multiForm=page=>page.locator('form').filter({has:page.locator('input[name="action"][value="document-upload-many"]')});
// Saving has no named submitter. Search, paging and removal buttons must not enter this request.
const readForm=locator=>locator.evaluate(form=>Object.fromEntries([...new FormData(form)].filter(([,value])=>typeof value==='string')));
async function enter(context,app,mode){
 const response=await context.request.get(f.origins[app]+'/own-test-enter?mode='+mode,{maxRedirects:0});check(response.status()===303,'actual '+app+' authenticated '+mode+' session starts');
 if(app==='integrated'){const header=response.headers()['set-cookie']||'',cookie=header.match(/(?:^|\n)KH_NATIVE_MANAGER=([^;\r\n]+)/);check(cookie&&/;\s*secure(?:;|$)/i.test(header),'production session keeps its secure-cookie contract');await context.addCookies([{name:'KH_NATIVE_MANAGER',value:decodeURIComponent(cookie[1]),url:f.origins[app],secure:false,httpOnly:true,sameSite:'Strict'}]);}
}
async function contextFor(app,js){const context=await browser.newContext({javaScriptEnabled:js,viewport:{width:390,height:844}});context.setDefaultNavigationTimeout(120000);context.setDefaultTimeout(60000);await context.route('**/*',route=>{if(!origins.includes(new URL(route.request().url()).origin)){external++;return route.abort();}return route.continue();});await enter(context,app,js?'js':'basic');return context;}
async function download(context,url){const response=await context.request.get(url);check(response.status()===200,'actual authorized derivative download succeeds');check(/image\/jpeg/.test(response.headers()['content-type']||''),'download has the derived JPEG media type');check(/\.jpg/.test(decodeURIComponent(response.headers()['content-disposition']||'')),'download names its JPEG derivative correctly');check(/private|no-store/.test(response.headers()['cache-control']||''),'private derivative retains private response caching');return response.body();}
try{
 // JavaScript-free real multipart submission includes a 96 MB source under a 64 MiB PHP limit.
 const context=await contextFor('integrated',false),page=await context.newPage();page.on('pageerror',error=>errors.push(error.message));
 await page.goto(documentUrl);check((await page.locator('h1').innerText()).includes('Dokumente'),'actual production documents screen opens');let form=multiForm(page);check((await form.locator('input[type=file]').getAttribute('accept')).includes('.dng'),'document chooser explicitly admits RAW');
 await form.locator('[name="title"]').fill('Own large unchanged camera title ä🙂');await form.locator('[name="document_date"]').fill('2026-10-16');await form.locator('input[type=file]').setInputFiles(f.large_source);
 await Promise.all([page.waitForURL(url=>url.searchParams.has('doc'),{timeout:120000}),form.locator('button').filter({hasText:'Dateien ablegen'}).click()]);
 let id=new URL(page.url()).searchParams.get('doc');check(/^[a-f0-9]{32}$/.test(id),'actual no-JS multipart stores the 48 MP RAW as one document');documents.push({id,source_sha256:f.large_sha256});await download(context,f.origins.integrated+'/vereinsverwaltung/?document_file='+id);
 // Invoice uses the same real association and decoder, with no accounting write.
 await page.goto(f.origins.integrated+'/vereinsverwaltung/?view=finance&tab=inbox');form=multiForm(page);check((await form.locator('input[type=file]').getAttribute('accept')).includes('.dng'),'real invoice inbox admits RAW');await form.evaluate(node=>{for(let p=node;p;p=p.parentElement)if(p.tagName==='DETAILS')p.open=true;});await form.locator('[name="title"]').fill('Own camera invoice original');await form.locator('[name="document_date"]').fill('2026-10-16');await form.locator('input[type=file]').setInputFiles(heic);await Promise.all([page.waitForURL(url=>url.searchParams.has('inbox_doc')),form.locator('button').filter({hasText:'Im Rechnungseingang speichern'}).click()]);id=new URL(page.url()).searchParams.get('inbox_doc');documents.push({id,source_sha256:hash(await readFile(heic))});check(/^[a-f0-9]{32}$/.test(id),'real HEIC invoice upload remains a separate unposted receipt');
 // Two real multipart camera files keep individual names and one atomic association.
 await page.goto(documentUrl);form=multiForm(page);await form.locator('[name="title"]').fill('Own paired camera originals');await form.locator('[name="document_date"]').fill('2026-10-16');await form.locator('input[type=file]').setInputFiles([{name:'Own pair DNG.dng',mimeType:'image/x-adobe-dng',buffer:await readFile(raw)},{name:'Own pair HEIC.heic',mimeType:'image/heic',buffer:await readFile(heic)}]);await Promise.all([page.waitForURL(url=>!url.searchParams.has('new_document')),form.locator('button').filter({hasText:'Dateien ablegen'}).click()]);for(const [name,source]of[['Own pair DNG.jpg',raw],['Own pair HEIC.jpg',heic]]){const link=page.locator('a[href*="doc="]').filter({hasText:name}).first();await link.waitFor();const pairId=new URL(await link.getAttribute('href'),f.origins.integrated).searchParams.get('doc');check(/^[a-f0-9]{32}$/.test(pairId),'actual no-JS multi-upload preserves individual '+name+' identity');documents.push({id:pairId,source_sha256:hash(await readFile(source))});}
 await context.close();
 // The JavaScript picker uploads once, then normal controller correction reuses its protected stage.
 const js=await contextFor('integrated',true),jp=await js.newPage();jp.on('pageerror',error=>errors.push(error.message));await jp.goto(documentUrl);form=multiForm(jp);check(await form.locator('input[type=file]').getAttribute('data-photo-server')!==null,'actual JS chooser keeps the original source for server normalization');await form.locator('input[type=file]').setInputFiles(raw);const marker=form.locator('input[name="live_uploads[document_files][]"]');await marker.waitFor({state:'attached'});const token=await marker.inputValue();check(/^[a-f0-9]{64}$/.test(token),'actual JS file chooser prepares a protected RAW stage');
 const values=await readForm(form);
 check(!Object.hasOwn(values,'document_browse')&&values['live_uploads[document_files][]']===token,'save carries only the chosen stage and no browse action');
 const post={...values,document_confirm:'1',title:'Own staged correction title',document_date:'2026-10-16',scope:'orga',folder:'f'.repeat(32)};for(const name of Object.keys(post))if(name.startsWith('document_group'))delete post[name];const correction=await js.request.post(documentUrl,{form:post,maxRedirects:0});const correctionHtml=await correction.text();await writeFile(f.proof+'/correction.html',correctionHtml);if(correction.status()!==403||!correctionHtml.includes('Ordner nicht verfügbar.'))console.error('Folder rejection',correction.status(),await jp.evaluate(html=>new DOMParser().parseFromString(html,'text/html').querySelector('[role=alert]')?.textContent?.trim().slice(0,200),correctionHtml));
 check(correction.status()===403&&correctionHtml.includes('Ordner nicht verfügbar.'),'normal invalid folder preserves correction rather than partially storing');check(correctionHtml.includes(token),'correction restores the same staged file token');
 // Deliberately no file field or resend: only the original stage token is sent again.
 post.folder='';for(const name of Object.keys(post))if(name.startsWith('document_group_'))delete post[name];const saved=await js.request.post(documentUrl,{form:post,maxRedirects:0});check(saved.status()===303,'corrected form stores the prepared RAW without resending its original bytes');const location=saved.headers().location||'';id=new URL(location,f.origins.integrated).searchParams.get('doc');check(/^[a-f0-9]{32}$/.test(id),'corrected staged submission returns its stored document');documents.push({id,source_sha256:hash(await readFile(raw))});await download(js,f.origins.integrated+'/vereinsverwaltung/?document_file='+id);
 const spent=await js.request.post(documentUrl,{form:post,maxRedirects:0});check(spent.status()!==303,'consumed camera staging cannot be reused after confirmed commit');await js.close();
 // Both actual native dispatchers accept camera messages with JavaScript and without it.
 for(const app of ['native','integrated'])for(const enabled of [false,true]){
  const ctx=await contextFor(app,enabled),p=await ctx.newPage();p.on('pageerror',error=>errors.push(error.message));await p.goto(chatUrl(app));const compose=p.locator('#chat-compose');await compose.waitFor();const body='Own exact camera chat ä🙂 '+app+' '+enabled;await compose.locator('[name="body"]').fill(body);await compose.locator('input[type=file]').setInputFiles([raw,heic]);
  await compose.locator('button').filter({hasText:'Nachricht senden'}).click();
  const message=p.locator('article[data-chat-message]').filter({has:p.locator('.chat-message-text').filter({hasText:body})});
  try{await message.waitFor({state:'visible',timeout:60000});}
  catch(error){
   console.error('Camera chat',app,enabled,new URL(p.url()).pathname,await p.locator('[role=alert],.error,#chat-result').allTextContents().then(values=>values.join(' ').trim().slice(0,200)),await p.locator('.chat-message-text').count());
   throw error;
  }
  check(await message.locator('.chat-message-text').textContent()===body,'actual '+app+' '+(enabled?'JS':'no-JS')+' camera message appears with exact body');
  const link=message.locator('a.chat-file').filter({hasText:'own-camera.jpg'}).last();const href=await link.getAttribute('href');check(Boolean(href),'actual camera message offers the .jpg attachment');await download(ctx,new URL(href,f.origins[app]).href);chat.push({app,js:enabled,body});await ctx.close();
 }
 check(errors.length===0,'actual camera controls produce no JavaScript errors');check(external===0,'camera proof sends no request outside its own synthetic servers');
 await writeFile(f.result_file,JSON.stringify({checks,documents,chat,external,errors},null,2));console.log(JSON.stringify({suite:'camera-document-browser',checks,flows:6,external_actions:0}));
}finally{await browser.close();}
