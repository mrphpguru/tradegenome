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
        if st["engine"] == "rsi5232":  # a positional options trade on NSE's one session: no condition split (doc 104)
            continue
        assert st.get("conditions"), st["id"]
        for cond in st["conditions"]:
            assert cond in tracker.CONDITION_LABELS, (st["id"], cond)
    assert tracker.find("ema5-snapback")["conditions"] == ["ema200_15m", "session", "bias", "bias_4h", "bias_1d", "vol_1h", "liq_flow", "liq_tp", "liq_sl", "liq_last", "grade"]  # doc 106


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


CARD_C = {"id": "ema5-snapback", "name": "EMA5 snap-back", "market": {"key": "xau", "label": "Gold"}}


def test_a_condition_is_its_own_plain_message():
    cond = {"label": "15M EMA200",
            "paper": {"above": {"trades": 35, "win_pct": 60.0, "net_usd": 37.32}, "below": {"trades": 48, "win_pct": 66.67, "net_usd": 45.83},
                      "not known": {"trades": 6, "win_pct": 50.0, "net_usd": -3.73}},
            "backtest": {"above": {"trades": 245, "win_pct": 53.1, "net_usd": 30.2}, "below": {"trades": 249, "win_pct": 55.4, "net_usd": 135.9}},
            "real": {"below": {"trades": 5, "net_usd": -3.2}}}
    assert words.condition_text(CARD_C, "ema200_15m", cond) == (
        "📐 EMA5 · GOLD · BY 15M EMA200\n\n"
        "▼ BELOW\n📄 Paper 48 · 66% won · +$45\n📊 Backtest 249 · 55% won · +$135\n👤 You 5 · −$3\n\n"
        "▲ ABOVE\n📄 Paper 35 · 60% won · +$37\n📊 Backtest 245 · 53% won · +$30\n\n"
        "NOT KNOWN (too few candles then) ⚪ few\n📄 Paper 6 · 50% won · −$3\n📊 Backtest none")
    sess = {"label": "Session", "paper": {"Asia": {"trades": 33, "win_pct": 63.6, "net_usd": 39.9}}, "backtest": None}
    assert words.condition_text(CARD_C, "session", sess).endswith("ASIA\n📄 Paper 33 · 63% won · +$39\n\n📊 Backtest: not split by this yet")
    assert words.condition_text(CARD_C, "session", {"label": "Session", "error": "x"}) == "🕒 EMA5 · GOLD · BY SESSION\n⚪ not available now"
    keys = words.condition_keys(CARD_C, {"by_condition": {"ema200_15m": cond, "session": sess}})
    assert [b["text"] for b in keys["inline_keyboard"][0]] == ["📐 By 15M EMA200", "🕒 By session"]
    assert keys["inline_keyboard"][0][1]["callback_data"] == "sc|ema5-snapback|xau|session"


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


def test_versions_newest_first_live_one_with_its_paper_record():
    data = {"strategies": [{"id": "ema5-snapback", "name": "EMA5 snap-back", "version": "0.6", "history": [
                {"version": "0.1", "date": "2026-10-30", "change": "first idea, 41 trades, no edge"},
                {"version": "0.6", "date": "2026-11-01", "change": "sells only · target 1 × risk (stop study, REPORT_FLIP §10–12)"},
                {"version": "0.6", "date": "2026-11-17", "change": "same rule on silver; live on paper (doc 78)"},
                {"version": "0.5", "date": "2026-11-01", "change": "both sides; validation FAIL"}]}],
            "cards": [{"id": "ema5-snapback", "status": "live", "market": {"key": "xau", "label": "Gold"},
                       "paper": {"trades": 89, "win_pct": 62.9, "net_usd": 79.4}},
                      {"id": "ema5-snapback", "status": "not tested", "market": {"key": "eth", "label": "Ether"}, "paper": {}}]}
    assert words.versions_text("ema5-snapback", data) == (
        "📜 EMA5 · VERSIONS\n\n"
        "🟢 0.6 · LIVE NOW · 01 Nov\n• sells only · target 1 × risk\n• 17 Nov: same rule on silver; live on paper\n"
        "📄 Gold 89 · 62% won · +$79\n\n"
        "⚪ 0.5 · 01 Nov\n• both sides; validation FAIL\n\n"
        "⚪ 0.1 · 30 Oct\n• first idea, 41 trades, no edge")
    assert words.versions_text("nope", data) == "📜 VERSIONS\n⚪ Strategy not found."
    keys = words.condition_keys(CARD_C, None)
    assert keys == {"inline_keyboard": [[{"text": "📜 Versions", "callback_data": "sv|ema5-snapback"}]]}


def test_the_overview_serves_history_and_conditions():
    out = tracker.overview(datetime(2026, 11, 25, tzinfo=UTC), {}, None)
    ema = next(s for s in out["strategies"] if s["id"] == "ema5-snapback")
    assert ema["conditions"] == ["ema200_15m", "session", "bias", "bias_4h", "bias_1d", "vol_1h", "liq_flow", "liq_tp", "liq_sl", "liq_last", "grade"] and ema["history"][0]["version"] == "0.1"
