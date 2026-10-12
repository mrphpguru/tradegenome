"""Ladder Backtest analysis dashboard: every number is read from the run's results (never recomputed), totals equal the
text report exactly, incomplete trades are never counted as realized, and a trade's lifecycle is the engine's own
recorded event sequence (fills, bookings, cancelled entries, stop moves and keeps, gapped fills)."""
import csv
import json
import re
from dataclasses import replace
from datetime import date, datetime, timedelta
from decimal import Decimal as D
from types import SimpleNamespace

import pytest

from bots.xau_screenshot.backtest import ladder_analysis as A
from bots.xau_screenshot.backtest.history import SeriesCheck, Validation
from bots.xau_screenshot.backtest.ladder import CLOSE_ALL, FIXED, STRUCTURAL, TRAIL
from bots.xau_screenshot.backtest.ladder_backtest import (
    END_CLOSED,
    END_INCOMPLETE,
    LadderConfig,
    LadderData,
    run_points,
)
from bots.xau_screenshot.backtest.ladder_inputs import verified_minutes
from bots.xau_screenshot.backtest.ladder_report import report_text
from bots.xau_screenshot.backtest.replay import Point
from bots.xau_screenshot.config import CHART_TZ
from bots.xau_screenshot.models import Signal
from bots.xau_screenshot.rulebook.store import parse_document

from test_xau_ladder_backtest import ENTRY_AT, MIN, TP_EMA, TP_ROWS, build, sell_world, world  # noqa: F401

BOTH = pytest.mark.parametrize("side", ["BUY", "SELL"])


def crafted(side, rows, s=D("4000.00"), structural=None, policy=FIXED, tp2=CLOSE_ALL, ema=None, drop=()):
    """One crafted signal through the Ladder Backtest: (trade, data, result)."""
    signal, candles, minutes, px = build(side, s, rows)
    emas = {} if ema is None else {c.opened_at: px(e) for c, e in zip(candles, ema)}
    valid = {c.opened_at for c in candles} - {ENTRY_AT + timedelta(minutes=15) * k for k in drop}
    v = Validation(SeriesCheck("15"), SeriesCheck("1"), valid=valid)
    data = LadderData([signal, *candles], v, verified_minutes(minutes, valid),
                      [Point(signal, Signal(side), s, None, structural)], emas, "test")
    result = run_points(data, LadderConfig(policy, tp2))
    (trade,) = result.trades
    return trade, data, result


def _report_value(text: str, block: str, pattern: str) -> str:
    part = text.split(f"\n{block}: ")[1].split("\n\n")[0]
    return re.search(pattern, part).group(1)


# --- totals equal the report --------------------------------------------------------------------------------------------


@pytest.mark.parametrize("tp2", [CLOSE_ALL, TRAIL])
def test_summary_totals_equal_the_text_report_exactly(world, tp2):  # noqa: F811
    _, _, data, _ = world
    result = run_points(data, LadderConfig(FIXED, tp2))
    text = report_text(result)
    s = A.summarize(result)
    for g in (s.all, *s.sides):
        block = "ALL" if g.name == A.ALL else g.name
        assert int(_report_value(text, block, r"^(\d+) trades simulated")) == g.trades
        if g.closed:
            assert _report_value(text, block, r"realized total ([+-][\d.]+) point-lots") == A.pl(g.realized_closed)
            assert _report_value(text, block, r"; mean ([+-][\d.]+);") == A.pl(g.mean_closed)
        total = _report_value(text, block, r"Total: realized ([+-][\d.]+) ·")
        unreal = _report_value(text, block, r"unrealized ([+-][\d.]+) · combined")
        assert total == A.pl(g.realized_total) and unreal == A.pl(g.unrealized_open)
    for row in (r for r in s.exits if r.closed):
        count = int(re.search(rf"    {re.escape(row.label)}: (\d+)/", text).group(1))
        assert count == row.count
    assert s.rule_set == f"{result.version.id} · {result.version.hash}"


def test_incomplete_trades_are_never_counted_as_realized_results():
    trade, data, result = crafted("BUY", TP_ROWS, ema=TP_EMA, drop=(1,))  # +5 booked, then an unverified candle
    assert trade.end == END_INCOMPLETE and trade.final.realized > 0 and trade.final.unrealized != 0
    s = A.summarize(result)
    assert (s.all.closed, s.all.realized_closed, s.all.mean_closed) == (0, 0, None)
    assert s.all.realized_open == trade.final.realized and s.all.unrealized_open == trade.final.unrealized
    assert s.all.win_rate == "n/a"
    row = next(r for r in s.exits if r.label == END_INCOMPLETE)
    assert (row.closed, row.count, row.realized, row.unrealized) == (False, 1, trade.final.realized,
                                                                     trade.final.unrealized)
    assert all(r.count == 0 for r in s.exits if r.closed)
    eq = A.equity(result.trades)
    assert eq.points == () and eq.excluded == (trade,) and eq.total == 0


# --- equity: chronological, closed only ----------------------------------------------------------------------------------


def _fake(side, realized, exit_minute, end=END_CLOSED, reason="Initial stop", filled="0.30", day=2):
    t0 = datetime(2026, 3, day, 10, 0, tzinfo=CHART_TZ)
    return SimpleNamespace(side=side, end=end, exit_reason=reason if end == END_CLOSED else "",
                           exit_at=t0 + timedelta(minutes=exit_minute) if end == END_CLOSED else None,
                           signal_open=t0, input=SimpleNamespace(signal=SimpleNamespace(closes_at=t0)),
                           final=SimpleNamespace(realized=D(realized), unrealized=D("0.5") if end != END_CLOSED
                                                 else D(0), filled_qty=D(filled)))


def test_equity_is_in_exit_order_with_drawdown_and_side_filters():
    trades = [_fake("BUY", "3", 50), _fake("SELL", "-6.3", 10), _fake("BUY", "-1", 30),
              _fake("SELL", "1", 90, end=END_INCOMPLETE)]
    eq = A.equity(trades)
    assert [p.realized for p in eq.points] == [D("-6.3"), D("-1"), D("3")]  # by exit time, not by signal
    assert [p.cumulative for p in eq.points] == [D("-6.3"), D("-7.3"), D("-4.3")]
    assert [p.drawdown for p in eq.points] == [D("-6.3"), D("-7.3"), D("-4.3")]  # the peak stays 0
    assert eq.max_drawdown == D("-7.3") and len(eq.excluded) == 1
    buy = A.equity(trades, "BUY")
    assert [p.cumulative for p in buy.points] == [D("-1"), D("2")] and buy.excluded == ()
    assert [p.drawdown for p in buy.points] == [D("-1"), D("0")]


# --- explorer filters and sorting ----------------------------------------------------------------------------------------


def test_filters_and_sorting():
    trades = [_fake("BUY", "3", 50, reason="TP2 Close All", filled="0.90", day=2),
              _fake("SELL", "-6.3", 10, filled="0.90", day=3), _fake("BUY", "-1", 30, filled="0.60", day=4),
              _fake("SELL", "1", 90, end=END_INCOMPLETE, day=5)]
    f = A.filter_trades
    assert f(trades, A.TradeFilter(side="BUY")) == [trades[0], trades[2]]
    assert f(trades, A.TradeFilter(reason="TP2 Close All")) == [trades[0]]
    assert f(trades, A.TradeFilter(reason=END_INCOMPLETE)) == [trades[3]]
    assert f(trades, A.TradeFilter(filled="0.90")) == trades[:2]
    assert f(trades, A.TradeFilter(start=date(2026, 3, 3), end=date(2026, 3, 4))) == trades[1:3]
    assert f(trades, A.TradeFilter(pnl="winners")) == [trades[0]]  # an open trade is never a winner
    assert f(trades, A.TradeFilter(pnl="losers")) == trades[1:3]
    assert f(trades, A.TradeFilter(pnl="not closed")) == [trades[3]]
    assert A.sort_trades(trades, "realized", descending=True)[0] is trades[0]
    assert [t.side for t in A.sort_trades(trades, "side")] == ["BUY", "BUY", "SELL", "SELL"]


# --- lifecycle: the engine's own recorded sequence ---------------------------------------------------------------------------


@BOTH
def test_lifecycle_reproduces_the_recorded_events_bookings_cancels_and_stop_moves(side):
    trade, data, _ = crafted(side, TP_ROWS, ema=TP_EMA)
    lc = A.lifecycle(trade, data)
    f = trade.final
    assert lc.final == f and lc.events == f.events  # the replay ends in the recorded result, event for event
    kinds = [m.kind for m in lc.markers]
    assert kinds.count("fill") == 2 and kinds.count("book") == 2 and kinds.count("cancel") == 1
    fills = [m for m in lc.markers if m.kind == "fill"]
    assert [(m.price, m.qty) for m in fills] == [(e.fill_price, e.qty) for e in f.entries if e.status == "filled"]
    books = [m for m in lc.markers if m.kind == "book"]
    assert [m.price for m in books] == [f.milestones[0].level, f.milestones[1].level]
    assert [m.qty for m in books] == [D("0.18"), D("0.18")]  # 30% of the 0.60 filled, twice
    cancel = next(m for m in lc.markers if m.kind == "cancel")
    assert cancel.price == f.entries[2].price and cancel.label == "E3 cancelled"
    moves = [ev for ev in f.events if ev.kind == "stop_move"]
    sign = 1 if side == "BUY" else -1
    assert [s.level for s in lc.stops] == [f.stop_plan.selected, f.reference - sign * 5, f.reference + sign * 5]
    assert [s.start for s in lc.stops[1:]] == [ev.at + MIN for ev in moves]  # a moved stop applies next minute
    assert [(m.price, m.kind) for m in lc.markers if m.kind in ("proposed", "stop_move")] == [
        (moves[0].proposed, "proposed"), (moves[0].active, "stop_move"),
        (moves[1].proposed, "proposed"), (moves[1].active, "stop_move")]
    calc = {lv.kind for lv in lc.levels}
    assert calc == {"entry", "stop", "reference", "milestone"} and not any(lv.actual for lv in lc.levels)
    ref = next(lv for lv in lc.levels if lv.kind == "reference")
    assert ref.price == f.reference and ref.start == next(ev.at for ev in f.events if ev.kind == "book")
    assert next(m for m in lc.markers if m.kind == "close_all").price == f.milestones[2].level
    assert lc.minutes and lc.minutes[0].opened_at == trade.entry_at  # the verified minutes the engine replayed
    assert A.event_lines(lc)[1].startswith(f"{ENTRY_AT:%m-%d %H:%M}  fill {f.entries[0].fill_price} · 0.30 lots")


@BOTH
def test_lifecycle_marks_a_gapped_stop_fill_at_the_open(side):
    trade, data, _ = crafted(side, [(0, 0, 0, 0), (-11, -11, -11, -11)])
    lc = A.lifecycle(trade, data)
    gap = next(m for m in lc.markers if m.kind == "gap")
    stop_event = next(ev for ev in trade.final.events if ev.kind == "stop")
    assert trade.gap_fill and gap.price == stop_event.price != stop_event.level
    assert stop_event.level == trade.final.stop_plan.selected and gap.qty == D("0.90")


@BOTH
def test_lifecycle_shows_both_levels_where_d1_keeps_the_stop(side):
    sign = 1 if side == "BUY" else -1
    structural = D("4000.00") - sign * 3
    trade, data, _ = crafted(side, [(0, 0, 0, 0), (0, 5.5, 0, 5), (5, 6, 0, 5)], structural=structural,
                             policy=STRUCTURAL)
    lc = A.lifecycle(trade, data)
    keep = next(ev for ev in trade.final.events if ev.kind == "stop_keep")
    assert keep.active == structural and keep.proposed == D("4000.00") - sign * 5
    assert [(m.kind, m.price) for m in lc.markers if m.kind in ("proposed", "stop_keep")] == [
        ("proposed", keep.proposed), ("stop_keep", keep.active)]
    assert [s.level for s in lc.stops] == [structural]  # never loosened


def test_a_replay_that_does_not_reproduce_the_record_is_refused(monkeypatch):
    trade, data, _ = crafted("BUY", TP_ROWS, ema=TP_EMA)
    snaps = trade.snapshots()
    monkeypatch.setattr(type(trade), "snapshots", lambda self: snaps[:-1] + [replace(snaps[-1], realized=D("99"))])
    with pytest.raises(A.LifecycleError):
        A.lifecycle(trade, data)


# --- the window ------------------------------------------------------------------------------------------------------------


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


def test_dashboard_summary_equity_explorer_lifecycle_and_export(root, world, tmp_path):  # noqa: F811
    from bots.xau_screenshot.coach.ladder_backtest_view import LadderBacktestWindow

    _, _, data, _ = world
    saved = tmp_path / "shown.csv"
    w = LadderBacktestWindow(root, preparer=lambda progress, version: data, ask_save=lambda **k: str(saved))
    w.run(wait=True)
    s = A.summarize(w.result)
    metrics = w.metrics.cget("text")
    assert f"Realized (closed trades) {A.pl(s.all.realized_closed)} point-lots" in metrics
    assert f"report total realized {A.pl(s.all.realized_total)}" in metrics and "historical simulation" in metrics
    assert w.groups_table.set("BUY", "total") == A.pl(s.sides[0].realized_closed)
    assert not w.details.winfo_manager()  # Technical details collapsed by default
    w.toggle_details()
    assert w.details.winfo_manager() and report_text(w.result) in w.report.get("1.0", "end")
    assert "Verified 1-minute bars used" in w.quality.cget("text")
    w.equity_side.set("SELL")
    w.render_equity()
    assert w.equity_stats.cget("text").startswith("SELL: ")
    assert w.equity_canvas.find_withtag("cumulative") or w.equity_canvas.find_withtag("empty")
    # explorer: filter, sort, select → the lifecycle of exactly that trade
    w.filters["side"].set("BUY")
    w.apply_filters()
    assert all(w.result.trades[int(i)].side == "BUY" for i in w.table.get_children())
    assert len(w.table.get_children()) == len(w.shown) == sum(t.side == "BUY" for t in w.result.trades)
    w.sort_by("realized")
    shown = [w.result.trades[int(i)].final.realized for i in w.table.get_children()]
    assert shown == sorted(shown)
    iid = w.table.get_children()[0]
    w.table.selection_set(iid)
    w.selected_changed()
    trade = w.result.trades[int(iid)]
    assert w.lifecycle.trade is trade and w.lifecycle.events == trade.final.events
    assert len(w.chart.find_withtag("marker")) >= len(w.lifecycle.markers)
    assert w.chart.find_withtag("active_stop") and w.chart.find_withtag("level")
    assert trade.rules.hash in w.trade_info.cget("text")
    w.chart_view.set("1m")
    w.redraw_chart()
    assert w.chart.find_withtag("candle") and "1-minute bars" in w.chart.itemcget(w.chart.find_withtag("axis")[0], "text")
    # export = exactly the shown rows, with the matching rule snapshot
    assert w.download() == str(saved)
    rows = list(csv.DictReader(saved.open(encoding="utf-8")))
    assert [r["signal_candle"] for r in rows] == [t.signal_open.isoformat() for t in w.shown]
    doc, rules = parse_document(json.loads((tmp_path / f"rules_{w.result.version.id}.json").read_text(encoding="utf-8")))
    assert {(r["rule_set"], r["rule_hash"]) for r in rows} == {(doc["id"], rules.hash)}
    w.close()


def test_a_trade_whose_replay_differs_is_not_drawn(root, world, monkeypatch):  # noqa: F811
    from bots.xau_screenshot.coach.ladder_backtest_view import LadderBacktestWindow

    _, _, data, _ = world
    w = LadderBacktestWindow(root, preparer=lambda progress, version: data)
    w.run(wait=True)
    trade = w.result.trades[0]
    monkeypatch.setattr(A, "lifecycle", lambda *a, **k: (_ for _ in ()).throw(A.LifecycleError("differs")))
    assert w.show_lifecycle(trade) is None and w.trade_info.cget("text") == "differs"
    assert not w.chart.find_all()
    w.close()


def test_label_spreading_keeps_labels_apart_inside_the_chart():
    ys = [100, 101, 103, 300]
    out = A.spread_labels(ys, 10, 0, 310)
    assert sorted(out) == out and all(b - a >= 10 for a, b in zip(out, out[1:]))
    assert out[0] == 100 and out[-1] == 300
    crowded = A.spread_labels([305, 306, 307], 10, 0, 310)
    assert max(crowded) <= 310 and min(b - a for a, b in zip(sorted(crowded), sorted(crowded)[1:])) >= 10
