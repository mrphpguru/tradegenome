"""Mark Library EMA (config/marks.json › ema, marks/indicators.py; owner 23 Dec 2026: "Everything must be in library for
all and everywhere"): one calculator for the chart's Fixed timeframe EMA, the builder, backtests and paper."""
import math
from datetime import datetime, timezone
from zoneinfo import ZoneInfo

from bots.tradegenome_sentinel.marks import indicators
from bots.tradegenome_sentinel.strategies import features, ir_eval
from bots.tradegenome_sentinel.viewer import fixed_ema

MIN = 60_000


def _old_fixed(rows, n, src):  # fema-0.1 as it stood before the library: the chart line must not move
    vals = [fixed_ema.SOURCES[src](o, h, l, c) for _t, _ct, o, h, l, c in rows]
    if len(vals) < n:
        return []
    a, v = 2 / (n + 1), sum(vals[:n]) / n
    out = [(rows[n - 1][1], v)]
    for i in range(n, len(vals)):
        v = a * vals[i] + (1 - a) * v
        out.append((rows[i][1], v))
    return out


def _price(k: int) -> float:
    return 4300 + 30 * math.sin(k / 400) + 4 * math.sin(k / 37) + (k % 7) * 0.3


def test_the_chart_line_is_unchanged_by_the_move_into_the_library():
    rows = [(t * 60, t * 60 + 60, _price(t), _price(t) + 1, _price(t) - 1, _price(t + 1)) for t in range(3000)]
    for n, src in ((2, "close"), (20, "hl2"), (200, "ohlc4")):
        assert fixed_ema.ema(rows, n, src) == _old_fixed(rows, n, src)
    assert fixed_ema.merge(rows, 900) == indicators.buckets(rows, 900)


def test_settings_come_from_the_catalog():
    st = indicators.ema_settings()
    assert (fixed_ema.MIN_LEN, fixed_ema.MAX_LEN) == (st["period_min"], st["period_max"])
    assert indicators.ema_warm(200) == st["warmup_periods"] * 200
    # a 15-minute EMA 200 on the shortest trading day (NSE 375 min) reads back enough calendar days for its warm-up
    days = indicators.ema_lookback_days(15, 200)
    assert days * 5 / 7 * (st["trading_minutes_per_day"]["india"] // 15) >= indicators.ema_warm(200)
    assert indicators.ema_lookback_days(15, 200, "crypto") < days  # crypto trades ~23 h a day: fewer days to read
    assert indicators.ema_lookback_days(1, 2, "crypto") == st["min_lookback_days"] <= indicators.ema_lookback_days(1, 2)
    assert indicators.ema_lookback_days(1440, 1000) == st["max_lookback_days"]


def _crypto_minutes(days: int) -> dict:
    t0 = int(datetime(2026, 11, 2, tzinfo=timezone.utc).timestamp() * 1000)
    return {t0 + k * MIN: (_price(k), _price(k) + 1, _price(k) - 1, _price(k + 1)) for k in range(days * 1440)}


def test_the_builder_draws_the_same_line_as_the_chart_once_warm():
    """15M EMA 200 (the owner's fixed EMA): 5 days of history was never enough before (it needs 1,000 candles). The
    builder reads the chart's candle mode (T40 23 Dec 2026: gold 15M EMA 200 was 1.78 points off the chart because the
    builder also counted weekend and daily-break candles): market hours, or market + weekend for a Sat / Sun rule."""
    from bots.tradegenome_sentinel.data import sessions
    from bots.tradegenome_sentinel.data.bars import Timeframe
    from bots.tradegenome_sentinel.live import source
    f = _crypto_minutes(40)  # CoinDCX trades through weekends and the daily break
    tz = ZoneInfo("UTC")
    until = max(f) + MIN
    chart_keep = {"market": lambda o: sessions.bar_closed(o, Timeframe.M15) is None,  # the viewer's own tests
                  "weekend": lambda o: source.weekend_shown(o, Timeframe.M15), "all": lambda o: True}
    for hours, days in (("market", ["mon", "fri"]), ("weekend", ["mon", "sat"]), ("all", None)):
        if days is not None:
            assert indicators.ema_hours(days) == hours
        st = features.Store(f)
        prev, ir_eval._STORE = ir_eval._STORE, st
        try:
            rows = ir_eval.ema_rows(st.f, until - 2 * 86_400_000, until, 15, 200, tz, hours)
        finally:
            ir_eval._STORE = prev
        full = [(t // 1000, t // 1000 + 900, *c) for t in ir_eval.grid(min(f), until, 15, tz) if (c := ir_eval.candle(f, t, 15))
                and chart_keep[hours](datetime.fromtimestamp(t / 1000, timezone.utc))]
        chart = dict(indicators.ema_points(full, 200))
        warm = [(t, e) for t, _, e in rows if e is not None]
        assert len(warm) == len(rows) > 50
        for t, e in warm:
            assert abs(e - chart[t // 1000 + 900]) / e < 1e-6, hours  # same line as the chart's Fixed timeframe EMA


def test_too_little_history_gives_no_value_and_is_recorded():
    f = _crypto_minutes(8)  # 768 15M candles: an EMA 200 needs 1,000
    ir = {"ir_version": 1, "vocabulary_version": 1, "key": "e", "name": "E", "market": "xau", "tf": "15m", "tz": "UTC",
          "days": ["mon", "tue", "wed", "thu", "fri"], "max_trades_per_day": 1, "side": "both", "direction_from": "s",
          "setup": [{"id": "s", "block": "ema", "params": {"tf": "15m", "period": 200, "condition": "cross_with_direction"}}],
          "entry": {"block": "order", "params": {"type": "close"}}, "stop": {"block": "stop", "params": {"at": "signal_candle"}},
          "target": {"block": "target", "params": {"kind": "r", "r": 2}}}
    st = features.Store(f)
    assert ir_eval.past_ir(ir, f, store=st)["setups"] == []
    assert len(st.short_ema[(15, 200)]) >= 6  # every weekday of the 8
    ok = features.Store(f)
    ir["setup"][0]["params"]["period"] = 20
    ir_eval.past_ir(ir, f, store=ok)
    assert len(ok.short_ema.get((15, 20), ())) <= 2  # 100 candles = the first day and a bit


def test_engine_diff_lists_what_moves(tmp_path):
    """The old-vs-new check the owner sees before a rule-engine change goes live (strategies/engine_diff.py)."""
    import json as _j
    from bots.tradegenome_sentinel.strategies import engine_diff
    f = _crypto_minutes(20)
    base = {"ir_version": 1, "vocabulary_version": 1, "market": "xau", "tf": "15m", "tz": "UTC",
            "days": ["mon", "tue", "wed", "thu", "fri"], "max_trades_per_day": 1, "side": "both", "direction_from": "s",
            "entry": {"block": "order", "params": {"type": "close"}}, "stop": {"block": "stop", "params": {"at": "signal_candle"}},
            "target": {"block": "target", "params": {"kind": "r", "r": 2}}}
    for vid, period in ((1, 200), (2, 20)):
        ir = {**base, "key": f"k{vid}", "name": f"EMA {period}",
              "setup": [{"id": "s", "block": "ema", "params": {"tf": "15m", "period": period, "condition": "cross_with_direction"}}]}
        (tmp_path / f"k{vid}.v{vid}.json").write_text(_j.dumps({"version_id": vid, "ir": ir}))
    rows = engine_diff.compare("HEAD", minutes_of=lambda mk, lo, hi: f, folder=tmp_path, now_ms=max(f))
    assert [r["key"] for r in rows] == ["k1", "k2"] and all(r["errors"] == [] for r in rows)
    assert rows[0]["emas"] == [(15, 200)]


def _rule(setup, ways=None):
    r = {"ir_version": 1, "vocabulary_version": 1, "key": "x", "name": "X", "market": "xau", "tf": "15m", "tz": "UTC",
         "days": ["mon", "tue", "wed", "thu", "fri", "sat", "sun"], "max_trades_per_day": 3, "side": "both", "direction_from": "s",
         "setup": setup, "entry": {"block": "order", "params": {"type": "close"}},
         "stop": {"block": "stop", "params": {"at": "atr", "atr_mult": 1.5}}, "target": {"block": "target", "params": {"kind": "r", "r": 2}}}
    if ways:
        r["ways"] = ways
    return r


def test_ema_crosses_ema_starts_both_ways_and_an_only_if_box_gates_it():
    """Owner 23 Dec 2026 (several EMAs): "EMA 9 crosses EMA 21" as a start; an Only-if box ('any') must hold too."""
    f = _crypto_minutes(20)
    cross = [{"id": "s", "block": "ema_cross", "window": {"from": "00:00", "to": "23:59"},
              "params": {"tf": "15m", "fast": 9, "condition": "cross_with_direction", "slow": 21}}]
    ir = _rule(cross)
    assert ir_eval.coverage(ir) == []
    rows = ir_eval.past_ir(ir, f)["setups"]
    assert {x["side"] for x in rows} == {"long", "short"}
    up = _rule([{**cross[0], "params": {**cross[0]["params"], "condition": "cross_up"}}])
    assert {x["side"] for x in ir_eval.past_ir(up, f)["setups"]} == {"long"}
    gate = lambda side: _rule(cross, [{"side": "any", "all": [{"block": "price_vs_ema", "params": {"tf": "1h", "side": side, "period": 20}}]}])  # noqa: E731
    above, below = ir_eval.past_ir(gate("above"), f)["setups"], ir_eval.past_ir(gate("below"), f)["setups"]
    assert above and below and len(above) < len(rows) and len(below) < len(rows)
    assert not {x["conf_ms"] for x in above} & {x["conf_ms"] for x in below}
    zone = _rule(cross, [{"side": "any", "all": [{"block": "price_between_emas", "params": {"tf": "15m", "fast": 50, "slow": 200}}]}])
    assert len(ir_eval.past_ir(zone, f)["setups"]) < len(rows)
    assert (15, 9) in ir_eval.ema_uses(ir) and (15, 200) in ir_eval.ema_uses(zone)


def test_hours_compare_explains_each_moved_trade(tmp_path):
    import json as _j
    from bots.tradegenome_sentinel.strategies import engine_diff
    f = _crypto_minutes(40)
    cross = [{"id": "s", "block": "ema_cross", "window": {"from": "00:00", "to": "23:59"},
              "params": {"tf": "15m", "fast": 9, "condition": "cross_with_direction", "slow": 21}}]
    ir = _rule(cross, [{"side": "any", "all": [{"block": "price_vs_ema", "params": {"tf": "15m", "side": "above", "period": 200}}]}])
    ir["days"] = ["mon", "tue", "wed", "thu", "fri"]
    (tmp_path / "x.v41.json").write_text(_j.dumps({"version_id": 41, "ir": ir}))
    r = engine_diff.hours_compare(41, minutes_of=lambda mk, lo, hi: f, folder=tmp_path, now_ms=max(f))
    assert r["mode"] == "market" and r["base"] == "all"
    assert r["same_signal"] + len(r["only_base"]) == r["base_trades"] and r["same_signal"] + len(r["only_mode"]) == r["mode_trades"]
    assert all(x["why"] for x in r["only_base"] + r["only_mode"])


def test_short_history_says_when_the_short_days_are_only_the_warm_up_at_the_start():
    f = _crypto_minutes(8)
    ir = {"ir_version": 1, "vocabulary_version": 1, "key": "e", "name": "E", "market": "xau", "tf": "15m", "tz": "UTC",
          "days": ["mon", "tue", "wed", "thu", "fri"], "max_trades_per_day": 1, "side": "both", "direction_from": "s",
          "setup": [{"id": "s", "block": "ema", "params": {"tf": "15m", "period": 20, "condition": "cross_with_direction"}}],
          "entry": {"block": "order", "params": {"type": "close"}}, "stop": {"block": "stop", "params": {"at": "signal_candle"}},
          "target": {"block": "target", "params": {"kind": "r", "r": 2}}}
    out = ir_eval.past_ir(ir, f)["short_ema"]
    assert len(out) == 1 and out[0]["from_start"] and out[0]["first"] <= out[0]["last"] and out[0]["days"] >= 1
    st = features.Store(f)
    st.short_ema[(15, 20)] = {"2026-01-09", "2026-03-02"}
    st.first_day = "2026-01-09"
    assert not ir_eval.short_history(st)[0]["from_start"]  # a short day in the middle is not the warm-up


def test_bench_test_period_starts_on_the_markets_first_day_of_data():
    from bots.tradegenome_sentinel.strategies import bench, tracker
    f = _crypto_minutes(8)
    first = min(f)
    w = bench.windows(now_ms=max(f) + 3 * 86_400_000)
    assert w["start"] < first  # DATA_FROM is before this market's data
    assert tracker.ist_midnight_ms(bench._day_of(first)) <= first < tracker.ist_midnight_ms(bench._day_of(first)) + 86_400_000


def test_funnel_names_the_line_that_was_never_true():
    f = _crypto_minutes(20)
    start = [{"id": "s", "block": "ema_cross", "window": {"from": "00:00", "to": "23:59"},
              "params": {"tf": "15m", "fast": 9, "condition": "cross_with_direction", "slow": 21}}]
    box = {"side": "any", "all": [{"block": "rsi_level", "params": {"tf": "15m", "period": 14, "side": "above", "level": 52}},
                                  {"block": "rsi_level", "params": {"tf": "15m", "period": 14, "side": "below", "level": 32}}]}
    ir = _rule(start, [box])
    ir["days"] = ["mon", "tue", "wed", "thu", "fri"]
    out = ir_eval.past_ir(ir, f)
    fu = out["funnel"]
    assert out["setups"] == [] and fu["trades"] == 0 and fu["passed"] == 0
    assert fu["days"] > 0 and fu["starts"] > 0
    assert set(fu["lines"]) == {"0.0", "0.1"} and min(fu["lines"].values()) >= 0
    assert fu["lines"]["0.0"] + fu["lines"]["0.1"] <= fu["starts"] * 2


def test_a_rule_tested_on_another_market_reads_that_markets_own_settings():
    ir = _rule([{"id": "s", "block": "ema", "params": {"tf": "15m", "period": 20, "condition": "cross_with_direction"}}])
    assert ir_eval.on_market(ir, None) is ir and ir_eval.on_market(ir, "xau") is ir
    assert ir_eval.market_of(ir_eval.on_market(ir, "natgas")) == "natgas" and ir_eval.on_market(ir, "natgas")["market"] == "ng"
    assert ir_eval.market_of(ir_eval.on_market(ir, "btc")) == "btc" and ir["market"] == "xau"


def test_rsi_is_the_library_rsi_end_to_end_warm_up_and_candles_like_the_ema():
    from zoneinfo import ZoneInfo
    from bots.tradegenome_sentinel.alerts import rsi5232
    f = _crypto_minutes(20)
    tz = ZoneInfo("UTC")
    until = max(f) + 60_000
    rows = ir_eval.rsi_rows(f, min(f), until, 15, 14, tz, "market")
    warm = indicators.warm("rsi", 14)
    assert warm == 140 and all(r is None for _, _, r in rows[:warm - 1]) and rows[warm - 1][2] is not None
    assert all(indicators.candle_kept(t, 15, "market") for t, _, _ in rows)  # the chart's candles, as the EMA
    every = ir_eval.rsi_rows(f, min(f), until, 15, 14, tz, "all")
    assert len(every) > len(rows)  # weekend / daily-break candles are left out in market hours
    assert rsi5232.rsi([1.0, 2.0, 1.5, 3.0]) == indicators.rsi([1.0, 2.0, 1.5, 3.0])  # RSI 52/32 = the same calculator
    rule = _rule([{"id": "s", "block": "rsi", "params": {"tf": "1h", "period": 14, "condition": "cross_with_direction", "level": 52}}])
    assert ir_eval.warm_days(rule) >= indicators.ema_lookback_days(60, 14, "crypto", mark="rsi")
