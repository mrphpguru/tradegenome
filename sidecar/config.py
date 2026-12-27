"""Sidecar configuration — read from sidecar/.env (never committed)."""
from __future__ import annotations

import os

from dotenv import load_dotenv

load_dotenv()


def _clean(value: str | None) -> str | None:
    if value is None:
        return None
    value = value.strip()
    return value or None


class Config:
    # Shared secret — Laravel sends it as X-Sidecar-Key; nothing else may call us.
    SHARED_SECRET: str | None = _clean(os.environ.get("KOTAK_SIDECAR_SECRET"))

    HOST: str = os.environ.get("KOTAK_SIDECAR_HOST", "127.0.0.1")
    PORT: int = int(os.environ.get("KOTAK_SIDECAR_PORT", "8765"))

    # Kotak Neo credentials (devportal + account).
    CONSUMER_KEY: str | None = _clean(os.environ.get("KOTAK_CONSUMER_KEY"))
    CONSUMER_SECRET: str | None = _clean(os.environ.get("KOTAK_CONSUMER_SECRET"))
    NEO_FIN_KEY: str | None = _clean(os.environ.get("KOTAK_NEO_FIN_KEY"))
    ENVIRONMENT: str = os.environ.get("KOTAK_ENVIRONMENT", "prod")

    MOBILE: str | None = _clean(os.environ.get("KOTAK_MOBILE"))
    UCC: str | None = _clean(os.environ.get("KOTAK_UCC"))
    MPIN: str | None = _clean(os.environ.get("KOTAK_MPIN"))
    # Optional: a base32 TOTP secret → the sidecar generates the code itself
    # (hands-off daily login). Without it, pass the code to /session/login.
    TOTP_SECRET: str | None = _clean(os.environ.get("KOTAK_TOTP_SECRET"))

    # doc 17: at most this many Kotak API calls a second from this sidecar, whoever calls it. Kotak allows 10 requests a
    # second across all its APIs, but refused us at ~6 sidecar calls a second (one call can be several requests).
    MAX_CALLS_PER_SECOND: float = float(os.environ.get("KOTAK_MAX_CALLS_PER_SECOND", "5"))

    # Doc 115: the sidecar sends an order only when this is exactly "true". Off by default, the owner's switch.
    ORDERS_ENABLED: bool = os.environ.get("KOTAK_ORDERS_ENABLED", "").strip().lower() == "true"

    SMART_API_KEY = _clean(os.environ.get("SMART_API_KEY"))
    SMART_CLIENT_ID = _clean(os.environ.get("SMART_CLIENT_ID"))
    SMART_PASSWORD = _clean(os.environ.get("SMART_PASSWORD"))
    SMART_TOTP = _clean(os.environ.get("SMART_TOTP"))
    SMART_HISTORICAL_API_KEY = _clean(os.environ.get("SMARTAPI_HISTORICAL_API_KEY"))


config = Config()
