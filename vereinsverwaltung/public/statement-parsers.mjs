// Local suggestions only. Never infer a missing sign from a running balance.
const clean = value => String(value ?? '').replace(/\s+/g,' ').trim();
const header = value => clean(value).toLowerCase().replace(/ä/g,'ae').replace(/ü/g,'ue').replace(/[^a-z]/g,'');
export function day(value,year=''){
 const s=clean(value);
 if(/^\d{4}-\d\d-\d\d$/.test(s))return s;
 const m=s.match(/^(\d{1,2})[./](\d{1,2})(?:[./](\d{4}|\d\d)?)?$/);
 if(!m)return '';
 const y=m[3]||String(year);
 return y ? (y.length===2?'20'+y:y)+'-'+m[2].padStart(2,'0')+'-'+m[1].padStart(2,'0') : '';
}
export function money(value,side=''){
 let s=clean(value).toUpperCase().replace(/EUR|€|\s/g,'').replace(/−/g,'-');
 const mark=clean(side).toUpperCase();
 const negative=/^-|[-S]$/.test(s)||['S','SOLL','DBIT','D'].includes(mark);
 if(negative&&(/^\+|[H+]$/.test(s)||['H','HABEN','CRDT','C'].includes(mark)))return '';
 s=s.replace(/^[+-]/,'').replace(/[HS+-]$/,'');
 if(/^\d{1,3}(?:\.\d{3})+,\d\d$/.test(s))s=s.replace(/\./g,'');
 if(!/^\d{1,10}([,.]\d{1,2})?$/.test(s))return '';
 return (negative?'-':'')+s.replace('.',',');
}
export function lines(text,year){
 const result=[];
 for(const raw of text.split(/\r?\n/)){
  const s=clean(raw);
  if(!s||/^(?:alter |neuer )?(?:kontostand|anfangsbestand|schlussbestand|saldo|übertrag)\b/i.test(s))continue;
  const hit=s.match(/^(\d{4}-\d\d-\d\d|\d{1,2}[./]\d{1,2}[./](?:\d{4}|\d\d)?)\s+(.*)$/);
  if(!hit)continue;
  let body=hit[2].replace(/^(?:\d{1,2}[./]\d{1,2}[./](?:\d{4}|\d\d)?|\d{4}-\d\d-\d\d)\s+/,'');
  if(/^(?:saldo|kontostand|übertrag|anfangssaldo|schlusssaldo|endbestand)\b/i.test(body))continue;
  const amount=body.match(/(?:^|\s)([+\-−]?\s*\d[\d.]*[,.]\d\d\s*(?:EUR|€)?\s*[SH+\-]?)$/i);
  if(amount)body=body.slice(0,amount.index).trim();
  result.push({date:day(hit[1],year),amount:amount?money(amount[1]):'',text:body});
 }
 return result;
}
export function table(matrix,year){
 const rows=[];
 let cols;
 for(const row of matrix){
  const h=row.map(header);
  const col=re=>h.findIndex(x=>re.test(x));
  const date=col(/^(buchungstag|buchungsdatum|buchung|datum|date|bookingdate|posteddate)$/);
  const amount=col(/^(betrag|umsatz|betragineur|betrageur|umsatzeur|umsatzineur|amount|amount eur|buchungsbetrag|wert)$/);
  const debit=col(/^(soll|sollbetrag|ausgaben?|debit)$/),credit=col(/^(haben|habenbetrag|einnahmen?|credit)$/);
  if(date>=0&&(amount>=0||debit>=0||credit>=0)){
   cols={date,amount,debit,credit,side:col(/^(sollhaben|sh|sollhabenkennzeichen|sollhabenkz)$/),
    party:col(/^(name|beguenstigterzahlungspflichtiger|zahlungspflichtiger|empfaenger|namezahlungsbeteiligter|auftraggeber|auftraggeberempfaenger|gegenpartei|partner|payee)$/),
    text:col(/^(verwendungszweck|zweck|beschreibung|buchungsdetails|description|memo)$/),type:col(/^(buchungstext|buchungsart|text)$/),
    currency:col(/^(waehrung|currency|waehrungscode|waehrungskennzeichen|whrg)$/),account:col(/^(ibanauftragskonto|auftragskontoiban|kontoinhaberiban|eigeneiban)$/)};
   continue;
  }
  if(!cols||!clean(row[cols.date]))continue;
  const c=cols, currency=clean(row[c.currency]).toUpperCase();
  if(currency&&!['EUR','€'].includes(currency))throw Error('Fremdwährung in der Tabelle.');
  const minus=clean(row[c.debit]),plus=clean(row[c.credit]);
  let value=c.amount>=0?money(row[c.amount],row[c.side]):minus&&plus?'':minus?money(minus,'S'):money(plus,'H');
  if(typeof row[c.amount]==='number'&&c.amount>=0&&Math.abs(row[c.amount]*100-Math.round(row[c.amount]*100))<1e-6)
   value=money(row[c.amount].toFixed(2),row[c.side]);
  const dateValue=day(row[c.date],year);
  if(!dateValue&&!value)continue;
  rows.push({date:dateValue,amount:value,party:clean(row[c.party]),text:[row[c.type],row[c.text]].map(clean).filter(Boolean).join(' · '),iban:clean(row[c.account])});
 }
 return rows;
}
export function csv(text){
 const delim=[';','\t',','].sort((a,b)=>Math.max(...text.slice(0,4096).split('\n').map(l=>l.split(b).length))-Math.max(...text.slice(0,4096).split('\n').map(l=>l.split(a).length)))[0];
 const matrix=[];
 let row=[],word='',quoted=false;
 for(let i=0;i<text.length;i++){
  const ch=text[i];
  if(ch==='"'){
   if(quoted&&text[i+1]==='"'){word+='"';i++;}else quoted=!quoted;
  }else if(!quoted&&(ch===delim||ch==='\n')){
   row.push(word.trim());word='';
   if(ch==='\n'){matrix.push(row);row=[];}
  }else word+=ch;
  if(row.length>500||matrix.length>10000)throw Error('Tabelle zu groß.');
 }
 if(quoted)throw Error('CSV-Anführungszeichen prüfen.');
 row.push(word.trim());matrix.push(row);
 return matrix;
}
export function camt(text){
 if(/<!DOCTYPE|<!ENTITY/i.test(text))throw Error('Nur CAMT ohne DTD.');
 const doc=new DOMParser().parseFromString(text,'application/xml');
 const result=[];
 const child=(node,name)=>Array.from(node?.children||[]).find(x=>x.localName===name);
 const get=(node,...path)=>clean(path.reduce(child,node)?.textContent);
 for(const entry of doc.getElementsByTagNameNS('*','Ntry')){
  const status=get(entry,'Sts','Cd')||get(entry,'Sts');
  if(status!=='BOOK')throw Error('Nur gebuchte CAMT-Umsätze verwenden.');
  const amt=child(entry,'Amt'),side=get(entry,'CdtDbtInd');
  if(amt?.getAttribute('Ccy')!=='EUR'||!['DBIT','CRDT'].includes(side))throw Error('CAMT-Währung und Richtung prüfen.');
  const details=child(child(entry,'NtryDtls'),'TxDtls');
  const party=child(child(details,'RltdPties'),side==='DBIT'?'Cdtr':'Dbtr');
  const aggregate=entry.getElementsByTagNameNS('*','TxDtls').length>1;
  result.push({date:(get(entry,'BookgDt','Dt')||get(entry,'BookgDt','DtTm')).slice(0,10),amount:money(amt.textContent,side),
   party:aggregate?'':get(party,'Nm')||get(party,'Pty','Nm'),
   text:(aggregate?'':get(details,'RmtInf','Ustrd'))||get(entry,'AddtlNtryInf')||get(entry,'AcctSvcrRef'),
   iban:get(entry.parentElement,'Acct','Id','IBAN')});
 }
 if(!result.length)throw Error('Keine CAMT-Buchungen gefunden.');
 return result;
}
export function mt940(text){
 const rows=[];
 let iban='';
 for(const part of text.replace(/\r/g,'').split(/\n(?=:\d\d[A-Z]?:)/)){
  if(part.startsWith(':25:'))iban=part.match(/\b[A-Z]{2}\d{2}[A-Z0-9]{11,30}\b/)?.[0]||'';
  if(/^:6[02][FM]:/.test(part)&&!/^:6[02][FM]:[CD]\d{6}EUR/.test(part))throw Error('Nur MT940 in EUR verwenden.');
  if(part.startsWith(':61:')){
   const m=part.match(/^:61:(\d\d)(\d\d)(\d\d)(?:(\d\d)(\d\d))?(R?[CD])[A-Z]?(\d+,\d{0,2})/);
   if(!m)throw Error('MT940-Zeile nicht lesbar.');
   const month=m[4]||m[2],diff=Number(month)-Number(m[2]);
   const y=2000+Number(m[1])+(diff>6?-1:diff< -6?1:0);
   rows.push({iban,date:y+'-'+month+'-'+(m[5]||m[3]),amount:money(m[7].replace(/,$/,',00'),['D','RC'].includes(m[6])?'S':'H'),text:''});
  }
  if(part.startsWith(':86:')&&rows.length)rows.at(-1).text=clean(part.slice(4).replace(/^\d{3}(?=\?)/,'').replace(/\?\d\d/g,' '));
 }
 return rows;
}
