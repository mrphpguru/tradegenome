"""EMA200 trendline F1 (alerts/trend200.py, doc 67): parity with the research engine on the archived gold minutes, the
live pass's messages, and the hooks that let a real trade follow the rule (decisions, Place SL, Trail A)."""
from __future__ import annotations

import json
import sys
from datetime import UTC, date, datetime, timedelta
from pathlib import Path

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel.alerts import trend200  # noqa: E402

ARCHIVE = Path(__file__).resolve().parents[3] / "storage" / "bot-sentinel" / "archive" / "1"
MIN = 60_000
# research_gold_trendline_2026-11-09: lab_engine.js, flat + strong break (1 ATR from EMA 20), step, cost 1 — trades entering
# 1 Oct .. 8 Nov 2026 (entry ms, side, R), as scripts/strong_break_test.cjs runs it (102 trades / +48.8R in all)
RESEARCH = [(1790896500000, "long", -1.121), (1791348300000, "short", 2.294), (1791498600000, "long", 10.235),
            (1792395000000, "long", -1.064), (1792424700000, "short", 1.859), (1792638900000, "short", 0.937),
            (1792667700000, "short", 2.588), (1793290500000, "short", 1.042), (1793626200000, "long", 1.925),
            (1793810700000, "long", 2.185)]


def archive_minutes(first: date, last: date) -> dict:
    out = {}
    d = first
    while d <= last:
        p = ARCHIVE / f"{d:%Y}" / f"{d:%m}" / f"{d:%Y-%m-%d}.json"
        if p.exists():
            for r in json.loads(json.loads(p.read_text(encoding="utf-8"))["response_body"]).get("data") or []:
                out[int(r["time"])] = (float(r["open"]), float(r["high"]), float(r["low"]), float(r["close"]))
        d += timedelta(days=1)
    return out


@pytest.fixture(scope="module")
def minutes():
    m = archive_minutes(date(2026, 9, 8), date(2026, 11, 8))
    if len(m) < 50_000:
        pytest.skip("gold archive not in this checkout")
    return m


def test_same_trades_as_the_research(minutes):
    rows = trend200.book(trend200.prep(minutes))
    got = [(x["entry_ms"], x["side"], x["r"]) for x in rows if x["stage"] == "closed" and x["entry_ms"] >= RESEARCH[0][0] - 86_400_000]
    assert [(t, s) for t, s, _ in got] == [(t, s) for t, s, _ in RESEARCH]
    assert all(abs(a[2] - b[2]) <= 0.002 for a, b in zip(got, RESEARCH))


def test_forming_15m_candle_is_not_used():
    t0 = int(datetime(2026, 11, 10, 3, 0, tzinfo=UTC).timestamp() * 1000)
    full = {t0 + i * MIN: (1.0, 1.0, 1.0, 1.0) for i in range(15 * 3)}
    assert trend200.prep(full)["N"] == 3
    assert trend200.prep({**full, t0 + 45 * MIN: (1.0, 1.0, 1.0, 1.0)})["N"] == 3  # 4th candle has 1 minute: still forming


def test_weekend_hours_are_closed():
    fri_17 = int(datetime(2026, 11, 13, 22, 0, tzinfo=UTC).timestamp())  # 17:00 New York (EST)
    assert trend200.closed(fri_17) and not trend200.closed(fri_17 - 3600)
    sun_18 = int(datetime(2026, 11, 15, 23, 0, tzinfo=UTC).timestamp())
    assert trend200.closed(sun_18 - 3600) and not trend200.closed(sun_18)


def test_pass_sends_each_step_once(monkeypatch, minutes):
    from bots.tradegenome_sentinel.alerts import __main__ as A
    from bots.tradegenome_sentinel.alerts import store

    entry = RESEARCH[-1][0]  # 5 Nov buy, +2.19R
    conf = entry - trend200.M15
    sent = []
    monkeypatch.setattr(A, "fire", lambda m, kind, title, text, url, root, push=True, settings=None, now=None, where=None, **ids:
                        sent.append((ids["event"], ids["trend200_key"], text)))
    monkeypatch.setattr(A, "mark", lambda *x, **y: {"url": "", "at_ms": 0, "tf": "15M", "levels": []})
    m, s = store.MARKETS["xau"], {"trend200": {"on": True}}
    state = {"trend200": {"sent": [], "started_ms": conf}}

    def walk(upto):
        A._trend200_seen.clear()
        A._trend200_newest.clear()
        cut = {t: v for t, v in minutes.items() if t < upto}
        A.pass_trend200(m, state, s, datetime.fromtimestamp(upto / 1000, UTC), store.ROOT, cut)

    walk(entry)  # the break candle closed, the entry minute not recorded yet
    assert [e for e, _, _ in sent] == ["ready"] and "Entry ≈" in sent[0][2] and "setup ready" in sent[0][2]
    assert state["trend200"]["trades"][-1]["status"] == "waiting"
    walk(entry + MIN)
    assert [e for e, _, _ in sent] == ["ready", "filled"]
    tr = state["trend200"]["trades"][-1]
    assert tr["status"] == "open" and tr["entry"] is not None and tr["trail"] is True
    walk(max(minutes) + MIN)
    events = [e for e, _, _ in sent]
    assert events[:3] == ["ready", "filled", "1R"] and events[-1] == "result" and "2R" in events
    assert {k for _, k, _ in sent} == {f"f1|long|{conf}"}
    walk(max(minutes) + MIN)
    assert len([e for e, _, _ in sent if e == "result"]) == 1  # never twice
    done = next(t for t in state["trend200"]["trades"] if t["key"] == f"f1|long|{conf}")
    assert done["status"] == "win" and abs(done["r"] - RESEARCH[-1][2]) < 0.002


def test_old_breaks_are_never_sent_after_a_restart(monkeypatch, minutes):
    from bots.tradegenome_sentinel.alerts import __main__ as A
    from bots.tradegenome_sentinel.alerts import store

    sent = []
    monkeypatch.setattr(A, "fire", lambda *a, **k: sent.append(k["event"]))
    state = {"trend200": {"sent": [], "started_ms": max(minutes)}}
    A._trend200_seen.clear()
    A._trend200_newest.clear()
    A.pass_trend200(store.MARKETS["xau"], state, {"trend200": {"on": True}}, datetime.fromtimestamp(max(minutes) / 1000, UTC), store.ROOT, minutes)
    assert sent == [] and state["trend200"]["trades"]


def test_off_sends_nothing(monkeypatch, minutes):
    from bots.tradegenome_sentinel.alerts import __main__ as A
    from bots.tradegenome_sentinel.alerts import store

    sent = []
    monkeypatch.setattr(A, "fire", lambda *a, **k: sent.append(k["event"]))
    state = {"trend200": {"sent": [], "started_ms": 0}}
    A.pass_trend200(store.MARKETS["xau"], state, {"trend200": {"on": False}}, datetime.now(UTC), store.ROOT, minutes)
    assert sent == []


def test_ready_asks_left_or_took_and_counts_as_a_setup():
    from bots.tradegenome_sentinel.decisions import core, setup_tag

    assert core.asks({"kind": "trend200", "event": "ready"}) and not core.asks({"kind": "trend200", "event": "result"})
    assert core.trade_of({"kind": "trend200", "trend200_key": "f1|long|1"}) == ("trend200", "f1|long|1")
    assert "trend200" in setup_tag.LABEL


def test_trail_a_follows_the_open_f1_trade(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.alerts import store
    from bots.tradegenome_sentinel.trail import live

    m = store.MARKETS["xau"]
    st = {"emabuy": {"trades": [{"key": "long|1", "side": "long", "status": "open", "entry_ms": 1, "trail_stop": "10"}]},
          "trend200": {"trades": [{"key": "f1|long|5", "side": "long", "status": "open", "entry_ms": 5, "trail_stop": "20.50", "stop": "15"}]}}
    monkeypatch.setattr(store, "load_state", lambda mk, root=None: st if mk is m else {})
    assert live.rule_key("xau", "long") == "f1|long|5"
    assert live.rule_stop({"market": "xau", "rule_key": "f1|long|5"}) == 20.5
    assert live.rule_key("xau", "short") is None


def test_past_is_in_the_tracker_shape(minutes):
    from bots.tradegenome_sentinel.strategies import tracker

    rows = tracker.setups(trend200.past(minutes))
    tk = tracker.taken(rows)
    assert len(tk) >= len(RESEARCH) and all(x["risk_pts"] and x["net_usd"] for x in tk)
    assert {x["why"] for x in rows if x["status"] == "skip"} <= {"weak", "stop"}


def test_the_library_comparison_swaps_only_the_ema_and_atr_arrays_and_leaves_the_module_as_it_was():
    """Plan step 4 (24 Dec 2026): the EMA200 trendline moves onto the library only after strategies/live_diff.py and the
    owner's yes. The library runs change E15 / X20 (and A15), nothing else; own = the live past()."""
    import math

    from bots.tradegenome_sentinel.strategies import live_diff
    t0 = int(datetime(2026, 11, 2, tzinfo=UTC).timestamp() * 1000)
    m = {}
    for i in range(20 * 1440):
        x = 4000 + 30 * math.sin(i / 700) + 8 * math.sin(i / 97)
        m[t0 + i * MIN] = (x, x + 1.5 + (i % 7) / 4, x - 1.5 - (i % 5) / 4, x + 0.3)
    _, markets, variants, _, past = live_diff.STRATEGIES["trend200"]
    assert markets == ["xau"]
    own_prep = trend200.prep
    v = dict(variants(trend200))
    a, b, c = own_prep(m), v["lib_ema"]["prep"](m), v["lib_all"]["prep"](m)
    assert trend200.prep is own_prep
    same = lambda x, y: all(p == q or (p != p and q != q) for p, q in zip(x, y)) and len(x) == len(y)  # noqa: E731  NaN = NaN
    assert [k for k in a if k not in ("E15", "X20", "A15") and a[k] != b[k]] == [] and same(a["A15"], b["A15"])
    assert same(a["E15"], b["E15"]) and same(a["X20"], b["X20"]) and not same(a["A15"], c["A15"])  # live = library EMA (24 Dec)
    from bots.tradegenome_sentinel.marks import indicators
    lib = indicators.ema_warmed(a["C15"], trend200.EMA_N)
    assert all(x == y for x, y in zip(a["E15"], lib) if y is not None) and lib[trend200.EMA_N * 5 - 1] is not None
    runs = {n: live_diff._run(trend200, p, m, {}, 30, "xau", past) for n, p in variants(trend200)}
    assert trend200.prep is own_prep and set(runs) == {"own", "lib_ema", "lib_all", "lib_line_flat", "lib_line"}
    assert runs["own"] == [x for x in trend200.past(m, {}, 30)["setups"] if not x["skipped"] and x["status"] in ("win", "loss")]
