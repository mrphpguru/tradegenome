import io
import json
from datetime import datetime, timedelta
from decimal import Decimal

import pytest

from bots.xau_screenshot import live_check
from bots.xau_screenshot.config import CHART_TZ, LIVE_CAPTURE_DIR, MARKET_FIXTURE_DIR
from bots.xau_screenshot.live_check import next_evaluation_time
from bots.xau_screenshot.market_data.candles import parse_candles, split_forming
from bots.xau_screenshot.market_data.coindcx_client import CandleResponse, MarketDataError
from bots.xau_screenshot.market_data.diagnostics import build_diagnostics
from bots.xau_screenshot.rules import evaluate

from rule_helpers import activate

FIXTURE_1802 = MARKET_FIXTURE_DIR / "candles_20261008_180217.json"


def at(h, m, s=0):
    return datetime(2026, 10, 8, h, m, s, tzinfo=CHART_TZ)


def response_at_close(close_minute_after: datetime, live_offset_seconds: int = 20) -> CandleResponse:
    """The 18:02 recording cut back to a live state just after `close_minute_after` (forming bar = open only)."""
    recorded = json.loads(FIXTURE_1802.read_text(encoding="utf-8"))["response"]
    cutoff_ms = int(close_minute_after.timestamp() * 1000)
    rows = [r for r in recorded["data"] if r["time"] < cutoff_ms]
    forming = next(r for r in recorded["data"] if r["time"] == cutoff_ms)
    rows.append(forming | {"high": forming["open"], "low": forming["open"], "close": forming["open"]})
    return CandleResponse(fetched_at=close_minute_after + timedelta(seconds=live_offset_seconds), payload={"s": "ok", "data": rows})


class Recorder:
    def __init__(self, response=None, error=None):
        self.response, self.error = response, error
        self.fetches = 0
        self.sleeps: list[float] = []

    def fetch(self):
        self.fetches += 1
        if self.error:
            raise self.error
        return self.response

    def sleep(self, seconds):
        self.sleeps.append(seconds)


def run(argv, recorder, now=at(18, 0, 20)):
    out, err = io.StringIO(), io.StringIO()
    code = live_check.run(argv, fetch=recorder.fetch, sleep=recorder.sleep, clock=lambda: now, out=out, err=err)
    return code, out.getvalue(), err.getvalue()


@pytest.mark.parametrize(
    ("now", "delay", "expected"),
    [
        (at(17, 52, 10), 20, at(18, 0, 20)),
        (at(18, 0, 5), 20, at(18, 0, 20)),  # just after a close, still inside the delay: use this close
        (at(18, 0, 20), 20, at(18, 15, 20)),
        (at(18, 0, 30), 20, at(18, 15, 20)),
        (at(23, 59, 0), 0, datetime(2026, 10, 9, 0, 0, tzinfo=CHART_TZ)),
    ],
)
def test_next_evaluation_time(now, delay, expected):
    assert next_evaluation_time(now, delay) == expected


def test_single_evaluation_makes_exactly_one_request_and_no_wait():
    rec = Recorder(response_at_close(at(18, 0)))
    code, out, err = run([], rec)
    assert code == 0
    assert rec.fetches == 1
    assert rec.sleeps == []
    assert out.strip().splitlines()[-1] == "SIGNAL: WAIT"  # rulebook v1.0: 1.52 points of room < 10.00
    assert "Room: NO" in out
    assert len(out.strip().splitlines()) == 7
    assert "--- diagnostics ---" in err
    assert "20s after the 18:00 close" in err
    assert "WARNING" not in err


def test_output_matches_the_engine():
    response = response_at_close(at(18, 0))
    rec = Recorder(response)
    _, out, _ = run([], rec)
    series = split_forming(parse_candles(response.payload), response.fetched_at)
    d = build_diagnostics(series, response.fetched_at)
    assert d.evaluation == evaluate(d.snapshot.facts, expected_candle=d.snapshot.expected_candle)
    assert "SIGNAL: WAIT" in out


def test_live_check_follows_the_active_rule_set():
    activate(min_room=Decimal("1.00"))  # a saved, activated version whose room the 18:00 candle satisfies
    _, out, _ = run([], Recorder(response_at_close(at(18, 0))))
    assert out.strip().splitlines()[-1] == "SIGNAL: BUY"


def test_wait_close_sleeps_once_then_requests_once():
    rec = Recorder(response_at_close(at(18, 0)))
    code, _, err = run(["--wait-close"], rec, now=at(17, 58, 0))
    assert code == 0
    assert rec.sleeps == [140.0]
    assert rec.fetches == 1
    assert "Waiting until 18:00:20" in err


def test_wait_close_custom_delay():
    rec = Recorder(response_at_close(at(18, 0)))
    run(["--wait-close", "45"], rec, now=at(17, 59, 0))
    assert rec.sleeps == [105.0]


def test_save_on_signal_saves_buy_with_suffix(tmp_path):
    activate(min_room=Decimal("1.00"))
    rec = Recorder(response_at_close(at(18, 0)))
    run(["--save-on-signal", "--save-dir", str(tmp_path)], rec)
    saved = list(tmp_path.glob("*.json"))
    assert [p.name for p in saved] == ["candles_20261008_180020_BUY.json"]
    replay = CandleResponse.from_file(saved[0])
    assert replay.fetched_at == at(18, 0, 20)


def test_save_on_signal_skips_wait(tmp_path):
    rec = Recorder(CandleResponse.from_file(FIXTURE_1802))
    _, out, _ = run(["--save-on-signal", "--save-dir", str(tmp_path)], rec)
    assert "SIGNAL: WAIT" in out
    assert list(tmp_path.glob("*.json")) == []


def test_save_always_saves_wait(tmp_path):
    rec = Recorder(CandleResponse.from_file(FIXTURE_1802))
    run(["--save", "--save-dir", str(tmp_path)], rec)
    assert [p.name for p in tmp_path.glob("*.json")] == ["candles_20261008_180217.json"]


def test_stale_data_warns_and_waits():
    stale = CandleResponse.from_file(FIXTURE_1802)
    rec = Recorder(CandleResponse(fetched_at=stale.fetched_at + timedelta(minutes=30), payload=stale.payload))
    _, out, err = run([], rec)
    assert "WARNING: the data does not include the expected completed candle" in err
    assert out.strip().endswith("SIGNAL: WAIT")


def test_missing_forming_candle_warns():
    response = response_at_close(at(18, 0))
    payload = {"s": "ok", "data": response.payload["data"][:-1]}
    rec = Recorder(CandleResponse(fetched_at=response.fetched_at, payload=payload))
    _, out, err = run([], rec)
    assert "WARNING: no forming candle" in err
    assert "5 EMA: UNCLEAR" in out
    assert out.strip().endswith("SIGNAL: WAIT")


def test_fetch_failure_prints_wait_and_does_not_retry():
    rec = Recorder(error=MarketDataError("Could not reach CoinDCX"))
    code, out, err = run([], rec)
    assert code == 1
    assert rec.fetches == 1
    assert "Market data unavailable" in err
    assert out.strip().endswith("SIGNAL: WAIT")


def test_live_captures_dir_is_outside_the_strict_fixture_glob():
    assert LIVE_CAPTURE_DIR.parent == MARKET_FIXTURE_DIR
    assert LIVE_CAPTURE_DIR not in MARKET_FIXTURE_DIR.glob("candles_*.json")


@pytest.mark.parametrize("path", sorted(LIVE_CAPTURE_DIR.glob("candles_*.json")), ids=lambda p: p.stem)
def test_saved_live_captures_replay_through_the_engine(path):
    response = CandleResponse.from_file(path)
    series = split_forming(parse_candles(response.payload), response.fetched_at)
    d = build_diagnostics(series, response.fetched_at)
    assert d.evaluation == evaluate(d.snapshot.facts, expected_candle=d.snapshot.expected_candle)
    if path.stem.endswith(("_BUY", "_SELL")):
        assert d.evaluation.signal.value == path.stem.rsplit("_", 1)[1]
