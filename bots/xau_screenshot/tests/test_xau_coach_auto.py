import json
import urllib.request
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path

import pytest

from bots.xau_screenshot.coach import cli
from bots.xau_screenshot.coach.auto import (
    LIVE_CHECK_DELAY_SECONDS,
    NETWORK_RETRY_SECONDS,
    STALE_RETRY_SECONDS,
    AutoOptions,
    load_last_processed,
    run_auto,
)
from bots.xau_screenshot.coach.coach import FORBIDDEN_PHRASES, render_compact
from bots.xau_screenshot.coach.context import SIDEWAYS_OBSERVATION, MarketState, build_context
from bots.xau_screenshot.coach.grading import grade_rule_answer
from bots.xau_screenshot.coach.questions import load_scenarios, parse_rule_answer, rule_question
from bots.xau_screenshot.config import CHART_TZ, COINDCX_CANDLES_URL, MARKET_FIXTURE_DIR
from bots.xau_screenshot.market_data.candles import BAR, Candle, CandleSeries, parse_candles, split_forming
from bots.xau_screenshot.market_data.coindcx_client import CandleResponse, MarketDataError, fetch_candles
from bots.xau_screenshot.models import Direction, Signal
from bots.xau_screenshot.rules import evaluate

from market_helpers import T0

# Recorded fixtures were BUY/SELL under the retired 1.00 room; see conftest.signal_rules.
pytestmark = pytest.mark.usefixtures("signal_rules")

FIXTURE_1802 = MARKET_FIXTURE_DIR / "candles_20261008_180217.json"
ROWS = json.loads(FIXTURE_1802.read_text(encoding="utf-8"))["response"]["data"]


def at(h, m, s=0):
    return datetime(2026, 10, 8, h, m, s, tzinfo=CHART_TZ)


def market_as_of(now: datetime, live: float | None = None) -> CandleResponse:
    """The recorded market as it looked at `now`: closed bars, plus the forming bar cut to its open (or `live`)."""
    ms = now.timestamp() * 1000
    rows = [r for r in ROWS if r["time"] + 900_000 <= ms]
    forming = next((r for r in ROWS if r["time"] <= ms < r["time"] + 900_000), None)
    if forming is not None:
        price = forming["open"] if live is None else live
        rows.append(forming | {"high": max(forming["open"], price), "low": min(forming["open"], price), "close": price})
    return CandleResponse(fetched_at=now, payload={"s": "ok", "data": rows})


class World:
    """Fake clock + sleep + fetch + console. Sleeping advances the clock."""

    def __init__(self, start, answers=(), provider=None):
        self.now = start
        self.answers = list(answers)
        self.provider = provider or (lambda world: market_as_of(world.now))
        self.fetches: list[datetime] = []
        self.sleeps: list[float] = []
        self.out: list[str] = []

    def clock(self):
        return self.now

    def sleep(self, seconds):
        self.sleeps.append(seconds)
        self.now += timedelta(seconds=seconds)

    def fetch(self):
        self.fetches.append(self.now)
        result = self.provider(self)
        if isinstance(result, Exception):
            raise result
        return result

    def ask(self, prompt):
        if not self.answers:
            raise EOFError
        self.now += timedelta(seconds=5)
        return self.answers.pop(0)

    def say(self, text):
        self.out.append(str(text))

    @property
    def text(self):
        return "\n".join(self.out)


def run(world, tmp_path, max_candles=None, **opts):
    options = AutoOptions(state_path=tmp_path / "state.json", log_path=tmp_path / "attempts.jsonl", **opts)
    return run_auto(options, world.fetch, world.sleep, world.clock, world.ask, world.say, max_candles=max_candles)


def coached_candles(world):
    """Open times of the coached candles, read from 'Candle: closed HH:MM (OPEN–CLOSE)'."""
    import re

    return [re.search(r"\((\d\d:\d\d)–", line).group(1)
            for text in world.out for line in text.splitlines() if line.startswith("Candle: ")]


def log_rows(tmp_path):
    path = tmp_path / "attempts.jsonl"
    return [json.loads(line) for line in path.read_text(encoding="utf-8").splitlines()] if path.exists() else []


# --- Candle-close detection and duplicate protection ---------------------------------------------


def test_processes_the_newest_completed_candle(tmp_path):
    w = World(at(17, 30, 20), answers=["1"])
    assert run(w, tmp_path, once=True) == 0
    assert coached_candles(w) == ["17:15"]
    assert load_last_processed(tmp_path / "state.json") == at(17, 15)


def test_same_candle_is_never_processed_twice(tmp_path):
    w = World(at(17, 30, 20), answers=["1"])
    run(w, tmp_path, once=True)
    fetches = len(w.fetches)
    w2 = World(at(17, 40, 0))
    assert run(w2, tmp_path, once=True) == 0
    assert "Candle 17:15 already processed." in w2.text
    assert w2.fetches == [] and coached_candles(w2) == []
    assert len(log_rows(tmp_path)) == 1 and fetches == 2  # analysis + live check


def test_loop_waits_then_processes_the_next_candle_once(tmp_path):
    w = World(at(17, 30, 20), answers=["1", "1", "1"])
    assert run(w, tmp_path, max_candles=3) == 0
    assert coached_candles(w) == ["17:15", "17:30", "17:45"]
    assert [r["candle"] for r in log_rows(tmp_path)] == [at(17, 15).isoformat(), at(17, 30).isoformat(), at(17, 45).isoformat()]
    # every wait lands 20s after a 15m close
    analysis = [t for i, t in enumerate(w.fetches) if i % 2 == 0]
    assert analysis[1:] == [at(17, 45, 20), at(18, 0, 20)]


def test_restart_resumes_after_the_last_processed_candle(tmp_path):
    run(World(at(17, 30, 20), answers=["1"]), tmp_path, once=True)
    w = World(at(17, 31, 0), answers=["1"])
    assert run(w, tmp_path, max_candles=1) == 0
    assert coached_candles(w) == ["17:15", "17:30"]  # 17:15 shown again for review, then 17:30 coached
    assert w.sleeps[0] == 14 * 60 + 20


def test_restart_shows_the_coached_candle_for_review_without_asking_or_logging(tmp_path):
    run(World(at(17, 30, 20), answers=["1"]), tmp_path, once=True)
    state_before = (tmp_path / "state.json").read_text(encoding="utf-8")
    w = World(at(17, 36, 0), answers=["2"])
    assert run(w, tmp_path, max_candles=1) == 0
    review = w.out.index(next(t for t in w.out if "already coached — shown again for review" in t))
    assert "Candle: closed 17:30 (17:15–17:30)" in w.out[review - 1] and "Next candle is coached at 17:45" in w.out[review]
    assert w.fetches[0] == at(17, 36) and w.sleeps[0] == 9 * 60 + 20  # shown at once, then the usual wait
    assert "Answer (1-6" not in "\n".join(w.out[:review + 1])  # no question for the reviewed candle
    assert [r["candle"] for r in log_rows(tmp_path)] == [at(17, 15).isoformat(), at(17, 30).isoformat()]
    assert state_before == json.dumps({"last_candle": at(17, 15).isoformat()})


def test_review_is_shown_once_and_failures_only_wait(tmp_path):
    run(World(at(17, 30, 20), answers=["1"]), tmp_path, once=True)
    w = World(at(17, 36, 0), provider=lambda world: OSError("offline") if world.now < at(17, 45) else
              market_as_of(world.now))
    w.answers = ["1"]
    assert run(w, tmp_path, max_candles=1) == 0
    assert "Market data unavailable (offline); waiting for the next close at 17:45." in w.text
    assert coached_candles(w) == ["17:30"] and w.text.count("shown again for review") == 0


# --- Failures -------------------------------------------------------------------------------------


def test_network_failure_retries_without_marking_the_candle(tmp_path):
    calls = {"n": 0}

    def flaky(world):
        calls["n"] += 1
        return MarketDataError("Could not reach CoinDCX") if calls["n"] == 1 else market_as_of(world.now)

    w = World(at(17, 30, 20), answers=["1"], provider=flaky)
    assert run(w, tmp_path, max_candles=1) == 0
    assert "Market data unavailable" in w.text and "No candle marked processed" in w.text
    assert w.sleeps[0] == NETWORK_RETRY_SECONDS
    assert coached_candles(w) == ["17:15"]


def test_network_failure_in_once_mode_exits_cleanly(tmp_path):
    w = World(at(17, 30, 20), provider=lambda world: MarketDataError("down"))
    assert run(w, tmp_path, once=True) == 1
    assert load_last_processed(tmp_path / "state.json") is None


def test_unpublished_candle_is_retried(tmp_path):
    def lagging(world):
        return market_as_of(world.now - timedelta(seconds=30))  # data lags 30s behind the clock

    w = World(at(17, 30, 5), answers=["1"], provider=lagging)
    assert run(w, tmp_path, once=True) == 0
    assert "has not published the 17:15 candle yet" in w.text
    assert w.sleeps[:3] == [STALE_RETRY_SECONDS] * 3
    assert coached_candles(w) == ["17:15"]


def test_failed_live_check_does_not_break_the_loop(tmp_path):
    calls = {"n": 0}

    def second_fails(world):
        calls["n"] += 1
        return MarketDataError("timeout") if calls["n"] == 2 else market_as_of(world.now)

    w = World(at(17, 30, 20), answers=["1"], provider=second_fails)
    assert run(w, tmp_path, once=True) == 0
    assert "Live check unavailable" in w.text


# --- Completed candle vs live ---------------------------------------------------------------------


def test_live_check_reports_rule_2_without_rewriting_the_completed_candle(tmp_path):
    def provider(world):
        return market_as_of(world.now, live=None if len(world.fetches) == 1 else 4129.82)

    w = World(at(18, 0, 20), answers=["2"], provider=provider)
    run(w, tmp_path, once=True)
    assert "Decision: BUY" in w.text
    live = w.out[-1]
    assert live.startswith("Live check 18:00:25 (completed candle closed 18:00 (17:45–18:00) unchanged):")
    assert "Live: 4129.82" in live and "Live price vs EMA: BELOW" in live
    assert "Decision now: WAIT (was BUY)" in live
    assert "Reason: Rule 2 currently fails — live price is below EMA5." in live
    assert "Control:" not in live and "Structure:" not in live


def test_rule_2_only_failure_is_explained_as_live():
    s = market_as_of(at(18, 2, 17), live=4129.82)
    ctx = build_context(split_forming(parse_candles(s.payload), s.fetched_at), s.fetched_at)
    assert ctx.evaluation.signal is Signal.WAIT
    text = render_compact(ctx)
    assert "Close vs EMA: ABOVE" in text and "Live price vs EMA: BELOW" in text
    assert "Rule 2 currently fails: live price is below EMA5." in text


def test_live_check_skips_when_a_new_candle_closed_meanwhile(tmp_path):
    w = World(at(17, 44, 50), answers=["1"])
    w.ask = lambda prompt: (setattr(w, "now", at(17, 46, 0)), "1")[1]
    run(w, tmp_path, once=True)
    assert "Live check skipped: a newer candle has closed" in w.text


def test_no_question_mode_waits_before_live_check(tmp_path):
    w = World(at(17, 30, 20))
    run(w, tmp_path, once=True, ask_question=False)
    assert LIVE_CHECK_DELAY_SECONDS in w.sleeps
    assert "Question:" not in w.text and log_rows(tmp_path) == []


# --- Engine authority -----------------------------------------------------------------------------


@pytest.mark.parametrize("sid", list(load_scenarios())[::12])
def test_compact_output_never_overrides_the_engine(sid):
    s = load_scenarios()[sid]
    ctx = build_context(s.series, s.now)
    engine = evaluate(ctx.diagnostics.snapshot.facts, min_room=ctx.rules.rules.min_room, expected_candle=ctx.diagnostics.snapshot.expected_candle)
    text = render_compact(ctx, rule_question(ctx).prompt)
    assert f"\nDecision: {engine.signal.value}\n" in text
    assert text.count("Decision:") == 1
    lowered = text.lower()
    for phrase in FORBIDDEN_PHRASES:
        assert phrase not in lowered, phrase


def test_auto_prints_the_engine_decision(tmp_path):
    w = World(at(18, 0, 20), answers=["2"])
    run(w, tmp_path, once=True)
    response = market_as_of(at(18, 0, 20))
    ctx = build_context(split_forming(parse_candles(response.payload), response.fetched_at), response.fetched_at)
    assert ctx.evaluation.signal is Signal.BUY
    assert "Decision: BUY" in w.text and log_rows(tmp_path)[0]["decision"] == "BUY"


# --- Sideways observation (Phase 2: triggered by SIDEWAYS / NO COMMITMENT, not EMA flips) --------------


def test_sideways_observation_is_description_only():
    s = load_scenarios()["candles_20261008_180217@20261006_0600"]
    ctx = build_context(s.series, s.now)
    engine = evaluate(ctx.diagnostics.snapshot.facts, min_room=ctx.rules.rules.min_room, expected_candle=ctx.diagnostics.snapshot.expected_candle)
    assert ctx.evaluation == engine
    assert engine.signal is Signal.WAIT
    assert ctx.market_state is MarketState.SIDEWAYS
    assert ctx.observation == SIDEWAYS_OBSERVATION
    assert "no complete six-rule setup" in render_compact(ctx)


def test_no_observation_outside_sideways():
    ctx = build_context(load_scenarios()["candles_20261008_180217@20261008_1745"].series,
                        load_scenarios()["candles_20261008_180217@20261008_1745"].now)
    assert ctx.market_state is MarketState.TRANSITION and ctx.observation is None


# --- Question, grading, log -----------------------------------------------------------------------


def test_rule_question_for_a_signal_is_rule_2():
    s = load_scenarios()["candles_20261008_180217@20261008_1745"]
    q = rule_question(build_context(s.series, s.now))
    assert q.prompt == "Which rule would invalidate this BUY first? (1-6)"
    assert q.accepted == {2}
    assert grade_rule_answer(q, 2).score == 100
    g = grade_rule_answer(q, 4, "structure will break")
    assert g.score == 0 and "Rule 2 (live price vs EMA5) is live" in g.reasons[0]
    assert "Give me observable price evidence." in g.evidence_feedback[0]


def test_rule_question_for_wait_accepts_any_failing_rule():
    s = load_scenarios()["candles_20261008_180217@20261008_1730"]
    q = rule_question(build_context(s.series, s.now))
    assert q.accepted == {1, 4}
    assert grade_rule_answer(q, 4).score == 100
    assert grade_rule_answer(q, 5).score == 0


@pytest.mark.parametrize(
    ("raw", "parsed"),
    [("2", (2, "")), ("2 live can drop", (2, "live can drop")), ("7", (None, "7")), ("it will go up", (None, "it will go up"))],
)
def test_parse_rule_answer(raw, parsed):
    assert parse_rule_answer(raw) == parsed


def test_log_record_fields(tmp_path):
    w = World(at(17, 45, 20), answers=["2 I think it will drop"])
    run(w, tmp_path, once=True)
    row = log_rows(tmp_path)[0]
    assert {"timestamp", "candle", "decision", "answers", "score", "mistakes", "bias"} <= set(row)
    assert row["candle"] == at(17, 30).isoformat()
    assert row["answers"] == {"rule": 2, "text": "I think it will drop"}
    assert row["bias"] == ["i think", "will"]


def test_empty_answer_or_eof_is_skipped_and_not_logged(tmp_path):
    w = World(at(17, 30, 20), answers=[""])
    run(w, tmp_path, once=True)
    assert "Skipped (not logged)." in w.text and log_rows(tmp_path) == []
    w = World(at(17, 45, 20))
    run(w, tmp_path, once=True)
    assert log_rows(tmp_path) == []


# --- Read-only guarantee --------------------------------------------------------------------------


def test_only_public_candle_requests_are_made(tmp_path, monkeypatch):
    seen = []

    class FakeResponse:
        def __init__(self, body):
            self.body = body

        def read(self):
            return self.body

        def __enter__(self):
            return self

        def __exit__(self, *a):
            return False

    def fake_urlopen(request, timeout=None):
        seen.append((request.full_url, request.get_method(), request.data))
        return FakeResponse(json.dumps(market_as_of(at(18, 0, 20)).payload).encode())

    monkeypatch.setattr(urllib.request, "urlopen", fake_urlopen)
    w = World(at(18, 0, 20), answers=["2"])
    options = AutoOptions(once=True, state_path=tmp_path / "s.json", log_path=tmp_path / "a.jsonl")
    assert run_auto(options, lambda: fetch_candles(now=w.now), w.sleep, w.clock, w.ask, w.say) == 0
    assert len(seen) == 2
    for url, method, data in seen:
        assert url.startswith(COINDCX_CANDLES_URL + "?") and method == "GET" and data is None


def test_coach_package_contains_no_order_code():
    package = Path(cli.__file__).parent
    source = "\n".join(p.read_text(encoding="utf-8").lower() for p in package.glob("*.py"))
    for token in ("place_order", "create_order", "cancel_order", "modify_order", "/orders", "exchange/v1/orders",
                  "api_key", "secret"):
        assert token not in source, token


def test_cli_auto_once_wiring(tmp_path):
    w = World(at(17, 30, 20), answers=["1"])
    code = cli.main(["auto", "--once", "--state", str(tmp_path / "s.json"), "--log", str(tmp_path / "a.jsonl")],
                    ask=w.ask, say=w.say, fetch=w.fetch, sleep=w.sleep, clock=w.clock)
    assert code == 0 and coached_candles(w) == ["17:15"]


def test_desktop_restart_shows_the_coached_candle_at_once_without_a_question(tmp_path):
    from bots.xau_screenshot.coach.desktop import DesktopBridge

    run(World(at(17, 30, 20), answers=["1"]), tmp_path, once=True)
    w = World(at(17, 36, 0))
    bridge = DesktopBridge(clock=w.clock)
    seen = []

    def sleep(seconds):  # stop at the first wait: everything before it is what the window shows at startup
        events = []
        while not bridge.events.empty():
            events.append(bridge.events.get())
        seen.extend(events)
        raise KeyboardInterrupt

    options = AutoOptions(state_path=tmp_path / "state.json", log_path=tmp_path / "attempts.jsonl")
    with pytest.raises(KeyboardInterrupt):
        run_auto(options, w.fetch, sleep, w.clock, w.ask, w.say, presenter=bridge)
    kinds = [k for k, _ in seen]
    assert kinds == ["message", "candle", "message"] and "await_answer" not in kinds
    view = seen[1][1]
    assert view.question is None and view.candle.startswith("closed 2026-10-08 17:30")
    assert "shown again for review" in seen[2][1] and len(log_rows(tmp_path)) == 1
