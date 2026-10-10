import json

import pytest
from pydantic import ValidationError

from bots.xau_screenshot.config import FIXTURE_DIR
from bots.xau_screenshot.models import VisionFacts
from bots.xau_screenshot.vision.prompt import VISION_SCHEMA


def load(name: str) -> dict:
    return json.loads((FIXTURE_DIR / f"{name}.json").read_text(encoding="utf-8"))


def parse(data: dict) -> VisionFacts:
    return VisionFacts.from_json(json.dumps(data))


@pytest.mark.parametrize("path", sorted(FIXTURE_DIR.glob("*.json")), ids=lambda p: p.stem)
def test_every_fixture_is_valid(path):
    VisionFacts.from_json(path.read_text(encoding="utf-8"))


def test_signal_field_is_rejected():
    data = load("bullish_strong") | {"signal": "BUY"}
    with pytest.raises(ValidationError):
        parse(data)


def test_missing_field_is_rejected():
    data = load("bullish_strong")
    del data["levels"]
    with pytest.raises(ValidationError):
        parse(data)


@pytest.mark.parametrize(
    "mutate",
    [
        lambda d: d.update(market_control="BUY"),
        lambda d: d.update(symbol="BTC-USDT"),
        lambda d: d.update(timeframe="5m"),
        lambda d: d["ema_5"].update(close_vs_ema="ABOVE_EMA"),
        lambda d: d["ema_5"].update(visible="true"),
        lambda d: d["ema_5"].update(value="4128.20"),
        lambda d: d["structure"].update(state="HH/HL"),
        lambda d: d["levels"].update(nearest_support=-1),
        lambda d: d["completed_candle"].update(high=4120.00),
        lambda d: d["data_quality"].update(extra_flag=True),
    ],
)
def test_invalid_values_are_rejected(mutate):
    data = load("bullish_strong")
    mutate(data)
    with pytest.raises(ValidationError):
        parse(data)


def test_unclear_factory_matches_unclear_fixture():
    assert VisionFacts.unclear() == parse(load("unclear"))


def _schema_keys(schema: dict) -> dict:
    return {k: _schema_keys(v) if v.get("type") == "object" else None for k, v in schema["properties"].items()}


def _model_keys(model) -> dict:
    out = {}
    for name, field in model.model_fields.items():
        ann = field.annotation
        out[name] = _model_keys(ann) if isinstance(ann, type) and hasattr(ann, "model_fields") else None
    return out


def test_vision_schema_matches_model():
    assert _schema_keys(VISION_SCHEMA) == _model_keys(VisionFacts)
    assert "signal" not in json.dumps(VISION_SCHEMA)
