"""Fyers unattended daily login via TOTP — the SEBI-compliant path.

Fyers disabled the refresh-token API to comply with SEBI, so access tokens must be regenerated
daily through a full login. This automates that login without a browser, using the account's TOTP
2FA seed — the same hands-off pattern the Kotak sidecar uses.

Sequence (Fyers vagator + API v3):
  send_login_otp -> verify TOTP -> verify PIN -> generate auth_code -> exchange for access token.

fy_id, PIN and the TOTP secret come from the app .env. fy_id is cached to a file the first time it
is known (derived from a live profile), so a fresh login never needs a token it does not have yet.
"""
import base64
import json
from urllib.parse import parse_qs, urlparse

import pyotp
import requests

import config
import token_manager

_UA = {"User-Agent": "tradegenome-fyers-sidecar/1"}
_FYID_CACHE = config.STORAGE / "fy_id.txt"


def _b64(s: str) -> str:
    return base64.b64encode(s.encode()).decode()


def can_login() -> bool:
    """Is unattended TOTP login even possible? (creds present + a resolvable fy_id.)"""
    if not (config.PIN and config.TOTP_SECRET):
        return False
    return bool(config.FY_ID or _FYID_CACHE.exists() or config.TOKEN_FILE.exists())


def fy_id() -> str:
    """The account login id — env, then cache, then derived from a live profile."""
    if config.FY_ID:
        return config.FY_ID
    if _FYID_CACHE.exists():
        return _FYID_CACHE.read_text().strip()
    # Last resort: derive from a currently-valid token and cache it.
    from fyers_apiv3 import fyersModel
    tok = json.loads(config.TOKEN_FILE.read_text())["access_token"]
    d = fyersModel.FyersModel(client_id=config.CLIENT_ID, token=tok).get_profile().get("data", {})
    fid = d.get("fy_id")
    if not fid:
        raise RuntimeError("could not determine fy_id — set FYERS_FY_ID in .env")
    config.STORAGE.mkdir(parents=True, exist_ok=True)
    _FYID_CACHE.write_text(fid)
    return fid


def login() -> dict:
    """Run the full TOTP login and return a fresh {access_token, refresh_token, minted_at}."""
    if not config.PIN:
        raise RuntimeError("FYERS_PIN not set")
    if not config.TOTP_SECRET:
        raise RuntimeError("FYERS_TOTP_SECRET not set")

    s = requests.Session()
    s.headers.update(_UA)

    # 1 · request login OTP for this fy_id
    r = s.post(f"{config.VAGATOR_BASE}/send_login_otp_v2", json={"fy_id": _b64(fy_id()), "app_id": "2"}, timeout=20)
    rk = r.json().get("request_key")
    if not rk:
        raise RuntimeError(f"send_login_otp failed: {r.text[:200]}")

    # 2 · verify the current TOTP
    otp = pyotp.TOTP(config.TOTP_SECRET).now()
    r = s.post(f"{config.VAGATOR_BASE}/verify_otp", json={"request_key": rk, "otp": otp}, timeout=20)
    rk2 = r.json().get("request_key")
    if not rk2:
        raise RuntimeError(f"verify_otp failed: {r.text[:200]}")

    # 3 · verify the login PIN
    r = s.post(f"{config.VAGATOR_BASE}/verify_pin_v2",
               json={"request_key": rk2, "identity_type": "pin", "identifier": _b64(config.PIN)}, timeout=20)
    login_token = r.json().get("data", {}).get("access_token")
    if not login_token:
        raise RuntimeError(f"verify_pin failed: {r.text[:200]}")

    # 4 · exchange the login session for an app auth_code
    app_id, app_type = config.CLIENT_ID.rsplit("-", 1)
    r = s.post("https://api-t1.fyers.in/api/v3/token",
               headers={"authorization": f"Bearer {login_token}"},
               json={"fyers_id": fy_id(), "app_id": app_id, "redirect_uri": config.REDIRECT_URI,
                     "appType": app_type, "code_challenge": "", "state": "tg", "scope": "",
                     "nonce": "", "response_type": "code", "create_cookie": True}, timeout=20)
    url = r.json().get("Url") or r.json().get("url")
    if not url:
        raise RuntimeError(f"token/authcode step failed: {r.text[:200]}")
    auth_code = parse_qs(urlparse(url).query).get("auth_code", [None])[0]
    if not auth_code:
        raise RuntimeError(f"no auth_code in redirect: {url[:200]}")

    # 5 · exchange auth_code -> app access token (reuse the existing exchange)
    d = token_manager._exchange_auth_code(auth_code)
    from datetime import datetime, timezone
    tok = {"access_token": d["access_token"], "refresh_token": d.get("refresh_token"),
           "minted_at": datetime.now(timezone.utc).isoformat(), "via": "totp"}
    token_manager._write(tok)
    return tok


if __name__ == "__main__":
    t = login()
    print("TOTP login ok — access_token len", len(t["access_token"]))
