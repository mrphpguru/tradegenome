"""Fyers sidecar config — reads the app's .env (shared with Laravel).

Isolated from the Kotak sidecar: its own port (8766), its own shared secret. Never imports or
touches the Kotak sidecar. The Fyers API app credentials live in the same .env the Laravel app
uses; the sidecar only reads them.
"""
import hashlib
import os
from pathlib import Path
from urllib.parse import urlparse

from dotenv import load_dotenv

# The app .env sits one level up (project root), same file Laravel reads.
load_dotenv(Path(__file__).resolve().parent.parent / ".env")


def _clean(v: str | None) -> str:
    return (v or "").strip().strip('"').strip("'")


CLIENT_ID = _clean(os.getenv("FYERS_API_ID"))          # e.g. KTGM1PU3E3-100
SECRET_ID = _clean(os.getenv("FYERS_API_SECRET") or os.getenv("FYERS_API_SECRECT_ID"))  # tolerate both the fixed and the original misspelled key
REDIRECT_URI = _clean(os.getenv("FYERS_REDIRECT_URL") or os.getenv("FYERS_API_REDIRECT_URL"))
PIN = _clean(os.getenv("FYERS_PIN"))                    # login PIN — required for unattended login/refresh

# Unattended TOTP login (the SEBI-compliant daily path now that refresh tokens are discontinued).
FY_ID = _clean(os.getenv("FYERS_FY_ID"))               # account login id; if blank, derived from a live token once and cached
TOTP_SECRET = _clean(os.getenv("FYERS_TOTP_SECRET"))   # base32 2FA seed
# Fyers' internal login host. Undocumented and has moved between api-t1/api-t2 historically, so it is
# env-overridable — a wrong host is then a one-line .env fix, not a redeploy.
VAGATOR_BASE = _clean(os.getenv("FYERS_VAGATOR_BASE")) or "https://api-t2.fyers.in/vagator/v2"  # api-t1 answers 404 (22 Nov 2026)

# Sidecar's own HTTP surface — distinct from the Kotak sidecar (8765).
# FYERS_SIDECAR_HOST is the URL Laravel calls (config/fyers.php sidecar_url); the sidecar binds to its host part.
HOST = urlparse(_clean(os.getenv("FYERS_SIDECAR_HOST"))).hostname or _clean(os.getenv("FYERS_SIDECAR_HOST")) or "127.0.0.1"
PORT = int(_clean(os.getenv("FYERS_SIDECAR_PORT")) or "8766")
SECRET = _clean(os.getenv("FYERS_SIDECAR_SECRET"))     # shared-secret for internal callers

API_BASE = "https://api-t1.fyers.in/api/v3"
MARGIN_URL = "https://api.fyers.in/api/v2/span_margin"  # fyers.in/api-docs/v3/api/calculators/span-margin-calculator

# Token + auth-code files live in the app's private storage, gitignored.
STORAGE = Path(__file__).resolve().parent.parent / "storage" / "app" / "private" / "fyers"
TOKEN_FILE = STORAGE / "token.json"
AUTHCODE_FILE = STORAGE / "authcode.json"


def app_id_hash() -> str:
    """sha256(client_id:secret) — Fyers' appIdHash for token exchange/refresh."""
    return hashlib.sha256(f"{CLIENT_ID}:{SECRET_ID}".encode()).hexdigest()


def auth_url() -> str:
    from urllib.parse import urlencode
    return f"{API_BASE}/generate-authcode?" + urlencode({
        "client_id": CLIENT_ID, "redirect_uri": REDIRECT_URI,
        "response_type": "code", "state": "tg",
    })
