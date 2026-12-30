"""Why a story ended at its TP or SL (viewer/story_why.py, doc 102 §7; owner 10 Dec 2026)."""
from __future__ import annotations

from bots.tradegenome_sentinel.viewer import story_why as sw

T0 = 1_796_860_440_000  # 10 Dec 2026 05:24 IST


def story(exit_px: float, end_min: int) -> dict:
    return {"strategy": "ema5", "side": "short",
            "steps": [{"phase": "entered", "ms": T0, "price": 3832.88}, {"phase": "ended", "ms": T0 + end_min * 60_000, "price": exit_px}],
            "levels": [{"kind": "entry", "price": 3832.88}, {"kind": "sl", "price": 3846.95}, {"kind": "exit", "price": exit_px}]}


def minutes(path: list[tuple[float, float]]) -> dict:
    return {T0 + k * 60_000: {"h": h, "l": lo} for k, (h, lo) in enumerate(path)}


REC = {"session": {"label": "Session", "backtest": {"London": {"trades": 87, "avg_pts": -2.33}},
                   "paper": {"London": {"trades": 23, "avg_pts": -3.95}}},
       "vol_1h": {"label": "1H volatility", "backtest": {"expansion": {"trades": 100, "avg_pts": 3.56}},
                  "paper": {"expansion": {"trades": 34, "avg_pts": 2.71}}}}


def test_a_target_says_how_it_got_there_with_its_numbers():
    w = sw.why_end(story(3818.81, 20), minutes([(3833.5, 3828.0), (3830.0, 3820.0), (3822.0, 3817.0)]),
                   [(T0 - 4 * 3_600_000, "fomc_decision")], {"fomc_decision": "Fed rate decision"},
                   {"c": {"bias_4h": "against", "bias_1d": "sideways", "vol_1h": "expansion", "session": "London"}}, REC)
    assert w["title"].startswith("Why it reached") and w["r"] > 0.9
    assert "0.04R against you" in w["lines"][0] and "+1.13R at best (05:26)" in w["lines"][0] and "out 20 min after the entry" in w["lines"][0]
    assert w["lines"][1] == "Bigger trend at the setup: 1D sideways, 4H against the trade."  # the Fed was > 1 h before: not quoted
    assert "1H volatility = expansion made 3.56 pts each in the backtest (100) and 2.71 on paper (34)" in w["lines"][2]


def test_a_stop_says_it_turned_and_quotes_news_inside_the_trade_and_the_losing_group():
    w = sw.why_end(story(3846.95, 14), minutes([(3833.0, 3826.0), (3847.0, 3830.0)]),
                   [(T0 + 5 * 60_000, "us_cpi")], {"us_cpi": "US CPI"}, {"c": {"session": "London", "vol_1h": "expansion"}}, REC)
    assert w["title"] == "Why it hit the SL" and w["r"] == -1.0
    assert w["lines"][0].startswith("It went +0.49R your way first") and "14 min after the entry" in w["lines"][0]
    assert w["lines"][1] == "News: US CPI came out at 05:29 IST, inside the trade."
    assert "Session = London lost 2.33 pts each" in w["lines"][2]  # the winning group (expansion) is not quoted for a loss


def test_nothing_is_guessed():
    assert sw.why_end({"steps": [{"phase": "entered", "ms": T0}], "levels": []}) is None  # not ended / no levels
    w = sw.why_end(story(3818.81, 20))  # no minutes, no news, no record
    assert w is None


def test_after_a_stop_it_says_if_the_target_came_later_and_the_stop_that_would_have_held():
    st = story(3846.95, 2)  # short 3832.88, SL 3846.95: 14.07 points
    m = minutes([(3833.0, 3826.0), (3840.0, 3830.0), (3847.5, 3839.0), (3849.0, 3840.0), (3841.0, 3789.0)])
    p = sw.parts(st)
    line = sw.after_line(p, m, 3790.67, max(m))
    assert line == ("After the SL the price reached the TP 3790.67 at 05:28. It first went 2.05 points past the SL: a stop wider than 16.12 points "
                    "would have held, this one was 14.07.")
    assert sw.why_end(st, m, after=line)["lines"][1] == line


def test_after_a_stop_the_target_that_never_came_and_what_is_not_asked():
    p = sw.parts(story(3846.95, 1))
    m = minutes([(3833.0, 3826.0), (3847.0, 3830.0)] + [(3860.0, 3850.0)] * 180)
    assert sw.after_line(p, m, 3790.67, max(m)).startswith("In the 3 hours after the SL the price never reached the TP 3790.67")
    assert sw.after_line(p, m, None, max(m)) is None  # no fixed target
    assert sw.after_line(p, minutes([(3833.0, 3826.0), (3847.0, 3830.0)]), 3790.67, T0 + 60_000) is None  # no candle after the stop: nothing said
    assert sw.after_line(sw.parts(story(3818.81, 1)), m, 3790.67, max(m)) is None  # it won
