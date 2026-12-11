"""Live price (11_LIVE_VIEWER.md §12): trades drawn on the forming candle, display only, with the 10 s feed to go back to."""
from __future__ import annotations

import json
import re
import shutil
import subprocess
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.live import ticks

ROOT = Path(__file__).resolve().parents[1]
STATIC = ROOT / "viewer/static"
JS = STATIC / "livetick.js"
need_node = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")

M = 60_000
T0 = 1_793_676_000  # a 15M, 3M and 1M boundary
MS = T0 * 1000


def run(body: str):
    script = ('const LiveTick = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return LiveTick;")();\n'
              f"const add = (st, rows) => {{ for (const [p, T] of rows) LiveTick.add(st, p, T, 1); return st; }};\n"
              f"process.stdout.write(JSON.stringify((() => {{ {body} }})()));")
    return json.loads(subprocess.run(["node", "-e", script, str(JS)], capture_output=True, text=True, encoding="utf-8", check=True).stdout)


@need_node
def test_trades_build_minutes_and_late_or_bad_rows_do_not_move_the_price():
    r = run(f"""const st = add(LiveTick.empty(), [[100, {MS}], [103, {MS + 2000}], [98, {MS + 1000}], ["bad", {MS}], [-1, {MS}], [101, {MS + M}]]);
                return {{ m: st.minutes.map((x) => [x.t, x.o, x.h, x.l, x.c]), price: st.price }};""")
    assert r["m"] == [[T0, 100, 103, 98, 103], [T0 + 60, 101, 101, 101, 101]]
    assert r["price"] == 101


@need_node
def test_trades_extend_the_servers_candle_and_keep_its_open():
    bar = {"t": T0, "ct": T0 + 180, "o": "100", "h": "105", "l": "99", "c": "101", "v": "5", "forming": True}
    r = run(f"""const st = add(LiveTick.empty(), [[107, {MS + 1000}], [102, {MS + M}]]);
                return LiveTick.bars([{json.dumps(bar)}], st, {T0}, 180);""")
    assert r == [{**bar, "h": "107", "l": "99", "c": "102"}]


@need_node
def test_a_candle_starts_from_the_first_trade_before_the_server_reaches_it():
    bar = {"t": T0, "ct": T0 + 60, "o": "100", "h": "101", "l": "99", "c": "100", "v": "5", "forming": True}
    r = run(f"""const st = add(LiveTick.empty(), [[110, {MS + M + 1000}], [112, {MS + M + 2000}], [111, {MS + M + 3000}]]);
                return LiveTick.bars([{json.dumps(bar)}], st, {T0}, 60);""")
    assert r[0] == bar
    assert r[1] == {"t": T0 + 60, "ct": T0 + 120, "o": "110", "h": "112", "l": "110", "c": "111", "v": None, "forming": True}


@need_node
def test_a_closed_candle_is_never_touched_and_nothing_older_is_invented():
    # the trade belongs to a bucket already closed on the server: no new candle appears for it
    r = run(f"""const st = add(LiveTick.empty(), [[120, {MS + 1000}]]);
                return LiveTick.bars([], st, {T0 + 900}, 900);""")
    assert r == []


@need_node
def test_input_candles_are_not_changed():
    bar = {"t": T0, "ct": T0 + 60, "o": "100", "h": "101", "l": "99", "c": "100", "v": "5"}
    r = run(f"""const b = {json.dumps(bar)}, st = add(LiveTick.empty(), [[150, {MS}]]);
                LiveTick.bars([b], st, {T0}, 60); return b;""")
    assert r == bar


@need_node
def test_stale_or_disconnected_stream_is_not_fresh():
    r = run(f"""const st = LiveTick.empty(); const none = LiveTick.fresh(st, true, 1000); LiveTick.add(st, 100, {MS}, 1000);
                return [none, LiveTick.fresh(st, true, 1000 + LiveTick.FRESH_MS - 1), LiveTick.fresh(st, true, 1000 + LiveTick.FRESH_MS),
                        LiveTick.fresh(st, false, 1000)];""")
    assert r == [False, True, False, False]


@need_node
def test_revalue_moves_this_market_and_keeps_the_others():
    pf = {"rate": "100", "total_usdt": "3", "total_inr": "300", "positions": [
        {"pair": "B-XAU_USDT", "side": "short", "qty": "0.4", "entry": "3958.95", "margin_usdt": "10", "pnl_usdt": "1", "pnl_inr": "100",
         "roe_pct": "10", "last": "3956.45", "at_sl_usdt": "-5",
         "lots": [{"side": "short", "qty": "0.4", "entry": "3958.95", "pnl_usdt": "1", "pnl_inr": "100"}]},
        {"pair": "B-NATGAS_USDT", "side": "long", "qty": "1", "entry": "3", "pnl_usdt": "2", "pnl_inr": "200", "last": "5", "lots": []}]}
    r = run(f"""const pf = {json.dumps(pf)}; return [LiveTick.revalue(pf, "B-XAU_USDT", 3952.55), pf, LiveTick.revalue(pf, "B-X_USDT", 1), LiveTick.revalue(pf, "B-XAU_USDT", null)];""")
    got, original, other, nop = r
    x = got["positions"][0]
    assert x["last"] == "3952.55" and float(x["pnl_usdt"]) == pytest.approx(2.56)  # the screenshot's CoinDCX figure
    assert float(x["pnl_inr"]) == pytest.approx(256) and float(x["roe_pct"]) == pytest.approx(25.6)
    assert float(x["lots"][0]["pnl_usdt"]) == pytest.approx(2.56) and x["at_sl_usdt"] == "-5"
    assert got["positions"][1] == pf["positions"][1]
    assert float(got["total_usdt"]) == pytest.approx(4.56) and float(got["total_inr"]) == pytest.approx(456)
    assert original == pf and other == pf and nop == pf


def test_the_feed_stays_and_the_price_is_wired_for_display_only():
    app, index = (STATIC / "app.js").read_text(encoding="utf-8"), (STATIC / "index.html").read_text(encoding="utf-8")
    server = (ROOT / "viewer/server.py").read_text(encoding="utf-8")
    assert '"/livetick.js"' in server and '"/api/live/ticks"' in server
    assert index.index("livetick.js") < index.index("app.js\"") and 'id="tickpill"' in index
    # the polled view keeps running beside the stream, and the switch goes back to it
    assert 'S.liveTimer = setInterval(liveTick, 5000);\n  tickStart();' in app
    assert '$("tickpill").onclick = tickToggle' in app
    # the trade reader only feeds the helper: it does not change the day data
    poll = re.search(r"async function tickPoll\(\).*?\n}\n", app, re.S).group(0)
    assert "S.day" not in poll and "LiveTick.add" in poll
    assert "S.day" not in JS.read_text(encoding="utf-8").replace("nothing here writes to S.day", "")


# ---- the stream on the server (live/ticks.py) --------------------------------------------------------------------

FRAME = '42["new-trade",{"event":"new-trade","data":"{\\"T\\":1793676254413,\\"RT\\":1.5,\\"p\\":\\"3944.67\\",\\"q\\":\\"0.5\\",\\"m\\":0,\\"s\\":\\"B-XAU_USDT\\",\\"pr\\":\\"f\\"}"}]'


class FakeSocket:
    def __init__(self, frames):
        self.frames, self.sent, self.closed = list(frames), [], False

    def send(self, m):
        self.sent.append(m)

    def recv(self):
        f = self.frames.pop(0) if self.frames else ""
        if isinstance(f, Exception):
            raise f
        return f

    def close(self):
        self.closed = True


def test_parse_takes_only_good_trades_of_this_pair():
    assert ticks.parse_trade(FRAME, "B-XAU_USDT") == (1793676254413, "3944.67")
    assert ticks.parse_trade(FRAME, "B-NATGAS_USDT") is None
    for bad in ("2", "40", '42["price-change",{}]', '42["new-trade",', '42["new-trade",{"data":"nope"}]',
                FRAME.replace("3944.67", "-1"), FRAME.replace("3944.67", "x")):
        assert ticks.parse_trade(bad, "B-XAU_USDT") is None


def test_a_connection_joins_the_pairs_channel_collects_trades_and_ends_when_closed():
    sock = FakeSocket(['0{"sid":"a","pingInterval":25000}', "40", FRAME, "3", FRAME])
    st = ticks.TickStream("B-XAU_USDT", lambda url: sock)
    with pytest.raises(ConnectionError):
        st.run_once()
    assert sock.sent == ['42["join",{"channelName":"B-XAU_USDT@trades-futures"}]'] and sock.closed
    r = st.since(0)
    assert r["seq"] == 2 and r["trades"] == [[1793676254413, "3944.67"]] * 2 and r["connected"] is False
    assert st.since(1)["trades"] == [[1793676254413, "3944.67"]] and st.since(2)["trades"] == []


def test_a_new_page_gets_a_short_history_and_a_seq_from_before_a_restart_is_not_trusted():
    st = ticks.TickStream("B-XAU_USDT", None)
    for i in range(ticks.KEEP + 50):
        st.add(1000 + i, "100")
    assert len(st.trades) == ticks.KEEP
    assert len(st.since(0)["trades"]) == ticks.FIRST_READ
    assert len(st.since(st.seq + 5)["trades"]) == ticks.FIRST_READ


def test_the_stream_reconnects_after_a_failure_and_says_so(monkeypatch):
    monkeypatch.setattr(ticks, "MAX_BACKOFF", 0.01)
    socks = [FakeSocket(["40", FRAME]), OSError("refused"), FakeSocket(["40", FRAME])]
    calls = []

    def connect(url):
        calls.append(url)
        s = socks.pop(0) if socks else FakeSocket([])
        if isinstance(s, Exception):
            raise s
        if not socks:
            st.stop_flag.set()
        return s
    st = ticks.TickStream("B-XAU_USDT", connect)
    st.stop_flag.clear()
    st._run()
    assert len(calls) == 3 and st.seq >= 1 and st.connected is False


def test_no_origin_is_sent_because_coindcx_refuses_a_foreign_one():
    assert "suppress_origin=True" in (ROOT / "live/ticks.py").read_text(encoding="utf-8")


@need_node
def test_a_missed_poll_keeps_the_live_price_only_the_viewer_ends_it():
    """Owner 11 Dec 2026: the gold forming candle went grey (10 s feed) while CoinDCX trades kept arriving: a single
    /api/live/ticks poll that timed out while the viewer was busy set "disconnected" at once."""
    r = run("""return [LiveTick.connectedAfter(true, null), LiveTick.connectedAfter(false, null),
                       LiveTick.connectedAfter(true, {connected: false}), LiveTick.connectedAfter(false, {connected: true})];""")
    assert r == [True, False, False, True]
    src = (STATIC / "app.js").read_text(encoding="utf-8")
    assert "k.connected = LiveTick.connectedAfter(was, d)" in src


def test_the_live_price_choice_is_not_remembered_every_chart_opens_live():
    """Owner 11 Dec 2026: an accidental tap on the ⚡ inside the LIVE chip was stored in localStorage for good, so the
    candles only jumped every 10 s. The choice now lasts while the page is open and the old stored "off" is cleared."""
    src = (STATIC / "app.js").read_text(encoding="utf-8")
    block = src[src.index("const TICK_KEY"):src.index("function tickStart")]
    assert "localStorage.removeItem(TICK_KEY)" in block
    assert "localStorage.setItem" not in block and "localStorage.getItem" not in block


# ---- NIFTY (11 Dec 2026, owner "Nifty live yes"): ticks from the Fyers job on the bus --------------------------------
class FakeRedis:
    def __init__(self):
        self.rows, self.n = [], 0

    def add(self, T, p):
        self.n += 1
        self.rows.append((f"{self.n}-0", {"T": str(T), "p": str(p), "src": "fyers"}))

    def xrevrange(self, key, count):
        assert key == "md:ticks:NSE:NIFTY:INDEX"
        return list(reversed(self.rows))[:count]

    def xread(self, streams, count):  # the T40 runs Redis 6.0: no exclusive "(" ranges (live 11 Dec 2026)
        (key, last), = streams.items()
        assert key == "md:ticks:NSE:NIFTY:INDEX"
        rows = [r for r in self.rows if int(r[0].split("-")[0]) > int(last.split("-")[0])][:count]
        return [[key, rows]] if rows else []


def test_bus_ticks_answer_like_the_coindcx_stream_and_go_quiet_after_30_s():
    from bots.tradegenome_sentinel.live.ticks import BusTicks
    r, now = FakeRedis(), [MS + 5_000]
    r.add(MS, "25669.85")
    r.add(MS + 1000, "25670.10")
    b = BusTicks("NSE:NIFTY:INDEX", r=r, now_ms=lambda: now[0])
    first = b.since(0)
    assert first["connected"] and first["seq"] == 2 and first["trades"] == [[MS, "25669.85"], [MS + 1000, "25670.10"]]
    r.add(MS + 2000, "25671.00")
    r.add(MS + 3000, "bad")
    nxt = b.since(first["seq"])
    assert nxt["trades"] == [[MS + 2000, "25671.00"]] and nxt["seq"] == 3
    now[0] = MS + 2000 + 31_000
    quiet = b.since(nxt["seq"])
    assert not quiet["connected"] and quiet["trades"] == [] and "no fyers tick" in quiet["error"]


def test_bus_ticks_say_not_connected_when_redis_is_away():
    from bots.tradegenome_sentinel.live.ticks import BusTicks

    class Down:
        def xrevrange(self, *a, **k):
            raise ConnectionError("refused")
    d = BusTicks("NSE:NIFTY:INDEX", r=Down(), now_ms=lambda: MS).since(0)
    assert not d["connected"] and "refused" in d["error"]


def test_nifty_takes_its_live_price_from_fyers_and_the_coindcx_markets_keep_their_own():
    from bots.tradegenome_sentinel import markets
    assert markets.get("nifty").live_ticks == ("fyers", "NSE:NIFTY50-INDEX")
    assert all(markets.get(k).live_ticks is None for k in ("xau", "xag", "cl", "natgas"))


def _fyers_ticks_module():
    import importlib.util
    spec = importlib.util.spec_from_file_location("fyers_ticks", ROOT.parents[1] / "sidecar-fyers" / "ticks.py")
    m = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(m)
    return m


def test_the_fyers_job_subscribes_from_the_registry_and_keeps_only_real_ticks():
    m = _fyers_ticks_module()
    subs = m.subscriptions()
    assert subs == {"NSE:NIFTY50-INDEX": "NSE:NIFTY:INDEX"}
    msg = {"ltp": 25669.85, "exch_feed_time": 1796968323, "type": "if", "symbol": "NSE:NIFTY50-INDEX"}
    assert m.tick_of(msg, subs) == ("NSE:NIFTY:INDEX", 1796968323000, "25669.85")
    assert m.tick_of({"type": "cn", "code": 200, "s": "ok"}, subs) is None
    assert m.tick_of({**msg, "symbol": "NSE:BANKNIFTY-INDEX"}, subs) is None
    assert m.tick_of({**msg, "ltp": 0}, subs) is None
    assert m.stream("NSE:NIFTY:INDEX") == "md:ticks:NSE:NIFTY:INDEX"
