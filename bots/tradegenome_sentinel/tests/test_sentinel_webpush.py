"""Pop-ups on the trader's devices (push/webpush.py, owner 19 Nov 2026): the message encrypted for one device (RFC
8291) decrypts there, the VAPID signature verifies, devices come and go, dead ones are dropped, alerts use it."""
import json

from cryptography.hazmat.primitives import hashes
from cryptography.hazmat.primitives.asymmetric import ec
from cryptography.hazmat.primitives.asymmetric.utils import encode_dss_signature

from bots.tradegenome_sentinel.push import webpush as wp


def device():
    k = ec.generate_private_key(ec.SECP256R1())
    auth = wp.b64u(b"0123456789abcdef")
    return k, {"endpoint": "https://push.example/send/abc", "keys": {"p256dh": wp.b64u(wp._point(k.public_key())), "auth": auth}}


def test_the_message_decrypts_on_the_device():
    k, sub = device()
    data = wp.encrypt(b'{"title": "GOLD", "body": "ready"}', sub["keys"]["p256dh"], sub["keys"]["auth"])
    assert wp.decrypt(data, k, sub["keys"]["auth"]) == b'{"title": "GOLD", "body": "ready"}'
    assert data[16:20] == (4096).to_bytes(4, "big") and data[20] == 65


def test_the_vapid_header_verifies_with_the_public_key(tmp_path):
    env = tmp_path / ".env"
    env.write_text("X=1\n")
    pub = wp.make_keys(env)
    assert pub == wp.make_keys(env) and env.read_text().count(wp.ENV_KEY) == 1  # once, never replaced
    from bots.tradegenome_sentinel.store.db import _read_env
    key = wp.private_key(_read_env(env))
    h = wp.vapid_header("https://fcm.googleapis.com/fcm/send/xyz", key, now=1_000)
    t, k = h[len("vapid t="):].split(", k=")
    head, claims, sig = t.split(".")
    c = json.loads(wp.unb64u(claims))
    assert k == pub and c["aud"] == "https://fcm.googleapis.com" and c["exp"] == 1_000 + 12 * 3600 and c["sub"] == wp.CONTACT
    raw = wp.unb64u(sig)
    key.public_key().verify(encode_dss_signature(int.from_bytes(raw[:32], "big"), int.from_bytes(raw[32:], "big")),
                            f"{head}.{claims}".encode(), ec.ECDSA(hashes.SHA256()))


def test_devices_come_and_go_and_dead_ones_are_dropped(tmp_path):
    path = tmp_path / "devices.json"
    k1, s1 = device()
    _, s2 = device()
    s2["endpoint"] = "https://push.example/send/gone"
    wp.subscribe(s1, "Windows PC", path)
    wp.subscribe(s2, "Android phone", path)
    wp.subscribe(s1, "Windows PC", path)  # again: still one row
    assert [d["label"] for d in wp.devices(path)] == ["Android phone", "Windows PC"]
    env = {wp.ENV_KEY: wp.b64u((7).to_bytes(32, "big"))}
    got = []

    def poster(ep, data, headers):
        got.append((ep, headers))
        if ep.endswith("gone"):
            return 410
        assert json.loads(wp.decrypt(data, k1, s1["keys"]["auth"]))["title"] == "GOLD"
        return 201
    assert wp.send_all("GOLD", "ready", "https://app/s/gold/", path=path, poster=poster, env=env) == "sent 1/2, 1 gone"
    assert [d["label"] for d in wp.devices(path)] == ["Windows PC"] and got[0][1]["Content-Encoding"] == "aes128gcm"
    assert wp.send_all("x", "y", None, path=path, poster=poster, env={}) == "off"
    assert wp.unsubscribe(s1["endpoint"], path) and wp.send_all("x", "y", None, path=path, poster=poster, env=env) == "no devices"


def test_alerts_send_pop_ups_instead_of_the_windows_toast_on_linux(monkeypatch):
    import os
    from bots.tradegenome_sentinel.alerts import notify
    seen = []
    monkeypatch.setattr(notify, "push", lambda title, text, url: seen.append(("push", title)) or "sent 1/1")
    monkeypatch.setattr(notify, "telegram", lambda text, buttons=None, bot="trade": "sent")
    monkeypatch.setattr(notify, "toast", lambda *a: seen.append(("toast",)) or "shown")
    out = notify.send("TradeGenome · GOLD", "ready", "http://127.0.0.1:8766/", ("push", "telegram"))
    assert out == {"push": "sent 1/1", "telegram": "sent"} and seen == [("push", "TradeGenome · GOLD")]
    from bots.tradegenome_sentinel.alerts import __main__ as loop
    src = open(loop.__file__, encoding="utf-8").read()
    assert 'every = ("push", "telegram") + (("toast",) if os.name == "nt" else ())' in src and os.name != "nt"
