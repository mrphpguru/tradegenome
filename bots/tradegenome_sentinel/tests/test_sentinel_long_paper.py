"""Paper trades of any length (owner 28 Dec 2026: "A trade can run intraday, some day, weekly, monthly … true in all market"): the
runner sees three days of minutes at a time and is restarted between looks, the backtest sees everything at once. Both must give
the same trades: same start, strikes, exit and money."""
from __future__ import annotations

import json
import random
from datetime import date, datetime, timedelta, timezone
from zoneinfo import ZoneInfo

import pytest

from bots.tradegenome_sentinel.alerts import irpaper
from bots.tradegenome_sentinel.auto import legs_feed
from bots.tradegenome_sentinel.options import catalog, expiries, history, position, pricing
from bots.tradegenome_sentinel.strategies import bench, ir_eval

MIN, DAY = 60_000, 86_400_000
IST = ZoneInfo("Asia/Kolkata")
HOURS = {"btc": (0, 1440), "nifty": (555, 930), "mcx_natgas": (540, 1410)}  # minutes of the IST day
DAYS = ["mon", "tue", "wed", "thu", "fri"]
SHORT, LONG = [60, 1440, 2 * 1440], [7 * 1440, 30 * 1440]


def at(month, day, h=0, m=0, y=2026) -> int:
    return int(datetime(y, month, day, h, m, tzinfo=IST).timestamp() * 1000)


def walk(market: str, days: int, start=date(2026, 9, 1), seed=5, closed=(), jump=None) -> dict:
    """A quiet random walk on the market's own hours. jump: (day, points) = the chart moves to its next future that midnight."""
    rnd, px, out, (a, b) = random.Random(seed), {"btc": 90_000.0, "nifty": 26_000.0, "mcx_natgas": 300.0}[market], {}, HOURS[market]
    for i in range(days):
        d = start + timedelta(days=i)
        if jump and d == jump[0]:
            px += jump[1]
        if market != "btc" and (d.weekday() > 4 or d in closed):
            continue
        t0 = at(d.month, d.day, y=d.year)
        for k in range(a, b):
            o, px = px, px * (1 + rnd.gauss(0, 0.0004))
            out[t0 + k * MIN] = (o, max(o, px), min(o, px), px)
    return out


class Chain:
    """The stored chain of a market on its own minutes: a price every five minutes, monthly and (NIFTY) weekly expiries."""

    def __init__(self, minutes: dict, market: str, iv=0.14):
        self.m, self.market, self.iv, self.gap, self.asked = minutes, market, iv, set(), 0
        self.ts = [t for t in sorted(minutes) if t % (5 * MIN) == 0]
        days = sorted({history.ist_day(t) for t in minutes})
        last = [max(d for d in days if (d.year, d.month) == k) for k in sorted({(d.year, d.month) for d in days})]
        self.exp = sorted({*last, *(d for d in days if d.weekday() == 1 and market == "nifty")})
        self.seen = max(self.ts)

    def refresh(self):
        pass

    def latest_ms(self, before):
        return max((t for t in self.ts if t <= min(before, self.seen) and t not in self.gap), default=None)

    def expiries(self, day):
        return [e for e in self.exp if e >= day]

    def times(self, expiry, lo, hi):
        self.asked += 1
        return [t for t in self.ts if lo <= t <= min(hi, self.seen) and t not in self.gap]

    def snapshot(self, ms, expiry):
        t = ms - ms % (5 * MIN)
        if t not in self.m or t in self.gap or t > self.seen:
            return None
        s, step = self.m[t][0], 50 if self.market == "nifty" else 5
        yrs = max(history.expiry_ms(expiry, "nse" if self.market == "nifty" else "mcx") - t, MIN) / (365 * DAY)
        chain, mid = {}, round(s / step) * step
        for k in range(int(mid - 30 * step), int(mid + 31 * step), step):
            chain[float(k)] = {kind: {"ltp": p, "bid": max(0.05, p - 0.05), "ask": p + 0.05} if (p := pricing.b76(s, k, yrs, self.iv, kind == "CE")) >= 0.05
                               else {"ltp": 0.05, "bid": 0.05, "ask": 0.1} for kind in ("CE", "PE")}
        return history.Snap(ms=t, chain=chain, future=s, source="fake")


def rule(market: str, open_for: int | None = None, stop=None, legs=None, exits=None, extra=None) -> dict:
    ir = {"ir_version": 2, "vocabulary_version": 1, "key": "any-length", "name": "Any length", "market": market, "tf": "15m", "tz": "Asia/Kolkata",
          "days": DAYS + (["sat", "sun"] if market == "btc" else []), "max_trades_per_day": 1, "side": "both" if legs else "long", "direction_from": None,
          "setup": [{"id": "t", "block": "at_time", "window": {"from": "10:00", "to": "23:00" if market != "nifty" else "15:00"}, "params": {"after_min": 0, "tf": "15m"}}],
          "entry": {"block": "order", "params": {"type": "close"}},
          "stop": {"block": "stop", "params": {"at": "none", "offset_pts": 0} if legs else {"at": "points", "offset_pts": 0, "points": stop or {"btc": 60_000, "nifty": 20_000, "mcx_natgas": 200}[market]}},
          "target": {"block": "target", "params": {"kind": "none"}}, "manage": [], "exit": [{"block": "time_in_trade", "params": {"minutes": open_for}}] if open_for else []}
    if legs:
        ir["position"] = {"instrument": "options", "underlying": market, "legs": legs, "exits": exits or [], **({"size": "NATGASMINI"} if market == "mcx_natgas" else {})}
    return ir | (extra or {})


def two(rule_: str, **more) -> list[dict]:
    return [{"side": "sell", "kind": k, "lots": 2, "strike": {"rule": "atm", "n": 0}, "expiry": {"rule": rule_, "n": 0}, **more} for k in ("CE", "PE")]


def backtest(ir: dict, minutes: dict, since: int, chain=None) -> list[dict]:
    legs = bool(chain)
    rows = ir_eval.past_ir(ir, minutes, since_ms=since, positions=legs, expiries=chain.expiries if legs else None)["setups"]
    rows = [x for x in rows if x["conf_ms"] >= since]
    return position.price_rows(ir, rows, chain) if legs else rows


def paper(tmp_path, monkeypatch, ir: dict, minutes: dict, since: int, chain=None, every=331, off=(), pause=(), taken_off=None):
    """The runner over the whole time: a look every `every` minutes (odd, so it lands anywhere in a candle), its state through
    JSON each time (a restart), nothing at all inside `off` (job down) → (cards, record, state)."""
    monkeypatch.setattr(bench, "load_minutes", lambda key, lo, hi: {t: v for t, v in minutes.items() if lo <= t < hi})
    irpaper._exports.clear()
    irpaper._history.clear()
    p = tmp_path / "rule.json"
    p.write_text(json.dumps({"ir": ir}))
    row = {"version_id": 9, "ir_file": str(p), "market": ir["market"], "stage": "paper", "since": datetime.fromtimestamp(since / 1000, timezone.utc).isoformat()}
    state, sent, ts, feeds = {}, [], sorted(minutes), []
    for i in range(0, len(ts), every):
        now = ts[min(i + every, len(ts)) - 1]
        if now < since or any(a <= now < b for a, b in off):
            continue
        if any(a <= now < b for a, b in pause):  # paused, then on paper again with a new "since"
            row["since"] = datetime.fromtimestamp(max(b for a, b in pause) / 1000, timezone.utc).isoformat()
            continue
        if taken_off and now >= taken_off:
            row["stage"] = irpaper.ENDING
        if chain:
            chain.seen = now
        state = json.loads(json.dumps(state))
        irpaper.step(state, row, {t: v for t, v in minutes.items() if now - 3 * DAY < t <= now}, datetime.fromtimestamp(now / 1000 + 60, timezone.utc),
                     lambda s, x, e: sent.append((s, x["conf_ms"], irpaper.text(s, x, e, ir["market"]))), tmp_path / "paper", chain=chain)
        if chain:
            feeds.append((now, legs_feed.read(tmp_path / "paper" / "legs-feed")[0]["trades"]))
    return sent, json.loads((tmp_path / "paper" / f"v9__{ir['market']}.json").read_text()), state["v9"], feeds


def same_chart(rec: dict, want: list[dict]):
    keys = ("conf_ms", "entry_ms", "exit_ms", "entry", "exit", "exit_kind")  # status: the record takes the fees off first
    assert [{k: x[k] for k in keys} for x in rec["trades"]] == [{k: x[k] for k in keys} for x in want]


def same_legs(rec: dict, want: list[dict]):
    pick = lambda lg: (lg["kind"], lg["strike"], lg["expiry"], lg["entry"], lg["exit"], lg.get("stopped"), lg.get("again", 0))  # noqa: E731
    got = [(x["entry_ms"], x["exit_ms"], x["position_exit"], x["net_inr"], [pick(lg) for lg in x["legs"]]) for x in rec["trades"]]
    assert got == [(x["entry_ms"], x["position"]["exit_ms"], x["position"]["exit_kind"], x["position"]["net_inr"], [pick(lg) for lg in x["position"]["legs"]]) for x in want]


@pytest.mark.parametrize("market", ["btc", "nifty", "mcx_natgas"])
@pytest.mark.parametrize("open_for", SHORT + LONG)
def test_a_chart_trade_of_any_length_ends_on_paper_where_the_backtest_ends_it(tmp_path, monkeypatch, market, open_for):
    monkeypatch.setattr(ir_eval, "_ROLLS", lambda m, lo, hi: [])
    m, since = walk(market, 75 if open_for > 10_000 else 24), at(9, 2, 9, 0)
    ir = rule(market, open_for)
    last = max(m)
    want = [x for x in backtest(ir, m, since) if x.get("exit_ms") and x["exit_ms"] <= last]
    sent, rec, st, _ = paper(tmp_path, monkeypatch, ir, m, since, every={"btc": 617, "nifty": 121, "mcx_natgas": 301}[market])
    assert len(want) >= 2
    same_chart(rec, want)
    if open_for > 3 * 1440:
        assert all(b["conf_ms"] > a["exit_ms"] for a, b in zip(want, want[1:])), "one long trade at a time"
        assert all(x["exit_ms"] - x["entry_ms"] >= open_for * MIN for x in want)
        assert len(rec["open"]) == len(st["open"]) <= 1
    for k in {c for _, c, _ in sent}:
        steps = [s for s, c, _ in sent if c == k]
        assert steps == ["ready", "entered", "result"][:len(steps)], "each card once"


@pytest.mark.parametrize("market,stop", [("btc", 1500), ("nifty", 250), ("mcx_natgas", 4)])
def test_stop_target_and_managed_stop_of_a_long_trade_are_the_backtests(tmp_path, monkeypatch, market, stop):
    """Half off at 1R, stop to the fill, a trailing swing: their state is saved with the trade, not found again."""
    monkeypatch.setattr(ir_eval, "_ROLLS", lambda m, lo, hi: [])
    m, since = walk(market, 60, seed=11), at(9, 2, 9, 0)
    ir = rule(market, 14 * 1440, stop=stop, extra={"target": {"block": "target", "params": {"kind": "r", "r": 3}},
                                                   "manage": [{"block": "manage", "params": {"kind": "half_off", "at_r": 1}}, {"block": "manage", "params": {"kind": "breakeven", "at_r": 1.5}},
                                                              {"block": "manage", "params": {"kind": "trail_swing", "tf": "4h"}}]})
    want = [x for x in backtest(ir, m, since) if x.get("exit_ms") and x["exit_ms"] <= max(m)]
    _, rec, _, _ = paper(tmp_path, monkeypatch, ir, m, since, every={"btc": 617, "nifty": 121, "mcx_natgas": 301}[market])
    assert len(want) >= 3 and {x["exit_kind"] for x in want} & {"stop", "managed stop"}
    same_chart(rec, want)


def test_a_minute_outside_the_nse_day_ends_no_trade():
    """The brokers send index minutes after 15:30: 28 Dec 2026 they jumped 400 points and would have ended a trade held overnight."""
    ir, m = rule("nifty", 3 * 1440, stop=300), walk("nifty", 8, start=date(2026, 12, 14))
    clean = backtest(ir, m, at(12, 14))[:1]
    px = m[at(12, 14, 15, 29)][3]
    m |= {at(12, 14, 15, 31): (px, px + 400, px - 400, px), at(12, 15, 9, 7): (px, px + 400, px - 400, px)}
    assert clean[0]["exit_ms"] > at(12, 16) and backtest(ir, m, at(12, 14))[:1] == clean


def test_the_chart_moving_to_its_next_future_is_not_a_loss(tmp_path, monkeypatch):
    """MCX: the January contract trades 28 points above December. A trade held over the roll keeps its distance to the stop."""
    jump = (date(2026, 9, 14), -28.0)
    m, since, roll = walk("mcx_natgas", 40, jump=jump), at(9, 7, 9, 0), at(9, 14)
    ir = rule("mcx_natgas", 14 * 1440, stop=20)
    monkeypatch.setattr(ir_eval, "_ROLLS", lambda mk, lo, hi: [(roll, -28.0)] if lo < roll <= hi else [])
    flat = walk("mcx_natgas", 40)
    _, rec, _, _ = paper(tmp_path, monkeypatch, ir, m, since, every=301)
    same_chart(rec, [x for x in backtest(ir, m, since) if x.get("exit_ms") and x["exit_ms"] <= max(m)])
    x = rec["trades"][0]
    assert x["entry_ms"] < roll < x["exit_ms"] and x["exit_kind"] == "open_min"
    calm = (flat[x["exit_ms"] - MIN][0] - flat[x["entry_ms"]][0])
    assert float(x["net_pts"]) == pytest.approx(calm, abs=3) and x["roll_pts"] == -28.0 and x["rolls"] == 1, "the 28 points between the contracts are nobody's money"


LEG = {"stop": {"unit": "pct", "value": 60}, "target": {"unit": "pct", "value": 80}, "then": "stay"}
CASES = {
    "same day": ("nifty", 120, two("week"), [], 12),
    "one day": ("nifty", 1440, two("month"), [], 20),
    "two days, MCX": ("mcx_natgas", 2 * 1440, two("month"), [], 20),
    "to the weekly expiry": ("nifty", None, two("week"), [], 30),
    "to the day before the weekly expiry": ("nifty", None, two("week"), [{"kind": "before_expiry_days", "value": 1}], 30),
    "ten days": ("nifty", 10 * 1440, two("month"), [{"kind": "loss_pct_of_premium", "value": 60}], 60),
    "to 2 days before the monthly expiry, MCX": ("mcx_natgas", None, two("month", exit=LEG), [{"kind": "before_expiry_days", "value": 2}, {"kind": "lock_inr", "value": 3000, "keep": 1000}], 75),
    "a month, legs entered again": ("nifty", None, two("month", exit={**LEG, "again": {"how": "new_strike", "minutes": 5, "times": 1, "until": "14:30"}}), [{"kind": "half_pct_of_premium", "value": 30}], 65),
}


@pytest.mark.parametrize("name", CASES)
def test_option_legs_of_any_length_give_the_backtests_trades_and_money(tmp_path, monkeypatch, name):
    market, open_for, legs, exits, days = CASES[name]
    monkeypatch.setattr(ir_eval, "_ROLLS", lambda m, lo, hi: [])
    m, since = walk(market, days, seed=3), at(9, 2, 9, 0)
    ir, last = rule(market, open_for, legs=legs, exits=exits), max(m)
    assert catalog.errors(ir["position"], market) == []
    want = [x for x in backtest(ir, m, since, Chain(m, market)) if x["position"]["status"] in ("win", "loss") and x["position"]["exit_ms"] < last - DAY]
    sent, rec, st, feeds = paper(tmp_path, monkeypatch, ir, m, since, Chain(m, market), every={"nifty": 47, "mcx_natgas": 97}[market])
    assert len(want) >= 2 and ("again" not in name or any(lg.get("again") for x in want for lg in x["position"]["legs"]))
    same_legs({"trades": [t for t in rec["trades"] if t["exit_ms"] < last - DAY]}, want)
    first: dict = {}
    for now, trades in feeds:  # what the leg trader reads: strikes, sides and lots never change, lots only come down
        for k, t in trades.items():
            for lg in t["legs"]:
                slot = (k, lg["slot"])
                was = first.setdefault(slot, {**lg})
                if now > t["at_ms"] + 10 * MIN:
                    assert all(was[c] == lg[c] for c in ("side", "kind", "strike", "expiry", "lots", "entry", "at_ms")), slot
                    assert lg["want"] <= was["want"]
                    was["want"] = lg["want"]
    for x in rec["trades"]:  # and a closed trade is still there, at nothing, for a day
        k = f"v9|{x['conf_ms']}"
        after = [t[k] for now, t in feeds if x["exit_ms"] + 97 * MIN < now < x["exit_ms"] + DAY]
        assert all(sum(lg["want"] for lg in t["legs"]) == 0 for t in after)


@pytest.mark.parametrize("how", [{"off": [(at(9, 4), at(9, 11))]}, {"pause": [(at(9, 8), at(9, 9, 12))]}, {"off": [(at(9, 15, 12), at(9, 17, 12))]}], ids=["a week off", "paused", "off while prices are missing"])
def test_a_week_with_the_job_off_a_pause_and_days_without_prices_lose_nothing(tmp_path, monkeypatch, how):
    monkeypatch.setattr(ir_eval, "_ROLLS", lambda m, lo, hi: [])
    m, since = walk("mcx_natgas", 36, seed=3, closed=(date(2026, 9, 14),)), at(9, 2, 9, 0)
    ir = rule("mcx_natgas", None, legs=two("month", exit=LEG), exits=[{"kind": "before_expiry_days", "value": 2}])
    ch = Chain(m, "mcx_natgas")
    ch.gap = {t for t in ch.ts if at(9, 16) <= t < at(9, 18)}
    want = backtest(ir, m, since, ch)[0]
    assert want["position"]["exit_ms"] - want["entry_ms"] > 7 * DAY
    sent, rec, st, feeds = paper(tmp_path, monkeypatch, ir, m, since, ch, every=97, **how)
    same_legs({"trades": rec["trades"][:1]}, [want])
    steps = [s for s, c, _ in sent if c == want["conf_ms"]]
    assert [s for s in steps if s != "leg"] == ["ready", "entered", "result"] and steps[-1] == "result"
    key = f"v9|{want['conf_ms']}"
    assert all(key in t for now, t in feeds if want["entry_ms"] + 97 * MIN < now < want["position"]["exit_ms"] + DAY), "never gone from the leg trader's file"
    words = next(t for s, c, t in sent if s == "result")
    assert ", open " in words and "Sep" not in words.splitlines()[0]


@pytest.mark.parametrize("open_for,legs", [(120, None), (7 * 1440, None), (None, two("month", exit=LEG))], ids=["short", "a week", "legs to expiry"])
def test_a_rule_taken_off_paper_ends_its_open_trade_as_the_backtest_and_starts_no_other(tmp_path, monkeypatch, open_for, legs):
    monkeypatch.setattr(ir_eval, "_ROLLS", lambda m, lo, hi: [])
    m, since = walk("mcx_natgas", 60 if legs else 30, seed=3), at(9, 2, 9, 0)
    ir, ch = rule("mcx_natgas", open_for, legs=legs), Chain(m, "mcx_natgas") if legs else None
    want = backtest(ir, m, since, ch)
    assert len(want) >= 2
    sent, rec, st, _ = paper(tmp_path, monkeypatch, ir, m, since, ch, every=97, taken_off=want[0]["entry_ms"] + 97 * MIN)
    (same_legs if legs else same_chart)(rec, want[:1])
    assert {c for _, c, _ in sent} == {want[0]["conf_ms"]} and not st["open"] and not rec["open"]
    assert [s for s, _, _ in sent if s != "leg"] == ["ready", "entered", "result"]


def test_a_rule_that_only_finishes_its_trade_is_known_until_it_is_over(tmp_path):
    f = tmp_path / "x.v9.json"
    f.write_text("{}")
    row, now = {"version_id": 9, "market": "nifty", "stage": "paper", "ir_file": str(f)}, at(9, 2)
    st = {"error": None, "v9": {"row": row, "open": {"1": {}}, "closed": {}}, "v8": {"row": {**row, "version_id": 8}, "open": {}, "closed": {}}}
    assert irpaper.ending(st, [row], now) == []  # still on paper
    assert irpaper.ending(st, [], now) == [{**row, "stage": "ending"}]
    (tmp_path / "archived").mkdir()
    f.rename(tmp_path / "archived" / f.name)
    assert irpaper.ending(st, [], now)[0]["ir_file"].endswith("archived/x.v9.json")
    st["v9"] |= {"open": {}, "closed": {"1": {"exit_ms": now - MIN}}}
    assert len(irpaper.ending(st, [], now)) == 1 and irpaper.ending(st, [], now + 2 * irpaper.AFTER_MS) == []
    (tmp_path / "archived" / f.name).unlink()
    assert irpaper.ending(st, [], now) == []  # deleted: nothing is left to follow


def test_the_loop_follows_it_and_tells_the_pages(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.alerts import __main__ as loop
    from bots.tradegenome_sentinel.alerts import store
    f = tmp_path / "x.v9.json"
    f.write_text("{}")
    row = {"version_id": 9, "market": "mcx_natgas", "stage": "paper", "ir_file": str(f)}
    seen, m, st = [], store.rule_markets()["mcx_natgas"], {"irpaper": {"v9": {"row": row, "open": {"1": {}}, "closed": {}}}}
    monkeypatch.setattr(irpaper, "PAPER", tmp_path)
    monkeypatch.setattr(irpaper, "_ending", {})
    monkeypatch.setattr(irpaper, "stages", lambda: [])
    monkeypatch.setattr(irpaper, "market_minutes", lambda k, now: {1: (1, 1, 1, 1)})
    monkeypatch.setattr(irpaper, "step", lambda s, r, *a: seen.append((r["version_id"], r["stage"])) or [])
    now = datetime.fromtimestamp(at(9, 2) / 1000, timezone.utc)
    monkeypatch.setattr(irpaper, "_stages", {"at": 0, "rows": [], "all": None})
    loop.pass_rule_market(m, st, now, tmp_path)
    assert seen == [], "after a restart nothing is off paper until Laravel has answered"
    irpaper._stages["all"] = []
    loop.pass_rule_market(m, st, now, tmp_path)
    assert seen == [(9, "ending")] and json.loads((tmp_path / "stages.json").read_text())[0]["stage"] == "ending"
    st["irpaper"]["v9"]["open"] = {}
    loop.pass_rule_market(m, st, now, tmp_path)
    assert len(seen) == 1 and json.loads((tmp_path / "stages.json").read_text()) == []


def test_an_open_trade_for_weeks_is_not_walked_again_from_its_start(tmp_path, monkeypatch):
    monkeypatch.setattr(ir_eval, "_ROLLS", lambda m, lo, hi: [])
    m, since = walk("nifty", 26, seed=3), at(9, 2, 9, 0)
    ir, ch, walked = rule("nifty", None, legs=two("month")), Chain(m, "nifty"), []
    real = position.run
    monkeypatch.setattr(position, "run", lambda pos, x, src, **k: walked.append((k.get("kept") or {}).get("ms")) or real(pos, x, src, **k))
    _, rec, st, _ = paper(tmp_path, monkeypatch, ir, m, since, ch, every=47)
    (saved,) = st["open"].values()
    assert max(m) - saved["pos"]["ms"] < 4 * DAY and max(m) - saved["chart"]["at"] <= DAY + 5 * MIN
    assert len(json.dumps(saved)) < 6000 and rec["open"][0]["net_inr"] is not None and len(rec["open"][0]["legs"]) == 2


def test_a_coming_holiday_moves_the_last_day_forward():
    assert expiries.holiday("mcx_natgas", date(2027, 1, 26)) and expiries.holiday("nifty", date(2027, 3, 10)) and not expiries.holiday("mcx_natgas", date(2027, 3, 10))
    assert not expiries.holiday("btc", date(2027, 1, 26))
    open_ = lambda d: not expiries.holiday("nifty", d)  # noqa: E731
    assert expiries.close_day(date(2027, 1, 28), 2, open_) == date(2027, 1, 25)  # 26 January is closed: two trading days before are 27 and 25


def test_rolls_are_the_jump_between_the_two_contracts_at_the_last_minute():
    from bots.tradegenome_sentinel.options import series

    class Conn:
        def cursor(self):
            return self

        def __enter__(self):
            return self

        def __exit__(self, *a):
            return False

        def execute(self, sql, a):
            self.a = a

        def fetchone(self):
            return (300.0, 272.0)
    conn, w = Conn(), [(11, date(2026, 12, 28)), (12, date(2027, 1, 26))]
    orig, series.contracts = series.contracts, lambda c, p: w
    try:
        assert series.rolls(conn, {"future_prefix": "X", "roll_days_before_expiry": 3}, at(12, 1), at(12, 31)) == [(at(12, 25), -28.0)]
        assert series.rolls(conn, {"future_prefix": "X", "roll_days_before_expiry": 3}, at(12, 26), at(12, 31)) == []
    finally:
        series.contracts = orig


def test_a_future_leg_is_priced_on_the_month_it_holds():
    """The capture stores the front future. Once the front is the next month, a leg of another month reads its own closes."""
    from bots.tradegenome_sentinel.options import series
    src = type("Src", (), {})()
    src.conn = object()
    cons = [(11, date(2026, 12, 28)), (12, date(2027, 1, 26))]
    und, t = {"future_prefix": "X"}, at(12, 14, 11, 0)
    snap = history.Snap(ms=t, chain={}, future=270.0, source="fake")
    mp = pytest.MonkeyPatch()
    mp.setattr(series, "contracts", lambda c, p: cons)
    mp.setattr(series, "day_closes", lambda c, iid, day: ([t - 5 * MIN, t - MIN], [297.0, 298.0]) if iid == 12 else ([], []))
    try:
        assert position._future(und, snap, date(2026, 12, 28), src) == 270.0
        assert position._future(und, snap, date(2027, 1, 26), src) == 298.0
        late = history.Snap(ms=t + 3_600_000, chain={}, future=270.0, source="fake")
        assert position._future(und, late, date(2027, 1, 26), src) is None, "an hour without a price is no price"
    finally:
        mp.undo()


def test_the_every_second_check_goes_on_for_days_without_growing(tmp_path, monkeypatch):
    """Rows older than the kept state are dropped, on disk too; a restart in the middle gives the same end."""
    from bots.tradegenome_sentinel.alerts import legwatch
    from bots.tradegenome_sentinel.options import seconds
    monkeypatch.setattr(legwatch, "TRIM", 5)
    m = walk("nifty", 12, seed=3)
    ch, pos = Chain(m, "nifty"), rule("nifty", legs=two("week"))["position"] | {"exits": [{"kind": "before_expiry_days", "value": 1}]}
    t_in = at(9, 9, 10, 0)
    whole = position.run(pos, {"side": "long", "entry_ms": t_in, "exit_ms": at(9, 14, 15, 30), "exit_kind": "time"}, ch)
    leg = [{**lg, "slot": f"{lg['n']}.0"} for lg in whole["legs"]]
    feed = {"version_id": 7, "market": "nifty", "underlying": "nifty", "at_ms": 0, "trades": {"v7|1": {"side": "long", "at_ms": t_in, "status": "open", "chart_exit": None, "legs": leg}}}
    new = lambda old=None: legwatch.Trade(feed, "v7|1", {"position": pos}, ch, lambda lg, und: lg["kind"], seconds.settings(), tmp_path, old)  # noqa: E731
    tr, most = new(), 0
    for i, t in enumerate(x for x in ch.ts if t_in < x <= at(9, 14, 15, 30)):
        ch.seen = t
        feed["at_ms"] = t
        q = {n: next(v for v in (ch.snapshot(t, date.fromisoformat(lg["expiry"])).chain[lg["strike"]][lg["kind"]],)) for lg in leg for n in (lg["kind"],)}
        for s in range(4):
            tr.sample(t + s * 1000, {k: {"b": v["bid"], "a": v["ask"], "p": v["ltp"]} for k, v in q.items()}, True)
        out = tr.evaluate(t + 4000)
        most = max(most, len(tr.rows))
        if i == 120:
            tr = new(out)
        if out["state"] != "open":
            break
    assert (out["exit_kind"], out["legs"][0]["strike"]) == (whole["exit_kind"], whole["legs"][0]["strike"]) and abs(out["exit_ms"] - whole["exit_ms"]) < 5000
    assert most < 20 and out["seconds"] > 120 and len(tr.path.read_text().splitlines()) < 20 and out["live_from_ms"] < t_in + 10 * MIN


def looks(tmp_path, monkeypatch, ir: dict, minutes: dict, chain, day, late: int, upto: str) -> tuple[list, dict]:
    """The runner asked once a minute, 40 s in, on one day, with candles that reach the store `late` minutes after they closed."""
    monkeypatch.setattr(bench, "load_minutes", lambda key, lo, hi: {t: v for t, v in minutes.items() if lo <= t < hi})
    irpaper._exports.clear()
    p = tmp_path / f"rule{late}.json"
    p.write_text(json.dumps({"ir": ir}))
    row, state, sent = {"version_id": 9, "ir_file": str(p), "market": ir["market"], "stage": "paper", "since": f"{day}T00:00:00+05:30"}, {}, []
    first, (h, m) = at(day.month, day.day, 9, 15), map(int, upto.split(":"))
    for t in range(first, at(day.month, day.day, h, m) + 1, MIN):
        chain.seen = t
        irpaper.step(state, row, {k: v for k, v in minutes.items() if t - 3 * DAY < k <= t - (late + 1) * MIN}, datetime.fromtimestamp(t / 1000 + 40, timezone.utc),
                     lambda s, x, e, t=t: sent.append((s, t, x["conf_ms"], json.loads(json.dumps(x.get("position"))))), tmp_path / f"paper{late}", chain=chain)
    return sent, legs_feed.read(tmp_path / f"paper{late}" / "legs-feed")


@pytest.mark.parametrize("market", ["nifty", "mcx_natgas"])
def test_a_start_on_the_clock_does_not_wait_for_the_candle(tmp_path, monkeypatch, market):
    """28 Dec 2026: a 09:40 start was seen at 09:42:20, so the dry run found another price. The option prices of the minute are enough."""
    f, day = walk(market, 14), date(2026, 9, 9)
    ir = rule(market, open_for=60, legs=two("month"))
    assert ir_eval.clock_only(ir)
    sent, feed = looks(tmp_path, monkeypatch, ir, f, Chain(f, market), day, late=3, upto="11:30")
    assert [(s, t) for s, t, *_ in sent] == [("ready", at(9, 9, 10)), ("entered", at(9, 9, 10)), ("result", at(9, 9, 11))]
    want = next(x for x in backtest(ir, f, at(9, 9), Chain(f, market)) if x["conf_ms"] == at(9, 9, 10))["position"]
    assert [(lg["strike"], lg["entry"], lg["entry_ms"]) for lg in sent[1][3]["legs"]] == [(lg["strike"], lg["entry"], lg["entry_ms"]) for lg in want["legs"]]
    assert sent[-1][3]["net_inr"] == want["net_inr"] and sent[-1][3]["exit_ms"] == want["exit_ms"]
    assert len(feed[0]["trades"]) == 1


def test_a_minute_waits_for_the_prices_of_every_expiry_and_a_chart_rule_for_its_candle(tmp_path, monkeypatch):
    f, day = walk("nifty", 14), date(2026, 9, 9)
    legs = [two("week")[0], two("month")[1]]
    ir, chain = rule("nifty", open_for=60, legs=legs), Chain(f, "nifty")
    slow, times = expiries.resolve(legs[1]["expiry"], chain.expiries(day), day), Chain.times
    chain.times = lambda e, lo, hi: [t for t in times(chain, e, lo, hi) if e != slow or t <= chain.seen - 5 * MIN]
    sent, _ = looks(tmp_path, monkeypatch, ir, f, chain, day, late=9, upto="10:20")
    assert sent[0][:2] == ("ready", at(9, 9, 10, 5))
    stop = rule("nifty", open_for=60, legs=two("month"), extra={"stop": {"block": "stop", "params": {"at": "points", "offset_pts": 0, "points": 50}}})
    assert not ir_eval.clock_only(stop)
    sent, _ = looks(tmp_path, monkeypatch, stop, f, Chain(f, "nifty"), day, late=3, upto="10:20")
    assert [(s, t) for s, t, *_ in sent[:2]] == [("ready", at(9, 9, 10, 3)), ("entered", at(9, 9, 10, 4))]  # once, and never before its moment
    assert not ir_eval.clock_only(rule("btc", open_for=60))
