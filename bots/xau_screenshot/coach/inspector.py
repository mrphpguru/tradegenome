"""Historical Candle Inspector (Stage 1, approved 2026-10-10) — read-only reconstruction of one past candle.

What the six-rule engine decided at a completed candle (replayed with the coach's own pipeline on the 299-candle
window a live fetch holds, at close + 20 s, under the active rulebook version), why, what happened next under the
canonical ladder engine (the Trade Simulator's, via the shared door), and what the trader answered then. Nothing here
trades, writes, or changes the live coach.
"""
from __future__ import annotations

import json
from collections.abc import Callable
from dataclasses import dataclass, field
from datetime import datetime
from decimal import Decimal
from pathlib import Path

from bots.xau_screenshot.backtest.history import MINUTE, _http_get, fetch_rows, parse_series
from bots.xau_screenshot.backtest.ladder import Snapshot, StopPolicyError
from bots.xau_screenshot.backtest.ladder_backtest import END_CLOSED, END_INCOMPLETE, TP2_TITLES, classify
from bots.xau_screenshot.backtest.ladder_inputs import run_signal
from bots.xau_screenshot.backtest.replay import DECISION_DELAY, WINDOW
from bots.xau_screenshot.coach.context import RULE_NAMES, CoachContext, build_context, completed_label, rule_failures
from bots.xau_screenshot.config import CHART_TZ, REPO_ROOT
from bots.xau_screenshot.market_data.candles import BAR, Candle, CandleSeries
from bots.xau_screenshot.models import Signal
from bots.xau_screenshot.rulebook import current
from bots.xau_screenshot.rulebook.store import BUILTIN, Version

HISTORY_BARS = 340  # a full 299-candle window behind each of the 40 visible Market Map candles
LIVE_LOG = REPO_ROOT / "storage" / "bot-coach" / "attempts.jsonl"  # read only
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


def fetch_history(now: datetime | None = None, get: Callable = _http_get, bars: int = HISTORY_BARS) -> History:
    now = now or datetime.now(CHART_TZ)
    rows = fetch_rows("15", now - BAR * bars, now, get=get, pause=0)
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


def reconstruct(history: History, candle: Candle, version: Version | None = None) -> Decision:
    """The engine's decision at `candle` under `version` (None = the active version)."""
    window, next_open, why = _window(history, candle)
    if window is None:
        return Decision(candle, UNAVAILABLE, why)
    candle = window[-1]  # the history's own candle (same open time): the facts shown are the replayed ones
    forming = Candle(candle.closes_at, next_open, next_open, next_open, next_open)
    ctx = build_context(CandleSeries(window, forming), candle.closes_at + DECISION_DELAY, version)
    return Decision(candle, EXACT, "Replayed with the existing six-rule engine on the 299 completed candles a live "
                                   "fetch holds at this close. Rule 2 uses the next candle's open as the live price "
                                   "(the live coach used the price about 20 s later).",
                    ctx, next_open, window[0].opened_at)


def rule_lines(ctx: CoachContext) -> list[RuleLine]:
    from bots.xau_screenshot.coach.desktop import build_view  # the cockpit's own rule rows and values

    view = build_view(ctx, None, context=False)  # the rule rows only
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
    """What happened next under the canonical ladder engine and the decision's rulebook version."""

    status: str  # "completed" | "open" | "unavailable"
    note: str
    final: Snapshot | None = None  # the engine's last snapshot
    version: Version | None = None
    policy: str = ""
    tp2: str = ""
    entry_at: datetime | None = None
    exit_at: datetime | None = None
    exit_reason: str = ""
    verified_until: datetime | None = None
    checks: list[str] = field(default_factory=list)

    @property
    def resolved(self) -> bool:
        return self.status == "completed"

    @property
    def summary(self) -> str:
        """One line: exit reason and the engine's realized (and, when open, unrealized) point-lots."""
        f = self.final
        if f is None:
            return self.note
        if self.resolved:
            return f"{self.exit_reason} · realized {f.realized:+.2f} point-lots · exit {self.exit_at:%m-%d %H:%M}"
        return f"{self.note} · realized {f.realized:+.2f}, unrealized {f.unrealized:+.2f} point-lots (a mark)"


def simulate_outcome(history: History, decision: Decision, get: Callable = _http_get,
                     rows1: list[dict] | None = None, version: Version | None = None) -> Outcome | None:
    """None for WAIT (no trade). The decision's rulebook version (or `version`) decides every trade rule: its default
    stop policy and TP2 choice through the canonical ladder engine. One-minute data is used only inside verified
    15-minute candles. `rows1`: one-minute rows already fetched (one request shared by a day's signals)."""
    from bots.xau_screenshot.backtest.ladder import horizon
    from bots.xau_screenshot.coach.simulator import LoaderError, assemble

    if decision.signal in (None, Signal.WAIT):
        return None
    version = version or (decision.ctx.rules if decision.ctx is not None else BUILTIN)
    rules = version.rules
    entry_at = decision.candle.closes_at
    end = min(history.fetched_at.replace(second=0, microsecond=0), entry_at + horizon(rules))
    try:
        data = assemble(history, decision, end, get, cache_dir=None, rows1=rows1, pause=0)  # its own request
    except LoaderError as e:
        return Outcome("unavailable", str(e), version=version)
    if entry_at not in data.minutes:
        return Outcome("unavailable", "No verified one-minute history from the entry onward.", version=version,
                       checks=data.checks)
    policy, tp2 = rules.stop_policy, rules.tp2_mode
    try:
        snaps = run_signal(data.signal_input(), tp2, policy, rules=rules)
    except StopPolicyError as e:
        return Outcome("unavailable", f"Rule set {version.id}: {e}", version=version, policy=policy, tp2=tp2,
                       checks=data.checks)
    final = snaps[-1]
    end_kind, reason, exit_at, _ = classify(final)
    until = max(data.minutes) + MINUTE
    common = dict(final=final, version=version, policy=policy, tp2=tp2, entry_at=entry_at, exit_at=exit_at,
                  exit_reason=reason, verified_until=until, checks=data.checks)
    if end_kind == END_CLOSED:
        return Outcome("completed", f"Historical simulation (ladder, rules {version.id}, TP2 {TP2_TITLES[tp2]}) — "
                                    "not an executed trade.", **common)
    if end_kind == END_INCOMPLETE:
        return Outcome("unavailable", f"Simulation stopped at a data gap ({final.events[-1].at:%Y-%m-%d %H:%M}); no "
                                      "result is shown.", **common)
    return Outcome("open", f"Still open in the simulation: verified one-minute history ends at {until:%H:%M}; the "
                           "result is not known yet.", **common)


def outcome_lines(out: Outcome) -> list[tuple[str, str]]:
    """(text, style) lines describing a ladder outcome; style is "bold", "muted", "warn" or ""."""
    lines = [(out.note, "bold")]
    f, v = out.final, out.version
    if v is not None:
        lines.append((f"Rule set {v.id} · {v.hash}" + (f" · stop policy {f.stop_plan.title} · TP2 "
                                                       f"{TP2_TITLES.get(out.tp2, out.tp2)}" if f else ""), "muted"))
    if f is None:
        return lines
    lines.append((f"Entry 1 {f.entries[0].price} at {out.entry_at:%Y-%m-%d %H:%M} — the next candle's open · initial "
                  f"stop {f.stop_plan.selected} ({f.stop_plan.distance} from E1)", "muted"))
    lines += [(f"{e.at:%m-%d %H:%M}  {e.text}", "warn" if e.ambiguous else "") for e in f.events]
    if out.resolved:
        lines.append((f"Exit reason: {out.exit_reason} · realized {f.realized:+.2f} point-lots (price points × lots, "
                      "gross, no fees)", "bold"))
    else:
        lines.append((f"Realized {f.realized:+.2f} · unrealized {f.unrealized:+.2f} point-lots (marked at the last "
                      "verified close — a mark, not an exit)", "bold"))
    if f.ambiguous:
        lines.append((f"⚠ {f.ambiguous} ambiguous 1-minute candle(s) in this trade.", "warn"))
    return lines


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


def inspect(candle: Candle, history: History, get: Callable = _http_get, log_path: Path = LIVE_LOG,
            version: Version | None = None) -> Inspection:
    """`version`: the rulebook version to reconstruct and simulate with (None = the active version)."""
    version = version or current().version
    decision = reconstruct(history, candle, version)
    rules = rule_lines(decision.ctx) if decision.ctx is not None else []
    outcome = simulate_outcome(history, decision, get) if decision.status == EXACT else None
    gaps = sum(n for _, n in history.gaps)
    note = (f"History: {len(history.completed)} completed 15-minute candles requested at "
            f"{history.fetched_at:%H:%M:%S} (read-only); {gaps} missing, {len(history.bad)} failed validation.")
    candle = decision.candle
    return Inspection(candle, completed_label(candle, with_date=True), decision, rules, live_records(candle, log_path),
                      outcome, note)


# --- Stage 2: past-signal markers (approved 2026-10-10) ------------------------------------------------------------------


class HistoryCache:
    """One read-only 340-candle request shared by the markers and the Candle Inspector, renewed once a newer
    15-minute candle has closed (so markers are never computed from a stale history)."""

    def __init__(self, fetch: Callable[[datetime], History] | None = None,
                 clock: Callable[[], datetime] | None = None) -> None:
        import threading

        self._fetch = fetch or (lambda now: fetch_history(now=now))
        self._clock = clock or (lambda: datetime.now(CHART_TZ))
        self._history: History | None = None
        self._lock = threading.Lock()

    @staticmethod
    def _bar(t: datetime) -> datetime:
        return t.replace(minute=t.minute - t.minute % 15, second=0, microsecond=0)

    def get(self) -> History:
        with self._lock:
            now = self._clock()
            if self._history is None or self._bar(now) > self._bar(self._history.fetched_at):
                self._history = self._fetch(now)
            return self._history


def live_decisions(path: Path = LIVE_LOG) -> dict[datetime, str]:
    """Candle open -> the live coach's last logged decision (read-only; malformed lines skipped)."""
    out: dict[datetime, str] = {}
    if not path.exists():
        return out
    for line in path.read_text(encoding="utf-8").splitlines():
        try:
            row = json.loads(line)
            out[datetime.fromisoformat(row["candle"])] = row["decision"]
        except (json.JSONDecodeError, KeyError, TypeError, ValueError):
            continue
    return out


@dataclass(frozen=True)
class Marker:
    opened_at: datetime
    replay: str | None  # BUY / SELL / WAIT from the replay (None: not reconstructed)
    live: str | None  # the live coach's logged decision, when one exists

    @property
    def differs(self) -> bool:
        return self.live is not None and self.replay is not None and self.live != self.replay


@dataclass
class PastSignals:
    for_last: datetime  # the chart's newest completed candle these markers were computed for
    markers: dict[datetime, Marker]  # BUY/SELL replays, plus any candle whose live log differs from the replay
    replayed: int
    unavailable: list[tuple[datetime, str]]

    def count(self, signal: str) -> int:
        return sum(1 for m in self.markers.values() if m.replay == signal)

    @property
    def discrepancies(self) -> int:
        return sum(1 for m in self.markers.values() if m.differs)


def past_signals(history: History, candles, log_path: Path = LIVE_LOG,
                 version: Version | None = None) -> PastSignals:
    """Replay every chart candle with the Stage 1 reconstruction. WAIT never becomes a marker; a candle that cannot
    be reconstructed exactly (or whose history candle differs from the chart's) is listed, not guessed."""
    version = version or current().version  # one version for every marker
    by_open = {c.opened_at: c for c in history.completed}
    live = live_decisions(log_path)
    markers, unavailable, replayed = {}, [], 0
    for c in candles:
        h = by_open.get(c.opened_at)
        if h is None:
            unavailable.append((c.opened_at, "not in the requested history"))
            continue
        if (h.open, h.high, h.low, h.close) != (c.open, c.high, c.low, c.close):
            unavailable.append((c.opened_at, "the history candle differs from the chart's candle"))
            continue
        d = reconstruct(history, h, version)
        if d.status != EXACT:
            unavailable.append((c.opened_at, d.reason))
            continue
        replayed += 1
        m = Marker(c.opened_at, d.signal.value, live.get(c.opened_at))
        if m.replay != "WAIT" or m.differs:
            markers[c.opened_at] = m
    return PastSignals(candles[-1].opened_at, markers, replayed, unavailable)
