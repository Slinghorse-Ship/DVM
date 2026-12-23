"""Synthetic native-PDF regression: spatial labels, never guessed column order."""
import importlib.util
import io
from itertools import zip_longest
from pathlib import Path

import pypdfium2 as pdfium
from reportlab.pdfgen import canvas

spec=importlib.util.spec_from_file_location('recognition',Path(__file__).resolve().parents[1]/'tools'/'recognize-invoice.py')
m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
labels=['Rechnungsnummer','Bestellnummer','Kundennummer','Bestelldatum','Rechnungsdatum','Referenz']
values=['SYNTH-2025-009','ORDER.2025.008','12345678','19.07.2025','23.07.2025','']

def read_header(values, conflicting=None):
    stream=io.BytesIO();pdf=canvas.Canvas(stream,pagesize=(595,842));pdf.setFont('Helvetica',10)
    # Draw the complete label column first to reproduce native PDF text order.
    for index,label in enumerate(labels): pdf.drawString(280,750-index*16,label+':')
    for index,value in enumerate(values):
        if value: pdf.drawString(400,750-index*16,value)
    if conflicting:
        for index,(label,value) in enumerate(conflicting): pdf.drawString(280,590-index*16,label+': '+value)
    pdf.save()
    with pdfium.PdfDocument(stream.getvalue()) as document:
        page=document[0]
        try:
            textpage=page.get_textpage()
            try: text=textpage.get_text_range();hints=m.pdf_header_hints(textpage)
            finally: textpage.close()
        finally: page.close()
    return text,hints,m.fields_from_text(text,hints)

text,hints,r=read_header(values)
assert r['fields']['Rechnungsnummer']=='SYNTH-2025-009' and r['fields']['Rechnungsdatum']=='2025-07-23'
assert set(hints)=={'Rechnungsnummer: SYNTH-2025-009','Rechnungsdatum: 23.07.2025'}
assert 'Rechnungsnummer' not in m.fields_from_text(text)['fields']
assert 'Rechnungsdatum' not in m.fields_from_text(text)['fields']

for missing in range(len(labels)):
    changed=values.copy();changed[missing]=''
    # A date-like reference must never shift into the missing invoice date.
    changed[5]='25.07.2025'
    _,hints,r=read_header(changed)
    if missing==0: assert 'Rechnungsnummer' not in r['fields']
    else: assert r['fields']['Rechnungsnummer']=='SYNTH-2025-009'
    if missing==4: assert 'Rechnungsdatum' not in r['fields']
    else: assert r['fields']['Rechnungsdatum']=='2025-07-23'
    assert all('25.07.2025' not in hint for hint in hints)

changed=values.copy();changed[4]='31.02.2025'
assert 'Rechnungsdatum' not in read_header(changed)[2]['fields']
_,_,r=read_header(values,[('Rechnungsnummer','SYNTH-2025-010'),('Rechnungsdatum','24.07.2025')])
assert 'Rechnungsnummer' not in r['fields'] and 'Rechnungsdatum' not in r['fields']
assert any('mehrere Angaben' in warning for warning in r['warnings'])
changed=values.copy();changed[0]='SYNTH-2025-009 12345678'
assert 'Rechnungsnummer' not in read_header(changed)[2]['fields']
print('PASS native PDF geometry: labelled invoice number/date; all six missing-value cases; date-like reference never substituted; invalid dates, conflicting values and non-unique row withheld')

def column_header(number, date, label_x=325):
    stream=io.BytesIO()
    pdf=canvas.Canvas(stream,pagesize=(595,842))
    pdf.setFont('Helvetica',10)
    pdf.drawString(75,750,'Bestelldatum')
    pdf.drawString(195,750,'Kundennummer')
    pdf.drawString(325,750,'Rechnungsnummer')
    pdf.drawString(455,750,'Rechnungsdatum')
    pdf.drawString(75,736,'05.01.2026')
    pdf.drawString(195,736,'123456789')
    if number: pdf.drawString(label_x,736,number)
    if date: pdf.drawString(455,736,date)
    pdf.save()
    with pdfium.PdfDocument(stream.getvalue()) as document:
        page=document[0]
        try:
            tp=page.get_textpage()
            try: return m.fields_from_text(tp.get_text_range(),m.pdf_header_hints(tp))['fields']
            finally: tp.close()
        finally: page.close()

columns=column_header('000012345','09.02.2026')
assert columns['Rechnungsnummer']=='000012345' and columns['Rechnungsdatum']=='2026-02-09'
assert 'Rechnungsnummer' not in column_header('','09.02.2026')
assert 'Rechnungsdatum' not in column_header('INV-345','')
assert 'Rechnungsnummer' not in column_header('INV-345','09.02.2026',270)
assert 'Rechnungsnummer' not in column_header('A12345678901234567890','09.02.2026')
print('PASS column bounds: no order dates, customer numbers, truncated IDs or empty-cell substitution')

def sender_pdf(lines):
    stream=io.BytesIO()
    pdf=canvas.Canvas(stream,pagesize=(595,842))
    pdf.setFont('Helvetica',10)
    for index,line in enumerate(lines):
        pdf.drawString(40,760-16*index,line)
    pdf.save()
    with pdfium.PdfDocument(stream.getvalue()) as document:
        page=document[0]
        try:
            tp=page.get_textpage()
            try: return m.fields_from_text(tp.get_text_range(),m.pdf_header_hints(tp))['fields']
            finally: tp.close()
        finally: page.close()

sender=['Testwerk GmbH','Papierweg 8','12345 Musterstadt']
buyer=['Kunde','Beispielhandel AG, Testweg 1, 12345 Testort','Rechnung Nr. SYN-008']
for header in [[' • '.join(sender)],[', '.join(sender)],sender+['Amtsgericht Musterstadt HRB 12345']]:
    result=sender_pdf(header+buyer)
    assert result.get('Rechnungssteller')==sender[0],result
    assert result['Anschrift Rechnungssteller']=='\n'.join(sender[1:])
assert 'Rechnungssteller' not in sender_pdf(buyer+['Warenverkehr','Testwerk GmbH • Papierweg 8 • 12345 Musterstadt'])
print('PASS PDFium reads three synthetic sender layouts without mistaking buyers or shipping partners for suppliers')


def address_columns(labels, seller_on_right=False, missing=None, conflicting=False, shifted=False, wrap_seller=False, wrap_buyer=False):
    stream=io.BytesIO()
    pdf=canvas.Canvas(stream,pagesize=(595,842))
    pdf.setFont('Helvetica',10)
    issuer=['Testwerk GmbH','Papierweg 8','12345 Musterstadt']
    buyer=['Kulturgruppe e.V.','Vereinsweg 45','54321 Testort']
    if wrap_seller: issuer[:1]=['Testwerk','GmbH & Co. KG']
    if wrap_buyer: buyer[:1]=['Kulturgruppe','e.V.']
    for i,pair in enumerate([labels,*zip_longest(issuer,buyer,fillvalue='')]):
        for j,value in enumerate(pair[::-1] if seller_on_right else pair):
            if not value or (i,j)==missing: continue
            pdf.drawString(40+260*j-(35 if shifted and i==1 and j==1 else 0),760-16*i,value)
    pdf.drawString(40,675 if wrap_seller or wrap_buyer else 690,'kontakt@example.invalid')
    pdf.drawString(40,650,'Rechnungsnummer: SYN-008')
    pdf.drawString(40,630,'Rechnungsbetrag brutto: 71,40 EUR')
    if conflicting: pdf.drawString(40,600,'Lieferant: Andere AG')
    pdf.save()
    with pdfium.PdfDocument(stream.getvalue()) as document:
        page=document[0]
        try:
            tp=page.get_textpage()
            try:
                raw=tp.get_text_range()
                aligned=m.pdf_issuer_text(tp,raw)
                assert raw==tp.get_text_range()
                before=m.fields_from_text(raw)
                after=m.fields_from_text(raw,issuer_text=aligned)
                assert after['fields']['Rechnungsnummer']=='SYN-008'
                assert after['fields']['Rechnungsbetrag brutto']=='71.40'
                assert after['items']==before['items'] and after['bank_accounts']==before['bank_accounts']
                assert 'E-Mail Rechnungssteller' not in after['fields']
                return after
            finally: tp.close()
        finally: page.close()


for labels in [('Verkäufer:','Rechnungsempfänger:'),('Supplier','Bill to'),('Invoice from:','Buyer:'),('Lieferant:','Kunde:')]:
    for right in [True,False]:
        result=address_columns(labels,right)['fields']
        assert result.get('Rechnungssteller')=='Testwerk GmbH',result
        assert result.get('Anschrift Rechnungssteller')=='Papierweg 8\n12345 Musterstadt',result
for row in range(1,4):
    for col in range(2):
        result=address_columns(('Verkäufer:','Rechnungsempfänger:'),missing=(row,col))
        assert 'Rechnungssteller' not in result['fields'],result
assert 'Rechnungssteller' not in address_columns(('Verkäufer:','Rechnungsempfänger:'),shifted=True)['fields']
conflict=address_columns(('Verkäufer:','Rechnungsempfänger:'),conflicting=True)
assert 'Rechnungssteller' not in conflict['fields'] and any('Mehrere Rechnungssteller' in w for w in conflict['warnings'])
print('PASS supplier and buyer columns in both orders, missing cells, clipped names, conflicting suppliers and unchanged totals')

for header in [['Testwerk GmbH Papierweg 8 12345 Testort'],['Testwerk GmbH, Papierweg 8 12345 Testort'],
               ['Testwerk GmbH','Papierweg 8','12345 Testort'],['Verkauft von Testwerk GmbH','Papierweg 8','12345 Testort']]:
    result=sender_pdf(header+buyer)
    assert result.get('Rechnungssteller')=='Testwerk GmbH',result
    assert result.get('Anschrift Rechnungssteller')=='Papierweg 8\n12345 Testort',result
    if len(header)==1:
        assert 'Rechnungssteller' not in sender_pdf(['Lieferadresse:']+header+buyer)
print('PASS native PDF sender fields before separate customer heading, including missing separators')

for head in [['Testwerk','GmbH & Co. KG'],['Testwerk GmbH & Co.','KG'],['Aussteller der Rechnung: Testwerk GmbH','& Co. KG']]:
    result=sender_pdf(head+sender[1:]+buyer)
    assert result.get('Rechnungssteller')=='Testwerk GmbH & Co. KG',result
    assert result['Anschrift Rechnungssteller']=='Papierweg 8\n12345 Musterstadt'
    assert result['Rechnungsnummer']=='SYN-008'
assert 'Rechnungssteller' not in sender_pdf(['Rechnungsempfänger:','Testwerk','GmbH']+sender[1:]+['HRB 12345'])
print('PASS PDFium keeps the original full company name, address and invoice ID when legal forms wrap')

for right in (True,False):
    for wrap_seller,wrap_buyer in [(True,False),(True,True),(False,True)]:
        result=address_columns(('Lieferant:','Kunde:'),right,wrap_seller=wrap_seller,wrap_buyer=wrap_buyer)['fields']
        assert result.get('Rechnungssteller')==('Testwerk GmbH & Co. KG' if wrap_seller else 'Testwerk GmbH'),result
        assert result['Anschrift Rechnungssteller']=='Papierweg 8\n12345 Musterstadt',result
    conflict=address_columns(('Lieferant:','Kunde:'),right,wrap_seller=True,conflicting=True)
    assert 'Rechnungssteller' not in conflict['fields'] and any('Mehrere Rechnungssteller' in w for w in conflict['warnings'])
    for row in range(1,5):
        result=address_columns(('Lieferant:','Kunde:'),right,missing=(row,int(right)),wrap_seller=True)
        assert 'Rechnungssteller' not in result['fields'],result
        result=address_columns(('Supplier','Buyer'),right,missing=(row,int(not right)),wrap_buyer=True)
        assert 'Rechnungssteller' not in result['fields'],result
print('PASS address columns with independently wrapped legal forms on either side and missing seller cells')

def registered_footer(street='Postfach 22 31',town='D-12345 Testort',heading='Sitz der Gesellschaft:',
                      register='Amtsgericht Testort',prefix='',duplicate=False):
    stream=io.BytesIO()
    pdf=canvas.Canvas(stream,pagesize=(595,842))
    pdf.setFont('Helvetica',8)
    pdf.drawString(50,700,'Rechnungsnummer: SYN-030')
    if prefix: pdf.drawString(50,134,prefix)
    for y,left,right in [(120,'Papierwerk GmbH',heading),(110,street,'Testort'),(100,town,register),
                         (90,'Warenverkehr',''),(80,'Packweg 3',''),(70,'98765 Lieferort','')]:
        if left: pdf.drawString(50,y,left)
        if right: pdf.drawString(215,y,right)
        if duplicate and y==120:
            pdf.drawString(50,45,left)
            pdf.drawString(215,45,right)
    pdf.save()
    with pdfium.PdfDocument(stream.getvalue()) as doc:
        page=doc[0]
        tp=page.get_textpage()
        try:
            text=tp.get_text_range()
            address=m.pdf_registered_address(tp,text)
            return m.fields_from_text(text,registered_addresses=[address] if address else [])
        finally: tp.close();page.close()

for street in ['Postfach 22 31','Buchweg 42a']:
    fields=registered_footer(street)['fields']
    assert fields['Rechnungssteller']=='Papierwerk GmbH',fields
    assert fields['Anschrift Rechnungssteller']==street+'\nD-12345 Testort',fields
    assert fields['Rechnungsnummer']=='SYN-030',fields
for invalid in [dict(town=''),dict(street=''),dict(town='Testort'),dict(street='Warenverkehr 3'),
                dict(register=''),dict(duplicate=True),dict(prefix='Lieferadresse:'),dict(prefix='Kunde:'),
                dict(heading='Rechnungsanschrift:'),dict(prefix='Seller: Andere GmbH')]:
    assert 'Anschrift Rechnungssteller' not in registered_footer(**invalid)['fields'],invalid
conflict=registered_footer(prefix='Papierwerk GmbH, Hauptweg 1, 12345 Testort')
assert 'Anschrift Rechnungssteller' not in conflict['fields'] and any('Mehrere Anschriften' in w for w in conflict['warnings'])
print('PASS separate registered issuer, post box and street address, never logistics, buyer or conflicting addresses')
