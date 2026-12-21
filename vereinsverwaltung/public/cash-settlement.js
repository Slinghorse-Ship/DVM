window.KulturhusPage.register('cash-settlement', ctx=>{
 const root=document.querySelector('[data-cash-settlement]');
 if(!root)return;
 const q=selector=>root.querySelector(selector);
 const form=q('form'),fields=form.elements,items=q('[data-expenses]'),msg=q('[data-message]'),confirm=q('[data-confirm]'),save=q('[data-save]');
 const cents=s=>/^\d{1,10}([,.]\d{1,2})?$/.test(s.trim())?Math.round(Number(s.replace(',','.'))*100):NaN;
 const euro=c=>Number.isFinite(c)?(c/100).toLocaleString('de-DE',{style:'currency',currency:'EUR'}):'–';
 const field=(el,key)=>el.querySelector('[data-key="'+key+'"]');
 const lines=()=>Array.from(items.children);
 const sum=()=>lines().reduce((s,line)=>s+cents(field(line,'amount').value),0);
 let reviewed=null;
 function sourceVisibility(){
  const required=!fields.withdrawal.value||(!fields.deposit.value&&cents(fields.returned.value)!==0);
  q('[data-source]').hidden=!required;
  if(fields.opening)fields.opening.disabled=!required;
  q('[data-atm-help]').hidden=!fields.withdrawal.value;
  q('[data-deposit-help]').hidden=!fields.deposit.value;
 }
 function update(){
  sourceVisibility();
  reviewed=null;save.disabled=true;confirm.checked=false;q('[data-final]').hidden=true;msg.textContent='';
  const total=sum(),left=cents(fields.advance.value)-total;
  q('[data-total]').textContent='Ausgaben '+euro(total)+' · '+(left<0?'Zu viel ausgegeben '+euro(-left):'Erwartetes Rückgeld '+euro(left));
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
  if(el)row('Kontakt',read('name')||field(el,'contact').selectedOptions[0].textContent);
  row('Empfänger/in',read('legalName'));
  row('Anschrift',read('legalAddress'));
  row('Ausgezahlt von',el?fields.holder.value:'');
  row('Zahltag',date(read('date')));
  row('Betrag in bar',read('amount')&&Number.isFinite(cents(read('amount')))?euro(cents(read('amount'))):'');
  if(own){
   row('Grund für fehlenden Fremdbeleg',read('reason'));
   line('p','Interner Nachweis ohne Bestätigung des Empfängers. Weitere Nachweise beifügen.');
   row('Erstellt von','');
  }else{
   line('p','Mit meiner Unterschrift bestätige ich den vollständigen Empfang des oben angegebenen Betrags in bar.');
  }
  line('p','Kein gesonderter Umsatzsteuerausweis.');
  row('Ort und Datum','');
  row(own?'Unterschrift der erstellenden Person':'Unterschrift der empfangenden Person','');
  row('Geprüft durch','');
  document.body.append(page);
  try{window.print();}finally{page.remove();}
 }
 q('[data-blank]').onclick=()=>printPaper();
 function add(){
  const el=q('template').content.firstElementChild.cloneNode(true);
  const entry=field(el,'entry'),contact=field(el,'contact'),amount=field(el,'amount');
  const previous=items.lastElementChild;
  field(el,'date').value=previous?field(previous,'date').value:fields.date.value;
  field(el,'event').value=previous?field(previous,'event').value:'';
  function copyRecipient(){
   const fresh=['person','organisation'].includes(contact.value);
   for(const [key,source] of [['legalName','name'],['legalAddress','address']]){
    const target=field(el,key);
    if(target.value && target.value!==target.dataset.suggested)continue;
    const value=fresh?field(el,source).value:contact.selectedOptions[0].dataset[source]||'';
    target.value=target.dataset.suggested=value.length<=target.maxLength?value:'';
   }
  }
  function toggle(){
   const fresh=entry.value==='new',person=['person','organisation'].includes(contact.value);
   el.querySelector('[data-new]').hidden=!fresh;
   el.querySelector('[data-person]').hidden=!person;
   const mode=field(el,'proof').value,own=mode==='own',paper=mode!=='original';
   el.querySelector('[data-paper]').hidden=!paper;
   el.querySelector('[data-reason]').hidden=!own;
   el.querySelector('[data-original]').hidden=paper;
   el.querySelector('[data-sphere]').hidden=field(el,'category').value!=='artist';
   el.querySelector('[data-confirm-text]').textContent=own?'Barzahlung erfolgt. Eigenbeleg und Grund stimmen.':'Barzahlung erfolgt. Die unterschriebene Quittung liegt vor.';
   el.querySelectorAll('[data-new] [data-key]').forEach(node=>node.disabled=!!node.closest('[hidden]'));
   if(paper)copyRecipient();
   if(paper){field(el,'tax').value='0';field(el,'tax').disabled=true;}
   amount.readOnly=!fresh;
   if(!fresh)amount.value=entry.value?(Number(entry.selectedOptions[0].dataset.cents)/100).toFixed(2).replace('.',','):'';
   update();
  }
  entry.onchange=()=>{amount.value='';toggle();};
  contact.onchange=()=>{
   const category=field(el,'category');
   if(contact.selectedOptions[0].dataset.music==='1'){
    if(category.value==='general'||category.dataset.auto==='yes'){category.value='artist';category.dataset.auto='yes';}
   }else if(category.dataset.auto==='yes'){category.value='general';category.dataset.auto='';}
   for(const k of ['legalName','legalAddress'])field(el,k).value='';
   toggle();
  };
  field(el,'category').onchange=()=>{field(el,'category').dataset.auto='';toggle();};
  for(const key of ['name','address'])field(el,key).oninput=copyRecipient;
  field(el,'proof').onchange=()=>{
   const ref=field(el,'receipt'),mode=field(el,'proof').value;
   if(!ref.value||ref.value===ref.dataset.generated){
    const uid=Array.from(crypto.getRandomValues(new Uint8Array(6)),x=>x.toString(16).padStart(2,'0')).join('');
    ref.dataset.generated=ref.value=mode==='original'?'':(mode==='own'?'EB-':'BQ-')+uid;
   }
   field(el,'tax').value='';
   toggle();
  };
  el.querySelector('[data-print]').onclick=()=>printPaper(el);
  el.oninput=e=>{if(e.target!==field(el,'proofConfirmed'))field(el,'proofConfirmed').checked=false;};
  el.querySelector('[data-remove]').onclick=()=>{el.remove();update();};
  items.append(el);toggle();if(previous)entry.focus();
 }
 function payload(){
  const data=Object.fromEntries(['source','target','holder','date','returnedOn','opening','advance','returned'].map(k=>[k,fields.namedItem(k)?.value.trim()||'']));
  if(fields.opening?.disabled)data.opening='';
  for(const name of ['withdrawal','deposit']){
   const select=fields.namedItem(name);
   data[name]=select.value;data[name+'Version']=select.selectedOptions[0].dataset.version||'';
  }
  data.rows=lines().map(el=>{
   const row=Object.fromEntries(Array.from(el.querySelectorAll('[data-key]:enabled'),input=>[input.dataset.key,input.value.trim()]));
   if(row.proof&&row.proof!=='original'){
    row.tax='0';
    if(!field(el,'proofConfirmed').checked)delete row.proofConfirmed;
   }
   row.version=field(el,'entry').selectedOptions[0].dataset.version;
   row.contactVersion=field(el,'contact').selectedOptions[0].dataset.version;
   if(row.entry==='new')row.entry='';
   return row;
  });
  return data;
 }
 form.onsubmit=e=>e.preventDefault();
 form.oninput=event=>{if(event.target!==confirm)update();};
 fields.date.onchange=()=>{if(lines().length===1)field(items.firstElementChild,'date').value=fields.date.value;update();};
 function chooseBank(select,date,amount){
  const opt=select.selectedOptions[0],old=date.value;
  amount.readOnly=date.readOnly=!!opt.value;
  amount.value=opt.value?(Number(opt.dataset.amount)/100).toFixed(2).replace('.',','):'';
  if(opt.value){
   date.value=opt.dataset.date;
   if(select===fields.withdrawal){
    for(const row of lines())if(field(row,'date').value===old)field(row,'date').value=date.value;
    if(!fields.deposit.value)fields.returnedOn.value=date.value;
   }
  }
  update();
 }
 fields.withdrawal.onchange=()=>chooseBank(fields.withdrawal,fields.date,fields.advance);
 fields.deposit.onchange=()=>chooseBank(fields.deposit,fields.returnedOn,fields.returned);
 confirm.onchange=()=>{save.disabled=!confirm.checked||!reviewed;};
 q('[data-add]').onclick=add;
 q('[data-review]').onclick=()=>{
  update();if(!form.reportValidity())return;
  const data=payload(),total=sum(),rest=cents(data.returned),advance=cents(data.advance);
  if(!Number.isFinite(total+rest+advance)||total<=0||total+rest!==advance){
   msg.textContent='Bitte Beträge und Rückgeld prüfen. Differenz '+euro(advance-total-rest)+'.';return;
  }
  const list=q('[data-list]');list.replaceChildren();
  const line=text=>{const p=document.createElement('p');p.textContent=text;list.append(p);};
  if(data.withdrawal)line('Vorhandene Abhebung · '+fields.withdrawal.selectedOptions[0].textContent);
  if(data.deposit)line('Vorhandene Einzahlung · '+fields.deposit.selectedOptions[0].textContent);
  line(data.holder+' · '+data.date+' · '+euro(advance)+' entnommen'+(data.opening?' aus '+euro(cents(data.opening))+' Anfangsbestand':''));
  data.rows.forEach((row,i)=>{
   const el=items.children[i];
   const label=row.entry?field(el,'entry').selectedOptions[0].textContent:(row.name?'Neuer Kontakt '+row.name:field(el,'contact').selectedOptions[0].textContent)+' · '+row.description+' · '+row.receipt+' · '+euro(cents(row.amount));
   line(row.date+' · '+row.event+' · '+label);
   if(row.legalName)line((row.proof==='own'?'Eigenbeleg':'Barquittung')+' · '+row.legalName+' · '+row.legalAddress+(row.reason?' · '+row.reason:''));
  });
  line(euro(total)+' ausgegeben · '+euro(rest)+' am '+data.returnedOn+' zurückgegeben.');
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
   form.replaceChildren('Gespeichert. '+euro(result.paid)+' bezahlt, '+euro(result.returned)+' zurückgegeben. Belege '+result.receipts.join(', ')+'. ',link);
  }catch(e){update();msg.textContent=e instanceof SyntaxError?'Keine Bestätigung erhalten. Zuerst das Kassenbuch prüfen.':e.message;}
  finally{form.inert=false;}
 };
 add();
 if(fields.withdrawal.value)fields.withdrawal.onchange();
 if(fields.deposit.value)fields.deposit.onchange();
});
