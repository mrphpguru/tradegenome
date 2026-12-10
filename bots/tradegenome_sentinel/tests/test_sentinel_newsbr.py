"""News bracket 1.0 (alerts/newsbr.py, doc 107): parity with the research engine on the archived gold minutes, the
release stages the alert loop reads, the conservative both-sides rule, the messages and the story."""
from __future__ import annotations

import json
import sys
from datetime import date, timedelta
from pathlib import Path

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel.alerts import newsbr  # noqa: E402

ARCHIVE = Path(__file__).resolve().parents[3] / "storage" / "bot-sentinel" / "archive" / "1"
M1 = 60_000
# research_news_event_2026-12-10 finalist (results/gold_finalist_trades.json, A ±0.25A / 1.5A / 15m, $3 slippage,
# conservative fills): the releases 16 Sep .. 10 Nov 2026 (release ms, type, side, R)
RESEARCH = [(1789581600000, "fomc_decision", "long", -1.0), (1790944200000, "us_jobs", "long", 1.102),
            (1791981000000, "us_cpi", "short", 4.037), (1793210400000, "fomc_decision", "long", -1.0),
            (1794317400000, "us_cpi", "long", -1.0)]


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
def gold():
    m = archive_minutes(date(2026, 9, 10), date(2026, 11, 12))
    if len(m) < 50_000:
        pytest.skip("gold archive not present")
    return m


def test_parity_with_research(gold):
    evs = [(t, typ) for t, typ, _, _ in RESEARCH]
    rows = newsbr.past(gold, since_ms=0, market="xau", evs=evs)["setups"]
    got = [(r["gap_ms"], r["side"], round(r["r"], 3)) for r in rows]
    assert [(t, s) for t, s, _ in got] == [(t, s) for t, _, s, _ in RESEARCH]
    for (_, _, a), (_, _, _, b) in zip(got, RESEARCH):
        assert abs(a - b) < 0.002


P0 = 4000.0


def _flat(t0: int, price: float = P0, n: int = 3000) -> dict:
    """Quiet minutes ending before t0 (ATR from a steady 10-point range)."""
    return {t: (price, price + 5, price - 5, price) for t in range(t0 - n * M1, t0, M1)}


T0 = 1_800_000_000_000 - (1_800_000_000_000 % M1)


def test_stages_before_and_after():
    b = _flat(T0)
    assert newsbr.event(b, T0, "us_cpi", "xau", T0 - 10 * M1)["stage"] == "future"
    x = newsbr.event(b, T0, "us_cpi", "xau", T0 - 3 * M1)
    assert x["stage"] == "armed" and abs(x["dist"] - 0.25 * x["atr"]) < 1e-9
    assert newsbr.event(b, T0, "us_cpi", "xau", T0 + 2 * M1)["stage"] == "waiting"
    q = dict(b)
    for t in range(T0, T0 + 11 * M1, M1):
        q[t] = (P0, P0 + 0.05, P0 - 0.05, P0)
    assert newsbr.event(q, T0, "us_cpi", "xau", T0 + 12 * M1)["stage"] == "none"


def test_buy_fill_stop_distance_and_time_exit():
    b = _flat(T0)
    A = newsbr.atr15(b, T0)
    b[T0] = (P0, P0 + A, P0 - 0.1, P0 + A)  # only the buy level
    for i in range(1, 16):
        b[T0 + i * M1] = (P0 + A, P0 + A + 0.1, P0 + A - 0.1, P0 + A)
    x = newsbr.event(b, T0, "us_jobs", "xau", T0 + 20 * M1)
    assert x["stage"] == "closed" and x["side"] == "long" and x["exit_kind"] == "time"
    assert abs(x["entry"] - (P0 + 0.25 * A + newsbr.slip("xau", P0))) < 1e-9
    assert abs(x["stop"] - (x["entry"] - 1.5 * A)) < 1e-9
    assert x["exit_ms"] == T0 + 15 * M1


def test_both_levels_in_one_minute_takes_the_losing_side():
    b = _flat(T0)
    A = newsbr.atr15(b, T0)
    b[T0] = (P0, P0 + A, P0 - A, P0 + 0.9 * A)  # both reached, closed up → the sell (losing) side
    x = newsbr.event(b, T0, "fomc_decision", "xau", T0 + 30 * M1)
    assert x["side"] == "short" and x["both"] is True


def test_silver_slippage_scales_with_price():
    assert abs(newsbr.slip("xag", 38.0) - 0.03) < 1e-12 and newsbr.slip("xau", 4000.0) == 3.0


def test_messages_and_story():
    b = _flat(T0)
    A = newsbr.atr15(b, T0)
    b[T0] = (P0, P0, P0 - A, P0 - A)
    for i in range(1, 16):
        b[T0 + i * M1] = (P0 - A, P0 - A + 0.1, P0 - A - 0.1, P0 - A)
    armed = newsbr.event(b, T0, "us_cpi", "xau", T0 - 2 * M1)
    assert "heads-up" in newsbr.armed_text("GOLD", armed)
    x = newsbr.event(b, T0, "us_cpi", "xau", T0 + 20 * M1)
    assert "IN THE TRADE" in newsbr.ready_text("GOLD", x)
    sc = newsbr.score([newsbr.trade(x)])
    assert "Live score 1/1" in newsbr.result_text("GOLD", x, sc) or "Live score 0/1" in newsbr.result_text("GOLD", x, sc)
    st = newsbr.story(b, x)
    assert st["strategy"] == "newsbr" and any(l["kind"] == "sl" for l in st["levels"])


def test_events_read_reactions_and_calendar(tmp_path):
    (tmp_path / "reactions.json").write_text(json.dumps({"us_cpi:2026-11|xau|react-1.0": {"release_ms": 5 * M1},
                                                         "eia_oil:2026-W1|cl|react-1.0": {"release_ms": 7 * M1}}))
    (tmp_path / "calendar.json").write_text(json.dumps({"events": {
        "us_jobs:2027-01": {"type": "us_jobs", "scheduled_ms": 9 * M1, "status": "scheduled"},
        "fomc_decision:2027-01": {"type": "fomc_decision", "scheduled_ms": 11 * M1, "status": "cancelled"}}}))
    assert newsbr.events(tmp_path) == [(5 * M1, "us_cpi"), (9 * M1, "us_jobs")]


def test_market_units_for_the_tracker():
    assert newsbr.for_market("xag").LOTS == 13 and newsbr.unit("xag")["fee"] == 0.000118 and newsbr.for_market("xau").PTS_DP == 2
