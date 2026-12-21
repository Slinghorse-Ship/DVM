"""Synthetic round-trip check. Test dependencies: reportlab, PyMuPDF, pillow, zxing-cpp."""
from pathlib import Path
import json
import subprocess
import sys
import pymupdf
from PIL import Image
import zxingcpp

renderer = Path(__file__).resolve().parents[1] / 'tools' / 'render-document.py'


def example_iban():
    bban = '0' * 17 + '1'
    return 'DE%02d%s' % (98 - int(bban + '131400') % 97, bban)


def fixture(general=False):
    paper = dict.fromkeys('header_text sender_name sender_street sender_address2 sender_city footer_left footer_middle footer_right'.split(), '')
    paper.update(header_font='sans', header_size=11, header_color='#123456', text_x=0, text_y=0,
                 header_bold=True, header_italic=False, header_underline=False, show_contact=False, show_delivery=False)
    values = dict(RECHNUNGSNUMMER='RE-2026-123', RECHNUNGSDATUM='01.01.2026', VEREINS_IBAN=' '.join(example_iban()[i:i+4] for i in range(0,22,4)),
                  VEREINS_BIC='COBADEFFXXX', KONTOINHABER='Verein für Bühne & Musik e.V.', ZAHLBETRAG='1.234,56 €' if general else '35,00 €')
    return dict(paper=paper, kind='invoice', draft=False, general_invoice=general, title='Rechnung' if general else 'Beitragsrechnung',
                recipient='Testperson\nMusterstraße 1\n12345 Musterstadt', values=values, payment_reference=values['RECHNUNGSNUMMER'],
                text=dict(intro='Guten Tag,', closing='Vielen Dank.'), gross=values['ZAHLBETRAG'], net='–', tax='–',
                positions=[dict(description='Leistung' if general else 'Familienbeitrag', quantity='1', unit='Jahr', tax='–', gross=values['ZAHLBETRAG'])])


def verify(pdf, expected, single=True):
    with pymupdf.open(stream=pdf, filetype='pdf') as doc:
        if single:
            assert len(doc) == 1
        for dpi in (144, 300):
            found = []
            for page in doc:
                pix = page.get_pixmap(dpi=dpi, colorspace=pymupdf.csGRAY)
                found.extend(code.bytes for code in zxingcpp.read_barcodes(Image.frombytes('L', (pix.width, pix.height), pix.samples)))
            assert found == expected, (dpi, found)
        if expected:
            assert 'Mit der Banking-App' in doc[-1].get_text()


def expected_payload(general=False, bic='COBADEFFXXX'):
    return ('BCD\n002\n1\nSCT\n' + bic + '\nVerein für Bühne & Musik e.V.\n' + example_iban() + '\nEUR' +
            ('1234.56' if general else '35.00') + '\n\n\nRE-2026-123').encode()


def render(data):
    return subprocess.check_output([sys.executable, str(renderer)], input=json.dumps(data).encode())


def preview(group='texts_invoices', template='invoice'):
    data = fixture()
    for key in ('kind', 'draft', 'general_invoice', 'recipient'):
        del data[key]
    data.update(preview_group=group, preview_template=template, payment_reference='VORSCHAU',
                preview_style='message' if template != 'invoice' else 'positions',
                title='Rechnung' if group == 'texts_invoices' else 'Beitragsrechnung', gross='120,00 €')
    data['values'].update(ZAHLBETRAG=data['gross'], RECHNUNGSNUMMER='VORSCHAU')
    data['positions'][0]['gross'] = data['gross']
    data['text']['message'] = 'Guten Tag,'
    return data


if __name__ == '__main__':
    for general in (False, True):
        data = fixture(general)
        verify(render(data), [expected_payload(general)])
        data['values']['VEREINS_BIC'] = ''
        verify(render(data), [expected_payload(general, '')])
        data['positions'] *= 40
        verify(render(data), [expected_payload(general, '')], False)
    for field, value in [('draft', True), ('payment_reference', ''), ('gross', '0,00 €'), ('gross', '-35,00 €'),
                         ('VEREINS_IBAN', 'DE00' + '0'*18), ('KONTOINHABER', 'Text\nZusatz'),
                         ('KONTOINHABER', 'X'*71), ('RECHNUNGSNUMMER', 'andere Nummer')]:
        data = fixture()
        if field == 'gross':
            data['values']['ZAHLBETRAG'] = value
        (data if field in data else data['values'])[field] = value
        verify(render(data), [])
    sample = expected_payload().replace(b'EUR35.00', b'').replace(b'RE-2026-123', b'VORSCHAU')
    for group in ('texts_invoices', 'texts_contributions'):
        for template in ('invoice', 'reminder'):
            pdf = render(preview(group, template))
            verify(pdf, [sample])
            with pymupdf.open(stream=pdf, filetype='pdf') as pages:
                assert 'Bitte nicht überweisen' in pages[-1].get_text()
        verify(render(preview(group, 'debit')), [])
    for change in (dict(draft=True), dict(payment_reference='RE-2026-123'),
                   dict(kind='letter', recipient='Test', date='01.01.2026', text=dict(message='Test'))):
        verify(render({**preview(), **change}), [])
    for field in ('VEREINS_IBAN', 'KONTOINHABER'):
        data = preview()
        data['values'][field] = ''
        verify(render(data), [])
    print('Invoice QR checks passed')
