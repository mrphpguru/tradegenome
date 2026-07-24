"""Fyers token lifecycle — refresh-token flow so daily access tokens are minted without a browser.

Fyers access tokens last ~1 day; refresh tokens last ~15 days. The FIRST refresh token comes from
the one-time browser OAuth (validate-authcode, no PIN). After that the sidecar refreshes the access
token automatically using the refresh token + login PIN.

State is a single token.json in the app's private storage:
    {access_token, refresh_token, minted_at}
"""
import json
import threading
import time
from datetime import datetime, timezone

import requests

import config

_UA = {"User-Agent": "tradegenome-fyers-sidecar/1", "Content-Type": "application/json"}
_ACCESS_TTL = 23 * 3600  # refresh a little before the ~24h expiry

# Guard against a login storm: capture calls every minute, and a broken session would otherwise
# fire a fresh TOTP login on every call. One in-flight mint at a time; failures are throttled.
_mint_lock = threading.Lock()
_last_mint_failure = 0.0
_MINT_RETRY_COOLDOWN = 30  # seconds to wait before retrying after a failed mint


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


def _is_fresh(tok: dict) -> bool:
    minted = tok.get("minted_at")
    if not tok.get("access_token") or not minted:
        return False
    age = time.time() - datetime.fromisoformat(minted).timestamp()
    return age <= _ACCESS_TTL


def _mint() -> dict:
    """Mint a fresh token unattended. TOTP login is the primary path (refresh tokens are
    discontinued since 2026-04-01); refresh is attempted only as a cheap best-effort first,
    and a pending browser auth_code is the last resort."""
    tok = _read()

    # Cheap best-effort: if a refresh token is still around and Fyers still honours it, use it.
    if tok.get("refresh_token"):
        try:
            fresh = _refresh(tok["refresh_token"])
            out = {
                "access_token": fresh["access_token"],
                "refresh_token": fresh.get("refresh_token", tok["refresh_token"]),
                "minted_at": datetime.now(timezone.utc).isoformat(),
                "via": "refresh",
            }
            _write(out)
            return out
        except Exception:
            pass  # refresh discontinued/expired — fall through to the full TOTP login

    # Primary unattended path: full headless TOTP login.
    import auto_login  # lazy: auto_login imports this module
    if auto_login.can_login():
        return auto_login.login()

    # Last resort: a pending browser auth_code from the one-time manual login.
    if config.AUTHCODE_FILE.exists():
        return bootstrap_from_authcode()

    raise RuntimeError(
        "no valid Fyers token and TOTP login not configured "
        "(need FYERS_PIN + FYERS_TOTP_SECRET, and FYERS_FY_ID or a prior token) — "
        "or complete the one-time browser login"
    )


def access_token(force: bool = False) -> str:
    """A valid access token, minting unattended on the fly. Raises if it cannot be established.

    force=True skips the freshness check and always mints a new token (the daily scheduled login).
    """
    global _last_mint_failure

    if not force:
        tok = _read()
        if _is_fresh(tok):
            return tok["access_token"]

    with _mint_lock:
        # Re-check inside the lock: another thread may have just minted one.
        if not force and _is_fresh(_read()):
            return _read()["access_token"]
        if time.time() - _last_mint_failure < _MINT_RETRY_COOLDOWN:
            raise RuntimeError("Fyers token mint recently failed; backing off before retry")
        try:
            tok = _mint()
        except Exception:
            _last_mint_failure = time.time()
            raise
        _last_mint_failure = 0.0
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
        "via": tok.get("via"),
        "pin_configured": bool(config.PIN),
        "totp_configured": bool(config.PIN and config.TOTP_SECRET),
    }
