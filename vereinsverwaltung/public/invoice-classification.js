window.KulturhusPage.register('invoice-classification', () => {
 'use strict';
 document.querySelectorAll('[data-invoice-classification]').forEach(wizard=>{
  const form=wizard.closest('form');
  const t=(source,values={})=>window.KulturhusInvoiceEntryText(form,source,values);
  const control=name=>wizard.querySelector('[data-classification-'+name+']');
  const area=control('area'),eventKind=control('event-kind'),assetKind=control('asset-kind');
  const special=control('special'),inputTax=control('input-tax'),vatRate=control('vat-rate');
  const status=control('status'),payment=form.querySelector('[name=payment_source]');
  const recipient=form.querySelector('[data-invoice-recipient]'),category=form.querySelector('[name=category]');
  const enabled=form.querySelector('[data-positions-enabled]'),recognition=form.querySelector('[data-invoice-recognition]');
  const details=wizard.querySelector('[data-tax-explanation]'),hint=wizard.querySelector('[data-tax-hint]');
  const openLines=wizard.querySelector('[data-open-lines]');
  const rules=JSON.parse(wizard.dataset.allocationRules||'{}');
  const spheres=JSON.parse(wizard.dataset.sphereLabels||'{}');
  const field=(row,key)=>row.querySelector('[data-field='+key+']');
  const rows=()=>[...form.querySelectorAll('[data-position-editor] > fieldset')];
  const restricted=()=>wizard.dataset.inputTaxEligibility==='no'||(payment?.value==='private_advance'&&recipient?.value!=='club');
  const isEvent=()=>['event','event_cost'].includes(area.value);
  const activity=()=>isEvent()?area.value+'_'+eventKind.value:area.value==='asset'?'asset_'+assetKind.value:area.value;
  const edited=new Set();
  const posted=recognition?.dataset.posted==='1';
  const reviewText=t('Die Zuordnung bleibt offen. Sie finden die Rechnung später unter „Steuer · Offene Belegzuordnung“.');
  const describe=rule=>t('Vereinsbereich {area}',{area:spheres[rule.sphere]||rule.sphere});
  let taxHint={};
  function showTaxHint(value){
   taxHint=value||{};
   if(!posted){
    if(!edited.has(vatRate))vatRate.value=taxHint.rate||'';
    if(!edited.has(special))special.value=taxHint.mixed?'mixed':taxHint.check?'unclear':'none';
   }
   if(hint)hint.textContent=taxHint.mixed?t('Mehrere Steuersätze erkannt. Prüfen Sie die Artikel einzeln und übernehmen Sie den jeweiligen Satz vom Original.')
    :taxHint.check?t('Die Steuerangaben sind nicht eindeutig. Bitte mit dem Original vergleichen.')
    :taxHint.rate?t('Erkannt wurden {rate} %. Vergleichen Sie die Auswahl mit dem Original.',{rate:taxHint.rate}):'';
  }
  function update(){
   const split=!!enabled?.checked;
   control('event').hidden=!isEvent();eventKind.required=isEvent();
   control('asset').hidden=area.value!=='asset';assetKind.required=area.value==='asset';
   vatRate.required=!split;
   const total=wizard.querySelector('[data-total-rate]');
   if(total)total.hidden=split;
   const deductionQuestion=inputTax.closest('label');
   if(deductionQuestion)deductionQuestion.hidden=split;
   const blocked=restricted();
   const deductible=inputTax.querySelector('option[value="deductible"]');
   if(deductible)deductible.disabled=blocked;
   if(blocked&&inputTax.value==='deductible')inputTax.value='none';
   const rule=special.value==='none'?rules[activity()]:null;
   wizard.dataset.activity=rule?activity():'';
   if(category&&(!posted||edited.has(area)||edited.has(special)||edited.has(assetKind)||edited.has(eventKind)))category.value=rule?.category||'general';
   const needsLines=special.value==='mixed'||taxHint.mixed;
   if(openLines)openLines.hidden=!needsLines&&!split;
   vatRate.setCustomValidity(!split&&taxHint.mixed&&special.value==='mixed'?t('Bitte die Artikel einzeln erfassen. Bei fehlerhafter Erkennung den Sonderfall korrigieren.'):'');
   const pending=!rule?.account||rule?.sphere==='9'||(inputTax.value==='unknown'&&vatRate.value!=='0');
   wizard.dataset.pending=pending?'1':'0';
   let text=split?t('Für jeden Artikel gelten seine eigenen Angaben. Hier ändern Sie keine bereits erfassten Artikel.')
    :needsLines?t('Bei mehreren Steuersätzen die Artikel einzeln erfassen.'):!rule?reviewText
    :describe(rule)+'. '+(pending?reviewText:t('Bitte prüfen Sie die Zuordnung vor dem Speichern.'));
   if(!split&&rule?.account&&!needsLines){
    text+=' '+t('Das passende SKR42-Konto wird eingetragen.');
    if(vatRate.value==='0'||inputTax.value==='none')text+=' '+t('Hier ist kein Buchungsschlüssel nötig.');
    else if(inputTax.value==='unknown')text+=' '+t('Ob der Verein die Steuer zurückfordern darf, ist noch offen. Fragen Sie die Kassenführung.');
    else if(vatRate.value&&inputTax.value==='deductible')text+=' '+t('Der Buchungsschlüssel für die Vorsteuer wird automatisch ergänzt.');
   }
   if(blocked&&payment?.value==='private_advance'&&recipient?.value!=='club')
    text+=' '+t('Die Rechnung ist nicht auf den Verein ausgestellt. Prüfen Sie bei jedem Artikel, dass keine Steuer zurückgefordert wird.');
   if(status.textContent!==text)status.textContent=text;
   if(details){
    details.hidden=split||!rule;
    if(rule&&!split){
     const key=inputTax.value==='deductible'&&rule.account?({'7':'8','19':'9'}[vatRate.value]||''):'';
     const summary=describe(rule)+' · '+t('Konto {code}',{code:rule.account||t('Noch offen')})+(key?' · '+t('Steuerschlüssel {key}',{key}):'');
     if(details.querySelector('p').textContent!==summary)details.querySelector('p').textContent=summary;
    }
   }
  }

  // Match complete, normalized words. Club terms are literal data, never regular expressions.
  const lineRules=JSON.parse(wizard.dataset.lineRules||'null');
  const words=value=>value.toLowerCase().replaceAll('ä','ae').replaceAll('ö','oe').replaceAll('ü','ue').replaceAll('ß','ss')
   .replace(/[^\p{L}\p{N}]+/gu,' ').trim();
  const examples={
   1:t('Vereinsarbeit ohne Verkauf'),
   2:t('z. B. langfristige Vermietung'),
   3:t('z. B. anerkannte Kulturveranstaltung'),
   4:t('z. B. Getränkeverkauf beim Fest')
  };
  function findLineRule(description){
   if(!lineRules||!['none','mixed'].includes(special.value))return null;
   const text=' '+words(description)+' ';
   const has=(terms,within=text)=>terms.some(term=>within.includes(' '+term+' '));
   const m=Object.fromEntries(Object.entries(lineRules.modifiers).map(([k,terms])=>[k,has(terms)]));
   if(m.stop||(m.hire&&m.repair)||(m.buy&&(m.hire||m.repair)))return null;
   for(const source of ['custom','groups']){
    let matches=lineRules[source].filter(rule=>has(rule.terms));
    if(!matches.length)continue;
    if(matches.length>1){
     matches=matches.filter(rule=>{
      let rest=text;
      for(const other of matches){
       if(other===rule)continue;
       for(const term of other.terms){
        if(has(rule.terms,' '+term+' '))rest=rest.replaceAll(' '+term+' ',' | ');
       }
      }
      return has(rule.terms,rest);
     });
     if(matches.length!==1)return null;
    }
    const rule=matches[0];
    if(source==='custom'){
     const rest=text.replaceAll(' '+rule.terms[0]+' ',' | ');
     return ['hire','repair','service','for'].some(key=>has(lineRules.modifiers[key],rest))?null:rule;
    }
    if((m.service||(m.for&&!m.hire&&!m.repair&&!m.legs))&&rule.kind==='equipment')return null;
    if(m.hire||m.repair){
     const kind=m.hire?'hire':'repair';
     if(rule.kind==='equipment')return {...rule,kind,account:m.hire?'68350':'64700'};
     if(rule.kind!==kind&&!(m.hire&&rule.kind==='space'))return null;
    }
    return rule;
   }
   return null;
  }

  // Existing and imported line values belong to that line. Only a deliberate
  // choice on this row may replace its account. VAT is read from the row itself.
  function addLineChoice(row){
   const accounting=row.querySelector('.invoice-position-accounting');
   if(!accounting||row.querySelector('[data-line-activity]'))return;
   const label=document.createElement('label'),choice=document.createElement('select');
   choice.dataset.lineActivity='';
   label.append(t('Wofür wird dieser Artikel genutzt?'),choice);
   choice.add(new Option(t('Zuordnung beibehalten'),''));
   for(const [key,rule] of Object.entries(rules)){
    const title=key.startsWith('event_')&&!key.startsWith('event_cost_')?t('Werbung für die Veranstaltung')+' · '+rule.title:rule.title;
    choice.add(new Option(title,key));
   }
   choice.add(new Option(t('Noch nicht sicher, später prüfen'),'uncertain'));
   const message=document.createElement('p');message.setAttribute('role','status');
   accounting.before(label,message);
   const summary=()=>{
    const sphere=field(row,'sphere').value,account=field(row,'account').value;
    const code=field(row,'booking_key').value,tax=field(row,'input_tax').value;
    const pending=!sphere||!account||sphere==='9'||(field(row,'tax_rate').value!=='0'&&(tax==='unknown'||(tax==='deductible'&&!code)));
    message.textContent=(sphere?describe({sphere})+'. ':'')+(account?t('Konto {code}',{code:account})+'. ':'')+(pending?reviewText:'');
   };
   let applying=false,autoKey=false;
   const lineKey=()=>field(row,'account').value&&field(row,'input_tax').value==='deductible'&&!restricted()
    ?({'7':'8','19':'9'}[field(row,'tax_rate').value]||''):'';
   // An automatically supplied key follows explicit edits to this line only.
   // A hand-picked key is never changed by the helper.
   row.addEventListener('change',e=>{
    if(applying||accounting.dataset.filling)return;
    if(e.target.matches('[data-field=booking_key],[data-field=account]'))autoKey=false;
    if(e.target.matches('[data-field=tax_rate],[data-field=input_tax]')){
     if(autoKey){
      applying=true;
      const key=field(row,'booking_key'),value=lineKey();
      if(value&&![...key.options].some(o=>o.value===value))key.add(new Option(value+t(' · vorgeschlagen'),value));
      key.value=value;key.dispatchEvent(new Event('change',{bubbles:true}));applying=false;
     }
     summary();
    }
   });
   function assign(rule){
    applying=true;autoKey=!!rule?.account;
    for(const name of ['sphere','account','booking_key']){
     const value=name==='booking_key'?lineKey():rule?.[name]||'';
     const select=field(row,name);
     if(value&&![...select.options].some(o=>o.value===value))select.add(new Option(value+t(' · vorgeschlagen'),value));
     select.value=value;
     select.dispatchEvent(new Event('change',{bubbles:true}));
    }
    applying=false;choice.value='';summary();
   }
   choice.addEventListener('change',()=>{if(choice.value)assign(rules[choice.value]);});
   accounting.addEventListener('change',()=>{if(!applying)summary();});
   summary();
   if(!lineRules)return;
   const description=field(row,'description');
   const offer=document.createElement('div');
   offer.dataset.lineSuggestion='';offer.hidden=true;
   label.before(offer);
   const button=(caption,action)=>{
    const b=document.createElement('button');
    b.type='button';b.className='btn btn-outline theme-secondary';b.textContent=t(caption);
    b.addEventListener('click',action);return b;
   };
   const empty=()=>['sphere','account','booking_key'].every(k=>!field(row,k).value);
   let dismissed=false;
   const candidate=()=>{
    if(!enabled.checked||dismissed||!empty()||accounting.dataset.edited)return null;
    const rule=findLineRule(description.value);
    if(!rule)return null;
    const date=form.elements.document_date;
    const options=JSON.parse(recognition?.dataset.accountingOptions||'{}');
    if(!date?.validity.valid||!/^\d{4}-\d{2}-\d{2}$/.test(date.value)||date.value.slice(0,4)!==String(options.catalog_year)
     ||options.fallback||!options.account?.[rule.account])return null;
    return {...rule,accountName:options.account[rule.account]};
   };
   let rendered=null;
   function render(){
    const rule=candidate();
    const signature=rule?JSON.stringify(rule):null;
    // Keep focus and a manually changed area on blur or an unrelated refresh.
    if(rendered===signature)return;
    rendered=signature;
    offer.hidden=true;offer.replaceChildren();
    if(!rule)return;
    offer.dataset.ruleKind=rule.kind;
    const question=document.createElement('strong');
    question.textContent=rule.kind==='custom'?t('Vorschlag Ihres Vereins'):t('Passt dieser Vorschlag?');
    const explanation=document.createElement('p');
    explanation.textContent=rule.accountName;
    offer.append(question,explanation);
    if(rule.kind==='equipment'||rule.account.startsWith('0')){
     const hint=document.createElement('p');
     hint.textContent=t('Nur bei Kauf. Prüfen Sie bei Zubehör, ob es zum Hauptgerät gehört. Inventar und Abschreibung bitte gesondert klären.');
     offer.append(hint);
    }
    const areaLabel=document.createElement('label'),select=document.createElement('select');
    select.dataset.lineSphere='';select.className='form-control';
    areaLabel.append(t('Wofür nutzt der Verein diesen Artikel?'),select);
    select.add(new Option(t('Bitte auswählen'),''));
    for(const [key,name] of Object.entries(spheres)){
     if(key==='9'||(key.length>1&&key!==rule.sphere))continue;
     select.add(new Option(examples[key]?name+' · '+examples[key]:name,key));
    }
    select.value=rule.sphere;
    const accept=button('Vorschlag übernehmen',()=>{
     if(!select.value||!offer.isConnected||signature!==JSON.stringify(candidate()))return;
     assign({...rule,sphere:select.value});
    });
    accept.dataset.acceptLine='';accept.className='btn btn-solid theme-primary';
    accept.disabled=!select.value;
    select.addEventListener('change',()=>{accept.disabled=!select.value;});
    const manual=button('Selbst zuordnen',()=>{
     dismissed=true;render();accounting.open=true;field(row,'sphere').focus();
    });
    const later=button('Später prüfen',()=>{
     dismissed=true;render();accounting.dataset.edited='1';row.querySelector('[data-history-choice]')?.remove();
     summary();choice.focus();
    });
    offer.append(areaLabel,accept,manual,later);offer.hidden=false;
   }
   description.addEventListener('input',()=>{dismissed=false;render();});
   row.addEventListener('change',e=>{
    if(e.target.matches('[data-field=sphere],[data-field=account],[data-field=booking_key],[data-field=description]'))render();
   });
   row.addEventListener('invoice-line-refresh',render);
   render();
  }
  form.addEventListener('invalid',e=>{
   const accounting=e.target.closest('.invoice-position-accounting');
   if(accounting)accounting.open=true;
  },true);
  const refreshLines=()=>rows().forEach(row=>row.dispatchEvent(new Event('invoice-line-refresh')));
  for(const item of [special,enabled])item?.addEventListener('change',refreshLines);
  form.addEventListener('invoice-tax-year-change',refreshLines);
  rows().forEach(addLineChoice);
  form.addEventListener('invoice-position-added',e=>{addLineChoice(e.detail.row);update();});
  form.addEventListener('invoice-tax-hint',e=>{showTaxHint(e.detail);update();refreshLines();form.dispatchEvent(new Event('invoice-review-update'));});
  for(const item of [area,eventKind,assetKind,inputTax,vatRate,special,payment,recipient,enabled].filter(Boolean)){
   item.addEventListener('change',()=>{edited.add(item);update();});
  }
  openLines?.addEventListener('click',()=>{
   const section=enabled.closest('details');section.open=true;
   const adopt=section.querySelector('[data-position-adopt]');
   (adopt&&!adopt.hidden?adopt:enabled).focus();
  });
  form.addEventListener('invoice-review-update',update);
  if(recognition?._taxHint)showTaxHint(recognition._taxHint);
  update();
 });
});
