"""Step 3 plan (owner 21 Dec 2026): "When should the trade start?" = a start, "only if" checks, guard rails.
The RSI step and the only-if checks of strategies/ir_eval.py, on made-up NSE minutes."""
import json
from datetime import date, datetime
from pathlib import Path
from zoneinfo import ZoneInfo

from bots.tradegenome_sentinel.strategies import ir_eval

MIN = 60_000
Z = ZoneInfo("Asia/Kolkata")
REPO = Path(__file__).resolve().parents[3]
DAY = date(2026, 12, 14)  # a Monday


def _ms(d: date, h: int, m: int) -> int:
    return int(datetime(d.year, d.month, d.day, h, m, tzinfo=Z).timestamp() * 1000)


def _minutes(price) -> dict:
    """NSE hours 09:15-15:30 of 7 Dec .. 14 Dec 2026 (weekdays); price(k) = the close of the k-th minute overall."""
    f, k = {}, 0
    for n in range(7, 15):
        d = date(2026, 12, n)
        if d.weekday() >= 5:
            continue
        t = _ms(d, 9, 15)
        for _ in range(375):
            c = price(k)
            f[t] = (c, c + 1, c - 1, c)
            t, k = t + MIN, k + 1
    return f


def _straddle(**extra) -> dict:
    ir = json.loads((REPO / "contracts" / "samples" / "strategy_ir_v2_straddle_920.json").read_text(encoding="utf-8"))
    return {**ir, **extra}


def test_the_vocabulary_has_the_rsi_step_and_every_only_if_check_the_evaluator_runs():
    v = json.loads((REPO / "contracts" / "strategy_vocabulary.json").read_text(encoding="utf-8"))["blocks"]
    assert v["rsi"]["role"] == "setup" and "rsi" in ir_eval.SETUP
    assert {k for k, b in v.items() if b["role"] == "only_if"} == set(ir_eval.ONLY_IF)


def test_a_price_and_ema_check_lets_the_09_20_start_through_only_on_the_right_side():
    f = _minutes(lambda k: 26000.0 + k)  # rising all week: every close above its EMA
    up = _straddle(only_if=[{"block": "price_vs_ema", "params": {"tf": "15m", "side": "above", "period": 20}}])
    down = _straddle(only_if=[{"block": "price_vs_ema", "params": {"tf": "15m", "side": "below", "period": 20}}])
    assert len(ir_eval.run_day(f, DAY, up)) == 1
    assert ir_eval.run_day(f, DAY, down) == []  # at a time fires once: no later start, no trade, no endless wait


def test_rsi_level_and_fast_slow_ema_checks_read_their_own_timeframe():
    f = _minutes(lambda k: 26000.0 + k)
    rsi_ok = _straddle(only_if=[{"block": "rsi_level", "params": {"tf": "1h", "period": 14, "side": "above", "level": 45}}])
    rsi_no = _straddle(only_if=[{"block": "rsi_level", "params": {"tf": "1h", "period": 14, "side": "below", "level": 45}}])
    pair = _straddle(only_if=[{"block": "ema_pair", "params": {"tf": "15m", "fast": 9, "side": "above", "slow": 21}}])
    assert len(ir_eval.run_day(f, DAY, rsi_ok)) == 1 and ir_eval.run_day(f, DAY, rsi_no) == []
    assert len(ir_eval.run_day(f, DAY, pair)) == 1


def test_the_expiry_day_check_needs_the_chains_expiry_list():
    ir = _straddle(only_if=[{"block": "expiry_day", "params": {"when": "day_before", "expiry": "week"}}])
    assert any("expiry_day" in x for x in ir_eval.coverage(ir, positions=False))
    assert ir_eval.coverage(ir, positions=True) == []
    f = _minutes(lambda k: 26000.0)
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
    f = _minutes(lambda k: 26000.0 - k if k < turn else 26000.0 - turn + 2 * (k - turn))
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
    f = _minutes(lambda k: 26000.0 - k if k < turn else 26000.0 - turn + 2 * (k - turn))
    above = {"id": "r", "block": "rsi", "window": {"from": "09:30", "to": "15:00"},
             "params": {"tf": "15m", "period": 14, "condition": "above", "level": 50}}
    first = ir_eval.run_day(f, DAY, _straddle(setup=[above]))[0]["conf_ms"]
    late = ir_eval.run_day(f, DAY, _straddle(setup=[above], only_if=[
        {"block": "price_vs_ema", "params": {"tf": "15m", "side": "above", "period": 50}}]))
    assert len(late) == 1 and late[0]["conf_ms"] > first
