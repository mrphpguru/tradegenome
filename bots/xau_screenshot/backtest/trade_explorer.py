"""LEGACY Phase 1 trade explorer: browse a stored legacy pip-strategy report's trade CSV (read as written, never
recomputed), filter it, and get the 15-minute candles around one trade from the validated backtest cache. Its rule
levels are the retired v0 strategy's (backtest/legacy.py), shown only to explain those legacy results."""
from __future__ import annotations

import csv
import json
import re
from dataclasses import dataclass
from datetime import datetime
from decimal import Decimal
from pathlib import Path

from bots.xau_screenshot.backtest.history import CACHE_FILES, parse_series
from bots.xau_screenshot.backtest.report import CSV_COLUMNS
from bots.xau_screenshot.backtest.simulate import INITIAL_STOP, PIP, T1, T2
from bots.xau_screenshot.config import CHART_TZ
from bots.xau_screenshot.market_data.candles import BAR, Candle

ALL = "All"
_FILL = re.compile(r"(?P<kind>\w+) (?P<share>[\d.]+) @ (?P<price>[\d.]+) \((?P<pips>[+-][\d.]+)p\) "
                   r"(?P<when>\d\d-\d\d \d\d:\d\d)")


class ExplorerError(ValueError):
    pass


@dataclass(frozen=True)
class Fill:
    kind: str
    share: str
    price: Decimal
    pips: str
    at: datetime


@dataclass(frozen=True)
class TradeRow:
    values: dict[str, str]  # the CSV row exactly as written
    signal: datetime
    entry_at: datetime
    exit_at: datetime
    entry: Decimal
    fills: tuple[Fill, ...]

    @property
    def side(self) -> str:
        return self.values["side"]

    @property
    def outcome(self) -> str:
        return self.values["outcome"]

    @property
    def month(self) -> str:
        return f"{self.signal:%Y-%m}"


def _when(text: str) -> datetime:
    return datetime.strptime(text, "%Y-%m-%d %H:%M").replace(tzinfo=CHART_TZ)


def _fills(text: str, entry_at: datetime) -> tuple[Fill, ...]:
    out = []
    for m in _FILL.finditer(text):
        at = datetime.strptime(f"{entry_at.year}-{m['when']}", "%Y-%m-%d %H:%M").replace(tzinfo=CHART_TZ)
        if at < entry_at:  # the fills column has no year: a trade crossing New Year
            at = at.replace(year=entry_at.year + 1)
        out.append(Fill(m["kind"], m["share"], Decimal(m["price"]), m["pips"], at))
    return tuple(out)


def load_trades(path: Path) -> list[TradeRow]:
    with Path(path).open(newline="", encoding="utf-8") as f:
        reader = csv.DictReader(f)
        if tuple(reader.fieldnames or ()) != CSV_COLUMNS:
            raise ExplorerError(f"{Path(path).name} does not have the expected trade columns")
        rows = []
        for n, values in enumerate(reader, start=2):
            try:
                entry_at = _when(values["entry_at"])
                rows.append(TradeRow(values, _when(values["signal_candle_open"]), entry_at, _when(values["exit_at"]),
                                     Decimal(values["entry"]), _fills(values["fills"], entry_at)))
            except (ValueError, ArithmeticError, KeyError) as e:
                raise ExplorerError(f"{Path(path).name} line {n} cannot be read ({e.__class__.__name__})") from e
    return rows


def choices(rows: list[TradeRow]) -> dict[str, list[str]]:
    return {"side": [ALL, *sorted({r.side for r in rows})],
            "outcome": [ALL, *sorted({r.outcome for r in rows})],
            "month": [ALL, *sorted({r.month for r in rows})]}


def filter_trades(rows: list[TradeRow], side: str = ALL, outcome: str = ALL, month: str = ALL) -> list[TradeRow]:
    return [r for r in rows if side in (ALL, r.side) and outcome in (ALL, r.outcome) and month in (ALL, r.month)]


def rule_levels(row: TradeRow) -> dict[str, Decimal]:
    """The LEGACY v0 rules' price levels for this entry (stop −100, +5, +15 legacy pips of 0.01), by side."""
    sign = 1 if row.side == "BUY" else -1
    return {"entry": row.entry, "stop": row.entry + sign * INITIAL_STOP * PIP,
            "+5": row.entry + sign * T1 * PIP, "+15": row.entry + sign * T2 * PIP}


def load_candles15(cache_dir: Path) -> dict[datetime, Candle]:
    """The backtest's cached 15-minute candles, through the same validation as the backtest (bad rows dropped)."""
    path = Path(cache_dir) / CACHE_FILES["15"]
    if not path.is_file():
        raise ExplorerError(f"No cached 15-minute history at {path}; run the backtest 'fetch' first.")
    try:
        rows = json.loads(path.read_text(encoding="utf-8"))["rows"]
    except (OSError, ValueError, KeyError) as e:
        raise ExplorerError(f"The cached history at {path} cannot be read ({e.__class__.__name__}).") from e
    check, bars = parse_series(rows, 15)
    bad = set(check.inconsistent) | set(check.conflicting)
    return {t: Candle(t, *v) for t, v in bars.items() if t not in bad}


def chart_candles(candles: dict[datetime, Candle], row: TradeRow, before: int = 12, after: int = 4,
                  limit: int = 64) -> list[Candle]:
    """Candles from `before` candles ahead of the signal to `after` past the exit (at most `limit`); missing
    candles stay missing (no filling)."""
    start = row.signal - BAR * before
    exit_bar = row.exit_at.replace(minute=row.exit_at.minute - row.exit_at.minute % 15, second=0, microsecond=0)
    end = min(exit_bar + BAR * after, start + BAR * (limit - 1))
    return [candles[t] for t in sorted(candles) if start <= t <= end]
