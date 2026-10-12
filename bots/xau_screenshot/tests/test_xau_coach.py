import json
from datetime import datetime, timedelta
from decimal import Decimal

import pytest

from bots.xau_screenshot.coach import cli
from bots.xau_screenshot.coach.coach import FORBIDDEN_PHRASES, render_senior
from bots.xau_screenshot.coach.context import (
    E2_WINDOW_BARS,
    Phase,
    StructureContext,
    build_context,
    ema_by_index,
    phase_timeline,
)
from bots.xau_screenshot.coach.grading import BIAS_CHALLENGE, POINTS, detect_bias, grade, log_attempt
from bots.xau_screenshot.coach.questions import answer_key, evidence_choices, load_scenarios, render_scenario
from bots.xau_screenshot.config import CHART_TZ, MARKET_FIXTURE_DIR
from bots.xau_screenshot.market_data.candles import BAR, Candle, parse_candles, split_forming
from bots.xau_screenshot.market_data.coindcx_client import CandleResponse
from bots.xau_screenshot.models import Direction, Signal
from bots.xau_screenshot.rulebook import RulebookStore
from bots.xau_screenshot.rules import evaluate

from market_helpers import T0

# Recorded fixtures were BUY/SELL under the retired 1.00 room; see conftest.signal_rules.
pytestmark = pytest.mark.usefixtures("signal_rules")

D = Decimal
FIXTURE_1802 = MARKET_FIXTURE_DIR / "candles_20261008_180217.json"
SCENARIOS = load_scenarios()
S_1745 = "candles_20261008_180217@20261008_1745"
S_1730 = "candles_20261008_180217@20261008_1730"


# --- Synthetic E1 / E2 / E3 ------------------------------------------------------------


def build(closes: list[str], lows: dict[int, str] | None = None, highs: dict[int, str] | None = None) -> list[Candle]:
    """Candles from closes; lows/highs default to 0.05 beyond the body unless given (EMA only depends on closes)."""
    lows, highs = lows or {}, highs or {}
    out = []
    for i, c in enumerate(closes):
        close = D(c)
        o = D(closes[i - 1]) if i else close
        low = D(lows.get(i, str(min(o, close) - D("0.05"))))
        high = D(highs.get(i, str(max(o, close) + D("0.05"))))
        out.append(Candle(T0 + i * BAR, o, max(high, o, close), min(low, o, close), close))
    return out


BASE = ["100"] * 59 + ["99.5"]  # index 59 closes below the flat EMA


def emas_for(closes):
    return ema_by_index(build(closes))


def test_e1_is_a_close_on_the_other_side_of_ema5():
    marks, seq = phase_timeline(build(BASE + ["101"]))
    assert marks[60].phase is Phase.E1 and marks[60].direction is Direction.BULLISH
    assert seq.e1 == 60


def test_no_e1_without_a_side_change():
    marks, _ = phase_timeline(build(BASE + ["99.4"]))
    assert marks[60] is None


def test_e2_retest_within_20_pips_closing_on_accepted_side():
    closes = BASE + ["101", "101.2"]
    ema61 = emas_for(closes)[61]
    marks, _ = phase_timeline(build(closes, lows={61: str(ema61 + D("0.19"))}))
    assert marks[61].phase is Phase.E2


def test_no_e2_when_low_stays_more_than_20_pips_above_ema():
    closes = BASE + ["101", "101.2"]
    ema61 = emas_for(closes)[61]
    marks, _ = phase_timeline(build(closes, lows={61: str(ema61 + D("0.21"))}))
    assert marks[61] is None


def test_no_e2_after_the_6_candle_window():
    closes = BASE + ["102"] + [str(102 + 2 * k) for k in range(1, E2_WINDOW_BARS + 2)]
    emas = emas_for(closes)
    late = 60 + E2_WINDOW_BARS + 1
    marks, _ = phase_timeline(build(closes, lows={late: str(emas[late])}))
    assert all(m is None for m in marks[61:])
    inside = 60 + E2_WINDOW_BARS
    marks, _ = phase_timeline(build(closes, lows={inside: str(emas[inside])}))
    assert marks[inside].phase is Phase.E2


def test_close_back_across_ema_is_a_new_e1_not_e2():
    marks, seq = phase_timeline(build(BASE + ["101", "99"]))
    assert marks[61].phase is Phase.E1 and marks[61].direction is Direction.BEARISH
    assert seq.direction is Direction.BEARISH


def test_e3_close_above_e2_candle_high():
    closes = BASE + ["101", "101.2", "101.6", "101.8"]
    ema61 = emas_for(closes)[61]
    marks, seq = phase_timeline(build(closes, lows={61: str(ema61)}, highs={61: "101.7"}))
    assert marks[61].phase is Phase.E2
    assert marks[62] is None  # 101.6 is not above the E2 high 101.7
    assert marks[63].phase is Phase.E3
    assert (seq.e1, seq.e2, seq.e3) == (60, 61, 63)


def test_bearish_e1_e2_e3():
    closes = ["100"] * 59 + ["100.5", "99", "98.8", "98.6", "98.0"]
    ema61 = emas_for(closes)[61]
    marks, _ = phase_timeline(build(closes, highs={61: str(ema61 - D("0.1"))}, lows={61: "98.5"}))
    assert [m.phase if m else None for m in marks[60:]] == [Phase.E1, Phase.E2, None, Phase.E3]


def test_real_fixture_phases():
    candles = SCENARIOS["candles_20261008_180217@live"].series.completed
    marks, seq = phase_timeline(candles)
    labelled = {f"{candles[i].opened_at:%H:%M}": m.phase for i, m in enumerate(marks) if m and i >= len(candles) - 8}
    assert labelled == {"16:15": Phase.E1, "16:30": Phase.E1, "16:45": Phase.E1, "17:00": Phase.E2, "17:45": Phase.E3}
    e2 = candles[seq.e2]
    assert candles[seq.e3].close == D("4136.23") > e2.high == D("4134.63")


# --- No hindsight -------------------------------------------------------------------------


def test_phase_timeline_never_uses_later_candles():
    candles = SCENARIOS["candles_20261008_180217@live"].series.completed
    full, _ = phase_timeline(candles)
    for k in range(60, len(candles) + 1, 7):
        truncated, _ = phase_timeline(candles[:k])
        assert truncated == full[:k]


def test_reconstructed_scenario_has_no_later_data():
    s = SCENARIOS[S_1745]
    assert s.series.completed[-1].opened_at == datetime(2026, 10, 8, 17, 45, tzinfo=CHART_TZ)
    f = s.series.forming
    assert f.open == f.high == f.low == f.close
    assert all(c.closes_at <= s.now for c in s.series.completed)


# --- Engine stays the authority -------------------------------------------------------------


@pytest.mark.parametrize("sid", list(SCENARIOS)[::10])
def test_coach_never_changes_the_engine_decision(sid):
    s = SCENARIOS[sid]
    ctx = build_context(s.series, s.now)
    engine = evaluate(ctx.diagnostics.snapshot.facts, min_room=ctx.rules.rules.min_room, expected_candle=ctx.diagnostics.snapshot.expected_candle)
    assert ctx.evaluation == engine
    assert f"Decision:\n{engine.signal.value}\n" in render_senior(ctx)


@pytest.mark.parametrize("sid", list(SCENARIOS)[::10])
def test_coach_language_has_no_prediction_or_pressure(sid):
    s = SCENARIOS[sid]
    ctx = build_context(s.series, s.now)
    text = (render_senior(ctx) + render_scenario(s, ctx)).lower()
    for phrase in FORBIDDEN_PHRASES:
        assert phrase not in text, phrase


# --- Senior output ----------------------------------------------------------------------------

SENIOR_1802 = """XAU-USDT | 15M
-------------------------
Candle: closed 2026-10-08 18:00 (17:45–18:00), latest completed
Price: 4129.82
EMA5: 4130.43

Control: BUYERS
Structure: TRANSITION (BULLISH)
EMA: BELOW
Close: ABOVE EMA
Room: NO (1.52 points)
SL: 4114.64

EMA phase: EMA continuation
Context: BREAKOUT ACCEPTANCE
MARKET STATE: TRANSITION (bullish break)

EMA JOURNEY — bullish, since 16:45   ·   this candle: EMA continuation
✓ EMA cross 16:45  close 4127.94 above EMA5 4125.33
✓ EMA retest 17:00  low 4123.51 came back to EMA5 4126.14; close 4127.75 held above
✓ EMA continuation 17:45  close 4136.23 above the retest high 4134.63
Previous: bearish journey from 16:30 lasted 1 candle (EMA cross only)
Bullish EMA journey inside TRANSITION structure.
EMA cross / retest / continuation: the EMA path, not ladder entries. BUY/SELL/WAIT: six rules only.

What changed:
Control: UNCLEAR -> BUYERS
Structure: TRANSITION/UNCLEAR -> TRANSITION/BULLISH
Current candle closed above 4134.63; the previous candle did not.

Senior Coach:
Buyers controlled this completed candle (bullish, closed at 93% of its range — upper third — above the previous close 4129.53).
The completed close 4136.23 is ABOVE the 5 EMA (4130.73); live price is BELOW the live 5 EMA, so the two EMA readings disagree.
Structure: highs 4130.81 -> 4134.63 (HIGHER_HIGH), lows 4123.18 -> 4114.64 (LOWER_LOW). The latest swing high 4134.63 has been broken by a CLOSE.
EMA continuation on this candle: the close went beyond the EMA retest candle from 17:00 (EMA cross at 16:45).
Missing for a signal: live price is not ABOVE the live 5 EMA (BELOW); room is NO.

Entry location:
No valid engine setup: entry location does not apply.

Teaching question:
Why is a wick beyond the swing level not enough to call it a break?

Decision:
WAIT

Your decision."""


def test_senior_output_for_recorded_fixture():
    RulebookStore().activate("v1.0")  # the canonical rulebook (this module otherwise uses conftest.signal_rules)
    lines = []
    assert cli.main(["senior", "--candles-file", str(FIXTURE_1802)], say=lines.append) == 0
    assert lines == [SENIOR_1802]


def test_senior_reconstructed_buy_state():
    s = SCENARIOS[S_1745]
    ctx = build_context(s.series, s.now)
    text = render_senior(ctx)
    assert ctx.structure_context is StructureContext.BREAKOUT_ACCEPTANCE
    assert "Decision:\nBUY" in text and "Missing for a signal" not in text


def test_senior_live_makes_one_request_and_waits_once():
    calls, sleeps = [], []
    response = CandleResponse.from_file(FIXTURE_1802)

    def fetch():
        calls.append(1)
        return response

    out = []
    code = cli.main(["senior", "--wait-close"], say=out.append, fetch=fetch, sleep=sleeps.append,
                    clock=lambda: datetime(2026, 10, 8, 17, 59, 0, tzinfo=CHART_TZ))
    assert code == 0 and calls == [1] and sleeps == [80.0]
    assert out[0].startswith("XAU-USDT | 15M")


# --- Contest ------------------------------------------------------------------------------------


class Script:
    """Feeds answers and records everything shown before each answer."""

    def __init__(self, answers):
        self.answers = list(answers)
        self.shown: list[str] = []
        self.seen_before: list[str] = []

    def say(self, text):
        self.shown.append(str(text))

    def ask(self, prompt):
        self.seen_before.append("\n".join(self.shown))
        return self.answers.pop(0)


def run_contest(answers, scenario=S_1730, tmp_log=None):
    script = Script(answers)
    args = ["contest", "--scenario", scenario]
    if tmp_log:
        args += ["--log", str(tmp_log)]
    code = cli.main(args, ask=script.ask, say=script.say)
    return code, script


def test_contest_does_not_reveal_the_answer_before_all_answers(tmp_path):
    code, script = run_contest(["b", "above", "transition", "none", "buy", "1"], tmp_log=tmp_path / "a.jsonl")
    assert code == 0
    for before in script.seen_before:
        for leak in ("Score:", "Decision:", "Senior Coach", "Control: ", "BUYERS", "SELLERS", "UNCLEAR",
                     "HH_HL", "LH_LL", "TRANSITION", "WAIT", "Phase:"):
            assert leak not in before, leak
    assert "Score:" in "\n".join(script.shown)


def test_contest_grades_against_engine(tmp_path):
    s = SCENARIOS[S_1730]
    ctx = build_context(s.series, s.now)
    key = answer_key(ctx)
    assert key == {"control": "UNCLEAR", "ema": "ABOVE", "structure": "TRANSITION", "phase": "NONE", "decision": "WAIT"}
    code, script = run_contest(["buyers", "above", "transition", "none", "buy", "1,3"], tmp_log=tmp_path / "a.jsonl")
    text = "\n".join(script.shown)
    assert "Score: 50/100" in text
    assert "Control: you said BUYERS. Control is UNCLEAR" in text
    assert "The engine says WAIT because market control is UNCLEAR" in text


def test_contest_invalid_answer_is_asked_again(tmp_path):
    _, script = run_contest(["maybe", "u", "a", "t", "0", "w", "1"], tmp_log=tmp_path / "a.jsonl")
    assert any("Please answer one of" in s for s in script.shown)
    assert "Score: 100/100" in "\n".join(script.shown)


# --- Grading ------------------------------------------------------------------------------------


def _ctx(sid=S_1730):
    s = SCENARIOS[sid]
    return build_context(s.series, s.now)


def test_points_total_100():
    assert sum(POINTS.values()) == 100
    assert POINTS == {"control": 20, "ema": 20, "structure": 20, "phase": 10, "decision": 30}


def test_grade_all_correct():
    ctx = _ctx()
    g = grade(ctx, answer_key(ctx), dict(answer_key(ctx)))
    assert (g.score, g.missed, g.reasons) == (100, [], [])


def test_grade_only_decision_wrong():
    ctx = _ctx()
    answers = dict(answer_key(ctx)) | {"decision": "BUY"}
    g = grade(ctx, answer_key(ctx), answers)
    assert g.score == 70
    assert g.correct == ["Control", "EMA", "Structure", "Phase"]
    assert g.missed == ["Decision"]
    assert "market control is UNCLEAR" in g.reasons[0]


def test_evidence_feedback_separates_fact_falsehood_and_interpretation():
    ctx = _ctx()
    choices = evidence_choices(ctx)
    upper, prev, looks = 0, 2, len(choices) - 1
    g = grade(ctx, answer_key(ctx), dict(answer_key(ctx)), choices, (upper, prev))
    assert "FALSE for this candle" in g.evidence_feedback[0]  # 31% is not the upper third
    assert "TRUE (fact)" in g.evidence_feedback[1]
    g = grade(ctx, answer_key(ctx), dict(answer_key(ctx)), choices, (looks,))
    assert BIAS_CHALLENGE in g.evidence_feedback[0]


# --- Learning log ---------------------------------------------------------------------------------


def test_log_appends_minimal_records(tmp_path):
    ctx = _ctx()
    g = grade(ctx, answer_key(ctx), dict(answer_key(ctx)) | {"decision": "BUY"})
    path = tmp_path / "attempts.jsonl"
    log_attempt("s1", {"decision": "BUY"}, g, path, now=datetime(2026, 10, 9, 12, 0, tzinfo=CHART_TZ))
    log_attempt("s2", {"decision": "WAIT"}, g, path)
    rows = [json.loads(line) for line in path.read_text(encoding="utf-8").splitlines()]
    assert len(rows) == 2
    assert set(rows[0]) == {"timestamp", "scenario", "answers", "score", "mistakes"}
    assert rows[0] == {"timestamp": "2026-10-09T12:00:00+05:30", "scenario": "s1", "answers": {"decision": "BUY"},
                       "score": 70, "mistakes": ["Decision"]}


def test_contest_writes_the_log(tmp_path):
    log = tmp_path / "attempts.jsonl"
    run_contest(["u", "a", "t", "none", "wait", "1"], tmp_log=log)
    row = json.loads(log.read_text(encoding="utf-8"))
    assert row["scenario"] == S_1730 and row["score"] == 100 and row["mistakes"] == []


def test_log_path_travels_with_git_but_secrets_do_not():
    """Owner decision 2026-10-12: the learning log is tracked so every machine syncs through git; secrets never are."""
    from bots.xau_screenshot.coach.grading import LOG_PATH
    from bots.xau_screenshot.config import REPO_ROOT

    assert LOG_PATH == REPO_ROOT / "storage" / "bot-coach" / "attempts.jsonl"
    ignored = (REPO_ROOT / ".gitignore").read_text(encoding="utf-8").splitlines()
    assert "/storage/bot-coach/" not in ignored
    assert "/bots/xau_screenshot/.env" in ignored and ".env" in ignored


# --- Bias challenge -------------------------------------------------------------------------------


@pytest.mark.parametrize(
    ("text", "found"),
    [
        ("It will go up", ["will"]),
        ("price is going to reverse", ["going to"]),
        ("I think buyers are strong", ["i think"]),
        ("looks bullish to me", ["looks bullish"]),
        ("Looks Bearish", ["looks bearish"]),
        ("it already went up", ["already went up"]),
        ("I missed the move", ["missed"]),
        ("close above EMA and above previous close", []),
        ("buyers are willing", []),
    ],
)
def test_detect_bias(text, found):
    assert detect_bias(text) == found


def test_contest_challenges_biased_free_text(tmp_path):
    log = tmp_path / "attempts.jsonl"
    _, script = run_contest(["u", "a", "t", "none", "wait", "it will go up", "3"], tmp_log=log)
    assert any(BIAS_CHALLENGE in s for s in script.shown)
    row = json.loads(log.read_text(encoding="utf-8"))
    assert row["answers"]["free_text"] == "it will go up"
    assert row["answers"]["bias_phrases"] == ["will"]
