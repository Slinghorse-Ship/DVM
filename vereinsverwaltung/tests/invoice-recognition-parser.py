"""Pure parsing checks; this is not a substitute for native OCR fixture tests."""
import importlib.util
from pathlib import Path
spec=importlib.util.spec_from_file_location('recognition',Path(__file__).resolve().parents[1]/'tools'/'recognize-invoice.py');m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
r=m.fields_from_text('Rechnung\nGesamtbetrag: 119,00 EUR\nGesamtbetrag: 129,00 EUR\nRechnungsdatum: 31.02.2026\nIBAN: DE89370400440532013001')
assert 'Rechnungsbetrag brutto' not in r['fields'];assert 'Rechnungsdatum' not in r['fields'];assert 'IBAN' not in r['fields']
r=m.fields_from_text('Gutschrift\nGesamtbetrag: 119,00 EUR');assert r['fields']['Belegart']=='Gutschrift'
r=m.fields_from_text('Lieferant: Fiktive GmbH\nTeststrasse 12\n26180 Fiktivstadt\nRechnung\n1 Podest 3 Stk 299,00 897,00\n2 Podest 1 Stk 399,00 399,00\nGesamtbetrag: 1296,00 EUR')
assert len(r['items'])==2 and r['items'][0]['quantity']=='3';assert r['items'][0]['net_amount']=='' and r['items'][0]['ambiguous'] is True;assert r['fields']['Anschrift Rechnungssteller']=='Teststrasse 12\n26180 Fiktivstadt'
print('PASS parser: ambiguous totals, invalid date, invalid IBAN withheld; credit note; two uncertain items; address boundary')

# Entirely fictional re-typesetting of common PDF reading-order patterns.
text="""Bankverbindungen:
Example Bank AG Teststadt BIC: COBADEFFXXX
BUEHNENBEDARF TEST GmbH · Musterweg 22 · 12345 Beispielstadt · Tel.: 00000
Empfänger Beispielverein
Rechnung-Nr. TEST-2026-77
Rechnungsdatum: 07.09.2026
RECHNUNG
Pos. Beschreibung Menge Einheit Einzelpreis BruttoBetrag (Brutto)
3 Satz 35,90 107,70
TEST Fussset vier Füsse
1 ART0001 Testmarke
Zolltarifnummer: 00000000
3 Stück 299,00 897,00
TEST Bühnenpodest
2 ART0002 Testmarke
4 Stück 7,70 30,80
TEST Verbinder
3 ART0003 Testmarke
Summe 10 Total EUR inkl. MwSt. 1.035,50
MwSt. Netto-Betrag MwSt.-Betrag
19 % 870,17 165,33
Bitte geben Sie unsere Rechnungsnr. an: TEST-2026-77
"""
r=m.fields_from_text(text)
assert r['fields']['Rechnungsnummer']=='TEST-2026-77'
assert r['fields']['Rechnungssteller']=='BUEHNENBEDARF TEST GmbH'
assert r['fields']['Anschrift Rechnungssteller']=='Musterweg 22\n12345 Beispielstadt'
assert r['fields']['Rechnungsbetrag brutto']=='1035.50' and r['fields']['Rechnungsbetrag netto']=='870.17' and r['fields']['Umsatzsteuerbetrag']=='165.33'
assert len(r['items'])==3 and r['items'][0]['quantity']=='3' and r['items'][1]['gross_amount']=='897.00' and r['items'][1]['tax_rate']=='19'
assert r['items'][0]['uncertain'] is True
r=m.fields_from_text("""TESTSHOP · Musterweg 1 · 12345 Beispielstadt
Rechnung Nr.: TEST-88 07.09.2026
1 ART0001 Testware 1 (19 %) 45,01 € 45,01 €
2 Versandkosten
Versand (Shipment): Germany
Grundpreis: 6,90 €
1 (19 %) 6,90 € 6,90 €
Gesamt-Brutto 51,90 €
Gesamt ohne MwSt. 43,62 €
19% MWSt. (2026) (auf 43,62 €) 8,28 €""")
assert r['fields']['Umsatzsteuerbetrag']=='8.28' and r['fields']['Rechnungsbetrag netto']=='43.62'
assert len(r['items'])==2 and r['items'][1]['name']=='Versandkosten'
assert any('Positionssumme weicht' in warning for warning in r['warnings'])
print('PASS synthetic PDF blocks: supplier not bank/recipient; gross/net/VAT; item quantities/unit prices; shipment continuation; rounding mismatch retained')

r=m.fields_from_text('Rechnungsdatum: 04.04.2022\nFälligkeit: 14.04.22');assert r['fields']['Fälligkeit']=='2022-04-14'

# Fictional scan layout: no company suffix, OCR uses spaced hyphens in sender line.
scan='''Musterhandel
TESTVERSAND - Beispielweg 14 - 12345 Musterstadt
Rechnungsempfänger:
Fiktiver Käufer GmbH
Kundenweg 88
54321 Käuferstadt
Rechnung Nr.: SYN-42 07.09.2026
1 Testartikel 1 Stk 45,01 45,01
2 Versand 1 Stk 6,90 6,90
Gesamt-Brutto 51,90 EUR
Gesamt ohne MwSt. 43,62 EUR
19% MWSt. (auf 43,62 EUR) 8,28 EUR
TESTVERSAND - Inhaber Beispielperson - Beispielweg 14 - 12345 Musterstadt
'''
r=m.fields_from_text(scan)
assert r['fields']['Rechnungssteller']=='TESTVERSAND'
assert r['fields']['Anschrift Rechnungssteller']=='Beispielweg 14\n12345 Musterstadt'
assert r['fields']['Umsatzsteuerbetrag']=='8.28' and len(r['items'])==2
for marker in ['Rechnungsempfänger:', 'Lieferadresse:', 'Bill to:', 'Ship to:']:
    r=m.fields_from_text(marker+'\nKAUFENDER BETRIEB GmbH - Kundenweg 88 - 54321 Käuferstadt\nRechnung SYN-42')
    assert 'Rechnungssteller' not in r['fields'] and 'Anschrift Rechnungssteller' not in r['fields']
r=m.fields_from_text('Lieferant: Fiktiver Verkäufer\nLieferadresse:\nKundenweg 88\n54321 Käuferstadt')
assert r['fields']['Rechnungssteller']=='Fiktiver Verkäufer' and 'Anschrift Rechnungssteller' not in r['fields']
r=m.fields_from_text('Lieferant: Firma A\nLieferant: Firma B\nFirma C - Musterweg 4 - 12345 Musterstadt')
assert 'Rechnungssteller' not in r['fields']
r=m.fields_from_text('Firma A - Musterweg 4 - 12345 Musterstadt\nFirma B - Testweg 5 - 23456 Teststadt')
assert 'Rechnungssteller' not in r['fields']
r=m.fields_from_text('Unbeschrifteter Käufer GmbH\nKundenweg 88\n54321 Käuferstadt\nRechnung SYN-42')
assert 'Rechnungssteller' not in r['fields']
r=m.fields_from_text('TEST-VERSAND – Beispiel-Weg 14 – 12345 Musterstadt\nRechnung SYN-42')
assert r['fields']['Rechnungssteller']=='TEST-VERSAND'
print('PASS sender scan: hyphen letterhead; buyer/shipping blocks excluded; conflicting senders withheld; no legal-suffix guessing')

def fictional_iban(account):
    digits='12345678'+str(account).zfill(10)
    return 'DE'+str(98-int(digits+'131400')%97).zfill(2)+digits

bank_rows=[]
for index in range(1,6):
    iban=fictional_iban(index)
    bank_rows.append(f'Musterbank {chr(64+index)} BLZ 12345678 Konto {index} BIC (SWIFT): TESTDEFF00{index} IBAN: {iban}')
contact_text='''FIKTIVER SHOP - Musterweg 12 - 12345 Teststadt
Telefon: +49 (0)30 123456 - 0 · Fax: - 99 · E-Mail: rechnung@example.invalid
Rechnungsempfänger:
Kaufender Verein
E-Mail: kunde@example.invalid · Telefon: 030 999999
Rechnung SYN-90
Rechnungsdatum: 07.09.2026
Gesamtbetrag: 119,00 EUR
Bankverbindungen:
'''+ '\n'.join(bank_rows)
r=m.fields_from_text(contact_text)
assert r['fields']['E-Mail Rechnungssteller']=='rechnung@example.invalid'
assert r['fields']['Telefon Rechnungssteller']=='+49 (0)30 123456 - 0'
assert len(r['bank_accounts'])==5 and 'IBAN' not in r['fields'] and 'BIC' not in r['fields']
for index,bank in enumerate(r['bank_accounts'],1):
    assert bank=={'iban':fictional_iban(index),'bic':f'TESTDEFF00{index}','bank_name':f'Musterbank {chr(64+index)}'}
r=m.fields_from_text(contact_text+'\n'+bank_rows[0])
assert len(r['bank_accounts'])==5
r=m.fields_from_text('Lieferadresse:\nIBAN: '+fictional_iban(9)+'\nBIC: TESTDEFF999')
assert r['bank_accounts']==[] and 'IBAN' not in r['fields']
r=m.fields_from_text('IBAN: '+fictional_iban(1)+'0')
assert r['bank_accounts']==[]
r=m.fields_from_text('IBAN: '+fictional_iban(1)+' BIC: TESTDEFF001\nIBAN: '+fictional_iban(1)+' BIC: TESTDEFF002')
assert len(r['bank_accounts'])==1 and r['bank_accounts'][0]['bic']=='' and 'BIC' not in r['fields']
r=m.fields_from_text('IBAN: '+fictional_iban(1)+' / IBAN: '+fictional_iban(2)+' BIC: TESTDEFF001')
assert len(r['bank_accounts'])==2 and all(not bank['bic'] for bank in r['bank_accounts'])
r=m.fields_from_text('SHOP - Musterweg 12 - 12345 Teststadt\nE-Mail: a@example.invalid · E-Mail: b@example.invalid')
assert 'E-Mail Rechnungssteller' not in r['fields']
print('PASS supplier contact and five bank candidates: recipient excluded, deduplicated, checksum validated, ambiguous BIC/email withheld')

# Fictional packages: only the parent carries a price. Child counts describe
# its contents and must never become additional charged invoice rows.
package='''TESTLICHT GmbH · Testweg 4 · 12345 Musterstadt
Rechnungsdatum: 10.06.2021
Pos. Beschreibung Menge Einheit Einzelpreis BruttoBetrag (Brutto)
1 Stück 59,00 59,00
Test-Steuergerät
1 SYNTH001 Beispielmarke
1 Stück 120,00 120,00
Test-Lichtpaket
2.0 PACK001
2 Stück
Test-Scheinwerfer
2.1 SYNTH002
2 Stück
Test-Kabel 5m
2.2 SYNTH003 Beispielmarke
1 Stück 40,00 40,00
Test-Zusatz
3.0 PACK002
3 Stück
Test-Zubehör
3.1 SYNTH004
Summe 8 Total EUR inkl. MwSt. 219,00
MwSt. Netto-Betrag MwSt.-Betrag
19 % 184,03 34,97
Zahlungsbedingung: Klarna
'''
r=m.fields_from_text(package.replace('\n','\r\n'))
assert len(r['items'])==3 and [i['gross_amount'] for i in r['items']]==['59.00','120.00','40.00']
assert [c['quantity'] for c in r['items'][1]['components']]==['2','2']
assert [c['name'] for c in r['items'][2]['components']]==['Test-Zubehör']
assert all('gross_amount' not in c and 'unit_price' not in c for c in r['items'][1]['components'])
assert '2× Test-Kabel 5m' in r['items'][1]['name'] and 'ohne Einzelpreis' in r['items'][1]['original_line']
assert not any('Positionssumme weicht' in w or 'Keine eindeutig' in w for w in r['warnings'])
assert r['fields']['Zahlungsart']=='Klarna' and any('bestätigt keine Zahlung' in w for w in r['warnings'])
for suffix in ['\nIBAN: '+fictional_iban(42), '\n'+'\n'.join('IBAN: '+fictional_iban(i) for i in range(1,6))]:
    r=m.fields_from_text(package+suffix)
    assert r['bank_accounts'] and 'IBAN' not in r['fields']
r=m.fields_from_text(package+'\nZahlungsart: Banküberweisung')
assert 'Zahlungsart' not in r['fields'] and any('Mehrere Zahlungsarten' in w for w in r['warnings'])
r=m.fields_from_text('Zahlungsart:\nIBAN: '+fictional_iban(42))
assert 'Zahlungsart' not in r['fields']
r=m.fields_from_text(package.replace('2 Stück\nTest-Kabel 5m','2 Stück 5,00 10,00\nTest-Kabel 5m').replace('219,00','229,00'))
assert len(r['items'])==4 and len(r['items'][1]['components'])==1
print('PASS package parser: dotted parent without brand, separate packages, unpriced contents preserved without double billing; labelled payment never confirms payment or selects a footer account')

single='''Lieferadresse: Testkäufer | Kundenweg 88 | 54321 Käuferstadt
TESTDRUCK GmbH | Musterweg 7 | 12345 Beispielstadt
Rechnung Nr.: SYNTH-2025-009
Rechnungsdatum: 23.07.2025
Artikel: Test-Display inklusive Druck (PVC\ufffefrei) und Versand 42.00 €
Stück: 1 x 1 Stück
Format: 800 x 1800 mm
Sorte: Test-Banner mit Aufdruck
Seiten: 1 -seitig
Farbigkeit: 4/0 -farbig
Rechnungsbetrag netto: 42.00 €
zzgl. 19% MwSt.: 7.98 €
Rechnungsbetrag brutto: 49.98 €
Bezahlung durch: PayPal
Bezahlt: 49.98 €
Restbetrag: 0.00 €
TESTDRUCK GmbH
Musterweg 7
12345 Beispielstadt
Tel.: +49 (0) 123 / 456789
E-Mail: info@testdruck.example
'''
r=m.fields_from_text(single.replace('\n','\r\n'))
assert r['fields']['Rechnungssteller']=='TESTDRUCK GmbH' and r['fields']['E-Mail Rechnungssteller']=='info@testdruck.example'
assert r['fields']['Telefon Rechnungssteller']=='+49 (0) 123 / 456789'
assert r['fields']['Rechnungsbetrag brutto']=='49.98' and r['fields']['Rechnungsbetrag netto']=='42.00' and r['fields']['Umsatzsteuerbetrag']=='7.98'
assert r['fields']['Zahlungsart']=='PayPal' and 'bezahlt' not in r['fields']
assert len(r['items'])==1 and r['items'][0]['quantity']=='1' and r['items'][0]['unit_price']=='42.00'
assert r['items'][0]['price_basis']=='net' and r['items'][0]['gross_amount']=='49.98' and r['items'][0]['ambiguous'] is False
assert 'PVC-frei' in r['items'][0]['name'] and 'Format: 800 x 1800 mm' in r['items'][0]['original_line']
assert not any('Positionssumme weicht' in w for w in r['warnings'])
for broken in [single.replace('7.98','7.97'),single.replace('49.98','49.99'),single+'\nzzgl. 7% MwSt.: 0.00 €',single.replace('42.00 €\nStück','41.00 €\nStück')]:
    r=m.fields_from_text(broken)
    assert len(r['items'])==1 and r['items'][0]['ambiguous'] is True and r['items'][0]['gross_amount']==''
r=m.fields_from_text(single.replace('1 x 1 Stück','2 x 3 Stück'))
assert r['items'][0]['quantity']=='6' and r['items'][0]['unit_price']==''
for broken in [single.replace('1 x 1 Stück','0 x 1 Stück'), single+'\nArtikel: Zweite Testware 9.00 €\nStück: 1 Stück',single+'\nRechnungsbetrag brutto: 39.98 €']:
    r=m.fields_from_text(broken)
    assert not r['items'] or r['items'][0]['ambiguous'] is True
r=m.fields_from_text('Bestelldatum: 19.07.2025\nReferenz: 25.07.2025')
assert 'Rechnungsdatum' not in r['fields']
r=m.fields_from_text('TESTDRUCK GmbH | Musterweg 7 | 12345 Beispielstadt\nGeschäftsführer: Testperson\nE-Mail: privat@example.invalid')
assert 'E-Mail Rechnungssteller' not in r['fields']
print('PASS labelled article: exact net/VAT/gross reconciliation, included shipment, quantity factors, no averaged prices, contradictory totals withheld; sender boundary and payment state preserved')

# Fictional layouts. The remaining balance can be zero even on a priced invoice.
tickets="""Musterbühne e.V. · Spielweg 2 · DE 12345 Spielstadt
Rechnung
Rechnungsnummer: TEST-802
Rechnungsdatum: 14.06.25
Fälligkeitsdatum: 23.06.25
Leistungsdatum: 22.06.25
Bezeichnung USt. % Einheit Nettopreis Gesamt EUR
Eintritt Gruppe 7 2 Stck. 10,00 20,00
Begleitprogramm 7 1 Stck. 5,00 5,00
Nettosumme 25,00
7% Umsatzsteuer von 25,00 1,75
Rechnungssumme brutto 26,75
Zu zahlender Betrag EUR 0,00
Zahlung per Kreditkarte (Beispiel) Transaktions-ID: SYN-012
"""
r=m.fields_from_text(tickets)
assert r['fields']['Rechnungssteller']=='Musterbühne e.V.'
assert r['fields']['Anschrift Rechnungssteller']=='Spielweg 2\nDE 12345 Spielstadt'
assert r['fields']['Rechnungsdatum']=='2025-06-14' and r['fields']['Fälligkeit']=='2025-06-23'
assert r['fields']['Rechnungsbetrag brutto']=='26.75' and r['fields']['Umsatzsteuerbetrag']=='1.75'
assert r['fields']['Zahlungsart']=='Kreditkarte' and any('Offener Betrag' in x for x in r['warnings'])
assert [i['gross_amount'] for i in r['items']]==['21.40','5.35']
assert all(i['price_basis']=='net' and not i['ambiguous'] for i in r['items'])
for broken in [tickets.replace('1,75','1,76'),tickets.replace('26,75','26,76'),tickets.replace('20,00','19,99')]:
    assert all(i['ambiguous'] and not i['gross_amount'] for i in m.fields_from_text(broken)['items'])
assert 'Rechnungsdatum' not in m.fields_from_text('Bestelldatum: 12.02.24\nDatum: 10.02.24')['fields']
assert 'Rechnungsdatum' not in m.fields_from_text(tickets.replace('14.06.25','31.02.25'))['fields']
assert 'Fälligkeit' not in m.fields_from_text(tickets.replace('23.06.25','20.10.45'))['fields']
print('PASS net unit prices, explicit short dates, checked tax basis, separate zero balance and payment method')

# Columns can precede their headings in the extracted text. The second seller
# is a shipping partner, not the issuer. A discount keeps its original sign.
shop="""2 Artikel 1234 Testfarbe 19,00 % 11,90 23,80
1 Aktionsrabatt Sommer 19,00 % 2,38 -2,38
| | Gesamtsumme | MwSt-Satz | Absolut MwSt | Gesamtsumme |
|________|exkl. MwSt. EUR (Netto) | ______ | | inkl. MwSt EUR (Brutto) |
|________| 18,00 | 19,00 %______ | 3,42 | 21,42 |
|________ Gesamtsumme | 18,00 | ______ | 3,42 | 21,42 |
Beispielhandel GmbH Sitz der Gesellschaft: Firmendaten
Amtsgericht Musterstadt HRB 123456
Warenverkehr
Logistik Beispiel GmbH
Zahlungsweise: PayPal
Menge Artikel-Nr. Titel MwSt Einzelpr. Gesamtpreis
(Brutto) (Brutto)
Lieferadresse:
Testkäufer GmbH
Rechnung"""
r=m.fields_from_text(shop)
assert r['fields']['Rechnungssteller']=='Beispielhandel GmbH'
assert r['fields']['Zahlungsart']=='PayPal' and r['fields']['Rechnungsbetrag brutto']=='21.42'
assert r['fields']['Rechnungsbetrag netto']=='18.00' and r['fields']['Umsatzsteuerbetrag']=='3.42'
assert [x['gross_amount'] for x in r['items']]==['23.80','-2.38']
assert r['items'][1]['ambiguous'] and all(i['tax_rate']=='19' for i in r['items'])
assert any('Gutschein' in w for w in r['warnings'])
assert 'Rechnungsbetrag brutto' not in m.fields_from_text(shop.replace('21,42','22,42'))['fields']
assert 'Rechnungssteller' not in m.fields_from_text(shop.replace('Amtsgericht Musterstadt HRB 123456',''))['fields']
assert 'Rechnungssteller' not in m.fields_from_text('Weitere Firma AG Registergericht: Amtsgericht Stadt\n'+shop)['fields']
assert 'Rechnungssteller' not in m.fields_from_text('Lieferadresse:\nKäufer GmbH Sitz der Gesellschaft: Beispiel\nHRB 987654')['fields']
foreign=m.fields_from_text('Invoice # SAMPLE-57\nInvoice date: 2026-03-09\nSeller: Sample Ltd\nPayment method: Credit card\nGrand total 42.00 GBP')
assert foreign['fields']['Rechnungssteller']=='Sample Ltd' and foreign['fields']['Rechnungsnummer']=='SAMPLE-57'
assert foreign['fields']['Währung']=='GBP' and foreign['fields']['Rechnungsbetrag brutto']=='42.00'
print('PASS company register footer, excluded shipping company, signed voucher, VAT table reconciliation and English issuer')
scan='Rechnung\nRechnungsnum m er: TEST -351\nRechnungssum m e brutto 23,80 EUR\n19% Um satzsteuervon 20,00 3,80 EUR\nLieferant: Fiktiv GmbH'
r=m.fields_from_text(m.ocr_labels(scan))
assert r['fields']['Rechnungsnummer']=='TEST-351' and r['fields']['Rechnungsbetrag brutto']=='23.80'
assert r['fields']['Umsatzsteuerbetrag']=='3.80' and r['fields']['Rechnungssteller']=='Fiktiv GmbH'
assert 'Rechnungsbetrag brutto' not in m.fields_from_text(m.ocr_labels('Rechnungssum m e brutto 2X,80 EUR'))['fields']
assert m.ocr_labels('IBAN DE00 1234 5678\nBetrag 5,0 0')=='IBAN DE00 1234 5678\nBetrag 5,0 0'
print('PASS split OCR labels, unchanged ambiguous money and bank digits')

for header in ('Rechnungsaussteller:', 'Verkauft von:', 'Leistungserbringer:', 'Rechnungsabsender', 'Verkäufer:', 'Verkauf durch: ', 'Supplier', 'Sold by:', 'Invoice from:'):
    for join in (['\n', ' '] if ':' in header else ['\n']):
        r=m.fields_from_text(header+join+'Testwerk GmbH\nTestweg 18\n12345 Teststadt\nRechnung an: Kunde AG\nKundenweg 4\n12345 Kunde')
        assert r['fields']['Rechnungssteller']=='Testwerk GmbH'
        assert r['fields']['Anschrift Rechnungssteller']=='Testweg 18\n12345 Teststadt'
assert m.fields_from_text('Lieferant\nTestwerk\nTestweg 18\n12345 Teststadt')['fields']['Rechnungssteller']=='Testwerk'
for buyer in ('Rechnung an: Käufer GmbH','Bill to: Customer Ltd.','Rechnungsadresse Käufer GmbH','IBAN DE00','Rechnung','Rechnungsnummer: 1234','Lieferadresse: Empfänger AG','Kundennummer: 42'):
    assert 'Rechnungssteller' not in m.fields_from_text('Supplier\n'+buyer+'\nKundenweg 4\n12345 Kunde')['fields']
assert 'Rechnungssteller' not in m.fields_from_text('Sold by: Testwerk GmbH\nRechnungssteller: Anderes Werk AG')['fields']
r=m.fields_from_text('Seller: Testwerk GmbH\nTestweg 1\n12345 Teststadt\nLieferant: Testwerk GmbH\nAndere Str. 7\n34567 Testort')
assert r['fields']['Rechnungssteller']=='Testwerk GmbH' and 'Anschrift Rechnungssteller' not in r['fields']
print('PASS labelled German and English sellers across lines, buyer boundaries and conflicting sellers or addresses')

for damage in ('19% Umsatzsteuer von 50,00 950 EUR','19% Umsatzsteuer auf 50,00','19% VAT on 50.00 9 50 EUR','19% Umsatzsteuer von 50,00 3,50 EUR'):
    r=m.fields_from_text(m.ocr_labels(damage))
    assert 'Umsatzsteuerbetrag' not in r['fields'] and any('Berechnungsgrundlage' in w for w in r['warnings'])
assert m.fields_from_text('19% Umsatzsteuer von 50,00 9,50 EUR')['fields']['Umsatzsteuerbetrag']=='9.50'
assert m.fields_from_text('USt. 19% 9,50 EUR')['fields']['Umsatzsteuerbetrag']=='9.50'
print('PASS tax basis never proposed as VAT when tax is missing, damaged or inconsistent')
for label in ['Rechnungsaussteller: ','Lieferant:\n','Sold by: ']:
    r=m.fields_from_text(label+'Test-Werk GmbH · Testweg 18 · 12345 Teststadt\nRechnung an: Kunde AG')
    assert r['fields']['Rechnungssteller']=='Test-Werk GmbH' and r['fields']['Anschrift Rechnungssteller']=='Testweg 18\n12345 Teststadt'
for heading in ['Rechnungsanschrift','Rechnungsempfänger','Lieferanschrift','Billing address','Sold to','Invoice to','Shipping address']:
    assert 'Rechnungssteller' not in m.fields_from_text(heading+'\nKäufer GmbH · Kundenweg 18 · 12345 Teststadt')['fields']
print('PASS labelled single-line letterhead and standalone German and English buyer headings')

# Distinguish a registered sender block from the customer, logistics and banking sections.
company='Beispiel, Druck & Papier GmbH & Co. KG'
address='Papierweg 45a\nD-12345 Testort'
block=company+'\n'+address
for mark in [' • ',' ∙ ',' * ',', ']:
    fields=m.fields_from_text(mark.join(block.splitlines()))['fields']
    assert fields['Rechnungssteller']==company and fields['Anschrift Rechnungssteller']==address
for register in ['Amtsgericht Testort HRA 001122','HRB 1000','USt-IdNr.: DE123456789']:
    text=block+'\n'+register
    fields=m.fields_from_text(text)['fields']
    assert fields['Rechnungssteller']==company and fields['Anschrift Rechnungssteller']==address
    for heading in ['Kunde','Customer','Warenverkehr','Versandpartner','Auftraggeber:','Lieferanschrift','Rechnung an']:
        for style in [text,block.replace('\n',' • '),block.replace('\n',', ')]:
            assert 'Rechnungssteller' not in m.fields_from_text(heading+'\n'+style)['fields']
for extra in ['','\nRechnungsdatum: 01.01.2026','\nUSt-IdNr.: DE123','\nKunden-USt-IdNr.: DE123456789','\nKunde\nHRB 12345']:
    assert 'Rechnungssteller' not in m.fields_from_text(block+extra)['fields']
assert 'Rechnungssteller' not in m.fields_from_text('Muster Bank AG • Bankweg 1 • 12345 Testort')['fields']
assert 'Rechnungssteller' not in m.fields_from_text('Artikel AG, 2 x 4, 12345 Testort')['fields']
assert 'Rechnungssteller' not in m.fields_from_text(block+'\nHRB 12345\nAndere GmbH, Musterweg 2, 12345 Ort')['fields']
print('PASS registered multiline and bullet/comma letterheads, company punctuation, buyer, logistics, bank and conflicting evidence')

# Missing separators must not turn a delivery address or an item into the seller.
compact='Testwerk GmbH Papierweg 8 12345 Testort'
recipient='\nRechnung an:\nMusterverein e.V.\nBeispielweg 5\n34567 Ort\nRechnung Nr. T-001'
for header in [compact,compact.replace('GmbH ','GmbH, '),compact.replace('GmbH ','GmbH & Co. KG '),
               'Testwerk GmbH\nPapierweg 8\n12345 Testort','Verkauft von Testwerk GmbH\nPapierweg 8\n12345 Testort',
               'Rechnung von: Testwerk GmbH\nPapierweg 8\n12345 Testort','Invoice from: '+compact]:
    fields=m.fields_from_text(header+recipient)['fields']
    assert fields['Rechnungssteller']==('Testwerk GmbH & Co. KG' if 'Co. KG' in header else 'Testwerk GmbH'),fields
    assert fields['Anschrift Rechnungssteller']=='Papierweg 8\n12345 Testort',fields
    assert fields['Rechnungsnummer']=='T-001'
for header in [compact,compact.replace('GmbH ','GmbH\n').replace(' 12345','\n12345')]:
    for label in ['Lieferanschrift','Versandpartner','Käufer','Kunde','Rechnung an','Buyer','Bill to','Auftraggeber:']:
        assert 'Rechnungssteller' not in m.fields_from_text(label+'\n'+header+recipient)['fields'],label
    assert 'Rechnungssteller' not in m.fields_from_text(header+'\nLieferadresse:')['fields']
    assert 'Rechnungssteller' not in m.fields_from_text(header)['fields']
for header in ['Testwerk GmbH 12345 Ort','Testwerk Papierweg 8 12345 Ort','Testwerk GmbH Papierweg 8',
               'Muster Bank AG Papierweg 8 12345 Ort','Testwerk GmbH Papierweg 8 12345 Ort info@example.invalid']:
    assert 'Rechnungssteller' not in m.fields_from_text(header+recipient)['fields'],header
assert 'Rechnungssteller' not in m.fields_from_text(compact+recipient+'\nAndere GmbH, Seestr. 1, 12345 Ort')['fields']
for boundary in ['Geschäftsführer:', 'Kundennummer:', 'Bankverbindungen:', 'Bestellnummer:']:
    proposal=m.fields_from_text('Lieferant: Testwerk GmbH\nTestwerk GmbH\n'+boundary+'\nprivat@example.invalid')
    assert 'E-Mail Rechnungssteller' not in proposal['fields']
proposal=m.fields_from_text('Lieferant: Testwerk GmbH\n'+'Testwerk GmbH\nArtikel\n'*1000+'kontakt@example.invalid')
assert proposal['fields']['E-Mail Rechnungssteller']=='kontakt@example.invalid'
print('PASS compact and multiline seller headers, buyer boundaries, incomplete addresses and repeated seller contacts')

# A legal form may wrap independently of the company name. It cannot identify a supplier alone.
address='Theaterweg 7\n34567 Beispielstadt'
for name, suffix, register in [
    ('Bühnenwerk', 'GmbH & Co. KG', 'HRA 12345'),
    ('Bühnenwerk GmbH & Co.', 'KG', 'Amtsgericht Test HRA 12345'),
    ('Bühnenwerk GmbH', '& Co. KG', 'USt-ID-Nr.: DE123456789'),
    ('Bühnenwerk', 'gUG (haftungsbeschränkt)', 'USt-ID: DE123456789'),
    ('Bühnenwerk', 'eG', 'GnR 12345'),
    ('Bühnenwerk', 'e.Kfr.', 'HRA 12345'),
]:
    block=name+'\n'+suffix+'\n'+address
    for head in [block+'\n'+register,'Rechnungsleger: '+block,'Invoice issuer\n'+block,block+recipient.rsplit('\n',1)[0]]:
        fields=m.fields_from_text(head+'\nRechnungsnummer: T-1234\nGesamtbetrag: 125,50 EUR')['fields']
        assert fields.get('Rechnungssteller')==name+' '+suffix,(head,fields)
        assert fields['Anschrift Rechnungssteller']==address
        assert fields['Rechnungsbetrag brutto']=='125.50' and fields['Rechnungsnummer']=='T-1234'
    for label in ['Rechnungsempfänger:','Spedition','Lieferanschrift','Kunde','Shipping address','Versandpartner']:
        assert 'Rechnungssteller' not in m.fields_from_text(label+'\n'+block+'\n'+register)['fields']
    for label in ['', 'Lieferant:\n','Rechnung:\n']:
        assert 'Rechnungssteller' not in m.fields_from_text(label+suffix+'\n'+address+'\n'+register)['fields']
for name in ['Beispielbank','Sparkasse Testort']:
    assert 'Rechnungssteller' not in m.fields_from_text(name+'\neG\n'+address+'\nGnR 12345')['fields']
assert 'Rechnungssteller' not in m.fields_from_text('Muster\nGmbH\n'+address)['fields']
conflict='Erstes Werk\nGmbH\n'+address+'\nHRB 1111\nZweites Werk\nGmbH\n'+address+'\nHRB 2222'
assert 'Rechnungssteller' not in m.fields_from_text(conflict)['fields']
print('PASS wrapped legal forms, cooperative and VAT registrations, no naked suffixes, ambiguous senders or buyer/bank substitution')

# Supplier documents from trades, online vendors and services.
for label,ref,total in [
    ('Aussteller','RG-Nr.','Rechnungssumme'),
    ('Rechnungsteller','Re.-Nr.','Endbetrag'),
    ('Dienstleister','Rechnungs-Nr.','Gesamtsumme'),
    ('Verkauft durch','Faktura-Nr.','Summe brutto'),
    ('Vendor','Invoice No.','Invoice total'),
    ('Billed by','Invoice #','Total including VAT'),
    ('Bill from','Invoice ID','Total'),
]:
    data=m.fields_from_text(f'Rechnung\n{label}: Testbedarf GmbH\nPapierweg 7\n12345 Testort\n{ref}: 0007-26\n{total}: EUR 1.234,56')['fields']
    assert data.get('Rechnungssteller')=='Testbedarf GmbH' and data.get('Anschrift Rechnungssteller')=='Papierweg 7\n12345 Testort', (label,data)
    assert data.get('Rechnungsnummer')=='0007-26' and data.get('Rechnungsbetrag brutto')=='1234.56',(ref,total,data)
for label in ['Rechnungsnummer:', 'Rechnungs-Nr.', 'Rg. Nr.:', 'Invoice number:']:
    data=m.fields_from_text(f'Rechnung\n{label}\nINV-0005/26\nRechnungsdatum: 03.01.2026\nEndbetrag 119,00 €')['fields']
    assert data.get('Rechnungsnummer')=='INV-0005/26',data
for text in ['Rechnungsnummer\nKundennummer 4711','Rechnungsnummer Datum\n000123 12.02.2026','Bestellnummer: 98765','Rechnungsnummer:\n01.01.2026','RG-Nr. 01\nRe-Nr. 02']:
    assert 'Rechnungsnummer' not in m.fields_from_text(text)['fields'],text
for total in ['Gesamtbetrag netto: 200,00 €','Summe netto 10,00 €','Total excl. VAT 10.00 EUR','Total discount 8.00 EUR','Zwischensumme 12,00 €','Endbetrag -1,00 EUR','Gesamtsumme 12,00 EUR 14,00 EUR','Subtotal 10.00 EUR']:
    assert 'Rechnungsbetrag brutto' not in m.fields_from_text('Rechnung\n'+total)['fields'],total
assert 'Rechnungsbetrag brutto' not in m.fields_from_text('Rechnung\nGesamtbetrag: 9,00 €\nEndbetrag 8,00 €')['fields']
assert m.fields_from_text('Invoice\nInvoice total EUR 1,234.56')['fields'].get('Rechnungsbetrag brutto')=='1234.56'
print('PASS varied seller headings, invoice identifiers and totals, excluding subtotals, discounts, foreign IDs and conflicting values')

for label in ['Rechnungsdatum: 3. März 2026','Invoice date: 3 March 2026','Invoice date: March 3, 2026']:
    fields=m.fields_from_text(label+'\nDue date: Apr 12, 2026')['fields']
    assert fields.get('Rechnungsdatum')=='2026-03-03' and fields.get('Fälligkeit')=='2026-04-12',fields
for invalid in ['Invoice date: 03/04/2026','Rechnungsdatum: 31. Februar 2026','Invoice date: 1 March 2026\nInvoice date: 2026-03-04']:
    assert 'Rechnungsdatum' not in m.fields_from_text(invalid)['fields']
for invalid in ['Dienstleister: Paketversand','Vendor: Support','Aussteller: Versand']:
    assert 'Rechnungssteller' not in m.fields_from_text(invalid)['fields']
print('PASS German and English month names, no ambiguous slash dates or unsubstantiated service labels')

for line in ['Gesamtbetrag 100,00 EUR netto','Rechnungsbetrag (netto) 100,00 EUR','Gesamtbetrag ohne Umsatzsteuer 100,00 EUR']:
    fields=m.fields_from_text('Rechnung\n'+line)['fields']
    assert fields.get('Rechnungsbetrag netto')=='100.00' and 'Rechnungsbetrag brutto' not in fields
for line in ['Gesamtbetrag 100,00 EUR abzüglich Rabatt','Gesamtbetrag vor Rabatt 100,00 EUR']:
    assert 'Rechnungsbetrag brutto' not in m.fields_from_text('Rechnung\n'+line)['fields']
assert m.fields_from_text('Invoice\nGrand total EUR 1,234.56')['fields'].get('Rechnungsbetrag brutto')=='1234.56'
print('PASS trailing and parenthesized net labels and pending discounts cannot be used as gross amounts')

for line in ['MwSt. 19 % 19,00 EUR','19 % Umsatzsteuer 19,00 EUR','VAT 19% 19.00 EUR']:
    fields=m.fields_from_text('Rechnung\n'+line+'\nGesamtbetrag 119,00 EUR')['fields']
    assert fields['Umsatzsteuersatz']=='19' and fields['Umsatzsteuerbetrag']=='19.00',fields
mixed=m.fields_from_text('Rechnung\nMwSt. 7 % 7,00 EUR\nMwSt. 19 % 19,00 EUR\nGesamtbetrag 226,00 EUR')['fields']
assert set(mixed['Umsatzsteuersatz'].split(' / '))=={'7','19'}
print('PASS VAT labels on either side of the percentage preserve mixed rates')

scan=m.fields_from_text('Rechnung\nMwSt7% 7,00 EUR\nMwSt.19% 19,00 EUR\nEndbetrag 226 00 EUR')['fields']
assert set(scan['Umsatzsteuersatz'].split(' / '))=={'7','19'} and 'Umsatzsteuerbetrag' not in scan
assert 'Rechnungsbetrag brutto' not in scan
assert 'Umsatzsteuersatz' not in m.fields_from_text('MwSt19,00 EUR')['fields']
assert m.fields_from_text('MwSt. 5,5 % 5,50 EUR')['fields']['Umsatzsteuersatz']=='5,5'
print('PASS compressed OCR labels preserve percentages without guessing missing decimal separators')
