"""
Regenerates the IMP-2 encrypted contract-note test fixture.

Produces an AES-128 password-protected PDF whose text — when read with
`pdftotext -raw` — mirrors the structure of a real Kotak Neo contract
note: a Derivative Segment Summary, a detailed trade table split into
exchange sections, wrapped contract descriptions, and per-contract
Buy/Sell Average lines. One NSE NIFTY round-trip (buy 75 then sell 75).

Synthetic data — no real broker, account, or PII. Re-run with:

    python tests/Fixtures/BrokerImport/generate_fixture.py

Requires: reportlab, pypdf, cryptography (AES backend).
"""

import os

from reportlab.lib.pagesizes import A4
from reportlab.pdfgen import canvas
from pypdf import PdfReader, PdfWriter

# Kept in sync with the constants in the integration tests.
PASSWORD = "Fixture@123"
OUT = os.path.join(os.path.dirname(__file__), "kotak-contract-note-encrypted.pdf")

# Each entry becomes one drawn line; pdftotext -raw preserves this order.
LINES = [
    "KOTAK SECURITIES - CONTRACT NOTE (SYNTHETIC - NOT REAL DATA)",
    "Contract Note No. : 9999999 Trade Date 20/05/2026",
    "Derivative Segment Summary",
    "OPTIDX NIFTY 26/MAY/26 23500 CE B 75 202.8000 0.1538 202.9538 15210.00",
    "OPTIDX NIFTY 26/MAY/26 23500 CE S -75 216.6000 0.1538 216.4462 -16245.00",
    "Cl. Corp. NCL Cl. Segment : FO Cl. Book Type : FUTURES Settlement Date : 21/05/2026 Product : DEFAULT",
    "NSEF 1000000074816476 11:05:052072139 11:05:05",
    "OPTIDX NIFTY 26/MAY/26 23500",
    "CE",
    "B 75 202.8000 0.1538 202.9538 15210.00",
    "NSEF 1000000082166975 11:20:112200838 11:20:11",
    "OPTIDX NIFTY 26/MAY/26 23500",
    "CE",
    "S 75 216.6000 0.1538 216.4462 16245.00",
    "Buy Average 75 202.8000 15210.00",
    "Sell Average 75 216.6000 16245.00",
    "Net Average 0.0000 1035.00",
    "Net Payin and Payout Summary",
]


def main() -> None:
    tmp = OUT + ".plain.pdf"
    c = canvas.Canvas(tmp, pagesize=A4)
    c.setFont("Courier", 8)
    y = 800
    for line in LINES:
        c.drawString(30, y, line)
        y -= 12
    c.showPage()
    c.save()

    reader = PdfReader(tmp)
    writer = PdfWriter()
    for page in reader.pages:
        writer.add_page(page)
    writer.encrypt(user_password=PASSWORD, algorithm="AES-128")
    with open(OUT, "wb") as fh:
        writer.write(fh)
    os.remove(tmp)
    print(f"wrote {OUT} (AES-128, user password {PASSWORD!r})")


if __name__ == "__main__":
    main()
