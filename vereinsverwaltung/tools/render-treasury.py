"""Render the already scoped report, without a network or filesystem source for images."""
import base64
import io
import json
import sys
from pathlib import Path
from xml.sax.saxutils import escape

import reportlab
from reportlab.lib import colors
from reportlab.lib.pagesizes import A4
from reportlab.lib.styles import ParagraphStyle
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.platypus import SimpleDocTemplate, Image, Paragraph, Table, TableStyle, Spacer

fonts = Path(reportlab.__file__).parent / "fonts"
for face, file in (("regular", "Vera.ttf"), ("bold", "VeraBd.ttf")):
    pdfmetrics.registerFont(TTFont(face, str(fonts / file)))

ink = "#16384A"
accent = "#116E65"


def para(text, size=10, strong=False, align=0, color=ink):
    style = ParagraphStyle("cell", fontName="bold" if strong else "regular",
                           fontSize=size, leading=size * 1.4, alignment=align,
                           textColor=colors.HexColor(color))
    return Paragraph(escape(text).replace("\n", "<br/>"), style)


def render(doc):
    output = io.BytesIO()
    year = doc["year"]
    title = f"Kassenbericht {year}"
    label = "Mitgliederfassung" if doc["member"] else "Vereinsoriginal"
    if not doc["approved"]:
        label = "ENTWURF"
    elif doc.get("edition"):
        label += f" · Fassung {doc['edition']}"
    pdf = SimpleDocTemplate(output, pagesize=A4, leftMargin=42, rightMargin=42,
                            topMargin=46, bottomMargin=54, title=title, author=doc["name"])

    def footer(canvas, layout):
        canvas.setFont("regular", 8)
        canvas.setFillColor(colors.HexColor(ink))
        canvas.drawString(48, 28, f"{title}   /   {label}")
        canvas.drawRightString(A4[0] - 48, 28, f"{layout.page}")

    story = []
    if doc.get("logo"):
        logo = Image(io.BytesIO(base64.b64decode(doc["logo"], validate=True)))
        logo._restrictSize(140, 55)
        logo.hAlign = "LEFT"
        story.extend([logo, Spacer(1, 10)])
    story += [para(doc["name"], 13, True, color=accent), para(title, 23, True),
              para(f"01.01.{year} bis 31.12.{year}   /   {label}", 10)]
    for group in doc["tables"]:
        heading = para(group["title"], 13, True, color=accent)
        heading.keepWithNext = True
        heading.spaceBefore = 18
        heading.spaceAfter = 5
        story.append(heading)
        columns = group["columns"]
        if columns:
            widths = [495 - 97 * (len(columns) - 1)] + [97] * (len(columns) - 1)
            rows = []
            for index, row in enumerate([columns] + group["values"]):
                heavy = not index or row[0] in ("Gesamt", "Überschuss / Fehlbetrag")
                rows.append([para(cell, 8.5, heavy, 2 if col else 0, "#FFFFFF" if not index else ink)
                             for col, cell in enumerate(row)])
            story.append(Table(rows, colWidths=widths, repeatRows=1, style=TableStyle([
                ("BACKGROUND", (0, 0), (-1, 0), colors.HexColor(ink)),
                ("ROWBACKGROUNDS", (0, 1), (-1, -1), [colors.HexColor("#EFF6F5"), colors.white]),
                ("VALIGN", (0, 0), (-1, -1), "TOP"),
                ("TOPPADDING", (0, 0), (-1, -1), 6),
                ("BOTTOMPADDING", (0, 0), (-1, -1), 6),
            ])))
        for note in group["notes"]:
            paragraph = para(note, 9)
            paragraph.spaceBefore = 4
            story.append(paragraph)
    pdf.build(story, onFirstPage=footer, onLaterPages=footer)
    return output.getvalue()


if __name__ == "__main__":
    sys.stdout.buffer.write(render(json.load(sys.stdin)["treasury"]))
