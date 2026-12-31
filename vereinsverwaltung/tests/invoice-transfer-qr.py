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


def check_batch_fonts():
    """Each batch PDF must match a fresh process, including all embedded fonts."""
    def frame(raw):
        return len(raw).to_bytes(4, 'big') + raw

    # Freeze only the PDF metadata clock and document ID in these test children.
    command = [sys.executable, '-B', '-c',
               "import sys,runpy; from reportlab import rl_config; rl_config.invariant=1; "
               "sys.argv=sys.argv[1:]; runpy.run_path(sys.argv[0],run_name='__main__')", str(renderer)]
    inputs = []
    for i, name in enumerate(('ÄÖÜ', 'ÄÖÜ', 'ÜÖÄ', 'Éçø', 'ÄÖÜ')):
        data = fixture()
        data['recipient'] = name + ' ' + str(i) + '\\n12345 Teststadt'
        data['paper']['header_text'] = 'Testverein ' + name
        data['paper']['header_italic'] = i == 3
        inputs.append(json.dumps(data).encode())
    single = [subprocess.check_output(command, input=item) for item in inputs]
    batch = subprocess.check_output(command + ['--contributions'], input=b''.join(map(frame, inputs)))
    assert batch == b''.join(map(frame, single))
    assert len(set(single)) == len(inputs)


def check_batch_compression():
    """Only identical font bytes can reuse the previous Flate result."""
    import runpy
    from reportlab.pdfbase import pdfdoc, pdfmetrics

    module = runpy.run_path(str(renderer))
    face = pdfmetrics.getFont('KH').face
    add = module['batch_font_compression'](face.addSubsetObjects)
    original = pdfdoc.PDFZCompress.encode

    def file_stream(order, compression=1):
        document = pdfdoc.PDFDocument(compression=compression)
        ref = add(document, 'Sample', [0, *order])
        descriptor = document.idToObject[ref.name]
        return document.idToObject[descriptor.dict['FontFile2'].name]

    assert not file_stream([65, 66], 0).filters
    for letters in ([65, 66], [65, 66], [66, 65], [65, 66]):
        stream = file_stream(letters)
        encoder, = stream.filters
        assert encoder is not pdfdoc.PDFZCompress
        assert encoder.encode(stream.content) == original(stream.content)
    info = encoder.encode.cache_info()
    assert (info.hits, info.misses, info.maxsize) == (1, 3, 1)
    assert pdfdoc.PDFZCompress.encode == original


def check_vector_paths():
    """Compare the actual PDF commands with one ReportLab rectangle per run."""
    import io
    import re
    import runpy
    from reportlab.pdfgen.canvas import Canvas
    code = runpy.run_path(str(renderer))['TransferCode']
    for length in (1, 42, 90, 137, 209, 331):
        symbol = code(b'A' * length)
        canvas = Canvas(io.BytesIO())
        symbol.drawOn(canvas, 0, 0)
        path = canvas.beginPath()
        size = len(symbol.rows)
        step = symbol.width / (size + 8)
        for row, modules in enumerate(symbol.rows):
            for run in re.finditer('1+', ''.join('1' if bit else '0' for bit in modules)):
                path.rect((4 + run.start()) * step, (size + 3 - row) * step,
                          (run.end() - run.start()) * step, step)
        assert path.getCode() in canvas.getCurrentPageContent().splitlines()


if __name__ == '__main__':
    check_batch_fonts()
    check_batch_compression()
    check_vector_paths()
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
