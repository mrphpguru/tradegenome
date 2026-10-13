"""Stage 3 — Today's Timeline (approved 2026-10-10): every completed candle of today (chart time), replayed with
the Stage 1 inspector, with the simulated outcome of each BUY/SELL and the trader's logged answer. Read-only.
"""
from __future__ import annotations

from collections.abc import Callable
from dataclasses import dataclass
from datetime import datetime, timedelta
from pathlib import Path

from bots.xau_screenshot.backtest.history import _http_get, fetch_rows
from bots.xau_screenshot.backtest.replay import WINDOW
from bots.xau_screenshot.coach.context import RULE_NAMES, rule_failures
from bots.xau_screenshot.coach.inspector import (
    EXACT,
    LIVE_LOG,
    Decision,
    History,
    Outcome,
    fetch_history,
    reconstruct,
    simulate_outcome,
)
from bots.xau_screenshot.config import CHART_TZ
from bots.xau_screenshot.market_data.candles import BAR, Candle
from bots.xau_screenshot.models import Signal
from bots.xau_screenshot.rulebook import current
from bots.xau_screenshot.rulebook.store import Version
from bots.xau_screenshot.sessions import trading_day_start

import json


@dataclass(frozen=True)
class Answer:
    rule: int | None
    score: int | None
    user_decision: str
    live_decision: str | None


@dataclass(frozen=True)
class TimelineRow:
    candle: Candle
    decision: Decision
    why: str  # blocking rules for WAIT, "all six rules" for a signal, the reason when unavailable
    outcome: Outcome | None
    overlaps: datetime | None  # a simulated position opened at this time was still open at this decision
    answer: Answer | None

    @property
    def signal(self) -> str:
        return self.decision.signal.value if self.decision.status == EXACT else "n/a"

    @property
    def outcome_text(self) -> str:
        o = self.outcome
        if self.decision.status != EXACT:
            return "unavailable"
        if o is None:
            return "no trade (WAIT)"
        if o.status == "completed":
            return f"{o.exit_reason} · {o.final.realized:+.2f} point-lots"
        return "still open" if o.status == "open" else "unavailable"

    @property
    def answer_text(self) -> str:
        a = self.answer
        if a is None:
            return "not answered"
        parts = [f"Rule {a.rule} {'✓' if a.score == 100 else '✗'}" if a.rule is not None and a.score is not None
                 else "no graded answer"]
        if a.user_decision not in ("none", ""):
            parts.append(a.user_decision.replace("_", " — "))
        return " · ".join(parts)


@dataclass
class Timeline:
    day: datetime
    fetched_at: datetime
    rows: list[TimelineRow]
    history: History | None = None  # the read-only history the rows were replayed from (reused by the inspector)

    def count(self, signal: str) -> int:
        return sum(1 for r in self.rows if r.signal == signal)

    @property
    def answered(self) -> int:
        return sum(1 for r in self.rows if r.answer is not None)


def day_start(now: datetime) -> datetime:
    """The trading day starts at 05:30 IST (00:00 UTC), not at IST midnight."""
    return trading_day_start(now)


def answers(path: Path = LIVE_LOG) -> dict[datetime, Answer]:
    out: dict[datetime, Answer] = {}
    if not path.exists():
        return out
    for line in path.read_text(encoding="utf-8").splitlines():
        try:
            row = json.loads(line)
            out[datetime.fromisoformat(row["candle"])] = Answer((row.get("answers") or {}).get("rule"),
                                                               row.get("score"), row.get("user_decision") or "none",
                                                               row.get("decision"))
        except (json.JSONDecodeError, KeyError, TypeError, ValueError):
            continue
    return out


def _why(decision: Decision) -> str:
    if decision.status != EXACT:
        return decision.reason
    e = decision.ctx.evaluation
    if e.signal is not Signal.WAIT:
        return "all six rules hold"
    return "; ".join(f"Rule {n} ({RULE_NAMES[n]})" for n, _ in rule_failures(e)) or "no rule result"


def build_timeline(now: datetime | None = None, get: Callable = _http_get, log_path: Path = LIVE_LOG,
                   history: History | None = None, version: Version | None = None) -> Timeline:
    """Today's decisions and their ladder outcomes under one rulebook version (None = the active one)."""
    version = version or current().version
    now = now or datetime.now(CHART_TZ)
    start = day_start(now)
    today = int((now - start) / BAR) + 1
    history = history or fetch_history(now=now, get=get, bars=WINDOW + today + 1)
    candles = [c for c in history.completed if c.opened_at >= start]
    decisions = [reconstruct(history, c, version) for c in candles]
    entries = [d.candle.closes_at for d in decisions if d.status == EXACT and d.signal is not Signal.WAIT]
    rows1, failure = None, None
    if entries:
        try:
            rows1 = fetch_rows("1", entries[0], now.replace(second=0, microsecond=0), get=get, pause=0)
        except Exception as e:  # noqa: BLE001 — every outcome then says why it is unavailable
            failure = Outcome("unavailable", f"One-minute history could not be fetched ({e}).", version=version)
    logged = answers(log_path)
    rows, open_until, opened_at = [], None, None
    for d in decisions:
        outcome = None
        if d.status == EXACT and d.signal is not Signal.WAIT:
            outcome = simulate_outcome(history, d, get, rows1, version) if rows1 is not None else failure
        decided = d.candle.closes_at + timedelta(seconds=20)
        is_signal = outcome is not None
        overlaps = opened_at if is_signal and open_until is not None and decided < open_until else None
        if outcome is not None and overlaps is None and outcome.final is not None:
            opened_at = outcome.entry_at
            open_until = outcome.exit_at if outcome.resolved else datetime.max.replace(tzinfo=CHART_TZ)
        rows.append(TimelineRow(d.candle, d, _why(d), outcome, overlaps, logged.get(d.candle.opened_at)))
    return Timeline(start, history.fetched_at, rows, history)
