"""Backtest Report window + trade CSV export (historical results only; reads report files, never the live coach)."""
import csv
from decimal import Decimal
import hashlib
import json
import shutil

import pytest

from bots.xau_screenshot.backtest import cli
from bots.xau_screenshot.backtest.report import CSV_COLUMNS
from bots.xau_screenshot.backtest.report_files import (
    NO_REPORT,
    ExportError,
    default_export_name,
    export_trades_csv,
    find_latest,
    load_folder,
)
from bots.xau_screenshot.backtest.report import report_text
from bots.xau_screenshot.backtest.report_summary import OUTCOME_ROWS, parse_report
from bots.xau_screenshot.backtest.run import Result
from bots.xau_screenshot.coach.backtest_view import (
    MIN_SIZE,
    MISSING,
    MODE_TITLES,
    NO_TRADES,
    NEGATIVE,
    NOT_RUN,
    WARNINGS,
    BacktestReportWindow,
    pips_text,
)
from bots.xau_screenshot.coach.desktop import CoachWindow, DesktopBridge, build_view
from bots.xau_screenshot.coach.questions import rule_question
from bots.xau_screenshot.config import REPO_ROOT
from bots.xau_screenshot.rules import evaluate

from test_xau_backtest import T0, sim, synthetic_rows
from test_xau_coach_auto import at
from test_xau_coach_desktop import ctx_at


@pytest.fixture(scope="module")
def reports(tmp_path_factory):
    """A real report folder written by `cli run` on deterministic synthetic history."""
    base = tmp_path_factory.mktemp("bt")
    rows15, rows1 = synthetic_rows(n15=360, seed=3, drift=2)
    for name, rows in (("xau_usdt_15m.json", rows15), ("xau_usdt_1m.json", rows1)):
        (base / name).write_text(json.dumps({"from": "2026-01-10T00:00:00+05:30", "to": "2026-10-10T00:00:00+05:30",
                                             "downloaded_at": "2026-10-10T00:00:00", "rows": rows}), encoding="utf-8")
    out = base / "reports" / "20261010_120000"
    assert cli.main(["run", "--cache", str(base), "--out", str(out)], out=lambda _: None) == 0
    return base / "reports"


def copy_reports(reports, tmp_path, *names):
    target = tmp_path / "reports"
    target.mkdir()
    for name in names:
        shutil.copytree(reports / "20261010_120000", target / name)
    return target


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


# --- loading -----------------------------------------------------------------------------------------------------------


def test_loads_the_latest_complete_report(reports, tmp_path):
    folder = copy_reports(reports, tmp_path, "20261009_080000", "20261010_090000")
    latest = find_latest(folder)
    assert latest.report.folder.name == "20261010_090000" and not latest.skipped
    assert set(latest.report.modes) == {"baseline", "pessimistic"}
    for mode, m in latest.report.modes.items():
        assert m.text == (folder / "20261010_090000" / f"report_{mode}.txt").read_text(encoding="utf-8")
        with m.csv_path.open(newline="", encoding="utf-8") as f:
            assert m.trades == len(list(csv.reader(f))) - 1
    assert latest.report.period.endswith("candles evaluated)") and "->" in latest.report.period


def test_new_reports_record_the_data_validation(reports):
    text = (reports / "20261010_120000" / "report_baseline.txt").read_text(encoding="utf-8")
    assert "Data validation:\n  15m: 360 rows" in text and "1m->15m parity: 360 bars checked, 0 mismatched" in text


def test_missing_reports_folder_or_empty(tmp_path):
    assert find_latest(tmp_path / "nope").report is None and find_latest(tmp_path / "nope").message == NO_REPORT
    (tmp_path / "reports").mkdir()
    (tmp_path / "reports" / "notes").mkdir()  # not a report folder name
    assert find_latest(tmp_path / "reports").message == NO_REPORT


@pytest.mark.parametrize("damage", ["no_csv", "bad_header", "short_row", "no_title", "binary", "empty_csv"])
def test_malformed_newest_report_falls_back_with_a_note(reports, tmp_path, damage):
    folder = copy_reports(reports, tmp_path, "20261009_080000", "20261010_090000")
    newest = folder / "20261010_090000"
    csv_path, txt = newest / "trades_baseline.csv", newest / "report_baseline.txt"
    if damage == "no_csv":
        csv_path.unlink()
    elif damage == "bad_header":
        csv_path.write_text("a,b\n1,2\n", encoding="utf-8")
    elif damage == "short_row":
        csv_path.write_text(csv_path.read_text(encoding="utf-8") + "BUY,1\n", encoding="utf-8")
    elif damage == "no_title":
        txt.write_text("hello\n", encoding="utf-8")
    elif damage == "binary":
        txt.write_bytes(b"\xff\xfe\x00bad")
    else:
        csv_path.write_text("", encoding="utf-8")
    latest = find_latest(folder)
    assert latest.report.folder.name == "20261009_080000"
    assert len(latest.skipped) == 1 and latest.skipped[0].startswith("20261010_090000: ")
    assert "baseline" in latest.skipped[0]
    with pytest.raises(ValueError):
        load_folder(newest)


def test_only_invalid_reports(reports, tmp_path):
    folder = copy_reports(reports, tmp_path, "20261010_090000")
    (folder / "20261010_090000" / "report_pessimistic.txt").write_text("broken", encoding="utf-8")
    latest = find_latest(folder)
    assert latest.report is None and latest.message == "No complete backtest report could be read."
    assert "pessimistic" in latest.skipped[0]


def test_a_mode_that_was_not_run_is_not_an_error(reports, tmp_path):
    folder = copy_reports(reports, tmp_path, "20261010_090000")
    for name in ("report_pessimistic.txt", "trades_pessimistic.csv"):
        (folder / "20261010_090000" / name).unlink()
    assert set(find_latest(folder).report.modes) == {"baseline"}


# --- report summary: read from the report text exactly as written ------------------------------------------------------


def test_summary_round_trips_the_report_writer():
    trades = [sim("BUY", [(0, 3, -100, -50)]), sim("BUY", [(0, 6, 0, 6), (6, 7, 5, 6)]),
              sim("BUY", [(0, 6, 0, 6), (6, 16, 6, 16), (16, 17, 9, 9)], ema_pips=10),
              sim("SELL", [(0, 6, 0, 6), (6, 16, 6, 16), (16, 16, 0, 1)])]
    r = Result("baseline", trades=trades, signals={"BUY": 4, "SELL": 1}, skipped_open={"BUY": 1, "SELL": 0},
               evaluated=10, not_evaluable=2, waits=5, first_candle=T0, last_candle=T0)
    s = parse_report(report_text(r, ["Data: downloaded 2026-10-10T00:00:00; valid 15m bars 12 in 1 span(s)"]))
    buy, sell = s.sides["BUY"], s.sides["SELL"]
    assert (buy.signals, buy.skipped.k, buy.skipped.n, buy.denominator) == (4, 1, 4, 3)
    assert [buy.outcomes[k].k for k, _ in OUTCOME_ROWS] == [2, 1, 1, 1, 0, 1]
    assert all(buy.outcomes[k].n == 3 for k, _ in OUTCOME_ROWS)
    assert (buy.gross.total, buy.gross.mean, buy.gross.median) == ("-86.0", "-28.7", "+5.0")  # -100 + 5 + 9, as the report rounds it
    assert (sell.gross.total, sell.denominator) == ("+4.5", 1) and buy.net is None
    assert (s.evaluated, s.not_evaluable, s.waits, s.valid_bars) == (10, 2, 5, 12)
    assert s.validation is None and s.data_status.startswith("Validation details were not saved")
    net = parse_report(report_text(r, [], fee_pct=Decimal("0.01")))
    assert net.sides["BUY"].net is not None and net.sides["BUY"].net_fee == "0.01%"


def test_summary_of_a_generated_report(reports):
    for mode in ("baseline", "pessimistic"):
        text = (reports / "20261010_120000" / f"report_{mode}.txt").read_text(encoding="utf-8")
        s = parse_report(text)
        assert s.mode_line.startswith(mode.upper()) and s.validation and s.parity_checked == 360
        assert s.mismatched == 0 and s.data_status in ("Historical data validated with exclusions",
                                                       "Historical data validated, no exclusions")
        for side in ("BUY", "SELL"):
            x = s.sides[side]
            if x.gross.n == 0:
                assert "Gross pips: n=0" in text
                continue
            assert f"Gross pips: total {x.gross.total}, mean {x.gross.mean}, median {x.gross.median}" in text
            for key, _ in OUTCOME_ROWS:
                o = x.outcomes[key]
                assert f"    {key}: {o.k}/{o.n} ({o.pct})" in text and o.n == x.denominator


# --- dashboard: one mode at a time, every figure from that mode's report -------------------------------------------------


def shown(win):
    """Every figure the dashboard currently shows (cards, outcome table, denominators, data quality)."""
    out = {f"{side}.{key}": parts[key].cget("text") for side, parts in win.cards.items() for key in parts}
    out |= {f"{side}.{key}": label.cget("text") for (key, side), (_, label) in win.outcome_cells.items()}
    out |= {f"{side}.denominator": label.cget("text") for side, label in win.denominators.items()}
    out["data"] = win.data_lines.cget("text")
    return out


def expected(summary):
    out = {}
    for side, x in summary.sides.items():
        g = (NO_TRADES,) * 3 if x.gross.n == 0 else tuple(map(pips_text, (x.gross.total, x.gross.mean, x.gross.median)))
        out[f"{side}.total"], out[f"{side}.mean"], out[f"{side}.median"] = g
        out[f"{side}.completed"] = f"{x.denominator:,}"
        out[f"{side}.denominator"] = f"{x.denominator:,}"
        for key, _ in OUTCOME_ROWS:
            o = x.outcomes[key]
            out[f"{side}.{key}"] = f"{o.pct}  ({o.k:,} / {o.n:,})"
    return out


def test_dashboard_shows_the_selected_mode_and_never_mixes(root, reports):
    win = BacktestReportWindow(root, reports)
    summaries = {m: parse_report(r.text) for m, r in find_latest(reports).report.modes.items()}
    for mode in ("baseline", "pessimistic", "baseline"):
        win.set_mode(mode)
        assert win.selected_mode() == mode
        now = shown(win)
        assert {k: now[k] for k in expected(summaries[mode])} == expected(summaries[mode])
        other = expected(summaries["pessimistic" if mode == "baseline" else "baseline"])
        assert any(now[k] != v for k, v in other.items())  # the two modes differ, and only one is shown
        details = win.details.get("1.0", "end-1c")
        assert details == find_latest(reports).report.modes[mode].text  # full technical report of the same mode
        assert win.details_title.cget("text") == f"Full technical report — {MODE_TITLES[mode]}"
        assert win.mode_note.cget("text").startswith(MODE_TITLES[mode].split()[0])


def test_header_labels_units_and_warnings(root, reports):
    win = BacktestReportWindow(root, reports)
    labels = [w.cget("text") for w in win.top.winfo_children()[0].winfo_children()]
    assert labels == ["XAU-USDT Backtest", "Timeframe: 15 minutes"]
    assert win.dates.cget("text").startswith("Report date: 2026-10-10 12:00   ·   Tested period: ")
    assert [w.cget("text") for w in win.warnings] == [f"•  {w}" for w in WARNINGS]
    assert "not rupees or INR" in WARNINGS[0] and "assumes the stop came first" in WARNINGS[1]
    assert "do not predict future performance" in WARNINGS[2]
    for side in ("BUY", "SELL"):
        for key in ("total", "mean", "median"):
            assert win.cards[side][key].cget("text").endswith(" pips") or                 win.cards[side][key].cget("text") == NO_TRADES
        assert win.cards[side]["net"].cget("text") == "Gross only — no fee was supplied for this report."
    texts = " ".join(v for v in shown(win).values())
    assert "INR" not in texts and "₹" not in texts and "rupee" not in texts.lower()


def test_negative_values_are_marked(root, reports):
    win = BacktestReportWindow(root, reports)
    for parts in win.cards.values():
        for key in ("total", "mean", "median"):
            value = parts[key].cget("text")
            assert (str(parts[key].cget("fg")) == NEGATIVE) == value.startswith("-")
    assert pips_text("-12749.5") == "-12,749.5 pips" and pips_text("+4.5") == "+4.5 pips"
    assert pips_text(None) == MISSING


def test_outcome_bars_follow_the_report_percentages(root, reports):
    win = BacktestReportWindow(root, reports)
    s = parse_report(find_latest(reports).report.modes["baseline"].text)
    for (key, side), (bar, _) in win.outcome_cells.items():
        o = s.sides[side].outcomes[key]
        items = bar.find_all()
        width = bar.coords(items[0])[2] if items else 0
        assert width == (max(1, round(110 * o.k / o.n)) if o.k else 0)


def test_data_quality_and_validation_details(root, reports):
    win = BacktestReportWindow(root, reports)
    s = parse_report(find_latest(reports).report.modes["baseline"].text)
    assert win.data_status.cget("text") == s.data_status
    assert f"Usable 15-minute candles (validated): {s.valid_bars:,}" in win.data_lines.cget("text")
    assert f"Candles not evaluable (excluded data windows): {s.not_evaluable:,}" in win.data_lines.cget("text")
    assert "1-minute / 15-minute mismatches: 0" in win.data_lines.cget("text")
    assert not win.validation_text.winfo_manager()
    win.toggle_validation()
    assert win.validation_text.winfo_manager() and win.validation_text.cget("text") == "\n".join(s.validation)
    win.toggle_validation()
    assert not win.validation_text.winfo_manager()


def test_details_button_opens_the_full_report(root, reports):
    win = BacktestReportWindow(root, reports)
    win.details_button.invoke()
    assert win.views.select() == str(win.details_tab)
    text = win.details.get("1.0", "end-1c")
    assert "Data validation:" in text and "Assumptions and limitations:" in text and "\nSELL\n" in text
    assert win.details.cget("state") == "disabled"


def test_older_report_without_validation_block(root, reports, tmp_path):
    folder = copy_reports(reports, tmp_path, "20261010_090000")
    for mode in ("baseline", "pessimistic"):
        path = folder / "20261010_090000" / f"report_{mode}.txt"
        lines = path.read_text(encoding="utf-8").splitlines()
        i = lines.index("Data validation:")
        j = next(k for k in range(i + 1, len(lines)) if not lines[k].startswith("  "))
        path.write_text("\n".join(lines[:i] + lines[j:]) + "\n", encoding="utf-8")
    win = BacktestReportWindow(root, folder)
    assert win.data_status.cget("text") == "Validation details were not saved in this (older) report"
    assert "mismatches" not in win.data_lines.cget("text")
    assert win.validation_text.cget("text").startswith("Validation details were not saved in this report.")


def test_window_without_report_explains_what_to_do(root, tmp_path):
    win = BacktestReportWindow(root, tmp_path / "missing")
    assert win.empty.cget("text") == NO_REPORT and not win.views.winfo_manager()
    assert win.download_button.cget("state") == "disabled" and win.details_button.cget("state") == "disabled"
    assert all(b.cget("state") == "disabled" for b in win.mode_buttons.values())
    assert win.download() is None and win.status.cget("text") == "No report to export."


def test_window_lists_skipped_newer_reports(root, reports, tmp_path):
    folder = copy_reports(reports, tmp_path, "20261009_080000", "20261010_090000")
    (folder / "20261010_090000" / "trades_pessimistic.csv").unlink()
    win = BacktestReportWindow(root, folder)
    assert win.dates.cget("text").startswith("Report date: 2026-10-09 08:00")
    assert win.notes.winfo_manager()
    assert win.notes.cget("text").startswith("Skipped newer report 20261010_090000: pessimistic: missing")


def test_mode_not_run_is_disabled(root, reports, tmp_path):
    folder = copy_reports(reports, tmp_path, "20261010_090000")
    for name in ("report_baseline.txt", "trades_baseline.csv"):
        (folder / "20261010_090000" / name).unlink()
    win = BacktestReportWindow(root, folder, ask_save=lambda **kw: pytest.fail("no dialog for a missing mode"))
    assert win.selected_mode() == "pessimistic"
    assert win.mode_buttons["baseline"].cget("state") == "disabled"
    win.mode.set("baseline")  # even if forced, nothing from a missing mode is exported
    assert win.download() is None and NOT_RUN in win.status.cget("text")


def test_resizable_and_readable_at_the_cockpit_width(root, reports):
    win = BacktestReportWindow(root, reports)
    assert win.top.resizable() == (True, True) and MIN_SIZE[0] <= 900
    win.top.geometry("900x820")
    win.top.update_idletasks()
    assert win.body.winfo_reqwidth() <= 900 - 40  # cards, table and data quality fit without clipping


# --- CSV export -------------------------------------------------------------------------------------------------------------


def test_default_filename_and_dialog_options(root, reports):
    seen = {}
    win = BacktestReportWindow(root, reports, ask_save=lambda **kw: seen.update(kw) or "")
    win.set_mode("pessimistic")
    win.download()
    assert seen["initialfile"] == "xau_backtest_trades_20261010_120000_pessimistic.csv"
    assert seen["defaultextension"] == ".csv" and seen["confirmoverwrite"] is True
    assert default_export_name(find_latest(reports).report, "baseline") == "xau_backtest_trades_20261010_120000_baseline.csv"


def test_cancel_is_not_an_error(root, reports, tmp_path):
    win = BacktestReportWindow(root, reports, ask_save=lambda **kw: "")
    assert win.download() is None and win.status.cget("text") == "Export cancelled."
    assert not list(tmp_path.iterdir())


@pytest.mark.parametrize("mode", ["baseline", "pessimistic"])
def test_export_is_the_original_csv_byte_for_byte(root, reports, tmp_path, mode):
    dest = tmp_path / "out.csv"
    win = BacktestReportWindow(root, reports, ask_save=lambda **kw: str(dest))
    win.set_mode(mode)
    assert win.download() == str(dest)
    source = reports / "20261010_120000" / f"trades_{mode}.csv"
    assert dest.read_bytes() == source.read_bytes()
    with dest.open(newline="", encoding="utf-8") as f:
        rows = list(csv.reader(f))
    assert tuple(rows[0]) == CSV_COLUMNS and len(rows) - 1 == find_latest(reports).report.modes[mode].trades
    assert [r[2] for r in rows[1:]] == sorted(r[2] for r in rows[1:])  # chronological order kept
    assert win.status.cget("text") == f"Saved {len(rows) - 1:,} {MODE_TITLES[mode]} trades to {dest}"
    assert not (tmp_path / "out.csv.part").exists()


def test_existing_destination_is_never_replaced_silently(reports, tmp_path):
    source = reports / "20261010_120000" / "trades_baseline.csv"
    dest = tmp_path / "keep.csv"
    dest.write_text("mine", encoding="utf-8")
    with pytest.raises(ExportError, match="already exists"):
        export_trades_csv(source, dest)
    assert dest.read_text(encoding="utf-8") == "mine"
    export_trades_csv(source, dest, overwrite=True)  # only after the user confirmed in the Save As dialog
    assert dest.read_bytes() == source.read_bytes()


def test_export_errors_are_reported_not_claimed_as_success(root, reports, tmp_path):
    source = reports / "20261010_120000" / "trades_baseline.csv"
    with pytest.raises(ExportError, match="does not exist"):
        export_trades_csv(source, tmp_path / "no" / "such" / "x.csv")
    with pytest.raises(ExportError, match="own trade file"):
        export_trades_csv(source, source, overwrite=True)
    win = BacktestReportWindow(root, reports, ask_save=lambda **kw: str(tmp_path / "missing" / "x.csv"))
    assert win.download() is None
    assert win.status.cget("text").startswith("Export failed: The folder") and "Saved" not in win.status.cget("text")


def test_write_failure_leaves_no_partial_file(reports, tmp_path, monkeypatch):
    import bots.xau_screenshot.backtest.report_files as rf

    def broken(*a, **k):
        raise PermissionError(13, "Permission denied")

    monkeypatch.setattr(rf.os, "replace", broken)
    with pytest.raises(ExportError, match="Permission denied"):
        export_trades_csv(reports / "20261010_120000" / "trades_baseline.csv", tmp_path / "x.csv")
    assert not list(tmp_path.iterdir())


# --- integration with the cockpit: separate window, no effect on the live coach ---------------------------------------------


def _coach_files():
    folder = REPO_ROOT / "storage" / "bot-coach"
    return {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in sorted(folder.glob("*")) if p.is_file()} \
        if folder.exists() else {}


def test_report_window_fits_and_does_not_touch_the_cockpit(root, reports, monkeypatch, tmp_path):
    import bots.xau_screenshot.coach.backtest_view as view

    monkeypatch.setattr(view, "REPORTS_DIR", reports)
    monkeypatch.setattr(view.BacktestReportWindow.__init__, "__defaults__",
                        (reports, lambda **kw: str(tmp_path / "t.csv"), None))
    win = CoachWindow(root, DesktopBridge())
    ctx = ctx_at(at(18, 0, 20))
    engine = evaluate(ctx.diagnostics.snapshot.facts, min_room=ctx.rules.rules.min_room, expected_candle=ctx.diagnostics.snapshot.expected_candle)
    win.handle("candle", build_view(ctx, rule_question(ctx)))
    root.update_idletasks()
    height, decision, header = root.winfo_reqheight(), win.decision.cget("text"), win.header.cget("text")
    before = _coach_files()

    report = win.open_backtest()
    assert win.open_backtest() is report  # a second click brings the same window forward
    report.top.update_idletasks()
    assert report.top.winfo_reqwidth() <= 1110 and report.top.winfo_reqheight() <= 900
    width, tall = (int(x) for x in report.top.geometry().split("+")[0].split("x"))
    assert width <= 1110 and tall <= 900
    assert report.download() == str(tmp_path / "t.csv")

    root.update_idletasks()
    assert root.winfo_reqheight() == height <= 900
    assert (win.decision.cget("text"), win.header.cget("text")) == (decision, header)
    assert ctx.evaluation == engine and _coach_files() == before


def test_coach_shortcuts_stay_out_of_the_report_window(root, reports):
    win = CoachWindow(root, DesktopBridge())
    report = BacktestReportWindow(root, reports)
    root.clipboard_clear()
    root.clipboard_append("selected report text")

    class InReport:
        widget = report.details

    win._ctrl_c(InReport())
    assert root.clipboard_get() == "selected report text"  # the coach did not replace it with its own text
    shown = []
    win.menu.tk_popup = lambda *a: shown.append(a)
    win._context_menu(type("E", (), {"widget": report.details, "x_root": 1, "y_root": 1})())
    assert shown == []


def test_title_bar_has_the_backtest_button(root):
    win = CoachWindow(root, DesktopBridge())
    assert win.backtest_button.cget("text") == "Legacy Backtest" and win.backtest_button.master is win.copy_button.master
