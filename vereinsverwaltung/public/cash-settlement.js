window.KulturhusPage.register('cash-settlement', ctx=>{
 const root=document.querySelector('[data-cash-settlement]');
 if(!root)return;
 const q=selector=>root.querySelector(selector);
 const form=q('form'),fields=form.elements,items=q('[data-expenses]'),msg=q('[data-message]'),confirm=q('[data-confirm]'),save=q('[data-save]');
 const accounts=JSON.parse(root.dataset.accounts),spheres=JSON.parse(root.dataset.spheres);
 const presets={
  new:{category:'general',title:''},
  rent:{category:'rooms',title:'Saalmiete',account:'63100'},
  artist:{category:'artist',title:'Künstlerhonorar',account:'59000'},
  food:{category:'culture',title:'Verpflegung'}
 };
 const isNew=entry=>Object.hasOwn(presets,entry.value);
 const cents=s=>/^\d{1,10}([,.]\d{1,2})?$/.test(s.trim())?Math.round(Number(s.replace(',','.'))*100):NaN;
 const euro=c=>Number.isFinite(c)?(c/100).toLocaleString('de-DE',{style:'currency',currency:'EUR'}):'–';
 const field=(el,key)=>el.querySelector('[data-key="'+key+'"]');
 const lines=()=>Array.from(items.children);
 const sum=()=>lines().reduce((s,line)=>s+cents(field(line,'amount').value||'0'),0);
 const occasion=q('[data-occasion]');
 const unconfirm=el=>{field(el,'proofConfirmed').checked=false;};
 let reviewed=null;
 function sourceVisibility(){
  const balance=fields.withdrawal.value==='balance',mode=fields.restMode.value;
  const required=!fields.withdrawal.value||(mode==='club'&&cents(fields.returned.value)>0);
  q('[data-balance-help]').hidden=!balance;
  q('[data-retain-help]').hidden=mode!=='event';
  q('[data-deposit]').hidden=mode!=='bank';
  fields.deposit.required=mode==='bank';
  const create=fields.target.querySelector('option[value="new"]');
  if(create){
   create.disabled=balance;
   if(balance&&fields.target.value==='new')fields.target.selectedIndex=1;
  }
  q('[data-source]').hidden=!required;
  if(fields.opening)fields.opening.disabled=!required;
  q('[data-atm-help]').hidden=balance||!fields.withdrawal.value;
  q('[data-deposit-help]').hidden=mode!=='bank';
 }
 function update(){
  sourceVisibility();
  reviewed=null;save.disabled=true;confirm.checked=false;q('[data-final]').hidden=true;msg.textContent='';
  const total=sum(),left=cents(fields.advance.value)-total;
  q('[data-total]').textContent='Erhalten '+euro(cents(fields.advance.value))+' · Ausgaben '+euro(total)+' · '+(left<0?'Zu viel ausgegeben '+euro(-left):'Übrig '+euro(left));
  if(q('[data-bundle]')){
   const started=lines().length!==1||field(items.firstElementChild,'entry').value!=='';
   q('[data-bundle]').hidden=q('[data-bundle-help]').hidden=started;
  }
  const useRest=q('[data-use-rest]');
  useRest.hidden=!!fields.deposit.value||!(total>0&&left>=0)||left===cents(fields.returned.value);
  if(!useRest.hidden)useRest.textContent=left?'Gezähltes Rückgeld stimmt · '+euro(left)+' übernehmen':'Kein Rückgeld · 0 € übernehmen';
  q('[data-add]').disabled=lines().length>=30;
  lines().forEach((el,i)=>{
   el.querySelector('legend').textContent='Ausgabe '+(i+1);
   el.querySelector('[data-remove]').hidden=lines().length===1;
  });
 }
 q('[data-use-rest]').onclick=()=>{
  const left=cents(fields.advance.value)-sum();
  if(fields.deposit.value||!(left>=0))return;
  fields.returned.value=(left/100).toFixed(2).replace('.',',');
  update();
 };
 function printPaper(el=null){
  const read=k=>el?field(el,k).value.trim():'';
  const date=d=>d?d.split('-').reverse().join('.'):'';
  const own=read('proof')==='own';
  const page=document.createElement('article');
  page.id='cash-print-page';
  const line=(tag,text)=>{const item=document.createElement(tag);item.textContent=text;page.append(item);};
  line('h1',own?'Eigenbeleg für eine Barausgabe':'Quittung über eine Barzahlung');
  line('h2',root.dataset.club);
  const row=(title,value)=>line('p',title+'   '+(value||'___________________________________'));
  row('Belegnummer',read('receipt'));
  row('Veranstaltung / Auftrag',read('event'));
  row('Leistung',read('description'));
  row('Leistung am',date(read('serviceDate')));
  row('Ort der Leistung',read('place'));
  if(el){
   const selected=field(el,'contact').selectedOptions[0];
   row('Vertragspartner',field(el,'name').disabled?selected.dataset.name:read('name'));
  }
  row('Empfänger/in',read('legalName'));
  row('Anschrift',read('legalAddress'));
  row('Ausgezahlt von',el?fields.holder.value:'');
  row('Zahltag',date(read('date')));
  row('Betrag in bar',read('amount')&&Number.isFinite(cents(read('amount')))?euro(cents(read('amount'))):'');
  if(own){
   row('Grund für fehlenden Fremdbeleg',read('reason'));
   line('p','Interner Nachweis ohne Bestätigung des Empfängers. Weitere Nachweise beifügen.');
   row('Erstellt von',read('issuer'));
  }else{
   line('p','Mit meiner Unterschrift bestätige ich den vollständigen Empfang des oben angegebenen Betrags in bar.');
  }
  line('p','Kein gesonderter Umsatzsteuerausweis. Ersetzt keine erforderliche Rechnung.');
  if(el)row('Erstellt am',date(root.dataset.today));
  row('Ort und Datum','');
  row(own?'Unterschrift der erstellenden Person':'Unterschrift der empfangenden Person','');
  row('Geprüft durch','');
  document.body.append(page);
  try{window.print();}finally{page.remove();}
 }
 q('[data-blank]').onclick=()=>printPaper();
 function add(preset=''){
  const el=q('template').content.firstElementChild.cloneNode(true);
  const entry=field(el,'entry'),contact=field(el,'contact'),amount=field(el,'amount');
  const previous=items.lastElementChild;
  field(el,'date').value=previous?field(previous,'date').value:fields.date.value;
  const event=field(el,'event'),date=field(el,'date'),service=field(el,'serviceDate');
  event.value=previous?field(previous,'event').value:occasion.value;
  event.oninput=()=>{event.dataset.edited='1';};
  date.oninput=()=>{date.dataset.edited='1';};
  service.oninput=()=>{service.dataset.edited='1';};
  const sphere=field(el,'sphere'),account=field(el,'account'),category=field(el,'category');
  // Never infer an account for food. Its accounting depends on who received it and why.
  function assignOptions(reset=false){
   const year=date.value.slice(0,4),catalog=accounts[year]||{};
   const current=account.value;
   const proposal=presets[entry.value]?.category===category.value?presets[entry.value]?.account:'';
   if(reset||account.dataset.year!==year){
    account.dataset.year=year;
    account.replaceChildren(new Option('Später klären',''));
    for(const [code,name] of Object.entries(catalog))account.add(new Option(code+' · '+name,code));
    if(!reset&&current&&!catalog[current])account.add(new Option(current+' · Jahr prüfen',current));
    account.value=reset?(proposal&&catalog[proposal]?proposal:''):current;
   }
   if(reset){
    const preferred=entry.value==='food'?'':spheres[category.value]||'';
    sphere.value=['1','2','3','4'].includes(preferred)?preferred:'';
   }
   account.disabled=!isNew(entry)||!sphere.value||sphere.value==='9';
   account.setCustomValidity(!account.disabled&&account.value&&!catalog[account.value]?'Bitte das Konto für dieses Jahr prüfen.':'');
   el.querySelector('[data-assignment]').textContent=account.disabled||!account.value
    ?'Die Kontierung bleibt zur Prüfung offen. Du kannst die Barzahlung trotzdem erfassen.'
    :'Prüfe Bereich und Konto für diese Ausgabe. Beides kannst du ändern.';
  }
  sphere.onchange=account.onchange=()=>assignOptions();
  date.onchange=()=>{if(!service.dataset.edited)service.value=date.value;assignOptions();};
  function proofMode(){
   const ref=field(el,'receipt'),mode=field(el,'proof').value;
   if(!ref.value||ref.value===ref.dataset.generated){
    const uid=Array.from(crypto.getRandomValues(new Uint8Array(6)),x=>x.toString(16).padStart(2,'0')).join('');
    ref.dataset.generated=ref.value=mode==='original'?'':(mode==='own'?'EB-':'BQ-')+uid;
   }
   field(el,'tax').value='';
   unconfirm(el);
  }
  function copyRecipient(){
   const fresh=['once','person','organisation'].includes(contact.value);
   for(const [key,source] of [['legalName','name'],['legalAddress','address']]){
    const target=field(el,key);
    if(target.value && target.value!==target.dataset.suggested)continue;
    let value=fresh?field(el,source).value:contact.selectedOptions[0].dataset[source]||'';
    if((contact.value==='once'&&source==='address')||(contact.value==='organisation'&&source==='name'))value='';
    target.value=target.dataset.suggested=value.length<=target.maxLength?value:'';
   }
  }
  function toggle(){
   const fresh=isNew(entry),person=['once','person','organisation'].includes(contact.value);
   el.querySelector('[data-new]').hidden=!fresh;
   el.querySelector('[data-person]').hidden=!person;
   el.querySelectorAll('[data-profile]').forEach(label=>label.hidden=contact.value==='once');
   const mode=field(el,'proof').value,own=mode==='own',paper=mode!=='original';
   el.querySelector('[data-paper]').hidden=!paper;
   el.querySelector('[data-reason]').hidden=!own;
   el.querySelector('[data-original]').hidden=paper;
   el.querySelector('[data-rate]').hidden=paper;
   el.querySelector('[data-artist]').hidden=category.value!=='artist';
   el.querySelector('[data-food]').hidden=entry.value!=='food';
   if(!service.dataset.edited)service.value=date.value;
   el.querySelector('[data-confirm-text]').textContent=own?'Barzahlung erfolgt. Mein unterschriebener Eigenbeleg und die Begründung liegen vor.':'Barzahlung erfolgt. Die unterschriebene Quittung liegt vor.';
   el.querySelectorAll('[data-new] [data-key]').forEach(node=>node.disabled=!!node.closest('[hidden]'));
   if(paper)copyRecipient();
   if(paper){field(el,'tax').value='0';field(el,'tax').disabled=true;}
   assignOptions();
   amount.readOnly=!fresh;
   if(!fresh)amount.value=entry.value?(Number(entry.selectedOptions[0].dataset.cents)/100).toFixed(2).replace('.',','):'';
   update();
  }
  entry.onchange=()=>{
   unconfirm(el);
   amount.value='';
   if(isNew(entry)){
    const kind=presets[entry.value];
    if(!contact.value)contact.value='once';
    category.value=kind.category;category.dataset.auto='';
    field(el,'description').value=kind.title;
    field(el,'proof').value=entry.value==='artist'?'signed':'original';
    field(el,'receipt').value='';
    proofMode();assignOptions(true);
   }
   toggle();
  };
  contact.onchange=()=>{
   const before=category.value;
   if(contact.selectedOptions[0].dataset.music==='1'){
    if(category.value==='general'||category.dataset.auto==='yes'){category.value='artist';category.dataset.auto='yes';}
   }else if(category.dataset.auto==='yes'){category.value='general';category.dataset.auto='';}
   if(category.value!==before)assignOptions(true);
   for(const k of ['legalName','legalAddress'])field(el,k).value='';
   toggle();
  };
  category.onchange=()=>{category.dataset.auto='';assignOptions(true);toggle();};
  for(const key of ['name','address'])field(el,key).oninput=copyRecipient;
  field(el,'proof').onchange=()=>{proofMode();toggle();};
  el.querySelector('[data-print]').onclick=()=>{
   if(!fields.holder.reportValidity())return;
   // A previous signature must never be attributed to a newly printed receipt.
   unconfirm(el);update();
   for(const input of el.querySelectorAll('[data-key]:enabled')){
    if(input.dataset.key!=='proofConfirmed'&&!input.reportValidity())return;
   }
   if(!(cents(amount.value)>0)){msg.textContent='Gültigen Betrag in Euro eingeben.';amount.focus();return;}
   printPaper(el);
  };
  el.oninput=e=>{if(e.target!==field(el,'proofConfirmed'))field(el,'proofConfirmed').checked=false;};
  el.querySelector('[data-remove]').onclick=()=>{el.remove();update();};
  items.append(el);
  if(preset){entry.value=preset;entry.onchange();}else toggle();
  if(previous&&!preset)entry.focus();
 }
 function payload(){
  const data=Object.fromEntries(['restMode','source','target','holder','date','returnedOn','opening','advance','returned'].map(k=>[k,fields.namedItem(k)?.value.trim()||'']));
  if(fields.opening?.disabled)data.opening='';
  for(const name of ['withdrawal','deposit']){
   const select=fields.namedItem(name);
   data[name]=select.value;data[name+'Version']=select.selectedOptions[0].dataset.version||'';
  }
  data.rows=lines().map(el=>{
   const row=Object.fromEntries(Array.from(el.querySelectorAll('[data-key]:enabled'),input=>[input.dataset.key,input.value.trim()]));
   if(!field(el,'archive').checked)delete row.archive;
   if(row.proof&&row.proof!=='original'){
    row.tax='0';
    if(!field(el,'proofConfirmed').checked)delete row.proofConfirmed;
   }
   row.version=field(el,'entry').selectedOptions[0].dataset.version;
   row.contactVersion=field(el,'contact').selectedOptions[0].dataset.version;
   if(isNew(field(el,'entry')))row.entry='';
   return row;
  });
  return data;
 }
 form.onsubmit=e=>e.preventDefault();
 form.oninput=event=>{
  if(event.target===confirm)return;
  if(event.target===fields.holder)lines().forEach(unconfirm);
  if(event.target===occasion)for(const el of lines()){
   if(!field(el,'event').dataset.edited){field(el,'event').value=occasion.value;unconfirm(el);}
  }
  update();
 };
 function refreshDates(){
  for(const el of lines()){
   const date=field(el,'date');
   if(!date.dataset.edited){date.value=fields.date.value;date.onchange();unconfirm(el);}
  }
 }
 fields.date.onchange=()=>{refreshDates();update();};
 function chooseBank(select,date,amount){
  const opt=select.selectedOptions[0];
  if(opt.value==='balance'){amount.readOnly=date.readOnly=false;amount.value='';update();return;}
  amount.readOnly=date.readOnly=!!opt.value;
  amount.value=opt.value?(Number(opt.dataset.amount)/100).toFixed(2).replace('.',','):'';
  if(opt.value){
   date.value=opt.dataset.date;
   if(select===fields.withdrawal){
    refreshDates();
    if(!fields.deposit.value)fields.returnedOn.value=date.value;
   }
  }
  update();
 }
 fields.withdrawal.onchange=()=>chooseBank(fields.withdrawal,fields.date,fields.advance);
 fields.restMode.onchange=()=>{
  if(fields.deposit.value){fields.deposit.value='';fields.deposit.onchange();}
  update();
 };
 const remaining=(mode,value)=>!value?'Kein Restgeld':euro(value)+({event:' bleiben in der Veranstaltungskasse',bank:' auf das Bankkonto eingezahlt',club:' in die Vereinskasse gelegt'}[mode]);
 fields.deposit.onchange=()=>chooseBank(fields.deposit,fields.returnedOn,fields.returned);
 confirm.onchange=()=>{save.disabled=!confirm.checked||!reviewed;};
 q('[data-add]').onclick=()=>add();
 if(q('[data-bundle]'))q('[data-bundle]').onclick=()=>{
  const entry=field(items.firstElementChild,'entry');
  if(lines().length!==1||entry.value)return;
  entry.value='rent';entry.dispatchEvent(new Event('change',{bubbles:true}));
  add('artist');add('food');
  field(items.firstElementChild,'amount').focus();
 };
 q('[data-review]').onclick=()=>{
  update();if(!form.reportValidity())return;
  const data=payload(),total=sum(),rest=cents(data.returned),advance=cents(data.advance);
  if(!Number.isFinite(total+rest+advance)){
   msg.textContent='Beträge ohne Tausenderpunkt eingeben, zum Beispiel 1200,50.';return;
  }
  if(total<=0||total+rest!==advance){
   msg.textContent='Bitte Beträge und Rückgeld prüfen. Differenz '+euro(advance-total-rest)+'.';return;
  }
  for(const [index,row] of data.rows.entries()){
   if(!(cents(row.amount)>0)||row.date<data.date||row.date>data.returnedOn){
    msg.textContent='Ausgabe '+(index+1)+' prüfen. Der Betrag muss positiv sein und der Zahltag zwischen Entnahme und Abrechnung liegen.';return;
   }
  }
  const list=q('[data-list]');list.replaceChildren();
  const line=text=>{const p=document.createElement('p');p.textContent=text;list.append(p);};
  if(data.withdrawal==='balance')line('Vorhandener Bestand · '+(fields.target.selectedOptions?.[0]?.textContent||'Veranstaltungskasse'));
  else if(data.withdrawal)line('Vorhandene Abhebung · '+fields.withdrawal.selectedOptions[0].textContent);
  if(data.restMode==='club'&&rest>0)line('Rückgabe an '+(fields.source.selectedOptions?.[0]?.textContent||'Vereinskasse'));
  if(data.deposit)line('Vorhandene Einzahlung · '+fields.deposit.selectedOptions[0].textContent);
  line(data.holder+' · '+data.date+' · '+euro(advance)+(data.withdrawal==='balance'?' aus vorhandenem Bestand':' entnommen')+(data.opening?' aus '+euro(cents(data.opening))+' Anfangsbestand':''));
  data.rows.forEach((row,i)=>{
   const el=items.children[i];
   const recipient=row.name?(row.contact==='once'?row.name:'Neuer Kontakt '+row.name):field(el,'contact').selectedOptions[0].textContent;
   const label=row.entry?field(el,'entry').selectedOptions[0].textContent:recipient+' · '+row.description+' · '+row.receipt+' · '+euro(cents(row.amount));
   line(row.date+' · '+row.event+' · '+label);
   if(!row.entry)line((row.sphere?field(el,'sphere').selectedOptions[0].textContent:'Bereich offen')+' · '+(row.account?field(el,'account').selectedOptions[0].textContent:'Konto offen')+' · '+(row.proof==='original'?'Originalbeleg, Steuer laut Beleg '+row.tax+' %':'Ohne Vorsteuerabzug'));
   if(row.legalName)line((row.proof==='own'?'Eigenbeleg':'Barquittung')+' · '+row.legalName+' · '+row.legalAddress+(row.reason?' · '+row.reason:''));
  });
  line(euro(total)+' ausgegeben · '+remaining(data.restMode,rest)+' · '+data.returnedOn);
  reviewed=JSON.stringify(data);q('[data-final]').hidden=false;q('[data-final]').scrollIntoView({block:'nearest'});
 };
 save.onclick=async()=>{
  if(!confirm.checked||!reviewed||JSON.stringify(payload())!==reviewed){update();return;}
  form.inert=true;save.disabled=true;
  const params=new URLSearchParams({action:'settle-cash',confirmed:'yes',settlement:reviewed,csrf:fields.csrf.value,request_key:fields.request_key.value});
  try{
   const response=await ctx.fetch('?view=finance&tab=bank',{method:'POST',body:params});
   const result=await response.json();
   if(!response.ok||result.error)throw Error(result.error||'Bitte Kassenbuch prüfen.');
   const link=document.createElement('a');link.href='?view=finance&tab=bank&account='+encodeURIComponent(result.account);link.textContent='Kassenbuch öffnen';
   form.replaceChildren('Gespeichert. '+euro(result.paid)+' bezahlt, '+remaining(result.restMode,result.returned+result.retained)+'. ',link);
   const info=document.createElement('p');info.textContent='Rechnungen, Kassenbons oder unterschriebene Originale jetzt beim jeweiligen Beleg ergänzen. Unterschriebene Originale aufbewahren.';
   form.append(info);
   for(const d of result.details){
    const row=document.createElement('p'),receipt=document.createElement('a');
    receipt.href='?view=finance&tab=receipts&entry='+encodeURIComponent(d.entry);
    receipt.textContent=d.number+' · '+euro(d.amount)+' · Beleg öffnen';
    const upload=document.createElement('a');
    upload.href='?view=documents&source_type=entry&source_id='+encodeURIComponent(d.entry)+'&new_document=1';
    upload.textContent='Original hochladen';
    row.append(receipt,' · ',upload);
    if(d.document){
     const pdf=document.createElement('a');
     pdf.href='?document_file='+encodeURIComponent(d.document)+'&revision=1';
     pdf.textContent='PDF-Kopie ohne Unterschrift';row.append(' · ',pdf);
    }
    form.append(row);
   }
  }catch(e){update();msg.textContent=e instanceof SyntaxError?'Keine Bestätigung erhalten. Zuerst das Kassenbuch prüfen.':e.message;}
  finally{form.inert=false;}
 };
 add();
 if(fields.deposit.value)fields.restMode.value='bank';
 if(fields.withdrawal.value)fields.withdrawal.onchange();
 if(fields.deposit.value)fields.deposit.onchange();
});
