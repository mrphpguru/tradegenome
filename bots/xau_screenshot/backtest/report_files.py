"""Reading finished backtest reports and exporting their trade CSVs — read-only on the report folders.

A report folder is `storage/bot-backtest/reports/YYYYMMDD_HHMMSS/` holding, per simulated mode,
`report_<mode>.txt` and `trades_<mode>.csv` (written by `cli run`). The files are the source of truth: the text is
shown as written and the CSV is exported byte for byte, never rebuilt.
"""
from __future__ import annotations

import csv
import filecmp
import os
import re
import shutil
from dataclasses import dataclass
from datetime import datetime
from pathlib import Path

from bots.xau_screenshot.backtest.history import BACKTEST_DIR
from bots.xau_screenshot.backtest.report import CSV_COLUMNS
from bots.xau_screenshot.backtest.simulate import BASELINE, PESSIMISTIC
from bots.xau_screenshot.config import CHART_TZ

REPORTS_DIR = BACKTEST_DIR / "reports"
MODES = (BASELINE, PESSIMISTIC)
TITLE = "XAU-USDT 15m historical backtest"
FOLDER_NAME = re.compile(r"^\d{8}_\d{6}$")
PERIOD = re.compile(r"Candles evaluated by the engine: (\d+) \((\S+ \S+) -> (\S+ \S+)\)")
NO_REPORT = ("No backtest report found. Run the backtest first:\n"
             "  python -m bots.xau_screenshot.backtest fetch\n"
             "  python -m bots.xau_screenshot.backtest run")


class ReportError(ValueError):
    pass


class ExportError(OSError):
    pass


@dataclass(frozen=True)
class ModeReport:
    mode: str
    text: str
    csv_path: Path
    trades: int


@dataclass(frozen=True)
class ReportSet:
    folder: Path
    generated_at: datetime
    modes: dict[str, ModeReport]

    @property
    def period(self) -> str | None:
        for m in self.modes.values():
            if found := PERIOD.search(m.text):
                return f"{found.group(2)} -> {found.group(3)} ({found.group(1)} candles evaluated)"
        return None


@dataclass(frozen=True)
class Latest:
    report: ReportSet | None
    message: str = ""
    skipped: tuple[str, ...] = ()  # newer folders that could not be used, with the reason


def read_mode(folder: Path, mode: str) -> ModeReport:
    txt, trades = folder / f"report_{mode}.txt", folder / f"trades_{mode}.csv"
    missing = [p.name for p in (txt, trades) if not p.is_file()]
    if missing:
        raise ReportError(f"{mode}: missing {', '.join(missing)}")
    try:
        text = txt.read_text(encoding="utf-8")
    except (OSError, UnicodeDecodeError) as e:
        raise ReportError(f"{txt.name} cannot be read ({e.__class__.__name__})") from e
    for needed, what in ((TITLE, "the report title"), (f"Mode: {mode.upper()}", f"the {mode} mode line"),
                         ("\nBUY\n", "the BUY section"), ("\nSELL\n", "the SELL section"),
                         ("Assumptions and limitations:", "the assumptions")):
        if needed not in text:
            raise ReportError(f"{txt.name} is incomplete: {what} is missing")
    try:
        with trades.open(newline="", encoding="utf-8") as f:
            rows = list(csv.reader(f))
    except (OSError, UnicodeDecodeError, csv.Error) as e:
        raise ReportError(f"{trades.name} cannot be read ({e.__class__.__name__})") from e
    if not rows or tuple(rows[0]) != CSV_COLUMNS:
        raise ReportError(f"{trades.name} does not have the expected trade columns")
    for n, row in enumerate(rows[1:], start=2):
        if len(row) != len(CSV_COLUMNS):
            raise ReportError(f"{trades.name} line {n} has {len(row)} fields, expected {len(CSV_COLUMNS)}")
    return ModeReport(mode, text, trades, len(rows) - 1)


def load_folder(folder: Path) -> ReportSet:
    """Every mode whose files exist must be complete; a mode with no files at all was simply not run."""
    modes, problems = {}, []
    for mode in MODES:
        if not any((folder / name).exists() for name in (f"report_{mode}.txt", f"trades_{mode}.csv")):
            continue
        try:
            modes[mode] = read_mode(folder, mode)
        except ReportError as e:
            problems.append(str(e))
    if problems:
        raise ReportError("; ".join(problems))
    if not modes:
        raise ReportError("no report files")
    generated = datetime.strptime(folder.name, "%Y%m%d_%H%M%S").replace(tzinfo=CHART_TZ)
    return ReportSet(folder, generated, modes)


def find_latest(reports_dir: Path = REPORTS_DIR) -> Latest:
    folders = sorted((p for p in reports_dir.iterdir() if p.is_dir() and FOLDER_NAME.match(p.name)),
                     key=lambda p: p.name, reverse=True) if reports_dir.is_dir() else []
    if not folders:
        return Latest(None, NO_REPORT)
    skipped = []
    for folder in folders:
        try:
            return Latest(load_folder(folder), skipped=tuple(skipped))
        except (ReportError, OSError) as e:
            skipped.append(f"{folder.name}: {e}")
    return Latest(None, "No complete backtest report could be read.", tuple(skipped))


def default_export_name(report: ReportSet, mode: str) -> str:
    return f"xau_backtest_trades_{report.folder.name}_{mode}.csv"


def export_trades_csv(source: Path, dest: Path, overwrite: bool = False) -> Path:
    """Copy the report's trade CSV unchanged. Never replaces a file unless `overwrite` (the user confirmed it);
    written to a temporary file, verified byte for byte, then moved into place."""
    dest = Path(dest)
    if dest.resolve() == Path(source).resolve():
        raise ExportError("That is the report's own trade file; choose another location.")
    if dest.exists() and not overwrite:
        raise ExportError(f"{dest} already exists and was not replaced.")
    if not dest.parent.is_dir():
        raise ExportError(f"The folder {dest.parent} does not exist.")
    part = dest.with_name(dest.name + ".part")
    try:
        shutil.copyfile(source, part)
        if not filecmp.cmp(source, part, shallow=False):
            raise ExportError("The copied file does not match the report's trade file.")
        os.replace(part, dest)
    except ExportError:
        part.unlink(missing_ok=True)
        raise
    except OSError as e:
        part.unlink(missing_ok=True)
        raise ExportError(f"Could not write {dest}: {e.strerror or e}") from e
    return dest
