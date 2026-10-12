"""ONE manual live evaluation: a single public read-only CoinDCX candle request -> facts -> six-rule engine.

No loop, no scheduler, no order endpoints. Manual-trading assistance only.

    python -m bots.xau_screenshot.live_check                      # evaluate now
    python -m bots.xau_screenshot.live_check --wait-close         # wait once for the next 15m close (+20s), then evaluate
    python -m bots.xau_screenshot.live_check --wait-close 45 --save-on-signal
"""
from __future__ import annotations

import argparse
import sys
import time
from collections.abc import Callable
from datetime import datetime, timedelta
from pathlib import Path

from bots.xau_screenshot.config import CHART_TZ, LIVE_CAPTURE_DIR, TIMEFRAME_MINUTES, load_settings
from bots.xau_screenshot.rulebook import current
from bots.xau_screenshot.formatter import format_result
from bots.xau_screenshot.market_data.candles import parse_candles, split_forming
from bots.xau_screenshot.market_data.coindcx_client import CandleResponse, MarketDataError, fetch_candles
from bots.xau_screenshot.market_data.diagnostics import build_diagnostics, format_diagnostics
from bots.xau_screenshot.models import Signal, VisionFacts
from bots.xau_screenshot.rules import evaluate

DEFAULT_CLOSE_DELAY_SECONDS = 20
_BAR = timedelta(minutes=TIMEFRAME_MINUTES)


def next_evaluation_time(now: datetime, delay_seconds: int) -> datetime:
    """`delay_seconds` after the nearest 15m close that is still ahead of `now`."""
    boundary = now.replace(minute=now.minute - now.minute % TIMEFRAME_MINUTES, second=0, microsecond=0)
    target = boundary + timedelta(seconds=delay_seconds)
    return target if target > now else target + _BAR


def _parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(prog="python -m bots.xau_screenshot.live_check", description=__doc__.split("\n\n")[0])
    parser.add_argument(
        "--wait-close",
        nargs="?",
        const=DEFAULT_CLOSE_DELAY_SECONDS,
        type=int,
        metavar="SECONDS",
        help=f"Wait once until SECONDS after the next 15m candle close (default {DEFAULT_CLOSE_DELAY_SECONDS}), then evaluate",
    )
    save = parser.add_mutually_exclusive_group()
    save.add_argument("--save", action="store_true", help=f"Save the candle response to {LIVE_CAPTURE_DIR}")
    save.add_argument("--save-on-signal", action="store_true", help="Save the response only when the signal is BUY or SELL")
    parser.add_argument("--save-dir", type=Path, default=LIVE_CAPTURE_DIR, help=argparse.SUPPRESS)
    return parser


def run(
    argv: list[str] | None = None,
    fetch: Callable[[], CandleResponse] = fetch_candles,
    sleep: Callable[[float], None] = time.sleep,
    clock: Callable[[], datetime] = lambda: datetime.now(CHART_TZ),
    out=None,
    err=None,
) -> int:
    out = out or sys.stdout
    err = err or sys.stderr
    args = _parser().parse_args(argv)
    settings = load_settings()

    def log(message: str) -> None:
        print(message, file=err, flush=True)

    if args.wait_close is not None:
        now = clock()
        target = next_evaluation_time(now, args.wait_close)
        log(f"Waiting until {target:%H:%M:%S} ({(target - now).total_seconds():.0f}s) for the 15m close; Ctrl+C to abort")
        sleep((target - now).total_seconds())

    try:
        response = fetch()
        candles = parse_candles(response.payload)
    except (MarketDataError, OSError, ValueError, KeyError) as e:
        log(f"Market data unavailable, treated as UNCLEAR: {e}")
        print(format_result(evaluate(VisionFacts.unclear(), min_room=current().version.rules.min_room)), file=out)
        return 1

    series = split_forming(candles, response.fetched_at)
    d = build_diagnostics(series, response.fetched_at, min_room=current().version.rules.min_room)
    expected = d.snapshot.expected_candle
    seconds_after_close = (response.fetched_at - (expected + _BAR)).total_seconds()

    log("=== XAU-USDT 15m live check (one public read-only request; no orders) ===")
    log(f"Fetched at:                {response.fetched_at:%Y-%m-%d %H:%M:%S %z}  ({seconds_after_close:.0f}s after the {expected + _BAR:%H:%M} close)")
    log(f"Expected completed candle: {expected:%H:%M}")
    log(f"Latest completed in data:  {d.latest.opened_at:%H:%M}" if d.latest else "Latest completed in data:  none")
    log(f"Forming candle in data:    {series.forming.opened_at:%H:%M}" if series.forming else "Forming candle in data:    none")
    if d.latest is None or d.latest.opened_at != expected:
        log("WARNING: the data does not include the expected completed candle yet; close-based rules are UNCLEAR. Re-run in a few seconds.")
    if series.forming is None:
        log("WARNING: no forming candle in the data; live price is unknown, so 5 EMA is UNCLEAR.")
    log(format_diagnostics(d))

    signal = d.evaluation.signal
    if args.save or (args.save_on_signal and signal is not Signal.WAIT):
        suffix = "" if signal is Signal.WAIT else f"_{signal.value}"
        log(f"Saved candles: {response.save(args.save_dir, suffix)}")

    print(format_result(d.evaluation), file=out)
    return 0


def main() -> int:
    try:
        return run()
    except KeyboardInterrupt:
        print("Aborted.", file=sys.stderr)
        return 130


if __name__ == "__main__":
    sys.exit(main())
