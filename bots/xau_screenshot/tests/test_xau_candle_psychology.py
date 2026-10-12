"""Phase 4 — Candle Psychology (approved 2026-10-10): retrospective wording from existing Rule 1 facts."""
from datetime import timedelta
from decimal import Decimal
from fractions import Fraction
from pathlib import Path

import pytest

from bots.xau_screenshot.coach import psychology as psychology_module
from bots.xau_screenshot.coach.coach import FORBIDDEN_PHRASES, render_compact, render_senior
from bots.xau_screenshot.coach.context import build_context
from bots.xau_screenshot.coach.desktop import CANDLE_FONT, CANDLE_WIDTH, CoachWindow, DesktopBridge, build_view, live_note
from bots.xau_screenshot.coach.grading import Grade
from bots.xau_screenshot.coach.journey import build_journey
from bots.xau_screenshot.coach.psychology import candle_psychology, close_third
from bots.xau_screenshot.coach.questions import load_scenarios, rule_question
from bots.xau_screenshot.market_data.candles import BAR, Candle, CandleSeries
from bots.xau_screenshot.market_data.structure import market_control
from bots.xau_screenshot.models import MarketControl
from bots.xau_screenshot.rules import evaluate

from market_helpers import T0, trend_bars

SCENARIOS = load_scenarios()
D = Decimal
FORBIDDEN = FORBIDDEN_PHRASES + ("price will", "price should", "likely", "expect", "wait for", "enter", "buy here",
                                 "sell here", "good setup", "bad setup", "long wick", "short wick", "large body",
                                 "small body")


def scen(t):
    s = SCENARIOS[f"candles_20261008_180217@{t}"]
    return build_context(s.series, s.now)


def psych(t):
    return candle_psychology(scen(t))


def with_last(o, h, l, c, prev_close="4040"):
    """A real 80-candle trend with the last two candles replaced (previous close fixed)."""
    bars = trend_bars(80)
    prev = bars[-2]
    prev = Candle(prev.opened_at, prev.open, max(prev.open, D(prev_close)) + D("0.1"),
                  min(prev.open, D(prev_close)) - D("0.1"), D(prev_close))
    last = Candle(bars[-1].opened_at, D(o), D(h), D(l), D(c))
    completed = bars[:-2] + [prev, last]
    forming = Candle(last.closes_at, last.close, last.close, last.close, last.close)
    return build_context(CandleSeries(completed, forming), last.closes_at + timedelta(seconds=1))


# --- 15. The approved proposal examples (exact wording) ---------------------------------------------------


@pytest.mark.parametrize(
    ("t", "sentences"),
    [
        ("20261008_1745", ("Buyers controlled this completed candle (bullish, closed at 93% of its range — upper third — "
                           "above the previous close 4129.53).",)),
        ("20261008_0115", ("Sellers controlled this completed candle (bearish, closed at 12% of its range — lower third — "
                           "below the previous close 4109.89); sellers kept control.",)),
        ("20261008_1530", ("Sellers controlled this completed candle (bearish, closed at 27% of its range — lower third — "
                           "below the previous close 4128.14); control shifted from buyers to sellers on this candle.",
                           "One candle did not change the structure: it remains HH/HL (TRENDING BULLISH).")),
        ("20261008_1645", ("Buyers controlled this completed candle (bullish, closed at 96% of its range — upper third — "
                           "above the previous close 4122.12).",
                           "One candle did not change the structure: it remains LH/LL (TRENDING BEARISH).")),
        ("20261008_1700", ("Buyers did not keep control: sellers pushed below the open, but the close came back to 38% of "
                           "the range (middle third); it traded above the swing high 4130.81 but closed back below it.",)),
        ("20261008_1730", ("Control was unclear: buyers pushed above the open, but the close fell back to 31% of the range "
                           "(lower third).",)),
        ("20261008_1715", ("Control was unclear: buyers pushed above the open, but the close fell back to 30% of the range "
                           "(lower third); it traded above the swing high 4130.81 but closed back below it.",)),
    ],
)
def test_proposal_examples(t, sentences):
    assert psych(t).sentences == sentences


# --- 1. Exact wording per case --------------------------------------------------------------------------------


def test_buyers_and_sellers_wording_and_relations():
    assert psych("20261008_1745").relation is None  # previous candle UNCLEAR
    assert psych("20261008_0115").relation == "kept"
    shift = psych("20261008_1530")
    assert (shift.previous_control, shift.control, shift.relation) == (MarketControl.BUYERS, MarketControl.SELLERS, "shift")
    loss = psych("20261008_1700")
    assert (loss.previous_control, loss.control, loss.relation) == (MarketControl.BUYERS, MarketControl.UNCLEAR, "loss")


@pytest.mark.parametrize(
    ("o", "h", "l", "c", "prev", "sentence"),
    [
        ("4040", "4044", "4039", "4040.5", "4040", "Control was unclear: buyers pushed above the open, but the close fell "
                                                   "back to 30% of the range (lower third)."),
        ("4040", "4043", "4039", "4041", "4040", "Control was unclear: buyers pushed above the open, but the close fell "
                                                 "back to 50% of the range (middle third)."),
        ("4040", "4041", "4037", "4040.5", "4041", "Control was unclear: buyers closed in the upper third, but not above "
                                                   "the previous close 4041."),
        ("4040", "4041", "4037", "4039.5", "4038", "Control was unclear: sellers pushed below the open, but the close came "
                                                   "back to 62% of the range (middle third)."),
        ("4040", "4043", "4039", "4039.2", "4039", "Control was unclear: sellers closed in the lower third, but not below "
                                                   "the previous close 4039."),
        ("4040", "4041", "4039", "4040", "4040", "Control was unclear: open and close were equal: neither side moved the "
                                                 "candle."),
    ],
)
def test_unclear_battle_cases_synthetic(o, h, l, c, prev, sentence):
    ctx = with_last(o, h, l, c, prev)
    assert ctx.evaluation.control is MarketControl.UNCLEAR
    p = candle_psychology(ctx)
    assert p.sentence.replace("Buyers did not keep control", "Control was unclear") \
        .replace("Sellers did not keep control", "Control was unclear") == sentence


def test_no_body_and_no_range():
    doji = candle_psychology(with_last("4040", "4041", "4039", "4040"))
    assert doji.body == "no body" and doji.failed == "no_body"
    flat = candle_psychology(with_last("4040", "4040", "4040", "4040"))
    assert flat.third is None and flat.failed == "no_range"
    assert flat.sentence.endswith("the candle had no range: neither side moved it.")


def test_breakdown_attempt_wording():
    found = [t for t in SCENARIOS if t.startswith("candles_20261008_180217@2026")
             and (p := candle_psychology(build_context(SCENARIOS[t].series, SCENARIOS[t].now))).attempt
             and p.attempt[0] == "below"]
    assert found
    p = candle_psychology(build_context(SCENARIOS[found[0]].series, SCENARIOS[found[0]].now))
    assert f"it traded below the swing low {p.attempt[1]} but closed back above it." in p.sentence


# --- 2/3. Control equals evaluation.control; relation from the previous candle's existing evaluation ------------


@pytest.mark.parametrize("sid", list(SCENARIOS)[::2])
def test_control_and_relation_follow_existing_evaluations(sid):
    s = SCENARIOS[sid]
    ctx = build_context(s.series, s.now)
    p = candle_psychology(ctx)
    assert p.control is ctx.evaluation.control
    assert p.previous_control is ctx.previous.evaluation.control
    text = p.sentence
    if p.control is MarketControl.BUYERS:
        assert text.startswith("Buyers controlled this completed candle")
    elif p.control is MarketControl.SELLERS:
        assert text.startswith("Sellers controlled this completed candle")
    else:
        assert "controlled this completed candle" not in text
        assert text.startswith(("Control was unclear:", "Buyers did not keep control:", "Sellers did not keep control:"))
    if p.relation == "shift":
        assert {p.control, p.previous_control} == {MarketControl.BUYERS, MarketControl.SELLERS}
    assert p.not_proven is None or p.control is not MarketControl.UNCLEAR
    assert len(p.sentences) <= 2


def test_previous_evaluation_is_the_existing_one_not_recalculated():
    ctx = scen("20261008_1700")
    assert ctx.previous is not None
    assert ctx.previous.latest.opened_at == ctx.diagnostics.previous.opened_at
    assert ctx.previous.evaluation.control is MarketControl.BUYERS  # 16:45 candle


# --- 4. The 1/3 and 2/3 boundaries are exactly Rule 1's --------------------------------------------------------


@pytest.mark.parametrize("pos", [Fraction(0), Fraction(1, 3), Fraction(1, 3) + Fraction(1, 1000), Fraction(1, 2),
                                 Fraction(2, 3) - Fraction(1, 1000), Fraction(2, 3), Fraction(1)])
def test_third_boundaries_match_rule_1(pos):
    low, high = D(4000), D(4003)
    close = low + D(pos.numerator) * (high - low) / D(pos.denominator)
    prev = Candle(T0, D(3999), D(3999), D(3999), D(3999))
    bull = Candle(T0 + BAR, low, high, low, close)
    bear = Candle(T0 + BAR, high, high, low, close)
    position = (close - low) / (high - low)
    third = close_third(position)
    assert (market_control([prev, bull]) is MarketControl.BUYERS) == (third == "upper" and close > low)
    prev_high = Candle(T0, D(4010), D(4010), D(4010), D(4010))
    assert (market_control([prev_high, bear]) is MarketControl.SELLERS) == (third == "lower" and close < high)


# --- 5/6. No hindsight; forming candle has no effect --------------------------------------------------------------


def test_no_hindsight():
    full = SCENARIOS["candles_20261008_180217@live"].series.completed
    for sid in [s for s in SCENARIOS if s.startswith("candles_20261008_180217@2026")][::15]:
        s = SCENARIOS[sid]
        cut = s.series.completed[-1].opened_at
        upto = [c for c in full if c.opened_at <= cut]
        nxt = next(c for c in full if c.opened_at > cut)
        again = build_context(CandleSeries(upto, Candle(nxt.opened_at, nxt.open, nxt.open, nxt.open, nxt.open)), s.now)
        assert candle_psychology(again) == candle_psychology(build_context(s.series, s.now))


def test_forming_candle_has_no_effect():
    s = SCENARIOS["candles_20261008_180217@20261008_1745"]
    f = s.series.forming
    wild = Candle(f.opened_at, f.open, f.open + D("30"), f.open - D("30"), f.open - D("25"))
    assert candle_psychology(build_context(CandleSeries(s.series.completed, wild), s.now)) == psych("20261008_1745")


# --- 7/8/9. Decision, Market State and EMA Journey unchanged -------------------------------------------------------


@pytest.mark.parametrize("sid", list(SCENARIOS)[::4])
def test_decision_market_state_and_journey_unchanged(sid):
    s = SCENARIOS[sid]
    ctx = build_context(s.series, s.now)
    engine = evaluate(ctx.diagnostics.snapshot.facts, min_room=ctx.rules.rules.min_room, expected_candle=ctx.diagnostics.snapshot.expected_candle)
    state, journey = ctx.market_state, build_journey(ctx)
    candle_psychology(ctx)
    assert ctx.evaluation == engine and ctx.market_state is state and build_journey(ctx) == journey
    assert build_view(ctx, rule_question(ctx)).decision == engine.signal.value


# --- 10/11. No wick/body thresholds; no prediction/advice ---------------------------------------------------------


def test_no_wick_or_body_thresholds():
    source = Path(psychology_module.__file__).read_text(encoding="utf-8").lower().split('"""', 2)[2]  # skip docstring
    for token in ("wick", "body_ratio", "body /", "/ body", "0.4", "0.6", "0.1", "* 100 >", "ratio"):
        assert token not in source, token
    assert "position * 3 >= 2" in source and "position * 3 <= 1" in source  # Rule 1's own boundaries


@pytest.mark.parametrize("sid", list(SCENARIOS)[::3])
def test_no_prediction_or_advice(sid):
    s = SCENARIOS[sid]
    p = candle_psychology(build_context(s.series, s.now))
    text = " ".join((*p.sentences, *p.desktop_lines(), p.one_line())).lower()
    for phrase in FORBIDDEN:
        assert phrase not in text, phrase


# --- 12/13/14. Desktop height, console senior replaces V1, console auto ---------------------------------------------


def test_console_senior_replaces_the_v1_control_sentence():
    text = render_senior(scen("20261008_1745"))
    assert "Buyers controlled this completed candle (bullish, closed at 93%" in text
    assert "Buyers controlled the completed candle: it closed bullish" not in text
    assert text.count("controlled this completed candle") == 1
    shift = render_senior(scen("20261008_1530"))
    assert "One candle did not change the structure: it remains HH/HL (TRENDING BULLISH)." in shift


def test_console_auto_line():
    text = render_compact(scen("20261008_1530"))
    assert "  Candle: Sellers controlled: bearish, 27% (lower third), below prev close 4128.14 · shift BUYERS → SELLERS\n" in text


def test_desktop_row_fits_two_lines_and_window_stays_900(root):
    import tkinter.font as tkfont

    font = tkfont.Font(root=root, font=CANDLE_FONT)
    for sid in SCENARIOS:
        lines = candle_psychology(build_context(SCENARIOS[sid].series, SCENARIOS[sid].now)).desktop_lines()
        assert 1 <= len(lines) <= 2
        assert all(font.measure(line) <= CANDLE_WIDTH for line in lines), lines
    win = CoachWindow(root, DesktopBridge())
    long_grade = Grade(0, [], ["Rule question"], ["You said Rule 5. Failing now: Rule 1 (Market control): market control "
                                                   "is UNCLEAR; Rule 4 (Structure): structure is TRANSITION with no direction."],
                       ["Give me observable price evidence. (detected: will)"])
    for sid in list(SCENARIOS)[::6]:
        c = build_context(SCENARIOS[sid].series, SCENARIOS[sid].now)
        win.handle("candle", build_view(c, rule_question(c)))
        root.update_idletasks()
        assert root.winfo_reqheight() <= 900, sid  # question state fits the fixed 900px window
        win.handle("grade", long_grade)
        root.update_idletasks()
        assert root.winfo_reqheight() <= 900, sid  # graded state fits too
    before, after = scen("20261008_1745"), scen("20261008_1745")
    win.handle("live", live_note(before, after, before.diagnostics.latest.closes_at))
    root.update_idletasks()
    assert root.winfo_reqheight() <= 900
    ctx = scen("20261008_1530")
    win.handle("candle", build_view(ctx, rule_question(ctx)))
    assert win.reason.winfo_manager()  # the reason box is back for the new question
    assert win.candle.cget("text") == (
        "CANDLE · Sellers controlled: bearish, 27% (lower third), below prev close 4128.14 · shift BUYERS → SELLERS\n"
        "Not proven: One candle did not change the structure: it remains HH/HL (TRENDING BULLISH).")
    assert "Control:" not in win.changes.cget("text")  # moved into the CANDLE row, not duplicated


def test_window_geometry_is_unchanged():
    source = Path(psychology_module.__file__).parent.joinpath("desktop.py").read_text(encoding="utf-8")
    assert 'root.geometry("1110x900")' in source


@pytest.fixture
def root():
    tk = pytest.importorskip("tkinter")
    try:
        r = tk.Tk()
    except tk.TclError:
        pytest.skip("no display")
    r.withdraw()
    yield r
    r.destroy()
