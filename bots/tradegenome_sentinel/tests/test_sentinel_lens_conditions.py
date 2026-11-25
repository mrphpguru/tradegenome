"""Strategies by condition (docs/AiBot/TradeGenomeSentinel/97_ASK_BOT.md §13): the batch EMA200 side is the alerts'
own answer, every declared condition is known to the tracker, the split, and how Lens shows it."""
from __future__ import annotations

import random
from datetime import UTC, datetime
from decimal import Decimal

from bots.tradegenome_sentinel.alerts import ema5
from bots.tradegenome_sentinel.lens import words
from bots.tradegenome_sentinel.strategies import tracker

START = int(datetime(2026, 10, 5, tzinfo=UTC).timestamp() * 1000)  # a Monday
MIN = 60_000


def walk(days: int = 26) -> dict:
    rnd = random.Random(7)
    out, p = {}, 4000.0
    for i in range(days * 1440):
        o = p
        p = max(1.0, p + rnd.gauss(0, 1.2) + 0.15 * (1 if (i // 4000) % 2 else -1))
        out[START + i * MIN] = tuple(Decimal(str(round(x, 2))) for x in (o, max(o, p) + 0.3, min(o, p) - 0.3, p))
    return out


def test_batch_sides_are_the_alerts_own_answer():
    minutes = walk()
    rnd = random.Random(3)
    times = sorted(START + rnd.randrange(2 * 1440, 26 * 1440) * MIN for _ in range(25))
    got = ema5.ema200_sides(minutes, times)
    for ms in times:
        day = datetime.fromtimestamp(ms / 1000, UTC).replace(hour=0, minute=0, second=0, microsecond=0)
        start = int(day.timestamp() * 1000) - (ema5.EMA200_DAYS - 1) * 86_400_000
        window = {t: v for t, v in minutes.items() if start <= t <= ms + 5 * MIN}  # the alerts read up to "now"
        one = ema5.ema200_side(window, ms)
        assert got[ms] == (one["side"] if one else None), ms
    assert {"above", "below"} <= set(got.values())


def test_every_declared_condition_is_known():
    for st in tracker.registry()["strategies"]:
        assert st.get("conditions"), st["id"]
        for cond in st["conditions"]:
            assert cond in tracker.CONDITION_LABELS, (st["id"], cond)
    assert tracker.find("ema5-snapback")["conditions"] == ["ema200_15m", "session"]


def _trade(ms, status, pts):
    return {"entry_ms": ms, "status": status, "net_pts": pts, "net_usd": str(Decimal(pts) * Decimal("0.4")), "skipped": False,
            "exit_ms": ms + 600_000, "side": "short", "entry": "4000", "stop": "4010", "risk_pts": "10"}


def test_the_tracker_splits_paper_by_each_condition():
    minutes = walk()
    times = [START + (20 * 1440 + k * 97) * MIN for k in range(12)]
    trades = [_trade(ms, "win" if k % 3 else "loss", "8" if k % 3 else "-10") for k, ms in enumerate(times)]
    st = {"conditions": ["ema200_15m", "session"]}
    base = {"by_session": {"Asia": {"trades": 5, "wins": 3, "win_pct": 60.0, "net_usd": 2.0}}}
    out = tracker.by_condition(st, tracker.taken(trades), base, {"ema200_minutes": minutes})
    sides = ema5.ema200_sides(minutes, times)
    want = {s: sum(1 for t in times if sides[t] == s) for s in set(sides.values())}
    assert {k: v["trades"] for k, v in out["ema200_15m"]["paper"].items()} == want
    assert out["ema200_15m"]["backtest"] is None and out["session"]["backtest"] == base["by_session"]
    assert sum(v["trades"] for v in out["session"]["paper"].values()) == 12
    bad = tracker.by_condition({"conditions": ["nope"]}, [], None, {})
    assert bad["nope"]["error"].startswith("KeyError")


def test_lens_shows_each_condition_as_an_aligned_block():
    cond = {"label": "15M EMA200", "paper": {"above": {"trades": 35, "win_pct": 60.0, "net_usd": 37.32},
                                             "below": {"trades": 48, "win_pct": 66.67, "net_usd": 45.83},
                                             "not known": {"trades": 6, "win_pct": 50.0, "net_usd": -3.73}}, "backtest": None}
    assert words.condition_block(cond) == ("<b>15M EMA200</b> · paper\n<pre>          n won  net\nBelow    48 66% +$45\n"
                                           "Above    35 60% +$37\nUnknown*  6 50%  −$3</pre>\n* fewer than 10 paper trades")
    sess = {"label": "Session", "paper": {"Asia": {"trades": 33, "win_pct": 63.6, "net_usd": 39.9}},
            "backtest": {"Asia": {"trades": 166, "win_pct": 58.4, "net_usd": 62.9}, "LDN/NY overlap": {"trades": 128, "win_pct": 60.1, "net_usd": 206.8}}}
    out = words.condition_block(sess)
    assert out.startswith("<b>Session</b> · paper │ backtest\n<pre>")
    assert "Asia     33 63% +$39 │ 166 58%  +$62" in out and "Overlap*  — " in out
    assert max(len(x) for x in out.replace("<pre>", "").replace("</pre>", "").split("\n")) <= 38
    assert words.condition_block({"label": "Session", "error": "x"}) == "<b>Session</b>\n⚪ not available now"


def test_your_real_trades_take_their_rule_trades_condition():
    minutes = walk()
    times = [START + (20 * 1440 + k * 97) * MIN for k in range(6)]
    paper = [_trade(ms, "win", "8") for ms in times]
    links = {times[0]: {"status": "closed", "realized_pnl": "2.5"}, times[1]: {"status": "closed", "realized_pnl": "-1.25"},
             times[2]: {"status": "open", "realized_pnl": None}}
    got = tracker.real_by("ema200_15m", paper, links, {"ema200_minutes": minutes})
    sides = ema5.ema200_sides(minutes, times[:2])
    assert sum(g["trades"] for g in got.values()) == 2  # the open one is not counted
    for side in set(sides.values()):
        assert got[side]["trades"] == sum(1 for t in times[:2] if sides[t] == side)
    assert sum(g["net_usd"] for g in got.values()) == 1.25


def test_lens_adds_your_line_under_a_condition():
    cond = {"label": "15M EMA200", "paper": {"below": {"trades": 48, "win_pct": 66.0, "net_usd": 45.8}}, "backtest": None,
            "real": {"below": {"trades": 5, "win_pct": 60.0, "net_usd": -3.2}, "above": {"trades": 4, "win_pct": 25.0, "net_usd": -7.1}}}
    assert words.condition_block(cond).endswith("\n👤 You: Below 5 −$3 · Above 4 −$7")
