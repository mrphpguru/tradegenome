"""Stage 4 — Backtest trade explorer (approved 2026-10-10): the Trades tab reads the report's CSV as written."""
import csv
from decimal import Decimal
import hashlib
import shutil

import pytest

from bots.xau_screenshot.backtest.report_files import find_latest
from bots.xau_screenshot.backtest.trade_explorer import (
    ALL,
    ExplorerError,
    chart_candles,
    choices,
    filter_trades,
    load_candles15,
    load_trades,
    rule_levels,
)
from bots.xau_screenshot.coach.backtest_view import MODE_TITLES, BacktestReportWindow
from bots.xau_screenshot.config import REPO_ROOT
from bots.xau_screenshot.market_data.candles import BAR

from test_xau_backtest_view import reports  # noqa: F401 — a real report + cache written by `cli run`


def csv_rows(path):
    with path.open(newline="", encoding="utf-8") as f:
        return list(csv.DictReader(f))


def test_trades_are_the_csv_exactly(reports):  # noqa: F811
    for mode, m in find_latest(reports).report.modes.items():
        rows = load_trades(m.csv_path)
        assert [r.values for r in rows] == csv_rows(m.csv_path) and len(rows) == m.trades
        for r in rows:
            assert r.entry_at == r.signal + BAR and str(r.entry) == r.values["entry"]
            assert "; ".join(f"{f.kind} {f.share} @ {f.price} ({f.pips}p) {f.at:%m-%d %H:%M}" for f in r.fills) == \
                r.values["fills"]


def test_bad_trade_files_are_reported(tmp_path):
    bad = tmp_path / "t.csv"
    bad.write_text("a,b\n1,2\n", encoding="utf-8")
    with pytest.raises(ExplorerError, match="expected trade columns"):
        load_trades(bad)


def test_filters_and_choices(reports):  # noqa: F811
    rows = load_trades(find_latest(reports).report.modes["baseline"].csv_path)
    ch = choices(rows)
    assert ch["side"][0] == ALL and set(ch["side"][1:]) == {r.side for r in rows}
    assert filter_trades(rows) == rows
    for side in ch["side"][1:]:
        assert all(r.side == side for r in filter_trades(rows, side=side))
    for outcome in ch["outcome"][1:]:
        assert len(filter_trades(rows, outcome=outcome)) == sum(r.outcome == outcome for r in rows)
    month = ch["month"][1]
    assert all(r.month == month for r in filter_trades(rows, month=month))


def test_rule_levels_follow_the_locked_rules(reports):  # noqa: F811
    rows = load_trades(find_latest(reports).report.modes["baseline"].csv_path)
    for r in rows:
        lv = rule_levels(r)
        sign = 1 if r.side == "BUY" else -1
        assert (lv["stop"] - r.entry) * sign == -1 and (lv["+5"] - r.entry) * sign == Decimal("0.05")
        assert (lv["+15"] - r.entry) * sign == Decimal("0.15")


def test_chart_candles_come_from_the_validated_cache(reports, tmp_path):  # noqa: F811
    candles = load_candles15(reports.parent)
    row = load_trades(find_latest(reports).report.modes["baseline"].csv_path)[0]
    window = chart_candles(candles, row)
    assert window[0].opened_at == row.signal - BAR * 12 and row.signal in {c.opened_at for c in window}
    assert len(window) <= 64 and [c.opened_at for c in window] == sorted(c.opened_at for c in window)
    holed = {t: c for t, c in candles.items() if t != row.signal - BAR * 5}
    assert len(chart_candles(holed, row)) == len(window) - 1  # missing candles stay missing
    with pytest.raises(ExplorerError, match="No cached 15-minute history"):
        load_candles15(tmp_path)


# --- the Trades tab -------------------------------------------------------------------------------------------------------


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


def test_trades_tab_follows_the_mode_and_never_mixes(root, reports):  # noqa: F811
    win = BacktestReportWindow(root, reports)
    assert [win.views.tab(t, "text") for t in win.views.tabs()] == ["Dashboard", "Details (full report)",
                                                                   "Trades (explorer)"]
    ex = win.explorer
    report = find_latest(reports).report
    for mode in ("baseline", "pessimistic", "baseline"):
        win.set_mode(mode)
        expected = csv_rows(report.modes[mode].csv_path)
        items = ex.tree.get_children()
        assert len(items) == len(expected)
        assert [ex.tree.item(i, "values")[0] for i in items] == [r["signal_candle_open"] for r in expected]
        assert ex.count.cget("text") == f"Showing {len(expected):,} of {len(expected):,} {MODE_TITLES[mode]} trades"


def test_filtering_in_the_tab(root, reports):  # noqa: F811
    win = BacktestReportWindow(root, reports)
    ex = win.explorer
    outcome = choices(ex.rows)["outcome"][1]
    ex.filters["outcome"].set(outcome)
    ex.apply_filters()
    shown = [ex.tree.item(i, "values")[2] for i in ex.tree.get_children()]
    assert shown and set(shown) == {outcome}
    assert ex.count.cget("text").startswith(f"Showing {len(shown):,} of {len(ex.rows):,}")


def test_selecting_a_trade_draws_it(root, reports):  # noqa: F811
    win = BacktestReportWindow(root, reports)
    win.views.select(win.trades_tab)
    ex = win.explorer
    ex.tree.selection_set("0")
    ex.show_selected()
    c = ex.canvas
    row = ex.shown[0]
    assert ex.inspect_button.cget("state") == "normal" and row.values["outcome"] in ex.info.cget("text")
    assert len(c.find_withtag("level")) == 4 and c.find_withtag("candle") and c.find_withtag("signal_candle")
    assert {c.itemcget(i, "text").split()[0] for i in c.find_withtag("level_label")} == {"entry", "stop", "+5", "+15"}
    window = {k.opened_at for k in chart_candles(load_candles15(reports.parent), row)}
    in_view = [f for f in row.fills if f.at.replace(minute=f.at.minute - f.at.minute % 15) in window]
    assert len(c.find_withtag("fill")) == len(in_view)


def test_chart_unavailable_without_cache(root, reports, tmp_path):  # noqa: F811
    target = tmp_path / "reports"
    shutil.copytree(reports, target)  # reports without the cache files next to them
    win = BacktestReportWindow(root, target)
    ex = win.explorer
    ex.tree.selection_set("0")
    ex.show_selected()
    note = ex.canvas.find_withtag("chart_note")
    assert note and ex.canvas.itemcget(note[0], "text").startswith("Chart unavailable: No cached 15-minute history")


def test_inspect_signal_candle_opens_the_inspector(root, reports):  # noqa: F811
    win = BacktestReportWindow(root, reports)
    ex = win.explorer
    opened = []

    class Fake:
        def __init__(self, top, source):
            self.top = type("T", (), {"winfo_exists": lambda s: True})()
            self.history_source = source
            self._history = None
            opened.append(self)

        def show_candle(self, candle, wait=False, history=None):
            self.shown = candle

    ex.inspector_factory = Fake
    ex.tree.selection_set("2")
    ex.show_selected()
    ex.inspect_button.invoke()
    assert len(opened) == 1 and opened[0].shown.opened_at == ex.shown[2].signal
    assert callable(opened[0].history_source)


def _coach_files():
    folder = REPO_ROOT / "storage" / "bot-coach"
    return {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in sorted(folder.glob("*")) if p.is_file()} \
        if folder.exists() else {}


def test_explorer_reads_only(root, reports):  # noqa: F811
    report = find_latest(reports).report
    before = {p.name: p.read_bytes() for p in report.folder.iterdir()}
    files = _coach_files()
    win = BacktestReportWindow(root, reports)
    for mode in ("pessimistic", "baseline"):
        win.set_mode(mode)
        win.explorer.tree.selection_set("0")
        win.explorer.show_selected()
    assert {p.name: p.read_bytes() for p in report.folder.iterdir()} == before and _coach_files() == files
