"""Find a better version (mockup 129, owner 26 Dec 2026): the rounds, the four checks, the exam that works once, and the
shared-day chain reader. Money comes from a made-up `price`, so a planted safe zone or a lucky number is known."""
from __future__ import annotations

import json
import math
import re
from datetime import date, datetime, timedelta
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.options import catalog, history, position, pricing
from bots.tradegenome_sentinel.publiclab import search, testruns

ROOT = Path(__file__).resolve().parents[3]
SAMPLE = json.loads((ROOT / "contracts" / "samples" / "strategy_search_ops.json").read_text())
CONFIG = json.loads((ROOT / "config" / "strategy_search.json").read_text())


def test_php_and_python_make_the_same_rule_from_the_same_edits():
    for c in SAMPLE["cases"]:
        assert search.key_of(search.apply(SAMPLE["ir"], c["ops"])) == search.key_of(c["rule"]), c["choice"]


def days(first: str, n: int) -> list[str]:
    d, out = date.fromisoformat(first), []
    while len(out) < n:
        if d.weekday() < 5:
            out.append(d.isoformat())
        d += timedelta(days=1)
    return out


DAYS = days("2026-06-17", 130)  # 90 to learn from, 40 hidden
MOVES = {d: 30.0 + 90 * abs(math.sin(i * 1.7)) for i, d in enumerate(DAYS)}


def setting(sid, n, at, chosen=None, name=None):
    """A setting whose value i writes i into the rule."""
    return {"id": sid, "name": name or sid, "at": at, "chosen": list(range(n)) if chosen is None else chosen,
            "values": [{"label": f"{sid}{i}", "ops": [{"at": ["day_limits", sid], "set": i}]} for i in range(n)]}


def plan(settings, **over):
    ir = {"position": {"legs": []}, "day_limits": {s["id"]: s["at"] for s in settings}}
    return {"ir": ir, "settings": settings, "rounds": CONFIG["rounds"], "checks": CONFIG["checks"], "learn": {"from": DAYS[0], "to": DAYS[89]},
            "exam": {"from": DAYS[90], "to": DAYS[129]}, "clashes": [], **over}


def pricer(per_day, calls=None, gaps=None):
    """per_day(values, day number, hidden) -> ₹."""
    def price(irs, lo, hi, tell=None):
        out = []
        for ir in irs:
            v = ir["day_limits"]
            if calls is not None:
                calls.append((dict(v), lo))
            got = {}
            for i, d in enumerate(DAYS):
                if lo <= search._ms(d) < hi:
                    got[d] = None if gaps and gaps(v, i) else per_day(v, i, i >= 90)
            out.append(got)
        if tell:
            tell(0.5, DAYS[3], [dict(list(o.items())[:4]) for o in out])
        return out
    return price


def hill(v, i, hidden):
    """A wide safe hill at a = 3, b = 4; c does nothing."""
    top = 260 - 60 * abs(v["a"] - 3) - 45 * abs(v["b"] - 4)
    return top + 700 * math.sin(i * 2.3)


THREE = [setting("a", 8, 7), setting("b", 7, 0), setting("c", 4, 1)]


def test_a_safe_zone_is_found_checked_and_examined_once():
    calls, told = [], []
    r = search.Search(plan(THREE), pricer(hill, calls), MOVES, tell=lambda **k: told.append(k)).go()
    w = r["tests"][r["winner"]]
    assert dict(w["c"]) == {"a": 3, "b": 4} and w["k"] == 9 and w["n"] > r["base"]["net"] and w["f"] < r["base"]["fall"]
    assert r["mixed"] == ["a", "b"] and r["flat"] == ["c"]
    assert r["rounds"][0] == 7 + 6 + 3 and sum(r["rounds"]) == len(r["tests"]) and {t["r"] for t in r["tests"]} >= {1, 2}
    seen = [json.dumps(c) for c in calls]
    assert len(set(seen)) == len(seen), "no combination runs twice on the same days"
    hidden = [c for c in calls if c[1] == search._ms(DAYS[90])]
    assert 2 <= len(hidden) <= 4, "the rule and at most three see the hidden days"
    assert r["exam"]["days"] == 40 and len(r["exam"]["series"]) == 40 and r["days"]["to"] == DAYS[89]
    line = {x["id"]: x for x in r["lines"]}
    assert all(n is not None for n in line["a"]["nets"]) and line["a"]["zone"][0] < 3 < line["a"]["zone"][1]
    assert sum(n for _, n, _ in r["months"]) == pytest.approx(w["n"], abs=5) and r["big"] + r["calm"] == pytest.approx(w["n"], abs=2)
    first = next(k for k in told if k["phase"] == "base" and k.get("trades"))
    assert first["share"] == 0.5 and first["day"] == DAYS[3] and [d for d, _ in first["trades"]] == DAYS[:4], "the first step shows its days"
    assert told[-1]["phase"] == "exam" and any(k.get("dots") for k in told) and any(k.get("now") for k in told)


def test_one_lucky_number_is_removed_and_no_exam_is_spent():
    calls = []
    spike = lambda v, i, h: (500 if (v["a"], v["b"]) == (3, 4) else -90 - 10 * v["a"] - 5 * v["b"]) + 600 * math.sin(i * 2.3)  # noqa: E731
    r = search.Search(plan(THREE), pricer(spike, calls), MOVES).go()
    assert r["winner"] is None and r["exam"] is None and not [c for c in calls if c[1] == search._ms(DAYS[90])]
    lucky = [t for t in r["tests"] if dict(t["c"]) == {"a": 3, "b": 4}]
    assert lucky and lucky[0]["k"] == 2 and lucky[0]["w"] == "near" and r["tests"][r["best"]] is lucky[0]


def test_one_good_month_big_days_and_the_exam_each_remove_a_test():
    month = lambda v, i, h: hill(v, i, h) - 330 + (1500 if i < 20 else 0) if v["a"] < 6 else -200.0  # noqa: E731
    r = search.Search(plan(THREE), pricer(month), MOVES).go()
    assert r["winner"] is None and any(t["w"] == "months" for t in r["tests"])

    big = search.big_days(DAYS[:90], MOVES, 1 / 3)
    storm = lambda v, i, h: (-300 if DAYS[i] in big else hill(v, i, h) + 250) if v["a"] < 6 else -900.0  # noqa: E731
    r = search.Search(plan(THREE), pricer(storm), MOVES).go()
    assert r["winner"] is None and any(t["w"] == "big" for t in r["tests"])

    fades = lambda v, i, h: hill(v, i, h) - (400 if h else 0)  # noqa: E731
    r = search.Search(plan(THREE), pricer(fades), MOVES).go()
    assert r["winner"] is None and [t["w"] for t in r["tests"] if t["k"] == 4].count("exam") == len(r["exam"]["tries"]) <= 3


def test_a_second_search_must_win_clearly_and_its_exam_is_ahead():
    on = [setting("a", 8, 3, []), setting("b", 7, 4, []), setting("h", 5, 0)]
    step = lambda v, i, h: hill(v, i, h) + 40 * min(v["h"], 2)  # noqa: E731
    r = search.Search(plan(on, exam=None, further=True), pricer(step), MOVES).go()
    w = r["tests"][r["winner"]]
    assert dict(w["c"]).keys() == {"h"} and r["exam"] is None and r["rounds"][1] == 0
    little = lambda v, i, h: hill(v, i, h) + 0.5 * v["h"]  # noqa: E731
    r = search.Search(plan(on, exam=None, further=True), pricer(little), MOVES).go()
    assert r["winner"] is None and {t["w"] for t in r["tests"]} == {"better"}
    assert search.Search(plan(on, exam=None), pricer(little), MOVES).go()["winner"] is not None  # a first search takes any gain


def test_a_combination_that_failed_the_exam_cannot_win_a_later_search():
    r = search.Search(plan(THREE), pricer(lambda v, i, h: hill(v, i, h) - (400 if h else 0)), MOVES).go()
    lost = [search.apply(plan(THREE)["ir"], [o for k, v in r["tests"][i]["c"] for o in next(s for s in THREE if s["id"] == k)["values"][v]["ops"]]) for i, _, ok in r["exam"]["tries"] if not ok]
    assert len(lost) == 3
    again = search.Search(plan(THREE, exam=None, further=True, failed=[{**x, "name": "saved under another name"} for x in lost]), pricer(hill), MOVES).go()
    assert sum(t["w"] == "failed" for t in again["tests"]) == 3 and again["tests"][again["winner"]]["w"] == ""
    assert again["tests"][again["winner"]]["c"] not in [r["tests"][i]["c"] for i, _, _ in r["exam"]["tries"]]


def test_only_chosen_values_are_tried_and_refused_pairs_are_left_out():
    some = [setting("a", 8, 7, [2, 3, 4]), setting("b", 7, 0, [3, 4, 5]), setting("c", 4, 1, [])]
    r = search.Search(plan(some, clashes=[["a", 3, "b", 4]]), pricer(hill), MOVES).go()
    made = [dict(t["c"]) for t in r["tests"]]
    assert all(c.get("a", 2) in (2, 3, 4) and c.get("b", 3) in (3, 4, 5) and "c" not in c for c in made) and {"a": 3, "b": 4} not in made


def test_days_without_prices_are_left_out_for_all_or_the_test_is():
    base = {d: 1.0 for d in DAYS[:20]} | {DAYS[3]: None}
    few, many = {**base, DAYS[5]: None}, {d: (None if i > 9 else 1.0) for i, d in enumerate(DAYS[:20])}
    got, out = search.shared(base, [base, few, many], DAYS[:20], 0.85)
    assert out == {2} and DAYS[3] not in got and DAYS[5] not in got and len(got) == 18
    r = search.Search(plan(THREE), pricer(hill, gaps=lambda v, i: i == 7 and v["a"] == 5), MOVES).go()
    first = pricer(hill)([{"day_limits": {"a": 7, "b": 0, "c": 1}}], search._ms(DAYS[0]), search._ms(DAYS[90]))[0]
    assert len(r["days"]["used"]) == 89 and r["own"]["days"] == 90 and r["own"]["left"] == [[DAYS[7], round(first[DAYS[7]])]]
    assert r["own"]["net"] == round(search.measure(first, DAYS[:90])[0]) and abs(r["own"]["net"] - r["base"]["net"] - r["own"]["left"][0][1]) <= 1
    with pytest.raises(SystemExit, match="Only 12 days"):
        search.Search(plan(THREE, learn={"from": DAYS[0], "to": DAYS[11]}), pricer(hill), MOVES).go()


def test_stop_ends_it_and_nothing_is_reported(tmp_path, monkeypatch):
    f = tmp_path / "plan.json"
    f.write_text(json.dumps(plan(THREE)))
    monkeypatch.setattr(search, "result_of", lambda p, progress, stopped, **k: search.Search(p, pricer(hill), MOVES, tell=progress.put, stopped=stopped).go())
    calls, said = [], []

    def runner(*a):
        calls.append(a[0])
        if a[0] == "finish":
            assert json.loads(Path(a[2]).read_text())["winner"] is not None
        return [{"status": "done"}]
    assert search.child({"id": 4, "plan_file": str(f)}, runner, folder=tmp_path, send=said.append)["status"] == "done"
    assert calls == ["finish"] and len(said) == 1 and "better version" in said[0]
    search.stop_file(5, tmp_path).touch()
    assert search.child({"id": 5, "plan_file": str(f)}, runner, folder=tmp_path, send=said.append) is None
    assert calls == ["finish"] and len(said) == 1 and sorted(p.name for p in tmp_path.iterdir()) == ["plan.json"]
    search.child({"id": 6, "plan_file": str(tmp_path / "none.json")}, runner, folder=tmp_path)
    assert calls[-1] == "fail"


def test_a_search_never_holds_up_a_test():
    testruns.CHILDREN.clear()
    testruns.SEARCHES.clear()

    class P:
        def poll(self):
            return None
    runner = lambda *a: [[{"id": 7, "plan_file": "x"}, {"id": 8, "plan_file": "y"}]] if a[0] == "due" else [{"status": "running"}]  # noqa: E731
    assert testruns.tick_searches(runner, spawn=lambda r: P(), watch=lambda c: None) == [7]
    assert testruns.tick(runner, spawn=lambda r: P(), watch=lambda c: None) == [7] and len(testruns.SEARCHES) == 1
    testruns.CHILDREN.clear()
    testruns.SEARCHES.clear()


# ---- the shared-day chain reader

class Db:
    """A made-up chain: a capture every 5 minutes 09:15-15:30 IST of every weekday, a price per strike, every 7th capture
    without a future of its own."""

    def __init__(self):
        self.queries = []

    def at(self, cid):
        return datetime(2026, 12, 1, 3, 45) + timedelta(minutes=5 * (cid % 1000), days=cid // 1000)

    def row(self, cid, k):
        s = 26000 + 60 * math.sin(cid / 9)
        ce, pe = [round(max(0.05, pricing.b76(s, k, 0.01, 0.15, x)), 2) for x in (True, False)]
        return (float(k), ce, ce - 0.05, ce + 0.05, pe, pe - 0.05, pe + 0.05, 10, 10)

    def future(self, cid):
        return None if cid % 7 == 3 else 26000 + 60 * math.sin(cid / 9)

    def ids(self, lo, hi):
        return [c for d in range(31) for c in range(d * 1000, d * 1000 + 76) if lo <= self.at(c).strftime("%Y-%m-%d %H:%M:%S") < hi and self.at(c).weekday() < 5]

    def cursor(self):
        db = self

        class Cur:
            rows: list = []
            __enter__ = lambda self: self  # noqa: E731
            __exit__ = lambda self, *a: False  # noqa: E731
            fetchall = lambda self: self.rows  # noqa: E731
            fetchone = lambda self: self.rows[0] if self.rows else None  # noqa: E731

            def execute(self, sql, args):
                db.queries.append(sql)
                strikes = range(25000, 27050, 50)
                if sql.startswith("SELECT DISTINCT expiry_date"):
                    self.rows = [(date(2026, 12, 29),)]
                elif sql.startswith("SELECT id, captured_at, source"):
                    self.rows = [(c, db.at(c), "kotak") for c in db.ids(args[3], args[4])]
                elif sql.startswith("SELECT id, future_ref"):
                    self.rows = [(c, db.future(c)) for c in args[0]]
                elif sql.startswith("SELECT captured_at, future_ref"):
                    self.rows = [(db.at(c), db.future(c)) for c in db.ids(args[1], args[2]) if db.future(c)]
                elif re.match(r"SELECT future_ref .* WHERE id=", sql):
                    self.rows = [(db.future(args[0]),)]
                elif sql.startswith("SELECT future_ref"):
                    self.rows = [(db.future(c),) for c in reversed(db.ids(args[1], args[2] + "~")) if db.future(c)][:1]
                elif sql.startswith("SELECT capture_id, strike"):
                    self.rows = [(c, *db.row(c, k)) for c in args[0] for k in args[1]]
                else:
                    self.rows = [db.row(args[0], k) for k in strikes]
        return Cur()


def test_shared_days_give_the_same_trades_with_far_fewer_reads():
    legs = catalog.template("short_straddle")["legs"]
    rules = []
    for stop in (8, 15, 30):
        for how in ({"how": "first_price", "times": 1, "until": "14:00"}, {"how": "new_strike", "minutes": 10, "times": 2, "until": "14:00"}):
            rule = {"stop": {"unit": "pct", "value": stop}, "then": "to_cost", "again": how}
            rules.append({"instrument": "options", "underlying": "nifty", "legs": [{**lg, "exit": rule} for lg in legs]})
    at = lambda d, h, m: int(datetime(2026, 12, d, h, m, tzinfo=history.IST).timestamp() * 1000)  # noqa: E731
    trades = [{"side": "long", "entry_ms": at(d, 9, 20 + 5 * k), "exit_ms": at(d, 15, 15), "exit_kind": "time"} for d in (1, 2, 3) for k in (0, 1)]
    one, many = Db(), Db()
    a, b, c = history.Chain(one, "NIFTY"), history.SharedDays(many, "NIFTY"), search.held_days()(Db(), "NIFTY")
    for t in trades:
        for r in rules:
            assert position.run(r, t, a) == position.run(r, t, b) == position.run(r, t, c)
    for r in rules:  # the same days again, from the prices already found
        assert position.run(r, trades[2], a) == position.run(r, trades[2], c)
    big = lambda db: sum("capture_id=" in q or q.startswith("SELECT capture_id") for q in db.queries)  # noqa: E731
    assert big(many) * 3 < big(one)


def test_a_whole_search_on_minutes_and_the_stored_chain():
    ms = lambda d, h, m: int(datetime(2026, 12, d, h, m, tzinfo=history.IST).timestamp() * 1000)  # noqa: E731
    minutes = {t: (26000.0 + d, 26001.0 + d, 25999.0, 26000.0 + 3 * d) for d in range(1, 24) if date(2026, 12, d).weekday() < 5 for t in range(ms(d, 9, 15), ms(d, 15, 30), 60_000)}
    legs = lambda pct: [op for i in (0, 1) for op in ({"at": ["position", "legs", i, "exit", "then"], "set": "stay"}, {"at": ["position", "legs", i, "exit", "stop"], "set": {"unit": "pct", "value": pct}})]  # noqa: E731
    p = {"ir": SAMPLE["ir"], "market": "nifty", "name": "Straddle", "clashes": [], "rounds": CONFIG["rounds"], "checks": {**CONFIG["checks"], "min_days": 5},
         "learn": {"from": "2026-12-01", "to": "2026-12-16"}, "exam": None,
         "settings": [{"id": "leg", "name": "Leg stop", "at": None, "chosen": [0, 1, 2], "values": [{"label": f"{x}%", "ops": legs(x)} for x in (10, 20, 30)]}]}
    r = search.result_of(p, minutes_of=lambda mk, lo, hi: {t: v for t, v in minutes.items() if lo <= t < hi}, chain=history.SharedDays(Db(), "NIFTY"))
    assert len(r["tests"]) == 3 and r["days"] == {"from": "2026-12-01", "to": "2026-12-16", "used": r["days"]["used"], "without_price": 0} and len(r["days"]["used"]) == 12
    ir = search.apply(p["ir"], legs(20))
    alone = position.explore({**ir, "market": "nifty"}, ms(1, 0, 0), ms(17, 0, 0), minutes_of=lambda mk, lo, hi: {t: v for t, v in minutes.items() if lo <= t < hi}, chain=history.Chain(Db(), "NIFTY"))
    assert r["tests"][1]["n"] == round(alone["money"]["net_inr"]), "a search gives the money the backtest gives"


# ---- trades that stay open for weeks (owner 28 Dec 2026)

def held(nets: dict[str, float | None], length: int) -> search.Held:
    out = search.Held()
    for d, v in nets.items():
        i = DAYS.index(d)
        out[d] = v
        if v is not None:
            out.at[d] = (i * 10, (i + length) * 10 + 5)
            out.expiry[d] = DAYS[i][:8] + "28"
    return out


def test_a_trade_of_weeks_is_run_from_every_day():
    n = held({d: float(10 ** i) for i, d in enumerate(DAYS[:6])}, 2)  # each stays open over the next two days
    got, fall = search.chains(n, DAYS[:6], 1)
    assert got == {DAYS[0]: 1.0, DAYS[3]: 1000.0} and fall == 0, "one trade at a time, as the backtest"
    got, _ = search.chains(n, DAYS[:6], 3)
    assert sum(got.values()) == pytest.approx((1001 + 10010 + 100100) / 3)
    lose = held(dict(zip(DAYS[:6], (5.0, -9.0, 5.0, 5.0, -4.0, 5.0))), 2)
    assert search.measure(lose, DAYS[:6], 3) == (pytest.approx((10 - 13 + 10) / 3), 13.0), "the worst fall is the worst of any run"
    assert search.measure(held({DAYS[0]: None, DAYS[1]: 4.0}, 2), DAYS[:2], 1) == (4.0, 0.0)


def test_the_worst_fall_counts_an_open_loss_of_a_trade_that_closed_in_profit():
    n = held({DAYS[0]: 10.0, DAYS[3]: 5.0}, 2)
    n.low = {DAYS[0]: -30.0, DAYS[3]: -50.0}
    assert search.measure(n, DAYS[:6], 1) == (15.0, 50.0), "from the best closed result (10) to the least worth on the way (10 - 50)"
    assert search.chains(n, DAYS[:6], 1, way=False)[1] == 0, "a backtest counts closed trades"


def test_the_least_worth_on_the_way_is_the_one_on_the_story():
    pos = {"instrument": "options", "underlying": "nifty", "legs": catalog.template("short_straddle")["legs"]}
    at = lambda d, h, m: int(datetime(2026, 12, d, h, m, tzinfo=history.IST).timestamp() * 1000)  # noqa: E731
    t = {"side": "long", "entry_ms": at(1, 9, 20), "exit_ms": at(1, 15, 15), "exit_kind": "time"}
    check = position._exit_hit
    p, low = search.way_down(pos, t, history.Chain(Db(), "NIFTY"), None)
    full = position.run(pos, t, history.Chain(Db(), "NIFTY"), path=True)
    assert p == {k: v for k, v in full.items() if k != "path"} and position._exit_hit is check
    assert low == pytest.approx(min(x["net_inr"] for x in full["path"][1:]), abs=5)


def test_a_better_try_that_turns_up_late_gets_its_neighbours():
    alone, mixed = (20, 60, 30, 15, 10, 10, 10), (20, 60, 40, 30, 110, 130, 110)  # a pays most at 5, but only once b is changed

    def price(irs, lo, hi, tell=None):
        return [{d: 100 + (mixed if v["b"] else alone)[v["a"]] + (0, -90, -90, 40)[v["b"]] + 100 * math.sin(i * 1.3) for i, d in enumerate(DAYS) if lo <= search._ms(d) < hi}
                for v in (ir["day_limits"] for ir in irs)]
    p = plan([setting("a", 7, 0), setting("b", 4, 0)])
    p["rounds"] = {**p["rounds"], "mix": 4, "near": 2}
    r = search.Search(p, price, MOVES).go()
    assert dict(r["tests"][r["winner"]]["c"]) == {"a": 5, "b": 3}


def test_a_search_on_trades_of_weeks_finds_the_planted_value():
    def price(irs, lo, hi, tell=None):
        return [held({d: 300 - 150 * abs(ir["day_limits"]["a"] - 3) + 260 * math.sin(i * 1.3 + ir["day_limits"]["a"] * 0) for i, d in enumerate(DAYS)
                      if lo <= search._ms(d) < hi}, 9) for ir in irs]
    r = search.Search(plan([setting("a", 7, 6), setting("b", 3, 1)]), price, MOVES).go()
    assert dict(r["tests"][r["winner"]]["c"]) == {"a": 3} and r["held"] == {"begins": 10, "expiries": 5} and r["big"] is None and r["exam"]["tries"][0][2]
    assert sum(b for _, b in r["learn"]) == pytest.approx(r["tests"][r["winner"]]["n"], abs=len(r["learn"]) / 2)
    first = search.measure(price([{"day_limits": {"a": 6, "b": 1}}], search._ms(DAYS[0]), search._ms(DAYS[90]))[0], DAYS[:90])
    assert r["own"]["net"] == round(first[0]), "its own backtest: begun on the first day"


def test_a_chart_rule_is_priced_from_its_own_trades_in_its_money():
    """Chart rules (30 Dec 2026, owner: "Find better version is not ready" for video rules): a test's money by day = R after the
    bench's fees x the rule's risk a trade (How much); no money settings = R."""
    from bots.tradegenome_sentinel.tests.test_sentinel_marks import MIN, _sweep_rule, ms
    from bots.tradegenome_sentinel.strategies import bench
    f, t0 = {}, ms(2026, 1, 13, 19)
    for k in range(240):
        f[t0 + k * MIN] = (3712.0, 3713.0, 3711.0, 3712.0)
    f[t0 + 30 * MIN] = (3745.0, 3751.0, 3744.0, 3746.0)  # the sweep of 3750 → sell
    f[t0 + 120 * MIN] = (3701.0, 3702.0, 3690.0, 3695.0)  # the target is reached
    rule = _sweep_rule(["round:50"])
    p = search.ChartPrices("xau", f)
    r_only = p([rule], t0 - 3_600_000, t0 + 300 * MIN)[0]
    money = p([{**rule, "money": {"wallet": "inr", "size": {"mode": "fixed", "value": 500}, "leverage": 1}}], t0 - 3_600_000, t0 + 300 * MIN)[0]
    (day, r), = r_only.items()
    assert day == "2026-01-14" and money == {day: pytest.approx(r * 500)}  # 19:30 New York = 06:00 IST the next day
    t = bench.priced(__import__("bots.tradegenome_sentinel.strategies.ir_eval", fromlist=["x"]).past_ir(rule, f, since_ms=t0 - 3_600_000)["setups"], "xau", minutes=f, ir=rule)
    assert r == pytest.approx(t[0]["r"]) and len(p.of(rule, t0 - 3_600_000)) == 1


def test_a_chart_winner_needs_enough_trades_and_must_beat_random_entries():
    """The two chart checks: fewer than min_trades trades leaves at check 1 ("few"); not clearly above random entries with
    the same stop and target, the bar raised for the number of tests, leaves at check 3 ("random")."""
    class Fake(search.ChartPrices):
        def __init__(self, n):
            self.market, self.minutes, self.n = "xau", {}, n

        def of(self, ir, lo):
            return [{"r": 1.0}] * self.n

    s = search.Search(plan([setting("a", 2, 0)]), lambda *a, **k: None, MOVES)
    s.lo, s.tests = 0, [{"c": {"a": 1}, "r": 1, "days": {}, "net": 50.0, "fall": 1.0}] * 20  # 20 tests made: the bar is raised
    s.net0, s.fall0, s.out, s.days, s.base, s.moves = 0.0, 5.0, set(), [], {}, {}
    s.beside = lambda i: []
    s.price = Fake(10)
    assert s.why_out(0) == (1, "few")
    s.price = Fake(40)
    s.luck = lambda ts: 1.0
    assert s.need_z() == pytest.approx(__import__("statistics").NormalDist().inv_cdf(1 - 0.05 / 20)) and s.why_out(0) == (3, "random")
    s.luck = lambda ts: 9.0
    assert s.why_out(0) != (3, "random")


def test_more_profit_per_rupee_of_fall_beats_and_a_choice_has_no_neighbours():
    """Owner 1 Jan 2027 ("every strategy can not pass … work like a data scientist"): a version that earns far more with a
    slightly bigger worst fall is better (profit per rupee of fall); and a choice (break or bounce, a session) is not a dial, so
    the other choices losing is not the luck check's "neighbours lose"."""
    s = search.Search(plan([setting("a", 4, 0, name="a"), {**setting("k", 4, 0), "choice": True}]), pricer(lambda v, i, h: 100.0), MOVES)
    s.net0, s.fall0, s.out = -9_811.0, 29_475.0, set()
    s.tests = [{"net": 120_000.0, "fall": 37_000.0, "c": {"k": 2}}, {"net": 5_000.0, "fall": 40_000.0, "c": {"k": 1}}, {"net": -100.0, "fall": 50_000.0, "c": {"k": 3}}]
    assert s.beats(0) and s.beats(1) and not s.beats(2)
    s.net0, s.fall0 = 50_000.0, 10_000.0  # a profitable base: a bigger fall must pay for itself
    assert not s.beats(1) and s.beats(0) is (120_000 / 37_000 > 5.0)
    assert s.dial("a") and not s.dial("k")
    assert s.beside(0) == [] and s.beside(0) == [c for c in s.beside(0) if "a" in c]


def test_a_winner_must_beat_the_best_try_of_every_world_with_no_edge():
    """search-luck-1 (owner 1 Jan 2027, "work like a data scientist"): the same search on price worlds with no edge, each in its
    own process; the winner must have earned more than the best try of each, else it is luck. A world as good ends it early."""
    seen = []

    def world(nets):
        it = iter(nets)
        return lambda plan, seed: seen.append(seed) or next(it)
    res = {"winner": 0, "tests": [{"n": 100.0, "w": ""}]}
    got = search.luck_check(res, {"checks": {"luck_worlds": 4}}, {}, "xau", {}, 0, 1, world=world([50.0, 80.0, 120.0, 60.0]))
    assert got["winner"] is None and got["tests"][0]["w"] == "luck" and got["luck"] == {"best": 100, "worlds": [50, 80, 120], "of": 4}
    assert seen == [1000, 1001, 1002]
    ok = search.luck_check(res, {"checks": {"luck_worlds": 2}}, {}, "xau", {}, 0, 1, world=world([50.0, 80.0]))
    assert ok["winner"] == 0 and ok["luck"]["worlds"] == [50, 80]
    assert search.luck_check({"winner": None, "tests": []}, {"checks": {"luck_worlds": 4}}, {}, "xau", {}, 0, 1, world=world([])) == {"winner": None, "tests": []}


def test_a_luck_world_keeps_each_minutes_clock_and_is_the_same_for_a_seed():
    from bots.tradegenome_sentinel.strategies import bench
    m = {t * 60_000: (100.0 + t, 101.0 + t, 99.0 + t, 100.5 + t) for t in range(3000)}
    a, b = bench.luck_minutes(m, 3), bench.luck_minutes(m, 3)
    assert a == b and a != bench.luck_minutes(m, 4) and sorted(a) == sorted(m)
    assert all(a[t][0] == a[t - 60_000][3] for t in list(a)[1:50])  # chained from the last close
