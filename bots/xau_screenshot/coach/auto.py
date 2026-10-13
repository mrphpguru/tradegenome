"""Automatic candle-close coach: once per completed 15m candle, fetch -> engine -> compact coach -> one question.

Read-only: one public CoinDCX candle request per analysis (+1 live check). Never places or modifies orders.
The engine's BUY/SELL/WAIT is printed as-is; the coach only explains it.
"""
from __future__ import annotations

import json
from collections.abc import Callable
from dataclasses import dataclass
from typing import Protocol
from datetime import datetime
from pathlib import Path

from bots.xau_screenshot.coach.coach import _p, render_compact
from bots.xau_screenshot.coach.context import CoachContext, build_context, completed_label, rule_failures
from bots.xau_screenshot.coach.early_watch import LOG_NAME as EARLY_LOG_NAME
from bots.xau_screenshot.coach.early_watch import early_watch, log_alerts
from bots.xau_screenshot.coach.grading import (
    BIAS_CHALLENGE,
    LOG_PATH,
    Grade,
    detect_bias,
    grade_rule_answer,
    log_attempt,
    render_grade,
)
from bots.xau_screenshot.coach.location import decision_time_facts, learning_context
from bots.xau_screenshot.coach.questions import RuleQuestion, parse_rule_answer, rule_question
from bots.xau_screenshot.config import CHART_TZ, REPO_ROOT
from bots.xau_screenshot.live_check import DEFAULT_CLOSE_DELAY_SECONDS, next_evaluation_time
from bots.xau_screenshot.market_data.candles import CandleSeries, parse_candles, split_forming
from bots.xau_screenshot.market_data.coindcx_client import CandleResponse, MarketDataError
from bots.xau_screenshot.models import EmaPosition, Signal
from bots.xau_screenshot.rulebook import RulebookStore, Version, current
from bots.xau_screenshot.rules import expected_completed_candle_open

STATE_PATH = REPO_ROOT / "storage" / "bot-coach" / "auto_state.json"
NETWORK_RETRY_SECONDS = 30
STALE_RETRY_SECONDS = 10
STALE_MAX_RETRIES = 6
LIVE_CHECK_DELAY_SECONDS = 60


@dataclass(frozen=True)
class AutoOptions:
    once: bool = False
    ask_question: bool = True
    close_delay: int = DEFAULT_CLOSE_DELAY_SECONDS
    state_path: Path = STATE_PATH
    log_path: Path = LOG_PATH
    rules_dir: Path | None = None  # the rulebook store (default storage/bot-rules); read for every coached candle
    early_log_path: Path | None = None  # None: beside the learning log (storage/bot-coach/early_watch.jsonl)


def active_version(opts: AutoOptions, ui=None) -> Version:
    """The active rulebook version; an unusable saved pointer is reported (the built-in v1.0 is then used)."""
    active = current(RulebookStore(opts.rules_dir))
    if active.warning and ui is not None:
        ui.message(f"Rulebook: {active.warning}")
    return active.version


def load_last_processed(path: Path) -> datetime | None:
    try:
        return datetime.fromisoformat(json.loads(path.read_text(encoding="utf-8"))["last_candle"])
    except (OSError, ValueError, KeyError, TypeError):
        return None


def save_last_processed(path: Path, candle_open: datetime) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps({"last_candle": candle_open.isoformat()}), encoding="utf-8")


def _fetch_series(fetch: Callable[[], CandleResponse]) -> tuple[CandleSeries, datetime]:
    response = fetch()
    return split_forming(parse_candles(response.payload), response.fetched_at), response.fetched_at


def render_live_check(before: CoachContext, after: CoachContext, at: datetime) -> str:
    """Only the live part moves; the completed candle is not re-described."""
    a, b = after.evaluation, before.evaluation
    snap = after.diagnostics.snapshot
    lines = [
        f"Live check {at:%H:%M:%S} (completed candle {completed_label(before.diagnostics.latest)} unchanged):",
        f"  Live: {snap.live_price}  EMA5: {_p(snap.live_ema)}  -> Live price vs EMA: {a.price_vs_ema.value}",
    ]
    if a.signal is b.signal:
        lines.append(f"  Decision: {a.signal.value} (unchanged)")
    else:
        lines.append(f"  Decision now: {a.signal.value} (was {b.signal.value})")
    if a.price_vs_ema is not b.price_vs_ema and a.signal.value == "WAIT" and a.price_vs_ema is not EmaPosition.UNCLEAR:
        lines.append(f"  Reason: Rule 2 currently fails — live price is {a.price_vs_ema.value.lower()} EMA5.")
    return "\n".join(lines)


class Presenter(Protocol):
    """Where a coached candle is shown and answered. The console and the desktop window both implement it."""

    def message(self, text: str) -> None: ...
    def show_candle(self, ctx: CoachContext, question: RuleQuestion | None) -> None: ...
    def get_answer(self, ctx: CoachContext, question: RuleQuestion) -> tuple[int | None, str] | None: ...
    def show_grade(self, grade: Grade) -> None: ...
    def show_live(self, before: CoachContext, after: CoachContext, at: datetime) -> None: ...
    # Optional (Phase 6A): the ungraded personal decision on BUY/SELL candles. Presenters without it are skipped.
    # def get_decision(self, ctx: CoachContext) -> tuple[str, str] | tuple[str, str, datetime] | None: ...
    # (the optional third item is when the choice was made; without it the loop's clock time is used)


_DECISION_KEYS = {"e": "enter", "enter": "enter", "l": "skip_location", "skip_location": "skip_location",
                  "o": "skip_other", "skip_other": "skip_other"}


def parse_decision(raw: str) -> tuple[str, str] | None:
    """'l price already moved' -> ('skip_location', 'price already moved'). Unknown or empty -> None."""
    head, _, rest = (raw or "").strip().partition(" ")
    choice = _DECISION_KEYS.get(head.lower())
    return None if choice is None else (choice, rest.strip())


class ConsolePresenter:
    def __init__(self, ask: Callable[[str], str], say: Callable[[str], None]) -> None:
        self._ask, self._say = ask, say

    def message(self, text: str) -> None:
        self._say(text)

    def show_candle(self, ctx: CoachContext, question: RuleQuestion | None) -> None:
        self._say(render_compact(ctx, question.prompt if question else None))

    def get_answer(self, ctx: CoachContext, question: RuleQuestion) -> tuple[int | None, str] | None:
        try:
            raw = self._ask("Answer (1-6, optionally with your reasoning; Enter to skip): ")
        except EOFError:
            raw = ""
        if not raw.strip():
            self._say("Skipped (not logged).")
            return None
        return parse_rule_answer(raw)

    def show_grade(self, grade: Grade) -> None:
        self._say(render_grade(grade))

    def show_live(self, before: CoachContext, after: CoachContext, at: datetime) -> None:
        self._say(render_live_check(before, after, at))

    def get_decision(self, ctx: CoachContext) -> tuple[str, str] | None:
        try:
            raw = self._ask("Your decision (ungraded): e = Enter, l = Skip — location, o = Skip — other, "
                            "optionally with your reasoning; Enter to skip: ")
        except EOFError:
            raw = ""
        return parse_decision(raw)


def _live_check(ctx: CoachContext, expected: datetime, ui: Presenter, fetch) -> CoachContext | None:
    try:
        series, fetched_at = _fetch_series(fetch)
    except (MarketDataError, OSError, ValueError, KeyError) as e:
        ui.message(f"Live check unavailable: {e}")
        return None
    if not series.completed or series.completed[-1].opened_at != expected:
        ui.message("Live check skipped: a newer candle has closed; it is handled next.")
        return None
    after = build_context(series, fetched_at, ctx.rules)  # the same rule set as the candle being coached
    ui.show_live(ctx, after, fetched_at)
    return after


def _decision_facts(ctx: CoachContext, live: CoachContext | None, decided_at: datetime) -> dict:
    """The decision may be clicked before the live check finished: use the live facts only if they came first."""
    if live is not None and live.as_of is not None and live.as_of <= decided_at:
        return decision_time_facts(live, decided_at, "live_check")
    return decision_time_facts(ctx, decided_at, "analysis")


def _coach_candle(ctx: CoachContext, expected: datetime, opts: AutoOptions, ui: Presenter, fetch, sleep,
                  clock: Callable[[], datetime] | None = None) -> None:
    question = rule_question(ctx) if opts.ask_question else None
    if ctx.series is not None and ctx.diagnostics.latest is not None:
        log_alerts(ctx.diagnostics.latest, early_watch(ctx.series.completed), ctx.evaluation.signal.value,
                   [n for n, _ in rule_failures(ctx.evaluation)],
                   opts.early_log_path or opts.log_path.with_name(EARLY_LOG_NAME))
    ui.show_candle(ctx, question)

    rule, text, g = None, "", None
    if question is not None:
        answer = ui.get_answer(ctx, question)
        if answer is not None:
            rule, text = answer
            g = grade_rule_answer(question, rule, text)
            ui.show_grade(g)
    else:
        sleep(LIVE_CHECK_DELAY_SECONDS)

    live = _live_check(ctx, expected, ui, fetch)

    if question is None:
        return
    # Phase 6A: ungraded personal decision, BUY/SELL only, asked after the live check so it never delays it.
    # Never graded, never fed back to the engine.
    user_decision, decision_text, decided_at = "none", "", None
    decide = getattr(ui, "get_decision", None)
    if ctx.evaluation.signal is not Signal.WAIT and decide is not None:
        chosen = decide(ctx)
        if chosen is not None:
            user_decision, decision_text = chosen[0], chosen[1]
            decided_at = chosen[2] if len(chosen) > 2 else (clock or (lambda: datetime.now(CHART_TZ)))()
            found = detect_bias(decision_text)
            if found:
                ui.message(f"{BIAS_CHALLENGE} (detected: {', '.join(found)})")

    if g is not None or user_decision != "none":
        log_attempt(
            f"live@{expected:%Y%m%d_%H%M}",
            {"rule": rule, "text": text},
            g,
            opts.log_path,
            extra={
                "candle": expected.isoformat(),
                "decision": ctx.evaluation.signal.value,
                "question": question.prompt,
                "bias": detect_bias(text),
                "context": learning_context(ctx, question.accepted),
                "user_decision": user_decision,
                "decision_reasoning": decision_text,
                "decision_bias": detect_bias(decision_text),
                # `context` above is the completed-candle analysis snapshot; this is what was on screen at the choice
                "decision_time": None if decided_at is None else _decision_facts(ctx, live, decided_at),
            },
        )


def _show_already_coached(expected: datetime, target: datetime, ui: Presenter, fetch,
                          opts: AutoOptions) -> None:
    """Startup review of the newest completed candle when it was already coached: shown with no question, nothing
    graded or logged, auto_state unchanged — so the coach is useful while the next candle forms."""
    try:
        series, fetched_at = _fetch_series(fetch)
    except (MarketDataError, OSError, ValueError, KeyError) as e:
        ui.message(f"Market data unavailable ({e}); waiting for the next close at {target:%H:%M}.")
        return
    if not series.completed or series.completed[-1].opened_at != expected:
        ui.message(f"Waiting for the next close at {target:%H:%M}.")
        return
    ctx = build_context(series, fetched_at, active_version(opts, ui))
    ui.show_candle(ctx, None)
    ui.message(f"Candle {completed_label(ctx.diagnostics.latest)} was already coached — shown again for review "
               f"(no question, nothing logged). Next candle is coached at {target:%H:%M}.")


def run_auto(
    opts: AutoOptions,
    fetch: Callable[[], CandleResponse],
    sleep: Callable[[float], None],
    clock: Callable[[], datetime],
    ask: Callable[[str], str],
    say: Callable[[str], None],
    max_candles: int | None = None,
    presenter: Presenter | None = None,
) -> int:
    ui = presenter or ConsolePresenter(ask, say)
    last = load_last_processed(opts.state_path)
    processed = 0
    stale_tries = 0
    startup = True  # the first pass only: a restart inside an already-coached candle
    ui.message("XAU coach auto: one analysis per completed 15m candle. Read-only, no orders. Ctrl+C to stop.")

    while True:
        now = clock()
        expected = expected_completed_candle_open(now)
        first, startup = startup, False

        if last is not None and expected <= last:
            if opts.once:
                ui.message(f"Candle {expected:%H:%M} already processed.")
                return 0
            target = next_evaluation_time(now, opts.close_delay)
            if first and expected == last:  # a restart inside a coached candle: show it, don't re-coach it
                _show_already_coached(expected, target, ui, fetch, opts)
            sleep((target - now).total_seconds())
            continue

        try:
            series, fetched_at = _fetch_series(fetch)
        except (MarketDataError, OSError, ValueError, KeyError) as e:
            ui.message(f"Market data unavailable ({e}); retrying in {NETWORK_RETRY_SECONDS}s. No candle marked processed.")
            if opts.once:
                return 1
            sleep(NETWORK_RETRY_SECONDS)
            continue

        latest = series.completed[-1].opened_at if series.completed else None
        if latest != expected:
            stale_tries += 1
            if stale_tries <= STALE_MAX_RETRIES:
                ui.message(f"CoinDCX has not published the {expected:%H:%M} candle yet; retrying in {STALE_RETRY_SECONDS}s.")
                sleep(STALE_RETRY_SECONDS)
                continue
            ui.message(f"Skipping {expected:%H:%M}: the data did not include it after {STALE_MAX_RETRIES} retries.")

        # Marked before the question so an interrupted answer never causes the candle to be coached twice.
        stale_tries = 0
        last = expected
        save_last_processed(opts.state_path, expected)
        if latest == expected:
            _coach_candle(build_context(series, fetched_at, active_version(opts, ui)), expected, opts, ui, fetch,
                          sleep, clock)
            processed += 1
        if opts.once or (max_candles is not None and processed >= max_candles):
            return 0
