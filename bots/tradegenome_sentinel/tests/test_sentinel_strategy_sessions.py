"""Session analysis for every strategy (strategies/sessions.py, doc 76): one row per catalog session, four columns,
flags that only describe."""
from __future__ import annotations

from datetime import UTC, datetime

from bots.tradegenome_sentinel.strategies import sessions

LDN = int(datetime(2026, 11, 13, 10, 0, tzinfo=UTC).timestamp() * 1000)   # London
NY = int(datetime(2026, 11, 13, 19, 0, tzinfo=UTC).timestamp() * 1000)    # New York


def tr(ms, win, r=None):
    return {"entry_ms": ms, "status": "win" if win else "loss", "net_pts": 1.0 if win else -1.0, "risk_pts": 1.0, **({"r": r} if r is not None else {})}


def test_cell_counts_and_r():
    c = sessions.cell([tr(LDN, True), tr(LDN, False), tr(LDN, False)], lots=100)
    assert (c["trades"], c["won"], c["win_pct"], c["total_r"], c["net_usd"]) == (3, 1, 33.3, -1.0, -100.0)
    assert sessions.cell([]) == {"trades": 0}


def test_weak_session_flag_and_confirmation():
    bt = [tr(LDN, False)] * 20 + [tr(NY, True)] * 20
    t = sessions.table("natgas", bt, [], [], None)
    rows = {r["session"]: r for r in t["rows"]}
    assert [r["session"] for r in t["rows"]] == ["asia", "london", "ldn_ny", "newyork", "off"] and t["set"] == "world"
    assert rows["london"]["flag"] == "weak" and rows["newyork"]["flag"] is None and rows["london"]["real"] is None
    t = sessions.table("natgas", bt, [tr(LDN, False)] * 5, [], [])
    assert {r["session"]: r for r in t["rows"]}["london"]["flag"] == "weak, confirmed"


def test_too_few_backtest_trades_never_flag():
    t = sessions.table("cl", [tr(LDN, False)] * 19, [tr(LDN, False)] * 9, [], [])
    assert all(r["flag"] is None for r in t["rows"])


def test_real_trades_by_open_time_and_indian_sets():
    real = [{"opened_ms": NY, "status": "closed", "realized_pnl": "250.5", "currency": "INR"}, {"opened_ms": NY, "status": "open"}]
    r = {x["session"]: x for x in sessions.table("xau", [], [], [], real)["rows"]}["newyork"]["real"]
    assert (r["trades"], r["closed"], r["won"], r["pnl"], r["currency"]) == (2, 1, 1, 250.5, ["INR"])
    assert sessions.table("mcx", [], [], [], None)["set"] == "mcx"
