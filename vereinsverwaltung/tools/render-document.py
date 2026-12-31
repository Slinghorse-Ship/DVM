"""A4 draft preview; JSON on stdin, PDF on stdout. No network or user-provided paths."""
import base64
import io
import json
import re
import sys
from pathlib import Path
from xml.sax.saxutils import escape
import reportlab
from reportlab.lib import colors
from reportlab.lib.enums import TA_RIGHT
from reportlab.lib.pagesizes import A4
from reportlab.lib.styles import ParagraphStyle
from reportlab.lib.units import mm
from reportlab.lib.utils import ImageReader
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.platypus import Flowable, BaseDocTemplate, Frame, PageTemplate, Paragraph, Spacer, Table, TableStyle, KeepTogether

def batch_font_program(make_subset):
    """Keep one immutable font program per face in this 64-invoice worker."""
    from functools import lru_cache

    @lru_cache(maxsize=1)
    def program(order):
        return make_subset(list(order))

    # The exact codepoint order determines glyph numbers. ReportLab can
    # mutate its list, so never retain the list or reuse any PDF objects.
    return lambda subset: program(tuple(subset))


def batch_font_compression(add_subset):
    """Reuse only the last identical TrueType program's Flate bytes per face."""
    from copy import copy
    from functools import lru_cache
    from reportlab.pdfbase import pdfdoc

    flate = copy(pdfdoc.PDFZCompress)
    flate.encode = lru_cache(maxsize=1)(flate.encode)

    def add(doc, fontname, subset):
        descriptor = add_subset(doc, fontname, subset)
        # Follow this fresh descriptor's FontFile2 reference only. Leave
        # unknown layouts, uncompressed streams and other filters alone.
        objects = getattr(doc, 'idToObject', {})
        info = objects.get(getattr(descriptor, 'name', None))
        if isinstance(info, pdfdoc.PDFDictionary):
            ref = info.dict.get('FontFile2')
            stream = objects.get(getattr(ref, 'name', None))
            if (isinstance(stream, pdfdoc.PDFStream) and type(stream.content) is bytes
                    and stream.filters == [pdfdoc.PDFZCompress]):
                stream.filters = [flate]
        return descriptor

    return add


FONTS = Path(reportlab.__file__).parent / 'fonts'
for name, file in [('KH', 'Vera.ttf'), ('KH-Bold', 'VeraBd.ttf'), ('KH-Italic', 'VeraIt.ttf'), ('KH-BoldItalic', 'VeraBI.ttf')]:
    font = TTFont(name, str(FONTS / file))
    if __name__ == '__main__' and sys.argv[1:] == ['--contributions']:
        font.face.makeSubset = batch_font_program(font.face.makeSubset)
        font.face.addSubsetObjects = batch_font_compression(font.face.addSubsetObjects)
    pdfmetrics.registerFont(font)
pdfmetrics.registerFontFamily('KH', normal='KH', bold='KH-Bold', italic='KH-Italic', boldItalic='KH-BoldItalic')

def markup(text):
    text = escape(str(text))
    text = re.sub(r'\*\*([^*\n]+)\*\*', r'<b>\1</b>', text)
    text = re.sub(r'__([^_\n]+)__', r'<u>\1</u>', text)
    text = re.sub(r'(?<!\*)\*([^*\n]+)\*(?!\*)', r'<i>\1</i>', text)
    return text.replace('\n', '<br/>')

def literal(text):
    return escape(str(text)).replace('\n', '<br/>')

def transfer_preview(data):
    # Settings samples only. Ordinary drafts and letters never enable transfers.
    return ('kind' not in data and 'draft' not in data
            and data.get('preview_group') in ('texts_invoices', 'texts_contributions')
            and data.get('preview_template') in ('invoice', 'reminder')
            and data.get('payment_reference') == 'VORSCHAU')


def sepa_transfer(data):
    """EPC069-12, v002, UTF-8. Never shorten a field or change the payment."""
    preview = transfer_preview(data)
    if not preview and (data.get('kind') != 'invoice' or data.get('draft', True) or not data.get('payment_reference')):
        return None
    values = data['values']
    reference = data['payment_reference']
    holder = (values.get('KONTOINHABER') or '').strip()
    iban = (values.get('VEREINS_IBAN') or '').replace(' ', '').upper()
    bic = (values.get('VEREINS_BIC') or '').strip().upper()
    if not (1 <= len(holder) <= 70 and 1 <= len(reference) <= 140):
        return None
    if re.search(r'[\x00-\x1f\x7f-\x9f\u2028\u2029]', holder + reference):
        return None
    if not re.fullmatch(r'[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}', iban):
        return None
    digits = ''.join(str(int(c, 36)) for c in iban[4:] + iban[:4])
    if int(digits) % 97 != 1 or (iban.startswith('DE') and not re.fullmatch(r'DE[0-9]{20}', iban)):
        return None
    if not re.fullmatch(r'[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?', bic) or bic[4:6] != iban[:2]:
        bic = ''
    if not bic and iban[:2] not in 'AT BE BG HR CY CZ DK EE FI FR DE GR HU IS IE IT LV LI LT LU MT NL NO PL PT RO SK SI ES SE'.split():
        return None
    # Both invoice builders use the same German money formatter. No floats.
    gross = data.get('gross', '')
    if gross != values.get('ZAHLBETRAG') or not re.fullmatch(r'[0-9]{1,3}(\.[0-9]{3}){0,2},[0-9]{2} €', gross):
        return None
    amount = gross[:-2].replace('.', '').replace(',', '.')
    if amount == '0.00' or values.get('RECHNUNGSNUMMER') != reference:
        return None
    # Leave the optional amount empty so a scan never pre-fills the sample sum.
    payment = '' if preview else 'EUR' + amount
    payload = '\n'.join(['BCD', '002', '1', 'SCT', bic, holder, iban, payment, '', '', reference]).encode('utf-8')
    return (payload, holder, iban) if len(payload) <= 331 else None


class TransferCode(Flowable):
    """Print vector modules with a four-module clear border."""
    def __init__(self, payload):
        super().__init__()
        from reportlab.graphics.barcode import qrencoder
        qr = qrencoder.QRCode(None, qrencoder.QRErrorCorrectLevel.M)
        qr.addData(qrencoder.QR8bitByte(payload))
        qr.make()
        self.rows = qr.modules
        self.width = self.height = 34 * mm

    def draw(self):
        canvas = self.canv
        size = len(self.rows)
        step = self.width / (size + 8)
        canvas.saveState()
        canvas.setFillColor(colors.white)
        canvas.rect(0, 0, self.width, self.height, stroke=0, fill=1)
        canvas.setFillColor(colors.black)
        # Each rectangle uses the same small grid. Format its coordinates once
        # per symbol with ReportLab's own formatter. Only grid indices enter
        # the path, never invoice text or payment data.
        from reportlab.lib.rl_accel import fp_str
        from reportlab.pdfgen.pathobject import PDFPathObject
        grid = [fp_str(i * step) for i in range(size + 4)]
        commands = ['n']
        for row, modules in enumerate(self.rows):
            y = grid[size + 3 - row]
            for run in re.finditer('1+', ''.join('1' if bit else '0' for bit in modules)):
                x = grid[4 + run.start()]
                width = grid[run.end() - run.start()]
                commands.append(f'{x} {y} {width} {grid[1]} re')
        canvas.drawPath(PDFPathObject(code=commands), fill=1, stroke=0)
        canvas.restoreState()


def transfer_box(transfer, data, body):
    payload, holder, iban = transfer
    preview = transfer_preview(data)
    line = ParagraphStyle('transfer', parent=body, fontSize=8.5, leading=12, spaceAfter=2)
    details = [
        Paragraph('<b>Mit der Banking-App überweisen</b>', line),
        Paragraph('Empfänger: ' + literal(holder), line),
        Paragraph('IBAN: ' + ' '.join(iban[i:i+4] for i in range(0, len(iban), 4)), line),
        Paragraph('Vorschau ohne Zahlbetrag im QR-Code' if preview else 'Betrag: <b>' + literal(data['gross']) + '</b>', line),
        Paragraph('Verwendungszweck bei Überweisung: ' + literal(data['payment_reference']), line),
        Paragraph('<b>Muster · Bitte nicht überweisen.</b>' if preview else 'QR-Code scannen, Angaben prüfen und in der App freigeben.', line),
    ]
    box = Table([[details, TransferCode(payload)]], colWidths=[132*mm, 38*mm], hAlign='LEFT')
    box.setStyle(TableStyle([('VALIGN', (0,0), (-1,-1), 'MIDDLE'),
                             ('BACKGROUND', (0,0), (-1,-1), colors.HexColor('#f2f6fa')),
                             ('LEFTPADDING', (0,0), (0,0), 3*mm)]))
    return box


def render(data):
    paper, values, texts = data['paper'], data['values'], data['text']
    # PDF/A requires embedded fonts, including the optional serif letterhead.
    serif = 'Times'
    if data.get('general_invoice') and paper['header_font'] == 'serif':
        font_root = Path(__file__).resolve().parent.parent / 'resources' / 'fonts' / 'liberation-serif'
        for name, suffix in [('KH-Serif', 'Regular'), ('KH-Serif-Bold', 'Bold'), ('KH-Serif-Italic', 'Italic'), ('KH-Serif-BoldItalic', 'BoldItalic')]:
            pdfmetrics.registerFont(TTFont(name, str(font_root / ('LiberationSerif-' + suffix + '.ttf'))))
        pdfmetrics.registerFontFamily('KH-Serif', normal='KH-Serif', bold='KH-Serif-Bold', italic='KH-Serif-Italic', boldItalic='KH-Serif-BoldItalic')
        serif = 'KH-Serif'
    out = io.BytesIO()
    letter = data.get('kind') == 'letter'
    invoice = data.get('kind') == 'invoice'
    draft = not letter and (not invoice or data.get('draft', True))
    body = ParagraphStyle('body', fontName='KH', fontSize=9, leading=13, textColor=colors.HexColor('#1b2738'), spaceAfter=8)
    small = ParagraphStyle('small', parent=body, fontSize=7, leading=9, spaceAfter=0)
    footer = ParagraphStyle('footer', parent=small, fontSize=6.5, leading=8.5)
    assets = {k: ImageReader(io.BytesIO(base64.b64decode(v['base64'], validate=True))) for k, v in (data.get('assets') or {}).items()}

    def bounded_paragraph(canvas, text, x, top, width, height, style, formatted=True):
        p = Paragraph(markup(text) if formatted else literal(text), style)
        w, h = p.wrap(width, height)
        if h > height:
            raise ValueError('Text exceeds reserved letterhead area')
        p.drawOn(canvas, x, top - h)

    # Addresses are business data, not template markup. Keep their type size and
    # move the body below the complete address rather than clipping long names.
    sender = ' · '.join(paper[k] for k in ['sender_name','sender_street','sender_address2','sender_city'] if paper[k])
    recipient = data['recipient'] if letter or invoice else 'Alex Muster\nMusterweg 1\n00000 Musterort'
    sender_paragraph = Paragraph(literal(sender), small)
    _, sender_height = sender_paragraph.wrap(170*mm, A4[1])
    recipient_top = min(231*mm, 244*mm - sender_height - 3*mm)
    recipient_paragraph = Paragraph(literal(recipient), body)
    _, recipient_height = recipient_paragraph.wrap(85*mm, A4[1])
    body_top = min(200*mm, recipient_top - recipient_height - 8*mm)
    if body_top - 46*mm < 40*mm:
        raise ValueError('Address exceeds usable letterhead area')

    def page(canvas, doc):
        canvas.saveState()
        canvas.setTitle(data['title'] if letter or invoice else 'DVM – Dokumentvorschau')
        canvas.setAuthor(str(values.get('VEREINSNAME') or 'DVM – DeinVereinsManager'))
        canvas.setFillColor(colors.HexColor('#edf0f3'))
        canvas.translate(110 * mm, 135 * mm)
        canvas.rotate(35)
        canvas.setFont('KH-Bold', 49)
        if draft: canvas.drawCentredString(0, 0, 'ENTWURF')
        canvas.restoreState()
        canvas.saveState()
        if 'logo' in assets:
            image = assets['logo']; iw, ih = image.getSize()
            width = min(paper['logo_width'], 170 - paper['logo_x']) * mm
            height = min(width * ih / iw, (35 - paper['logo_y']) * mm)
            width = min(width, height * iw / ih)
            canvas.drawImage(image, (20 + paper['logo_x']) * mm, (282 - paper['logo_y']) * mm - height, width, height, mask='auto')
        font = (serif + '-BoldItalic' if paper['header_bold'] and paper['header_italic'] else serif + '-Bold' if paper['header_bold'] else serif + '-Italic' if paper['header_italic'] else ('Times-Roman' if serif == 'Times' else serif)) if paper['header_font'] == 'serif' else ('KH-BoldItalic' if paper['header_bold'] and paper['header_italic'] else 'KH-Bold' if paper['header_bold'] else 'KH-Italic' if paper['header_italic'] else 'KH')
        hs = ParagraphStyle('header', parent=body, fontName=font, fontSize=paper['header_size'], leading=paper['header_size'] * 1.15, textColor=colors.HexColor(paper['header_color']))
        header = escape(paper['header_text']).replace('\n','<br/>')
        if paper['header_underline']: header = '<u>' + header + '</u>'
        hp = Paragraph(header, hs); w, h = hp.wrap((170-paper['text_x'])*mm, (35-paper['text_y'])*mm)
        if h > (35-paper['text_y'])*mm: raise ValueError('Header text does not fit')
        hp.drawOn(canvas, (20+paper['text_x'])*mm, (282-paper['text_y'])*mm-h)
        sender_paragraph.drawOn(canvas, 20*mm, 244*mm - sender_height)
        recipient_paragraph.drawOn(canvas, 20*mm, recipient_top - recipient_height)
        meta = ['Datum: ' + data['date']] if letter else ['Rechnungs-Nr.: ' + values['RECHNUNGSNUMMER']]
        if not letter and paper['show_contact']: meta.append('Mitgl./Kontakt-Nr.: ' + values['MITGLIEDSNUMMER'])
        if not letter: meta.append('Rechnungsdatum: ' + values['RECHNUNGSDATUM'])
        if not letter and paper['show_delivery']: meta.append('Lieferdatum: ' + values['LIEFERDATUM'])
        bounded_paragraph(canvas, '\n'.join(meta), 126*mm, 231*mm, 64*mm, 28*mm, small, formatted=False)
        canvas.setStrokeColor(colors.HexColor('#d9dfe7')); canvas.line(20*mm, 39*mm, 190*mm, 39*mm)
        for i, key in enumerate(['footer_left','footer_middle','footer_right']):
            bounded_paragraph(canvas, paper[key], (20+i*58)*mm, 36*mm, 54*mm, 25*mm, footer)
        canvas.setFont('KH', 6); canvas.setFillColor(colors.HexColor('#687589'))
        if invoice and draft: canvas.drawString(20*mm, 7*mm, 'Entwurf · fehlende Angaben vor Ausgabe ergänzen')
        elif not letter and not invoice: canvas.drawString(20*mm, 7*mm, 'Vorschau mit Musterempfänger · keine versendete Rechnung oder Zuwendungsbestätigung')
        canvas.drawRightString(190*mm, 7*mm, f'Seite {doc.page}')
        canvas.restoreState()

    doc = BaseDocTemplate(out, pagesize=A4, title=data['title'] if letter or invoice else 'DVM – Dokumentvorschau', pageCompression=1)
    frame = Frame(20*mm, 46*mm, 170*mm, body_top - 46*mm, leftPadding=0, rightPadding=0, topPadding=0, bottomPadding=0)
    doc.addPageTemplates(PageTemplate(id='letter', frames=frame, onPage=page))
    transfer = sepa_transfer(data)
    heading = ParagraphStyle('heading', parent=body, fontName='KH-Bold', fontSize=17, leading=22, spaceAfter=18)
    story = [Paragraph(escape(data['title']), heading)]
    if letter or data.get('preview_style') == 'message' or data['title'] == 'Spendenbegleitschreiben':
        story.extend(Paragraph(markup(part), body) for part in texts['message'].split('\n\n'))
    else:
        if texts['intro']: story.append(Paragraph(markup(texts['intro']), body))
        rows = [[Paragraph(x, small) for x in ['Bezeichnung','Menge','Einheit','MwSt.','Gesamt']]]
        rows += [[Paragraph(literal(r[k]), body if k=='description' else small) for k in ['description','quantity','unit','tax','gross']] for r in data['positions']]
        table = Table(rows, colWidths=[93*mm,14*mm,20*mm,15*mm,28*mm], repeatRows=1, hAlign='LEFT')
        table.setStyle(TableStyle([('BACKGROUND',(0,0),(-1,0),colors.HexColor('#eff3f7')),('VALIGN',(0,0),(-1,-1),'TOP'),('TOPPADDING',(0,0),(-1,-1),8),('BOTTOMPADDING',(0,0),(-1,-1),8),('LINEBELOW',(0,0),(-1,0),.5,colors.HexColor('#ced6df'))]))
        story += [table,Spacer(1,(4 if transfer else 10)*mm)]
        total_rows = [['Jahresmitgliedsbeitrag',data['gross']],['Gesamtbetrag',data['gross']]] if invoice and not data.get('general_invoice') else [['Nettobetrag',data['net']],['Umsatzsteuer',data['tax']],['Gesamtbetrag',data['gross']]]
        totals = Table(total_rows, colWidths=[140*mm,30*mm])
        totals.setStyle(TableStyle([('FONTNAME',(0,0),(-1,-1),'KH'),('FONTSIZE',(0,0),(-1,-1),9),('ALIGN',(0,0),(-1,-1),'RIGHT'),('FONTNAME',(0,-1),(-1,-1),'KH-Bold'),('LINEABOVE',(0,-1),(-1,-1),.5,colors.HexColor('#ced6df')),('TOPPADDING',(0,0),(-1,-1),6),('BOTTOMPADDING',(0,0),(-1,-1),6)]))
        story += [KeepTogether([totals]), Spacer(1,(4 if transfer else 9)*mm)]
        if texts['closing']: story.append(Paragraph(markup(texts['closing']), body))
    if transfer:
        story.append(transfer_box(transfer, data, body))
    elif data.get('payment_reference'):
        story.append(Spacer(1,4*mm))
        story.append(Paragraph('Verwendungszweck bei Überweisung: ' + escape(data['payment_reference']), body))
        if transfer_preview(data):
            story.append(Paragraph('Für den QR-Code müssen Kontoinhaber und gültige IBAN hinterlegt und für dich sichtbar sein.', body))
    # The signature is stored separately for a future approved certificate workflow; never placed on a draft automatically.
    doc.build(story)
    return out.getvalue()

def contributions(source, destination):
    """Bounded, sequential frames. Exit on any error so replies cannot shift."""
    for _ in range(64):
        header = source.read(4)
        if not header:
            return
        size = int.from_bytes(header, 'big')
        if len(header) != 4 or not 0 < size <= 6500000:
            raise ValueError('Invalid invoice size')
        raw = source.read(size)
        if len(raw) != size:
            raise ValueError('Incomplete invoice')
        data = json.loads(raw)
        if data.get('kind') != 'invoice' or 'preview_group' in data or data.get('general_invoice'):
            raise ValueError('Expected contribution invoice')
        output = render(data)
        if len(output) > 15000000:
            raise ValueError('Invoice limit exceeded')
        destination.write(len(output).to_bytes(4, 'big'))
        destination.write(output)
        destination.flush()


if __name__ == '__main__' and sys.argv[1:] == ['--contributions']:
    contributions(sys.stdin.buffer, sys.stdout.buffer)
elif __name__ == '__main__':
    raw = sys.stdin.buffer.read(6500001)
    if len(raw) > 6500000: raise ValueError('Input limit exceeded')
    data = json.loads(raw)
    output = render(data)
    if data.get('preview_group') == 'texts_donations':
        from protect_donation import protect
        output = protect(output)
    sys.stdout.buffer.write(output)
