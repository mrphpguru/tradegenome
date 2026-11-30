"""The trader's journal trades in the viewer (viewer/journal.py, viewer/static/journal.js; 33_JOURNAL_TRADE_REVIEW.md).

Read-only reader against a fake connection (SELECT only, the owner's account, verified-UTC trades of this market's
symbols), the page module in Node (position, open P&L, best / worst move, replay jumps, markers, the log link), the
page wiring, and the live forward period (Option A): ez-0.1 replay days after `forward_from` are not sealed.
"""
from __future__ import annotations

import json
import shutil
import subprocess
from datetime import datetime, timedelta, timezone
from decimal import Decimal
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.instrument import profile as ip
from bots.tradegenome_sentinel.viewer import entry_overlay as eo
from bots.tradegenome_sentinel.viewer import journal as jn

UTC = timezone.utc
STATIC = Path(__file__).resolve().parents[1] / "viewer/static"
JN_JS, APP_JS, INDEX = STATIC / "journal.js", STATIC / "app.js", STATIC / "index.html"
SERVER = Path(__file__).resolve().parents[1] / "viewer/server.py"
need_node = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")

EXEC = (7, "XAUUSDT", "crypto", "long", "USDT", "closed", "live", Decimal("0.50000000"), Decimal("4123"), Decimal("4113"), None,
        Decimal("7.10000000"), Decimal("1.42"), datetime(2026, 10, 21, 6, 48), datetime(2026, 10, 21, 6, 48),
        datetime(2026, 10, 21, 8, 48), "after_trade", "CoinDCX Gold — Discretionary", "coindcx_futures", "dcx:B-XAU_USDT:o-1", "one_click")
OTHER = (8, "NIFTY", "nse", "long", None, "closed", "live", None, None, None, None, None, None,
         datetime(2026, 10, 21, 4, 0), datetime(2026, 10, 21, 4, 0), datetime(2026, 10, 21, 5, 0), None, "Nifty", None, None, None)
LEGS = [("entry", "buy", Decimal("0.5"), Decimal("4123"), Decimal("0.2"), 0, datetime(2026, 10, 21, 6, 48), "o-1"),
        ("partial_exit", "sell", Decimal("0.25"), Decimal("4133"), Decimal("0.1"), 0, datetime(2026, 10, 21, 7, 18), "o-2"),
        ("exit", "sell", Decimal("0.25"), Decimal("4143"), None, 1, datetime(2026, 10, 21, 8, 48), None)]


class FakeCursor:
    def __init__(self, log):
        self.log, self.rows = log, []

    def __enter__(self):
        return self

    def __exit__(self, *a):
        return False

    def execute(self, sql, args):
        self.log.append((sql, args))
        assert sql.lstrip().upper().startswith("SELECT")  # read-only
        self.rows = [EXEC, OTHER] if "FROM strategy_executions" in sql else LEGS if args == (7,) else []

    def fetchall(self):
        return self.rows


class FakeConn:
    def __init__(self):
        self.log, self.closed = [], False

    def cursor(self):
        return FakeCursor(self.log)

    def close(self):
        self.closed = True


def test_reader_selects_the_owners_verified_utc_trades_of_this_market_only():
    conn = FakeConn()
    trades = jn.trades_between("xau", datetime(2026, 10, 21, tzinfo=UTC), datetime(2026, 10, 22, tzinfo=UTC), connect=lambda: conn)
    sql, args = conn.log[0]
    assert "e.time_basis = 'utc'" in sql and "e.user_id = %s" in sql and args[0] == jn.user_id() == 14
    assert args[1:] == ("2026-10-22 00:00:00", "2026-10-21 00:00:00") and conn.closed
    assert [t["id"] for t in trades] == [7]  # NIFTY is not this viewer's market
    t = trades[0]
    assert (t["currency"], t["stop"], t["target"], t["realized_r"], t["plan_recorded"]) == ("USDT", "4113", None, "1.42", "after_trade")
    assert t["opened_ms"] == int(datetime(2026, 10, 21, 6, 48, tzinfo=UTC).timestamp() * 1000)
    assert [l["kind"] for l in t["legs"]] == ["entry", "partial_exit", "exit"] and t["legs"][1]["price"] == "4133"
    assert [l["fees_pending"] for l in t["legs"]] == [False, False, True] and t["legs"][2]["fees"] is None
    assert t["imported_from"] == "coindcx_futures" and t["key"] == "dcx:B-XAU_USDT:o-1" and [l["order_id"] for l in t["legs"]] == ["o-1", "o-2", None]
    assert t["opened_by"] == "one_click"  # doc 101 §3: who opened it
    assert t["review_url"].endswith("/admin/executions/7/review") and t["journal_url"].endswith("/admin/executions/7")
    assert jn.meta("xau")["log_url"].endswith("/admin/executions/log")
    assert jn.trade("natgas", 7, connect=lambda: FakeConn()) is None


def test_symbol_keys_match_the_portal():
    assert jn.key("B-XAU_USDT") == jn.key("XAU-USDT") == jn.key("xauusdt") == "XAUUSDT"
    assert jn.meta("xau")["symbol"] == "XAUUSDT" and jn.meta("natgas")["symbol"] == "NATGASUSDT"


def node(body: str):
    script = ('const JN = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return JN;")();\n'
              f"process.stdout.write(JSON.stringify((() => {{ {body} }})()));")
    return json.loads(subprocess.run(["node", "-e", script, str(JN_JS)], capture_output=True, text=True, encoding="utf-8",
                                     check=True).stdout)


TRADE_JS = """const m = (h, mi) => Date.UTC(2026, 9, 21, h, mi);
  const T = { id: 7, direction: "long", currency: "USDT", strategy: "G", stop: "4113", target: null, closed_ms: m(8, 48),
    legs: [{ kind: "entry", side: "buy", quantity: "0.5", price: "4123", fees: "0.2", at_ms: m(6, 48) },
           { kind: "partial_exit", side: "sell", quantity: "0.25", price: "4133", fees: "0.1", at_ms: m(7, 18) },
           { kind: "exit", side: "sell", quantity: "0.25", price: "4143", fees: "0.1", at_ms: m(8, 48) }] };"""


@need_node
def test_position_through_the_trade():
    got = node(TRADE_JS + """return [m(6, 0), m(6, 50), m(7, 20), m(9, 0)].map((t) => { const p = JN.position(T, t);
      return [p.legs.length, p.open, Math.round(p.realized * 100) / 100, p.avg]; });""")
    assert got == [[0, 0, 0, None], [1, 0.5, -0.2, 4123], [2, 0.25, 2.2, 4123], [3, 0, 7.1, None]]


@need_node
def test_best_and_worst_move_jumps_markers_and_log_link():
    got = node(TRADE_JS + """const s = (h, mi) => Date.UTC(2026, 9, 21, h, mi) / 1000;
      const bars = [{ ct: s(6, 48), h: "4200", l: "4000" }, { ct: s(6, 50), h: "4126", l: "4118" }, { ct: s(7, 30), h: "4150", l: "4121" },
                    { ct: s(9, 30), h: "4300", l: "4000" }];
      return [JN.excursion(T, bars, m(7, 0)), JN.excursion(T, bars, m(23, 0)), JN.excursion(T, bars, m(6, 0)),
              JN.jumps(T).map((j) => [j.label, j.at_ms - m(6, 48)]), JN.marker(T, T.legs[1], 2),
              JN.logUrl("http://tradegenome.test/admin/executions/log", "XAUUSDT", { ct: 1792400000, c: "4123.5" }, "long", null)];""")
    assert got[0] == {"best": 3, "worst": -5, "best_r": 0.3, "worst_r": -0.5}  # only candles closed after the entry
    assert got[1]["best"] == 27 and got[1]["worst"] == -5  # stops at the final exit: the 09:30 candle is ignored
    assert got[2] is None
    assert got[3] == [["Before entry (−30 min)", -1800000], ["Entry", 0], ["Partial exit 1", 1800000], ["Final exit", 7200000]]
    assert got[4]["text"] == "You SELL 0.25 @ 4133.00" and got[4]["position"] == "aboveBar" and "fee 0.1 USDT" in got[4]["tip"]
    assert got[5] == ("http://tradegenome.test/admin/executions/log?symbol=XAUUSDT&market=crypto&currency=USDT&side=long"
                      "&at=1792400000&price=4123.5")


def test_the_page_and_server_wire_the_journal_read_only():
    html, app, srv = (p.read_text(encoding="utf-8") for p in (INDEX, APP_JS, SERVER))
    assert html.index('src="journal.js"') < html.index('src="app.js"') and 'id="jnpanel"' in html and 'id="logHere"' in html
    assert '"/journal.js"' in srv and '"/api/journal"' in srv and '"/api/journal/trade"' in srv
    assert 'await openTrade(+q.get("trade"))' in app and "marks.push(...jnMarkers(barAt));" in app
    assert "tvCompute" not in app and "System at your entry" not in app  # SBR's verdict at your entry was removed (18 Nov 2026)
    block = app[app.index("// ---- The trader's journal trades"):app.index("// ---- Trade ticket (Live mode)")]
    for forbidden in ("method: \"POST\"", "S.day =", "S.bias =", "S.liq =", ".setData("):
        assert forbidden not in block, forbidden
    j = (Path(__file__).resolve().parents[1] / "viewer/journal.py").read_text(encoding="utf-8")
    assert "INSERT" not in j.upper() and "UPDATE " not in j.upper() and "DELETE" not in j.upper()


def test_option_a_forward_days_are_replayable():
    assert ip.get("xau").forward_from == datetime(2026, 10, 10, 11, 44, tzinfo=UTC)
    assert ip.get("natgas").forward_from == datetime(2026, 10, 20, 8, 41, tzinfo=UTC)
    scope = datetime(2026, 8, 1, tzinfo=UTC)
    rd = eo.ReplayDays({}, scope, sealed="sealed", forward_from=datetime(2026, 10, 20, 8, 41, tzinfo=UTC))
    assert rd.day(datetime(2026, 9, 1, tzinfo=UTC), datetime(2026, 9, 2, tzinfo=UTC)) == {"status": "sealed", "reason": "sealed"}
    day = datetime(2026, 10, 21, tzinfo=UTC)
    assert rd.day(day, day + timedelta(days=1))["status"] == "ready"  # the live forward period
    assert eo.ReplayDays({}, scope, sealed="sealed").day(day, day + timedelta(days=1))["status"] == "sealed"  # default unchanged


class FakeResp:
    def __init__(self, status, body):
        self.status, self.body = status, body

    def __enter__(self):
        return self

    def __exit__(self, *a):
        return False

    def read(self):
        return json.dumps(self.body).encode()


def test_ticket_forwards_with_the_key_server_side_and_reports_refusals(monkeypatch):
    sent = []
    monkeypatch.setattr(jn, "ticket_key", lambda: "k123")
    monkeypatch.setattr(jn, "portal_url", lambda: "http://tradegenome.test")

    def opener(req, timeout):
        sent.append((req.full_url, req.get_method(), req.get_header("X-sentinel-key"), req.data))
        return FakeResp(201, {"trade": {"id": 5, "status": "open"}})
    code, out = jn.ticket("POST", "trades", {"side": "long"}, opener=opener)
    assert (code, out) == (201, {"trade": {"id": 5, "status": "open"}})
    assert sent == [("http://tradegenome.test/internal/sentinel/trades", "POST", "k123", b'{"side": "long"}')]

    import urllib.error, io
    def refuse(req, timeout):
        raise urllib.error.HTTPError(req.full_url, 422, "x", {}, io.BytesIO(b'{"message": "Only 1 is open."}'))
    assert jn.ticket("POST", "trades/5/fills", {}, opener=refuse) == (422, {"message": "Only 1 is open.", "errors": None})
    monkeypatch.setattr(jn, "ticket_key", lambda: "")
    assert jn.ticket("GET", "strategies")[0] == 503 and jn.meta("xau")["ticket"] is False


def test_the_ticket_is_wired_live_only_and_never_holds_the_key():
    html, app, srv = (p.read_text(encoding="utf-8") for p in (INDEX, APP_JS, SERVER))
    assert 'id="jnticket"' in html and '"/api/journal/ticket/open"' in srv and '"/api/journal/ticket/fill"' in srv
    block = app[app.index("// ---- Trade ticket (Live mode)"):app.index("// The chart as the trader sees it")]
    assert 'Trade ticket: switch to LIVE to capture fills' in block and 'if (!live)' in block
    assert "SENTINEL_JOURNAL_KEY" not in block and "X-Sentinel-Key" not in app and "internal/sentinel" not in app
