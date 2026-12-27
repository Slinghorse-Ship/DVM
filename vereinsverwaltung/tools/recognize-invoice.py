"""Local bounded invoice text extraction. No network, no shell, no document actions."""
import json, os, re, sys, time, subprocess, pathlib
from decimal import Decimal, ROUND_HALF_UP, InvalidOperation
class RecognitionError(Exception): pass
BASE=pathlib.Path(sys.argv[1]).resolve() if len(sys.argv)>1 else None; DEADLINE=time.monotonic()+80

def execute(args):
    remaining=min(22,max(1,int(DEADLINE-time.monotonic())))
    if time.monotonic()>DEADLINE: raise RecognitionError('Zeitlimit der lokalen Erkennung erreicht.')
    output=BASE/'command.out'
    with output.open('wb') as out:
        p=subprocess.run(args,stdin=subprocess.DEVNULL,stdout=out,stderr=subprocess.DEVNULL,timeout=remaining,shell=False,cwd=BASE,env=dict(os.environ,OMP_THREAD_LIMIT='1',OMP_NUM_THREADS='1'))
    if p.returncode or output.stat().st_size>1000000: raise RecognitionError('Datei konnte nicht sicher gelesen werden.')
    return output.read_text('utf-8',errors='replace')

def tool(config,key):
    value=config.get(key,'')
    if not isinstance(value,str) or not os.path.isabs(value) or not os.path.isfile(value): raise RecognitionError('Lokale Texterkennung ist nicht vollständig eingerichtet.')
    return value

def tesseract_command(config, image):
    command=[tool(config,'tesseract')]
    if config.get('tesseract_loader'):
        library=config.get('tesseract_library_path','')
        if not isinstance(library,str) or not os.path.isabs(library) or not os.path.isdir(library):
            raise RecognitionError('Lokale Texterkennung ist nicht vollständig eingerichtet.')
        # Use the bundled loader explicitly: its ELF interpreter cannot carry a
        # path that is simultaneously valid inside the SSH chroot and PHP-FPM.
        command=[tool(config,'tesseract_loader'),'--inhibit-rpath','','--library-path',library,*command]
    command += [str(image),'stdout','-l',config.get('language','deu+eng'),'--psm','3']
    if config.get('tessdata'): command += ['--tessdata-dir',config['tessdata']]
    return command

def number(value):
    value=value.strip().replace(' ','')
    if ',' in value: value=value.replace('.','').replace(',','.')
    return value

# Only repair spaces inside known labels, never infer characters in an amount,
# name or bank account. Keep the original OCR text in the result for review.
def ocr_labels(text):
    labels=('Rechnungsnummer','Rechnungsdatum','Fälligkeitsdatum','Rechnungssumme',
            'Rechnungsbetrag','Gesamtsumme','Gesamtbetrag','Nettosumme','Bruttobetrag',
            'Umsatzsteuer von','Umsatzsteuer','Zahlungsweise','Endbetrag','Rechnungssteller','Rechnungsaussteller','Lieferant')
    for label in labels:
        pattern=r'(?<!\w)'+r'[ \t]{0,3}'.join(label.replace(' ',''))+r'(?!\w)'
        text=re.sub(pattern,label,text,flags=re.I)
    return re.sub(r'(?im)^(Rechnungsnummer[ \t]*:[ \t]*[A-Z0-9]+)[ \t]*-[ \t]*([A-Z0-9]+)[ \t]*(?=\r?$)',
                  r'\1-\2',text)


COLUMN_AMOUNT=r'(?:\d{1,8}[,.]\d{2}|\d{1,3}(?:\.\d{3}){1,2},\d{2})'


def tax_amount(base, rate):
    return (Decimal(base)*Decimal(rate)/100).quantize(Decimal('0.01'),rounding=ROUND_HALF_UP)


def read_tax_summary(lines, monetary, rates, warnings):
    """Only labelled net/VAT/gross totals with exact arithmetic, never balances due."""
    amount=COLUMN_AMOUNT
    for i,line in enumerate(lines):
        if not re.search(r'\b(?:Gesamtsumme|Gesamt|Summe|Total)\b',line,re.I): continue
        row=re.sub(r'[_|]+',' ',line).strip()
        match=re.fullmatch(r'(?:Gesamtsumme|Gesamt|Summe|Total)\s*:?\s*('+amount+r')\s+('+amount+r')\s+('+amount+r')\s*(?:EUR|€)?',row,re.I)
        if not match: continue
        header=' '.join(lines[max(0,i-7):i])
        if not re.search(r'\b(?:Netto|Net)\b.{0,220}\b(?:Brutto|Gross)\b',header,re.I) or not re.search(r'\b(?:MwSt|USt|VAT|Umsatzsteuer)\b',header,re.I): continue
        net,vat,gross=map(number,match.groups())
        if Decimal(net)+Decimal(vat)!=Decimal(gross):
            warnings.append('Netto, Steuer und Brutto in der Summenzeile stimmen nicht überein. Beträge manuell prüfen.')
            continue
        monetary['Rechnungsbetrag netto'].append(net)
        monetary['Umsatzsteuerbetrag'].append(vat)
        monetary['Rechnungsbetrag brutto'].append(gross)
        # A rate must appear in a detail row with the same basis and tax.
        for detail in lines[max(0,i-6):i]:
            parts=re.fullmatch(r'('+amount+r')\s+(\d{1,2})(?:[,.]0+)?\s*%\s+('+amount+r')\s+('+amount+r')',re.sub(r'[_|]+',' ',detail).strip())
            if parts and [number(parts[j]) for j in (1,3,4)]==[net,vat,gross] and tax_amount(net,parts[2])==Decimal(vat):
                rates.append(parts[2])


def column_items(lines,fields,warnings):
    """Rows without position numbers. PDF streams may emit the table before its headings."""
    net=any(re.search(r'\b(?:Bezeichnung|Beschreibung|Artikel)\s+(?:USt|MwSt)\.?\s*%\s+(?:Menge\s+)?Einheit\s+Nettopreis\s+Gesamt\b',line,re.I) for line in lines)
    gross=any(re.search(r'^Menge\s+.{0,70}(?:Titel|Artikel|Bezeichnung|Beschreibung)\s+(?:MwSt|USt)\.?\s+Einzelpr(?:eis|\.)\s+Gesamtpreis',line,re.I)
              and re.search(r'\(?Brutto\)?\s+\(?Brutto\)?',line+' '+next_line,re.I)
              for line,next_line in zip(lines,lines[1:]+['']))
    if net==gross: return []
    qty=r'(\d{1,6}(?:[,.]\d{1,3})?)'
    rate=r'(\d{1,2})(?:[,.]0+)?'
    price='('+COLUMN_AMOUNT+')'
    total='([-−]?'+COLUMN_AMOUNT+')'
    pattern=(r'(.{2,200}?)\s+'+rate+r'\s*%?\s+'+qty+r'\s*(Stck\.?|Stk\.?|Stück|Satz|Set|kg|m|l|Std\.?)'
             if net else qty+r'\s+(.{2,200}?)\s+'+rate+r'\s*%')
    pattern=re.compile(pattern+r'\s+'+price+r'\s+'+total+r'(?:\s*(?:EUR|€))?',re.I)
    items=[]
    for line in lines:
        if len(line)>320: continue
        row=pattern.fullmatch(line)
        if not row: continue
        if net: name,percent,quantity,unit,each,value=row.groups()
        else:
            quantity,name,percent,each,value=row.groups()
            unit=''
        each=number(each)
        quantity=number(quantity)
        value=number(value.replace('−','-'))
        if Decimal(quantity)<=0: continue
        discount=value.startswith('-')
        consistent=Decimal(quantity)*Decimal(each)==abs(Decimal(value))
        items.append({'number':str(len(items)+1),'name':name,'quantity':quantity,'unit':unit,
                      'unit_price':each,'line_amount':value,'tax_rate':percent,'tax_category':'',
                      'price_base_quantity':'','price_basis':'net' if net else 'gross',
                      'net_amount':value if net else '','gross_amount':value if gross else '',
                      'ambiguous':not consistent or discount,'uncertain':True,'original_line':line})
        if len(items)>100: break
    if not items: return []
    if any(item['line_amount'].startswith('-') for item in items):
        warnings.append('Abzug oder Gutschein erkannt. Den negativen Betrag bei der Aufteilung berücksichtigen und am Original prüfen.')
    if net:
        net_sum=sum(Decimal(i['line_amount']) for i in items)
        taxes=[tax_amount(i['line_amount'],i['tax_rate']) for i in items]
        gross_sum=net_sum+sum(taxes)
        reconciled=all(fields.get(key)==format(amount,'.2f') for key,amount in (
            ('Rechnungsbetrag netto',net_sum),('Umsatzsteuerbetrag',sum(taxes)),('Rechnungsbetrag brutto',gross_sum)))
        for item,tax in zip(items,taxes):
            if reconciled and not item['ambiguous']: item['gross_amount']=format(Decimal(item['net_amount'])+tax,'.2f')
            else: item['ambiguous']=True
    return items


STREET=r'^[^\d:|]{2,100}\s+\d{1,5}[a-z]?(?:\s*[-/]\s*\d{1,5}[a-z]?)?$'
LOCALITY=r'(?:(?:DE?|AT|CH)[ -])?\d{4,5}\s+[^\d]{2,100}'
COMPANY_FORM=r'\b(?:g?GmbH|AG|KG|KGaA|OHG|g?UG(?: \(haftungsbeschränkt\))?|e\.\s*(?:[VK]|Kfm|Kfr)\.?|eG|Ltd\.?|Inc\.?|LLC|SE|GbR)'
FORM_ONLY=re.compile(rf'(?:{COMPANY_FORM}|(?:(?:g?GmbH|AG|SE|UG)\s+)?&\s*Co\.?\s+(?:KG|KGaA|OHG))',re.I)
SELLER_LABEL=r'(?:Rechnungsteller|Rechnungssteller|Aussteller|Dienstleister|Verkauft durch|Vendor|Billed by|Bill from|Issued by|Rechnungsaussteller|Rechnungsabsender|Rechnungsleger|Aussteller der Rechnung|Rechnung von|Lieferant|Verkäufer|Verkauf durch|Verkauft von|Leistungserbringer|Supplier|Seller|Sold by|Invoice from|Invoice issuer|Invoiced by)'
BUYER_LABEL=r'(?:Rechnungsempfänger|Rechnungsadresse|Rechnungsanschrift|Rechnung an|Käufer|Kunde|Buyer|Customer|Bill to|Invoice to|Sold to|Billing address)'
REGISTERED_OFFICE=re.compile(r'(.{2,130}?\b(?:GmbH|AG|KG|OHG|UG(?: \(haftungsbeschränkt\))?|e\.V\.|Ltd\.?))\s*(?:[|·]\s*|\s+)(Sitz der Gesellschaft|Registergericht|Registered office)\s*:.*',re.I)
REGISTER_EVIDENCE=re.compile(r'\b(?:HR[AB]\s*\d+|Amtsgericht|Handelsregister|Company number)\b',re.I)


def can_wrap_company(prefix, line):
    return (2<=len(prefix)<=150 and re.search(r'[^\W\d_]',prefix)
            and not re.search(r'[:@|•·]',prefix) and not re.fullmatch(SELLER_LABEL,prefix,re.I)
            and not FORM_ONLY.fullmatch(prefix)
            and (line.startswith('&') or not re.search(COMPANY_FORM+r'$',prefix,re.I)))


def pdf_heading_pairs(textpage, labels):
    """Pair only headings with a shared baseline. Limit repeated text on large pages."""
    positions=[]
    for label in labels:
        search=textpage.search(label,match_whole_word=True)
        hits=[]
        try:
            while hit:=search.get_next():
                if len(hits)>=6: return []
                boxes=[textpage.get_charbox(n) for n in range(hit[0],hit[0]+hit[1])]
                hits.append((min(b[0] for b in boxes),min(b[1] for b in boxes),max(b[2] for b in boxes),max(b[3] for b in boxes)))
        finally: search.close()
        positions.append(hits)
    aligned=[]
    for left,y,end,top in positions[0]:
        for right,other_y,_,other_top in positions[1]:
            height=max(top,other_top)-min(y,other_y)
            if 3<=height<=20 and abs(y-other_y)<=height/3:
                aligned.append((left,right,y,height,end,max(top,other_top)))
    return aligned


def pdf_issuer_text(textpage, text):
    """Reorder only verified pairs of address columns, never the archived PDF text."""
    pair=(rf'(?P<seller>{SELLER_LABEL}):? +(?P<buyer>{BUYER_LABEL}):?'
          rf'|(?P<recipient>{BUYER_LABEL}):? +(?P<vendor>{SELLER_LABEL}):?')
    if len(text)>180000 or not re.search(SELLER_LABEL,text,re.I): return text
    rows=text.splitlines()
    pairs=[(i,match) for i,row in enumerate(rows) if len(row)<100 and (match:=re.fullmatch(pair,row.strip(),re.I))]
    if len(pairs)!=1: return text
    index,match=pairs[0]
    if index+3>=len(rows): return text
    seller_first=bool(match['seller'])
    labels=(match['seller'],match['buyer']) if seller_first else (match['recipient'],match['vendor'])
    # A repeated label elsewhere (e.g. another supplier) must remain in the
    # text for conflict checking. Require exactly one aligned pair of headings.
    aligned=[(x,right,y,h) for x,right,y,h,_,_ in pdf_heading_pairs(textpage,labels)
             if h>=4 and 100<=right-x<=400]
    if len(aligned)!=1: return text
    left,right,y,height=aligned[0]
    columns=[]
    for x,end in [(left,right-6),(right,right+min(400,right-left+50))]:
        area=textpage.get_text_bounded(left=x-3,right=end,bottom=y-8*height,top=y-height/4)
        block=[row.strip() for row in area.splitlines() if row.strip()][:4]
        if len(block)<3: return text
        count=4 if FORM_ONLY.fullmatch(block[1]) else 3
        if len(block)<count: return text
        columns.append(block[:count])
    # A separately printed legal form adds a row to just that side of the PDF.
    # Every line must still agree with the original reading order.
    depth=max(map(len,columns))
    if index+depth>=len(rows): return text
    for i in range(depth):
        if ' '.join(col[i] for col in columns if i<len(col)).split()!=rows[index+1+i].split(): return text
    seller,buyer=columns if seller_first else reversed(columns)
    checked=(seller,buyer) if depth==4 else (seller,)
    for col in checked:
        if len(col)==4 and not can_wrap_company(col[0],col[1]): return text
        if not (re.fullmatch(r'[^:|•·]{2,150}',col[0]) and re.fullmatch(STREET,col[-2],re.I)
                and re.fullmatch(LOCALITY,col[-1])): return text
    rows[index:index+depth+1]=['Rechnungssteller:',*seller,'Rechnungsempfänger:',*buyer]
    return '\n'.join(rows)


def pdf_registered_address(textpage, text):
    """Read the issuer column beside a registered-office heading, without changing the source text."""
    if len(text)>180000 or not re.search(r'Sitz der Gesellschaft|Registergericht|Registered office',text,re.I):
        return None
    rows=[line.strip() for line in text.replace('\u00a0',' ').splitlines() if line.strip()]
    headings=[(i,m) for i,row in enumerate(rows) if len(row)<=400 and (m:=REGISTERED_OFFICE.fullmatch(row))]
    if len(headings)!=1: return None
    index,match=headings[0]
    if index+2>=len(rows): return None
    aligned=[(x,right,y,h,top) for x,right,y,h,end,top in pdf_heading_pairs(textpage,match.groups())
             if 10<=right-end<=200]
    if len(aligned)!=1: return None
    left,right,y,height,top=aligned[0]
    band={'bottom':y-5*height,'top':top+1}
    area=textpage.get_text_bounded(left=left-2,right=right-5,**band)
    column=[line.strip() for line in area.splitlines() if line.strip()]
    if len(column)<3 or column[0]!=match[1]: return None
    street,town=column[1:3]
    if not (re.fullmatch(STREET,street,re.I) or re.fullmatch(r'Postfach\s+\d(?:[ ]?\d){1,9}',street,re.I)): return None
    if re.match(r'(?:Warenverkehr|Lieferadresse|Versand|Kunde|Empfänger|IBAN|Bank|Artikel)\b',street,re.I): return None
    if not re.fullmatch(LOCALITY,town) or re.search(r'[:|@]',town): return None
    # Both complete cells must occupy the original lines before any register
    # data. A second column must never complete a clipped postal address.
    rest=textpage.get_text_bounded(left=right-2,**band)
    adjacent=[line.strip() for line in rest.splitlines() if line.strip()]
    if len(adjacent)<3 or not adjacent[0].startswith(match[2]): return None
    if not REGISTER_EVIDENCE.search(' '.join(adjacent[:6])): return None
    for offset,cell in enumerate((street,town),1):
        if rows[index+offset].split()!=cell.split()+adjacent[offset].split(): return None
    return rows[index:index+3],street+'\n'+town


# Month names have an unambiguous reading even when day and month are
# both below 13. Leave numeric slash dates to human review.
MONTHS={name:index for index,names in enumerate((
    'januar january jan','februar february feb','märz maerz march mar','april apr','mai may',
    'juni june jun','juli july jul','august aug','september sept sep','oktober october oct okt',
    'november nov','dezember december dec dez'),1) for name in names.split()}


def invoice_month(match):
    month=MONTHS.get((match[2] or match[3]).lower())
    if not month: return match[0]
    day=int(match[1] or match[4])
    return f'{day:02d}.{month:02d}.{match[5]}'


def fields_from_text(text, header_hints=(), issuer_text=None, registered_addresses=()):
    text=text.replace('\u00a0',' ').replace('\ufffe','-'); lines=[x.strip() for x in text.splitlines() if x.strip()]; fields={}; warnings=['Alle erkannten Angaben sind ungeprüfte Vorschläge. Bankdaten und Beträge am Original kontrollieren.']
    reference_label=r'\b(?:(?:Rechnungs?|Faktura)[ -]?(?:nummer|nr\.?|no\.?)|(?:Rg|Re)\.?[ -]?nr\.?|Rechnung[ \t]*#|Invoice[ \t]*(?:number|no\.?|id|#))'
    reference_value=r'([A-Z0-9][A-Z0-9/._-]{1,80})(?![A-Z0-9/._-])'
    patterns={
      'Rechnungsnummer':reference_label+r'[ \t]*[:#]?[ \t]*'+reference_value,
      'Rechnungsdatum':r'\b(?:Rechnungs[- ]?datum|Invoice date|Datum)\s*:?\s*(\d{1,2}\.\d{1,2}\.(?:\d{4}|\d{2})|\d{4}-\d{2}-\d{2})(?!\d)',
      'Fälligkeit':r'(?:Fällig(?:keitsdatum|keit| am)?|Zahlbar bis|Zahlungsziel|Due date)\s*:?\s*(\d{1,2}\.\d{1,2}\.\d{2}(?:\d{2})?|\d{4}-\d{2}-\d{2})',
    }
    # A row of headings does not label the first value of the next row.
    # Only the native column check may associate these values.
    header_lines=[line for line in lines if len(re.findall(r'\b(?:Rechnungsnummer|Rechnungsdatum|Bestelldatum|Bestellnummer|Kundennummer|Invoice number|Invoice date)\b',line,re.I))<2 or re.search(r'\d',line)]
    # A standalone label may have its value below it. Do not join rows
    # of headings or interpret a date or money as an invoice identifier.
    stacked=[]
    for i,line in enumerate(lines[:-1]):
        if not re.fullmatch(reference_label+r'\s*:?',line,re.I): continue
        value=lines[i+1]
        if (re.fullmatch(reference_value,value,re.I) and re.search(r'\d',value)
                and not re.fullmatch(r'(?:\d{1,2}[./-]\d{1,2}[./-]\d{2,4}|\d{4}-\d{2}-\d{2}|\d+\.\d{2})',value)):
            stacked.append('Rechnungsnummer: '+value)
    header_text='\n'.join([*header_lines,*header_hints,*stacked])
    dates_text=re.sub(r'\b(?:(\d{1,2})\.?[ \t]+([a-zä]{3,10})\.?|([a-zä]{3,10})\.?[ \t]+(\d{1,2}),?)[ \t]+(\d{4})\b',
        invoice_month,header_text,flags=re.I)
    for label,pattern in patterns.items():
        source=header_text if label=='Rechnungsnummer' else dates_text
        matches=list(dict.fromkeys(m.strip() for m in re.findall(pattern,source,re.I)))
        if label=='Rechnungsnummer': matches=[m for m in matches if re.search(r'\d',m)]
        if len(matches)==1:
            val=matches[0]
            if label in ['Rechnungsdatum','Fälligkeit']:
                import datetime
                if label=='Rechnungsdatum' and re.fullmatch(r'\d{1,2}\.\d{1,2}\.\d{2}',val):
                    if int(val[-2:])>69 or not re.search(r'\b(?:Rechnungs[- ]?datum|Invoice date)\s*:?\s*'+re.escape(val)+r'(?!\d)',text,re.I): continue
                    val=val[:-2]+'20'+val[-2:]
                    warnings.append('Zweistelliges Rechnungsjahr als '+val[-4:]+' gelesen. Bitte am Original prüfen.')
                if label=='Fälligkeit' and re.fullmatch(r'\d{1,2}\.\d{1,2}\.\d{2}',val):
                    reference=fields.get('Rechnungsdatum','')
                    if not reference: continue
                    val=val[:-2]+reference[:2]+val[-2:]
                    if abs(int(val[-4:])-int(reference[:4]))>2: continue
                try: val=datetime.datetime.strptime(val,'%d.%m.%Y' if '.' in val else '%Y-%m-%d').date().isoformat()
                except ValueError: continue
            fields[label]=val
        elif len(matches)>1: warnings.append(label+': mehrere Angaben erkannt, bitte selbst auswählen.')
    # Label/value columns must not be zipped by ordinal position. Native PDF
    # extraction supplies only values found on the matching visual row or column.
    payment_methods=list(dict.fromkeys(match[1].strip() for line in lines if (match:=re.fullmatch(r'(?:Zahlungsart|Zahlungsweise|Zahlungsbedingung|Bezahlung durch|Payment method)[ \t]*:[ \t]*(.{1,120})',line,re.I))))
    for line in lines:
        method=re.match(r'^Zahlung per\s+(Kreditkarte|Debitkarte|PayPal|Klarna|Lastschrift|Überweisung)\b',line,re.I)
        if method and method[1] not in payment_methods: payment_methods.append(method[1])
    separate_payment=any(re.search(r'\b(?:Klarna|PayPal|Kreditkarte|Debitkarte|Lastschrift|Credit card|Debit card)\b',m,re.I) for m in payment_methods)
    if len(payment_methods)==1:
        fields['Zahlungsart']=payment_methods[0]
        if separate_payment: warnings.append('Zahlungsart laut Original: '+payment_methods[0]+'. Separate Zahlungsinformationen beachten; allgemeine Bankverbindungen nicht als Zahlungsanweisung übernehmen. Diese Angabe bestätigt keine Zahlung.')
    elif len(payment_methods)>1: warnings.append('Mehrere Zahlungsarten genannt; Zahlungsanweisung am Original prüfen. Keine Zahlung wird dadurch bestätigt.')
    invoice_tax_rates=[]
    monetary={'Rechnungsbetrag brutto':[], 'Rechnungsbetrag netto':[], 'Umsatzsteuerbetrag':[]}
    money=r'(?<![\d.,])([0-9]+(?:[. ][0-9]{3})*[,\.]\d{2})(?![\d.,])'
    # Short total labels are also used as table headings. Accept only one
    # complete amount, without additional words, percentages or deductions.
    total_line=re.compile(r'(?:Rechnungssumme|Gesamtsumme|Endbetrag|Summe brutto|Gesamt|Invoice total|Grand total|Total incl\.? VAT|Total including VAT|Total)'
        r'(?:\s*[:=]\s*|\s+)(?:EUR|USD|GBP|CHF|€)?\s*'
        r'(\d{1,10}[,.]\d{2}|\d{1,3}(?:[. ]\d{3}){1,2},\d{2}|\d{1,3}(?:,\d{3}){1,2}\.\d{2})'
        r'\s*(?:EUR|USD|GBP|CHF|€)?',re.I)
    for line in lines:
        total=total_line.fullmatch(line)
        if total:
            raw=total[1]
            amount=raw.replace(',','') if raw.rfind('.')>raw.rfind(',') else number(raw)
            monetary['Rechnungsbetrag brutto'].append(amount)
            continue
        label=None
        if re.search(r'\bTotal\s+EUR\s+inkl\.?\s+MwSt\.',line,re.I): label='Rechnungsbetrag brutto'
        elif re.match(r'^(?:Rechnungs(?:betrag|summe)\s+netto|Gesamt(?:betrag|summe)\s+netto|Gesamt ohne MwSt\.?|Gesamt[ -]?Netto|Nettobetrag|Netto(?:summe|betrag)?|Total excl\.? VAT)\b',line,re.I): label='Rechnungsbetrag netto'
        elif re.match(r'^(?:Gesamt[ -]?Brutto|Rechnungssumme\s+brutto|Gesamtsumme\s+brutto|Gesamtbetrag(?:\s+brutto)?|Rechnungsbetrag(?:\s+brutto)?|Bruttobetrag|Total incl\.? VAT|Grand total)\b',line,re.I): label='Rechnungsbetrag brutto'
        # Scans often omit the space after the label. Require the percent
        # sign for that spelling so an amount alone cannot become a rate.
        elif re.match(r'^(?:zzgl\.?\s*)?(?:\d{1,2}(?:[,.]\d+)?\s*%\s*)?(?:MwSt\.?|USt\.?|Umsatzsteuer|VAT)(?:\b|(?=\d{1,2}(?:[.,]\d+)?\s*%))',line,re.I):
            label='Umsatzsteuerbetrag'
            rate=re.match(r'^(?:zzgl\.?\s*)?(?:(?:MwSt\.?|USt\.?|Umsatzsteuer|VAT)\s*:?\s*\(?)?(\d{1,2}(?:[,.]\d{1,4})?)\s*%',line,re.I)
            if rate:
                raw_rate=re.sub(r'[,.]0+$','',rate[1])
                invoice_tax_rates.append(raw_rate)
                if raw_rate not in ('0','7','19'): rate=None
        if label=='Rechnungsbetrag brutto':
            # A qualifier can follow the amount or appear in parentheses.
            # Inspect it before dropping parenthesized tax metadata.
            if re.search(r'\b(?:abzüglich|abzgl|vor (?:Rabatt|Abzug)|before discount|less discount)\b',line,re.I):
                continue
            if re.search(r'\b(?:netto|net|(?:ohne|exkl\.?)\s+(?:MwSt|USt|Umsatzsteuer|Mehrwertsteuer)|excl\.? VAT)\b',line,re.I):
                if re.search(r'\b(?:brutto|gross|inkl|incl)\b',line,re.I): continue
                label='Rechnungsbetrag netto'
        if label:
            # Parenthesized tax basis/year and percent are not payable VAT.
            value_line=re.sub(r'\([^)]*\)','',line)
            if label=='Umsatzsteuerbetrag':
                value_line=re.sub(r'\b\d{1,2}(?:[.,]\d+)?\s*%', '', value_line)
            values=re.findall(money,value_line)
            if re.search(r'[-−]\s*\d',value_line): continue
            if label=='Umsatzsteuerbetrag' and re.search(r'\b(?:von|auf|on)\s+',value_line,re.I):
                # If OCR loses a decimal separator, the sole remaining amount
                # can be the tax base. Never present it as VAT.
                if len(values)==2 and rate:
                    base,tax=map(number,values)
                    if len(base)<=14 and len(tax)<=14 and tax_amount(base,raw_rate)==Decimal(tax):
                        monetary[label].append(tax)
                        continue
                warnings.append('Steuerbetrag und Berechnungsgrundlage bitte am Original prüfen.')
            elif len(values)==1: monetary[label].append(number(values[0]))
    for index,line in enumerate(lines[:-1]):
        if re.match(r'^MwSt\.?(?:\s+)Netto-Betrag\s+MwSt\.?-Betrag$',line,re.I):
            row=re.fullmatch(r'(\d{1,2})\s*%\s+('+money+r')\s+('+money+r')',lines[index+1])
            if row: monetary['Rechnungsbetrag netto'].append(number(row[2]));monetary['Umsatzsteuerbetrag'].append(number(row[4]));invoice_tax_rates.append(row[1])
    read_tax_summary(lines,monetary,invoice_tax_rates,warnings)
    for label,values in monetary.items():
        values=list(dict.fromkeys(values))
        if len(values)==1: fields[label]=values[0]
        elif len(values)>1: warnings.append(label+': mehrere Angaben erkannt, bitte selbst auswählen.')
    if re.search(r'(?im)^\s*(?:Zu zahlender Betrag|Offener Betrag|Restbetrag|Balance due)\s*:?\s*(?:EUR|€)?\s*0[,.]00(?:\s*(?:EUR|€))?\s*$',text):
        warnings.append('Offener Betrag laut Rechnung 0,00. Vor einer Zahlung den Kontoauszug prüfen. Die Rechnung bleibt unverändert.')
    if 'Rechnungsdatum' not in fields:
        dates=[]
        for line in lines:
            if re.search(r'\bRechnung\s+Nr',line,re.I): dates += re.findall(r'\b\d{1,2}\.\d{1,2}\.\d{4}\b',line)
        if len(set(dates))==1:
            import datetime
            try: fields['Rechnungsdatum']=datetime.datetime.strptime(dates[0],'%d.%m.%Y').date().isoformat()
            except ValueError: pass
    # Prefer labelled senders and complete sender address lines. A buyer/shipping
    # block or a bank name is never evidence of the invoice issuer.
    # Only the seller and contact pass may use spatially separated address lines.
    original_lines=lines
    if issuer_text is not None:
        lines=[row.strip() for row in issuer_text.replace('\u00a0',' ').replace('\ufffe','-').splitlines() if row.strip()]
    recipient_marker=r'^(?:Rechnung\s*:|(?:Käufer|Buyer|Kunde|Customer|Auftraggeber|Warenverkehr|Versandpartner|Versanddienstleister|Spedition|Fulfilment|Fulfillment)\s*(?:$|:)|(?:Rechnung an|Rechnungsempfänger|Rechnungsadresse|Rechnungsanschrift|Lieferung an|Lieferadresse|Lieferanschrift|Empfänger|Bill to|Ship to|Invoice to|Sold to|Billing address|Shipping address)\b)'
    def recipient_context(index):
        for prior in range(max(0,index-4),index+1):
            previous=lines[prior]
            if re.search(recipient_marker,previous,re.I):
                # A complete, delimited one-line shipping address does not
                # label the following independent sender letterhead as buyer.
                if prior<index and len(re.split(r'[|·•∙,]| \* ',previous,maxsplit=2))>=3 and re.search(r'\b\d{5}\b',previous): continue
                return True
        return False
    company_end=COMPANY_FORM+r'$'
    # A missing separator is not enough on its own. Restrict this fallback to
    # a labelled sender or a letterhead before an explicitly separate buyer.
    compact_header=re.compile(
        rf'(.{{2,145}}\s+{COMPANY_FORM})[ ,]+([^\d:|,]{{2,90}}?\s+\d{{1,5}}[a-z]?)'
        rf'[ ,]+({LOCALITY})',re.I)
    def before_buyer(index):
        if index>=10 or index+2>=len(lines) or not re.fullmatch(BUYER_LABEL+r'\s*:?',lines[index+1],re.I):
            return False
        # A buyer heading followed by a register line or an empty cell is ambiguous.
        buyer=lines[index+2]
        if (len(buyer)>300 or not re.search(r'[^\W\d_]',buyer) or re.search(recipient_marker,buyer,re.I)
                or re.match(SELLER_LABEL+r'\b',buyer,re.I) or re.match(registration,buyer,re.I)):
            return False
        if index+4<len(lines) and re.fullmatch(STREET,lines[index+3],re.I) and re.fullmatch(LOCALITY,lines[index+4]):
            return True
        parts=[v.strip() for v in buyer.rsplit(',',2)]
        return bool(len(parts)==3 and parts[0] and re.fullmatch(STREET,parts[1],re.I) and re.fullmatch(LOCALITY,parts[2]))
    # Outside the paired letterhead, require an adjacent registration.
    registration=r'^(?:(?:Amtsgericht|Registergericht|Handelsregister)\b.{0,90}\b(?:HR[AB]|GnR)\s*\d+|(?:HR[AB]|GnR)\s*\d+\b|(?:USt[. -]*Id(?:[. -]*Nr\.?|entifikationsnummer)?|Umsatzsteuer-Identifikationsnummer)\s*:?\s*DE(?:\s*\d){9}\b)'
    # Only fold a separate legal suffix immediately before a complete address.
    # Keep the original line breaks for invoice numbers, totals and positions.
    wrapped=[]
    start=0
    for i,line in enumerate(lines):
        if not (i>0 and i+2<len(lines) and len(line)<50 and FORM_ONLY.fullmatch(line)
                and re.fullmatch(STREET,lines[i+1],re.I) and re.fullmatch(LOCALITY,lines[i+2])
                and not recipient_context(i-1)):
            continue
        previous=lines[i-1]
        prefix=re.sub(r'^'+SELLER_LABEL+r'\s*:\s*','',previous,flags=re.I)
        if can_wrap_company(prefix,line):
            wrapped.extend(lines[start:i-1])
            wrapped.append(previous+' '+line)
            start=i+1
    if wrapped:
        wrapped.extend(lines[start:])
        lines=wrapped

    def seller_address(index):
        block=[]
        for following in lines[index+1:index+4]:
            if re.search(recipient_marker,following,re.I) or re.match(SELLER_LABEL+r'\b',following,re.I): break
            block.append(following)
            if re.fullmatch(LOCALITY,following):
                if len(block)>=2 and re.search(r'\d',block[0]): return '\n'.join(block)
                break
        return ''

    # A standalone heading may precede the name. Require company or address
    # evidence on that side of the recipient boundary, never just the next line.
    sellers={}
    letterheads=[]
    for index,line in enumerate(lines):
        found=re.fullmatch(SELLER_LABEL+r'(?:\s*:\s*(.{0,400}))?',line,re.I)
        if not found and len(line)<190:
            # A label with no colon can also be the start of an unrelated sentence.
            inline=re.fullmatch(r'(?:Verkauft von|Verkauft durch|Verkauf durch|Rechnung von|Sold by|Invoice from|Issued by|Billed by)\s+([^:]{2,150})',line,re.I)
            if inline and re.search(company_end,inline[1],re.I) and seller_address(index) and not recipient_context(index):
                found=inline
        if found and not found[1]:
            index+=1
            if index>=len(lines): continue
            value=lines[index]
        elif found:
            value=found[1]
        else:
            if recipient_context(index): continue
            value=line
        if not 2<=len(value)<=400 or re.search(recipient_marker,value,re.I): continue
        if re.search(r'\b(?:Rechnungsempfänger|Rechnungsadresse|Lieferadresse|Lieferanschrift|Bill to|Ship to|Invoice to|Sold to)\b',value,re.I): continue
        # OCR often turns centred dots into spaced hyphens or stars. Unspaced hyphens
        # remain part of names/street names, not address delimiters.
        parts=[part.strip() for part in re.split(r'[·|•∙]|\s+[-–—*]\s+',value)]
        header=len(parts)>=3 and re.search(r'\d',parts[1]) and re.fullmatch(LOCALITY,parts[2])
        if not header and value.count(',')>=2:
            # Split from the end so commas inside a company name survive.
            candidate=[part.strip() for part in value.rsplit(',',2)]
            if ((found or re.search(company_end,candidate[0],re.I))
                    and re.fullmatch(STREET,candidate[1],re.I) and re.fullmatch(LOCALITY,candidate[2])):
                parts=candidate
                header=True
        if not header and (found or before_buyer(index)):
            compact=compact_header.fullmatch(value)
            if (compact and ':' not in compact[1] and re.fullmatch(STREET,compact[2],re.I)
                    and not re.search(r'[:@|,]',compact[3])):
                parts=list(compact.groups())
                header=True
        name=parts[0] if header else value
        if not 2<=len(name)<=150 or FORM_ONLY.fullmatch(name) or not re.search(r'[^\W\d_]',name): continue
        if re.search(r'\b(?:IBAN|BIC|Bankverbindungen?)\b',name,re.I): continue
        if re.match(r'(?:Rechnung|Rechnungsnummer|Rechnungsdatum|Datum|Kundennummer|Invoice|Order|Telefon|E-Mail)\b',name,re.I): continue
        if not found and re.search(r'\b(?:Bank|[\w-]*bank\s+eG|Sparkasse|Kunde|Customer|Empfänger|Warenverkehr)\b',name,re.I): continue
        if header:
            letterheads.append((name,'\n'.join(parts[1:3])))
        elif (not found and index+3<len(lines) and re.search(company_end,name,re.I)
                and ':' not in name
                and re.fullmatch(STREET,lines[index+1],re.I) and re.fullmatch(LOCALITY,lines[index+2])
                and (re.match(registration,lines[index+3],re.I) or before_buyer(index+2))):
            letterheads.append((name,'\n'.join(lines[index+1:index+3])))
        if found:
            # Generic labels may also introduce a platform or a shipping service.
            if re.match(r'^(?:Dienstleister|Vendor|Aussteller)\b',line,re.I) and not header and not seller_address(index):
                if not re.search(company_end,name,re.I): continue
            if not found[1] and not header and not seller_address(index):
                if not re.search(company_end,name,re.I): continue
            sellers[index]=name
    explicit=list(dict.fromkeys(sellers.values()))
    # A registered-office heading plus register information distinguishes an
    # issuer from a fulfilment provider or a second address in the footer.
    legal=[]
    for index,line in enumerate(lines):
        match=REGISTERED_OFFICE.fullmatch(line)
        if not match or recipient_context(index): continue
        if REGISTER_EVIDENCE.search(' '.join(lines[index:index+6])):
            legal.append(match[1])
            for block,address in registered_addresses:
                if block==lines[index:index+3]: letterheads.append((match[1],address))
    candidates=list(dict.fromkeys([name for name,address in letterheads]+legal))
    if len(explicit)==1:
        fields['Rechnungssteller']=explicit[0]
    elif len(explicit)>1:
        warnings.append('Mehrere Rechnungssteller genannt; Firma und Anschrift bitte am Original auswählen.')
    elif len(candidates)==1:
        fields['Rechnungssteller']=candidates[0]
        warnings.append('Firmenname aus der Anbieterkennzeichnung vorgeschlagen. Absender am Original prüfen.' if legal else 'Firmenname aus dem Briefkopf vorgeschlagen; Absender am Original prüfen.')
    elif len(candidates)>1:
        warnings.append('Mehrere Absenderzeilen erkannt; Firma und Anschrift bitte am Original auswählen.')
    if 'Rechnungssteller' in fields:
        addresses=list(dict.fromkeys(address for name,address in letterheads if name==fields['Rechnungssteller']))
        for index,name in sellers.items():
            if name==fields['Rechnungssteller']:
                address=seller_address(index)
                if address and address not in addresses: addresses.append(address)
        if len(addresses)==1: fields['Anschrift Rechnungssteller']=addresses[0]
        elif len(addresses)>1: warnings.append('Mehrere Anschriften zum Rechnungssteller erkannt. Bitte selbst auswählen.')
    supplier=fields.get('Rechnungssteller','')
    # Just the latest occurrence can cover this line. Checking all earlier
    # mentions for every item makes invoices with repeated brands quadratic.
    supplier_folded=supplier.casefold()
    supplier_start=-5
    contacts={'E-Mail Rechnungssteller':[], 'Telefon Rechnungssteller':[]}
    email_pattern=r"(?<![\w@])[A-Z0-9.!#$%&'*+/=?^_`{|}~-]+@[A-Z0-9](?:[A-Z0-9.-]*[A-Z0-9])?\.[A-Z]{2,63}(?![\w@])"
    for index,line in enumerate(lines):
        if supplier_folded and supplier_folded in line.casefold():
            supplier_start=index
        elif re.search(r'^(?:Geschäftsführer|Aufsichtsrat|Registergericht|Bankverbindungen|(?:Ihre )?Kundennummer|Warenverkehr|Bestellnummer)\s*:',line,re.I):
            supplier_start=-5
        if index-supplier_start>4 or recipient_context(index): continue
        contacts['E-Mail Rechnungssteller'] += re.findall(email_pattern,line,re.I)
        for match in re.finditer(r'\b(?:Telefon|Tel\.?)[ \t]*:?[ \t]*(\+?\d[\d ()/.-]{4,40}\d)',line,re.I):
            value=match[1].strip()
            if 6<=len(re.sub(r'\D','',value))<=18: contacts['Telefon Rechnungssteller'].append(value)
    for label,values in contacts.items():
        values=list(dict.fromkeys(values))
        if len(values)==1: fields[label]=values[0]
        elif len(values)>1: warnings.append(label+': mehrere Angaben erkannt, bitte selbst auswählen.')
    # Restore the original order for bank data, totals, taxes and positions.
    lines=original_lines
    # Keep every checksum-valid account, but never combine columns by ordinal
    # position. A BIC/name belongs to an IBAN only when that line is unambiguous.
    bank_accounts=[];bank_occurrences={}
    iban_lengths={'DE':22,'AT':20,'CH':21,'GB':22,'NL':18,'BE':16,'FR':27,'IT':27,'ES':24,'PL':28,'DK':18,'NO':15,'FI':18,'LU':20,'PT':25,'IE':22,'SE':24,'HU':28,'CZ':24,'SK':24,'RO':24,'GR':27}
    bic_pattern=r'\bBIC(?:\s*\(SWIFT\)|/SWIFT)?\s*:?\s*([A-Z]{6}[A-Z0-9]{2}(?:[A-Z0-9]{3})?)\b'
    for index,line in enumerate(lines):
        if recipient_context(index): continue
        accounts=[]
        for match in re.finditer(r'\b[A-Z]{2}\d{2}(?:[ ]?[A-Z0-9]){11,34}',line):
            candidate=match[0].replace(' ','');sizes=[iban_lengths[candidate[:2]]] if candidate[:2] in iban_lengths else range(min(len(candidate),34),14,-1)
            for size in sizes:
                if len(candidate)<size:continue
                if len(candidate)>size and candidate[size].isdigit():continue
                raw=candidate[:size];digits=''.join(str(ord(char)-55) if char.isalpha() else char for char in raw[4:]+raw[:4])
                if digits.isdigit() and int(digits)%97==1:
                    accounts.append(raw);break
        accounts=list(dict.fromkeys(accounts))
        bics=list(dict.fromkeys(re.findall(bic_pattern,line,re.I)))
        prefix=re.split(r'\b(?:BLZ|Bankleitzahl|Konto(?:nummer)?|Kto\.?|BIC|IBAN)\b',line,maxsplit=1,flags=re.I)[0].strip(' ()-·|,:')
        name=prefix if len(prefix)<=150 and re.search(r'Bank|Sparkasse|Raiffeisen',prefix,re.I) and not re.search(r'\d',prefix) else ''
        for iban in accounts:
            if iban not in bank_occurrences:bank_occurrences[iban]=[]
            bank_occurrences[iban].append((bics[0].upper() if len(accounts)==1 and len(bics)==1 else '',name if len(accounts)==1 else ''))
    for iban,occurrences in bank_occurrences.items():
        bics=set(bic for bic,name in occurrences if bic);names=set(name for bic,name in occurrences if name)
        if len(bics)>1 or len(names)>1: warnings.append('Widersprüchliche Bankangaben zu einem Konto; BIC und Bankname am Original prüfen.')
        bank_accounts.append({'iban':iban,'bic':next(iter(bics)) if len(bics)==1 else '', 'bank_name':next(iter(names)) if len(names)==1 else ''})
    if len(bank_accounts)==1 and len(payment_methods)<=1 and not separate_payment:
        fields['IBAN']=bank_accounts[0]['iban']
        if bank_accounts[0]['bic']: fields['BIC']=bank_accounts[0]['bic']
    elif len(bank_accounts)>1: warnings.append('Mehrere gültige Bankkonten erkannt; Konto ausdrücklich auswählen und am Original prüfen.')
    currencies=set(re.findall(r'\b(?:EUR|USD|GBP|CHF)\b',text))
    if '€' in text: currencies.add('EUR')
    if len(currencies)==1: fields['Währung']=next(iter(currencies))
    fields['Belegart']='Gutschrift' if re.search(r'\b(?:Gutschrift|Credit note)\b',text,re.I) else ('Rechnung' if re.search(r'\b(?:Rechnung|Invoice)\b',text,re.I) else 'Unbekannt')
    items=[]
    # Only tabular lines with explicit position, quantity, unit price and final amount.
    for line in lines:
        m=re.match(r'^(\d{1,4})\s+(.{2,180}?)\s+(\d+(?:[,.]\d+)?)\s*(Stk\.?|Stück|Satz|Sätze|Set|m|kg|l)?\s+([\d.]+,\d{2}|\d+\.\d{2})\s+(?:(\d{1,2})\s*%\s+)?([\d.]+,\d{2}|\d+\.\d{2})(?:\s*(?:EUR|€))?$',line,re.I)
        if m:
            items.append({'number':m[1],'name':m[2],'quantity':number(m[3]),'unit':m[4] or '', 'unit_price':number(m[5]),'net_amount':'','gross_amount':'','line_amount':number(m[7]),'tax_rate':m[6] or '', 'tax_category':'','price_base_quantity':'','ambiguous':True,'uncertain':True,'original_line':line})
    if not items:
        # PDF text streams sometimes split description and numeric columns across lines.
        pending=None
        numeric=r'(\d+(?:[,.]\d+)?)\s+\((\d{1,2}(?:[,.]\d+)?)\s*%\)\s+([\d.]+,\d{2}|\d+\.\d{2})\s*(?:EUR|€)?\s+([\d.]+,\d{2}|\d+\.\d{2})\s*(?:EUR|€)?'
        for line in lines:
            full=re.match(r'^(\d{1,4})\s+(.{2,240}?)\s+'+numeric+r'$',line,re.I)
            if full: parts=(full[1],full[2],full[3],full[4],full[5],full[6]);pending=None
            else:
                n=re.fullmatch(numeric,line,re.I)
                if n and pending: parts=(*pending,n[1],n[2],n[3],n[4]);pending=None
                else:
                    title=re.match(r'^(\d{1,4})\s+([^\d].{1,180})$',line)
                    if title: pending=(title[1],title[2])
                    elif re.match(r'^(?:Gesamt|Rechnung|Netto|Brutto)',line,re.I): pending=None
                    continue
            items.append({'number':parts[0],'name':parts[1],'quantity':number(parts[2]),'unit':'','unit_price':number(parts[4]),'net_amount':'','gross_amount':'','line_amount':number(parts[5]),'tax_rate':number(parts[3]),'tax_category':'','price_base_quantity':'','ambiguous':True,'uncertain':True,'original_line':line})
    if not items and re.search(r'Einzelpreis\s+Brutto\s*Betrag\s*\(Brutto\)',text,re.I):
        # A common PDF reading order is quantities/prices, then description, then position/article ID.
        for index,line in enumerate(lines[:-2]):
            values=re.fullmatch(r'(\d+(?:[,.]\d+)?)\s+(Stück|Stk\.?|Satz|Sätze|Set)\s+([\d.]+,\d{2})\s+([\d.]+,\d{2})',line,re.I)
            position=re.match(r'^(\d{1,4}(?:\.\d{1,3})?)\s+([A-Z0-9][A-Z0-9-]{3,})(?:\s+.{1,100})?$',lines[index+2])
            description=lines[index+1]
            if not values or not position or not 2<=len(description)<=240: continue
            items.append({'number':position[1],'name':description,'quantity':number(values[1]),'unit':values[2],'unit_price':number(values[3]),'net_amount':'','gross_amount':number(values[4]),'line_amount':number(values[4]),'price_basis':'gross','tax_rate':'','tax_category':'','price_base_quantity':'','ambiguous':False,'uncertain':True,'original_line':' | '.join(lines[index:index+3])})
        # Unpriced dotted children belong to the explicitly priced .0 package.
        # Keep their quantities and names without inventing prices or charging
        # them twice. The current form reads name and original_line directly.
        package_components={}
        for index,line in enumerate(lines[:-2]):
            quantity=re.fullmatch(r'(\d+(?:[,.]\d+)?)\s+(Stück|Stk\.?|Satz|Sätze|Set)',line,re.I)
            child=re.fullmatch(r'(\d{1,4}\.\d{1,3})\s+([A-Z0-9][A-Z0-9-]{3,})(?:\s+(.{1,100}))?',lines[index+2])
            if quantity and child and not child[1].endswith('.0') and 2<=len(lines[index+1])<=240:
                package_components.setdefault(child[1].split('.')[0],[]).append({'number':child[1],'name':lines[index+1],'quantity':number(quantity[1]),'unit':quantity[2],'article_id':child[2],'brand':child[3] or ''})
        for item in items:
            if not item['number'].endswith('.0'): continue
            components=package_components.get(item['number'].split('.')[0],[])
            if components:
                item['components']=components
                detail='Paketbestandteile ohne Einzelpreis: '+'; '.join(c['number']+': '+c['quantity']+' '+c['unit']+' '+c['name'] for c in components)
                item['original_line']+=' | '+detail
                short='; '.join(c['quantity']+'× '+c['name'] for c in components)
                item['name']=(item['name']+' (Paket: '+short+')')[:200]
    if not items:
        # Labelled single-article invoices may have no position-number column.
        # A NET value is only classified when it exactly reconciles to the
        # explicit invoice net/VAT/gross totals; otherwise keep it ambiguous.
        articles=[index for index,line in enumerate(lines) if re.match(r'^Artikel\s*:',line,re.I)]
        if len(articles)==1:
            index=articles[0];block=[]
            for line in lines[index+1:index+14]:
                if re.match(r'^(?:Rechnungsbetrag|Gesamtbetrag|Bezahlung|Zahlungsziel)\b',line,re.I): break
                block.append(line)
            article=re.match(r'^Artikel\s*:\s*(.{2,500}?)\s+('+money+r')\s*(?:EUR|€)$',lines[index],re.I)
            quantities=[re.fullmatch(r'Stück\s*:\s*(\d{1,6})(?:\s*[x×]\s*(\d{1,6}))?\s+(Stück|Stk\.?|Satz|Sätze|Set)',line,re.I) for line in block]
            quantities=[q for q in quantities if q]
            if article and len(quantities)==1:
                q=quantities[0];quantity=str(int(q[1])*int(q[2] or '1'));amount=number(article[2]);rate=invoice_tax_rates[0] if len(set(invoice_tax_rates))==1 and invoice_tax_rates[0] in ('0','7','19') else ''
                net=fields.get('Rechnungsbetrag netto','');gross=fields.get('Rechnungsbetrag brutto','');vat=fields.get('Umsatzsteuerbetrag','')
                explicit_net=bool(net and gross and vat and rate and Decimal(amount)==Decimal(net) and Decimal(net)+Decimal(vat)==Decimal(gross) and (Decimal(net)*Decimal(rate)/100).quantize(Decimal('.01'),rounding=ROUND_HALF_UP)==Decimal(vat))
                if int(quantity)>0: items.append({'number':'1','name':article[1][:200],'quantity':quantity,'unit':q[3],'unit_price':amount if quantity=='1' else '', 'net_amount':amount if explicit_net else '', 'gross_amount':gross if explicit_net else '', 'line_amount':amount,'price_basis':'net' if explicit_net else '', 'tax_rate':rate,'tax_category':'','price_base_quantity':'','ambiguous':not explicit_net,'uncertain':True,'original_line':' | '.join([lines[index],*block])})
    if not items:
        items=column_items(lines,fields,warnings)
    rates=set(invoice_tax_rates)
    if len(rates)>1:
        # Individual tax amounts are not the VAT total, even if they coincide.
        fields.pop('Umsatzsteuerbetrag',None)
    if rates:
        fields['Umsatzsteuersatz']=' / '.join(sorted(rates))
    if len(rates)==1 and rates.issubset({'0','7','19'}) and all(not item['tax_rate'] or item['tax_rate'] in rates for item in items):
        for item in items:
            if not item['tax_rate']: item['tax_rate']=invoice_tax_rates[0]
    if items and 'Rechnungsbetrag brutto' in fields:
        try:
            total=sum(Decimal(i['gross_amount'] if not i.get('ambiguous',True) and i.get('gross_amount') else i['line_amount']) for i in items)
            if total!=Decimal(fields['Rechnungsbetrag brutto']): warnings.append('Positionssumme weicht vom Rechnungsbetrag ab. Netto/Brutto, Rabatte und Rundungen am Original prüfen; keine automatische Korrektur.')
        except (InvalidOperation,KeyError): pass
    if not items: warnings.append('Keine eindeutig gegliederten Positionszeilen erkannt. Artikel und Einzelpreise bitte am Original eintragen.')
    return {'fields':fields,'bank_accounts':bank_accounts,'items':items[:100],'items_truncated':len(items)>100,'warnings':warnings}


def invoice_column_hints(textpage):
    """Match adjacent headings and the actual text directly below each one."""
    headings=[]
    for label in ('Rechnungsnummer','Rechnungsdatum','Invoice number','Invoice date'):
        search=textpage.search(label,match_whole_word=True)
        try:
            for _ in range(8):
                found=search.get_next()
                if not found: break
                boxes=[textpage.get_charbox(n) for n in range(found[0],found[0]+found[1])]
                left,bottom=min(b[0] for b in boxes),min(b[1] for b in boxes)
                right,top=max(b[2] for b in boxes),max(b[3] for b in boxes)
                if 2<=top-bottom<=25: headings.append((label,left,bottom,right,top))
        finally: search.close()
    hints=[]
    for label,left,bottom,right,top in headings:
        height=top-bottom
        if not any(other!=label and abs(y-bottom)<=height/3 and (x>right or end<left)
                   for other,x,y,end,_ in headings): continue
        band={'bottom':bottom-2.7*height,'top':bottom-height/5}
        value=textpage.get_text_bounded(left=left-2,right=right+2,**band).strip()
        pattern=r'\d{1,2}\.\d{1,2}\.\d{4}|\d{4}-\d{2}-\d{2}' if label.endswith(('datum','date')) else r'[A-Z0-9][A-Z0-9/._-]{1,80}'
        if not re.fullmatch(pattern,value,re.I) or not re.search(r'\d',value): continue
        # A clipped number at the edge of a cell must never become a suggestion.
        complete=textpage.get_text_bounded(left=left-10,right=right+10,**band).split()
        if value in complete: hints.append(label+': '+value)
    return hints


def pdf_header_hints(textpage):
    """Read only exact invoice labels, on their visual row, never column order."""
    hints=[]
    for label in ('Rechnungsnummer','Rechnungsdatum'):
        search=textpage.search(label+':',match_whole_word=True)
        try:
            for _ in range(8):
                match=search.get_next()
                if not match: break
                boxes=[textpage.get_charbox(index) for index in range(match[0],match[0]+match[1])]
                bottom=min(box[1] for box in boxes);top=max(box[3] for box in boxes);right=max(box[2] for box in boxes)
                if not 2<=top-bottom<=25: continue
                value=textpage.get_text_bounded(left=right+1,bottom=bottom-1,right=right+260,top=top+1).strip()
                pattern=r'\d{1,2}\.\d{1,2}\.\d{4}|\d{4}-\d{2}-\d{2}' if label=='Rechnungsdatum' else r'[A-Z0-9][A-Z0-9/._-]{1,80}'
                if re.fullmatch(pattern,value,re.I) and re.search(r'\d',value): hints.append(label+': '+value)
        finally: search.close()
    try: hints.extend(invoice_column_hints(textpage))
    except Exception: pass  # Keep valid same-line readings if optional column geometry is unavailable.
    return hints


def raster_scale(width, height):
    # PDF coordinates are points (72/in); target 300 dpi without relaxing limits.
    import math
    if not math.isfinite(width) or not math.isfinite(height) or width <= 0 or height <= 0:
        raise RecognitionError('Ungültige PDF-Seitengröße.')
    return min(300 / 72, 3508 / max(width, height), math.sqrt(15000000 / (width * height)))


def prepare_ocr_image(image):
    from PIL import Image, ImageOps
    if image.width <= 0 or image.height <= 0 or image.width * image.height > 20000000:
        raise RecognitionError('Bild hat zu viele Pixel (maximal 20 Millionen).')
    oriented = ImageOps.exif_transpose(image)
    try:
        oriented.thumbnail((3508, 3508), Image.Resampling.LANCZOS)
        # Transparent invoice backgrounds must become white rather than black.
        rgba = oriented.convert('RGBA')
        try:
            clean = Image.new('RGB', rgba.size, 'white')
            clean.paste(rgba, mask=rgba.getchannel('A'))
            return clean
        finally:
            rgba.close()
    finally:
        oriented.close()


def main():
    request=json.load(sys.stdin);config=request['runtime'];mime=request['mime'];source=BASE/'input.bin'
    from invoice_ocr_sandbox import activate
    activate(BASE,config)
    if source.stat().st_size>10485760 or mime not in ['application/pdf','image/jpeg','image/png','image/heic','image/heif']: raise RecognitionError('Dateigröße oder Dateityp für Texterkennung nicht zulässig.')
    try:
        import resource
        resource.setrlimit(resource.RLIMIT_CPU,(70,75));resource.setrlimit(resource.RLIMIT_FSIZE,(64*1024*1024,64*1024*1024));resource.setrlimit(resource.RLIMIT_AS,(1024*1024*1024,1024*1024*1024))
    except ImportError: pass
    if request.get('mode')=='report_text':
        if mime!='application/pdf': raise RecognitionError('PDF erforderlich.')
        import pypdfium2 as pdfium
        texts=[]
        with pdfium.PdfDocument(source.read_bytes()) as pdf:
            if not 1<=len(pdf)<=12: raise RecognitionError('Bericht zu umfangreich.')
            for page in pdf:
                try:
                    textpage=page.get_textpage()
                    try:
                        if textpage.count_chars()>50000: raise RecognitionError('Berichtsseite zu umfangreich.')
                        texts.append(textpage.get_text_range())
                    finally: textpage.close()
                finally: page.close()
        return {'state':'ready','text':'\n'.join(texts)}
    if mime=='application/pdf':
        from invoice_embedded_xml import extract
        try: embedded=extract(source.read_bytes())
        except ValueError as error: raise RecognitionError(str(error)) from error
        if request.get('mode')=='embedded_xml' or embedded.get('embedded'): return embedded
    texts=[];issuer_pages={};registered_addresses=[];ocr_pages=set();header_hints=[];used_ocr=False;used_text=False
    if mime=='application/pdf':
        import pypdfium2 as pdfium
        with pdfium.PdfDocument(source.read_bytes()) as pdf:
            if not 1<=len(pdf)<=6: raise RecognitionError('Für die Texterkennung höchstens sechs PDF-Seiten verwenden.')
            for index in range(len(pdf)):
                if time.monotonic()>DEADLINE: raise RecognitionError('Zeitlimit der lokalen Erkennung erreicht.')
                page=pdf[index]
                try:
                    textpage=page.get_textpage()
                    try:
                        value=textpage.get_text_range()
                        if len(re.sub(r'\s','',value))>=40:
                            try:
                                issuer=pdf_issuer_text(textpage,value)
                                if issuer!=value: issuer_pages[len(texts)]=issuer
                            except Exception: pass  # Keep the original text if geometry is unavailable.
                            try:
                                address=pdf_registered_address(textpage,value)
                                if address: registered_addresses.append(address)
                            except Exception: pass  # Optional address evidence only.
                            try: header_hints.extend(pdf_header_hints(textpage))
                            except Exception: pass  # Optional header evidence must not prevent manual review.
                    finally: textpage.close()
                    if len(re.sub(r'\s','',value))>=40: texts.append(value);used_text=True;continue
                    width,height=page.get_size()
                    if width<=0 or height<=0: raise RecognitionError('Ungültige PDF-Seitengröße.')
                    bitmap=page.render(scale=raster_scale(width,height))
                    try:
                        with bitmap.to_pil() as pixels:
                            with prepare_ocr_image(pixels) as prepared: prepared.save(BASE/'page.png', dpi=(300,300))
                    finally: bitmap.close()
                finally: page.close()
                ocr=tesseract_command(config,BASE/'page.png')
                ocr_pages.add(len(texts));texts.append(execute(ocr));used_ocr=True;(BASE/'page.png').unlink(missing_ok=True)
    else:
        from PIL import Image
        if mime in ['image/heic','image/heif']:
            from heic_invoice_image import decode
            img=decode(source,config)
        else:
            img=Image.open(source,formats=['JPEG' if mime=='image/jpeg' else 'PNG'])
        with img:
            if img.width*img.height>20000000: raise RecognitionError('Bild hat zu viele Pixel (maximal 20 Millionen).')
            if request.get('mode')=='preview':
                if mime not in ['image/heic','image/heif']: raise RecognitionError('Keine HEIC-Vorschau.')
                import io,base64
                img.thumbnail((1600,1600));output=io.BytesIO();img.convert('RGB').save(output,format='JPEG',quality=80)
                jpeg=output.getvalue()
                if len(jpeg)>1500000: raise RecognitionError('Vorschau ist zu groß.')
                return {'state':'ready','preview_base64':base64.b64encode(jpeg).decode('ascii')}
            with prepare_ocr_image(img) as prepared: prepared.save(BASE/'page.png', dpi=(300,300))
        ocr=tesseract_command(config,BASE/'page.png')
        ocr_pages.add(len(texts));texts.append(execute(ocr));used_ocr=True
    text='\n\n'.join(texts)
    if len(text)>180000:raise RecognitionError('Erkannter Text überschreitet die sichere Obergrenze.')
    if not text.strip():raise RecognitionError('Kein lesbarer Text erkannt. Bitte eine schärfere Vorlage verwenden.')
    for i in ocr_pages: texts[i]=ocr_labels(texts[i])
    proposal_text='\n\n'.join(texts) if used_ocr else text
    issuer_text=None
    if issuer_pages:
        issuer_text='\n\n'.join(issuer_pages.get(i,value) for i,value in enumerate(texts))
    return {'state':'ready','method':'mixed' if used_ocr and used_text else ('ocr' if used_ocr else 'text'),'text':text,**fields_from_text(proposal_text,header_hints,issuer_text,registered_addresses)}
if __name__=='__main__':
    try: result=main()
    except Exception as error:
        safe=str(error) if isinstance(error,RecognitionError) else 'Datei konnte nicht sicher erkannt werden. Bitte Original manuell prüfen.'
        result={'state':'failed','error':safe,'fields':{},'items':[]}
    print(json.dumps(result,ensure_ascii=False))
