"""Step 3 plan (owner 21 Dec 2026): "When should the trade start?" = a start, "only if" checks, guard rails.
The RSI step and the only-if checks of strategies/ir_eval.py, on made-up NSE minutes."""
import json
from datetime import date, timedelta, datetime
from pathlib import Path
from zoneinfo import ZoneInfo

from bots.tradegenome_sentinel.strategies import ir_eval

MIN = 60_000
Z = ZoneInfo("Asia/Kolkata")
REPO = Path(__file__).resolve().parents[3]
DAY = date(2026, 12, 14)  # a Monday


def _ms(d: date, h: int, m: int) -> int:
    return int(datetime(d.year, d.month, d.day, h, m, tzinfo=Z).timestamp() * 1000)


def _minutes(price, lead_weekdays: int = 0) -> dict:
    """NSE hours 09:15-15:30 of 7 Dec .. 14 Dec 2026 (weekdays); price(k) = the close of the k-th minute overall.
    lead_weekdays: that many earlier weekdays too (k negative there), for a slow EMA's warm-up (Mark Library ema)."""
    days = [date(2026, 12, 7) + timedelta(days=n) for n in range(-3 * lead_weekdays - 3, 8)]
    days = [d for d in days if d.weekday() < 5]
    early = [d for d in days if d < date(2026, 12, 7)][-lead_weekdays:] if lead_weekdays else []
    f, k = {}, -375 * len(early)
    for d in early + [d for d in days if d >= date(2026, 12, 7)]:
        t = _ms(d, 9, 15)
        for _ in range(375):
            c = price(k)
            f[t] = (c, c + 1, c - 1, c)
            t, k = t + MIN, k + 1
    return f


def _straddle(only_if=None, only_if_join=None, **extra) -> dict:
    """The 09:20 straddle (fixed legs); only_if = one Trade-if box (all lines), only_if_join "any" = one box per line."""
    ir = json.loads((REPO / "contracts" / "samples" / "strategy_ir_v2_straddle_920.json").read_text(encoding="utf-8"))
    if only_if:
        extra["ways"] = [{"side": "any", "all": [c]} for c in only_if] if only_if_join == "any" else [{"side": "any", "all": only_if}]
    return {**ir, **extra}


def test_the_vocabulary_has_the_rsi_step_and_every_only_if_check_the_evaluator_runs():
    v = json.loads((REPO / "contracts" / "strategy_vocabulary.json").read_text(encoding="utf-8"))["blocks"]
    assert v["rsi"]["role"] == "setup" and "rsi" in ir_eval.SETUP
    assert {k for k, b in v.items() if b["role"] == "only_if"} == set(ir_eval.ONLY_IF)
    assert "candle_colour" in ir_eval.ONLY_IF


def test_a_price_and_ema_check_lets_the_09_20_start_through_only_on_the_right_side():
    f = _minutes(lambda k: 26000.0 + k)  # rising all week: every close above its EMA
    up = _straddle(only_if=[{"block": "price_vs_ema", "params": {"tf": "15m", "side": "above", "period": 20}}])
    down = _straddle(only_if=[{"block": "price_vs_ema", "params": {"tf": "15m", "side": "below", "period": 20}}])
    assert len(ir_eval.run_day(f, DAY, up)) == 1
    assert ir_eval.run_day(f, DAY, down) == []  # at a time fires once: no later start, no trade, no endless wait


def test_rsi_level_and_fast_slow_ema_checks_read_their_own_timeframe():
    f = _minutes(lambda k: 26000.0 + k, lead_weekdays=25)
    rsi_ok = _straddle(only_if=[{"block": "rsi_level", "params": {"tf": "1h", "period": 14, "side": "above", "level": 45}}])
    rsi_no = _straddle(only_if=[{"block": "rsi_level", "params": {"tf": "1h", "period": 14, "side": "below", "level": 45}}])
    pair = _straddle(only_if=[{"block": "ema_pair", "params": {"tf": "15m", "fast": 9, "side": "above", "slow": 21}}])
    assert len(ir_eval.run_day(f, DAY, rsi_ok)) == 1 and ir_eval.run_day(f, DAY, rsi_no) == []
    assert len(ir_eval.run_day(f, DAY, pair)) == 1


def test_the_expiry_day_check_needs_the_chains_expiry_list():
    ir = _straddle(only_if=[{"block": "expiry_day", "params": {"when": "day_before", "expiry": "week"}}])
    assert any("expiry_day" in x for x in ir_eval.coverage(ir, positions=False))
    assert ir_eval.coverage(ir, positions=True) == []
    f = _minutes(lambda k: 26000.0, lead_weekdays=10)
    lo = _ms(DAY, 0, 0)
    tue = lambda d: [date(2026, 12, 15), date(2026, 12, 22)]  # noqa: E731
    mon = lambda d: [date(2026, 12, 14), date(2026, 12, 21)]  # noqa: E731
    run = lambda r, x: ir_eval.past_ir(r, f, since_ms=lo, positions=True, expiries=x)["setups"]  # noqa: E731
    assert len(run(ir, tue)) == 1 and run(ir, mon) == []
    is_exp = _straddle(only_if=[{"block": "expiry_day", "params": {"when": "is_expiry", "expiry": "week"}}])
    assert len(run(is_exp, mon)) == 1 and run(is_exp, tue) == []


def test_the_rsi_step_starts_the_trade_on_the_cross_and_a_failed_check_waits_for_the_next_start():
    # falling until Monday 11:00, then rising: the 15M RSI crosses up through 50 once on Monday
    turn = 5 * 375 + 105
    f = _minutes(lambda k: 26000.0 - k if k < turn else 26000.0 - turn + 2 * (k - turn), lead_weekdays=10)
    rsi = {"id": "r", "block": "rsi", "window": {"from": "09:30", "to": "15:00"},
           "params": {"tf": "15m", "period": 14, "condition": "cross_up", "level": 50}}
    ir = _straddle(setup=[rsi])
    rows = ir_eval.run_day(f, DAY, ir)
    assert len(rows) == 1
    assert _ms(DAY, 11, 0) < rows[0]["conf_ms"] <= _ms(DAY, 13, 0)
    # the check fails on the first cross (price still under the 1H EMA 50): no trade that day, the loop ends
    slow = _straddle(setup=[rsi], only_if=[{"block": "price_vs_ema", "params": {"tf": "1h", "side": "above", "period": 50}}])
    assert ir_eval.run_day(f, DAY, slow) == []


def test_a_check_that_says_no_waits_for_a_later_start_the_same_day():
    turn = 5 * 375 + 105
    f = _minutes(lambda k: 26000.0 - k if k < turn else 26000.0 - turn + 2 * (k - turn), lead_weekdays=10)
    above = {"id": "r", "block": "rsi", "window": {"from": "09:30", "to": "15:00"},
             "params": {"tf": "15m", "period": 14, "condition": "above", "level": 50}}
    first = ir_eval.run_day(f, DAY, _straddle(setup=[above]))[0]["conf_ms"]
    late = ir_eval.run_day(f, DAY, _straddle(setup=[above], only_if=[
        {"block": "price_vs_ema", "params": {"tf": "15m", "side": "above", "period": 50}}]))
    assert len(late) == 1 and late[0]["conf_ms"] > first


def test_any_join_time_atr_and_level_checks():
    f = _minutes(lambda k: 26000.0 + k)
    no = {"block": "price_vs_ema", "params": {"tf": "15m", "side": "below", "period": 20}}
    yes = {"block": "time_between", "params": {"from": "09:15", "to": "09:30"}}
    assert ir_eval.run_day(f, DAY, _straddle(only_if=[no, yes])) == []
    assert len(ir_eval.run_day(f, DAY, _straddle(only_if=[no, yes], only_if_join="any"))) == 1
    late = {"block": "time_between", "params": {"from": "10:00", "to": "11:00"}}
    assert ir_eval.run_day(f, DAY, _straddle(only_if=[late])) == []
    busy = lambda side, pts: _straddle(only_if=[{"block": "atr_level", "params": {"tf": "5m", "period": 14, "side": side, "points": pts}}])  # noqa: E731
    assert len(ir_eval.run_day(f, DAY, busy("above", 5))) == 1 and ir_eval.run_day(f, DAY, busy("below", 5)) == []
    lvl = lambda side: _straddle(only_if=[{"block": "price_vs_level", "params": {"tf": "5m", "side": side, "level": "lvl:prev_day.high"}}])  # noqa: E731
    assert len(ir_eval.run_day(f, DAY, lvl("above"))) == 1 and ir_eval.run_day(f, DAY, lvl("below")) == []


def test_skip_expiry_day_and_the_cool_down_after_a_stop():
    f = _minutes(lambda k: 26000.0)
    lo = _ms(DAY, 0, 0)
    ir = _straddle(day_limits={"skip_expiry": "week"})
    assert any("expiry" in x for x in ir_eval.coverage(ir))
    run = lambda x: ir_eval.past_ir(ir, f, since_ms=lo, positions=True, expiries=x)["setups"]  # noqa: E731
    assert run(lambda d: [date(2026, 12, 14)]) == [] and len(run(lambda d: [date(2026, 12, 15)])) == 1


def test_a_cool_down_after_a_stop_out_delays_the_next_start():
    # every 20 minutes: 10 up, then a 30-point drop; a 5-point stop is hit on each drop
    f = _minutes(lambda k: 26000.0 + (k % 20 if k % 20 < 10 else -30))
    chart = {**_straddle(), "ir_version": 1, "side": "long", "max_trades_per_day": 6}
    chart.pop("position")
    chart["setup"] = [{"id": "r", "block": "rsi", "window": {"from": "09:30", "to": "15:00"},
                       "params": {"tf": "5m", "period": 3, "condition": "above", "level": 50}}]
    chart["stop"] = {"block": "stop", "params": {"at": "points", "points": 5}}
    chart["target"] = {"block": "target", "params": {"kind": "r", "r": 50}}
    plain = ir_eval.run_day(f, DAY, chart)
    cool = ir_eval.run_day(f, DAY, {**chart, "day_limits": {"wait_after_stop_min": 60}})
    stops = [x for x in plain if x["exit_kind"] == "stop"]
    assert len(stops) >= 2
    gaps = [b["conf_ms"] - a["exit_ms"] for a, b in zip(cool, cool[1:]) if a["exit_kind"] == "stop"]
    assert gaps and min(gaps) >= 60 * MIN and len(cool) < len(plain)



def test_buy_if_and_sell_if_boxes_pick_the_direction_or_skip_the_start():
    """Owner 21 Dec 2026: "At 09:20, buy if RSI above 52, sell if RSI below 32. Neither? No trade." A chart trade (no legs)."""
    up = _minutes(lambda k: 26000.0 + k, lead_weekdays=10)
    flat = _minutes(lambda k: 26000.0 + (k % 2), lead_weekdays=10)
    rule = {**_straddle(), "ir_version": 1, "side": "both"}
    rule.pop("position")
    rule["stop"] = {"block": "stop", "params": {"at": "points", "points": 50}}
    rule["target"] = {"block": "target", "params": {"kind": "r", "r": 2}}
    rsi = lambda side, lvl: {"block": "rsi_level", "params": {"tf": "15m", "period": 14, "side": side, "level": lvl}}  # noqa: E731
    rule["ways"] = [{"side": "long", "all": [rsi("above", 52)]}, {"side": "short", "all": [rsi("below", 32)]}]
    rows = ir_eval.run_day(up, DAY, rule)
    assert len(rows) == 1 and rows[0]["side"] == "long"
    down = _minutes(lambda k: 26000.0 - k, lead_weekdays=10)
    assert ir_eval.run_day(down, DAY, rule)[0]["side"] == "short"
    assert ir_eval.run_day(flat, DAY, rule) == []  # neither: no trade
    # OR inside a side: a second Buy-if box that holds is enough
    rule2 = {**rule, "ways": [{"side": "long", "all": [rsi("below", 10)]}, {"side": "long", "all": [{"block": "candle_colour", "params": {"tf": "5m", "colour": "green"}}]}]}
    assert ir_eval.run_day(up, DAY, rule2)[0]["side"] == "long"
    from bots.tradegenome_sentinel.strategies.ir_eval import coverage
    assert coverage(rule) == []


def _chart_rule(**extra) -> dict:
    rule = {**_straddle(), "ir_version": 1, "side": "both"}
    rule.pop("position")
    rule["stop"] = {"block": "stop", "params": {"at": "points", "points": 500}}
    rule["target"] = {"block": "target", "params": {"kind": "none"}}
    rule["exit"] = [{"block": "time_exit", "params": {"at": "15:15"}}]
    return {**rule, **extra}


def test_when_to_exit_open_for_n_minutes_and_a_target_in_points():
    """Step 4 (owner 21 Dec 2026): 'it has been open for N minutes' and 'NIFTY moves N points your way'."""
    flat = _minutes(lambda k: 26000.0)
    up = _minutes(lambda k: 26000.0 + k)
    held = _chart_rule(side="long", exit=[{"block": "time_exit", "params": {"at": "15:15"}}, {"block": "time_in_trade", "params": {"minutes": 45}}])
    x = ir_eval.run_day(flat, DAY, held)[0]
    assert x["exit_kind"] == "open_min" and x["exit_ms"] - x["entry_ms"] == 46 * MIN
    tp = _chart_rule(side="long", target={"block": "target", "params": {"kind": "points", "points": 30}})
    x = ir_eval.run_day(up, DAY, tp)[0]
    assert x["exit_kind"] == "target" and float(x["exit"]) == float(x["entry"]) + 30
    assert ir_eval.coverage(held) == [] and ir_eval.coverage(tp) == []


def test_when_to_exit_the_signal_flips_when_the_other_sides_box_turns_true():
    """Up in the morning (a buy at 09:20), down from 11:00: the Sell-if box turns true and the buy is closed."""
    turn = 5 * 375 + 105  # 11:00 on the 14th
    f = _minutes(lambda k: 26000.0 + k if k < turn else 26000.0 + turn - (k - turn))
    colour = lambda c: {"block": "candle_colour", "params": {"tf": "15m", "colour": c}}  # noqa: E731
    rule = _chart_rule(ways=[{"side": "long", "all": [colour("green")]}, {"side": "short", "all": [colour("red")]}])
    keep = ir_eval.run_day(f, DAY, rule)[0]
    assert keep["side"] == "long" and keep["exit_kind"] == "time"
    rule["exit"] = rule["exit"] + [{"block": "signal_flip", "params": {}}]
    x = ir_eval.run_day(f, DAY, rule)[0]
    assert x["exit_kind"] == "flip" and _ms(DAY, 11, 0) < x["exit_ms"] <= _ms(DAY, 11, 20)


def test_library_indicator_checks_macd_supertrend_adx_bands_and_sma():
    """Owner 24 Dec 2026 ("Great" to the picker picture): MACD, Supertrend, ADX, Bollinger bands and SMA checks, each the
    Mark Library calculator on its own timeframe after its warm-up."""
    f = _minutes(lambda k: 26000.0 + 0.0001 * (k + 10000) ** 2, lead_weekdays=25)  # rising faster and faster
    trades = lambda block, **p: len(ir_eval.run_day(f, DAY, _straddle(only_if=[{"block": block, "params": p}])))  # noqa: E731
    assert trades("macd_level", tf="1h", fast=12, slow=26, signal=9, side="above") == 1
    assert trades("macd_level", tf="1h", fast=12, slow=26, signal=9, side="below") == 0
    assert trades("supertrend_side", tf="15m", period=10, mult=3, side="above") == 1
    assert trades("supertrend_side", tf="15m", period=10, mult=3, side="below") == 0
    assert trades("adx_level", tf="1h", period=14, side="above", level=25) == 1
    assert trades("adx_level", tf="1h", period=14, side="below", level=25) == 0
    assert trades("bands_side", tf="15m", period=20, std=2, side="above") == 0  # a steady rise stays inside 2 deviations
    assert trades("bands_side", tf="15m", period=20, std=0.5, side="above") == 1
    assert trades("price_vs_sma", tf="15m", period=50, side="above") == 1
    assert trades("price_vs_sma", tf="15m", period=50, side="below") == 0
    assert ir_eval.warm_days(_straddle(only_if=[{"block": "adx_level", "params": {"tf": "1h", "period": 14, "side": "above", "level": 25}}])) >= 20


def test_library_starts_macd_cross_supertrend_flip_and_a_close_outside_the_bands():
    """Owner 24 Dec 2026 (next plan step 2): MACD crosses its signal, Supertrend flips, a close outside a Bollinger band;
    the side the line moves to is the direction (bands with fade: the other way)."""
    import math
    f = _minutes(lambda k: 26000.0 + 40 * math.sin(k / 30.0), lead_weekdays=25)  # waves: lines cross back and forth
    def first(block, **p):
        ir = {"ir_version": 1, "vocabulary_version": 1, "key": "t", "name": "T", "market": "nifty", "tf": "15m", "tz": "Asia/Kolkata",
              "days": ["mon", "tue", "wed", "thu", "fri"], "max_trades_per_day": 1, "side": "both", "direction_from": "s",
              "setup": [{"id": "s", "block": block, "window": {"from": "09:30", "to": "15:00"}, "params": p}],
              "entry": {"block": "order", "params": {"type": "close"}}, "stop": {"block": "stop", "params": {"at": "points", "points": 20}},
              "target": {"block": "target", "params": {"kind": "r", "r": 1}}}
        assert ir_eval.coverage(ir) == []
        return ir_eval.run_day(f, DAY, ir)
    for block, p in (("macd_cross", {"tf": "15m", "fast": 12, "slow": 26, "signal": 9}), ("supertrend_flip", {"tf": "15m", "period": 10, "mult": 1}),
                     ("bands_break", {"tf": "15m", "period": 20, "std": 1})):
        got = first(block, condition="cross_with_direction", **p)
        assert len(got) == 1, block
        up = first(block, condition="cross_up", **p)
        assert up and all(t["side"] == "long" for t in up), block
        dn = first(block, condition="cross_down", **p)
        assert dn and all(t["side"] == "short" for t in dn), block
    a = first("bands_break", condition="cross_up", tf="15m", period=20, std=1)
    b = first("bands_break", condition="cross_up", tf="15m", period=20, std=1, fade=True)
    assert a and b and a[0]["side"] == "long" and b[0]["side"] == "short"  # fade: the other way


def test_a_library_start_moves_on_after_a_check_says_no_or_a_trade_ends():
    """A library start inside a window looks after the last start a check refused and after the last exit (as the RSI
    step), so a day can have its later starts."""
    import math
    f = _minutes(lambda k: 26000.0 + 40 * math.sin(k / 30.0), lead_weekdays=25)
    ir = {"ir_version": 1, "vocabulary_version": 1, "key": "t", "name": "T", "market": "nifty", "tf": "15m", "tz": "Asia/Kolkata",
          "days": ["mon", "tue", "wed", "thu", "fri"], "max_trades_per_day": 3, "side": "both", "direction_from": "s",
          "setup": [{"id": "s", "block": "supertrend_flip", "window": {"from": "09:30", "to": "15:00"},
                     "params": {"tf": "15m", "period": 10, "mult": 1, "condition": "cross_with_direction"}}],
          "entry": {"block": "order", "params": {"type": "close"}}, "stop": {"block": "stop", "params": {"at": "points", "points": 20}},
          "target": {"block": "target", "params": {"kind": "r", "r": 1}}}
    got = ir_eval.run_day(f, DAY, ir)
    assert len(got) >= 2 and len({t["entry_ms"] for t in got}) == len(got)
    only_buys = {**ir, "ways": [{"side": "long", "all": [{"block": "price_vs_sma", "params": {"tf": "15m", "period": 5, "side": "with_direction"}}]}]}
    assert all(t["side"] == "long" for t in ir_eval.run_day(f, DAY, only_buys))


def test_the_story_draws_the_rules_own_indicators_and_says_their_values():
    """Owner 24 Dec 2026: a trade's story shows why it was taken with the rule's own library numbers: the start step and a
    Which way step say the values, price-axis lines for Supertrend / EMA, one panel per oscillator (MACD), nothing else."""
    import math
    f = _minutes(lambda k: 26000.0 + 40 * math.sin(k / 30.0) + 15 * math.sin(k / 7.0), lead_weekdays=25)
    ir = {"ir_version": 1, "vocabulary_version": 1, "key": "t", "name": "T", "market": "nifty", "tf": "15m", "tz": "Asia/Kolkata",
          "days": ["mon", "tue", "wed", "thu", "fri"], "max_trades_per_day": 3, "side": "both", "direction_from": "s",
          "setup": [{"id": "s", "block": "supertrend_flip", "window": {"from": "09:30", "to": "15:00"},
                     "params": {"tf": "15m", "period": 10, "mult": 1, "condition": "cross_with_direction"}}],
          "ways": [{"side": "any", "all": [{"block": "macd_level", "params": {"tf": "15m", "side": "above"}},
                                            {"block": "price_vs_ema", "params": {"tf": "15m", "period": 9, "side": "with_direction"}}]}],
          "entry": {"block": "order", "params": {"type": "close"}}, "stop": {"block": "stop", "params": {"at": "points", "points": 20}},
          "target": {"block": "target", "params": {"kind": "r", "r": 1}}}
    got = ir_eval.run_day(f, DAY, ir)
    assert got
    st = ir_eval.story(ir, {t: v for t, v in f.items()}, got[-1]["conf_ms"], kind="builder")
    steps = {s["step"]: s["text"] for s in st["steps"]}
    assert "Supertrend" in steps["Supertrend flips"] and "its line at" in steps["Supertrend flips"]
    assert "its signal" in steps["Which way"] and "EMA 9" in steps["Which way"] and steps["Which way"].count("✓") == 2
    assert [s["name"] for s in st["series"]] == ["Supertrend (10, 1)", "EMA 9 (15-minute)"]
    assert all(p[0] % (15 * 60_000) == 0 for s in st["series"] for p in s["points"])
    assert [c["title"] for c in st["charts"]] == ["MACD (12, 26, 9) on 15-minute candles"]


def test_a_story_opens_on_its_own_timeframe_in_the_builders_words_and_the_markets_price_format():
    """T40 check 24 Dec 2026: a 1-hour rule's story is named 1H (the chart's name, so it opens there), step 1 is the
    builder's own sentence with no window when the rule runs all day, prices use the market's display decimals."""
    import math
    f = _minutes(lambda k: 26000.0 + 40 * math.sin(k / 90.0), lead_weekdays=40)
    ir = {"ir_version": 1, "vocabulary_version": 1, "key": "t", "name": "T", "market": "nifty", "tf": "1h", "tz": "Asia/Kolkata",
          "days": ["mon", "tue", "wed", "thu", "fri"], "max_trades_per_day": 2, "side": "both", "direction_from": "s",
          "setup": [{"id": "s", "block": "supertrend_flip", "window": {"from": "00:00", "to": "23:59"},
                     "params": {"tf": "1h", "period": 10, "mult": 1, "condition": "cross_with_direction"}}],
          "entry": {"block": "order", "params": {"type": "close"}}, "stop": {"block": "stop", "params": {"at": "points", "points": 20}},
          "target": {"block": "target", "params": {"kind": "r", "r": 1}}}
    got = [x for d in range(5) for x in ir_eval.run_day(f, DAY + timedelta(days=d), ir)]
    assert got
    st = ir_eval.story(ir, f, got[0]["conf_ms"], kind="builder", words={"s": "Start the trade when Supertrend flips"})
    assert st["tf"] == "1H" and st["tf_ms"] == 3_600_000 and {s["tf"] for s in st["steps"]} == {"1H"}
    one = st["steps"][0]["text"]
    assert st["steps"][0]["rule"] == "Start the trade when Supertrend flips" and one.startswith("Supertrend ") and "London" not in one and "IST" not in one and "00:00" not in one
    from bots.tradegenome_sentinel import markets
    dp = markets.get("nifty").dp
    order = next(s["text"] for s in st["steps"] if s["step"] == "Order placed")
    assert all(len(w.split(".")[1].rstrip(",")) == dp for w in order.replace(",", " ").split() if w.replace(".", "").isdigit())


def test_a_trade_held_over_a_weekend_has_its_candles_to_the_exit_and_names_each_steps_day():
    """T40 check 24 Dec 2026 (gold story 52): a short from Friday with a time exit on Monday stopped on Sunday's
    candles and read "08:30 Result" under "08:59 In the trade". The story reads candles to a little after the real
    exit, weekends included, and a story over several days names each step's day."""
    from bots.tradegenome_sentinel.publiclab import builder
    f = _minutes(lambda k: 26000.0 + 0.01 * k, lead_weekdays=3)
    ir = {"ir_version": 1, "vocabulary_version": 1, "key": "t", "name": "T", "market": "nifty", "tf": "15m", "tz": "Asia/Kolkata",
          "days": ["mon", "tue", "wed", "thu", "fri"], "max_trades_per_day": 1, "side": "long",
          "setup": [{"id": "s", "block": "at_time", "window": {"from": "09:30", "to": "15:00"}, "params": {"tf": "15m", "after_min": 0}}],
          "entry": {"block": "order", "params": {"type": "close"}}, "stop": {"block": "stop", "params": {"at": "points", "points": 5}},
          "target": {"block": "target", "params": {"kind": "r", "r": 1}}}
    x = ir_eval.run_day(f, date(2026, 12, 11), ir)[0]  # Friday in, out on Monday
    assert datetime.fromtimestamp(x["exit_ms"] / 1000, ir_eval.IST).weekday() == 0
    reads = []

    def minutes_of(mk, lo, hi):
        reads.append(hi)
        return {t: v for t, v in f.items() if lo <= t < min(hi, x["conf_ms"] + 2 * 86_400_000)} if len(reads) == 1 else \
            {t: v for t, v in f.items() if lo <= t < hi}  # the first read ends on Sunday, as the T40's did
    res = builder.story(5, x["conf_ms"], now_ms=x["exit_ms"] + 3 * 86_400_000, minutes_of=minutes_of, load=lambda v: {"ir": ir})
    assert res["ok"] and res["bars"][-1][0] >= x["exit_ms"] and len(reads) <= 2
    days = [s["when"] for s in res["story"]["steps"]]
    assert days[0].startswith("Fri 11 Dec") and days[-1].startswith("Mon 14 Dec")
