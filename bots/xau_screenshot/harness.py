"""Local harness: CoinDCX market data (default) or a screenshot -> structured facts -> six-rule engine -> BUY / SELL / WAIT.

Manual-trading assistance only. Nothing here places, modifies or cancels orders.
"""
from __future__ import annotations

import argparse
import sys
from datetime import datetime
from decimal import ROUND_DOWN, Decimal
from pathlib import Path

from bots.xau_screenshot.config import MARKET_FIXTURE_DIR, Settings, load_settings
from bots.xau_screenshot.rulebook import current
from bots.xau_screenshot.formatter import format_result
from bots.xau_screenshot.models import VisionFacts
from bots.xau_screenshot.rules import evaluate, expected_completed_candle_open


def _parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(prog="python -m bots.xau_screenshot.harness")
    parser.add_argument("--source", choices=["market", "vision"], help="Overrides XAU_DATA_SOURCE (default market)")

    market = parser.add_argument_group("market data")
    market.add_argument("--candles-file", type=Path, help="Replay a saved candle response instead of fetching")
    market.add_argument("-v", "--verbose", action="store_true",
                        help="Print a step-by-step diagnostic of the market-data evaluation to stderr")
    market.add_argument("--save-candles", nargs="?", const=MARKET_FIXTURE_DIR, type=Path, metavar="DIR",
                        help=f"Save the fetched response (default {MARKET_FIXTURE_DIR})")

    vision = parser.add_argument_group("vision (fallback)")
    image = vision.add_mutually_exclusive_group()
    image.add_argument("--image", type=Path, help="Analyze this saved screenshot")
    image.add_argument("--latest", action="store_true", help="Analyze the newest storage/bot-captures/xau_*.png")
    image.add_argument("--capture", action="store_true", help="Capture the CoinDCX tab now, then analyze it")
    vision.add_argument("--provider", choices=["mock", "anthropic"], help="Overrides XAU_VISION_PROVIDER")
    vision.add_argument("--fixture", default="unclear", help="Mock provider fixture name or path")
    vision.add_argument("--refresh", action="store_true", help="Ignore the cached vision result for this image")
    vision.add_argument("--list-models", action="store_true", help="List models available to the Anthropic account")

    parser.add_argument("--facts-only", action="store_true", help="Print the structured facts; skip the rule engine")
    parser.add_argument("--show-facts", action="store_true", help="Also print the facts JSON to stderr")
    return parser


def _log(message: str) -> None:
    print(message, file=sys.stderr)


def _market_facts(args: argparse.Namespace, settings: Settings) -> tuple[VisionFacts, datetime | None]:
    from bots.xau_screenshot.market_data.candles import parse_candles, split_forming
    from bots.xau_screenshot.market_data.coindcx_client import CandleResponse, MarketDataError, fetch_candles
    from bots.xau_screenshot.market_data.facts_builder import build_facts

    try:
        response = CandleResponse.from_file(args.candles_file) if args.candles_file else fetch_candles()
        if args.save_candles:
            _log(f"Saved candles: {response.save(args.save_candles)}")
        candles = parse_candles(response.payload)
    except (MarketDataError, OSError, ValueError, KeyError) as e:
        _log(f"Market data unavailable, treated as UNCLEAR: {e}")
        return VisionFacts.unclear(), None

    series = split_forming(candles, response.fetched_at)
    snapshot = build_facts(series, response.fetched_at)
    _log(f"Source: CoinDCX public candles ({'replay ' + str(args.candles_file) if args.candles_file else 'live'})")
    _log(f"Fetched at: {response.fetched_at:%Y-%m-%d %H:%M:%S %z}  completed bars: {snapshot.completed_bars}")
    _log(f"Expected completed candle: {snapshot.expected_candle:%Y-%m-%d %H:%M}")
    _log(f"Live price: {snapshot.live_price}  live EMA5: {_fmt(snapshot.live_ema)}  completed EMA5: {_fmt(snapshot.completed_ema)}")
    if args.verbose:
        from bots.xau_screenshot.market_data.diagnostics import build_diagnostics, format_diagnostics

        _log(format_diagnostics(build_diagnostics(series, response.fetched_at, min_room=current().version.rules.min_room)))
    return snapshot.facts, snapshot.expected_candle


def _fmt(value) -> str:
    return "n/a" if value is None else str(value.quantize(Decimal("0.0001"), rounding=ROUND_DOWN))


def _vision_facts(args: argparse.Namespace, settings: Settings) -> tuple[VisionFacts, datetime | None] | None:
    from bots.xau_screenshot.capture import capture_now, captured_at_from_name, latest_capture
    from bots.xau_screenshot.vision.analyzer import VisionAnalyzer
    from bots.xau_screenshot.vision.mock_provider import MockVisionProvider
    from bots.xau_screenshot.vision.provider import VisionProviderError

    if args.capture:
        image = capture_now()
    elif args.image:
        image = args.image
    else:
        image = latest_capture()
    if not image.is_file():
        _log(f"Screenshot not found: {image}")
        return None

    provider_name = args.provider or settings.vision_provider
    try:
        if provider_name == "mock":
            provider = MockVisionProvider(args.fixture)
        else:
            from bots.xau_screenshot.vision.anthropic_provider import AnthropicVisionProvider

            provider = AnthropicVisionProvider(
                model=settings.vision_model, effort=settings.vision_effort, fallbacks=settings.vision_fallbacks
            )
    except VisionProviderError as e:
        _log(str(e))
        return None

    captured_at = captured_at_from_name(image)
    expected = expected_completed_candle_open(captured_at) if captured_at else None
    analyzer = VisionAnalyzer(provider, use_cache=provider_name != "mock" and not args.refresh)
    outcome = analyzer.analyze(image, captured_at=captured_at, expected_candle_open=expected)

    _log(f"Source: screenshot {image}")
    _log(f"Provider: {provider.identity}{' (cached)' if outcome.cached else ''}")
    if expected:
        _log(f"Expected completed candle: {expected:%Y-%m-%d %H:%M}")
    if not outcome.valid:
        _log(f"Vision result invalid, treated as UNCLEAR: {outcome.error}")
    return outcome.facts, expected


def main(argv: list[str] | None = None) -> int:
    args = _parser().parse_args(argv)
    settings = load_settings()

    if args.list_models:
        from bots.xau_screenshot.vision.anthropic_provider import list_models

        print("\n".join(list_models()))
        return 0

    uses_image = bool(args.image or args.latest or args.capture)
    source = args.source or ("vision" if uses_image else settings.data_source)

    if source == "market":
        if uses_image:
            _log("--image/--latest/--capture need --source vision")
            return 2
        facts, expected = _market_facts(args, settings)
    else:
        if args.verbose:
            _log("--verbose diagnostics are only available for --source market")
        result = _vision_facts(args, settings)
        if result is None:
            return 2
        facts, expected = result

    facts_json = facts.model_dump_json(indent=2)
    if args.facts_only:
        print(facts_json)
        return 0
    if args.show_facts:
        _log(facts_json)

    evaluation = evaluate(
        facts,
        min_room=current().version.rules.min_room,
        expected_candle=expected,
    )
    print(format_result(evaluation))
    return 0


if __name__ == "__main__":
    sys.exit(main())
