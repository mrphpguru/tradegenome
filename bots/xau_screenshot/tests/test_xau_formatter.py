import json

from bots.xau_screenshot.config import FIXTURE_DIR
from bots.xau_screenshot.formatter import format_result
from bots.xau_screenshot.models import VisionFacts
from bots.xau_screenshot.rules import evaluate


def run(name: str) -> str:
    facts = VisionFacts.from_json((FIXTURE_DIR / f"{name}.json").read_text(encoding="utf-8"))
    return format_result(evaluate(facts))


def test_buy_output_format():
    assert run("bullish_strong") == (
        "Control: BUYERS\n"
        "5 EMA: ABOVE\n"
        "Candle close: ABOVE EMA\n"
        "Structure: HH/HL\n"
        "100-pip room: YES\n"
        "Structural SL: 4119.40\n"
        "SIGNAL: BUY"
    )


def test_sell_output_format():
    assert run("bearish_strong") == (
        "Control: SELLERS\n"
        "5 EMA: BELOW\n"
        "Candle close: BELOW EMA\n"
        "Structure: LH/LL\n"
        "100-pip room: YES\n"
        "Structural SL: 4136.49\n"
        "SIGNAL: SELL"
    )


def test_unclear_output_format():
    assert run("unclear") == (
        "Control: UNCLEAR\n"
        "5 EMA: UNCLEAR\n"
        "Candle close: UNCLEAR\n"
        "Structure: UNCLEAR\n"
        "100-pip room: UNCLEAR\n"
        "Structural SL: UNCLEAR\n"
        "SIGNAL: WAIT"
    )


def test_transition_label():
    assert "Structure: TRANSITION" in run("bullish_e1_transition")


def test_output_is_exactly_seven_lines():
    assert len(run("close_below_ema").splitlines()) == 7
