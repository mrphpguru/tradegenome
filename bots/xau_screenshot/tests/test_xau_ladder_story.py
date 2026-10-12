"""The plain-language Ladder Backtest summary: every number is read from the existing outputs (ladder_analysis /
ladder_journey), the journey funnel reconciles exactly, the wording is descriptive (no claims about why a trade lost),
and the Summary is the default view with dense diagnostics under a collapsed Technical details section."""
import re
from decimal import Decimal as D

import pytest

from bots.xau_screenshot.backtest import ladder_analysis as A
from bots.xau_screenshot.backtest import ladder_journey as J
from bots.xau_screenshot.backtest import ladder_story as S
from bots.xau_screenshot.backtest.ladder import CLOSE_ALL, FIXED, TRAIL
from bots.xau_screenshot.backtest.ladder_backtest import LadderConfig, run_points
from bots.xau_screenshot.backtest.ladder_report import report_text

from test_xau_ladder_backtest import world  # noqa: F401

FORBIDDEN = ("because", "due to", "caused", "cause ", "should", "bad ", "good ", "weak", "strong", "mistake", "fault",
             "blame", "always", "never works", "guarantee", "will win", "will lose", "predict")


@pytest.fixture(params=[CLOSE_ALL, TRAIL])
def result(request, world):  # noqa: F811
    _, _, data, _ = world
    return run_points(data, LadderConfig(FIXED, request.param))


def test_headline_and_sides_are_the_existing_outputs(result):
    st = S.story(result)
    s = A.summarize(result)
    h = st.headline
    assert (h.trades, h.closed, h.incomplete, h.wins) == (s.all.trades, s.all.closed, s.all.not_closed, s.all.wins)
    assert (h.realized, h.average, h.win_rate) == (s.all.realized_closed, s.all.mean_closed, s.all.win_rate)
    assert h.max_drawdown == A.equity(result.trades).max_drawdown
    assert (h.incomplete_realized, h.incomplete_mark) == (s.all.realized_open, s.all.unrealized_open)
    assert h.rule_set == f"{result.version.id} · {result.version.hash}"
    for row, g in zip(st.sides, s.sides):
        assert (row.side, row.closed, row.wins, row.realized, row.average) == (
            g.name, g.closed, g.wins, g.realized_closed, g.mean_closed)
        assert row.max_drawdown == A.equity(result.trades, g.name).max_drawdown
    for row, g in zip(st.ladder, s.fills):
        assert (row.closed, row.realized, row.average) == (g.closed, g.realized_closed, g.mean_closed)
    assert [r.lots for r in st.ladder] == [str(q) for q in A.fill_levels(result.data.rules)]


def test_the_report_totals_are_unchanged(result):
    text = report_text(result)
    closed = re.search(r"\nALL: .*?realized total ([+-][\d.]+) point-lots", text, re.S).group(1)
    assert closed == A.pl(S.story(result).headline.realized)


def test_journey_funnel_reconciles_with_the_trade_events(result):
    st = S.story(result)
    rows = {r.key: r for r in next(s for s in J.journey_report(result).sides if s.side == J.ALL).rows}
    closed = st.headline.closed
    assert rows["never"].count + rows["m1"].count == closed
    assert rows["m1_stop1"].count + rows["m1_init"].count + rows["m2"].count == rows["m1"].count
    assert rows["m2_stop2"].count + rows["m2_m3"].count == rows["m2"].count
    assert rows["m3_close"].count + rows["m3_trail"].count + rows["m3_stop"].count == rows["m3"].count
    by_label = {step.label: step for step in st.funnel}
    m = result.data.rules
    assert by_label[f"Reached +{m.m1_points:.2f} ({m.m1_book_pct}% booked)"].count == rows["m1"].count
    assert by_label[f"Never reached +{m.m1_points:.2f} → initial stop"].count == rows["never"].count
    trail = result.config.tp2 == TRAIL
    assert ("then closed all at TP2" in by_label) != trail
    assert ("then the trail was stopped out" in by_label) == trail
    for level, touched, booked, only in st.touches:
        assert touched == booked + only and only >= 0
    # every counted journey comes from the recorded events (the reconciliation in ladder_journey holds)
    assert J.journey_report(result).problems == ()


def test_sentences_state_exact_numbers_and_make_no_causal_claims(result):
    st = S.story(result)
    text = " ".join(st.sentences + st.definitions).lower()
    for word in FORBIDDEN:
        assert word not in text, word
    h = st.headline
    assert f"{S.pl(h.realized)} point-lots" in st.sentences[1]
    assert f"{h.wins:,} of {h.closed:,} ({h.win_rate})" in st.sentences[1]
    assert S.pl(h.max_drawdown) in st.sentences[2]
    assert any("Break-even = the average entry price" in d and "not the +5.00 milestone" in d for d in st.definitions)


def test_crafted_journeys_flow_into_the_story():
    from test_xau_ladder_analysis import crafted
    from test_xau_ladder_backtest import TP_EMA, TP_ROWS

    _, _, r1 = crafted("BUY", [(0, 0, 0, 0), (0, 5.5, 0, 5.2), (5.2, 5.2, -5, -5)])  # +5.00 → milestone 1 stop
    st = S.story(r1)
    steps = {s.label: s for s in st.funnel}
    assert steps["Reached +5.00 (30% booked)"].count == 1
    assert steps["then came back to the milestone 1 stop (reference -5.00)"].count == 1
    assert steps["Reached TP1 +10.00 (another 30% booked)"].count == 0
    assert st.ladder[0].closed == 1 and st.ladder[0].realized == D("-0.60")
    _, _, r2 = crafted("SELL", TP_ROWS, ema=TP_EMA)  # E2 fills, +5.00, TP1, TP2 Close All
    st = S.story(r2)
    assert {s.label: s.count for s in st.funnel}["then closed all at TP2"] == 1
    assert st.ladder[1].closed == 1 and st.ladder[0].closed == 0  # 0.60 lots filled
    _, _, r3 = crafted("BUY", [(0, 0, 0, 0), (0, 5.5, -10.5, -10)])  # +5.00 touched in the stop minute
    st = S.story(r3)
    assert st.touches[0] == ("+5.00", 1, 0, 1)
    assert any("touched +5.00 by price in the same minute" in x for x in st.sentences)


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


def test_the_summary_is_the_default_view_with_details_collapsed(root, world):  # noqa: F811
    from bots.xau_screenshot.coach.ladder_backtest_view import LadderBacktestWindow

    _, _, data, _ = world
    w = LadderBacktestWindow(root, preparer=lambda progress, version: data)
    w.views.select(w.trades_tab)
    w.run(wait=True)
    assert w.views.select() == str(w.summary_tab)  # back on the Summary after a run
    st = S.story(w.result)
    assert w.cards["realized"][0].cget("text") == S.pl(st.headline.realized)
    assert w.cards["drawdown"][0].cget("text") == S.pl(st.headline.max_drawdown)
    assert w.cards["closed"][0].cget("text") == f"{st.headline.closed:,}"
    assert st.headline.rule_set in w.identity.cget("text") and st.headline.period in w.identity.cget("text")
    assert w.sides_table.set("side:BUY", "total") == S.pl(st.sides[0].realized)
    assert len(w.funnel_table.get_children()) == len(st.funnel)
    assert w.ladder_table.set("lots:0.30", "entries") == "E1 only"
    assert st.sentences[0][2:] in w.story_text.cget("text") or st.sentences[0] in w.story_text.cget("text")
    assert not w.details.winfo_manager()  # data quality, all groups and the full report: collapsed by default
    assert w.quality.master is w.details and w.report.master is w.details
    w.toggle_details()
    assert w.details.winfo_manager() and "Verified 1-minute bars used" in w.quality.cget("text")
    w.close()
