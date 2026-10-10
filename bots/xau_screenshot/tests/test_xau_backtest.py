"""Historical backtest Phase 1 (approved 2026-10-10): locked trade rules, event-order policy, replay parity, data
validation, isolation from the live coach. Fully offline and deterministic."""
import ast
import hashlib
import json
import random
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path

import pytest

import bots.xau_screenshot.backtest as backtest_pkg
from bots.xau_screenshot.backtest import cli
from bots.xau_screenshot.backtest.history import MINUTE, Bar, HistoryError, fetch_rows, validate
from bots.xau_screenshot.backtest.replay import WINDOW, Point, evaluate_window, replay
from bots.xau_screenshot.backtest.run import simulate_all
from bots.xau_screenshot.backtest.simulate import (
    BASELINE,
    DATA_GAP,
    EMA_EXIT,
    OPEN_AT_END,
    PESSIMISTIC,
    STOP_AFTER_T1,
    STOP_AFTER_T2,
    STOP_BEFORE_T1,
    simulate_trade,
)
from bots.xau_screenshot.coach.questions import load_scenarios
from bots.xau_screenshot.config import CHART_TZ, FETCH_BARS, REPO_ROOT
from bots.xau_screenshot.market_data.candles import BAR, Candle, parse_candles, split_forming
from bots.xau_screenshot.market_data.coindcx_client import CandleResponse
from bots.xau_screenshot.market_data.diagnostics import build_diagnostics
from bots.xau_screenshot.models import Signal

P = Decimal("0.01")
E = Decimal("4000.00")
T0 = datetime(2026, 3, 2, 10, 0, tzinfo=CHART_TZ)
D = Decimal


def bars(side, rows, start=T0, skip=()):
    """Rows of (open, high, low, close) in favorable pips from entry E; mirrored into SELL prices."""
    out = {}
    for i, (o, h, lo, c) in enumerate(rows):
        if i in skip:
            continue
        t = start + MINUTE * i
        if side == "BUY":
            out[t] = Bar(t, E + D(o) * P, E + D(h) * P, E + D(lo) * P, E + D(c) * P)
        else:
            out[t] = Bar(t, E - D(o) * P, E - D(lo) * P, E - D(h) * P, E - D(c) * P)
    return out


def ema_at(side, pips):
    price = E + D(pips) * P if side == "BUY" else E - D(pips) * P
    return lambda t: price


def sim(side, rows, ema_pips=-50, mode=BASELINE, skip=(), last=None):
    minutes = bars(side, rows, skip=skip)
    last = last or T0 + MINUTE * (len(rows) - 1)
    return simulate_trade(side, T0, E, minutes, ema_at(side, ema_pips), last, mode)


BOTH = pytest.mark.parametrize("side", ["BUY", "SELL"])


# --- stop and target transitions, allocations ---------------------------------------------------------------------


@BOTH
def test_initial_stop_before_plus5(side):
    t = sim(side, [(0, 3, -40, -30), (-30, -20, -100, -90)])
    assert t.outcome == STOP_BEFORE_T1 and t.gross_pips == D(-100)
    assert [f.kind for f in t.fills] == ["entry", "stop"] and t.fills[-1].price == (E - 1 if side == "BUY" else E + 1)


@BOTH
def test_plus5_then_stop_at_plus5(side):
    t = sim(side, [(0, 6, 0, 6), (6, 7, 5, 6)])
    assert t.outcome == STOP_AFTER_T1
    assert [(f.kind, f.share, f.pips) for f in t.fills[1:]] == [("t1", D("0.30"), 5), ("stop", D("0.70"), 5)]
    assert t.gross_pips == D("5.00")


@BOTH
def test_plus15_moves_stop_back_to_entry(side):
    t = sim(side, [(0, 6, 0, 6), (6, 16, 6, 16), (16, 16, 0, 1)])
    assert t.outcome == STOP_AFTER_T2 and t.reached_t1 and t.reached_t2
    assert [(f.kind, f.share, f.pips) for f in t.fills[1:]] == [
        ("t1", D("0.30"), 5), ("t2", D("0.20"), 15), ("stop", D("0.50"), 0)]
    assert t.gross_pips == D("4.50")  # 0.3*5 + 0.2*15 + 0.5*0 — the specified stop move to entry


@BOTH
def test_stop_at_plus5_stays_active_until_plus15(side):
    t = sim(side, [(0, 6, 0, 6), (6, 14, 6, 12), (12, 12, 4, 4)])  # +12 is not a booking; stop is still +5
    assert t.outcome == STOP_AFTER_T1 and not t.reached_t2
    assert [f.kind for f in t.fills] == ["entry", "t1", "stop"] and t.fills[-1].pips == 5


@BOTH
def test_no_booking_at_plus10(side):
    t = sim(side, [(0, 6, 0, 6), (6, 11, 6, 10), (10, 10, 5, 5)])
    assert all(f.pips != 10 for f in t.fills) and [f.kind for f in t.fills] == ["entry", "t1", "stop"]


@BOTH
def test_allocations_are_of_the_original_position(side):
    for rows in ([(0, 6, 0, 6), (6, 16, 6, 16), (16, 16, 0, 1)], [(0, 6, 0, 6), (6, 7, 5, 6)],
                 [(0, 3, -100, -50)], [(0, 6, 0, 6), (6, 16, 6, 16), (16, 17, 9, 9)]):
        t = sim(side, rows, ema_pips=10)
        assert sum(f.share for f in t.fills if f.kind != "entry") == 1, rows


# --- EMA5 runner exit ------------------------------------------------------------------------------------------------


@BOTH
def test_ema_exit_of_the_remaining_50_percent(side):
    t = sim(side, [(0, 6, 0, 6), (6, 16, 6, 16), (16, 17, 9, 9)], ema_pips=10)
    assert t.outcome == EMA_EXIT and t.fills[-1].kind == "ema" and t.fills[-1].share == D("0.50")
    assert t.gross_pips == D("9.00")  # 1.5 + 3 + 0.5*9; the 1m close +9 is below the live EMA5 (+9.67)


@BOTH
def test_ema_cross_does_not_close_before_plus15(side):
    t = sim(side, [(0, 3, -5, -4), (-4, 6, -4, 4), (4, 7, 4, 4), (4, 4, -1, -1)], ema_pips=10)
    assert t.outcome == STOP_AFTER_T1  # closes far below EMA5 before +15 never exit; the +5 stop does


@BOTH
def test_live_ema_equal_is_not_an_adverse_cross(side):
    t = sim(side, [(0, 6, 0, 6), (6, 16, 6, 16), (16, 16, 10, 10), (10, 10, -1, -1)], ema_pips=10)
    assert t.outcome == STOP_AFTER_T2  # close == EMA5 -> live EMA5 == close: not a cross


@BOTH
def test_ema_exit_inactive_when_ema_unknown_marks_data_gap(side):
    minutes = bars(side, [(0, 6, 0, 6), (6, 16, 6, 16)])
    t = simulate_trade(side, T0, E, minutes, lambda t: None, T0 + MINUTE, BASELINE)
    assert t.outcome == DATA_GAP and not t.resolved


# --- event order inside one 1m bar ------------------------------------------------------------------------------------


@BOTH
def test_same_bar_stop_and_target_is_adverse_first(side):
    t = sim(side, [(0, 6, -101, 0)])
    assert t.outcome == STOP_BEFORE_T1 and t.gross_pips == D(-100) and not t.reached_t1
    assert len(t.ambiguities) == 1 and t.ambiguities[0].startswith(f"{T0:%Y-%m-%d %H:%M} stop")


@BOTH
def test_jump_through_plus5_and_plus15_in_one_bar(side):
    t = sim(side, [(0, 20, 0, 18), (18, 18, -1, -1)])
    assert [f.kind for f in t.fills] == ["entry", "t1", "t2", "stop"] and t.outcome == STOP_AFTER_T2
    assert t.gross_pips == D("4.50")


@BOTH
def test_moved_stop_baseline_from_next_bar_vs_pessimistic_same_bar(side):
    rows = [(0, 6, 0, 6), (6, 16, 6, 16), (16, 16, 0, 1)]
    base = sim(side, rows)
    pess = sim(side, rows, mode=PESSIMISTIC)
    assert base.outcome == STOP_AFTER_T2 and base.gross_pips == D("4.50")
    assert pess.outcome == STOP_AFTER_T1 and pess.gross_pips == D("5.00")  # the +5 stop taken inside the booking bar
    assert pess.exit_at == T0 + MINUTE and any("moved stop" in a for a in base.ambiguities + pess.ambiguities)


@BOTH
def test_stop_already_passed_when_active_fills_at_the_open(side):
    t = sim(side, [(0, 6, 0, 6), (3, 4, 2, 3)])
    assert t.outcome == STOP_AFTER_T1 and t.stop_through_open
    assert t.fills[-1].pips == 3 and t.gross_pips == D("3.60")  # 0.3*5 + 0.7*3


# --- unresolved trades -------------------------------------------------------------------------------------------------


@BOTH
def test_open_at_end_of_data(side):
    t = sim(side, [(0, 6, 0, 6), (6, 8, 6, 7)])
    assert t.outcome == OPEN_AT_END and not t.resolved
    assert t.realized_pips == D("1.50") and t.gross_pips == D("1.50") + D("0.70") * 7


@BOTH
def test_data_gap_during_trade(side):
    t = sim(side, [(0, 3, -1, 1), (1, 2, 0, 1), (1, 2, 0, 1)], skip=(1,))
    assert t.outcome == DATA_GAP and not t.resolved


def test_mfe_and_mae():
    t = sim("BUY", [(0, 4, -30, -20), (-20, 3, -100, -90)])
    assert (t.mfe_pips, t.mae_pips) == (D(4), D(-100))


# --- fees and P&L --------------------------------------------------------------------------------------------------------


def test_fee_on_entry_and_every_exit_fill():
    t = sim("BUY", [(0, 6, 0, 6), (6, 16, 6, 16), (16, 16, 0, 1)])
    fee = D("0.01")  # % of notional per fill
    expected = (fee / 100 * E * 1 + fee / 100 * (E + D("0.05")) * D("0.30") + fee / 100 * (E + D("0.15")) * D("0.20")
                + fee / 100 * E * D("0.50")) / P
    assert t.fee_pips(fee) == expected
    assert t.fee_pips(D(0)) == 0


def test_report_gross_by_default_net_only_with_fee_inr_only_with_qty_and_rate():
    from bots.xau_screenshot.backtest.report import report_text
    from bots.xau_screenshot.backtest.run import Result

    r = Result(BASELINE, trades=[sim("BUY", [(0, 3, -100, -50)])], signals={"BUY": 1, "SELL": 0},
               evaluated=1, first_candle=T0, last_candle=T0)
    plain = report_text(r, [])
    assert "Gross pips: total -100.0" in plain and "Net pips" not in plain and "INR" not in plain
    assert "Completed: 1/1 (100.0%)" in plain and "initial stop before +5: 1/1 (100.0%)" in plain
    full = report_text(r, [], fee_pct=D("0.01"), qty=D(1), usdt_inr=D(88))
    assert "Net pips (fee 0.01% per fill)" in full and "INR at 88/USDT" in full
    assert "INR" not in report_text(r, [], usdt_inr=D(88))  # a rate alone is not enough
    assert "does not indicate future results" in plain


# --- one position at a time ---------------------------------------------------------------------------------------------


def _candle(i, price=E):
    return Candle(T0 + BAR * i, price, price, price, price)


def test_signals_while_a_position_is_open_are_counted_and_skipped():
    minutes = bars("BUY", [(0, 2, -2, 1)] * 100 + [(1, 1, -100, -100)] + [(0, 6, 0, 6), (6, 7, 5, 6)],
                   start=T0 + BAR)
    points = [Point(_candle(0), Signal.BUY, E, E), Point(_candle(1), Signal.SELL, E, E),
              Point(_candle(2), Signal.BUY, E, E), Point(_candle(3), Signal.WAIT, E, E),
              Point(_candle(4), None, None, None), Point(_candle(7), Signal.BUY, E, E)]
    r = simulate_all(points, minutes)
    assert r.signals == {"BUY": 3, "SELL": 1} and r.skipped_open == {"BUY": 1, "SELL": 1}
    assert [t.signal_candle for t in r.trades] == [_candle(0).opened_at, _candle(7).opened_at]
    assert r.trades[0].outcome == STOP_BEFORE_T1 and r.waits == 1 and r.not_evaluable == 1


def test_runner_uses_the_last_completed_candle_ema():
    points = [Point(_candle(0), Signal.BUY, E, E + D("0.10")), Point(_candle(1), Signal.WAIT, E, E + D("0.50"))]
    minutes = bars("BUY", [(0, 6, 0, 6), (6, 16, 6, 16)] + [(16, 17, 12, 12)] * 13 + [(12, 12, 12, 12)],
                   start=T0 + BAR)
    t = simulate_all(points, minutes).trades[0]
    assert t.outcome == EMA_EXIT and t.exit_at == T0 + BAR * 2 + MINUTE  # first minute of candle 2 uses candle 1's EMA


# --- replay: engine parity and no look-ahead --------------------------------------------------------------------------


def test_replay_window_is_what_a_live_fetch_holds():
    assert WINDOW == FETCH_BARS - 1 == 299
    for p in sorted(Path(REPO_ROOT / "bots/xau_screenshot/fixtures/market").glob("candles_*.json")):
        r = CandleResponse.from_file(p)
        assert len(split_forming(parse_candles(r.payload), r.fetched_at).completed) == WINDOW


@pytest.mark.parametrize("sid", list(load_scenarios())[::7])
def test_evaluate_window_matches_the_live_pipeline(sid):
    s = load_scenarios()[sid]
    if s.id.endswith("@live"):
        pytest.skip("live state has a real forming close")
    evaluation, snapshot = evaluate_window(s.series.completed, s.series.forming.open)
    live = build_diagnostics(s.series, s.now)
    assert evaluation == live.evaluation and snapshot.completed_ema == live.snapshot.completed_ema


def synthetic_rows(n15=420, seed=7, drift=0):
    rng = random.Random(seed)
    price = D("4000.00")
    start = datetime(2026, 1, 10, 0, 0, tzinfo=CHART_TZ)
    rows1 = []
    for i in range(n15 * 15):
        path = [price]
        for _ in range(3):
            path.append(path[-1] + D(rng.randint(-25 + drift, 25 + drift)) / 100)
        price = path[-1]
        t = start + MINUTE * i
        rows1.append({"time": int(t.timestamp() * 1000), "open": str(path[0]), "high": str(max(path)),
                      "low": str(min(path)), "close": str(path[-1]), "volume": 1})
    rows15 = []
    for k in range(n15):
        g = rows1[k * 15:(k + 1) * 15]
        rows15.append({"time": g[0]["time"], "open": g[0]["open"], "high": str(max(D(x["high"]) for x in g)),
                       "low": str(min(D(x["low"]) for x in g)), "close": g[-1]["close"], "volume": 15})
    return rows15, rows1


def test_replay_equals_the_live_fetch_pipeline_on_long_history():
    rows15, rows1 = synthetic_rows()
    v, candles, _ = validate(rows15, rows1)
    points = {p.candle.opened_at: p for p in replay(candles, v.valid)}
    checked = 0
    for i in range(WINDOW - 1, len(candles) - 1, 9):
        c, nxt = candles[i], candles[i + 1]
        now = c.closes_at + timedelta(seconds=20)
        start = now - timedelta(minutes=15 * FETCH_BARS)
        rows = [r for r in rows15 if start.timestamp() * 1000 <= r["time"] < nxt.opened_at.timestamp() * 1000]
        rows.append({"time": int(nxt.opened_at.timestamp() * 1000), "open": str(nxt.open), "high": str(nxt.open),
                     "low": str(nxt.open), "close": str(nxt.open)})
        live = build_diagnostics(split_forming(parse_candles({"s": "ok", "data": rows}), now), now)
        assert points[c.opened_at].signal == live.evaluation.signal
        assert points[c.opened_at].completed_ema == live.snapshot.completed_ema
        checked += 1
    assert checked >= 10


def test_no_look_ahead():
    rows15, rows1 = synthetic_rows()
    v, candles, _ = validate(rows15, rows1)
    before = replay(candles, v.valid)
    cut = len(candles) - 40
    changed = candles[:cut + 1] + [Candle(candles[cut + 1].opened_at, candles[cut + 1].open, D(9999), D(1), D(5000))] \
        + [Candle(c.opened_at, D(5000), D(5001), D(4999), D(5000)) for c in candles[cut + 2:]]
    after = replay(changed, {c.opened_at for c in changed})
    assert [(p.signal, p.entry_price, p.completed_ema) for p in after[:cut - WINDOW + 2]] == \
           [(p.signal, p.entry_price, p.completed_ema) for p in before[:cut - WINDOW + 2]]


def test_replay_marks_windows_with_invalid_data():
    rows15, rows1 = synthetic_rows(n15=320)
    v, candles, _ = validate(rows15, rows1)
    bad = candles[310].opened_at
    points = replay(candles, v.valid - {bad})
    for p in points:
        i = candles.index(p.candle)
        touches = i - WINDOW + 1 <= 310 <= i + 1
        assert (p.signal is None) == touches


# --- data validation -----------------------------------------------------------------------------------------------------


def test_validation_detects_every_defect():
    rows15, rows1 = synthetic_rows(n15=6)
    rows1 = list(rows1)
    rows1.append(dict(rows1[3]))  # identical duplicate
    rows1.append(dict(rows1[20], close="1"))  # conflicting duplicate (also inconsistent OHLC)
    rows1.append({"time": rows1[0]["time"] + 30_000, "open": "1", "high": "1", "low": "1", "close": "1"})  # misaligned
    rows1.append({"time": "x"})  # malformed
    del rows1[40]  # gap inside the third 15m bar
    rows15 = [dict(r) for r in rows15]
    rows15[4]["high"] = str(D(rows15[4]["high"]) + 1)  # parity mismatch with its 1m bars
    v, candles, minutes = validate(rows15, rows1)
    c1 = v.check_1m
    assert c1.duplicates == 1 and len(c1.misaligned) == 1 and len(c1.malformed) == 1
    assert len(c1.conflicting) + len(c1.inconsistent) >= 1 and c1.gaps
    starts = [c.opened_at for c in candles]
    assert starts[1] in v.incomplete_minutes and starts[2] in v.incomplete_minutes  # bars 20 and 40 removed
    assert starts[4] in v.parity_mismatched
    assert v.valid == {starts[0], starts[3], starts[5]}
    assert [n for _, _, n in v.spans] == [1, 1, 1]


def test_clean_history_is_fully_valid():
    rows15, rows1 = synthetic_rows(n15=40)
    v, candles, minutes = validate(rows15, rows1)
    assert len(v.valid) == 40 and v.parity_checked == 40 and not v.parity_mismatched and len(minutes) == 600
    assert v.spans == [(candles[0].opened_at, candles[-1].opened_at, 40)]


def test_bars_still_forming_at_download_are_dropped():
    rows15, rows1 = synthetic_rows(n15=4)
    last15 = datetime.fromtimestamp(rows15[-1]["time"] / 1000, CHART_TZ)
    as_of = last15 + timedelta(minutes=7)  # the last 15m bar and its minutes after 7 are still forming
    v, candles, minutes = validate(rows15, rows1, as_of)
    assert v.check_15m.unfinished == 1 and v.check_1m.unfinished == 8
    assert candles[-1].opened_at == last15 - BAR and max(minutes) == last15 + timedelta(minutes=6)
    assert len(v.valid) == 3 and not v.incomplete_minutes


def test_fetch_rows_pages_and_skips_empty_pages():
    calls = []

    def fake(resolution, start, end):
        calls.append((start, end))
        return {"s": "no_data"} if len(calls) == 1 else {"s": "ok", "data": [{"time": len(calls)}]}

    start = datetime(2026, 1, 1, tzinfo=CHART_TZ)
    rows = fetch_rows("1", start, start + timedelta(minutes=25_000), get=fake, pause=0)
    assert len(calls) == 3 and rows == [{"time": 2}, {"time": 3}] and calls[-1][1] == start + timedelta(minutes=25_000)
    with pytest.raises(HistoryError):
        fetch_rows("1", start, start + MINUTE, get=lambda *a: {"s": "error"}, pause=0)


# --- isolation from the live coach -----------------------------------------------------------------------------------------


def test_backtest_package_does_not_import_the_live_coach():
    package = Path(backtest_pkg.__file__).parent
    for path in package.glob("*.py"):
        tree = ast.parse(path.read_text(encoding="utf-8"))
        names = {n.module for n in ast.walk(tree) if isinstance(n, ast.ImportFrom)} | \
                {a.name for n in ast.walk(tree) if isinstance(n, ast.Import) for a in n.names}
        assert not any(name and "coach" in name for name in names), path.name
        docstrings = {id(n.body[0].value) for n in ast.walk(tree)
                      if isinstance(n, (ast.Module, ast.FunctionDef, ast.ClassDef)) and n.body
                      and isinstance(n.body[0], ast.Expr) and isinstance(n.body[0].value, ast.Constant)}
        strings = [n.value for n in ast.walk(tree) if isinstance(n, ast.Constant) and isinstance(n.value, str)
                   and id(n) not in docstrings]
        assert not any("auto_state" in s for s in strings), path.name
        source = path.read_text(encoding="utf-8")
        assert "LIVE_LOG.open" not in source and "LIVE_LOG.write" not in source, path.name


def _coach_files():
    folder = REPO_ROOT / "storage" / "bot-coach"
    return {p.name: (hashlib.sha256(p.read_bytes()).hexdigest(), p.stat().st_mtime_ns)
            for p in sorted(folder.glob("*")) if p.is_file()} if folder.exists() else {}


def test_end_to_end_run_leaves_live_coach_files_untouched(tmp_path):
    rows15, rows1 = synthetic_rows(n15=360, seed=3, drift=2)
    for name, rows in (("xau_usdt_15m.json", rows15), ("xau_usdt_1m.json", rows1)):
        (tmp_path / name).write_text(json.dumps({"from": "2026-01-10T00:00:00+05:30", "to": "2026-10-10T00:00:00+05:30",
                                                 "downloaded_at": "2026-10-10T00:00:00", "rows": rows}),
                                     encoding="utf-8")
    before = _coach_files()
    out = []
    assert cli.main(["run", "--cache", str(tmp_path), "--out", str(tmp_path / "rep")], out=out.append) == 0
    assert _coach_files() == before
    assert sorted(p.name for p in (tmp_path / "rep").iterdir()) == [
        "report_baseline.txt", "report_pessimistic.txt", "trades_baseline.csv", "trades_pessimistic.csv"]
    text = "\n".join(out)
    assert "1m->15m parity: 360 bars checked, 0 mismatched" in text and "BUY\n  Engine BUY signals:" in text
    assert cli.main(["parity", "--cache", str(tmp_path)], out=out.append) == 0
    assert _coach_files() == before


def test_report_separates_the_two_ambiguities_and_entry_minute_exits():
    from bots.xau_screenshot.backtest.report import report_text
    from bots.xau_screenshot.backtest.run import Result

    same_bar = sim("BUY", [(0, 6, -101, 0)])  # stop and +5 in one bar, decided in the entry minute
    moved = sim("BUY", [(0, 6, 0, 6), (6, 7, 5, 6)])  # moved +5 stop traded in its booking bar
    r = Result(BASELINE, trades=[same_bar, moved], signals={"BUY": 2, "SELL": 0}, evaluated=2,
               first_candle=T0, last_candle=T0)
    text = report_text(r, [])
    assert "stop and target touched in the same 1m bar (adverse-first applied): 1/2 (50.0%)" in text
    assert "moved stop also traded in its booking 1m bar: 1/2 (50.0%)" in text
    assert "exited within the entry 1m bar: 1/2 (50.0%)" in text
