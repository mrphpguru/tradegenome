"""Trader view (72_MTF_BIAS_DAILY_AND_TRADER_VIEW.md §3–§6): context/trader_view.py and viewer/static/mtf.js give the same
sentence, meter, label age and range location for the same rows; the 1D bucket is the CME trading day; nothing in it
tells the trader what to do."""
from __future__ import annotations

import json
import random
import shutil
import subprocess
from datetime import datetime, timezone
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.context import trader_view as tv
CATALOG_PRELUDE = ('globalThis.SESSION_CATALOG = JSON.parse(require("fs").readFileSync(%r, "utf8"));\n'
                   % str(__import__("pathlib").Path(__file__).resolve().parents[3] / "config" / "sessions.json"))  # doc 75


STATIC = Path(__file__).resolve().parents[1] / "viewer/static"
need_node = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")
UTC = timezone.utc
DIRS = ["up", "down", "turning_up", "turning_down", "neutral", "na"]


def node(body: str, data) -> object:
    script = ('const fs = require("fs");\n'
              'globalThis.Sessions = new Function(fs.readFileSync(process.argv[2], "utf8") + "; return Sessions;")();\n'
              'const MTF = new Function(fs.readFileSync(process.argv[1], "utf8") + "; return MTF;")();\n'
              'const D = JSON.parse(fs.readFileSync(0, "utf8"));\n' + body)
    out = subprocess.run(["node", "-e", CATALOG_PRELUDE + script, str(STATIC / "mtf.js"), str(STATIC / "sessions.js")], input=json.dumps(data),
                         capture_output=True, text=True, encoding="utf-8", check=True).stdout
    return json.loads(out)


def rows_case(rng: random.Random) -> list[dict]:
    out = []
    for tf in tv.ORDER:
        d = rng.choice(DIRS)
        st = "missing" if d == "na" and rng.random() < 0.5 else rng.choice(["closed", "closed", "stale"])
        out.append({"tf": tf, "status": st, "dir": d, "runSince": 1_800_000_000 - rng.randint(0, 9) * 86400 - rng.randint(0, 86399),
                    "runTruncated": rng.random() < 0.2})
    return out


def test_sentence_meter_and_age_match_the_page_on_random_rows():
    rng = random.Random(72)
    cases = [rows_case(rng) for _ in range(300)]
    if shutil.which("node") is None:
        pytest.skip("node not installed")
    got = node("process.stdout.write(JSON.stringify(D.map((rows) => [MTF.summary(rows), MTF.meter(rows), "
               "rows.map((r) => MTF.age(r, 1800000000))])));", cases)
    want = [[tv.summary(rows), tv.meter(rows), [tv.age(r, 1_800_000_000) for r in rows]] for rows in cases]
    assert got == want
    assert {g[0]["big"] for g in want} >= {"up", "down", "split"}


@need_node
def test_location_matches_the_page():
    bars = [{"t": 100 + i * 86400, "ct": 100 + i * 86400 + 82800, "o": "10", "h": str(20 + i), "l": str(5 - i), "c": "12",
             "day": f"2026-11-0{i + 1}"} for i in range(6)]
    cases = [[bars, p, 100 + 6 * 86400, t] for p in (-1.0, 1.0, 2.0, 6.0, 12.5, 24.0, 30.0)
             for t in (None, {"open": 12.0, "high": 31.0, "low": 0.5})]
    got = node("process.stdout.write(JSON.stringify(D.map(([b, p, n, t]) => MTF.location(b, p, n, t))));", cases)
    assert got == [tv.location(*c) for c in cases]
    assert {g["yesterday"]["zone"] for g in got} == {"below", "low", "middle", "high", "above"}


@need_node
def test_the_page_1d_bucket_is_the_cme_trading_day():
    from bots.tradegenome_sentinel.data.sessions import last_open_start
    ts = [datetime(2026, 11, 12, 3, 30, tzinfo=UTC), datetime(2026, 11, 11, 23, 0, tzinfo=UTC),
          datetime(2026, 7, 14, 21, 59, tzinfo=UTC), datetime(2026, 7, 14, 22, 0, tzinfo=UTC)]
    got = node("process.stdout.write(JSON.stringify(D.map((s) => MTF.tradingDayOpen(s))));", [int(t.timestamp()) for t in ts])
    assert got == [int(last_open_start(t).timestamp()) for t in ts]


def test_rows_read_only_closed_labels_and_report_the_run():
    rows = [{"opened_at": f"2026-11-1{d}T00:00:00+00:00", "at_ms": int(datetime(2026, 11, 10 + d, 1, tzinfo=UTC).timestamp() * 1000),
             "label": lab, "volatility": "normal"} for d, lab in ((0, "ranging"), (1, "trending_down"), (2, "trending_down"))]
    now = int(datetime(2026, 11, 12, 6, tzinfo=UTC).timestamp())
    r = tv.row("1D", rows, now)
    assert r["label"] == "trending_down" and r["prev"] == "ranging" and r["runBars"] == 2 and not r["runTruncated"]
    assert tv.age(r, now) == "1d 6h"
    early = tv.row("1D", rows, int(datetime(2026, 11, 11, 0, 30, tzinfo=UTC).timestamp()))
    assert early["label"] == "ranging" and early["runTruncated"]  # the 11th's row closed at 01:00: not known yet
    assert tv.row("1D", [], now)["status"] == "missing"


def test_words_describe_and_never_instruct():
    words = " ".join([*tv.PHRASE.values(), *tv.ZONE_WORD.values(), *tv.WORD.values()]).lower()
    for bad in ("buy", "sell", "should", "enter", "exit", "take ", "avoid", "go long", "go short"):
        assert bad not in words, bad


def _fake_view():
    t = int(datetime(2026, 11, 12, 4, 50, tzinfo=UTC).timestamp())
    def rows(lab, n=3, step=3600):
        return [{"opened_at": datetime.fromtimestamp(t - (n - i) * step - step, UTC).isoformat(), "at_ms": (t - (n - i) * step) * 1000,
                 "label": lab, "volatility": "normal"} for i in range(n)]
    regime = {"1D": rows("trending_down", step=86400), "4H": rows("trending_down", step=14400), "1H": rows("trending_down"),
              "30M": rows("transition_up", step=1800), "15M": rows("ranging", step=900), "5M": rows("trending_down", step=300),
              "3M": rows("trending_up", step=180), "1M": rows("ranging", step=60)}
    bars = [{"t": t - 2 * 86400, "ct": t - 86400 - 3600, "o": "4045.66", "h": "4073.86", "l": "3984.42", "c": "3985.42", "day": "2026-11-11"}]
    return {"status": "ready", "feed": "LIVE", "session_open": True,
            **tv.view(regime, bars, 3983.81, t, {"open": 3985.43, "high": 4007.37, "low": 3975.5})}


def test_telegram_bias_message_all_markets_and_one_market():
    from bots.tradegenome_sentinel.status import bias
    v = _fake_view()
    fetcher = lambda port: v if port != 8780 else {"status": "error", "error": "URLError"}  # noqa: E731
    now = int(datetime(2026, 11, 12, 4, 51, tzinfo=UTC).timestamp() * 1000)
    allm = bias.text("/bias", now, fetcher)
    assert allm.startswith("🧭 Bias · 10:21 IST") and "GOLD 3,983.81 · 🔴 strong down" in allm
    assert "intraday undecided inside a downtrend" in allm and "1D ▼ 4H ▼ 1H ▼ · 30M ↗ 15M ↔ · 5M ▼" in allm
    assert "Yesterday: below the range · below today's open" in allm and "NIFTY: not available (URLError)" in allm
    rec = {"status": "ready", "days": 90, **tv.record([], {})}
    one = bias.text("/bias gold", now, fetcher, lambda port: rec)
    assert "SILVER" not in one and "   1D ▼ down · " in one and "   1M ↔ sideways · " in one
    assert "Last 2 days: low part (cheap end)" in one and "3,975.50–4,073.86" in one
    assert bias.keyboard("/bias gold") == {"inline_keyboard": [[{"text": "🔄 Refresh", "callback_data": "bias|/bias gold"}]]}
    for bad in ("buy", "sell", "should", "enter ", "go long", "go short"):
        assert bad not in (allm + one).lower(), bad


def test_record_reads_only_labels_known_at_entry_and_splits_by_cohort():
    def r(h, lab):
        t = datetime(2026, 11, 10, h, tzinfo=UTC)
        return {"opened_at": datetime(2026, 11, 10, h - 4, tzinfo=UTC).isoformat(), "at_ms": int(t.timestamp() * 1000), "label": lab}
    regime = {"4H": [r(4, "trending_up"), r(8, "trending_down")], "1D": [], "1H": [], "30M": [], "15M": []}
    ms = lambda h, m=0: int(datetime(2026, 11, 10, h, m, tzinfo=UTC).timestamp() * 1000)  # noqa: E731
    trades = [
        {"status": "closed", "direction": "long", "opened_ms": ms(5), "realized_pnl": "3.5", "realized_r": "1.0", "currency": "USDT"},
        {"status": "closed", "direction": "short", "opened_ms": ms(7, 59), "realized_pnl": "-2", "realized_r": None, "currency": "USDT"},
        {"status": "closed", "direction": "short", "opened_ms": ms(8), "realized_pnl": "4", "realized_r": None, "currency": "USDT"},
        {"status": "closed", "direction": "long", "opened_ms": ms(3), "realized_pnl": "1", "realized_r": None, "currency": "INR"},
        {"status": "open", "direction": "long", "opened_ms": ms(9), "realized_pnl": None},
    ]
    out = tv.record(trades, regime)
    b = out["by_4h"]
    assert out["trades"] == 4
    assert b["with"]["n"] == 2 and b["with"]["won"] == 2 and b["with"]["pnl"] == {"USDT": 7.5} and b["with"]["n_r"] == 1
    assert b["against"]["n"] == 1 and b["against"]["pnl"] == {"USDT": -2.0}  # 07:59: the 08:00 down label was not known
    assert b["no label"]["n"] == 1 and b["no label"]["pnl"] == {"INR": 1.0}
    assert tv.record_line(b["with"]) == "2 trades · 2 won · +7.50 USDT · +1.0R (1)"
    from bots.tradegenome_sentinel.status import bias
    lines = bias.record_lines("xau", {"status": "ready", "days": 90, **out})
    assert lines[0] == "Your gold trades, last 90 days, by the 4H label at entry:" and "  against 4H: 1 trade · 0 won · -2.00 USDT" in lines


def test_command_bar_endpoints_are_routed_outside_the_live_only_branch():
    """13-11-2026: /api/markets and /api/news/next sat inside _live (reached only for /api/live/...): 'not found'."""
    src = (Path(__file__).resolve().parents[1] / "viewer/server.py").read_text(encoding="utf-8")
    live = src.index("    def _live(self, url)")
    for route in ('"/api/markets"', '"/api/news/next"', '"/api/deck"', '"/api/instrument"'):
        assert src.index(route) < live, route
    assert src.index('"/api/live/record"') > live and src.index('"/api/live/bias"') > live
