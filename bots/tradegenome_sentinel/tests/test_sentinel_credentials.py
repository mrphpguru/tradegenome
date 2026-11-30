"""API keys from TradeGenome's Connections page, .env fallback (docs/api-work/19_BROKER_CONNECTIONS.md)."""
import io
import json
import urllib.error

from bots.tradegenome_sentinel.account import credentials as C


class Resp(io.BytesIO):
    def __enter__(self):
        return self

    def __exit__(self, *a):
        return False


def test_tradegenome_first_then_cached_then_env_fallback(monkeypatch):
    env = {"SENTINEL_JOURNAL_KEY": "jk", "COINDCX_API_KEY": "envk", "COINDCX_API_SECRET": "envs"}
    monkeypatch.setattr(C, "_read_env", lambda p: env)
    C._cache.clear()
    seen = []

    def page(req, timeout):
        seen.append((req.full_url, req.headers.get("X-sentinel-key")))
        return Resp(json.dumps({"slot": "coindcx_read", "fields": {"key": "pk", "secret": "ps"}}).encode())
    t = [0.0]
    assert C.get("coindcx_read", opener=page, now=lambda: t[0]) == ("pk", "ps")
    assert seen == [("http://127.0.0.1/internal/sentinel/credentials/coindcx_read", "jk")], "only this machine"
    assert C.source("coindcx_read") == "tradegenome"
    t[0] = 30
    assert C.get("coindcx_read", opener=page, now=lambda: t[0]) == ("pk", "ps") and len(seen) == 1, "cached 60 s"

    def none(req, timeout):
        raise urllib.error.HTTPError(req.full_url, 404, "Not Found", {}, None)
    t[0] = 61
    assert C.get("coindcx_read", opener=none, now=lambda: t[0]) == ("envk", "envs"), "no row → .env"
    assert C.source("coindcx_read") == ".env"
    C._cache.clear()


def test_the_page_status_file(tmp_path):
    from datetime import datetime, timedelta, timezone

    from bots.tradegenome_sentinel.feedguard.incident import Board
    from bots.tradegenome_sentinel.feedguard.keys import KeyWatch
    t0 = datetime(2026, 11, 30, 10, 0, tzinfo=timezone.utc)
    state = {"read": "HTTP 401 Invalid credentials", "trade": "ok"}

    def read(w):
        if state[w] != "ok":
            raise RuntimeError(state[w])
    w = KeyWatch(Board(lambda t, b: ("sent", 1), lambda *a: None), read=read, ip=lambda: "49.37.3.187",
                 lots_age=lambda: 30.0, restart=lambda u: (True, ""), health_path=tmp_path / "keys_health.json")
    w.tick(t0)
    d = json.loads((tmp_path / "keys_health.json").read_text())
    assert d["ip"] == "49.37.3.187" and d["keys"]["trade"] == {"ok": True, "why": None, "since": None}
    assert d["keys"]["read"]["ok"] is False and d["keys"]["read"]["since"] == t0.isoformat()
    state["read"] = "ok"
    w.tick(t0 + timedelta(minutes=2))
    assert json.loads((tmp_path / "keys_health.json").read_text())["keys"]["read"]["ok"] is True
