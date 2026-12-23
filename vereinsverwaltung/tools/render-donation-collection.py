"""Reproduce the applicable BMF Anlage 14 wording and its itemized appendix.

Only the authorized issuance service may embed a verified in-memory signature.
No URLs, HTML or file paths from input are opened.
"""
import base64
import hashlib
import io
import json
import re
import sys
from pathlib import Path
from xml.sax.saxutils import escape
import reportlab
from reportlab.lib import colors
from reportlab.lib.pagesizes import A4
from reportlab.lib.styles import ParagraphStyle
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.platypus import SimpleDocTemplate, Paragraph, Spacer, Table, TableStyle, PageBreak, Image, KeepTogether

for name, filename in [('Collection', 'Vera.ttf'), ('CollectionBold', 'VeraBd.ttf')]:
    pdfmetrics.registerFont(TTFont(name, str(Path(reportlab.__file__).parent / 'fonts' / filename)))
STYLE = ParagraphStyle('body', fontName='Collection', fontSize=9, leading=12, spaceAfter=8)
TITLE = ParagraphStyle('title', parent=STYLE, fontName='CollectionBold', fontSize=14, leading=18, spaceAfter=12)
SMALL = ParagraphStyle('small', parent=STYLE, fontSize=8, leading=10)

def text(value, limit=2000):
    if not isinstance(value, str) or len(value) > limit or any(ord(c) < 32 and c != '\n' for c in value):
        raise ValueError('Invalid bounded text')
    return escape(value).replace('\n', '<br/>')

def money(cents):
    if type(cents) is not int or not 0 < cents <= 9999999999:
        raise ValueError('Invalid amount')
    return f'{cents // 100:,}'.replace(',', '.') + f',{cents % 100:02d}'

def date(value):
    if not re.fullmatch(r'\d{4}-\d{2}-\d{2}', value):
        raise ValueError('Invalid date')
    return value[8:] + '.' + value[5:7] + '.' + value[:4]

def render_overview(data):
    """Information only. No official form, claim, signature or new receipt number."""
    c = data['collection']
    labels = {'money': 'Geldspenden', 'goods': 'Sachspenden', 'waiver': 'Aufwandsverzichte', 'dues': 'Abziehbare Mitgliedsbeiträge'}
    totals = dict.fromkeys(labels, 0)
    rows = c['rows']
    year = c['year']
    if not re.fullmatch(r'20\d\d', year) or not rows or c['as_of'][:4] != year:
        raise ValueError('Invalid donation year')
    bold = ParagraphStyle('bold', parent=STYLE, fontName='CollectionBold', spaceAfter=0)
    cell = ParagraphStyle('cell', parent=STYLE, spaceAfter=0)
    right = ParagraphStyle('right', parent=cell, alignment=2)
    header = ParagraphStyle('header', parent=bold, textColor=colors.white)
    table = [[Paragraph(s, header) for s in ('Datum', 'Art', 'Beleg-Nr.', 'Bestätigungs-Nr.', 'Wert in EUR')]]
    for r in rows:
        if r['day'][:4] != year or r['day'] > c['as_of']:
            raise ValueError('Invalid donation date')
        kind = r['kind']
        receipt = r.get('receipt') or '–'
        label = {'money':'Geldspende', 'goods':'Sachspende', 'waiver':'Aufwandsverzicht', 'dues':'Mitgliedsbeitrag'}[kind]
        if kind == 'dues':
            if r.get('family'):
                label = 'Familienbeitrag'
            if r.get('period'):
                label += ' ' + text(str(r['period']), 4)
        table.append([Paragraph(date(r['day']), cell), Paragraph(label, cell),
                      Paragraph(text(r.get('voucher') or '–', 80), cell),
                      Paragraph(text(receipt, 80), cell), Paragraph(money(r['amount']), right)])
        totals[kind] += r['amount']
    if sum(totals.values()) != c['total']:
        raise ValueError('Donation total mismatch')
    body = Table(table, colWidths=[70, 114, 77, 158, 79], repeatRows=1, hAlign='LEFT')
    body.setStyle(TableStyle([
        ('BACKGROUND',(0,0),(-1,0),colors.HexColor('#154B49')),
        ('ROWBACKGROUNDS',(0,1),(-1,-1),[colors.HexColor('#EFF5F4'),colors.white]),
        ('VALIGN',(0,0),(-1,-1),'MIDDLE'), ('TOPPADDING',(0,0),(-1,-1),9),
        ('BOTTOMPADDING',(0,0),(-1,-1),9)]))
    story = [Paragraph(text(c['club']), bold), Spacer(1,20),
             Paragraph('Spenden und abziehbare Beiträge ' + year, ParagraphStyle('h',parent=TITLE,fontSize=19,leading=24)),
             Paragraph(text(c['donor']), TITLE),
             Paragraph('01.01.' + year + ' bis ' + date(c['as_of']), STYLE), Spacer(1,8),
             body, Spacer(1,18)]
    end = [Paragraph(labels[k] + ' · ' + money(v) + ' EUR', STYLE) for k,v in totals.items() if v]
    end += [Paragraph('Gesamtwert · ' + money(c['total']) + ' EUR', TITLE),
            Paragraph('Es zählt der Zahlungseingang im Kalenderjahr. Ein abziehbarer Familienbeitrag wird einmal bei der zahlenden Person berücksichtigt.', STYLE),
            Paragraph('Diese Übersicht dient der persönlichen Kontrolle. Sie ist keine Zuwendungsbestätigung für das Finanzamt. Die Beleg-Nr. gehört zur Buchung. Die Bestätigungs-Nr. erscheint erst, wenn eine eigene Zuwendungsbestätigung vorliegt.', STYLE)]
    story.append(KeepTogether(end))
    out = io.BytesIO()
    def footer(canvas, doc):
        canvas.setFont('Collection',8)
        canvas.drawString(48,28,'Spendenübersicht ' + year + '    /    Stand ' + date(c['as_of']))
        canvas.drawRightString(547,28,'Seite ' + str(doc.page))
    SimpleDocTemplate(out, pagesize=A4, rightMargin=48,leftMargin=48,topMargin=46,
                      bottomMargin=52,title='Spendenübersicht ' + year, author='Vereinsverwaltung').build(
                          story,onFirstPage=footer,onLaterPages=footer)
    return out.getvalue()

def render(data):
    if data.get('kind') == 'annual_donation_overview':
        return render_overview(data)
    collection = data['collection']; form = collection['form']; rows = collection['rows']
    if not isinstance(rows, list) or not 1 <= len(rows) <= 100:
        raise ValueError('Invalid appendix length')
    issued = bool(data.get('receipt_number'))
    number = data.get('receipt_number', '')
    digital = data.get('signature_mode') == 'board_facsimile'
    if issued and (not re.fullmatch(r'ZB-\d{4}-[A-F0-9]{12}', number) or data.get('signature_mode') not in ('handwritten', 'board_facsimile')):
        raise ValueError('Invalid certificate metadata')
    p = lambda s, style=STYLE: Paragraph(s, style)
    purpose = form.get('purpose', '').strip()
    # Do not repeat the word already present in the official wording.
    funding = text(purpose if re.match(r'^Förderung\b', purpose) else 'Förderung ' + purpose)
    if digital:
        proof = data.get('procedure', {})
        if not issued or proof.get('attested') is not True or not proof.get('signer') or any(r['type'] not in ('Mitgliedsbeitrag', 'Geldzuwendung') or r['waiver'] is not False for r in rows):
            raise ValueError('Missing signing authority')
        raw = base64.b64decode(data['signature_image'], validate=True)
        if len(raw) > 2097152 or hashlib.sha256(raw).hexdigest() != proof.get('sha256'):
            raise ValueError('Signature changed')
        image = Image(io.BytesIO(raw))
        image._restrictSize(154, 38)
        image.hAlign = 'LEFT'
        block = KeepTogether([p('Die maschinelle Erstellung wurde dem Finanzamt am ' + date(proof['notified_on']) + ' angezeigt.', SMALL),
                              image, p(text(form['signature_place_date']) + ' · Vorstand', SMALL)])
    if sum(r['amount_cents'] for r in rows) != collection['amount_cents']:
        raise ValueError('Appendix does not balance')
    story = [p(text(number) if issued else 'ENTWURF - NICHT ZUR VORLAGE BEIM FINANZAMT', SMALL), p('Aussteller (Bezeichnung und Anschrift der steuerbegünstigten Einrichtung)', SMALL), p(text(form['issuer'])), p('Sammelbestätigung über Geldzuwendungen/Mitgliedsbeiträge', TITLE), p('im Sinne des § 10b des Einkommensteuergesetzes an eine der in § 5 Abs. 1 Nr. 9 des Körperschaftsteuergesetzes bezeichneten Körperschaften, Personenvereinigungen oder Vermögensmassen'), p('Name und Anschrift des Zuwendenden:', SMALL), p(text(collection['donor']))]
    words = ['null','eins','zwei','drei','vier','fünf','sechs','sieben','acht','neun']
    amount = collection['amount_cents']; spelled = ' - '.join(words[int(x)] for x in str(amount // 100)) + ' Euro ' + ' - '.join(words[int(x)] for x in f'{amount % 100:02d}') + ' Cent'
    story += [p('Gesamtbetrag der Zuwendung – in Ziffern – ' + money(amount) + ' EUR<br/>– in Buchstaben – X ' + spelled + ' X<br/>Zeitraum der Sammelbestätigung: ' + date(collection['from']) + ' bis ' + date(collection['to']))]
    if not issued and data.get('kind') == 'annual_dues_draft':
        story += [p('Angaben zum maßgeblichen Bescheid und zur Zeichnungsberechtigung werden vor der Ausstellung geprüft.'),
                  p('Für die endgültige Fassung vorgesehen', SMALL),
                  p('Bestätigung der zweckgebundenen Mittelverwendung und Prüfung auf bereits erteilte Bestätigungen. Die Einzelzahlungen stehen in der Anlage.'),
                  Spacer(1, 25), p('Vorstand · Unterschrift ausstehend', SMALL),
                  Spacer(1, 16), p('ENTWURF · Keine gültige Zuwendungsbestätigung', TITLE),
                  p('Bitte nicht bei der Steuererklärung einreichen. Nach Freigabe steht die endgültige Fassung im persönlichen Konto bereit.'),
                  PageBreak(), p('Anlage zur Sammelbestätigung', TITLE), p(text(collection['donor']) + '<br/>Zahlungsjahr ' + date(collection['from'])[-4:])]
    elif form['notice_type'] in ('exemption', 'corporate'):
        story += [p('Wir sind wegen ' + funding + ' nach dem Freistellungsbescheid bzw. nach der Anlage zum Körperschaftsteuerbescheid des Finanzamtes ' + text(form['tax_office']) + ', StNr. ' + text(form['tax_number']) + ', vom ' + text(form['notice_date']) + ' für den letzten Veranlagungszeitraum ' + text(form['assessment_period']) + ' nach § 5 Abs. 1 Nr. 9 des Körperschaftsteuergesetzes von der Körperschaftsteuer und nach § 3 Nr. 6 des Gewerbesteuergesetzes von der Gewerbesteuer befreit.')]
    elif form['notice_type'] == 'assessment':
        story += [p('Die Einhaltung der satzungsmäßigen Voraussetzungen nach den §§ 51, 59, 60 und 61 AO wurde vom Finanzamt ' + text(form['tax_office']) + ', StNr. ' + text(form['tax_number']) + ', mit Bescheid vom ' + text(form['notice_date']) + ' nach § 60a AO gesondert festgestellt. Wir fördern nach unserer Satzung ' + text(form['purpose']) + '.')]
    else:
        raise ValueError('Missing tax authority')
    if issued or data.get('kind') != 'annual_dues_draft':
        story += [p('Es wird bestätigt, dass die Zuwendung nur zur ' + funding + ' verwendet wird.')]
        if collection['non_deductible_memberships']:
            story += [p('Es wird bestätigt, dass es sich nicht um einen Mitgliedsbeitrag handelt, dessen Abzug nach § 10b Abs. 1 des Einkommensteuergesetzes ausgeschlossen ist.')]
        story += [p('Es wird bestätigt, dass über die in der Gesamtsumme enthaltenen Zuwendungen keine weiteren Bestätigungen, weder formelle Zuwendungsbestätigungen noch Beitragsquittungen oder Ähnliches ausgestellt wurden und werden.'), p('Ob es sich um den Verzicht auf Erstattung von Aufwendungen handelt, ist der Anlage zur Sammelbestätigung zu entnehmen.'), Spacer(1, 12), block if digital else p(text(form['signature_place_date']) + '  ______________________________', SMALL), p('(Ort, Datum und Unterschrift des Zuwendungsempfängers)', SMALL), p('Hinweis: Wer vorsätzlich oder grob fahrlässig eine unrichtige Zuwendungsbestätigung erstellt oder veranlasst, dass Zuwendungen nicht zu den in der Zuwendungsbestätigung angegebenen steuerbegünstigten Zwecken verwendet werden, haftet für die entgangene Steuer (§ 10b Abs. 4 EStG, § 9 Abs. 3 KStG, § 9 Nr. 5 GewStG).', SMALL), p('Diese Bestätigung wird nicht als Nachweis für die steuerliche Berücksichtigung der Zuwendung anerkannt, wenn das Datum des Freistellungsbescheides länger als 5 Jahre bzw. das Datum der Feststellung der Einhaltung der satzungsmäßigen Voraussetzungen nach § 60a Abs. 1 AO länger als 3 Jahre seit Ausstellung des Bescheides zurückliegt (§ 63 Abs. 5 AO).', SMALL), PageBreak(), p('Anlage zur Sammelbestätigung', TITLE), p(text(number) + '<br/>' + text(collection['donor']) + '<br/>Zeitraum: ' + date(collection['from']) + ' bis ' + date(collection['to']))]
    grid = [[p('Datum der Zuwendung', SMALL), p('Art der Zuwendung (Geldzuwendung/Mitgliedsbeitrag)', SMALL), p('Verzicht auf die Erstattung von Aufwendungen (ja/nein)', SMALL), p('Betrag EUR', SMALL)]]
    for row in rows:
        if row['type'] not in ('Geldzuwendung', 'Mitgliedsbeitrag') or type(row['waiver']) is not bool:
            raise ValueError('Invalid contribution type')
        grid.append([p(date(row['date']), SMALL), p(text(row['type']) + ('<br/>Beleg ' + text(row['voucher'], 80) if not issued and data.get('kind') == 'annual_dues_draft' and row.get('voucher') else ''), SMALL), p('Ja' if row['waiver'] else 'Nein', SMALL), p(money(row['amount_cents']), SMALL)])
    grid.append([p('Gesamtsumme', SMALL), '', '', p(money(amount), SMALL)])
    table = Table(grid, colWidths=[85, 155, 155, 104], repeatRows=1, hAlign='LEFT')
    table.setStyle(TableStyle([('GRID',(0,0),(-1,-1),0.4,colors.grey),('VALIGN',(0,0),(-1,-1),'TOP'),('BACKGROUND',(0,0),(-1,0),colors.HexColor('#eef2f6')),('LEFTPADDING',(0,0),(-1,-1),7),('RIGHTPADDING',(0,0),(-1,-1),7),('TOPPADDING',(0,0),(-1,-1),7),('BOTTOMPADDING',(0,0),(-1,-1),5)]))
    story.append(table)
    out = io.BytesIO()
    def footer(canvas, doc):
        if not issued:
            canvas.saveState()
            canvas.setFillColor(colors.HexColor('#b22e24'))
            canvas.setFont('CollectionBold', 9)
            canvas.drawRightString(A4[0]-48, A4[1]-24, 'ENTWURF  /  NICHT ZUR VORLAGE BEIM FINANZAMT')
            canvas.translate(290, 420)
            canvas.rotate(32)
            canvas.setFillAlpha(0.13)
            canvas.setFont('CollectionBold', 68)
            canvas.drawCentredString(0, 0, 'ENTWURF')
            canvas.restoreState()
        canvas.setFont('Collection', 8);canvas.drawString(48, 23, (number or 'Entwurf') + ' · Seite ' + str(doc.page))
    SimpleDocTemplate(out, pagesize=A4, rightMargin=48, leftMargin=48, topMargin=34, bottomMargin=40, title='Sammelzuwendungsbestätigung', author='Vereinsverwaltung').build(story,onFirstPage=footer,onLaterPages=footer)
    return out.getvalue()

if __name__ == '__main__':
    raw = sys.stdin.buffer.read(6500001)
    if len(raw) > 6500000: raise ValueError('Input too large')
    from protect_donation import protect
    sys.stdout.buffer.write(protect(render(json.loads(raw.decode('utf-8')))))
