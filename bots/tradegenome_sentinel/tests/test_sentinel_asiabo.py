"""Asia box breakout 1.0 (alerts/asiabo.py, doc 105): parity with the research engine on the archived gold minutes, the
day stages the alert loop reads, the messages and the story."""
from __future__ import annotations

import json
import sys
from datetime import date, timedelta
from pathlib import Path

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel.alerts import asiabo  # noqa: E402

ARCHIVE = Path(__file__).resolve().parents[3] / "storage" / "bot-sentinel" / "archive" / "1"
M1 = 60_000
# research_asia_sweep_london_2026-12-08 step 4 (results/step4.json, gold full data, 124 trades / +51.9R): the trades of
# London days 1 Oct .. 4 Nov 2026 (day, side, R)
RESEARCH = [("2026-10-01", "long", -1.12), ("2026-10-02", "long", -1.094), ("2026-10-05", "long", -1.11), ("2026-10-06", "long", 0.337),
            ("2026-10-07", "short", 4.041), ("2026-10-09", "long", -1.128), ("2026-10-12", "short", 2.019), ("2026-10-13", "long", -1.11),
            ("2026-10-14", "short", -1.112), ("2026-10-16", "long", -1.101), ("2026-10-19", "long", -1.114), ("2026-10-22", "short", -1.115),
            ("2026-10-26", "long", -1.103), ("2026-10-27", "short", -1.104), ("2026-10-29", "short", -1.082), ("2026-10-30", "short", 7.109),
            ("2026-11-02", "short", -1.098), ("2026-11-03", "short", -1.089), ("2026-11-04", "long", 1.802)]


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
def P():
    m = archive_minutes(date(2026, 9, 1), date(2026, 11, 5))
    if len(m) < 50_000:
        pytest.skip("gold archive not present")
    return asiabo.prep(m)


def test_parity_with_research(P):
    rows = [x for x in asiabo.book(P, asiabo.wall(date(2026, 10, 1), 0), asiabo.wall(date(2026, 11, 5), 0)) if x["stage"] == "closed"]
    got = [(x["day"], x["side"], round(x["r"], 3)) for x in rows]
    assert [(d, s) for d, s, _ in got] == [(d, s) for d, s, _ in RESEARCH]
    for (_, _, a), (_, _, b) in zip(got, RESEARCH):
        assert abs(a - b) < 0.01


def test_day_shape_and_rule(P):
    x = asiabo.day(P, date(2026, 10, 30))
    assert x["stage"] == "closed" and x["side"] == "short"
    assert x["entry"] <= x["sell_level"] + 1e-9  # a sell stop fills at the level or lower
    assert abs(x["stop"] - (x["lo"] + 1.5 * x["atr"])) < 1e-9
    assert x["entry"] < x["ema"]
    assert x["exit_kind"] in ("stop", "time")
    assert asiabo.wall(date(2026, 10, 30), 6 * 60) == x["box_to"]
    tr = asiabo.trade(x)
    assert tr["target"] is None and tr["trail"] is False and tr["status"] in ("win", "loss")


def test_london_clock_handles_summer_time():
    assert asiabo.hm(asiabo.wall(date(2026, 12, 8), 6 * 60)) == "11:30"  # GMT
    assert asiabo.hm(asiabo.wall(date(2026, 7, 8), 6 * 60)) == "10:30"  # BST


def test_live_stages_box_then_none(P):
    d = date(2026, 10, 8)
    x = asiabo.day(P, d)
    assert x["stage"] in ("none", "closed", "skip")
    cut = {t: (P["O"][i], P["H"][i], P["L"][i], P["C"][i]) for i, t in enumerate(P["t1"]) if t < asiabo.wall(d, 6 * 60 + 1)}
    y = asiabo.day(asiabo.prep(cut), d)
    assert y["stage"] == "box" and "buy_level" in y


def test_messages_and_story(P):
    x = asiabo.day(P, date(2026, 10, 7))
    assert "IN THE TRADE" in asiabo.ready_text("GOLD", x)
    assert "box ready" in asiabo.box_text("GOLD", x)
    sc = asiabo.score([asiabo.trade(x)])
    assert "Live score" in asiabo.result_text("GOLD", x, sc)
    st = asiabo.story(P, x)
    assert st["strategy"] == "asiabo" and any(lv["kind"] == "sl" for lv in st["levels"])
    none = next(asiabo.day(P, d) for d in (date(2026, 10, 8), date(2026, 10, 15), date(2026, 10, 20)) if asiabo.day(P, d)["stage"] == "none")
    assert "no trade today" in asiabo.no_trade_text("GOLD", none)


def test_past_shape(P):
    m = {t: (P["O"][i], P["H"][i], P["L"][i], P["C"][i]) for i, t in enumerate(P["t1"])}
    out = asiabo.past(m, since_ms=asiabo.wall(date(2026, 10, 1), 0))
    assert out["setups"] and all(s["status"] in ("win", "loss", "skip", "open") for s in out["setups"])
    assert {"entry_ms", "exit_ms", "net_pts", "risk_pts", "r"} <= set(out["setups"][0])


def _cut(P, upto_ms):
    return {t: (P["O"][i], P["H"][i], P["L"][i], P["C"][i]) for i, t in enumerate(P["t1"]) if t < upto_ms}


def test_pass_sends_each_step_once(monkeypatch, P):
    from datetime import UTC, datetime

    from bots.tradegenome_sentinel.alerts import __main__ as A
    from bots.tradegenome_sentinel.alerts import store

    sent = []
    monkeypatch.setattr(A, "fire", lambda m, kind, title, text, url, root, push=True, settings=None, now=None, where=None, **ids:
                        sent.append((ids["event"], ids["asiabo_key"], text, ids["card"]["step"])))
    monkeypatch.setattr(A, "mark", lambda *x, **y: {"url": "", "at_ms": 0, "tf": "15M", "levels": []})
    d = date(2026, 10, 30)
    m = store.MARKETS["xau"]
    state = {"asiabo": {"sent": [], "started_ms": asiabo.wall(d, 0)}}
    s = {"asiabo": {"on": True, "heads_up": True}}
    x = asiabo.day(P, d)

    def walk(upto):
        A._asiabo_seen.clear()
        A._asiabo_newest.clear()
        A.pass_asiabo(m, state, s, datetime.fromtimestamp(upto / 1000, UTC), store.ROOT, _cut(P, upto))

    walk(asiabo.wall(d, 6 * 60 + 1))
    assert [e for e, *_ in sent] == ["box"] and "box ready" in sent[0][2]
    walk(x["entry_ms"] + M1)
    assert [e for e, *_ in sent] == ["box", "ready"] and "IN THE TRADE" in sent[1][2]
    assert state["asiabo"]["trades"][-1]["status"] == "open"
    walk(asiabo.wall(d, 16 * 60 + 2))
    events = [e for e, *_ in sent]
    assert events == ["box", "ready", "time exit", "result"]
    walk(asiabo.wall(d, 16 * 60 + 3))
    assert len([e for e, *_ in sent if e == "result"]) == 1
    assert {k for _, k, _, _ in sent} == {"asiabo|2026-10-30"}


def test_old_days_are_never_sent_after_a_restart(monkeypatch, P):
    from datetime import UTC, datetime

    from bots.tradegenome_sentinel.alerts import __main__ as A
    from bots.tradegenome_sentinel.alerts import store

    sent = []
    monkeypatch.setattr(A, "fire", lambda *a, **k: sent.append(k["event"]))
    end = asiabo.wall(date(2026, 11, 4), 20 * 60)
    state = {"asiabo": {"sent": [], "started_ms": end}}
    A._asiabo_seen.clear()
    A._asiabo_newest.clear()
    A.pass_asiabo(store.MARKETS["xau"], state, {"asiabo": {"on": True}}, datetime.fromtimestamp(end / 1000, UTC), store.ROOT, _cut(P, end))
    assert sent == [] and state["asiabo"]["trades"]


def test_registry_and_hooks():
    from bots.tradegenome_sentinel.alerts import store
    from bots.tradegenome_sentinel.auto import run
    from bots.tradegenome_sentinel.decisions import core as decisions
    from bots.tradegenome_sentinel.strategies import tracker

    st = tracker.find("asia-box-breakout")
    assert st["engine"] == "asiabo" and st["markets"]["xau"]["status"] == "live"
    assert run.engines(tracker.registry())["asiabo"] == ("asia-box-breakout", "market")  # auto closes it at 16:00 London (doc 105 §4)
    assert "asiabo" in store.MARKETS["xau"].engines and decisions.KEYS["asiabo"] == "asiabo_key"
    base = json.loads((tracker.ROOT / st["markets"]["xau"]["baseline"]).read_text())
    assert base["stats"]["trades"] == 124 and abs(base["stats"]["net_r"] - 51.9) < 0.05


def test_every_registry_strategy_has_what_the_page_reads():
    """The Strategies page reads these on every strategy (8 Dec: a missing `history` broke the Asia box page)."""
    from bots.tradegenome_sentinel.strategies import tracker
    for st in tracker.registry()["strategies"]:
        for k in ("id", "name", "version", "engine", "idea", "rules", "evidence", "verdict", "history", "markets", "spec", "research"):
            assert k in st, (st["id"], k)


def test_setups_carry_the_clock_exit_to_auto(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.alerts import store
    from bots.tradegenome_sentinel.protect import core
    m = store.MARKETS["xau"]
    tr = {"key": "asiabo|2026-12-09", "side": "long", "entry": "3800.00", "stop": "3790.00", "target": None, "trail": False,
          "status": "open", "exit_at": 1796832000000}
    monkeypatch.setattr(store, "load_state", lambda mk, root=None: {"asiabo": {"trades": [tr]}} if mk is m else {})
    monkeypatch.setattr(store, "fired", lambda mk, root=None, **k: [{"kind": "asiabo", "event": "ready", "asiabo_key": tr["key"],
                                                                      "at_utc": "2026-12-09T06:10:00+00:00", "notified": {}}] if mk is m else [])
    got = core.setups("xau")
    assert got and got[0]["exit_at_ms"] == 1796832000000 and got[0]["target"] is None and got[0]["engine"] == "asiabo"


def test_the_box_waits_for_06_00_london(P):
    d = date(2026, 10, 8)
    early = {t: (P["O"][i], P["H"][i], P["L"][i], P["C"][i]) for i, t in enumerate(P["t1"]) if t < asiabo.wall(d, 4 * 60 + 50)}
    assert asiabo.day(asiabo.prep(early), d)["stage"] == "forming", "80 % of the box minutes is not a finished box"
