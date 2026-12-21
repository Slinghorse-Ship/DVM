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
    sys.stdout.buffer.write(protect(sys.stdin.buffer.read(15_000_001)))
