"""Print-ready PDF copy. Preserve the source in the document archive."""
from io import BytesIO
import secrets
import sys

from pypdf import PdfReader, PdfWriter
from pypdf.constants import UserAccessPermissions as P

PRINT = P.PRINT | P.PRINT_TO_REPRESENTATION
EDIT = P.MODIFY | P.ADD_OR_MODIFY | P.FILL_FORM_FIELDS | P.ASSEMBLE_DOC
PERMISSIONS = P(0xFFFFF0C0) | PRINT | P.EXTRACT_TEXT_AND_GRAPHICS


def protect(data):
    if not data.startswith(b"%PDF-") or len(data) > 15_000_000:
        raise ValueError("Invalid PDF input")
    reader = PdfReader(BytesIO(data))
    if reader.is_encrypted:
        rights = reader.user_access_permissions
        if not rights or rights & EDIT or rights & PRINT != PRINT:
            raise ValueError("Check existing PDF permissions")
        return data
    writer = PdfWriter(clone_from=reader)
    writer.encrypt(user_password="", owner_password=secrets.token_urlsafe(36),
                   algorithm="AES-256", permissions_flag=PERMISSIONS)
    result = BytesIO()
    writer.write(result)
    return result.getvalue()


if __name__ == "__main__":
    payload = sys.stdin.buffer.read(15_000_001)
    if sys.argv[1:] == ["--check-scan"]:
        end = 4 + int.from_bytes(payload[:4], "big")
        original = PdfReader(BytesIO(payload[4:end]))
        payload = payload[end:]
        scan = PdfReader(BytesIO(payload))
        if not len(scan.pages) or len(original.pages) != len(scan.pages):
            raise ValueError("Check page count")
        # A write-protected download of the blank original has different bytes
        # but the same page content. Visual verification is still required.
        def content(page):
            stream = page.get_contents()
            return stream.get_data() if stream is not None else b""
        if content(original.pages[0]) == content(scan.pages[0]):
            raise ValueError("Unchanged signature page")
    sys.stdout.buffer.write(protect(payload))
