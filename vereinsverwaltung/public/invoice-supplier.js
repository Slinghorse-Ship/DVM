window.KulturhusPage.register('invoice-supplier', pageContext => {
 const {fetch} = pageContext;
(()=>{'use strict';
 document.querySelectorAll('[data-invoice-supplier]').forEach(box=>{
 const t=(source,values={})=>window.KulturhusInvoiceEntryText(box,source,values);
  const select=box.querySelector('[name=supplier_contact]'),version=box.querySelector('[name=supplier_version]');
  const name=box.closest('form').querySelector('[name=counterparty]'),status=box.querySelector('[data-supplier-status]'),bankStatus=box.querySelector('[data-supplier-bank-status]');
  let proposalRead=0;pageContext.cleanup(()=>{proposalRead++;});
  const suggestions=document.createElement('div');
  suggestions.className='invoice-draft-controls';suggestions.dataset.supplierSuggestions='';
  status.after(suggestions);
  const ibanKey=value=>String(value||'').replace(/\s/g,'').toUpperCase();
  function differentBank(iban){
   const invoice=ibanKey(box._recognitionSupplier?.iban);
   return Boolean(invoice&&ibanKey(iban)&&invoice!==ibanKey(iban));
  }
  const updateBankStatus=()=>{
   if(!bankStatus)return;
   const option=select.selectedOptions[0],iban=option?.dataset.iban||'',bic=option?.dataset.bic||'';
   bankStatus.textContent=!select.value?'':differentBank(iban)
    ?t('Die IBAN auf der Rechnung und im Kontakt sind verschieden. Klären Sie das vor einer Zahlung direkt mit der Firma.')
    :iban?'IBAN '+iban+(bic?' · BIC '+bic:'')+t(' prüfen.'):t('IBAN fehlt – am Original prüfen.');
  };
  box.addEventListener('invoice-supplier-bank-check',updateBankStatus);
  box.addEventListener('invoice-supplier-reset',()=>{
   proposalRead++;suggestions.replaceChildren();delete box.dataset.issuerMatches;
   if(!select.value)status.textContent='';
   updateBankStatus();
  });
  function choose(company){
   let option=[...select.options].find(o=>o.value===company.id);
   if(!option){option=new Option(company.name,company.id);select.append(option);}
   option.textContent=company.name+(company.address?' · '+company.address:'');
   option.dataset.name=company.name;option.dataset.version=String(company.version);
   option.dataset.iban=company.iban||'';option.dataset.bic=company.bic||'';
   select.value=company.id;select.dispatchEvent(new Event('change',{bubbles:true}));
  }
  function showCandidates(companies){
   suggestions.replaceChildren();
   for(const company of companies){
    const button=document.createElement('button');
    button.type='button';button.className='btn btn-outline theme-secondary';
    const detail=company.address|| (company.iban?t('IBAN endet auf {digits}',{digits:company.iban.slice(-4)}):'');
    button.textContent=company.name+(detail?' · '+detail:'');
    button.addEventListener('click',()=>{choose(company);select.focus();});
    suggestions.append(button);
   }
  }
  function clearChangedSelection(message){select.value='';version.value='0';name.value='';name.readOnly=true;select.dispatchEvent(new Event('change',{bubbles:true}));status.textContent=message+t(' Ihre übrigen Eingaben bleiben erhalten.');}
  name.readOnly=true;
  if(select.value&&version.value!==select.selectedOptions[0].dataset.version)clearChangedSelection(t('Die Firma wurde inzwischen geändert. Bitte erneut auswählen.'));
  select.addEventListener('change',()=>{
   proposalRead++;suggestions.replaceChildren();
   const option=select.selectedOptions[0];version.value=option?.dataset.version||'0';name.readOnly=true;
   name.value=select.value?option.dataset.name:'';
   status.textContent=select.value?t('Firma ausgewählt.'):t('Firma auswählen.');updateBankStatus();
  });
  const chooser=box.querySelector('[data-invoice-choice="company"]');
  if(chooser){
   const input=chooser.querySelector('input[type=search]'), submit=chooser.querySelector('[value=choice_company_search]');
   const summary=chooser.querySelector('[role=status]'), page=chooser.querySelector('input[type=number]');
   if(input&&submit&&summary&&page){
    const hits=document.createElement('div');hits.className='invoice-draft-controls';summary.after(hits);
    const more=page.closest('.invoice-draft-controls'), hint=chooser.querySelector('p:last-child');
    let timer, pending, sequence=0;
    function stop(){clearTimeout(timer);pending?.abort();sequence++;}
    pageContext.cleanup(stop);
    function options(companies){
     hits.replaceChildren();
     for(const company of companies){
      const choice=document.createElement('button');choice.type='button';choice.className='btn btn-outline theme-secondary';
      choice.textContent=company.name;
      choice.addEventListener('click',()=>{
       stop();choose(company);
       input.value='';showSelection();select.focus();
      });hits.append(choice);
     }
    }
    function showSelection(){
     hits.replaceChildren();summary.textContent=select.value?t('Ausgewählt · ')+select.selectedOptions[0].textContent:t('Firmenname eingeben oder unten aus der Liste wählen.');
    }
    async function lookup(number=1){
     stop();const current=sequence,query=input.value.trim();proposalRead++;
     if(!query){showSelection();return;}
     pending=new AbortController();const endpoint=new URL(box.dataset.optionsUrl,location.href);
     endpoint.searchParams.set('q',query);endpoint.searchParams.set('page',String(number));
     summary.textContent=t('Suche läuft …');hits.replaceChildren();
     try{
      const response=await fetch(endpoint.href,{credentials:'same-origin',headers:{Accept:'application/json'},signal:pending.signal});
      const result=await response.json();if(sequence!==current)return;
      if(!response.ok||!Array.isArray(result.suppliers)||!Number.isInteger(result.total)||result.total<0||(result.total<2&&result.suppliers.length!==result.total))throw Error('lookup');
      summary.textContent=result.total?t('{number} Treffer · Zum Auswählen auf die Firma tippen.',{number:result.total}):t('Keine Firma gefunden. Bitte prüfen Sie die Schreibweise.');
      options(result.suppliers);
      for(const [label,target] of [[t('← Zurück'),number-1],[t('Weiter →'),number+1]]){
       if(target<1||target>result.pages)continue;
       const button=document.createElement('button');button.type='button';button.className='btn btn-outline';button.textContent=label;
       button.addEventListener('click',()=>lookup(target));hits.append(button);
      }
     }catch{
      if(current!==sequence)return;
      summary.textContent=t('Firmensuche fehlgeschlagen. Die bisherige Auswahl bleibt erhalten. Bitte erneut suchen oder die Firmenliste aktualisieren.');
     }
    }
    if(more)more.hidden=true;if(hint)hint.hidden=true;
    input.placeholder=t('Firmenname eingeben');
    input.addEventListener('input',()=>{stop();proposalRead++;suggestions.replaceChildren();if(!select.value)status.textContent='';hits.replaceChildren();timer=setTimeout(()=>lookup(),250);});
    input.addEventListener('keydown',event=>{if(event.key==='Enter'){event.preventDefault();lookup();}});
    submit.addEventListener('click',event=>{event.preventDefault();lookup();});
    select.addEventListener('change',()=>{stop();showSelection();});
    if(input.value.trim())lookup();else showSelection();
   }
  }
  // Refresh submits the complete original form to the read-only server path.

  box.addEventListener('invoice-supplier-proposal',async event=>{
   const fromRecognition=event.detail===box._recognitionSupplier;
   if(fromRecognition&&(select.value||chooser?.querySelector('input[type=search]')?.value.trim()))return;
   const proposed=String(event.detail?.name||'').trim(),request=++proposalRead;
   suggestions.replaceChildren();
   if(!proposed||[...proposed].length>200){status.textContent=t('Bitte suchen Sie die Firma selbst und vergleichen Sie den Namen mit der Rechnung.');return;}
   try{
    let result=box.dataset.issuerMatches?JSON.parse(box.dataset.issuerMatches):null;
    delete box.dataset.issuerMatches;
    if(result?.issuer!==proposed){
     const url=new URL(box.dataset.optionsUrl,location.href);
     url.searchParams.set('q',proposed);url.searchParams.set('exact','1');url.searchParams.set('page','1');
     status.textContent=t('Firma wird im vollständigen Bestand gesucht …');
     const response=await fetch(url.href,{credentials:'same-origin',headers:{Accept:'application/json'}});
     result=await response.json();if(request!==proposalRead)return;
     if(!response.ok)throw Error('lookup');
    }
    if(!Array.isArray(result.suppliers)||!Number.isInteger(result.total)||result.total<0
      ||result.suppliers.length!==Math.min(6,result.total)
      ||result.suppliers.some(c=>!c?.id||!c.name||!Number.isInteger(c.version)))throw Error('lookup');
    if(result.total>1){
     status.textContent=t('Mehrere Firmen passen zum Namen. Vergleichen Sie die Anschrift mit der Rechnung und wählen Sie die richtige Firma aus.');
     showCandidates(result.suppliers);return;
    }
    if(result.total===1){
     const company=result.suppliers[0];
     if(result.issuer!==proposed&&company.name.trim().toLocaleLowerCase('de')!==proposed.toLocaleLowerCase('de'))throw Error('lookup');
     if(differentBank(company.iban)){
      status.textContent=t('Die IBAN weicht vom Firmenkontakt ab. Bitte prüfen Sie die Bankverbindung und wählen Sie die Firma selbst aus.');
      showCandidates([company]);return;
     }
     const postcode=address=>String(address||'').match(/\b(\d{4,5})\s+\p{L}/u)?.[1];
     const invoiceZip=postcode(box._recognitionSupplier?.address),contactZip=postcode(company.address);
     if(invoiceZip&&contactZip&&invoiceZip!==contactZip){
      status.textContent=t('Die Postleitzahlen auf Rechnung und Kontakt unterscheiden sich. Prüfen Sie die Anschrift und wählen Sie die Firma selbst aus.');
      showCandidates([company]);return;
     }
     choose(company);
     status.textContent=t('Passende vorhandene Firma ausgewählt. Bitte am Original prüfen.');return;
    }
   }catch{if(request===proposalRead)status.textContent=t('Die vollständige Firmensuche ist gerade nicht verfügbar. Die ursprüngliche Auswahl bleibt erhalten. Bitte erneut suchen.');return;}
   const create=box.querySelector('[data-supplier-create]');if(!create){status.textContent=t('Keine passende Firma gefunden. Bitte die Kontaktverwaltung um Anlage bitten.');return;}
   if(fromRecognition){
    status.textContent=t('Keine passende Firma gefunden. Prüfen Sie die Schreibweise oder legen Sie die Firma neu an.');
    create.textContent=t('Lieferant aus Rechnung anlegen');
    return;
   }
   const previous=box._recognitionSupplier||{},sameName=String(previous.name||'').trim().toLocaleLowerCase('de')===proposed.toLocaleLowerCase('de');
   box._recognitionSupplier=sameName?{...previous,name:proposed}:{name:proposed};
   if(!sameName&&box._supplierDialog){box._supplierDialog.close();box._supplierDialog.remove();delete box._supplierDialog;}
   create.click();
  });
  if(box.querySelector('[data-supplier-create]'))box.querySelector('[data-supplier-create]').hidden=false;
  box.querySelector('[data-supplier-create]')?.addEventListener('click',()=>{
   proposalRead++;
   const opener=box.querySelector('[data-supplier-create]');
   if(box._supplierDialog){box._supplierDialog._refreshRecognition();box._supplierDialog.showModal();return;}
   const dialog=document.createElement('dialog');dialog.className='live-upload-review';dialog.setAttribute('aria-label',t('Neue Firma anlegen'));
   const form=document.createElement('form');
   const heading=document.createElement('h2');heading.textContent=t('Neue Firma anlegen');form.append(heading);
   const introduction=document.createElement('p');introduction.textContent=t('Nur ein Firmenkontakt wird angelegt. Die Rechnung bleibt unverändert geöffnet; es entsteht keine Mitgliedschaft und keine Mail.');form.append(introduction);
   for(const[key,title,type,max]of [['name','Firmenname *','text',200],['email','Geschäftliche E-Mail (optional)','email',254],['phone','Geschäftliche Telefonnummer (optional)','tel',80],['address','Geschäftsanschrift (optional)','textarea',1000],['iban','IBAN (optional)','text',42],['bic','BIC (optional)','text',11]]){
    const label=document.createElement('label'),input=document.createElement(type==='textarea'?'textarea':'input');label.append(document.createTextNode(t(title)));input.name=key;input.maxLength=max;if(type==='textarea')input.rows=3;else input.type=type;if(key==='name')input.required=true;if(['iban','bic'].includes(key))input.autocomplete='off';label.append(input);form.append(label);
   }
   const bankNotice=document.createElement('p');bankNotice.textContent=t('Bankangaben am Original prüfen. Sie werden nur bei dieser neuen Firma hinterlegt; es wird keine Zahlung ausgelöst und keine vorhandene Bankverbindung geändert.');const failure=document.createElement('p');failure.dataset.createError='';failure.setAttribute('role','status');const actions=document.createElement('div');actions.className='actions';const save=document.createElement('button');save.type='submit';save.textContent=t('Firma anlegen und auswählen');const cancelButton=document.createElement('button');cancelButton.type='button';cancelButton.dataset.createCancel='';cancelButton.className='secondary';cancelButton.textContent=t('Abbrechen');actions.append(save,cancelButton);form.append(bankNotice,failure,actions);
   dialog.append(form);document.body.append(dialog);pageContext.cleanup(()=>{dialog.close();dialog.remove();});box._supplierDialog=dialog;
   const requestKey=Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join('');
   const submit=form.querySelector('[type=submit]'),cancel=form.querySelector('[data-create-cancel]'),error=form.querySelector('[data-create-error]');let busy=false;
   dialog.addEventListener('cancel',e=>{if(busy)e.preventDefault();});
   cancel.addEventListener('click',()=>dialog.close());dialog.addEventListener('close',()=>opener.focus());
   form.addEventListener('submit',async event=>{
    event.preventDefault();if(busy)return;busy=true;submit.disabled=cancel.disabled=true;error.textContent=t('Firma wird angelegt …');
    const data=new FormData(form);data.set('csrf',box.closest('form').querySelector('[name=csrf]').value);data.set('request_key',requestKey);
    try{
     const response=await fetch(opener.dataset.createUrl,{method:'POST',body:data,credentials:'same-origin',headers:{Accept:'application/json'}});const result=await response.json();
     if(!response.ok||!result.supplier)throw Error(result.error||t('Firma konnte nicht angelegt werden. Bitte erneut versuchen.'));
     choose(result.supplier);
     status.textContent=t('Firma angelegt und ausgewählt. Ihre übrigen Rechnungsangaben sind erhalten. Erst beim Speichern der Rechnung wird die Firma mit der Ausgabe verknüpft.');
     dialog.close();dialog.remove();delete box._supplierDialog;
    }catch(e){error.textContent=e.message||t('Verbindung unterbrochen. Ihre Rechnungsangaben bleiben erhalten. Bitte erneut versuchen.');}
    finally{busy=false;submit.disabled=cancel.disabled=false;}
   });
   const edited=new Set();let filling=false,banks=[],bankSignature='';
   for(const type of ['input','change'])form.addEventListener(type,event=>{if(!filling&&event.target.name)edited.add(event.target.name);});
   const bankLabel=document.createElement('label'),choice=document.createElement('select'),bankHint=document.createElement('p');
   bankLabel.append(t('Bankverbindung aus der Rechnung auswählen'),choice);choice.dataset.supplierBankChoice='';choice.dataset.selectSearch='';
   form.querySelector('[name=iban]').closest('label').before(bankLabel,bankHint);
   choice.addEventListener('change',()=>{const bank=banks[Number(choice.value)];for(const key of ['iban','bic']){edited.add(key);form.querySelector('[name='+key+']').value=choice.value!==''&&bank?bank[key]:'';}form.querySelector('[name=iban]').dispatchEvent(new Event('change',{bubbles:true}));});
   // An improved extraction may arrive after the first dialog was cancelled.
   // Refresh only untouched fields; deliberate edits and clearing remain final.
   dialog._refreshRecognition=()=>{
    const proposed=box._recognitionSupplier||{};filling=true;
    try{
     for(const key of ['name','email','phone','address'])if(!edited.has(key))form.querySelector('[name='+key+']').value=typeof proposed[key]==='string'?proposed[key]:'';
     if(!select.value&&!form.querySelector('[name=name]').value&&!edited.has('name'))form.querySelector('[name=name]').value=name.value;
     const seen=new Set(),next=[];for(const candidate of(Array.isArray(proposed.bank_accounts)?proposed.bank_accounts:[]).slice(0,20)){if(!candidate||typeof candidate.iban!=='string'||seen.has(candidate.iban))continue;seen.add(candidate.iban);next.push({iban:candidate.iban,bic:typeof candidate.bic==='string'?candidate.bic:'',bank_name:typeof candidate.bank_name==='string'?candidate.bank_name:''});}
     const signature=JSON.stringify(next);if(signature!==bankSignature){bankSignature=signature;banks=next;choice.replaceChildren(new Option(t('Keine Bank ausgewählt – bitte am Original prüfen'),''));for(const [i,bank]of banks.entries())choice.append(new Option((bank.bank_name?bank.bank_name+' · ':'')+bank.iban+(bank.bic?' · '+bank.bic:''),String(i)));}
     const separatePayment=/\b(?:Klarna|PayPal|Kreditkarte|Debitkarte|Lastschrift|Credit card|Debit card)\b/i.test(String(proposed.payment_method||''));
     if(!edited.has('iban')&&!edited.has('bic')){
      // The presence of one footer account is not a payment instruction.
      const explicit=separatePayment?'':String(proposed.iban||'');
      const bank=banks.find(candidate=>candidate.iban===explicit);
      form.querySelector('[name=iban]').value=explicit;
      form.querySelector('[name=bic]').value=explicit?String(proposed.bic||bank?.bic||''):'';
     }
     const current=form.querySelector('[name=iban]').value,index=banks.findIndex(bank=>bank.iban===current);choice.value=index<0?'':String(index);
     bankLabel.hidden=!banks.length;choice.disabled=!banks.length;
     bankHint.hidden=!banks.length&&!separatePayment;
     bankHint.textContent=separatePayment?t('Zahlungsart laut Rechnung: ')+proposed.payment_method+t('. Separate Zahlungsinformationen beachten. Allgemeine Bankverbindungen sind nicht automatisch ausgewählt; dies bestätigt keine Zahlung.'):t(banks.length===1?t('{count} Bankverbindung erkannt. Prüfen Sie die passende Bank laut Zahlungsanweisung; die Anzahl allein bestimmt keine Auswahl.'):t('{count} Bankverbindungen erkannt. Prüfen Sie die passende Bank laut Zahlungsanweisung; die Anzahl allein bestimmt keine Auswahl.'),{count:banks.length});
     window.KulturhusSelectSearch?.enhance(choice);
    }finally{filling=false;}
   };
   dialog._refreshRecognition();
   dialog.showModal();form.querySelector('[name=name]').focus();
  });

  // The invoice module may have rendered the saved result before this listener was mounted.
  if(box._recognitionSupplier&&!select.value){
   box.dispatchEvent(new CustomEvent('invoice-supplier-proposal',{detail:box._recognitionSupplier}));
  }
  updateBankStatus();

 });
})();
});
