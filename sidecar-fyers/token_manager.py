"""Fyers token lifecycle — refresh-token flow so daily access tokens are minted without a browser.

Fyers access tokens last ~1 day; refresh tokens last ~15 days. The FIRST refresh token comes from
the one-time browser OAuth (validate-authcode, no PIN). After that the sidecar refreshes the access
token automatically using the refresh token + login PIN.

State is a single token.json in the app's private storage:
    {access_token, refresh_token, minted_at}
"""
import json
import time
from datetime import datetime, timezone

import requests

import config

_UA = {"User-Agent": "tradegenome-fyers-sidecar/1", "Content-Type": "application/json"}
_ACCESS_TTL = 23 * 3600  # refresh a little before the ~24h expiry


def _read() -> dict:
    if config.TOKEN_FILE.exists():
        return json.loads(config.TOKEN_FILE.read_text())
    return {}


def _write(data: dict) -> None:
    config.STORAGE.mkdir(parents=True, exist_ok=True)
    config.TOKEN_FILE.write_text(json.dumps(data, indent=2))
    config.TOKEN_FILE.chmod(0o600)


def _exchange_auth_code(auth_code: str) -> dict:
    """One-time: browser auth_code -> access + refresh token. No PIN required."""
    r = requests.post(
        f"{config.API_BASE}/validate-authcode",
        json={"grant_type": "authorization_code", "appIdHash": config.app_id_hash(), "code": auth_code},
        headers=_UA, timeout=25,
    )
    d = r.json()
    if d.get("s") != "ok" or not d.get("access_token"):
        raise RuntimeError(f"authcode exchange failed: {d.get('message', d)}")
    return d


def _refresh(refresh_token: str) -> dict:
    """Mint a fresh access token from the refresh token. Requires the login PIN."""
    if not config.PIN:
        raise RuntimeError("FYERS_PIN not set — cannot refresh unattended; add it to .env")
    r = requests.post(
        f"{config.API_BASE}/validate-refresh-token",
        json={
            "grant_type": "refresh_token", "appIdHash": config.app_id_hash(),
            "refresh_token": refresh_token, "pin": config.PIN,
        },
        headers=_UA, timeout=25,
    )
    d = r.json()
    if d.get("s") != "ok" or not d.get("access_token"):
        raise RuntimeError(f"refresh failed: {d.get('message', d)}")
    return d


def bootstrap_from_authcode() -> dict:
    """Consume storage/app/fyers/authcode.json (from the browser redirect) into a token."""
    if not config.AUTHCODE_FILE.exists():
        raise RuntimeError("no authcode.json — complete the browser login first")
    code = json.loads(config.AUTHCODE_FILE.read_text()).get("auth_code")
    if not code:
        raise RuntimeError("authcode.json has no auth_code")
    d = _exchange_auth_code(code)
    tok = {
        "access_token": d["access_token"],
        "refresh_token": d.get("refresh_token"),
        "minted_at": datetime.now(timezone.utc).isoformat(),
    }
    _write(tok)
    return tok


def access_token() -> str:
    """A valid access token, refreshing on the fly. Raises if no token exists yet."""
    tok = _read()
    if not tok.get("access_token"):
        # Try to bootstrap from a pending browser auth_code.
        tok = bootstrap_from_authcode()

    minted = tok.get("minted_at")
    age = time.time() - datetime.fromisoformat(minted).timestamp() if minted else 1e9
    if age > _ACCESS_TTL and tok.get("refresh_token"):
        fresh = _refresh(tok["refresh_token"])
        tok = {
            "access_token": fresh["access_token"],
            "refresh_token": fresh.get("refresh_token", tok["refresh_token"]),
            "minted_at": datetime.now(timezone.utc).isoformat(),
        }
        _write(tok)

    return tok["access_token"]


def status() -> dict:
    tok = _read()
    minted = tok.get("minted_at")
    age_h = round((time.time() - datetime.fromisoformat(minted).timestamp()) / 3600, 1) if minted else None
    return {
        "has_token": bool(tok.get("access_token")),
        "has_refresh": bool(tok.get("refresh_token")),
        "minted_at": minted,
        "access_age_hours": age_h,
        "pin_configured": bool(config.PIN),
    }
