"""Historical trade simulator — data loader (Checkpoint A). Read-only; builds the inputs of the pure ladder engine.

For one historical BUY/SELL signal: the Stage 1 replay gives the decision and the engine's structural stop; one
read-only 15-minute request covers the 299-candle warm-up plus up to 14 days after the entry (never past now);
one-minute bars come from the backtest cache when it covers the whole period, else from the read-only endpoint.
Both go through the existing validation (alignment, duplicates, OHLC, gaps, 1m→15m parity); only minutes inside
fully verified 15-minute candles reach the engine. Nothing is bridged: the engine stops at the first unverified
candle and says why. EMA5 per candle is the engine's own `ema()` over the same 299-candle window.
"""
from __future__ import annotations

import bisect
import json
from collections.abc import Callable
from dataclasses import dataclass, field
from datetime import datetime, timedelta
from pathlib import Path

from bots.xau_screenshot.backtest.history import BACKTEST_DIR, CACHE_FILES, _http_get, fetch_rows, validate
from bots.xau_screenshot.backtest.ladder import CLOSE_ALL, FIXED, TRAIL, Snapshot, StopPlan, horizon, plan_stop
from bots.xau_screenshot.backtest.ladder_inputs import SignalInput, run_signal, verified_minutes, window_emas
from bots.xau_screenshot.coach.inspector import EXACT, HISTORY_BARS, History, fetch_history, reconstruct
from bots.xau_screenshot.config import CHART_TZ
from bots.xau_screenshot.market_data.candles import BAR, Candle
from bots.xau_screenshot.models import Signal
from bots.xau_screenshot.rulebook import current
from bots.xau_screenshot.rulebook.store import BUILTIN, Version

MINUTE = timedelta(minutes=1)
CONTEXT_BEFORE = 30  # 15-minute candles shown on the chart before the signal


class LoaderError(RuntimeError):
    pass


@dataclass
class SimulationData:
    side: str
    signal: Candle
    entry_at: datetime
    entry_price: object  # Decimal: the next 15-minute candle's open
    structural: object  # Decimal | None: the engine's structural swing stop for this signal
    candles: list[Candle]  # completed 15-minute candles after the signal (chronological, as received)
    minutes: dict  # verified one-minute bars only
    emas: object  # .get(candle open) -> completed EMA5 of that candle (its own 299-candle window: no later close)
    context: list[Candle]  # candles before the signal, for the chart
    fetched_at: datetime
    end: datetime  # min(now, entry + 14 days)
    source_1m: str  # "backtest cache" | "CoinDCX (read-only)"
    checks: list[str] = field(default_factory=list)

    def ema_at(self, opened_at: datetime):
        return self.emas.get(opened_at)

    def signal_input(self) -> SignalInput:
        return SignalInput(self.side, self.signal, self.entry_price, self.structural, tuple(self.candles),
                           self.minutes, self.emas)


def _simulate(data: SimulationData, mode: str, policy: str, manual, version: Version) -> list[Snapshot]:
    # the shared door into the canonical engine, under the replay's pinned rulebook version
    return run_signal(data.signal_input(), mode, policy, manual, rules=version.rules)


@dataclass
class SimulationRun:
    data: SimulationData
    runs: dict[str, list[Snapshot]]  # mode -> deterministic snapshots under the default (fixed) stop policy
    version: Version = BUILTIN  # the rulebook version pinned for this replay (kept even if another is activated)
    _other: dict = field(default_factory=dict)  # (mode, policy, manual) -> snapshots, computed on first use

    @property
    def rules(self):
        return self.version.rules

    def plan(self, policy: str = FIXED, manual=None) -> StopPlan:
        """The initial stop for this signal under `policy` (StopPolicyError when it cannot be applied)."""
        return plan_stop(self.data.side, self.data.entry_price, self.data.structural, policy, manual, rules=self.rules)

    def snapshots(self, mode: str, policy: str = FIXED, manual=None) -> list[Snapshot]:
        if policy == FIXED:
            return self.runs[mode]
        key = (mode, policy, manual)
        if key not in self._other:
            self._other[key] = _simulate(self.data, mode, policy, manual, self.version)
        return self._other[key]


# --- caches (process-local; the files on disk are only read) ---------------------------------------------------------

_RUNS: dict[tuple, SimulationRun] = {}
_FILE_CACHE: dict[Path, tuple[float, list[dict], list[int]]] = {}


def clear_caches() -> None:
    _RUNS.clear()
    _FILE_CACHE.clear()


def _cached_minutes(cache_dir: Path, start: datetime, end: datetime) -> list[dict] | None:
    """One-minute rows [start, end) from the backtest cache when it covers the whole period; None otherwise."""
    path = Path(cache_dir) / CACHE_FILES["1"]
    if not path.is_file():
        return None
    mtime = path.stat().st_mtime
    entry = _FILE_CACHE.get(path)
    if entry is None or entry[0] != mtime:
        try:
            rows = json.loads(path.read_text(encoding="utf-8"))["rows"]
        except (OSError, ValueError, KeyError):
            return None
        rows = sorted((r for r in rows if isinstance(r, dict) and isinstance(r.get("time"), int)),
                      key=lambda r: r["time"])
        entry = (mtime, rows, [r["time"] for r in rows])
        _FILE_CACHE[path] = entry
    _, rows, times = entry
    lo, hi = int(start.timestamp() * 1000), int(end.timestamp() * 1000)
    if not times or times[0] > lo or times[-1] < hi - 60_000:
        return None
    return rows[bisect.bisect_left(times, lo):bisect.bisect_left(times, hi)]


def _rows(candles) -> list[dict]:
    return [{"time": int(c.opened_at.timestamp() * 1000), "open": str(c.open), "high": str(c.high),
             "low": str(c.low), "close": str(c.close)} for c in candles]


# --- loading ---------------------------------------------------------------------------------------------------------


def load(signal_open: datetime, get: Callable = _http_get, now: datetime | None = None,
         cache_dir: Path = BACKTEST_DIR, history: History | None = None, *,
         version: Version | None = None) -> SimulationData:
    """`version`: the rulebook version the signal is reconstructed with (Rule 5 room) and the replay window (None =
    the active version)."""
    version = version or current().version
    now = now or datetime.now(CHART_TZ)
    entry_at = signal_open + BAR
    end = min(now.replace(second=0, microsecond=0), entry_at + horizon(version.rules))
    if end <= entry_at:
        raise LoaderError("The signal's next candle has not opened yet; there is nothing to simulate.")
    bars = HISTORY_BARS + int((end - entry_at) / BAR) + 2
    try:
        history = history or fetch_history(now=end, get=get, bars=bars)
    except Exception as e:  # noqa: BLE001 — request errors, rate limits, malformed payloads
        raise LoaderError(f"15-minute history could not be fetched ({e}).") from e
    candle = next((c for c in history.completed if c.opened_at == signal_open), None)
    if candle is None:
        raise LoaderError("The signal candle is not in the requested history.")
    decision = reconstruct(history, candle, version)
    if decision.status != EXACT:
        raise LoaderError(f"The signal cannot be reconstructed: {decision.reason}.")
    if decision.signal is Signal.WAIT:
        raise LoaderError(f"The engine decided WAIT on this candle under rule set {version.id} (Rule 5 room ≥ "
                          f"{version.rules.min_room:.2f}); there is no trade to simulate.")
    return assemble(history, decision, end, get, cache_dir)


def assemble(history: History, decision, end: datetime, get: Callable = _http_get,
             cache_dir: Path | None = BACKTEST_DIR, rows1: list[dict] | None = None,
             pause: float = 0.3) -> SimulationData:
    """The engine inputs for a reconstructed BUY/SELL decision: candles after the entry (to `end`), verified minutes
    only, EMA5 per candle. One-minute rows: `rows1` if given, else the backtest cache (unless `cache_dir` is None),
    else a read-only fetch through `get`.
    Shared by the Trade Simulator and the coach's historical outcomes (Inspector, Timeline, What happened next)."""
    candle = decision.candle
    entry_at = candle.closes_at
    index = {c.opened_at: i for i, c in enumerate(history.completed)}
    after = [c for c in history.completed if c.opened_at >= entry_at and c.closes_at <= end]  # closed by `end`
    first = index[candle.opened_at]
    context = list(history.completed[max(0, first - CONTEXT_BEFORE): first + 1])
    emas = window_emas(history.completed, [c.opened_at for c in context + after])

    source = "shared request"
    if rows1 is None and cache_dir is not None:
        rows1 = _cached_minutes(cache_dir, entry_at, end)
        source = "backtest cache"
    if rows1 is None:
        source = "CoinDCX (read-only)"
        try:
            rows1 = fetch_rows("1", entry_at, end, get=get, pause=pause)
        except Exception as e:  # noqa: BLE001
            raise LoaderError(f"One-minute history could not be fetched ({e}).") from e
    else:
        lo, hi = entry_at.timestamp() * 1000, end.timestamp() * 1000
        rows1 = [r for r in rows1 if not isinstance(r.get("time"), (int, float)) or lo <= r["time"] <= hi]
    v, _, minutes = validate(_rows(after), rows1, as_of=min(end, history.fetched_at))
    verified = verified_minutes(minutes, v.valid)
    checks = [f"15-minute history: {len(history.completed)} candles to {history.fetched_at:%Y-%m-%d %H:%M}; "
              f"{sum(n for _, n in history.gaps)} missing, {len(history.bad)} failed validation",
              f"One-minute data ({source}): {v.check_1m.rows} rows; {len(v.valid)} of {len(after)} fifteen-minute "
              f"candles verified (1m→15m parity: {len(v.parity_mismatched)} mismatched, "
              f"{len(v.incomplete_minutes)} incomplete); {v.check_1m.duplicates} duplicates dropped, "
              f"{len(v.check_1m.malformed)} malformed, {len(v.check_1m.inconsistent)} inconsistent"]
    return SimulationData(decision.signal.value, candle, entry_at, decision.next_open,
                          decision.ctx.evaluation.structural_sl, after, verified, emas, context, history.fetched_at, end,
                          source, checks)


def run_simulation(signal_open: datetime, get: Callable = _http_get, now: datetime | None = None,
                   cache_dir: Path = BACKTEST_DIR, history: History | None = None, *,
                   version: Version | None = None) -> SimulationRun:
    """Both TP2 choices from the same data (identical until TP2) under `version` (None = the active version, pinned
    for this replay). Cached per signal, data end and rule-set hash."""
    version = version or current().version
    now = now or datetime.now(CHART_TZ)
    key = (signal_open, min(now.replace(second=0, microsecond=0), signal_open + BAR + horizon(version.rules)),
           version.hash)
    if key in _RUNS:
        return _RUNS[key]
    data = load(signal_open, get, now, cache_dir, history, version=version)
    result = from_data(data, version)
    _RUNS[key] = result
    return result


def from_backtest_trade(trade, data) -> SimulationRun:
    """A Ladder Backtest trade as a simulator replay: the very same SignalInput (candles, verified minutes, EMA5)
    under the backtest's own pinned rulebook version."""
    inp = trade.input
    sim = SimulationData(inp.side, inp.signal, trade.entry_at, inp.entry_price, inp.structural, list(inp.candles),
                         inp.minutes, inp.emas, data.context(inp.signal.opened_at, CONTEXT_BEFORE),
                         data.as_of or trade.entry_at, trade.entry_at + horizon(trade.rules), data.source,
                         [f"Ladder Backtest trade · rules {data.version.id} · {trade.config.label_for(trade.rules)}",
                          f"Data: {data.source}; verified 1-minute bars only (the backtest's own inputs)"])
    return from_data(sim, data.version)


def from_data(data: SimulationData, version: Version = BUILTIN) -> SimulationRun:
    """A replay of prepared data (the loader's, or a Ladder Backtest trade's) under `version`: both TP2 choices
    precomputed."""
    return SimulationRun(data, {mode: _simulate(data, mode, FIXED, None, version) for mode in (CLOSE_ALL, TRAIL)},
                         version)
