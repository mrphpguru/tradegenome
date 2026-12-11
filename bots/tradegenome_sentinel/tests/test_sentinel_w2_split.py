"""doc 96 §7 step 2 / doc 110 §2: a switched market's compute worker is the only history owner; it publishes each build as
the live result contract, and the market's viewer port becomes a thin page that forwards history and build requests."""
import json
import threading
import urllib.error
import urllib.request
from datetime import UTC, datetime
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

import pytest

from bots.tradegenome_sentinel import markets
from bots.tradegenome_sentinel.feedguard import viewers as fg
from bots.tradegenome_sentinel.instrument import profile as ip
from bots.tradegenome_sentinel.live import compute_worker as cw
from bots.tradegenome_sentinel.tests.test_sentinel_compute_worker import FakeRedis, build
from bots.tradegenome_sentinel.viewer import server

SCHEMA = json.loads((Path(__file__).resolve().parents[3] / "contracts" / "live_result.schema.json").read_text())


@pytest.fixture
def switch(tmp_path, monkeypatch):
    f = tmp_path / "compute_markets.json"
    monkeypatch.setattr(cw, "SWITCH", f)

    def set_(worker):
        f.write_text(json.dumps({"shadow": [], "worker": worker}))
    set_([])
    return set_


def test_every_market_has_its_own_worker_port():
    ms = markets.every()
    wp = [m.worker_port for m in ms]
    assert None not in wp and len(set(wp)) == len(wp) and not set(wp) & {m.port for m in ms}


def test_switch_decides_which_unit_holds_the_build(switch):
    assert cw.build_unit("cl") == "sentinel@viewer-cl" and cw.units("cl") == ["sentinel@viewer-cl"]
    switch(["cl"])
    assert cw.switched("cl") and not cw.switched("xag")
    assert cw.build_unit("cl") == "sentinel@compute-cl"
    assert cw.units("cl") == ["sentinel@compute-cl", "sentinel@viewer-cl"]  # the worker first, the thin page after


def test_live_result_follows_the_contract_and_holds_completed_candles_only():
    now = datetime(2026, 4, 14, 10, 7, 30, tzinfo=UTC)
    src, snap = build(now)
    res = cw.live_result("btc", src, snap, 7, "lq-0.5")
    assert sorted(res) == sorted(SCHEMA["required"])
    assert res["seq"] == 7 and res["v"] == SCHEMA["properties"]["v"]["const"]
    assert res["session_state"] in SCHEMA["properties"]["session_state"]["enum"]
    asof_s = snap["asof_ms"] // 1000
    for tf, rows in res["bars"].items():
        assert len(rows) <= cw.LIVE_BARS and all(r["ct"] <= asof_s for r in rows)
        assert all(isinstance(r[k], str) for r in rows for k in "ohlc")  # exact decimal text
        if rows:
            assert res["closed"][tf] == rows[-1]["ct"] * 1000 and res["feed_source"][tf] == "primary"
    json.dumps(res)  # plain JSON all through


def test_publisher_writes_the_newest_result_and_one_built_entry_per_build():
    now = datetime(2026, 4, 14, 10, 7, 30, tzinfo=UTC)
    src, snap = build(now)

    class R(FakeRedis):
        def incr(self, k):
            self.s[k] = int(self.s.get(k, 0)) + 1
            return self.s[k]
    r = R()
    pub = cw.LivePublisher("btc", src, r, "lq-0.5")
    pub(snap)
    pub(snap)
    body = json.loads(r.get("md:live:btc"))
    built = r.xrange("md:live:btc:built")
    assert body["seq"] == 2 and len(built) == 2 and built[-1][1]["seq"] == 2
    assert json.loads(built[-1][1]["closed"]) == body["closed"] and pub.last["asof_ms"] == snap["asof_ms"]


class Worker(BaseHTTPRequestHandler):
    seen: list = []

    def _answer(self, body: bytes = b""):
        Worker.seen.append((self.command, self.path, body))
        out = json.dumps({"worker": True, "path": self.path, "body": body.decode()}).encode()
        self.send_response(201 if self.command == "POST" else 200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(out)))
        self.end_headers()
        self.wfile.write(out)

    def do_GET(self):
        self._answer()

    def do_POST(self):
        self._answer(self.rfile.read(int(self.headers["Content-Length"])))

    def log_message(self, *a):
        pass


def _serve(handler):
    s = ThreadingHTTPServer(("127.0.0.1", 0), handler)
    threading.Thread(target=s.serve_forever, daemon=True).start()
    return s


def _get(port, path, data=None):
    req = urllib.request.Request(f"http://127.0.0.1:{port}{path}", data=data, method="POST" if data else "GET",
                                 headers={"Content-Type": "application/json"} if data else {})
    try:
        with urllib.request.urlopen(req, timeout=10) as r:
            return r.status, r.read()
    except urllib.error.HTTPError as e:
        return e.code, e.read()


def test_thin_page_forwards_history_and_build_requests_and_serves_the_rest_itself():
    w = _serve(Worker)
    page_cls = type("Page", (server.Handler,), {"state": server.ThinState(ip.get("cl"), w.server_port),
                                                "forward_port": w.server_port})
    page = _serve(page_cls)
    try:
        Worker.seen.clear()
        for path in ("/api/meta", "/api/day?date=2026-12-01", "/api/live/status", "/api/live/view?hours=market&have=",
                     "/api/alerts/levels", "/api/coach", "/api/fema?step=1", "/api/entryzones?date=2026-12-01"):
            status, body = _get(page.server_port, path)
            assert status == 200 and json.loads(body) == {"worker": True, "path": path, "body": ""}, path
        status, body = _get(page.server_port, "/api/alerts/add", b'{"price": "70.1"}')
        assert status == 201 and json.loads(body)["body"] == '{"price": "70.1"}'  # the worker stays the one writer
        n = len(Worker.seen)
        status, body = _get(page.server_port, "/")
        assert status == 200 and b"<html" in body.lower() and len(Worker.seen) == n  # served by the page itself
    finally:
        page.shutdown()
        w.shutdown()


def test_thin_page_says_the_worker_is_starting_when_it_does_not_answer():
    w = _serve(Worker)
    port = w.server_port
    w.shutdown()
    w.server_close()
    page_cls = type("Page", (server.Handler,), {"state": server.ThinState(ip.get("cl"), port), "forward_port": port})
    page = _serve(page_cls)
    try:
        status, body = _get(page.server_port, "/api/live/status")
        assert status == 503 and json.loads(body)["state"] == "STARTING"
    finally:
        page.shutdown()


def test_feed_guard_restarts_the_worker_then_the_page_of_a_switched_market(switch):
    done = []
    watch = fg.ViewerWatch(None, {8774: ("crude", "cl")}, status=None, db_up=None,
                           restart=lambda u, verb="restart": (done.append(u) or (True, "done")))
    assert watch._restart_market("cl") == (True, "", "sentinel@viewer-cl")
    switch(["cl"])
    done.clear()
    ok, _, names = watch._restart_market("cl")
    assert ok and done == ["sentinel@compute-cl", "sentinel@viewer-cl"] and names == "sentinel@compute-cl + sentinel@viewer-cl"


def test_memory_report_names_lines_when_tracing():
    import tracemalloc
    tracemalloc.start(1)
    try:
        keep = [bytearray(1000) for _ in range(2000)]  # noqa: F841 - held while the report is taken
        rep = server.memory_report(5)
        assert rep["tracing"] and rep["top"] and rep["traced_mb"] >= 1
    finally:
        tracemalloc.stop()
    assert server.memory_report()["tracing"] is False


def test_chain_runs_both_build_hooks_even_when_the_first_fails():
    seen = []

    def bad(snap):
        seen.append("shadow")
        raise RuntimeError("digest failed")
    hook = cw.chain(bad, lambda snap: seen.append("live"))
    with pytest.raises(RuntimeError):
        hook({})
    assert seen == ["shadow", "live"] and cw.chain(None, len) is len


def test_publish_list_is_empty_until_a_market_is_listed():
    assert cw.listed("publish") == set()
