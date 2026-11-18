"""The coach's strategy readers (coach/setups.py; 82 §3): each live strategy's forming / ready / open setup, read with
the strategy's own code and state, so its levels equal what its alerts announced."""
from datetime import UTC, datetime
from decimal import Decimal as D

from bots.tradegenome_sentinel.alerts import ema5, emabuy
from bots.tradegenome_sentinel.coach import setups as cs

T0 = int(datetime(2026, 10, 26, 10, 0, tzinfo=UTC).timestamp() * 1000)


def bars(rows, step):
    return [(T0 + i * step, tuple(D(x) for x in r)) for i, r in enumerate(rows)]


EMA5_S = ema5.settings_of({"stop_mode": "setup", "stop_buffer": "1"})  # both sides, gap > 0, fixed 10-point target
FLAT = [("100", "100.2", "99.8", "100")] * 12
GAP = ("100.6", "101.5", "100.6", "101")  # low above the EMA: arms a sell
RET = ("101", "101", "98.7", "98.8")  # 46 % of its body below the EMA: the return candle
CONF = ("98.8", "98.9", "98.2", "98.3")  # closes 0.50 below it: ready


def test_ema5_forming_says_exactly_what_makes_it_ready():
    m3 = bars(FLAT + [GAP, RET], cs.M3)
    now = m3[-1][0] + cs.M3 + 30_000  # the return candle has closed
    got = cs.ema5_setups({"trades": []}, m3, EMA5_S, "xau", now)
    assert [x.stage for x in got] == ["forming"]
    f = got[0]
    assert f.side == "short" and f.ready_if == "the 16:12 candle closes ≤ 98.45"  # the next candle, as EMA5's own forming message; its `need`
    assert f.stop == "102.5"  # the setup's highest high so far (101.5) + the 1-point buffer
    assert [s["done"] for s in f.steps] == [True, True, False]
    assert cs.ema5_setups({"trades": []}, m3, EMA5_S, "xau", now + 2 * cs.M3) == []  # its confirm time has passed


def test_ema5_ready_and_open_carry_the_levels_its_alert_announced():
    m3 = bars(FLAT + [GAP, RET, CONF], cs.M3)
    ready, _, _ = ema5.scan(m3, ema5.ema(m3), EMA5_S)
    tr = ema5.open_trade(ready[-1], EMA5_S, False)
    now = tr["entry_ms"] + 20_000
    r = cs.ema5_setups({"trades": [tr]}, m3, EMA5_S, "xau", now)
    assert [x.stage for x in r] == ["ready"]
    lv = ema5.levels(tr, ready[-1]["conf_close"])  # what ready_text puts in the Telegram message
    assert (r[0].entry, r[0].stop, r[0].target) == ("98.3", str(lv[0]), str(lv[1])) == ("98.3", "102.5", "88.3")  # fixed 10-point target in these settings
    assert cs.ema5_setups({"trades": [tr]}, m3, EMA5_S, "xau", tr["entry_ms"] + cs.STALE_READY_MS + 1) == []
    opened = tr | {"status": "open", "entry": "98.30", "stop": "102.5", "target": "94.1"}
    o = cs.ema5_setups({"trades": [opened]}, m3, EMA5_S, "xau", now)
    assert (o[0].stage, o[0].entry_kind, o[0].entry, o[0].target) == ("open", "filled", "98.30", "94.1")
    done = tr | {"status": "win"}
    assert cs.ema5_setups({"trades": [done]}, m3, EMA5_S, "xau", now) == []


def test_ema5_sells_only_hides_a_forming_buy():
    flat = [("100", "100.2", "99.8", "100")] * 12
    gap_dn = ("99.4", "99.4", "98.5", "99")  # high below the EMA: arms a buy
    ret_up = ("99", "101.3", "99", "101.2")
    m3 = bars(flat + [gap_dn, ret_up], cs.M3)
    now = m3[-1][0] + cs.M3 + 1000
    assert [x.side for x in cs.ema5_setups({"trades": []}, m3, EMA5_S, "xau", now)] == ["long"]
    sells = EMA5_S | {"buys": False}
    assert cs.ema5_setups({"trades": []}, m3, sells, "xau", now) == []


def test_emabuy_forming_and_open_with_its_trail():
    s = emabuy.settings_of(None)
    rows = [("100", "100.3", "99.7", "100")] * 40 + [("98.6", "98.6", "97.8", "98"), ("98.5", "101.6", "98.4", "101.5")]
    b = bars(rows, cs.M15)
    now = b[-1][0] + cs.M15 + 1000
    f = cs.emabuy_setups({"trades": []}, b, s, "xau", now)
    assert [x.stage for x in f] == ["forming"] and f[0].side == "long" and "closes ≥ 101.85" in f[0].ready_if
    tr = {"key": "long|1", "side": "long", "ret_ms": T0, "conf_ms": T0 + cs.M15, "entry_ms": T0 + 2 * cs.M15, "status": "open",
          "entry": "101.9", "stop": "97.8", "target": "106", "trail_stop": "101.9", "armed_ms": T0 + 5 * cs.M15, "overlap": False}
    o = cs.emabuy_setups({"trades": [tr]}, b, s, "xau", now)
    assert [(x.stage, x.stop, x.target, x.plan["kind"]) for x in o if x.stage == "open"] == [("open", "101.9", None, "trail")]
    assert "trailing" in [x for x in o if x.stage == "open"][0].note


def test_trend200_and_ngfvg_read_their_own_state_rows():
    t = cs.trend200_setups({"trades": [{"key": "f1|long|1", "side": "long", "status": "open", "entry_ms": T0, "conf_ms": T0 - cs.M15,
                                          "entry": 3870.1, "stop": 3860.0, "trail_stop": 3872.0, "level": 3868.2, "strength": 1.4, "best_r": 1.6},
                                         {"key": "x", "side": "long", "status": "win", "entry_ms": T0, "conf_ms": T0}]}, "xau", T0)
    assert [(x.stage, x.entry, x.stop, x.target) for x in t] == [("open", "3870.1", "3872.0", None)]
    day = T0
    rows = [{"key": "a", "s": -1, "at": day, "stage": "setup", "ready": day + 60_000, "entry": 3.071, "stop": 3.09, "target": 3.052,
             "low": 3.068, "high": 3.074, "gap": 6, "broke": 3.06, "open_ms": day, "close_ms": day + 5 * 3_600_000, "all_day": True},
            {"key": "b", "s": 1, "at": day, "stage": "waiting", "close_ms": day + 3_600_000, "broke": 3.1},
            {"key": "c", "s": 1, "at": day, "stage": "setup", "close_ms": day - 1, "entry": 3.0},  # its window has closed
            {"key": "d", "s": 1, "at": day, "stage": "closed"}]
    n = cs.ngfvg_setups({"last": rows}, "natgas", day + 120_000)
    assert [(x.key, x.stage, x.side, x.entry_kind) for x in n] == [("a", "ready", "short", "limit"), ("b", "forming", "long", "limit")]
    assert (n[0].entry, n[0].stop, n[0].target) == ("3.071", "3.09", "3.052") and "cancel at" in n[0].note


def test_current_orders_open_then_ready_then_forming():
    m3 = bars(FLAT + [GAP, RET], cs.M3)
    now = m3[-1][0] + cs.M3 + 30_000
    states = {"ema5": {"trades": []},
              "trend200": {"trades": [{"key": "k", "side": "short", "status": "open", "entry_ms": T0, "conf_ms": T0, "entry": 1, "stop": 2}]}}
    got = cs.current(states, "xau", now, m3=m3, settings={"ema5": EMA5_S})
    assert [(x.engine, x.stage) for x in got] == [("trend200", "open"), ("ema5", "forming")]
    assert got[0].to_json()["name"] == "EMA200 trendline F1"
