"""Pop-ups on the trader's own devices (owner 19 Nov 2026): Web Push from the TradeGenome app. The T40 is a server, so
a pop-up has to come from each device's browser (Windows, Linux, Android, an installed app); each device switches it on
itself and its subscription is kept here. Standard Web Push: the message is encrypted for that device (RFC 8291,
aes128gcm) and the request signed with this app's VAPID key (RFC 8292). Only `cryptography` (already a dependency).

    python -m bots.tradegenome_sentinel.push keys     makes the VAPID key once, into the gitignored .env
    devices() / subscribe(sub, label) / unsubscribe(endpoint)
    send_all(title, body, url) -> "sent n/m" | "off" | "no devices"   (dead subscriptions are dropped)

Secrets: the private key lives in bots/tradegenome_sentinel/.env (SENTINEL_VAPID_PRIVATE), never in git; the device
list (endpoints and their keys) is storage/bot-sentinel/push/devices.json, gitignored.
"""
from __future__ import annotations

import base64
import json
import os
import struct
import sys
import threading
import time
import urllib.error
import urllib.request
from pathlib import Path
from urllib.parse import urlparse

from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import ec
from cryptography.hazmat.primitives.asymmetric.utils import decode_dss_signature
from cryptography.hazmat.primitives.ciphers.aead import AESGCM
from cryptography.hazmat.primitives.kdf.hkdf import HKDF

from bots.tradegenome_sentinel.data import native
from bots.tradegenome_sentinel.store.db import SENTINEL_ENV, _read_env

DEVICES = native.STORAGE / "push" / "devices.json"
ENV_KEY = "SENTINEL_VAPID_PRIVATE"
CONTACT = "mailto:noreply@example.com"  # the VAPID contact the push services ask for; generic, never the owner's address
TTL_S = 3600
_lock = threading.Lock()


def b64u(b: bytes) -> str:
    return base64.urlsafe_b64encode(b).rstrip(b"=").decode()


def unb64u(s: str) -> bytes:
    return base64.urlsafe_b64decode(s + "=" * (-len(s) % 4))


def _point(pub) -> bytes:
    return pub.public_bytes(serialization.Encoding.X962, serialization.PublicFormat.UncompressedPoint)


# ---- the app's key ---------------------------------------------------------------------------------------------------

def private_key(env: dict | None = None):
    raw = (env if env is not None else _read_env(SENTINEL_ENV)).get(ENV_KEY) or os.environ.get(ENV_KEY)
    if not raw:
        return None
    return ec.derive_private_key(int.from_bytes(unb64u(raw), "big"), ec.SECP256R1())


def public_key(env: dict | None = None) -> str | None:
    k = private_key(env)
    return None if k is None else b64u(_point(k.public_key()))


def make_keys(path: Path = SENTINEL_ENV) -> str:
    """Adds SENTINEL_VAPID_PRIVATE to the gitignored .env once; returns the public key. Never replaces an existing one
    (devices subscribed with it would stop receiving)."""
    if private_key(_read_env(path)) is not None:
        return public_key(_read_env(path))
    k = ec.generate_private_key(ec.SECP256R1())
    raw = b64u(k.private_numbers().private_value.to_bytes(32, "big"))
    with open(path, "a", encoding="utf-8") as f:
        f.write(f"\n# Web Push key of the TradeGenome app (push/webpush.py); never commit\n{ENV_KEY}={raw}\n")
    return b64u(_point(k.public_key()))


def vapid_header(endpoint: str, key, now: float | None = None) -> str:
    u = urlparse(endpoint)
    head = b64u(json.dumps({"typ": "JWT", "alg": "ES256"}, separators=(",", ":")).encode())
    claims = b64u(json.dumps({"aud": f"{u.scheme}://{u.netloc}", "exp": int((now or time.time()) + 12 * 3600), "sub": CONTACT},
                             separators=(",", ":")).encode())
    r, s = decode_dss_signature(key.sign(f"{head}.{claims}".encode(), ec.ECDSA(hashes.SHA256())))
    jwt = f"{head}.{claims}.{b64u(r.to_bytes(32, 'big') + s.to_bytes(32, 'big'))}"
    return f"vapid t={jwt}, k={b64u(_point(key.public_key()))}"


# ---- the message, encrypted for one device (RFC 8291) ----------------------------------------------------------------

def _hkdf(salt: bytes, ikm: bytes, info: bytes, n: int) -> bytes:
    return HKDF(algorithm=hashes.SHA256(), length=n, salt=salt, info=info).derive(ikm)


def encrypt(payload: bytes, p256dh: str, auth: str, salt: bytes | None = None, eph=None) -> bytes:
    ua_pub = unb64u(p256dh)
    ua_key = ec.EllipticCurvePublicKey.from_encoded_point(ec.SECP256R1(), ua_pub)
    eph = eph or ec.generate_private_key(ec.SECP256R1())
    as_pub = _point(eph.public_key())
    shared = eph.exchange(ec.ECDH(), ua_key)
    ikm = _hkdf(unb64u(auth), shared, b"WebPush: info\x00" + ua_pub + as_pub, 32)
    salt = salt or os.urandom(16)
    cek = _hkdf(salt, ikm, b"Content-Encoding: aes128gcm\x00", 16)
    nonce = _hkdf(salt, ikm, b"Content-Encoding: nonce\x00", 12)
    body = AESGCM(cek).encrypt(nonce, payload + b"\x02", None)
    return salt + struct.pack("!IB", 4096, len(as_pub)) + as_pub + body


def decrypt(data: bytes, ua_private, auth: str) -> bytes:
    """The device side (for the tests): what the browser does with a message."""
    salt, rs, idlen = data[:16], struct.unpack("!I", data[16:20])[0], data[20]
    as_pub, body = data[21:21 + idlen], data[21 + idlen:]
    ua_pub = _point(ua_private.public_key())
    shared = ua_private.exchange(ec.ECDH(), ec.EllipticCurvePublicKey.from_encoded_point(ec.SECP256R1(), as_pub))
    ikm = _hkdf(unb64u(auth), shared, b"WebPush: info\x00" + ua_pub + as_pub, 32)
    cek = _hkdf(salt, ikm, b"Content-Encoding: aes128gcm\x00", 16)
    nonce = _hkdf(salt, ikm, b"Content-Encoding: nonce\x00", 12)
    out = AESGCM(cek).decrypt(nonce, body, None)
    assert rs == 4096 and out.endswith(b"\x02")
    return out[:-1]


# ---- devices ---------------------------------------------------------------------------------------------------------

def devices(path: Path = DEVICES) -> list[dict]:
    try:
        return json.loads(path.read_text(encoding="utf-8")).get("devices") or []
    except (OSError, ValueError):
        return []


def _save(rows: list[dict], path: Path) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(".tmp")
    tmp.write_text(json.dumps({"devices": rows}, indent=1), encoding="utf-8")
    tmp.replace(path)


def subscribe(sub: dict, label: str, path: Path = DEVICES, now: float | None = None) -> dict:
    ep, keys = str(sub.get("endpoint") or ""), sub.get("keys") or {}
    if not ep.startswith("https://") or not keys.get("p256dh") or not keys.get("auth"):
        raise ValueError("not a push subscription")
    row = {"endpoint": ep, "keys": {"p256dh": keys["p256dh"], "auth": keys["auth"]}, "label": str(label or "device")[:60],
           "added": int(now or time.time())}
    with _lock:
        rows = [d for d in devices(path) if d["endpoint"] != ep] + [row]
        _save(rows, path)
    return row


def unsubscribe(endpoint: str, path: Path = DEVICES) -> bool:
    with _lock:
        rows = devices(path)
        keep = [d for d in rows if d["endpoint"] != endpoint]
        _save(keep, path)
    return len(keep) != len(rows)


def post(endpoint: str, data: bytes, headers: dict) -> int:
    req = urllib.request.Request(endpoint, data=data, headers=headers, method="POST")
    try:
        with urllib.request.urlopen(req, timeout=10) as r:
            return r.status
    except urllib.error.HTTPError as e:
        return e.code


def send_one(dev: dict, message: dict, key, poster=post) -> int:
    data = encrypt(json.dumps(message, ensure_ascii=False).encode("utf-8")[:3000], dev["keys"]["p256dh"], dev["keys"]["auth"])
    return poster(dev["endpoint"], data, {"Authorization": vapid_header(dev["endpoint"], key), "Content-Encoding": "aes128gcm",
                                          "Content-Type": "application/octet-stream", "TTL": str(TTL_S), "Urgency": "high"})


def send_all(title: str, body: str, url: str | None, only: str | None = None, path: Path = DEVICES, poster=post, env: dict | None = None,
             tag: str | None = None) -> str:
    """Every switched-on device (or only the one with endpoint `only`). A device the push service says is gone (404 /
    410) is dropped. Never raises: the alert's other channels go on. `tag` (a setup card's id, alerts/cards.py): the
    device replaces that setup's earlier pop-up instead of adding another, and still rings."""
    key = private_key(env)
    if key is None:
        return "off"
    devs = [d for d in devices(path) if only is None or d["endpoint"] == only]
    if not devs:
        return "no devices"
    ok, gone = 0, []
    for d in devs:
        try:
            code = send_one(d, {"title": title, "body": body, "url": url, **({"tag": tag} if tag else {})}, key, poster)
        except Exception:  # noqa: BLE001 - one device never stops the others
            code = 0
        ok += 200 <= code < 300
        if code in (404, 410):
            gone.append(d["endpoint"])
    for ep in gone:
        unsubscribe(ep, path)
    return f"sent {ok}/{len(devs)}" + (f", {len(gone)} gone" if gone else "")


if __name__ == "__main__":
    if sys.argv[1:2] == ["keys"]:
        print("public key:", make_keys())
    else:
        print(__doc__)
