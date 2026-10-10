"""Historical Candle Inspector (Stage 1, approved 2026-10-10) — read-only reconstruction of one past candle.

What the six-rule engine decided at a completed candle (replayed with the coach's own pipeline on the 299-candle
window a live fetch holds, at close + 20 s), why, what happened next under the existing backtest trade rules, and what
the trader answered then. Nothing here trades, writes, or changes the live coach.
"""
from __future__ import annotations

import json
from collections.abc import Callable
from dataclasses import dataclass, field
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path

from bots.xau_screenshot.backtest.history import MINUTE, _http_get, fetch_rows, parse_series, validate
from bots.xau_screenshot.backtest.replay import DECISION_DELAY, WINDOW, evaluate_window
from bots.xau_screenshot.backtest.simulate import (
    BASELINE,
    DATA_GAP,
    OPEN_AT_END,
    PESSIMISTIC,
    Trade,
    simulate_trade,
)
from bots.xau_screenshot.coach.context import RULE_NAMES, CoachContext, build_context, completed_label, rule_failures
from bots.xau_screenshot.config import CHART_TZ, REPO_ROOT
from bots.xau_screenshot.market_data.candles import BAR, Candle, CandleSeries
from bots.xau_screenshot.models import Signal

HISTORY_BARS = 340  # a full 299-candle window behind each of the 40 visible Market Map candles
LIVE_LOG = REPO_ROOT / "storage" / "bot-coach" / "attempts.jsonl"  # read only
OUTCOME_MAX_DAYS = 7  # one-minute history requested after an entry (one page)
EXACT = "exact"
UNAVAILABLE = "unavailable"
RULE_SEEING_ROW = {1: 0, 2: 2, 3: 3, 4: 1, 5: 4, 6: 5}  # rule number -> CoachView.seeing row


class InspectorError(RuntimeError):
    pass


# --- history (read-only request, separate from the live fetch) ------------------------------------------------------


@dataclass(frozen=True)
class History:
    fetched_at: datetime
    completed: tuple[Candle, ...]
    forming: Candle | None
    bad: frozenset[datetime]  # inconsistent / conflicting candles (never used in a window)
    gaps: tuple[tuple[datetime, int], ...]


def fetch_history(now: datetime | None = None, get: Callable = _http_get) -> History:
    now = now or datetime.now(CHART_TZ)
    rows = fetch_rows("15", now - BAR * HISTORY_BARS, now, get=get, pause=0)
    check, bars = parse_series(rows, 15)
    candles = [Candle(t, *v) for t, v in bars.items()]
    completed = tuple(c for c in candles if c.closes_at <= now)
    forming = next((c for c in candles if c.opened_at <= now < c.closes_at), None)
    return History(now, completed, forming, frozenset(check.inconsistent) | frozenset(check.conflicting),
                   tuple(check.gaps))


# --- the replayed decision ---------------------------------------------------------------------------------------------


@dataclass(frozen=True)
class RuleLine:
    number: int
    name: str
    ok: bool | None  # None: cannot be judged (no side while control is UNCLEAR)
    value: str
    reason: str  # the engine's failure reason, or "" when the rule holds / cannot be judged


@dataclass(frozen=True)
class Decision:
    candle: Candle
    status: str  # EXACT | UNAVAILABLE
    reason: str
    ctx: CoachContext | None = None
    next_open: Decimal | None = None
    window_start: datetime | None = None

    @property
    def signal(self) -> Signal | None:
        return None if self.ctx is None else self.ctx.evaluation.signal


def _window(history: History, candle: Candle) -> tuple[list[Candle] | None, Decimal | None, str]:
    index = {c.opened_at: i for i, c in enumerate(history.completed)}
    i = index.get(candle.opened_at)
    if i is None:
        return None, None, "the candle is not in the requested history"
    if i < WINDOW - 1:
        return None, None, f"only {i + 1} of the {WINDOW} candles the live engine sees are available"
    window = list(history.completed[i - WINDOW + 1: i + 1])
    if window[-1].opened_at - window[0].opened_at != BAR * (WINDOW - 1):
        return None, None, "the 299-candle history behind this candle has a gap"
    if any(c.opened_at in history.bad for c in window):
        return None, None, "a candle in the history behind this candle failed validation"
    if i + 1 < len(history.completed) and history.completed[i + 1].opened_at == candle.closes_at:
        return window, history.completed[i + 1].open, ""
    if history.forming is not None and history.forming.opened_at == candle.closes_at:
        return window, history.forming.open, ""
    return None, None, "the next candle's open is not available"


def reconstruct(history: History, candle: Candle) -> Decision:
    window, next_open, why = _window(history, candle)
    if window is None:
        return Decision(candle, UNAVAILABLE, why)
    forming = Candle(candle.closes_at, next_open, next_open, next_open, next_open)
    ctx = build_context(CandleSeries(window, forming), candle.closes_at + DECISION_DELAY)
    return Decision(candle, EXACT, "Replayed with the existing six-rule engine on the 299 completed candles a live "
                                   "fetch holds at this close. Rule 2 uses the next candle's open as the live price "
                                   "(the live coach used the price about 20 s later).",
                    ctx, next_open, window[0].opened_at)


def rule_lines(ctx: CoachContext) -> list[RuleLine]:
    from bots.xau_screenshot.coach.desktop import build_view  # the cockpit's own rule rows and values

    view = build_view(ctx, None)
    failures = dict(rule_failures(ctx.evaluation))
    return [RuleLine(r.number, RULE_NAMES[r.number], r.ok, view.seeing[RULE_SEEING_ROW[r.number]].value,
                     failures.get(r.number, "")) for r in view.rules]


# --- the trader's record (read-only) -----------------------------------------------------------------------------------


def live_records(candle: Candle, path: Path = LIVE_LOG) -> list[dict]:
    """Coach records for this candle (the log names a candle by its open time). Malformed lines are skipped."""
    if not path.exists():
        return []
    out = []
    for line in path.read_text(encoding="utf-8").splitlines():
        try:
            row = json.loads(line)
        except json.JSONDecodeError:
            continue
        if isinstance(row, dict) and row.get("candle") == candle.opened_at.isoformat():
            out.append(row)
    return out


# --- the simulated outcome ----------------------------------------------------------------------------------------------


@dataclass
class Outcome:
    status: str  # "completed" | "open" | "unavailable"
    note: str
    baseline: Trade | None = None
    pessimistic: Trade | None = None
    verified_until: datetime | None = None
    checks: list[str] = field(default_factory=list)


def _rows(candles) -> list[dict]:
    return [{"time": int(c.opened_at.timestamp() * 1000), "open": str(c.open), "high": str(c.high),
             "low": str(c.low), "close": str(c.close)} for c in candles]


def simulate_outcome(history: History, decision: Decision, get: Callable = _http_get) -> Outcome | None:
    """None for WAIT (no trade). One-minute data is used only where it matches the 15-minute candles exactly."""
    if decision.signal in (None, Signal.WAIT):
        return None
    entry_at = decision.candle.closes_at
    end = min(history.fetched_at.replace(second=0, microsecond=0), entry_at + timedelta(days=OUTCOME_MAX_DAYS))
    try:
        rows1 = fetch_rows("1", entry_at, end, get=get, pause=0)
    except Exception as e:  # noqa: BLE001 — any fetch failure is reported, never turned into a result
        return Outcome("unavailable", f"One-minute history could not be fetched ({e}).")
    later = [c for c in history.completed if c.opened_at >= entry_at]
    v, _, minutes = validate(_rows(later), rows1, as_of=history.fetched_at)
    verified = {t: b for t, b in minutes.items() if (t - timedelta(minutes=t.minute % 15)) in v.valid}
    checks = [f"{len(v.valid)} fifteen-minute candles after the entry verified against their 1-minute candles",
              f"{len(v.parity_mismatched)} mismatched, {len(v.incomplete_minutes)} incomplete"]
    if not verified or entry_at not in verified:
        return Outcome("unavailable", "No verified one-minute history from the entry onward.", checks=checks)

    index = {c.opened_at: i for i, c in enumerate(history.completed)}
    emas: dict[datetime, Decimal | None] = {}

    def ema_before(t: datetime) -> Decimal | None:  # EMA5 of the last completed 15m candle, same 299-candle window
        key = t.replace(minute=t.minute - t.minute % 15, second=0, microsecond=0) - BAR
        if key not in emas:
            i = index.get(key)
            emas[key] = None
            if i is not None and i >= WINDOW - 1:
                nxt = history.completed[i + 1].open if i + 1 < len(history.completed) else (
                    history.forming.open if history.forming is not None else None)
                if nxt is not None:
                    emas[key] = evaluate_window(history.completed[i - WINDOW + 1: i + 1], nxt)[1].completed_ema
        return emas[key]

    last = max(verified)
    side = decision.signal.value
    base = simulate_trade(side, entry_at, decision.next_open, verified, ema_before, last, BASELINE,
                          decision.candle.opened_at)
    pess = simulate_trade(side, entry_at, decision.next_open, verified, ema_before, last, PESSIMISTIC,
                          decision.candle.opened_at)
    until = last + MINUTE
    if base.resolved:
        return Outcome("completed", "Historical simulation — not an executed trade.", base, pess, until, checks)
    if base.outcome == OPEN_AT_END:
        return Outcome("open", f"Still open in the simulation: verified one-minute history ends at {until:%H:%M}; "
                               "the result is not known yet.", base, pess, until, checks)
    if base.outcome == DATA_GAP:
        return Outcome("unavailable", f"Simulation stopped at a data gap ({base.exit_at:%Y-%m-%d %H:%M}); no result "
                                      "is shown.", base, pess, until, checks)
    return Outcome("unavailable", base.outcome, base, pess, until, checks)


# --- one inspection -----------------------------------------------------------------------------------------------------


@dataclass
class Inspection:
    candle: Candle
    label: str
    decision: Decision
    rules: list[RuleLine]
    records: list[dict]
    outcome: Outcome | None
    history_note: str


def inspect(candle: Candle, history: History, get: Callable = _http_get, log_path: Path = LIVE_LOG) -> Inspection:
    decision = reconstruct(history, candle)
    rules = rule_lines(decision.ctx) if decision.ctx is not None else []
    outcome = simulate_outcome(history, decision, get) if decision.status == EXACT else None
    gaps = sum(n for _, n in history.gaps)
    note = (f"History: {len(history.completed)} completed 15-minute candles requested at "
            f"{history.fetched_at:%H:%M:%S} (read-only); {gaps} missing, {len(history.bad)} failed validation.")
    return Inspection(candle, completed_label(candle, with_date=True), decision, rules, live_records(candle, log_path),
                      outcome, note)
