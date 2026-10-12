"""Senior EMA Scalper Coach. Teaches reading; the engine is the only authority. Never places or modifies orders.

    python -m bots.xau_screenshot.coach senior                     # one live read (one public request)
    python -m bots.xau_screenshot.coach senior --candles-file FILE # a recorded fixture
    python -m bots.xau_screenshot.coach contest                    # a random recorded scenario
    python -m bots.xau_screenshot.coach contest --scenario ID
    python -m bots.xau_screenshot.coach auto                       # coach every completed 15m candle until Ctrl+C
    python -m bots.xau_screenshot.coach auto --once                # the newest completed candle, then exit
    python -m bots.xau_screenshot.coach desktop                    # the same loop in a desktop window
"""
from __future__ import annotations

import argparse
import random
import sys
import time
from collections.abc import Callable
from datetime import datetime
from pathlib import Path

from bots.xau_screenshot.coach.auto import STATE_PATH, AutoOptions, run_auto
from bots.xau_screenshot.coach.coach import render_senior
from bots.xau_screenshot.coach.context import build_context
from bots.xau_screenshot.coach.grading import BIAS_CHALLENGE, LOG_PATH, detect_bias, grade, log_attempt, render_grade
from bots.xau_screenshot.coach.questions import (
    QUESTIONS,
    answer_key,
    evidence_choices,
    load_scenarios,
    normalize,
    render_scenario,
    usable,
)
from bots.xau_screenshot.config import CHART_TZ, LIVE_CAPTURE_DIR, MARKET_FIXTURE_DIR
from bots.xau_screenshot.live_check import DEFAULT_CLOSE_DELAY_SECONDS, next_evaluation_time
from bots.xau_screenshot.market_data.candles import parse_candles, split_forming
from bots.xau_screenshot.market_data.coindcx_client import CandleResponse, MarketDataError, fetch_candles
from bots.xau_screenshot.rulebook import current


def _parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(prog="python -m bots.xau_screenshot.coach")
    sub = parser.add_subparsers(dest="mode", required=True)

    senior = sub.add_parser("senior", help="Explain the latest completed candle")
    senior.add_argument("--candles-file", type=Path, help="Use a recorded response instead of fetching")
    senior.add_argument("--wait-close", nargs="?", const=DEFAULT_CLOSE_DELAY_SECONDS, type=int, metavar="SECONDS",
                        help="Wait once until SECONDS after the next 15m close, then read")
    senior.add_argument("--save", action="store_true", help=f"Save the fetched response to {LIVE_CAPTURE_DIR}")

    contest = sub.add_parser("contest", help="Answer questions about a recorded scenario, then get graded")
    contest.add_argument("--scenario", help="Scenario id (see --list)")
    contest.add_argument("--seed", type=int, help="Seed for the random scenario pick")
    contest.add_argument("--list", action="store_true", help="List scenario ids and exit")
    contest.add_argument("--fixtures-dir", type=Path, default=MARKET_FIXTURE_DIR, help=argparse.SUPPRESS)
    contest.add_argument("--log", type=Path, default=LOG_PATH, help=argparse.SUPPRESS)

    auto = sub.add_parser("auto", help="Coach each completed 15m candle automatically (read-only, no orders)")
    auto.add_argument("--once", action="store_true", help="Process the newest completed candle once, then exit")
    auto.add_argument("--no-question", action="store_true", help="Show the coach output only; do not ask a question")
    auto.add_argument("--delay", type=int, default=DEFAULT_CLOSE_DELAY_SECONDS, metavar="SECONDS",
                      help=f"Seconds after each 15m close before fetching (default {DEFAULT_CLOSE_DELAY_SECONDS})")
    auto.add_argument("--state", type=Path, default=STATE_PATH, help=argparse.SUPPRESS)
    auto.add_argument("--log", type=Path, default=LOG_PATH, help=argparse.SUPPRESS)

    desktop = sub.add_parser("desktop", help="The auto loop in a desktop window with Rule 1-6 buttons (read-only)")
    desktop.add_argument("--once", action="store_true", help="Process the newest completed candle once")
    desktop.add_argument("--delay", type=int, default=DEFAULT_CLOSE_DELAY_SECONDS, metavar="SECONDS",
                         help=f"Seconds after each 15m close before fetching (default {DEFAULT_CLOSE_DELAY_SECONDS})")
    desktop.add_argument("--state", type=Path, default=STATE_PATH, help=argparse.SUPPRESS)
    desktop.add_argument("--log", type=Path, default=LOG_PATH, help=argparse.SUPPRESS)
    profile = sub.add_parser("profile", help="Your learning profile from the learning log (read-only)")
    profile.add_argument("--log", type=Path, default=LOG_PATH, help=argparse.SUPPRESS)
    return parser


def run_senior(args, fetch: Callable[[], CandleResponse], sleep: Callable[[float], None],
               clock: Callable[[], datetime], say: Callable[[str], None], warn: Callable[[str], None]) -> int:
    if args.wait_close is not None and not args.candles_file:
        now = clock()
        target = next_evaluation_time(now, args.wait_close)
        warn(f"Waiting until {target:%H:%M:%S} for the 15m close; Ctrl+C to abort")
        sleep((target - now).total_seconds())
    try:
        response = CandleResponse.from_file(args.candles_file) if args.candles_file else fetch()
        candles = parse_candles(response.payload)
    except (MarketDataError, OSError, ValueError, KeyError) as e:
        warn(f"Market data unavailable: {e}")
        return 1
    if args.save and not args.candles_file:
        warn(f"Saved candles: {response.save(LIVE_CAPTURE_DIR)}")
    say(render_senior(build_context(split_forming(candles, response.fetched_at), response.fetched_at,
                                    current().version)))
    return 0


def _ask(question, ask: Callable[[str], str], say: Callable[[str], None]) -> str:
    while True:
        value = normalize(question, ask(f"{question.prompt} [{' / '.join(question.choices)}]: "))
        if value is not None:
            return value
        say(f"Please answer one of: {', '.join(question.choices)}")


def _ask_evidence(choices, ask, say) -> tuple[tuple[int, ...], str]:
    say("6. Why? Pick 1-2 pieces of evidence (e.g. 1 or 1,4), or type your reasoning:")
    for i, choice in enumerate(choices, 1):
        say(f"   {i}. {choice.text}")
    free_text = ""
    challenged = False
    while True:
        raw = ask("Evidence: ").strip()
        parts = [p.strip() for p in raw.replace(" ", ",").split(",") if p.strip()]
        if parts and all(p.isdigit() for p in parts):
            picked = tuple(dict.fromkeys(int(p) - 1 for p in parts))
            if 1 <= len(picked) <= 2 and all(0 <= i < len(choices) for i in picked):
                return picked, free_text
            say("Pick one or two numbers from the list.")
            continue
        if raw:
            free_text = (free_text + " " + raw).strip()
            if detect_bias(raw) and not challenged:
                say(BIAS_CHALLENGE + " Pick 1-2 numbered facts from the list.")
                challenged = True
                continue
            say("Noted. Now pick 1-2 numbered facts from the list.")
            continue
        say("Pick one or two numbers from the list.")


def run_contest(args, ask: Callable[[str], str], say: Callable[[str], None]) -> int:
    scenarios = load_scenarios(args.fixtures_dir)
    if args.list:
        for sid in scenarios:
            say(sid)
        return 0
    if args.scenario:
        if args.scenario not in scenarios:
            say(f"Unknown scenario {args.scenario}; use --list")
            return 2
        scenario = scenarios[args.scenario]
        ctx = build_context(scenario.series, scenario.now, current().version)
        if not usable(ctx):
            say(f"Scenario {args.scenario} has UNCLEAR structure; pick another")
            return 2
    else:
        rng = random.Random(args.seed)
        ids = list(scenarios)
        rng.shuffle(ids)
        for sid in ids:
            scenario = scenarios[sid]
            ctx = build_context(scenario.series, scenario.now, current().version)
            if usable(ctx):
                break
        else:
            say("No usable scenario in the recorded fixtures.")
            return 2

    say(render_scenario(scenario, ctx))
    say("")
    answers = {q.key: _ask(q, ask, say) for q in QUESTIONS}
    choices = evidence_choices(ctx)
    picked, free_text = _ask_evidence(choices, ask, say)

    g = grade(ctx, answer_key(ctx), answers, choices, picked)
    say("")
    say(render_grade(g))
    say("")
    say(render_senior(ctx))
    record_answers = answers | {"evidence": [choices[i].text for i in picked]}
    if free_text:
        record_answers["free_text"] = free_text
        record_answers["bias_phrases"] = detect_bias(free_text)
    say(f"\n(saved to {log_attempt(scenario.id, record_answers, g, args.log)})")
    return 0


def main(argv: list[str] | None = None, ask: Callable[[str], str] = input, say: Callable[[str], None] = print,
         fetch: Callable[[], CandleResponse] = fetch_candles, sleep: Callable[[float], None] = time.sleep,
         clock: Callable[[], datetime] = lambda: datetime.now(CHART_TZ)) -> int:
    args = _parser().parse_args(argv)
    if args.mode == "senior":
        return run_senior(args, fetch, sleep, clock, say, lambda m: print(m, file=sys.stderr))
    if args.mode == "auto":
        opts = AutoOptions(once=args.once, ask_question=not args.no_question, close_delay=args.delay,
                           state_path=args.state, log_path=args.log)
        return run_auto(opts, fetch, sleep, clock, ask, say)
    if args.mode == "profile":
        from bots.xau_screenshot.coach.profile import build_profile, profile_lines

        say("\n".join(profile_lines(build_profile(args.log))))
        return 0
    if args.mode == "desktop":
        from bots.xau_screenshot.coach.desktop import run_desktop

        opts = AutoOptions(once=args.once, close_delay=args.delay, state_path=args.state, log_path=args.log)
        from bots.xau_screenshot.coach.htf_context import HtfSource

        return run_desktop(opts, fetch, clock, context_source=HtfSource())
    return run_contest(args, ask, say)
