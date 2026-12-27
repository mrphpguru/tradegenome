"""Stories for tests/e2e/play_story.mjs, made by Sentinel's own story job on a made-up NIFTY day (option prices from
Black-76, so nothing licensed): a straddle with a stop, a re-entry and closing time, six legs, thin prices, and a rule
without option legs. Prints {name: {conf_ms, result}}."""
import json
import math
import sys
from datetime import date, datetime, timedelta
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT))
from bots.tradegenome_sentinel.options import history, position, pricing  # noqa: E402
from bots.tradegenome_sentinel.publiclab import builder  # noqa: E402
from bots.tradegenome_sentinel.strategies import bench  # noqa: E402

MIN, DAY = 60_000, date(2026, 12, 14)
OPEN = int(datetime(2026, 12, 14, 9, 15, tzinfo=history.IST).timestamp() * 1000)


def close(k: float) -> float:  # down 90 points by 10:40, back by 12:30, then quiet
    dip = -90 * math.sin(math.pi * min(k, 200) / 200) ** 2
    return 26010 + dip + 4 * math.sin(k * 1.3) + 3 * math.sin(k * 0.37)


MINUTES = {OPEN + k * MIN: (close(k - 1), max(close(k - 1), close(k)) + 1.5, min(close(k - 1), close(k)) - 1.5, close(k)) for k in range(375)}


class Chain:
    class conn:
        @staticmethod
        def close():
            """nothing to close"""

    def __init__(self, step=1, late=0):
        self.step, self.late = step, late * 1000  # late: seconds into the minute a price is stored, as our recorder does

    def expiries(self, day):
        return [DAY + timedelta(1 + 7 * i) for i in range(5)]

    def latest_ms(self, before):
        return before - before % MIN

    def times(self, expiry, lo, hi):
        return [t + self.late for t in MINUTES if lo <= t + self.late <= hi and (t - OPEN) // MIN % self.step == 0]

    def snapshot(self, at, expiry):
        t = at - self.late - (at - self.late - OPEN) % (self.step * MIN)
        if t not in MINUTES:
            return None
        s, yrs = MINUTES[t][3], max(history.expiry_ms(expiry) - t, MIN) / (365 * 86_400_000)
        chain = {float(k): {kind: {"ltp": v, "bid": max(0.05, v - 0.25), "ask": v + 0.25} for kind in ("CE", "PE") for v in [pricing.b76(s, k, yrs, 0.13, kind == "CE")]}
                 for k in range(25000, 27050, 50)}
        return history.Snap(ms=t + self.late, chain=chain, future=s, source="stand-in")


HELD_TO = date(2026, 12, 29)  # a trade held over weeks (27 Dec 2026): the month's expiry, left one trading day before it
HELD = {OPEN + d * 86_400_000 + k * MIN: tuple(v + 6 * d for v in MINUTES[OPEN + k * MIN]) for d in range(16) if (DAY + timedelta(d)).weekday() < 5 for k in range(375)}


class Held(Chain):
    def expiries(self, day):
        return [e for e in (HELD_TO, date(2027, 1, 26)) if e >= day]

    def times(self, expiry, lo, hi):
        return [t for t in HELD if lo <= t <= hi]

    def snapshot(self, at, expiry):
        t = at - at % MIN
        if t not in HELD:
            return None
        s, yrs = HELD[t][3], max(history.expiry_ms(expiry) - t, MIN) / (365 * 86_400_000)
        chain = {float(k): {kind: {"ltp": v, "bid": max(0.05, v - 0.25), "ask": v + 0.25} for kind in ("CE", "PE") for v in [pricing.b76(s, k, yrs, 0.13, kind == "CE")]}
                 for k in range(25000, 27050, 250)}
        return history.Snap(ms=t, chain=chain, future=s, source="stand-in")


def leg(kind, side, n, rule=None):
    return {"kind": kind, "lots": 1, "side": side, "expiry": {"n": 0, "rule": "week"}, "strike": {"n": n, "rule": "atm"}, **({"exit": rule} if rule else {})}


BASE = {"tf": "15m", "tz": "Asia/Kolkata", "key": "stand-in", "days": ["mon", "tue", "wed", "thu", "fri"], "exit": [{"block": "time_exit", "params": {"at": "14:15"}}], "name": "NIFTY straddle",
        "side": "both", "stop": {"block": "stop", "params": {"at": "none", "offset_pts": 0}}, "entry": {"block": "order", "params": {"type": "close"}}, "manage": [], "market": "nifty",
        "setup": [{"id": "t", "block": "at_time", "params": {"tf": "15m", "after_min": 0}, "window": {"to": "23:59", "from": "09:40"}}],
        "target": {"block": "target", "params": {"kind": "none"}}, "ir_version": 2, "direction_from": None, "max_trades_per_day": 1, "vocabulary_version": 1}
STOP = {"stop": {"unit": "pct", "value": 20}, "then": "to_cost", "again": {"how": "first_price", "times": 1, "until": "14:00"}}
MONEY = [{"kind": "profit_inr", "value": 3000}, {"kind": "loss_inr", "value": 4000}, {"keep": 500, "kind": "lock_inr", "value": 1500}]
TWO = [leg("CE", "sell", 0, STOP), leg("PE", "sell", 0, STOP)]
SIX = [leg("CE", "sell", 2, {"stop": {"unit": "pct", "value": 40}, "then": "stay"}), leg("PE", "sell", -2, {"stop": {"unit": "pct", "value": 40}, "then": "stay"}), leg("CE", "buy", 6), leg("PE", "buy", -6),
       leg("CE", "sell", 4, {"target": {"unit": "pct", "value": 40}, "then": "stay"}), leg("PE", "sell", -4)]


def make(ir, step=1, late=0, chain=None, mins=MINUTES, days=1):
    position.chain_for = lambda _ir: chain or Chain(step, late)
    bench.front_future = lambda _mk: None
    conf = OPEN + 25 * MIN
    r = builder.story(1, conf, "nifty", now_ms=OPEN + days * 86_400_000, minutes_of=lambda _m, lo, hi: {k: v for k, v in mins.items() if lo <= k <= hi}, load=lambda _v: {"ir": ir})
    assert r["ok"], r
    return {"conf_ms": conf, "result": r}


def legs(xs):
    return {**BASE, "position": {"legs": xs, "exits": MONEY, "template": "custom", "instrument": "options", "underlying": "nifty"}}


plain = {**BASE, "ir_version": 1, "side": "long", "name": "NIFTY buy at 09:40", "stop": {"block": "stop", "params": {"at": "points", "points": 120, "offset_pts": 0}}, "direction_from": "none"}
MONTH = [{**leg(k, "sell", 0), "strike": {"rule": "premium", "inr": 100}, "expiry": {"rule": "month", "n": 0}} for k in ("CE", "PE")]


def held():
    ir = legs(MONTH)
    return make({**ir, "exit": [], "position": {**ir["position"], "exits": [{"kind": "before_expiry_days", "value": 1}]}}, chain=Held(), mins=HELD, days=17)


if __name__ == "__main__":
    print(json.dumps({"two": make(legs(TWO)), "six": make(legs(SIX)), "thin": make(legs(TWO), 5, 18), "plain": make(plain), "held": held(),
                      "gone": {"conf_ms": OPEN, "result": {"ok": False, "why": "No trade of this rule has its signal candle there."}}}))
