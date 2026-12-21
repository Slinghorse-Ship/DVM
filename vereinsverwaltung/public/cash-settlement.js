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
 function update(){
  reviewed=null;save.disabled=true;confirm.checked=false;q('[data-final]').hidden=true;msg.textContent='';
  const total=sum(),left=cents(fields.advance.value)-total;
  q('[data-total]').textContent='Ausgaben '+euro(total)+' · '+(left<0?'Zu viel ausgegeben '+euro(-left):'Erwartetes Rückgeld '+euro(left));
  q('[data-add]').disabled=lines().length>=30;
  lines().forEach((el,i)=>{
   el.querySelector('legend').textContent='Ausgabe '+(i+1);
   el.querySelector('[data-remove]').hidden=lines().length===1;
  });
 }
 function add(){
  const el=q('template').content.firstElementChild.cloneNode(true);
  const entry=field(el,'entry'),contact=field(el,'contact'),amount=field(el,'amount');
  const previous=items.lastElementChild;
  field(el,'date').value=previous?field(previous,'date').value:fields.date.value;
  field(el,'event').value=previous?field(previous,'event').value:'';
  function toggle(){
   const fresh=entry.value==='new',person=['person','organisation'].includes(contact.value);
   el.querySelector('[data-new]').hidden=!fresh;
   el.querySelector('[data-person]').hidden=!person;
   el.querySelectorAll('[data-new] [data-key]').forEach(node=>node.disabled=!!node.closest('[hidden]'));
   amount.readOnly=!fresh;
   if(!fresh)amount.value=entry.value?(Number(entry.selectedOptions[0].dataset.cents)/100).toFixed(2).replace('.',','):'';
   update();
  }
  entry.onchange=()=>{amount.value='';toggle();};
  contact.onchange=()=>{if(contact.value==='person'||contact.value==='organisation')field(el,'category').value='artist';toggle();};
  el.querySelector('[data-remove]').onclick=()=>{el.remove();update();};
  items.append(el);toggle();if(previous)entry.focus();
 }
 function payload(){
  const data=Object.fromEntries(['source','target','holder','date','returnedOn','opening','advance','returned'].map(k=>[k,fields.namedItem(k)?.value.trim()||'']));
  data.rows=lines().map(el=>{
   const row=Object.fromEntries(Array.from(el.querySelectorAll('[data-key]:enabled'),input=>[input.dataset.key,input.value.trim()]));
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
  line(data.holder+' · '+data.date+' · '+euro(advance)+' entnommen'+(data.opening?' aus '+euro(cents(data.opening))+' Anfangsbestand':''));
  data.rows.forEach((row,i)=>{
   const el=items.children[i];
   const label=row.entry?field(el,'entry').selectedOptions[0].textContent:(row.name?'Neuer Kontakt '+row.name:field(el,'contact').selectedOptions[0].textContent)+' · '+row.description+' · '+row.receipt+' · '+euro(cents(row.amount));
   line(row.date+' · '+row.event+' · '+label);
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
});
