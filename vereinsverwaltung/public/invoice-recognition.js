window.KulturhusPage.register('invoice-recognition', pageContext => {
 const {fetch, timeout: setTimeout} = pageContext;
 class PageMutationObserver extends MutationObserver { constructor(callback) { super(callback); pageContext.cleanup(() => this.disconnect()); } }
 (()=>{'use strict';document.querySelectorAll('[data-invoice-recognition]').forEach(box=>{
 const t=(source,values={})=>window.KulturhusInvoiceEntryText(box,source,values);
 const form=box.closest('form'),status=box.querySelector('[data-recognition-status]'),fieldsHost=box.querySelector('[data-recognition-fields]'),lineHost=box.querySelector('[data-recognition-lines]'),adoptButton=box.querySelector('[data-position-adopt]'),editor=box.querySelector('[data-position-editor]'),enabled=box.querySelector('[data-positions-enabled]'),reviewed=box.querySelector('[data-positions-reviewed]'),sumHost=box.querySelector('[data-position-sum]'),options=JSON.parse(box.dataset.itemOptions||'[]'),inventoryOptions=JSON.parse(box.dataset.inventoryOptions||'{}');let result={},rowIndex=0;
 box.querySelector('[data-recognition-run]')?.removeAttribute('hidden');box.querySelector('[data-position-add]')?.removeAttribute('hidden');
 const hasDeduction=items=>Array.isArray(items)&&items.some(item=>String(item.line_amount||'').startsWith('-'));
 function readingStatus(data){
  if(data?.state==='failed')return data.error||t('Auslesen nicht möglich. Sie können die Angaben selbst eingeben.');
  if(data?.state==='running')return t('Auslesen läuft bereits. Bitte kurz warten.');
  const fields=data?.fields||{};
  if(!Object.keys(fields).length)return t('Noch keine Angaben erkannt. Sie können die Rechnung selbst ausfüllen.');
  if(fields.Belegart==='Gutschrift')return t('Gutschrift erkannt. Bitte nicht als normale Ausgabe speichern. Der Betrag wurde nicht übernommen.');
  if(fields['Rechnungsbetrag brutto']&&(fields.Währung!=='EUR'||fields.Belegart!=='Rechnung')){
   return t('Betrag nicht übernommen. Prüfen Sie, ob es sich um eine Rechnung in Euro handelt.');
  }
  if(!fields['Rechnungsbetrag brutto'])return t('Kein eindeutiger Gesamtbetrag erkannt. Bitte prüfen Sie den Betrag einschließlich Steuern am Original.');
  return t('Bitte prüfen Sie die erkannten Angaben. Ihre eigenen Eingaben bleiben erhalten.');
 }
 function showIssuer(data,edited){
  const fields=data?.fields||{},supplierBox=form.querySelector('[data-invoice-supplier]');
  const company=typeof fields.Rechnungssteller==='string'?fields.Rechnungssteller.trim():'';
  if(!company){
   if(data?.state==='ready'||data?.state==='failed'){
    const notice=document.createElement('p');
    notice.textContent=supplierBox?t('Keine Firma erkannt. Suchen Sie unten nach dem Firmennamen auf der Rechnung.'):t('Keine Firma erkannt. Geben Sie den Firmennamen von der Rechnung ein.');
    fieldsHost.append(notice);
    if(supplierBox){
     delete supplierBox._recognitionSupplier;
     supplierBox.dispatchEvent(new CustomEvent('invoice-supplier-reset'));
    }
   }
   return;
  }
  const notice=document.createElement('p');
  notice.dataset.recognizedIssuer='';
  notice.textContent=t('Erkannter Lieferant: ')+company;
  fieldsHost.append(notice);
  const address=fields['Anschrift Rechnungssteller'];
  if(typeof address==='string'&&address.trim()){
   const detail=document.createElement('p');
   detail.textContent=address.trim().replace(/\s*\n\s*/g,' · ');
   fieldsHost.append(detail);
  }
  if(!supplierBox||box.dataset.posted==='1')return;
  const select=supplierBox.querySelector('[name=supplier_contact]');
  if(!select)return;
  const previous=supplierBox._recognitionSupplier;
  supplierBox._recognitionSupplier={
   name:company,address:fields['Anschrift Rechnungssteller']||'',email:fields['E-Mail Rechnungssteller']||'',
   phone:fields['Telefon Rechnungssteller']||'',iban:fields.IBAN||'',bic:fields.BIC||'',
   payment_method:fields.Zahlungsart||'',bank_accounts:Array.isArray(data?.bank_accounts)?data.bank_accounts:[]
  };
  if(select.value){
   if(previous&&previous.name!==company)supplierBox.querySelector('[data-supplier-status]').textContent=t('Die erkannte Firma hat sich geändert. Bitte prüfen Sie Ihre Auswahl.');
   supplierBox.dispatchEvent(new CustomEvent('invoice-supplier-bank-check'));
   return;
  }
  if(edited.has(select))return;
  supplierBox.dispatchEvent(new CustomEvent('invoice-supplier-proposal',{detail:supplierBox._recognitionSupplier}));
 }
 if(box.hasAttribute('data-simple-invoice')){
  const initial=new Map([...form.querySelectorAll('input,textarea,select')].map(field=>[field,field.value])),edited=new Set();let applying=false;
  const canFill=field=>field&&!edited.has(field)&&box.dataset.posted!=='1'&&(field.value===''||field.value===initial.get(field));
  form.addEventListener('input',event=>{if(!applying)edited.add(event.target);});form.addEventListener('change',event=>{if(!applying)edited.add(event.target);});
  const make=(tag,text)=>{const node=document.createElement(tag);if(text!==undefined)node.textContent=text;return node;};
  const toDate=value=>{const raw=String(value||'').trim();if(/^\d{4}-\d{2}-\d{2}$/.test(raw))return raw;const match=raw.match(/^(\d{1,2})[.]\s*(\d{1,2})[.]\s*(\d{4})$/);return match?match[3]+'-'+match[2].padStart(2,'0')+'-'+match[1].padStart(2,'0'):raw;};
  function renderSimple(data){const fields=data?.fields||{};fieldsHost.replaceChildren();showIssuer(data,edited);for(const warning of new Set(data?.warnings||[]))if(typeof warning==='string')fieldsHost.append(make('p',warning));status.textContent=readingStatus(data);
   const selectedSupplier=form.querySelector('[name=supplier_contact]');
   const keepSupplier=selectedSupplier&&(selectedSupplier.value!==''||edited.has(selectedSupplier)||box.dataset.posted==='1');
   const map={'Rechnungssteller':'counterparty','Rechnungsnummer':'supplier_reference','Rechnungsdatum':'document_date','Fälligkeit':'due_date','Rechnungsbetrag brutto':'amount'};applying=true;for(const [label,target] of Object.entries(map)){let value=fields[label];if(typeof value!=='string'||value.trim()==='')continue;const field=form.querySelector('[name='+target+']');if(!canFill(field)||(target==='counterparty'&&keepSupplier))continue;if(target==='amount'&&(fields['Währung']!=='EUR'||fields['Belegart']!=='Rechnung'))continue;field.value=target==='amount'?value.replace('.',','):target.includes('date')||target==='due_date'?toDate(value):value;initial.set(field,field.value);field.dispatchEvent(new Event('input',{bubbles:true}));}applying=false;
   if(fields.IBAN)fieldsHost.append(make('p',t('IBAN erkannt: ')+fields.IBAN+t('. Bitte die Empfängerbank am Original prüfen.')));if(fields.Zahlungsart)fieldsHost.append(make('p',t('Zahlungsart laut Rechnung: ')+fields.Zahlungsart+t('. Dies ist kein Zahlungsnachweis.')));}
  box.querySelector('[data-recognition-run]')?.addEventListener('click',async event=>{const button=event.currentTarget;button.disabled=true;status.textContent=t('Rechnung wird ausgelesen. Ihre Eingaben bleiben erhalten …');try{const data=new FormData();data.set('csrf',form.querySelector('[name=csrf]').value);data.set('doc',box.dataset.doc);data.set('revision',box.dataset.revision);const response=await fetch(box.dataset.url,{method:'POST',body:data,credentials:'same-origin',headers:{Accept:'application/json'}}),body=await response.json();if(!response.ok)throw Error(body.error||t('Erkennung nicht verfügbar.'));renderSimple(body.result||body);}catch(error){status.textContent=error.message+t(' Die bisherigen Eingaben bleiben erhalten.');}finally{button.disabled=false;}});renderSimple(JSON.parse(box.dataset.seed||'{}'));return;
 }
 const el=(tag,text)=>{const e=document.createElement(tag);if(text!==undefined)e.textContent=text;return e;},fieldMap={'Rechnungssteller':'counterparty','Rechnungsnummer':'supplier_reference','Rechnungsdatum':'document_date','Fälligkeit':'due_date','Rechnungsbetrag brutto':'amount','Umsatzsteuerbetrag':'positions_tax_total'};
 function cents(value){const m=String(value).trim().match(/^(\d{1,8})(?:[.,](\d{1,2}))?$/);return m?Number(m[1])*100+Number((m[2]||'').padEnd(2,'0')):null;}
 const decimal=n=>(n/100).toFixed(2).replace('.',',');
 let hydrating=true;box.dataset.hydrating='1';
 const initialReview=box.dataset.posted==='1'?{reviewed:reviewed.checked,round:box.querySelector('[data-tax-rounding]').checked}:null;
 // Pausing individual positions changes their use, not the retained draft.
 form.addEventListener('formdata',event=>{
  if(enabled.checked){if(form.elements.namedItem('invoice_form_version')){event.formData.delete('invoice_form_complete');event.formData.append('invoice_form_complete',form.elements.namedItem('request_key').value);}return;}
  const append=(name,value)=>{
   if(typeof value==='string'){event.formData.append(name,value);return;}
   if(!value||typeof value!=='object')return;
   const list=Array.isArray(value)&&value.every(child=>typeof child==='string');
   for(const[key,child]of Object.entries(value))append(name+(list?'[]':'['+key+']'),child);
  };
  [...editor.children].forEach((row,index)=>{
   let draft=row._originalPausedDraft;
   if(!draft||row._pausedDraftEdited){
    draft={};
    for(const field of row.querySelectorAll('[data-field]')){
     const key=field.dataset.field;
     if(key==='items')(draft.items??=[]).push(field.value);else draft[key]=field.value;
    }
    const inventory=row._inventoryDraft?.draft();if(inventory)draft.new_item=inventory;else if(!row._inventoryDraft&&row._originalPausedDraft?.new_item)draft.new_item=structuredClone(row._originalPausedDraft.new_item);
   }
   append('invoice_positions['+index+']',draft);
  });
  if(form.elements.namedItem('invoice_form_version')){event.formData.delete('invoice_form_complete');event.formData.append('invoice_form_complete',form.elements.namedItem('request_key').value);}
 });
 const roundLabel=box.querySelector('[data-tax-rounding-label]'),roundCheck=box.querySelector('[data-tax-rounding]'),roundText=box.querySelector('[data-tax-rounding-text]');
 function roundingHint(){let total=0;const rows=[...editor.children],rates=new Set();const computed=rows.map((r,i)=>{const gross=cents(r.querySelector('[data-field=amount]').value),rate=Number(r.querySelector('[data-field=tax_rate]').value);rates.add(rate);const tax=gross===null?0:Math.floor((gross*rate+Math.floor((100+rate)/2))/(100+rate));total+=tax;return{i,gross,tax,rate,fraction:(gross||0)*rate-tax*(100+rate)};});const expected=cents(form.querySelector('[name=positions_tax_total]').value),delta=expected===null?0:expected-total,possible=enabled.checked&&rows.every(r=>r.querySelector('[data-field=price_basis]').value!=='')&&computed.every(r=>r.gross!==null&&r.gross>0)&&computed.reduce((sum,r)=>sum+r.gross,0)===cents(form.querySelector('[name=amount]').value)&&delta!==0&&rates.size===1&&[...rates][0]>0&&Math.abs(delta)<=Math.floor((rows.length+1)/2);roundLabel.hidden=!possible;roundCheck.disabled=!possible;roundCheck.required=possible;if(!possible){roundCheck.checked=false;return;}computed.sort((a,b)=>(delta>0?b.fraction-a.fraction:a.fraction-b.fraction)||a.i-b.i);const affected=computed.slice(0,Math.abs(delta)).map(r=>t('Position ')+(r.i+1)+': '+decimal(r.tax)+' → '+decimal(r.tax+(delta>0?1:-1))+' €').join('; ');roundText.textContent=t('Ich bestätige die Gesamtsteuer {tax} € laut Original und die Rundungsverteilung ({allocation}). Bruttobeträge bleiben unverändert.',{tax:decimal(expected),allocation:affected});}
 function update(){let sum=0,valid=true;const rows=[...editor.children];rows.forEach((r,i)=>{r.querySelectorAll('[data-field]').forEach(input=>{input.name='invoice_positions['+i+']['+input.dataset.field+']'+(input.dataset.field==='items'?'[]':'');input.disabled=!enabled.checked;});r._inventoryDraft?.sync({index:i,enabled:enabled.checked});r.querySelector('legend').textContent=t('Artikel {number}',{number:i+1});const inputTax=r.querySelector('[data-field=input_tax]'),bookingKey=r.querySelector('[data-field=booking_key]');if(bookingKey)bookingKey.setCustomValidity(inputTax?.value==='none'&&bookingKey.value?t('Kein Vorsteuerabzug: BU-Schlüssel leer lassen. Die Umsatzsteuer laut Rechnung bleibt erhalten.'):'');const account=r.querySelector('[data-field=account]'),selection=r.querySelector('[data-accounting-selected]');if(selection){const text=account?.value?t('Ausgewähltes Steuerkonto: ')+account.selectedOptions[0].textContent:'';if(selection.textContent!==text)selection.textContent=text;selection.hidden=!text;}const n=cents(r.querySelector('[data-field=amount]').value);if(n!==null)sum+=n;if(n===null||n<=0||r.querySelector('[data-field=price_basis]')?.value==='')valid=false;});const total=cents(form.querySelector('[name=amount]').value);sumHost.textContent=rows.length?t('Positionssumme: ')+decimal(sum)+' € · '+(valid&&sum===total?t('stimmt.'):t('Noch prüfen.')):t('Keine Positionen erfasst.');reviewed.disabled=!enabled.checked;reviewed.setCustomValidity(enabled.checked&&(!valid||sum!==total||!rows.length)?t('Positionen und Gesamtsumme prüfen.'):'');reviewed.required=enabled.checked;const newCount=enabled.checked?rows.filter(r=>r._inventoryDraft?.enabled).length:0,save=form.querySelector('[data-invoice-save]'),saveSummary=form.querySelector('[data-inventory-save-summary]');if(save)save.textContent=t('Rechnung speichern');if(saveSummary){saveSummary.hidden=!newCount;saveSummary.textContent=t(newCount===1?t('{count} Inventareintrag wird mit gespeichert.'):t('{count} Inventareinträge werden mit gespeichert.'),{count:newCount});}roundingHint();form.dispatchEvent(new Event('invoice-review-update'));}
 form.addEventListener('invoice-tax-year-change',event=>{const choices=event.detail?.options||{},fallback=event.detail?.fallback===true;for(const row of editor.children){const accounting=row._accounting;if(!accounting)continue;const manual=accounting.dataset.edited==='1'||box.dataset.posted==='1';accounting.dataset.filling='1';for(const key of ['sphere','account','booking_key']){const field=row.querySelector('[data-field='+key+']');if(!field)continue;const selected=field.value;field.replaceChildren(new Option(key==='booking_key'?t('Ohne gesonderten Schlüssel'):t('Noch offen'),''));for(const [value,name]of Object.entries(choices[key]||{}))field.append(new Option(name,value));if(selected&&!Object.hasOwn(choices[key]||{},selected))field.append(new Option(selected+t(' · Rechnungsjahr erneut prüfen'),selected));field.value=selected;field.dispatchEvent(new Event('change',{bubbles:true}));}delete accounting.dataset.filling;delete accounting.dataset.proposed;accounting.querySelector('[data-accounting-notice]').textContent=fallback?t('Aktueller geprüfter SKR42-Katalog ')+(choices.catalog_year||'')+t(' für historischen Beleg; Originaljahr bleibt erhalten.'):event.detail?.supported?(manual?t('Rechnungsjahr geändert: eigene Kontierung mit dem Jahreskontenplan prüfen.'):t('Kontierung für das Rechnungsjahr erneut prüfen.')):t('Bitte zuerst ein gültiges Rechnungsdatum eingeben.');}reviewed.checked=false;update();scheduleAccounting();});
 function addRow(data={}){const originalPausedDraft=hydrating&&box.dataset.posted==='1'?structuredClone(data):null;if(!data.price_base_quantity&&data.source_hint){try{const original=JSON.parse(data.source_hint);if(typeof original.price_base_quantity==='string'){data.price_base_quantity=original.price_base_quantity;data.original_unit_price=original.unit_price;}}catch{}}if(editor.children.length>=50){status.textContent=t('Höchstens 50 Positionen. Größere Rechnungen zunächst als geprüften Gesamtbetrag erfassen.');return;}const row=el('fieldset');row._originalPausedDraft=originalPausedDraft;for(const type of ['input','change'])row.addEventListener(type,()=>{if(!hydrating)row._pausedDraftEdited=true;});row.append(el('legend','Rechnungsposition'));
  for(const [key,label]of[['description',t('Beschreibung / Position laut Rechnung')],['amount',t('Positionsbetrag einschließlich Steuern (€)')]]){const l=el('label',label),input=el('input');input.dataset.field=key;input.value=data[key]||'';input.maxLength=key==='description'?300:30;input.required=true;if(key==='amount')input.inputMode='decimal';l.append(input);row.append(l);}
  const taxLabel=el('label',t('Steuersatz laut Rechnung')),tax=el('select');tax.dataset.field='tax_rate';tax.append(new Option(t('Bitte prüfen'),''));for(const value of['0','7','19'])tax.append(new Option(value+' %',value));tax.value=data.tax_rate||'';tax.required=true;taxLabel.append(tax);row.append(taxLabel);
  const calculator=el('div');calculator.dataset.positionPrices='';
  const qtyLabel=el('label',t('Menge')),qty=el('input');qty.inputMode='decimal';qty.dataset.field='quantity';qty.value=data.quantity||'1';qtyLabel.append(qty);
  const priceLabel=el('label',t('Einzelpreis (€)')),price=el('input');price.inputMode='decimal';price.dataset.field='unit_price';price.value=data.unit_price||'';priceLabel.append(price);
  const basisLabel=el('label',t('Der Einzelpreis ist')),basis=el('select');basis.dataset.field='price_basis';basis.required=true;basis.add(new Option(t('Bitte auswählen: Netto oder Brutto?'),''));basis.add(new Option(t('Brutto (einschließlich Steuern)'),'gross'));basis.add(new Option(t('Netto (zuzüglich Steuern)'),'net'));basis.value=data.price_basis===undefined?'gross':data.price_basis;basisLabel.append(basis);
  const calculate=el('button',t('Positionsbetrag ausrechnen und übernehmen')),calcStatus=el('p');calculate.type='button';calcStatus.setAttribute('role','status');
  calculate.onclick=()=>{if(data.price_base_quantity&&Number(data.price_base_quantity)!==1&&price.value===(data.original_unit_price??data.unit_price)){calcStatus.textContent=t('Der XML-Preis gilt für {count} Einheiten. Trage zuerst den geprüften Preis je einer Einheit ein; die ursprüngliche Positionssumme bleibt erhalten.',{count:data.price_base_quantity});return;}const quantity=Number(qty.value.replace(',','.')),unit=cents(price.value),rate=tax.value;if(!/^\d+(?:[.,]\d{1,3})?$/.test(qty.value)||!(quantity>0&&quantity<=1000000)||unit===null||!['0','7','19'].includes(rate)||!['gross','net'].includes(basis.value)){calcStatus.textContent=t('Menge, Einzelpreis und Steuersatz laut Original prüfen.');return;}const gross=Math.round(quantity*unit*(basis.value==='net'?(100+Number(rate))/100:1));if(!Number.isSafeInteger(gross)||gross<=0||gross>9999999999){calcStatus.textContent=t('Positionsbetrag liegt außerhalb des zulässigen Bereichs.');return;}row.querySelector('[data-field=amount]').value=decimal(gross);row.querySelector('[data-field=amount]').setCustomValidity('');unresolved=false;amountLabel.textContent=t('Positionsbetrag einschließlich Steuern (€)');reviewed.checked=false;roundCheck.checked=false;update();calcStatus.textContent=t('Bruttobetrag {amount} € übernommen. Rundung und Original prüfen.',{amount:decimal(gross)});};
  const amountInput=row.querySelector('[data-field=amount]'),amountLabel=amountInput.parentElement.firstChild;let unresolved=basis.value==='';
  if(unresolved){amountLabel.textContent=t('Erkannter Positionsbetrag (€) – Netto / Brutto noch prüfen');amountInput.setCustomValidity(t('Bitte die Netto-/Bruttobasis am Original auswählen.'));calcStatus.textContent=t('Erkannte Zahlen bleiben erhalten. Wähle zuerst, ob der Einzelpreis und Positionsbetrag netto oder brutto angegeben sind.');}
  basis.addEventListener('change',()=>{if(unresolved&&basis.value!==''){const raw=cents(amountInput.value),rate=tax.value;if(basis.value==='net'&&(!['0','7','19'].includes(rate)||raw===null)){calcStatus.textContent=t('Steuersatz prüfen und anschließend Positionsbetrag ausrechnen und übernehmen.');return;}if(basis.value==='net')amountInput.value=decimal(Math.round(raw*(100+Number(rate))/100));unresolved=false;amountLabel.textContent=t('Positionsbetrag einschließlich Steuern (€)');amountInput.setCustomValidity('');calcStatus.textContent=t('Basis bewusst gewählt. Gesamtbetrag und Originalabweichungen bleiben zu prüfen.');}reviewed.checked=false;roundCheck.checked=false;update();});
  const unitLabel=el('label',t('Einheit (z. B. Stück oder Satz)')),unitInput=el('input');unitInput.dataset.field='unit';unitInput.maxLength=30;unitInput.value=data.unit||'';unitLabel.append(unitInput);const noteLabel=el('label',t('Rundung / abweichender Positionsbetrag laut Original (falls nötig)')),note=el('input');note.dataset.field='calculation_note';note.maxLength=300;note.value=data.calculation_note||'';noteLabel.append(note);const source=el('input');source.type='hidden';source.dataset.field='source_hint';source.value=data.source_hint||'';if(source.value){const hint=el('details');hint.append(el('summary',t('Ausgelesene Originalzeile')),el('p',source.value));calculator.append(hint);}const priceGrid=el('div');priceGrid.className='invoice-position-price-grid';priceGrid.append(qtyLabel,unitLabel,priceLabel,basisLabel);const priceExtra=el('details');priceExtra.className='invoice-price-extra';priceExtra.append(el('summary',t('Preis neu berechnen oder Rundung erläutern')),calculate,calcStatus,noteLabel);if(data.calculation_note||data.price_base_quantity&&Number(data.price_base_quantity)!==1||data.price_basis==='')priceExtra.open=true;calculator.append(priceGrid,priceExtra,source);if(data.price_base_quantity&&Number(data.price_base_quantity)!==1){const warning=el('p',t('XML-Preis: {price} € für {count} Einheiten. Kein Preis je einem Stück. Prüfe den Positionsbetrag und erläutere die Preisbasis unter Rundung / abweichender Positionsbetrag, oder trage den geprüften Stückpreis ein.',{price:data.original_unit_price??data.unit_price,count:data.price_base_quantity}));warning.dataset.priceBaseWarning='';calculator.prepend(warning);}if(data.unit_price&&cents(data.unit_price)===null){const warning=el('p',t('Der Original-Einzelpreis {price} € hat mehr als zwei Nachkommastellen. Er bleibt hier sichtbar. Für die Erfassung prüfe einen Preis je Einheit in Cent oder lasse das optionale Einzelpreisfeld leer; der Originalwert bleibt im gespeicherten Originalhinweis erhalten.',{price:data.unit_price}));calculator.prepend(warning);}row.append(calculator);
  if(options.length||(Array.isArray(data.items)&&data.items.length)){const details=el('details');details.dataset.existingInventory='';details.append(el('summary',t('Vorhandenen Gegenstand zuordnen')));const choice=el('select');choice.append(new Option(t('Gegenstand auswählen'),''));choice.dataset.selectSearch='';for(const o of options.filter(o=>o.candidate!==false))choice.append(new Option(o.label,o.id));const picks=el('div'),add=el('button',t('Diesen Gegenstand zuordnen'));add.type='button';add.className='secondary';add.dataset.existingInventoryAdd='';function syncChoices(){for(const option of choice.options)if(option.value)option.disabled=[...picks.querySelectorAll('input')].some(i=>i.value.split('|')[0]===option.value.split('|')[0]);if(choice.selectedOptions[0]?.disabled)choice.value='';}function pick(id,original=false){if(!id||(!original&&[...picks.querySelectorAll('input')].some(i=>i.value.split('|')[0]===id.split('|')[0])))return;const o=options.find(o=>o.id===id);if(!o&&box.dataset.posted!=='1')return;const duplicate=[...picks.querySelectorAll('input')].filter(i=>i.value.split('|')[0]===id.split('|')[0]).length;const p=el('p',(o?.label||(box.dataset.inventoryUnavailable||t('Ursprüngliche Inventarzuordnung derzeit nicht verfügbar')))+(duplicate?t(' · ursprüngliche Mehrfachzuordnung {number}',{number:duplicate+1}):'')+' '),input=el('input');input.type='hidden';input.dataset.field='items';input.value=id;const remove=el('button',t('Zuordnung entfernen'));remove.type='button';remove.className='secondary';remove.onclick=()=>{row._pausedDraftEdited=true;p.remove();syncChoices();reviewed.checked=false;update();};p.append(input,remove);picks.append(p);if(!original)row._pausedDraftEdited=true;syncChoices();reviewed.checked=false;update();}add.onclick=()=>pick(choice.value);details.append(choice,add,picks);row.append(details);for(const id of(data.items||[]))pick(id,box.dataset.posted==='1');}
  row._inventoryDraft=window.KulturhusInvoiceInventory?.enhance({row,data,options:inventoryOptions,onChange:()=>{if(!hydrating)row._pausedDraftEdited=true;reviewed.checked=false;update();}});
  const accounting=el('details');accounting.open=false;accounting.className='invoice-position-accounting';accounting.append(el('summary',t('Details für die Buchhaltung')));accounting.append(el('p',t('Eine bekannte Sphäre kann bereits gewählt werden. Ein noch unbekanntes Steuerkonto darf offen bleiben.')));const accountingOptions=JSON.parse(box.dataset.accountingOptions||'{}');if(accountingOptions.account_help)accounting.append(el('small',accountingOptions.account_help));for(const [key,title]of [['sphere',t('Sphäre: Zu welchem Vereinsbereich gehört die Ausgabe?')],['account',t('Steuerkonto (SKR42): Was wurde bezahlt?')],['booking_key',t('BU-Schlüssel (SKR42): Steuerbehandlung (falls erforderlich)')]]){const label=el('label',title),select=el('select');select.dataset.field=key;select.dataset.selectSearch='';select.append(new Option(key==='booking_key'?t('Ohne gesonderten Schlüssel'):t('Noch offen'),''));for(const [value,name]of Object.entries(accountingOptions[key]||{}))select.append(new Option(name,value));if(data[key]&&!Object.hasOwn(accountingOptions[key]||{},data[key]))select.append(new Option(data[key]+t(' · erneut prüfen'),data[key]));select.value=data[key]||'';select.addEventListener('change',()=>{if(accounting.dataset.filling)return;accounting.dataset.edited='1';delete accounting.dataset.proposed;if((key==='sphere'||key==='account')&&!select.value){accounting.dataset.filling='1';for(const other of (key==='sphere'?['account','booking_key']:['booking_key'])){const field=row.querySelector('[data-field='+other+']');if(field){field.value='';field.dispatchEvent(new Event('change',{bubbles:true}));}}delete accounting.dataset.filling;}accounting.querySelector('[data-accounting-notice]').textContent=t('Eigene Kontierung – Sphäre und Steuerkonto gemeinsam prüfen.');reviewed.checked=false;update();});label.append(select);accounting.append(label);}const inputTaxEligibility=box.dataset.inputTaxEligibility||'';let inputTax;if(inputTaxEligibility==='no'){inputTax=el('input');inputTax.type='hidden';inputTax.value='none';inputTax.dataset.field='input_tax';accounting.append(el('p',t('Vorsteuerabzug: Nein – durch die Vereinseinstellung festgelegt.')));accounting.append(inputTax);}else{const inputTaxLabel=el('label',t('Darf der Verein die Steuer für diesen Einkauf zurückfordern?'));inputTax=el('select');inputTax.dataset.field='input_tax';for(const [value,name]of Object.entries({unknown:t('Noch klären'),none:t('Nein, der volle Betrag zählt als Kosten'),deductible:t('Ja, für diesen Einkauf geprüft')})){inputTax.append(new Option(name,value));}inputTax.value=data.input_tax||box.dataset.inputTaxDefault||'unknown';inputTax.addEventListener('change',()=>{reviewed.checked=false;update();});inputTaxLabel.append(inputTax);inputTaxLabel.append(el('small',t('Wenn Sie unsicher sind, wählen Sie „Noch klären“. Lassen Sie den Steuersatz vom Original stehen.')));row.append(inputTaxLabel);}const accountingSelected=el('p');accountingSelected.dataset.accountingSelected='';accounting.append(accountingSelected);const accountingNotice=el('p',t('Ohne eindeutige frühere Kontierung bleibt die Auswahl offen.'));accountingNotice.dataset.accountingNotice='';accounting.append(accountingNotice);const accountingHelp=el('a',t('Hilfe: Sphäre, Steuerkonto und BU'));accountingHelp.href='#invoice-accounting-help';accounting.append(accountingHelp);row.append(accounting);row._accounting=accounting;
  const remove=el('button',t('Position entfernen'));remove.type='button';remove.className='secondary invoice-position-remove';remove.onclick=()=>{row.remove();reviewed.checked=false;update();};row.append(remove);row.addEventListener('input',()=>{reviewed.checked=false;roundCheck.checked=false;update();});row.addEventListener('change',()=>{reviewed.checked=false;roundCheck.checked=false;update();});editor.append(row);update();form.dispatchEvent(new CustomEvent('invoice-position-added',{detail:{row}}));
 }
 let accountingTimer,accountingRequest=0;
 function accountingContext(){
  const wizard=form.querySelector('[data-invoice-classification]');
  const fields={supplier:'supplier_contact',date:'document_date',category:'category',purpose:'purpose'};
  const values=Object.fromEntries(Object.entries(fields).map(([key,name])=>[key,form.querySelector('[name='+name+']')?.value||'']));
  const positions=[...editor.children].map(row=>({
   description:row.querySelector('[data-field=description]').value,
   tax_rate:row.querySelector('[data-field=tax_rate]').value
  }));
  return {...values,activity:wizard?.dataset.activity||'',positions:JSON.stringify(positions)};
 }
 function scheduleAccounting(){
  if(hydrating)return;
  clearTimeout(accountingTimer);reviewed.checked=false;++accountingRequest;
  for(const button of editor.querySelectorAll('[data-history-choice]'))button.remove();
  for(const note of editor.querySelectorAll('[data-accounting-notice]')){
   note.textContent=t('Bitte die Zuordnung für diesen Artikel prüfen.');
  }
  update();accountingTimer=setTimeout(loadAccounting,350);
 }
 async function loadAccounting(){
  const context=accountingContext(),rows=[...editor.children],request=++accountingRequest;
  if(!enabled.checked||!context.supplier||!context.date||!rows.length||!context.purpose||context.purpose==='mixed'
    ||!box.dataset.accountingUrl||!context.activity)return;
  const signature=JSON.stringify(context);
  const current=()=>request===accountingRequest&&enabled.checked&&JSON.stringify(accountingContext())===signature;
  const payload=new FormData();payload.set('csrf',form.querySelector('[name=csrf]').value);payload.set('doc',box.dataset.doc);
  for(const [key,value] of Object.entries(context))payload.set(key,value);
  try{
   const response=await fetch(box.dataset.accountingUrl,{method:'POST',body:payload,credentials:'same-origin'});
   const data=await response.json();if(!response.ok||!current())return;
   const options=JSON.parse(box.dataset.accountingOptions||'{}');
   rows.forEach((row,i)=>{
    const a=row._accounting,suggestion=data.suggestions?.[i];
    if(!suggestion||!a||!row.isConnected)return;
    const field=key=>row.querySelector('[data-field='+key+']');
    const empty=()=>['sphere','account','booking_key'].every(k=>!field(k).value);
    if(!empty()||a.dataset.edited||row.querySelector('[data-line-suggestion][data-rule-kind=custom]:not([hidden])'))return;
    const button=el('button',t('Wie beim letzten passenden Einkauf zuordnen · {area} · {account}',{
     area:options.sphere?.[suggestion.sphere]||suggestion.sphere,
     account:options.account?.[suggestion.account]||suggestion.account
    }));
    button.type='button';button.className='btn btn-outline theme-secondary';button.dataset.historyChoice='';
    button.addEventListener('click',()=>{
     button.remove();
     if(!current()||!empty()||a.dataset.edited)return;
     for(const key of ['sphere','account']){
      const select=field(key),value=suggestion[key];
      if(![...select.options].some(o=>o.value===value))select.add(new Option(value+t(' · vorgeschlagen'),value));
      select.value=value;select.dispatchEvent(new Event('change',{bubbles:true}));
     }
     a.querySelector('[data-accounting-notice]').textContent=t('Aus einer früheren Buchung übernommen. Bitte die Steuer für diesen Einkauf gesondert prüfen.');
     reviewed.checked=false;update();
    });
    a.before(button);
   });
  }catch{/* The invoice remains usable while history is unavailable. */}
 }
 form.addEventListener('change',e=>{
  if(e.target.matches('[name=supplier_contact],[name=document_date],[name=category],[name=purpose],[data-field=tax_rate],[data-positions-enabled],[data-classification-area],[data-classification-event-kind],[data-classification-asset-kind],[data-classification-special]'))scheduleAccounting();
  if(e.target.matches('[data-field=sphere],[data-field=account],[data-field=booking_key]'))e.target.closest('fieldset')?.querySelector('[data-history-choice]')?.remove();
 });
 editor.addEventListener('input',e=>{if(e.target.matches('[data-field=description]'))scheduleAccounting();});

 const initialValues=new Map([...form.querySelectorAll('input,textarea,select')].map(e=>[e,e.value])),edited=new Set();let applying=false;
 form.addEventListener('input',event=>{if(!applying)edited.add(event.target);});form.addEventListener('change',event=>{if(!applying)edited.add(event.target);});
 const canFill=dest=>dest&&!edited.has(dest)&&box.dataset.posted!=='1'&&(dest.value===''||dest.value===initialValues.get(dest));
  function render(data){result=data||{};fieldsHost.replaceChildren();if(!editor.children.length)lineHost.replaceChildren();const fields=result.fields||{};if(adoptButton){adoptButton.hidden=editor.children.length>0||!Array.isArray(result.items)||!result.items.length;adoptButton.textContent=result.items?.length?t('Erkannte Positionen übernehmen'):t('Positionen übernehmen');}status.textContent=readingStatus(result);
  if(result.tax_hint||result.state==='failed'){
   box._taxHint=result.tax_hint||{};
   form.dispatchEvent(new CustomEvent('invoice-tax-hint',{detail:box._taxHint}));
  }
  showIssuer(data,edited);
  for(const warning of new Set(result.warnings||[]))if(typeof warning==='string')fieldsHost.append(el('p',warning));
  if(typeof fields.Zahlungsart==='string'&&fields.Zahlungsart.trim())fieldsHost.append(el('p',t('Zahlungsart laut Rechnung: ')+fields.Zahlungsart+t('. Dies ist kein Zahlungsnachweis.')));
  applying=true;
  for(const[label,target]of Object.entries(fieldMap)){if(target==='counterparty')continue;const value=fields[label];if(typeof value!=='string'||value==='')continue;const dest=form.querySelector('[name='+target+']');if(!canFill(dest))continue;if((target==='amount'||target==='positions_tax_total')&&(fields['Währung']!=='EUR'||fields['Belegart']!=='Rechnung'))continue;dest.value=target==='amount'?value.replace('.',','):value;initialValues.set(dest,dest.value);dest.dispatchEvent(new Event('input',{bubbles:true}));}
  const supplierBox=form.querySelector('[data-invoice-supplier]');
  const company=typeof fields.Rechnungssteller==='string'?fields.Rechnungssteller.trim():'';
  if(!supplierBox&&company){const dest=form.querySelector('[name=counterparty]');if(canFill(dest)){dest.value=company;initialValues.set(dest,dest.value);}}
  applying=false;
   if(hasDeduction(result.items)){
    if(adoptButton)adoptButton.hidden=true;
    fieldsHost.append(el('p',t('Die Rechnung enthält einen Abzug. Den Gesamtbetrag prüfen oder die Positionen nach Abzug selbst aufteilen.')));
    for(const item of result.items)fieldsHost.append(el('p',String(item.original_line||item.name||'').slice(0,500)));
   }else if(!editor.children.length&&box.dataset.posted!=='1'&&result.items?.length)lineHost.append(el('p',t('Bei mehreren Steuersätzen oder verschiedenen Verwendungen die Artikel einzeln erfassen.')));
 }
  adoptButton?.addEventListener('click',()=>{adopt();});
  box.querySelector('[data-recognition-run]')?.addEventListener('click',async event=>{const button=event.currentTarget;button.disabled=true;status.textContent=t('Rechnung wird ausgelesen. Ihre Eingaben bleiben erhalten …');try{const data=new FormData();data.set('csrf',form.querySelector('[name=csrf]').value);data.set('doc',box.dataset.doc);data.set('revision',box.dataset.revision);const response=await fetch(box.dataset.url,{method:'POST',body:data,credentials:'same-origin',headers:{Accept:'application/json'}}),body=await response.json();if(!response.ok)throw Error(body.error||t('Erkennung nicht verfügbar.'));render(body.result||body);}catch(error){status.textContent=error.message+t(' Die bisherigen Eingaben bleiben erhalten.');}finally{button.disabled=false;}});
 async function adopt(){if(hasDeduction(result.items))return;if(!result.items?.length){status.textContent=t('Keine Positionen erkannt. Du kannst Positionen selbst ergänzen.');return;}if(result.fields?.['Währung']!=='EUR'||result.fields?.['Belegart']!=='Rechnung'){status.textContent=t('Nur eindeutig erkannte EUR-Rechnungen als Ausgabe übernehmen. Gutschrift oder Währung erst klären.');return;}const recognized=result;if(editor.children.length&&!await window.KulturhusDialog.confirm(t('Den vorhandenen Positionsentwurf durch die erkannten Positionen ersetzen?'),{accept:t('Positionen ersetzen'),danger:true}))return;if(result!==recognized){status.textContent=t('Die Erkennung wurde inzwischen aktualisiert. Bitte erneut prüfen.');return;}editor.closest('details').open=true;editor.replaceChildren();enabled.checked=true;reviewed.checked=false;for(const item of result.items.slice(0,50)){const net=cents(item.net_amount),rate=String(item.tax_rate||'').replace(/\.0+$/,'');const supported=['0','7','19'].includes(rate)&&(!item.tax_category||item.tax_category===(rate==='0'?'Z':'S'));const explicitGross=cents(item.gross_amount),gross=explicitGross!==null&&!item.ambiguous?explicitGross:(net!==null&&supported&&!item.ambiguous?Math.round(net*(100+Number(rate))/100):null);addRow({description:(item.name||t('Position prüfen')).slice(0,300),amount:gross===null?(item.line_amount||'').replace('.',','):decimal(gross),tax_rate:supported?rate:'',quantity:item.quantity||'1',unit:item.unit||'',unit_price:item.unit_price||'',price_base_quantity:item.price_base_quantity||'',price_basis:item.ambiguous?'':(item.price_basis==='net'||(!item.ambiguous&&item.net_amount&&!item.gross_amount))?'net':'gross',source_hint:String(item.original_line||JSON.stringify(item)).slice(0,1000)});}// Compare amounts on the same gross basis. Explicit XML/PDF net lines
 // must not be reported as missing VAT after their correct gross conversion.
 const comparableAmounts=result.items.map(item=>{
  const gross=cents(item.gross_amount),net=cents(item.net_amount),rate=String(item.tax_rate||'').replace(/\.0+$/,'');
  if(!item.ambiguous&&gross!==null)return gross;
  if(!item.ambiguous&&net!==null&&['0','7','19'].includes(rate))return Math.round(net*(100+Number(rate))/100);
  return cents(item.line_amount);
 });
 const rawSum=comparableAmounts.reduce((sum,amount)=>sum+(amount||0),0),invoiceTotal=cents(result.fields?.['Rechnungsbetrag brutto']);lineHost.querySelector('[data-original-difference]')?.remove();if(invoiceTotal!==null&&comparableAmounts.every(amount=>amount!==null)&&rawSum!==invoiceTotal){const difference=el('p',t('Die ausgelesenen Positionsbeträge ergeben {sum} €, der Rechnungsbetrag lautet {total} €: Abweichung {difference} €. Netto/Brutto und Original prüfen; keine Zahl wird automatisch korrigiert.',{sum:decimal(rawSum),total:decimal(invoiceTotal),difference:decimal(Math.abs(rawSum-invoiceTotal))}));difference.dataset.originalDifference='';lineHost.append(difference);}if(adoptButton)adoptButton.hidden=true;status.textContent=t('Positionen übernommen. Prüfe Lieferant, Preise und Gesamtsumme am Original.');update();};
 box.querySelector('[data-position-add]').onclick=()=>{enabled.checked=true;reviewed.checked=false;addRow();};enabled.addEventListener('change',()=>{reviewed.checked=false;update();});for(const name of ['amount','positions_tax_total'])form.querySelector('[name='+name+']').addEventListener('input',()=>{reviewed.checked=false;roundCheck.checked=false;update();});for(const row of JSON.parse(box.dataset.positionDraft||'[]'))addRow(row);render(JSON.parse(box.dataset.seed||'{}'));update();if(initialReview){reviewed.checked=initialReview.reviewed;if(!roundCheck.disabled)roundCheck.checked=initialReview.round;}hydrating=false;delete box.dataset.hydrating;new PageMutationObserver(scheduleAccounting).observe(editor,{childList:true});const positionSection=editor.closest('details');form.querySelector('[name=amount]')?.closest('label').after(positionSection);editor.querySelectorAll('.invoice-position-accounting').forEach(section=>{section.open=false;const summary=section.querySelector(':scope > summary');if(summary)summary.textContent=t('Zusätzliche Buchhaltungsangaben (optional)');});new PageMutationObserver(records=>{records.flatMap(record=>[...record.addedNodes]).forEach(node=>{if(node.nodeType!==1)return;node.matches?.('.invoice-position-accounting')&&(node.open=false);node.querySelectorAll?.('.invoice-position-accounting').forEach(section=>{section.open=false;const summary=section.querySelector(':scope > summary');if(summary)summary.textContent=t('Zusätzliche Buchhaltungsangaben (optional)');});});records.filter(record=>record.type==='attributes'&&record.target.dataset.proposed==='1').forEach(record=>{record.target.open=false;});}).observe(editor,{childList:true,attributes:true,attributeFilter:['open']});
});})();
});
