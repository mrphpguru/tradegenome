import json
from datetime import datetime
from pathlib import Path

import pytest

from bots.xau_screenshot.models import Signal, VisionFacts
from bots.xau_screenshot.rules import evaluate
from bots.xau_screenshot.vision.analyzer import VisionAnalyzer, cache_path_for
from bots.xau_screenshot.vision.mock_provider import MockVisionProvider
from bots.xau_screenshot.vision.prompt import SYSTEM_PROMPT, build_user_prompt
from bots.xau_screenshot.vision.provider import VisionProviderError, VisionRequest


class StubProvider:
    def __init__(self, raw: str | None = None, error: str | None = None) -> None:
        self.raw = raw
        self.error = error
        self.calls: list[VisionRequest] = []

    @property
    def identity(self) -> str:
        return "stub"

    def describe(self, request: VisionRequest) -> str:
        self.calls.append(request)
        if self.error:
            raise VisionProviderError(self.error)
        return self.raw


@pytest.fixture
def image(tmp_path: Path) -> Path:
    path = tmp_path / "xau_20261008_153513.png"
    path.write_bytes(b"\x89PNG\r\n\x1a\nfake")
    return path


@pytest.mark.parametrize(
    ("fixture", "expected"),
    [
        ("bullish_strong", Signal.BUY),
        ("bearish_strong", Signal.SELL),
        ("bullish_no_room", Signal.WAIT),
        ("close_below_ema", Signal.WAIT),
        ("unclear", Signal.WAIT),
        ("bullish_e1_transition", Signal.BUY),
    ],
)
def test_mock_pipeline_screenshot_to_signal(image, fixture, expected):
    outcome = VisionAnalyzer(MockVisionProvider(fixture), use_cache=False).analyze(image)
    assert outcome.valid
    assert evaluate(outcome.facts).signal is expected


def test_malformed_json_degrades_to_unclear_wait(image):
    outcome = VisionAnalyzer(StubProvider(raw="not json"), use_cache=False).analyze(image)
    assert not outcome.valid
    assert outcome.facts == VisionFacts.unclear()
    assert evaluate(outcome.facts).signal is Signal.WAIT


def test_vision_signal_field_degrades_to_unclear_wait(image):
    data = json.loads(MockVisionProvider("bullish_strong").describe(None)) | {"signal": "BUY"}
    outcome = VisionAnalyzer(StubProvider(raw=json.dumps(data)), use_cache=False).analyze(image)
    assert not outcome.valid
    assert evaluate(outcome.facts).signal is Signal.WAIT


def test_provider_error_degrades_to_unclear_wait(image):
    outcome = VisionAnalyzer(StubProvider(error="boom"), use_cache=False).analyze(image)
    assert not outcome.valid
    assert outcome.error == "boom"
    assert evaluate(outcome.facts).signal is Signal.WAIT


def test_request_carries_image_schema_and_candle_context(image):
    stub = StubProvider(raw=MockVisionProvider("unclear").describe(None))
    VisionAnalyzer(stub, use_cache=False).analyze(
        image, captured_at=datetime(2026, 10, 8, 15, 35, 13), expected_candle_open=datetime(2026, 10, 8, 15, 15)
    )
    request = stub.calls[0]
    assert request.media_type == "image/png"
    assert request.image == image.read_bytes()
    assert "15:15" in request.user_prompt
    assert request.json_schema["additionalProperties"] is False


def test_cache_prevents_repeat_calls_and_ignores_stale_entries(image):
    stub = StubProvider(raw=MockVisionProvider("bullish_strong").describe(None))
    analyzer = VisionAnalyzer(stub)
    first = analyzer.analyze(image)
    second = analyzer.analyze(image)
    assert len(stub.calls) == 1
    assert not first.cached and second.cached
    assert second.facts == first.facts
    assert cache_path_for(image).is_file()

    image.write_bytes(image.read_bytes() + b"changed")
    analyzer.analyze(image)
    assert len(stub.calls) == 2


def test_invalid_results_are_not_cached(image):
    stub = StubProvider(raw="not json")
    analyzer = VisionAnalyzer(stub)
    analyzer.analyze(image)
    analyzer.analyze(image)
    assert len(stub.calls) == 2
    assert not cache_path_for(image).exists()


def test_prompt_never_asks_for_a_trade_decision():
    text = (SYSTEM_PROMPT + build_user_prompt(None, None)).lower()
    for phrase in ("should i buy", "should i sell", "should you buy", "should you sell", "recommend", "signal"):
        assert phrase not in text
