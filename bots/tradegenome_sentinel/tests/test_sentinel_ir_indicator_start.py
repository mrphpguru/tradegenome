"""The Start step's indicator starts (owner 25 Dec 2026: "Step 1 needs proper testing, all points"): every trade is on the
chart's own candles, counted here a second way from the 1M minutes."""
from __future__ import annotations

import math
from datetime import UTC, datetime, timedelta
from zoneinfo import ZoneInfo

import pytest

from bots.tradegenome_sentinel.strategies import features, ir_eval

MIN, DAY = 60_000, 86_400_000
IST, NY = ZoneInfo("Asia/Kolkata"), ZoneInfo("America/New_York")
OPEN = {"nifty": (9 * 60 + 15, 375), "mcx_crude": (9 * 60, 870)}
WINDOW = {"nifty": ("09:15", "15:30"), "mcx_crude": ("09:00", "23:30"), "xau": ("00:00", "23:59")}
TF = {"5m": 5, "30m": 30, "1h": 60, "4h": 240, "1d": 1440}


def shut(t: int) -> bool:
    x = datetime.fromtimestamp(t / 1000, NY)
    return x.weekday() == 5 or (x.weekday() == 4 and x.hour >= 17) or (x.weekday() == 6 and x.hour < 18) or x.hour == 17


def made(market: str, days: int) -> dict:
    """Waves of several lengths, so every indicator turns often; India's own hours only, gold round the clock (June: no holiday, no clock change)."""
    out, t0 = {}, int(datetime(2026, 6, 1, tzinfo=UTC).timestamp() * 1000)
    for t in range(t0, t0 + days * DAY, MIN):
        if market in OPEN:
            x = datetime.fromtimestamp(t / 1000, IST)
            first, long = OPEN[market]
            if x.weekday() > 4 or not first <= x.hour * 60 + x.minute < first + long:
                continue
        k = (t - t0) / MIN
        p = [4000 + 40 * math.sin((k + i) / 2900) + 14 * math.sin((k + i) / 410) + 4 * math.sin((k + i) / 47) for i in (0, 1)]
        out[t] = (p[0], max(p) + 0.3, min(p) - 0.3, p[1])
    return out


@pytest.fixture(scope="module")
def data():
    return {m: made(m, 45) for m in WINDOW}


@pytest.fixture(scope="module")
def stores(data):
    return {m: features.Store(f) for m, f in data.items()}


def rule(market: str, block: str, tf: str, n: int = 20, **params) -> dict:
    lo, hi = WINDOW[market]
    return {"ir_version": 1, "vocabulary_version": 1, "key": "t", "name": "t", "market": market, "tf": tf,
            "tz": "Europe/London" if market == "xau" else "Asia/Kolkata", "days": ["mon", "tue", "wed", "thu", "fri"], "max_trades_per_day": n,
            "side": "both", "direction_from": "s", "setup": [{"id": "s", "block": block, "window": {"from": lo, "to": hi},
                                                             "params": {"condition": "cross_with_direction", **params, "tf": tf}}],
            "entry": {"block": "order", "params": {"type": "close"}}, "stop": {"block": "stop", "params": {"at": "points", "points": 3, "offset_pts": 0}},
            "target": {"block": "target", "params": {"kind": "r", "r": 1}}, "manage": [], "exit": []}


def closes(f: dict, market: str, tf: int) -> list[tuple[int, float]]:
    """(start, close) of the chart's candles: from the open in India, from 00:00 UTC for gold, 18:00 New York for its day."""
    out: dict[int, float] = {}
    for t in sorted(f):
        if market in OPEN:
            x = datetime.fromtimestamp(t / 1000, IST)
            o = t - (x.hour * 60 + x.minute - OPEN[market][0]) * MIN
            s = o + (t - o) // (tf * MIN) * tf * MIN
        elif tf == 1440:
            x = datetime.fromtimestamp(t / 1000, NY)
            d = x.date() - timedelta(days=0 if x.hour >= 18 else 1)
            s = int(datetime(d.year, d.month, d.day, 18, tzinfo=NY).timestamp() * 1000)
        else:
            s = t // (tf * MIN) * tf * MIN
        if market in OPEN or not (shut(t) if tf == 1440 else shut(s) and shut(s + (tf - 1) * MIN)):  # wholly in the weekend or the daily break
            out[s] = f[t][3]
    return sorted(out.items())


def crosses(f: dict, market: str, tf: int, period: int) -> dict[int, int]:
    """{moment the trade can start: side} of every close through EMA(period), once the EMA has its warm-up."""
    rows, e, prev, out = closes(f, market, tf), None, 0, {}
    first = {}
    for t in f:
        first.setdefault(datetime.fromtimestamp(t / 1000, IST if market in OPEN else UTC).date(), t)
    for i, (s, c) in enumerate(rows):
        if i == period - 1:
            e = sum(x for _, x in rows[:period]) / period
        elif i >= period:
            e += (c - e) * 2 / (period + 1)
        side = 0 if e is None else (c > e) - (c < e)
        if side and prev and side != prev and i >= 5 * period:
            at = s + tf * MIN
            if market in OPEN:
                x = datetime.fromtimestamp(at / 1000, IST)
                if tf >= 240 and not OPEN[market][0] <= x.hour * 60 + x.minute < sum(OPEN[market]) or tf == 1440:
                    at = min((t for d, t in first.items() if d > datetime.fromtimestamp(s / 1000, IST).date()), default=0)
                elif not x.hour * 60 + x.minute < sum(OPEN[market]) or x.hour * 60 + x.minute < OPEN[market][0]:
                    at = 0  # closes with the market: nothing left to trade today
            elif tf == 1440:  # read at the next rule day's 00:00 London
                d = datetime.fromtimestamp(at / 1000, ZoneInfo("Europe/London")).date() + timedelta(days=1)
                while d.weekday() > 4:
                    d += timedelta(days=1)
                at = int(datetime(d.year, d.month, d.day, tzinfo=ZoneInfo("Europe/London")).timestamp() * 1000)
            if at and at in f and (market in OPEN or datetime.fromtimestamp(at / 1000, ZoneInfo("Europe/London")).weekday() < 5):
                out[at] = side
        prev = side or prev
    return out


@pytest.mark.parametrize("market", list(WINDOW))
@pytest.mark.parametrize("tf", list(TF))
def test_an_ema_start_takes_the_charts_own_candles_and_no_start_is_lost(data, stores, market, tf):
    period = 3 if tf == "1d" else 5 if tf == "4h" else 9
    want = crosses(data[market], market, TF[tf], period)
    got = {x["conf_ms"]: x for x in ir_eval.past_ir(rule(market, "ema", tf, period=period), data[market], store=stores[market])["setups"]}
    assert len(want) >= 3 and set(got) <= set(want)
    assert all((x["side"] == "long") == (want[t] == 1) and x["entry_ms"] == t for t, x in got.items())
    busy = [(x["conf_ms"], x["exit_ms"]) for x in got.values()]
    assert not [t for t in want if t not in got and not any(a < t <= b for a, b in busy)]  # a start is only passed over while in a trade


def test_nse_candles_are_counted_from_the_open(data):
    f, d = data["nifty"], int(datetime(2026, 6, 2, tzinfo=IST).timestamp() * 1000)
    clock = lambda tf: [datetime.fromtimestamp(t / 1000, IST).strftime("%H:%M") for t in ir_eval.grid(d, d + 2 * DAY, tf, IST, "nse")
                        if t < d + DAY and ir_eval.candle(f, t, tf, "nse")]
    assert clock(60) == ["09:15", "10:15", "11:15", "12:15", "13:15", "14:15", "15:15"]
    assert clock(240) == ["09:15", "13:15"] and clock(1440) == ["09:15"] and clock(30)[0] == "09:15"
    day = ir_eval.candle(f, d + 555 * MIN, 1440, "nse")
    assert (day[0], day[3]) == (f[d + 555 * MIN][0], f[d + 929 * MIN][3])


def test_a_gold_day_runs_from_18_new_york_and_4h_from_00_utc():
    d = int(datetime(2026, 6, 2, tzinfo=UTC).timestamp() * 1000)
    z = ZoneInfo("Europe/London")
    assert [datetime.fromtimestamp(t / 1000, UTC).hour for t in ir_eval.grid(d, d + DAY, 240, z, "market")] == [0, 4, 8, 12, 16, 20]
    assert [datetime.fromtimestamp(t / 1000, NY).hour for t in ir_eval.grid(d, d + 3 * DAY, 1440, z, "market")] == [18, 18]


@pytest.mark.parametrize("block,params", [("ema", {"period": 9}), ("ema_cross", {"fast": 5, "slow": 9}), ("macd_cross", {"fast": 5, "slow": 9, "signal": 4}),
                                          ("supertrend_flip", {"period": 5, "mult": 1}), ("bands_break", {"period": 9, "std": 1.5}), ("rsi", {"period": 5, "level": 55})])
def test_every_indicator_finds_the_days_later_starts(data, stores, block, params):
    got = ir_eval.past_ir(rule("nifty", block, "5m", **params), data["nifty"], store=stores["nifty"])["setups"]
    per = {}
    for x in got:
        per.setdefault(datetime.fromtimestamp(x["conf_ms"] / 1000, IST).date(), []).append(x)
    assert max(len(v) for v in per.values()) >= 3
    assert all(b["conf_ms"] > a["exit_ms"] for v in per.values() for a, b in zip(v, v[1:]))


def test_a_missing_candle_does_not_repeat_the_one_before(data):
    ir = rule("nifty", "ema", "30m", period=9, n=1)
    x = ir_eval.past_ir(ir, data["nifty"])["setups"][-1]
    ir["setup"][0]["window"]["from"] = datetime.fromtimestamp(x["conf_ms"] / 1000, IST).strftime("%H:%M")  # the next candle on
    f = {t: c for t, c in data["nifty"].items() if not x["conf_ms"] <= t < x["conf_ms"] + 25 * MIN}
    day = datetime.fromtimestamp(x["conf_ms"] / 1000, IST).date()
    assert all(y["conf_ms"] != x["conf_ms"] + 30 * MIN for y in ir_eval.run_day(f, day, ir))


def test_a_start_whose_atr_stop_has_no_history_is_said(data):
    ir = rule("nifty", "ema", "1d", period=3)
    ir["stop"]["params"] = {"at": "atr", "atr_mult": 1, "offset_pts": 0}
    r = ir_eval.past_ir(ir, data["nifty"])
    assert r["setups"] == [] and any(s["mark"] == "atr" and s["tf"] == "1d" for s in r["short_ema"])


def test_after_losses_every_indicator_start_moves_to_the_other_chart():
    for block in ("ema", "rsi", "ema_cross", "macd_cross", "supertrend_flip", "bands_break"):
        assert ir_eval.on_tf(rule("nifty", block, "15m"), "30m")["setup"][0]["params"]["tf"] == "30m"


@pytest.mark.parametrize("market,tf,at", [("nifty", "1h", 225), ("mcx_crude", "4h", 210), ("xau", "1h", 0)])
def test_the_story_draws_the_same_candles(data, stores, market, tf, at):
    ir = rule(market, "ema", tf, period=5)
    x = ir_eval.past_ir(ir, data[market], store=stores[market])["setups"][-1]
    st = ir_eval.story(ir, data[market], x["conf_ms"])
    assert st["grid_ms"] == at * MIN and (x["conf_ms"] - st["grid_ms"]) % (TF[tf] * MIN) == 0 or tf == "4h"
    assert st["tf"] == tf.upper() and ir_eval._tf_name(1440) == "1D"


@pytest.mark.parametrize("market,block,params", [("nifty", "ema", {"period": 5}), ("nifty", "macd_cross", {"fast": 3, "slow": 6, "signal": 3}), ("xau", "ema", {"period": 5})])
@pytest.mark.parametrize("tf", ["4h", "1d"])
def test_a_long_candles_story_draws_its_line_also_from_the_open(data, stores, market, block, params, tf):
    params = {k: 3 if tf == "1d" and k in ("period", "slow") else 2 if tf == "1d" else v for k, v in params.items()}
    ir = rule(market, block, tf, **params)
    for x in ir_eval.past_ir(ir, data[market], store=stores[market])["setups"][-6:]:
        st = ir_eval.story(ir, data[market], x["conf_ms"])
        assert st["series"] if block == "ema" else st["charts"]
