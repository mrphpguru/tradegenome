"""Ladder Backtest (Option A): the Trade Simulator's canonical engine over every historical signal.

Parity: identical signal / configuration / candles through (1) the simulator path (`coach.simulator`) and (2) the
Ladder Backtest path (`backtest.ladder_backtest`) give identical engine snapshots — every field of every snapshot
(entries, fills, stops, bookings, P&L, events, ambiguity, status) — and both reach the engine through the one door
`ladder_inputs.run_signal`.
"""
import ast
import csv
import hashlib
import json
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path

import pytest

import bots.xau_screenshot.backtest.ladder_inputs as ladder_inputs
from bots.xau_screenshot.backtest import ladder_backtest as lb
from bots.xau_screenshot.backtest.cli import main as cli_main
from bots.xau_screenshot.backtest.history import Bar, SeriesCheck, Validation, validate
from bots.xau_screenshot.backtest.ladder import (
    CLOSE_ALL,
    CLOSED,
    FIXED,
    INCOMPLETE,
    LIMIT,
    MANUAL,
    STRUCTURAL,
    TRAIL,
    WIDER,
    StopPolicyError,
    horizon,
)
from bots.xau_screenshot.backtest.ladder_backtest import (
    END_CLOSED,
    END_DATA,
    END_HORIZON,
    END_INCOMPLETE,
    LadderConfig,
    LadderData,
    prepare,
    run_points,
)
from bots.xau_screenshot.backtest.ladder_inputs import verified_minutes
from bots.xau_screenshot.backtest.ladder_report import CSV_COLUMNS, NOT_COMPARABLE, report_text, write_trades_csv
from bots.xau_screenshot.backtest.replay import Point
from bots.xau_screenshot.coach import simulator
from bots.xau_screenshot.coach.simulator import SimulationData, from_backtest_trade, from_data, run_simulation
from bots.xau_screenshot.config import CHART_TZ, REPO_ROOT
from bots.xau_screenshot.market_data.candles import BAR, Candle
from bots.xau_screenshot.models import Signal
from bots.xau_screenshot.rulebook import V1, RulebookStore
from bots.xau_screenshot.rulebook.store import parse_document

from test_xau_candle_inspector import Endpoint, market

D = Decimal
MIN = timedelta(minutes=1)
SIGNAL = datetime(2026, 3, 2, 10, 0, tzinfo=CHART_TZ)
ENTRY_AT = SIGNAL + BAR
BOTH = pytest.mark.parametrize("side", ["BUY", "SELL"])
HORIZON = horizon(V1)  # rulebook v1.0: 14 days
CONFIGS = [LadderConfig(p, t) for p in (FIXED, STRUCTURAL, WIDER) for t in (CLOSE_ALL, TRAIL)]


@pytest.fixture(autouse=True)
def fresh_caches():
    simulator.clear_caches()
    yield
    simulator.clear_caches()


# --- crafted markets: rows in FAVOURABLE points from E1 = s: (open, best, worst, close) ----------------------------------


def build(side, s, rows):
    def px(f):
        return s - D(str(f)) if side == "SELL" else s + D(str(f))

    rows = list(rows)
    while len(rows) % 15:
        last = rows[-1][3]
        rows.append((last, last, last, last))
    minutes, candles = {}, []
    for i, (o, best, worst, c) in enumerate(rows):
        t = ENTRY_AT + MIN * i
        hi, lo = (px(worst), px(best)) if side == "SELL" else (px(best), px(worst))
        minutes[t] = Bar(t, px(o), hi, lo, px(c))
    for k in range(len(rows) // 15):
        g = [minutes[ENTRY_AT + MIN * (k * 15 + m)] for m in range(15)]
        candles.append(Candle(g[0].opened_at, g[0].open, max(b.high for b in g), min(b.low for b in g), g[-1].close))
    return Candle(SIGNAL, s, s, s, s), candles, minutes, px


def both_paths(side, rows, s=D("4000.00"), structural=None, policy=FIXED, tp2=CLOSE_ALL, ema=None, drop=()):
    """The same crafted signal through the Ladder Backtest and through the simulator. Returns (trade, snapshots)."""
    signal, candles, minutes, px = build(side, s, rows)
    emas = {} if ema is None else {c.opened_at: px(e) for c, e in zip(candles, ema)}
    valid = {c.opened_at for c in candles} - {ENTRY_AT + BAR * k for k in drop}
    v = Validation(SeriesCheck("15"), SeriesCheck("1"), valid=valid)
    verified = verified_minutes(minutes, valid)
    data = LadderData([signal, *candles], v, verified, [Point(signal, Signal(side), s, None, structural)], emas, "test")
    result = run_points(data, LadderConfig(policy, tp2))
    sim = from_data(SimulationData(side, signal, ENTRY_AT, s, structural, candles, verified, emas, [signal], ENTRY_AT,
                                   ENTRY_AT + HORIZON, "test", []))
    snaps = sim.snapshots(tp2, policy)
    if not result.trades:
        return None, snaps
    (trade,) = result.trades
    assert trade.snapshots() == snaps and trade.final == snaps[-1]  # every field of every snapshot
    return trade, snaps


TP_ROWS = ([(0, 0, -3.5, -3.5)] + [(-3.5, 6, -3.5, 5.6)] + [(5.6, 6, 5.6, 6)] * 13  # E2 fills, +5
           + [(6, 11, 6, 10.6)] + [(10.6, 11, 10.6, 11)] * 14  # TP1
           + [(11, 16, 11, 15.6)] + [(15.6, 16, 15.6, 16)] * 14  # TP2
           + [(16, 17, 15, 16)] * 15 + [(16, 16, 9, 9)] * 15)  # trail: closes across EMA5 in candle 5
TP_EMA = [0, 4, 8, 12, 12, 10]


# --- the engine is shared, not copied ------------------------------------------------------------------------------------


def test_only_the_shared_door_calls_the_engine():
    """No module except ladder_inputs imports the engine's simulate(); nobody else defines ladder rules."""
    root = Path(lb.__file__).parents[1]
    callers = []
    for path in [*root.glob("backtest/*.py"), *root.glob("coach/*.py")]:
        tree = ast.parse(path.read_text(encoding="utf-8"))
        for n in ast.walk(tree):
            if isinstance(n, ast.ImportFrom) and n.module and n.module.endswith("backtest.ladder"):
                if any(a.name in ("simulate", "_Sim") for a in n.names):
                    callers.append(path.name)
    assert callers == ["ladder_inputs.py"]
    for name in ("ladder_backtest.py", "ladder_report.py"):
        tree = ast.parse((root / "backtest" / name).read_text(encoding="utf-8"))
        defined = {n.name for n in ast.walk(tree) if isinstance(n, (ast.FunctionDef, ast.ClassDef))}
        assert not defined & {"minute", "candle_close", "plan_stop", "book_qty", "_Sim", "simulate"}


def test_both_paths_go_through_the_same_engine_call(monkeypatch, world, tmp_path):
    endpoint, now, data, result = world
    calls = []
    real = ladder_inputs.simulate

    def spy(*args, **kw):
        calls.append(args[0])
        return real(*args, **kw)

    monkeypatch.setattr(ladder_inputs, "simulate", spy)
    trade = result.trades[0]
    assert trade.snapshots()  # the backtest path
    n = len(calls)
    run_simulation(trade.signal_open, get=fresh(endpoint), now=now, cache_dir=tmp_path).snapshots(CLOSE_ALL)
    assert n == 1 and len(calls) > n  # the simulator path, through the same door


# --- end-to-end parity on raw rows (both paths load, validate and replay the same data) ---------------------------------


def fresh(endpoint):
    return Endpoint(endpoint.rows["15"], endpoint.rows["1"])


def _world(drift):
    endpoint, first = market(3, drift)
    now = first + BAR * 372 + timedelta(minutes=7)
    data = prepare(endpoint.rows["15"], endpoint.rows["1"], as_of=now, source="synthetic")
    return endpoint, now, data, run_points(data, LadderConfig())


@pytest.fixture(scope="module")
def world():
    return _world(2)  # rising market: BUY signals


@pytest.fixture(scope="module")
def sell_world():
    return _world(-2)  # falling market: SELL signals


@pytest.mark.parametrize("side", ["BUY", "SELL"])
@pytest.mark.parametrize("config", CONFIGS, ids=lambda c: c.slug)
def test_every_trade_equals_the_simulator_replay_of_its_signal(request, tmp_path, config, side):
    endpoint, now, data, _ = request.getfixturevalue("world" if side == "BUY" else "sell_world")
    result = run_points(data, config)
    assert result.trades and {t.side for t in result.trades} == {side}
    for trade in result.trades:
        run = run_simulation(trade.signal_open, get=fresh(endpoint), now=now, cache_dir=tmp_path)
        assert (run.data.side, run.data.entry_price, run.data.structural) == \
            (trade.side, trade.input.entry_price, trade.input.structural)
        assert run.snapshots(config.tp2, config.policy) == trade.snapshots()
        assert run.snapshots(config.tp2, config.policy)[-1] == trade.final
    for side, n in result.refused.items():  # a refused signal is refused by the simulator too, never replaced
        assert n == 0 or config.policy != FIXED


def test_failed_parity_minutes_are_never_processed_and_no_exit_is_invented(world, tmp_path, monkeypatch):
    endpoint, now, data, result = world
    trade = next(t for t in result.trades if t.steps >= 2)  # still open when its second candle starts
    bad = trade.entry_at + BAR  # the trade's second candle fails 1m→15m parity
    bad_ms = int((bad + MIN * 4).timestamp() * 1000)
    rows1 = [dict(r, high=str(D(r["high"]) + 50)) if r["time"] == bad_ms else r for r in endpoint.rows["1"]]
    seen = []
    real = ladder_inputs.simulate
    monkeypatch.setattr(ladder_inputs, "simulate", lambda *a, **k: seen.append(a[6]) or real(*a, **k))
    broken = prepare(endpoint.rows["15"], rows1, as_of=now)
    assert bad not in broken.validation.valid and bad in {c.opened_at for c in broken.candles}
    again = next(t for t in run_points(broken, LadderConfig()).trades if t.signal_open == trade.signal_open)
    assert all(ladder_inputs.bar_open(t) != bad for m in seen for t in m)  # never processed
    assert again.end == END_INCOMPLETE and again.final.status == INCOMPLETE
    assert all(s.candle_open < bad for s in again.snapshots()[1:])  # nothing replayed at or after it
    assert again.final.closed_by == "" and again.exit_reason == "" and again.exit_at is None
    assert again.final.events[-1].text.startswith("Unverified one-minute data")
    # the legacy Phase 1 data policy is unchanged and documented: it still sees that candle's clean minutes
    _, _, legacy_minutes = validate(endpoint.rows["15"], rows1, now)
    assert any(ladder_inputs.bar_open(t) == bad for t in legacy_minutes)
    run = run_simulation(trade.signal_open, get=Endpoint(endpoint.rows["15"], rows1), now=now, cache_dir=tmp_path)
    assert run.snapshots(CLOSE_ALL) == again.snapshots()  # the simulator stops at the same candle


# --- crafted rule cases through both paths (BUY and SELL) ------------------------------------------------------------------


@BOTH
def test_ref_4197_76_default_fixed_stop_in_both_paths(side):
    trade, snaps = both_paths(side, [(0, 1, -1, 0)] * 15, s=D("4197.76"), structural=D("4195.64") if side == "BUY"
                              else D("4199.88"))
    assert snaps[0].active_stop == (D("4187.76") if side == "BUY" else D("4207.76"))
    assert trade.final.stop_plan.policy == FIXED and trade.final.stop_plan.distance == D("10.00")
    assert [e.price for e in snaps[0].entries] == ([D("4197.76"), D("4194.76"), D("4191.76")] if side == "BUY" else
                                                   [D("4197.76"), D("4200.76"), D("4203.76")])


@BOTH
def test_ladder_fills_and_initial_stop_for_the_whole_position(side):
    trade, snaps = both_paths(side, [(0, 0, -6.5, -6.5), (-6.5, -6.5, -10, -10)])
    f = trade.final
    assert [(e.status, e.filled_at, e.fill_price, e.qty) for e in f.entries] == [
        ("filled", ENTRY_AT, e.price, D("0.30")) for e in f.entries]
    assert f.status == CLOSED and trade.exit_reason == "Initial stop" and f.realized == D("-6.30")
    assert trade.exit_at == ENTRY_AT + MIN * 2 and not trade.gap_fill


@BOTH
def test_gap_through_the_stop_fills_at_the_open(side):
    trade, _ = both_paths(side, [(0, 0, 0, 0), (-11, -11, -11, -11)])
    assert trade.gap_fill and trade.exit_reason == "Initial stop"
    assert trade.final.realized == D("-7.20")  # E1-E3 closed at the -11 open: (11 + 8 + 5) x 0.30, beyond the -6.30 stop


@BOTH
@pytest.mark.parametrize("tp2", [CLOSE_ALL, TRAIL])
def test_bookings_tp2_and_trail_exit(side, tp2):
    trade, snaps = both_paths(side, TP_ROWS, tp2=tp2, ema=TP_EMA)
    books = [e for e in trade.final.events if e.kind == "book"]
    assert len(books) == 2 and all(m.done for m in trade.final.milestones)
    assert trade.exit_reason == ("TP2 Close All" if tp2 == CLOSE_ALL else "Trail EMA5 exit")
    assert trade.final.open_qty == 0 and trade.final.unrealized == 0
    tp2_at = next(i for i, s in enumerate(snaps) if s.milestones[2].done)
    other = both_paths(side, TP_ROWS, tp2=TRAIL if tp2 == CLOSE_ALL else CLOSE_ALL, ema=TP_EMA)[1]
    assert snaps[:tp2_at] == other[:tp2_at]  # identical until TP2


@BOTH
def test_structural_policy_cancels_entries_beyond_the_stop_in_both_paths(side):
    s = D("4000.00")
    structural = s - 4 if side == "BUY" else s + 4
    trade, snaps = both_paths(side, [(0, 1, -1, 0)], structural=structural, policy=STRUCTURAL)
    assert [e.status for e in snaps[0].entries] == ["pending", "pending", "cancelled"]
    assert trade.final.active_stop == structural


@BOTH
def test_a_policy_that_cannot_apply_is_refused_by_both_paths(side):
    with pytest.raises(StopPolicyError):
        both_paths(side, [(0, 1, -1, 0)], structural=None, policy=STRUCTURAL)  # the simulator path raises
    signal, candles, minutes, _ = build(side, D("4000.00"), [(0, 1, -1, 0)])
    valid = {c.opened_at for c in candles}
    data = LadderData([signal, *candles], Validation(SeriesCheck("15"), SeriesCheck("1"), valid=valid),
                      verified_minutes(minutes, valid), [Point(signal, Signal(side), D("4000.00"), None, None)], {}, "t")
    for policy in (STRUCTURAL, WIDER):
        result = run_points(data, LadderConfig(policy))
        assert result.trades == [] and result.refused[side] == 1  # counted, never replaced by the fixed stop
        assert result.refused_reasons == {"structural stop missing": 1}


@BOTH
def test_ambiguous_minute_is_flagged_identically(side):
    trade, _ = both_paths(side, [(0, 6, -10.5, 0)])
    assert trade.final.ambiguous == 1 and trade.exit_reason == "Initial stop"
    assert any(e.ambiguous and "stop assumed first" in e.text for e in trade.final.events)


@BOTH
def test_incomplete_history_ends_without_an_exit(side):
    trade, snaps = both_paths(side, [(0, 1, -1, 0)] * 60, drop=(2,))
    assert trade.end == END_INCOMPLETE and trade.final.status == INCOMPLETE and trade.exit_at is None
    assert snaps[-1].candle_open < ENTRY_AT + BAR * 2 and trade.final.realized == 0


@BOTH
def test_still_open_at_end_of_data_and_at_the_14_day_limit(side):
    trade, _ = both_paths(side, [(0, 1, -1, 0)] * 45)
    assert trade.end == END_DATA and trade.final.status == LIMIT and trade.final.unrealized == 0
    n = int(HORIZON / MIN) + 30
    trade, snaps = both_paths(side, [(0, 1, -1, 0)] * n)
    assert trade.end == END_HORIZON and trade.final.events[-1].text.startswith("14-day replay limit")
    assert len(trade.input.candles) == HORIZON / BAR and lb._busy_until(trade) == ENTRY_AT + HORIZON


def test_one_position_at_a_time(world):
    _, _, data, result = world
    signals = sum(result.signals.values())
    assert signals == len(result.trades) + sum(result.skipped_open.values()) + sum(result.refused.values())
    for a, b in zip(result.trades, result.trades[1:]):
        assert a.end == END_CLOSED and a.exit_at <= b.signal_open + BAR + timedelta(seconds=20)


def test_config_validation():
    with pytest.raises(ValueError, match="per signal"):
        LadderConfig(MANUAL)
    with pytest.raises(ValueError, match="TP2"):
        LadderConfig(FIXED, "half")
    assert LadderConfig().label_for(V1) == "Stop policy Fixed 10.00 · TP2 Close All"


# --- deterministic replay of a backtest trade in the simulator panel ------------------------------------------------------


@pytest.fixture
def root():
    tk = pytest.importorskip("tkinter")
    try:
        r = tk.Tk()
    except tk.TclError:
        pytest.skip("no display")
    r.withdraw()
    yield r
    r.destroy()


def test_a_backtest_trade_opens_in_the_simulator_and_replays_deterministically(root, world, tmp_path):
    from test_xau_history_mode import cockpit

    endpoint, now, data, _ = world
    win, _ = cockpit(root, _history_world(endpoint, now), tmp_path)
    result = run_points(data, LadderConfig(WIDER, TRAIL))
    trade = max(result.trades, key=lambda t: t.steps)
    panel = win.open_ladder_trade(trade, data, wait=True)
    assert win.mode == "simulator" and panel is not None
    assert (panel.policy.get(), panel.mode.get()) == (WIDER, TRAIL)
    expected = trade.snapshots()
    assert panel.snapshots() == expected and "Ladder Backtest trade" in panel.quality.cget("text")
    for k in range(len(expected)):
        panel.reset()
        for _ in range(k):
            panel.next_button.invoke()
        assert panel.current() == expected[k]
    for k in range(len(expected) - 1, -1, -1):
        assert panel.current() == expected[k]
        panel.prev_button.invoke()


def _history_world(endpoint, now):
    from test_xau_candle_inspector import history_at

    return endpoint, now, history_at(endpoint, now)


# --- the window ------------------------------------------------------------------------------------------------------------


def test_window_runs_reports_exports_and_inspects(root, world, tmp_path):
    from bots.xau_screenshot.coach.ladder_backtest_view import LadderBacktestWindow

    _, _, data, _ = world
    opened, saved = [], tmp_path / "out.csv"
    w = LadderBacktestWindow(root, preparer=lambda progress, version: data, ask_save=lambda **k: str(saved),
                             on_inspect=lambda t, d: opened.append((t, d)))
    assert w.policy.get() == FIXED and w.tp2.get() == CLOSE_ALL and w.download_button.cget("state") == "disabled"
    w.run(wait=True)
    text = w.report.get("1.0", "end")
    assert NOT_COMPARABLE in text and "Stop policy: Fixed 10.00 (fixed) · TP2: Close All" in text
    assert len(w.table.get_children()) == len(w.result.trades) and w.status.cget("text").startswith("Rules v1.0 · Stop policy")
    w.table.selection_set("0")
    w.open_selected()
    assert opened == [(w.result.trades[0], data)]
    assert w.download() == str(saved)
    assert len(list(csv.DictReader(saved.open(encoding="utf-8")))) == len(w.result.trades)
    w.policy_buttons[WIDER].invoke()
    assert "not run yet" in w.status.cget("text")
    w.run(wait=True)
    assert w.result.config == LadderConfig(WIDER)
    assert set(w.results) == {(V1.hash, LadderConfig()), (V1.hash, LadderConfig(WIDER))}  # keyed by the rule set
    w.close()


def test_window_runs_off_the_ui_thread_and_shows_errors(root, world):
    import threading
    import time

    from bots.xau_screenshot.coach.ladder_backtest_view import LadderBacktestWindow

    _, _, data, _ = world
    gate = threading.Event()

    def slow(progress, version):
        progress("Replaying the six-rule engine", 5, 10)
        gate.wait(5)
        return data

    w = LadderBacktestWindow(root, preparer=slow)
    t0 = time.monotonic()
    w.run()
    assert time.monotonic() - t0 < 0.5 and w.running
    end = time.monotonic() + 5
    while time.monotonic() < end and "5 / 10" not in w.status.cget("text"):
        root.update()
        time.sleep(0.01)
    assert "Replaying the six-rule engine… 5 / 10" in w.status.cget("text")
    gate.set()
    while time.monotonic() < end and w.result is None:
        root.update()
        time.sleep(0.01)
    assert w.result is not None and not w.running
    w2 = LadderBacktestWindow(root, preparer=lambda p, v: (_ for _ in ()).throw(OSError("No cached history")))
    w2.run(wait=True)
    assert w2.status.cget("text") == "Ladder Backtest failed: No cached history" and w2.result is None


# --- report, CSV, CLI -----------------------------------------------------------------------------------------------------


def test_report_lists_configuration_assumptions_and_outcomes(world):
    _, _, data, result = world
    text = report_text(result)
    for needle in ("LADDER BACKTEST", NOT_COMPARABLE, "Engine: backtest/ladder.py", "Stop policy: Fixed 10.00",
                   "Replay limit: 14 days", "only 1-minute bars inside fully verified 15-minute candles",
                   "USDT and INR are not reported", "point-lots", "Exit reasons", "skipped while a trade", "refused by the stop",
                   "E2: filled", "Ambiguous 1-minute candles", "incomplete — data gap"):
        assert needle in text, needle
    assert f"ALL: {len(result.trades)} trades simulated" in text


def test_csv_rows_come_from_the_engine_snapshots(world, tmp_path):
    _, _, data, result = world
    path = write_trades_csv(result.trades, tmp_path / "t.csv")
    rows = list(csv.DictReader(path.open(encoding="utf-8")))
    assert list(rows[0]) == CSV_COLUMNS and len(rows) == len(result.trades)
    for row, t in zip(rows, result.trades):
        assert D(row["realized"]) == t.final.realized and row["e1_status"] == t.final.entries[0].status
        assert row["initial_stop"] == str(t.final.stop_plan.selected) and row["end"] == t.end


def test_cli_ladder_reads_the_cache_and_writes_only_its_reports(world, tmp_path):
    endpoint, now, _, _ = world
    for res, name in (("15", "xau_usdt_15m.json"), ("1", "xau_usdt_1m.json")):
        (tmp_path / name).write_text(json.dumps({"from": now.isoformat(), "to": now.isoformat(),
                                                 "downloaded_at": now.isoformat(), "rows": endpoint.rows[res]}),
                                     encoding="utf-8")
    folder = REPO_ROOT / "storage" / "bot-coach"
    before = {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in folder.glob("*") if p.is_file()} \
        if folder.exists() else {}
    lines = []
    assert cli_main(["ladder", "--cache", str(tmp_path), "--out", str(tmp_path / "r")], out=lines.append) == 0
    names = sorted(p.name for p in (tmp_path / "r").iterdir())
    assert names == ["ladder_journey_fixed_close_all.txt", "ladder_journey_fixed_trail.txt",
                     "ladder_report_fixed_close_all.txt", "ladder_report_fixed_trail.txt",
                     "ladder_trades_fixed_close_all.csv", "ladder_trades_fixed_trail.csv", "rules_v1.0.json"]
    assert any("LADDER BACKTEST" in line for line in lines) and lines[0] == f"Rule set: v1.0 · {V1.hash} (built-in)"
    # the full immutable snapshot of the rules the run used, importable and hash-checked
    doc, rules = parse_document(json.loads((tmp_path / "r" / "rules_v1.0.json").read_text(encoding="utf-8")))
    assert rules == V1 and doc["id"] == "v1.0"
    rows = list(csv.DictReader((tmp_path / "r" / "ladder_trades_fixed_close_all.csv").open(encoding="utf-8")))
    assert rows and {(r["rule_set"], r["rule_hash"]) for r in rows} == {("v1.0", V1.hash)}
    text = (tmp_path / "r" / "ladder_report_fixed_close_all.txt").read_text(encoding="utf-8")
    assert f"Rule set: v1.0 · {V1.hash} (built-in) — full rules in rules_v1.0.json" in text
    after = {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in folder.glob("*") if p.is_file()} \
        if folder.exists() else {}
    assert after == before  # attempts.jsonl / auto_state.json untouched


def _cache(world, tmp_path):
    endpoint, now, _, _ = world
    for res, name in (("15", "xau_usdt_15m.json"), ("1", "xau_usdt_1m.json")):
        (tmp_path / name).write_text(json.dumps({"from": now.isoformat(), "to": now.isoformat(),
                                                 "downloaded_at": now.isoformat(), "rows": endpoint.rows[res]}),
                                     encoding="utf-8")


def test_cli_ladder_uses_the_active_version_or_a_pinned_one(world, tmp_path):
    _cache(world, tmp_path)
    store = RulebookStore()
    v = store.save(V1.with_values(initial_stop=D("12.00")), "wider stop", "v1.0")
    store.activate(v.id)
    lines = []
    assert cli_main(["ladder", "--cache", str(tmp_path), "--out", str(tmp_path / "a"), "--tp2", "close_all"],
                    out=lines.append) == 0
    assert lines[0] == f"Rule set: v1.1 · {v.hash}"
    text = (tmp_path / "a" / "ladder_report_fixed_close_all.txt").read_text(encoding="utf-8")
    assert "Stop policy: Fixed 12.00 (fixed)" in text and (tmp_path / "a" / "rules_v1.1.json").exists()
    pinned = []
    assert cli_main(["ladder", "--cache", str(tmp_path), "--out", str(tmp_path / "b"), "--tp2", "close_all",
                     "--rules", "v1.0"], out=pinned.append) == 0
    assert pinned[0].startswith("Rule set: v1.0") and (tmp_path / "b" / "rules_v1.0.json").exists()
    assert cli_main(["ladder", "--cache", str(tmp_path), "--rules", "v1.9"], out=pinned.append) == 2
    assert "cannot be used" in pinned[-1]


def test_a_written_report_is_unchanged_by_a_later_activation(world, tmp_path):
    _cache(world, tmp_path)
    assert cli_main(["ladder", "--cache", str(tmp_path), "--out", str(tmp_path / "r"), "--tp2", "close_all"],
                    out=lambda _: None) == 0
    before = {f.name: f.read_bytes() for f in (tmp_path / "r").iterdir()}
    store = RulebookStore()
    store.activate(store.save(V1.with_values(m3_points=D("20.00")), "longer TP2", "v1.0").id)
    assert {f.name: f.read_bytes() for f in (tmp_path / "r").iterdir()} == before


def test_ladder_data_and_results_are_pinned_to_one_version(world):
    endpoint, now, _, _ = world
    wide = RulebookStore().save(V1.with_values(min_room=D("1.00")), "room 1.00", "v1.0")
    data = prepare(endpoint.rows["15"], endpoint.rows["1"], now, version=wide)
    result = run_points(data, LadderConfig())
    assert result.version == wide and all(t.rules == wide.rules for t in result.trades)
    canonical = run_points(prepare(endpoint.rows["15"], endpoint.rows["1"], now), LadderConfig())
    assert canonical.version.id == "v1.0"
    assert sum(canonical.signals.values()) <= sum(result.signals.values())  # 10.00 room never allows more signals


# --- exported CSV + its exact rule snapshot ----------------------------------------------------------------------------------


def test_window_csv_export_writes_the_matching_rule_snapshot(root, world, tmp_path):
    from bots.xau_screenshot.coach.ladder_backtest_view import LadderBacktestWindow

    _, _, data, _ = world
    saved = tmp_path / "exports" / "my_trades.csv"
    saved.parent.mkdir()
    (saved.parent / "notes.txt").write_text("unrelated", encoding="utf-8")
    w = LadderBacktestWindow(root, preparer=lambda progress, version: data, ask_save=lambda **k: str(saved))
    w.run(wait=True)
    assert w.download() == str(saved)
    snapshot = saved.parent / "rules_v1.0.json"
    doc, rules = parse_document(json.loads(snapshot.read_text(encoding="utf-8")))
    assert (doc["id"], rules.hash, rules) == (w.result.version.id, w.result.version.hash, w.result.version.rules)
    rows = list(csv.DictReader(saved.open(encoding="utf-8")))
    assert {(r["rule_set"], r["rule_hash"]) for r in rows} == {(doc["id"], rules.hash)}
    assert "rule snapshot rules_v1.0.json (v1.0 · " in w.status.cget("text")
    before = snapshot.read_bytes()
    assert w.download() == str(saved) and snapshot.read_bytes() == before  # identical snapshot reused, not rewritten
    assert (saved.parent / "notes.txt").read_text(encoding="utf-8") == "unrelated"
    w.close()


def test_window_export_never_overwrites_a_different_snapshot(root, world, tmp_path):
    from bots.xau_screenshot.coach.ladder_backtest_view import LadderBacktestWindow

    _, _, data, _ = world
    saved = tmp_path / "trades.csv"
    other = V1.with_values(initial_stop=D("12.00"))
    foreign = tmp_path / "rules_v1.0.json"  # someone else's "v1.0" with different rules
    foreign.write_text(json.dumps({"format": "xau-trading-rulebook", "schema": 1, "id": "v1.0",
                                   "hash": other.hash, "rules": other.to_dict()}), encoding="utf-8")
    original = foreign.read_bytes()
    w = LadderBacktestWindow(root, preparer=lambda progress, version: data, ask_save=lambda **k: str(saved))
    w.run(wait=True)
    assert w.download() is None and "not overwritten" in w.status.cget("text")
    assert not saved.exists() and foreign.read_bytes() == original  # nothing written at all
    junk = tmp_path / "j" / "rules_v1.0.json"
    junk.parent.mkdir()
    junk.write_text("not json", encoding="utf-8")
    w.ask_save = lambda **k: str(junk.parent / "t.csv")
    assert w.download() is None and junk.read_text(encoding="utf-8") == "not json"
    w.close()


def test_cli_refuses_a_folder_holding_a_different_snapshot(world, tmp_path):
    _cache(world, tmp_path)
    out_dir = tmp_path / "r"
    out_dir.mkdir()
    other = V1.with_values(m3_points=D("20.00"))
    (out_dir / "rules_v1.0.json").write_text(json.dumps({"format": "xau-trading-rulebook", "schema": 1, "id": "v1.0",
                                                         "rules": other.to_dict()}), encoding="utf-8")
    lines = []
    assert cli_main(["ladder", "--cache", str(tmp_path), "--out", str(out_dir)], out=lines.append) == 2
    assert "not overwritten" in lines[-1] and sorted(p.name for p in out_dir.iterdir()) == ["rules_v1.0.json"]
