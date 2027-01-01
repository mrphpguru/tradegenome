"""Find a better version (mockup 129, owner 26 Dec 2026): tests many combinations of one rule's settings and keeps only
what does not look like luck. Laravel's SearchSpace says which settings and values may be tried (config/strategy_search.json)
and queues a search; the public-lab job runs it like a test: its own low-priority process, capped in memory and time.

Learning days (from the rule's first priced day to where the sealed months begin), money after costs:
  1. one change at a time: every value alone, the rest as in the rule. Shows which settings matter.
  2. mix only what mattered: new combinations of those settings.
  3. small steps around the best: its neighbours, value by value.
"Best" = most profit for the smallest worst fall (net - worst fall). Then four checks, in this order (`k` = the check a
test went out at, 9 = the winner, 5 = passed too but another one ranks higher):
  1. more profit AND a smaller worst fall than the rule (clearly, when the rule itself came out of a search on these days);
  2. the neighbours of every changed setting earn too (a safe zone, not one lucky number);
  3. it earns in most months, on calm days and on big-move days;
  4. the final exam: the best three once on the sealed months. An exam works once, so a later search on the same strategy
     gets no exam here (plan.exam is null) and its winner is examined on new days, on paper.
Every number compares the same days: those on which every counted test could be priced.

A trade held for weeks (owner 28 Dec 2026: "I am doing manual optimization why not algo do it") gives only a few results, one
after the other, and which ones depends on the day the first began. So every day's trade is priced (`Held`), and a test is run
from each of the first `begins` days: its profit is the average of these runs, its worst fall the worst of any, counted
while a trade is open too (`Held.low`): a sold option may be deep in loss for days and still close in profit. The runs share
the same few expiries, so step 3 asks for most expiries instead of most months; calm and big days say nothing about a trade of weeks.

    python -m bots.tradegenome_sentinel.publiclab search <plan json>    (the child process; the job starts it)
"""
from __future__ import annotations

import copy
import itertools
import json
import time
from datetime import datetime
from pathlib import Path

from bots.tradegenome_sentinel.publiclab import publish

FOLDER = publish.REPO / "storage" / "bot-sentinel" / "strategy-searches"
MAX_MEMORY_MB = 1500
MAX_MINUTES = 240  # a winner's luck test: up to 19 worlds of about 6 minutes each
STALE_MINUTES = 270


class Stopped(Exception):
    """The owner pressed Stop."""


def artisan(*args: str) -> list[dict]:
    from bots.tradegenome_sentinel.publiclab import draft
    return draft.artisan("strategy:searches", *args)


# ---- one combination as a rule (Laravel SearchSpace::apply makes the same rule: contracts/samples/strategy_search_ops.json)

def apply(ir: dict, ops: list[dict]) -> dict:
    ir = copy.deepcopy(ir)
    for op in ops:
        *path, last = op["at"]
        ref = ir
        for k in path:
            ref = ref[k] if isinstance(ref, list) else ref.setdefault(k, {})
        if op.get("cut"):
            ref.pop(last, None)
        elif "add" in op:
            ref[last] = [*ref[last], *copy.deepcopy(op["add"])]
        elif "by" in op:
            ref[last] = [x for x in ref.get(last) or [] if x.get(op["by"]) != op["id"]] + ([copy.deepcopy(op["set"])] if op["set"] is not None else [])
        else:
            ref[last] = copy.deepcopy(op["set"])
    if not ir.get("day_limits"):
        ir.pop("day_limits", None)
    for lg in (ir.get("position") or {}).get("legs") or []:
        rule = lg.get("exit") or {}
        if not rule.get("stop") and not rule.get("trail"):
            rule["then"] = "stay"
            rule.pop("again", None)
        if set(rule) == {"then"}:
            lg.pop("exit", None)
        else:
            lg["exit"] = {"then": "stay", **rule}
    return ir


def key_of(ir: dict) -> str:
    return json.dumps(ir, sort_keys=True)


def same_key(ir: dict) -> str:
    """A rule's key without what does not trade (names, the order of its money exits, 34 against 34.0): is it the same rule?"""
    def plain(v):
        if isinstance(v, dict):
            return {k: plain(x) for k, x in v.items() if k not in ("name", "key", "source", "market", "template", "ir_version", "vocabulary_version")}
        if isinstance(v, list):
            return [plain(x) for x in v]
        return float(v) if isinstance(v, int) and not isinstance(v, bool) else v
    out = plain(ir)
    pos = out.get("position") or {}
    if pos.get("exits"):
        pos["exits"] = sorted(pos["exits"], key=lambda x: str(x.get("kind")))
    return key_of(out)


# ---- the money of many rules, day by day

class Held(dict):
    """{start day: net} of a rule whose trades stay open for weeks, every day's trade priced as if no other was open."""

    def __init__(self):
        super().__init__()
        self.at: dict[str, tuple[int, int]] = {}  # start day -> (opened ms, closed ms)
        self.expiry: dict[str, str] = {}  # start day -> the expiry it held
        self.low: dict[str, float] = {}  # start day -> the least it was worth on the way, after costs


def chains(n: Held, days: list[str], begins: int, way: bool = True) -> tuple[dict[str, float], float]:
    """The rule run one trade at a time from each of the first `begins` days: ({day: its net x the share of the runs that
    traded it}, the worst fall of any run: from its best closed result to its least worth on the way; way=False: closed
    results only, as a backtest counts it)."""
    on = [d for d in days if d in n and n[d] is not None]
    first, got, worst = on[:max(1, begins)], {}, 0.0
    for i in range(len(first)):
        run = peak = 0.0
        free = -1
        for d in on[i:]:
            if n.at[d][0] <= free:
                continue
            free = n.at[d][1]
            if way:
                worst = max(worst, peak - run - n.low.get(d, 0.0))
            run += n[d]
            peak = max(peak, run)
            worst = max(worst, peak - run)
            got[d] = got.get(d, 0.0) + n[d] / len(first)
    return got, worst


def way_down(pos: dict, t: dict, chain, broker: str | None) -> tuple[dict, float]:
    """(position.run, the least the trade was worth at any price it checked, after its costs). Read where run checks its money
    exits: run's own `path` works out the charges of every minute, which makes a search four times slower. For the search's own
    process only (one search, one thread)."""
    from bots.tradegenome_sentinel.options import position
    check, low = position._exit_hit, [0.0]

    def look(exits, pnl, *a):
        low[0] = min(low[0], pnl)
        return check(exits, pnl, *a)
    position._exit_hit = look
    try:
        p = position.run(pos, t, chain, broker)
    finally:
        position._exit_hit = check
    return p, low[0] - (p.get("charges_inr") or 0.0)


class Prices:
    """Prices rules on one market's minutes and stored chain: every day is read once for a whole batch of rules."""

    def __init__(self, market: str, minutes: dict, chain, broker: str | None = None):
        from bots.tradegenome_sentinel.strategies import features
        self.market, self.minutes, self.chain, self.broker = market, minutes, chain, broker
        self.store = features.Store(minutes)
        self._starts: dict[str, list[dict]] = {}

    def starts(self, ir: dict, lo: int, hi: int) -> list[dict]:
        """The chart trades of a rule; rules that differ only in their legs and money exits share them."""
        from bots.tradegenome_sentinel.options import catalog
        from bots.tradegenome_sentinel.strategies import ir_eval
        pos = ir["position"]
        k = key_of({**{x: v for x, v in ir.items() if x != "position"}, "fixed": catalog.fixed_legs(pos), "at": [lo, hi]})
        if k not in self._starts:
            rows = ir_eval.past_ir(ir, self.minutes, since_ms=lo, positions=True, store=self.store, expiries=getattr(self.chain, "expiries", None))["setups"]
            self._starts[k] = [{x: r.get(x) for x in ("side", "entry_ms", "exit_ms", "exit_kind", "status")} for r in rows
                               if r.get("entry_ms") and r.get("status") != "pending" and lo <= r["entry_ms"] and r.get("exit_ms") and r["exit_ms"] <= hi]
        return self._starts[k]

    def __call__(self, irs: list[dict], lo: int, hi: int, tell=None) -> list[dict[str, float | None]]:
        """Each rule's net ₹ after costs by IST day; None = a trade that day could not be priced.
        tell(share, day, the nets so far)."""
        from bots.tradegenome_sentinel.options import history, position
        per: dict[str, list[tuple[int, dict]]] = {}
        for i, ir in enumerate(irs):
            for t in self.starts(ir, lo, hi):
                per.setdefault(history.ist_day(t["entry_ms"]).isoformat(), []).append((i, t))
        from bots.tradegenome_sentinel.strategies import ir_eval
        out: list[dict[str, float | None]] = [Held() if ir_eval.long_trade(ir) else {} for ir in irs]
        for n, day in enumerate(sorted(per)):
            if tell:
                tell(n / len(per), day, out)
            for i, t in per[day]:
                held = isinstance(out[i], Held)
                if held and day in out[i]:  # one start a day
                    continue
                p, low = way_down(irs[i]["position"], t, self.chain, self.broker) if held else (position.run(irs[i]["position"], t, self.chain, self.broker), 0.0)
                if held and p.get("opened"):
                    out[i].at[day] = (t["entry_ms"], p.get("exit_ms") or t["exit_ms"])
                    out[i].expiry[day] = min(lg["expiry"] for lg in p["legs"])
                    out[i].low[day] = low
                net = p["net_inr"] if p.get("opened") and p.get("status") in ("win", "loss") else None
                out[i][day] = None if net is None or out[i].get(day, 0.0) is None else out[i].get(day, 0.0) + net
        return out


class ChartPrices:
    """A chart rule (crypto perpetuals, a future's chart; every rule read from a video): each test's own trades from the
    engine, the bench's fees and slippage (bench.priced), money = R after costs x the rule's risk a trade (How much;
    perp_rules.risk_of), by IST day. Owner 30 Dec 2026: "Find better version is not ready" for video rules. `trades`
    keeps each test's trades for the chart-only checks (enough trades, beats random entries)."""

    def __init__(self, market: str, minutes: dict):
        from bots.tradegenome_sentinel.strategies import features
        self.market, self.minutes = market, minutes
        self.store = features.Store(minutes)
        self.trades: dict[str, list[dict]] = {}

    def __call__(self, irs: list[dict], lo: int, hi: int, tell=None) -> list[dict[str, float | None]]:
        from bots.tradegenome_sentinel import perp_rules
        from bots.tradegenome_sentinel.options import history
        from bots.tradegenome_sentinel.strategies import bench, ir_eval
        out = []
        for n, ir in enumerate(irs):
            if tell:
                tell(n / max(1, len(irs)), None, out)
            risk = perp_rules.risk_of(ir.get("money"))[0] if ir.get("money") else 1.0  # as TestRunTrades::byDay: money, else R
            rows = ir_eval.past_ir(ir, self.minutes, since_ms=lo, store=self.store)["setups"]
            ts = [t for t in bench.priced(rows, self.market, minutes=self.minutes, ir=ir) if lo <= t["entry_ms"] and t["exit_ms"] <= hi]
            self.trades[key_of(ir) + f"|{lo}"] = ts
            days: dict[str, float | None] = {}
            for t in ts:
                d = history.ist_day(t["entry_ms"]).isoformat()
                days[d] = (days.get(d) or 0.0) + t["r"] * risk
            out.append(days)
        return out

    def of(self, ir: dict, lo: int) -> list[dict]:
        return self.trades.get(key_of(ir) + f"|{lo}", [])


# ---- the days and what a test did on them

def shared(base: dict, nets: list[dict], days: list[str], keep: float) -> tuple[list[str], set[int]]:
    """(the days every counted test has a price for, the tests left out). The rule's own days without a price are gone for
    all; a test that would leave fewer than `keep` of them is left out instead."""
    own = [d for d in days if base.get(d, 0.0) is not None]
    gone: set[str] = set()
    out: set[int] = set()
    miss = {i: {d for d in own if n.get(d, 0.0) is None} for i, n in enumerate(nets)}
    for i in sorted(miss, key=lambda i: (len(miss[i]), i)):
        if len(own) - len(gone | miss[i]) >= keep * len(own):
            gone |= miss[i]
        else:
            out.add(i)
    return [d for d in own if d not in gone], out


def measure(nets: dict, days: list[str], begins: int = 1) -> tuple[float, float]:
    """(net, worst fall as a positive number) over these days; a day without a trade counts 0. begins: see chains."""
    if isinstance(nets, Held):
        got, worst = chains(nets, days, begins)
        return sum(got.values()), worst
    run = peak = fall = 0.0
    for d in days:
        run += nets.get(d) or 0.0
        peak = max(peak, run)
        fall = max(fall, peak - run)
    return run, fall


def big_days(days: list[str], moves: dict, share: float) -> set[str] | None:
    """The share of the days on which the market moved most (Laravel VersionComparison::bigDays); None: a move is not known."""
    if len(days) < 9 or any(d not in moves for d in days):
        return None
    return set(sorted(days, key=lambda d: -abs(moves[d]))[:round(len(days) * share)])


def by_month(nets: dict, days: list[str], begins: int = 1) -> list[list]:
    """[[month, net, days], …]; trades held for weeks go to the month of their expiry."""
    if isinstance(nets, Held):
        got, _ = chains(nets, days, begins)
        of = lambda d: nets.expiry[d][:7]  # noqa: E731
        return [[m, round(sum(got.get(d, 0.0) for d in g)), len(g)] for m, g in ((m, list(g)) for m, g in itertools.groupby(sorted((d for d in days if d in nets.expiry), key=of), key=of))]
    return [[m, round(sum(nets.get(d) or 0.0 for d in g)), len(g)] for m, g in ((m, list(g)) for m, g in itertools.groupby(days, key=lambda d: d[:7]))]


# ---- the search

class Search:
    """price(irs, lo, hi, tell) -> each rule's {day: net}; everything else is worked out here, so tests hand in their own."""

    def __init__(self, plan: dict, price, moves: dict, tell=None, stopped=None):
        self.p, self.price, self.moves = plan, price, moves
        self.tell, self.stopped = tell or (lambda **k: None), stopped or (lambda: False)
        self.sets = {s["id"]: s for s in plan["settings"]}
        self.ids = [s["id"] for s in plan["settings"] if s["chosen"]]
        self.failed = {same_key(ir) for ir in plan.get("failed") or []}  # rules that sat the exam before and failed
        self.tests: list[dict] = []  # {"c": {setting: place of its value}, "r": round, "days": {day: net}}
        self.seen: dict[str, int] = {}
        self.clash = {(a, x, b, y) for a, x, b, y in plan.get("clashes") or []} | {(b, y, a, x) for a, x, b, y in plan.get("clashes") or []}
        self.plan_n = [0, 0, 0]
        self.begins = 1
        self._luck: dict = {}

    # -- making and running tests
    def rule(self, c: dict) -> dict:
        return apply(self.p["ir"], [op for s in self.p["settings"] if s["id"] in c for op in s["values"][c[s["id"]]]["ops"]])

    def clean(self, c: dict) -> dict:
        """Without the values the rule has anyway."""
        return {k: v for k, v in c.items() if v is not None and v != self.sets[k]["at"]}

    def find(self, c: dict) -> int | None:
        """The test of this combination (-1 = the rule itself), None when it was not made."""
        return self.seen.get(key_of(self.rule(self.clean(c))))

    def fresh(self, cs: list[dict]) -> list[dict]:
        """The combinations not tested yet, each once, without pairs the blocks refuse."""
        out, keys = [], set()
        for c in map(self.clean, cs):
            if any((a, c[a], b, c[b]) in self.clash for a, b in itertools.combinations(c, 2)):
                continue
            k = key_of(self.rule(c))
            if k not in self.seen and k not in keys:
                keys.add(k)
                out.append(c)
        return out

    def run(self, cs: list[dict], rnd: int) -> None:
        n = self.p["rounds"]["batch"]
        for i in range(0, len(cs), n):
            part = cs[i:i + n]
            now = [self.words(c) for c in part]

            def tell(share, day, _=None):
                if self.stopped():
                    raise Stopped
                self.tell(phase="learn", round=rnd, plan=self.plan_n, now=now, share=round(share, 3), day=day, done=len(self.tests))
            tell(0.0, None)
            irs = [self.rule(c) for c in part]
            for c, ir, days in zip(part, irs, self.price(irs, self.lo, self.hi, tell)):
                self.seen[key_of(ir)] = len(self.tests)
                self.tests.append({"c": c, "r": rnd, "days": days})
            self.score()
            self.tell(force=True, done=len(self.tests), share=0, dots=[[round(t["fall"]), round(t["net"])] for t in self.tests])

    def words(self, c: dict) -> dict:
        return {k: self.sets[k]["values"][v]["label"] for k, v in c.items()}

    # -- judging
    def score(self) -> None:
        self.days, self.out = shared(self.base, [t["days"] for t in self.tests], self.all_days, self.p["checks"]["keep_days"])
        self.net0, self.fall0 = measure(self.base, self.days, self.begins)
        for t in self.tests:
            t["net"], t["fall"] = measure(t["days"], self.days, self.begins)

    def each(self, nets: dict, days: list[str]) -> dict:
        """What each day adds to the net of these days."""
        return chains(nets, days, self.begins)[0] if isinstance(nets, Held) else nets

    def big(self, days: list[str]) -> set[str] | None:
        return None if isinstance(self.base, Held) else big_days(days, self.moves, self.p["checks"]["big_share"])

    def rank(self, t: dict) -> float:
        return t["net"] - t["fall"]

    def beats(self, i: int) -> bool:
        t = self.tests[i]
        edge = self.p["checks"]["clearly_better"] * max(abs(self.net0), self.fall0) if self.p.get("further") else 0.0
        if i in self.out or t["net"] <= self.net0 + edge:
            return False
        if t["fall"] < self.fall0 or t["fall"] == self.fall0 == 0:
            return True
        # owner 1 Jan 2027 ("every strategy can not pass … work like a data scientist"): a bigger worst fall may still be the
        # better bet when it buys more profit per rupee of fall (return over worst fall); a losing base's ratio is below any profit
        ratio = lambda n, f: n / f if f > 0 else (float("inf") if n > 0 else 0.0)  # noqa: E731
        return t["net"] > 0 and ratio(t["net"], t["fall"]) > max(ratio(self.net0, self.fall0), 0.0)

    def dial(self, k: str) -> bool:
        """A setting with steps (a target in R, minutes): its neighbours tell skill from luck. A choice (break or bounce, a
        session, a kind of stop) has no neighbours (owner 1 Jan 2027: the luck check took the other choices for neighbours)."""
        return len(self.sets[k]["values"]) > 2 and not self.sets[k].get("choice")

    def may(self, k: str) -> list[int]:
        """The values of a setting this search may use, in their order: the chosen ones and the rule's own."""
        return sorted({*self.sets[k]["chosen"], *([] if self.sets[k]["at"] is None else [self.sets[k]["at"]])})

    def beside(self, i: int) -> list[dict]:
        """One step to each side, for every changed setting that has steps; a switch has none."""
        c, out = self.tests[i]["c"], []
        for k, v in c.items():
            if self.dial(k):
                vs = self.may(k)
                n = vs.index(v)
                out += [{**c, k: vs[w]} for w in (n - 1, n + 1) if 0 <= w < len(vs)]
        return out

    def around(self, i: int) -> list[dict]:
        """One step in every setting this search may use, also those the test left alone: together they may matter after all."""
        c, out = self.tests[i]["c"], self.beside(i)
        for k in self.ids:
            if k not in c and self.sets[k]["at"] is not None:
                vs = self.may(k)
                n = vs.index(self.sets[k]["at"])
                out += [{**c, k: vs[w]} for w in (n - 1, n + 1) if 0 <= w < len(vs)]
        return out

    def line(self, i: int) -> list[dict]:
        """Every value of each changed setting, the rest as in this test."""
        c = self.tests[i]["c"]
        return [{**c, k: w} for k in c for w in self.may(k)]

    def why_out(self, i: int) -> tuple[int, str]:
        """(check it went out at, why); (4, "") = passed the first three."""
        if i in self.out:
            return 1, "prices"
        if not self.beats(i):
            return 1, "better"
        t = self.tests[i]
        chart = isinstance(self.price, ChartPrices)
        if chart and len(self.price.of(self.rule(t["c"]), self.lo)) < self.p["checks"].get("min_trades", 30):
            return 1, "few"  # chart rules (30 Dec 2026): a handful of trades proves nothing
        got = [(c, self.find(c)) for c in self.beside(i)]
        if t["net"] <= 0 or any(j is not None and j >= 0 and j not in self.out and self.tests[j]["net"] <= 0 for _, j in got) \
                or any(j == -1 and self.net0 <= 0 for _, j in got):
            return 2, "near"
        steps = [k for k in t["c"] if self.dial(k)]
        if any(not any(j is not None and j not in self.out and c.get(k) != t["c"][k] for c, j in got) for k in steps):
            return 2, "unlooked"
        months = [n for _, n, d in by_month(t["days"], self.days, self.begins) if d >= self.p["checks"]["month_days"]]
        if months and sum(n > 0 for n in months) * 2 <= len(months):
            return 3, "expiries" if isinstance(self.base, Held) else "months"
        if chart and self.luck(self.price.of(self.rule(t["c"]), self.lo)) < self.need_z():
            return 3, "random"  # not clearly above random entries with the same stop, target and hold, tries counted
        big = self.big(self.days)
        if big is not None:
            on = sum(t["days"].get(d) or 0.0 for d in big)
            if on <= 0:
                return 3, "big"
            if t["net"] - on <= 0:
                return 3, "calm"
        if self.failed and same_key(self.rule(t["c"])) in self.failed:
            return 3, "failed"
        return 4, ""

    def luck(self, ts: list[dict]) -> float:
        """How far above random entries (same stop, target, hold and fees: bench.random_runs) these trades are, in standard
        deviations of the random runs' results."""
        import statistics
        from bots.tradegenome_sentinel.strategies import bench
        k = id(ts)
        if k not in self._luck:
            rnd = bench.random_runs(ts, {m: v for m, v in self.price.minutes.items() if self.lo <= m < self.hi}, self.price.market,
                                    runs=int(self.p["checks"].get("random_runs", 300)))
            sd = statistics.pstdev(rnd) or 1e-9
            self._luck[k] = (sum(t["r"] for t in ts) - statistics.mean(rnd)) / sd
        return self._luck[k]

    def need_z(self) -> float:
        """The bar against luck, raised for every test made (5 % for the whole search: 0.05 / tests)."""
        import statistics
        return statistics.NormalDist().inv_cdf(1 - 0.05 / max(1, len(self.tests)))

    def order(self, idx) -> list[int]:
        return sorted(idx, key=lambda i: (-self.rank(self.tests[i]), i))

    # -- the three rounds
    def matters(self) -> list[str]:
        """The settings that moved the result, best first: how far their values lie apart, and what the best one adds."""
        base, info = self.net0 - self.fall0, {}
        for k in self.ids:
            u = [self.rank(t) for i, t in enumerate(self.tests) if t["r"] == 1 and set(t["c"]) == {k} and i not in self.out]
            if u:
                info[k] = (max([base, *u]) - min([base, *u]), max(u) - base)
        top = max((s for s, _ in info.values()), default=0.0)
        self.flat = [k for k in self.ids if k not in info or info[k][0] < self.p["rounds"]["matters"] * top]
        keep = [k for k in info if k not in self.flat]
        return sorted(keep, key=lambda k: (-info[k][1], -info[k][0]))[:self.p["rounds"]["mix_settings"]]

    def mix(self) -> list[dict]:
        ks = self.matters()
        if len(ks) < 2:
            return []
        worth = {}
        for k in ks:
            one = {v: self.find({k: v}) for v in self.sets[k]["chosen"]}
            worth[k] = {v: self.rank(self.tests[j]) for v, j in one.items() if j is not None and j >= 0 and j not in self.out}
            worth[k][None] = self.net0 - self.fall0  # as in the rule
        size = lambda: len(list(itertools.product(*worth.values())))  # noqa: E731
        while size() > self.p["rounds"]["mix"]:
            k = max(ks, key=lambda k: len(worth[k]))
            worth[k].pop(min((v for v in worth[k] if v is not None), key=lambda v: worth[k][v]))
        return self.fresh([dict(zip(worth, vs)) for vs in itertools.product(*worth.values())])[:self.p["rounds"]["mix"]]

    def near(self, room: int) -> list[dict]:
        """The next small steps: around the best ones that beat the rule (none does: around the best try)."""
        good = self.order(i for i in range(len(self.tests)) if self.beats(i) and self.tests[i]["net"] > 0)
        good = good or self.order(i for i in range(len(self.tests)) if i not in self.out)[:1]
        want = self.around(good[0]) if good else []
        for i in good:
            want += self.beside(i)
            if len(new := self.fresh(want)) >= room:
                return new[:room]
        return self.fresh(want)

    def learn(self) -> None:
        r = self.p["rounds"]
        one = self.fresh([{k: v} for k in self.ids for v in self.sets[k]["chosen"]])
        most = 1
        for n in sorted((len(set(self.sets[k]["chosen"]) | {self.sets[k]["at"]}) for k in self.ids), reverse=True)[:r["mix_settings"]]:
            most *= n
        self.plan_n = [len(one), min(r["mix"], most) if len(self.ids) > 1 else 0, r["near"]]
        self.run(one, 1)
        mix = self.mix()
        self.plan_n[1] = len(mix)
        self.run(mix, 2)
        left = r["near"]
        while left and (new := self.near(min(left, r["batch"]))):
            self.run(new, 3)
            left -= len(new)
        for _ in range(8):  # the whole line of each changed setting for the ones that count: the page draws it
            pick = self.order(i for i in range(len(self.tests)) if self.why_out(i)[0] == 4)[:self.p["checks"]["exam_tries"]] or [self.best()]
            new = self.fresh([c for i in pick for c in self.line(i)])
            late = [i for i in range(len(self.tests)) if self.why_out(i)[1] == "unlooked" and self.rank(self.tests[i]) > self.rank(self.tests[pick[0]])]
            if not new and late:  # a better one turned up on the way: its neighbours decide
                new = self.fresh(self.beside(self.order(late)[0]))
            if not new:
                break
            self.plan_n[2] = max(self.plan_n[2], sum(t["r"] == 3 for t in self.tests) + len(new))
            self.run(new, 3)
        self.plan_n[2] = sum(t["r"] == 3 for t in self.tests)

    def best(self) -> int:
        """The best try of all, also when none survived: one that beats the rule first."""
        every = [i for i in range(len(self.tests)) if i not in self.out]
        return self.order([i for i in every if self.beats(i)] or every)[0]

    # -- the final exam
    def exam(self, tops: list[int]) -> dict | None:
        x = self.p.get("exam")
        if not x or not tops:
            return None
        lo, hi = _ms(x["from"]), _ms(x["to"], 1)
        from bots.tradegenome_sentinel.strategies import exam_guard
        exam_guard.audit("search", "scored", lo, hi, tries=len(tops))  # split-guard-1: the one-time exam is the search's to read

        def tell(share, day, _=None):
            if self.stopped():
                raise Stopped
            self.tell(phase="exam", share=round(share, 3), day=day)
        nets = self.price([self.p["ir"], *(self.rule(self.tests[i]["c"]) for i in tops)], lo, hi, tell)
        days = [d for d in sorted(self.moves) if x["from"] <= d <= x["to"] and all(n.get(d, 0.0) is not None for n in nets)]
        if len(days) < self.p["checks"]["exam_days"]:
            return {"days": days, "nets": nets, "short": True}
        base = measure(nets[0], days, self.begins)[0]
        return {"days": days, "nets": nets, "base": base, "tries": [[i, round(m := measure(n, days, self.begins)[0]), m > 0 and m > base] for i, n in zip(tops, nets[1:])]}

    def go(self) -> dict:
        t0 = time.monotonic()
        learn = self.p["learn"]
        self.lo, self.hi = _ms(learn["from"]), _ms(learn["to"], 1)
        self.all_days = [d for d in sorted(self.moves) if learn["from"] <= d <= learn["to"]]
        self.tell(phase="base", share=0, force=True)

        def tell(share, day, nets=None):  # the first look at these days is the slowest part: the page shows each one
            if self.stopped():
                raise Stopped
            self.tell(phase="base", share=round(share, 3), day=day, trades=[[d, round(v)] for d, v in nets[0].items() if v is not None] if nets else [])
        self.base = self.price([self.p["ir"]], self.lo, self.hi, tell)[0]
        if isinstance(self.base, Held):  # only a day whose trade could close before the hidden months is a day to begin on
            self.all_days = [d for d in self.all_days if d in self.base]
            opened = [self.base.at[d] for d in self.all_days if d in self.base.at]
            self.begins = max(1, min(len(opened) // 2, max((sum(a <= b[0] <= z for b in opened) for a, z in opened), default=1)))
        self.seen[key_of(self.rule({}))] = -1
        self.score()
        need = self.p["checks"]["min_days"]
        if len(self.days) < need:
            raise SystemExit(f"Only {len(self.days)} days have prices for this rule, and a search needs {need}.")
        self.learn()
        if not self.tests:
            raise SystemExit("There was nothing to try: every value chosen gives the same rule.")
        self.tell(phase="check", force=True)
        for i, t in enumerate(self.tests):
            t["k"], t["w"] = self.why_out(i)
        alive = self.order(i for i, t in enumerate(self.tests) if t["k"] == 4)
        tops = alive[:self.p["checks"]["exam_tries"]]
        for i in alive[len(tops):]:
            self.tests[i]["w"] = "later"
        ex = self.exam(tops)
        winner = None
        if ex and "tries" in ex:
            for i, _, ok in ex["tries"]:
                if not ok:
                    self.tests[i]["w"] = "exam"
                elif winner is None:
                    winner = i
                else:
                    self.tests[i].update(k=5, w="also")
        elif tops:  # no hidden days left: the exam is ahead, on paper
            winner = tops[0]
            for i in tops[1:]:
                self.tests[i]["w"] = "also"
        if winner is not None:
            self.tests[winner].update(k=9, w="")
        return self.report(winner, ex, time.monotonic() - t0)

    def report(self, winner: int | None, ex: dict | None, seconds: float) -> dict:
        i = self.best() if winner is None else winner
        t, d = self.tests[i], self.days
        big = self.big(d)
        on = None if big is None else sum(t["days"].get(x) or 0.0 for x in big)
        lines = []
        for k in t["c"]:
            js = [self.find({**t["c"], k: w}) for w in range(len(self.sets[k]["values"]))]
            nets = [None if j is None or j in self.out else round(self.net0 if j == -1 else self.tests[j]["net"]) for j in js]
            a = b = t["c"][k]
            for step, side in ((-1, range(a - 1, -1, -1)), (1, range(b + 1, len(nets)))):
                for w in side:  # a value that was not tested is passed over, a losing one ends the zone
                    if nets[w] is not None and nets[w] <= 0:
                        break
                    if nets[w] is not None:
                        a, b = (w, b) if step < 0 else (a, w)
            lines.append({"id": k, "nets": nets, "zone": [a, b]})
        done = ex if ex and "tries" in ex else None
        n = tuple(self.ex_i(ex, i)) if done else ()
        own = [x for x in self.all_days if self.base.get(x, 0.0) is not None]
        whole = (sum((c := chains(self.base, own, 1, way=False))[0].values()), c[1]) if isinstance(self.base, Held) else measure(self.base, own)
        base, mine = self.each(self.base, d), self.each(t["days"], d)
        return {"base": {"net": round(self.net0), "fall": round(self.fall0)},
                "own": {"days": len(own), "net": round(whole[0]), "fall": round(whole[1]),  # the version on every day it has a price for: its own backtest
                        "left": [[x, round(self.base.get(x) or 0)] for x in own if x not in set(d)]},
                "days": {"from": d[0], "to": d[-1], "used": d, "without_price": len(self.all_days) - len(d)},
                "tests": [{"c": [[k, v] for k, v in x["c"].items()], "r": x["r"], "n": round(x["net"]), "f": round(x["fall"]), "k": x["k"], "w": x["w"]} for x in self.tests],
                "rounds": self.plan_n, "winner": winner, "best": i, "flat": [k for k in self.flat if k not in t["c"]],
                "mixed": sorted({k for x in self.tests if x["r"] == 2 for k in x["c"]}, key=self.ids.index), "lines": lines,
                "months": by_month(t["days"], d, self.begins), "big": None if on is None else round(on), "calm": None if on is None else round(t["net"] - on),
                "learn": [[round(base.get(x) or 0), round(mine.get(x) or 0)] for x in d],
                "exam": {"from": done["days"][0], "to": done["days"][-1], "days": len(done["days"]), "base": round(done["base"]), "tries": done["tries"],
                         "series": self.pair(done, n[0]) if n else [],
                         "months": by_month(done["nets"][n[0]], done["days"], self.begins) if n else []} if done else None,
                "exam_short": bool(ex and ex.get("short")), "seconds": round(seconds),
                **({"held": {"begins": self.begins, "expiries": len({self.base.expiry[x] for x in d if x in self.base.expiry})}} if isinstance(self.base, Held) else {})}

    def pair(self, done: dict, i: int) -> list[list[int]]:
        a, b = (self.each(done["nets"][x], done["days"]) for x in (0, i))
        return [[round(a.get(x) or 0), round(b.get(x) or 0)] for x in done["days"]]

    def ex_i(self, ex: dict, i: int) -> list[int]:
        """Where test i stands in the exam's nets (0 is the rule itself)."""
        return [n + 1 for n, x in enumerate(ex["tries"]) if x[0] == i]


def _ms(day: str, add: int = 0) -> int:
    from datetime import timedelta
    from bots.tradegenome_sentinel.options import history
    return int((datetime.fromisoformat(day).replace(tzinfo=history.IST) + timedelta(days=add)).timestamp() * 1000)


def luck_world(plan: dict, seed: int, minutes_of=None) -> float:
    """The best try of this search on one price world with no edge (bench.luck_minutes, seed), no exam: run in its own
    process by luck_check, so each world's caches go with it."""
    from bots.tradegenome_sentinel.options import position
    from bots.tradegenome_sentinel.strategies import bench, ir_eval
    ir = {**plan["ir"], "market": plan["market"]}
    mk = ir_eval.market_of(ir)
    lo, end = _ms(plan["learn"]["from"]), _ms(plan["learn"]["to"], 1)
    fm = bench.luck_minutes((minutes_of or bench.load_minutes)(mk, lo - max(6, ir_eval.warm_days(ir)) * bench.DAY_MS, end), seed)
    got = Search({**plan, "ir": ir, "exam": None}, ChartPrices(mk, fm), position.day_moves(fm, lo, end)).go()
    return float(max((t["n"] for t in got["tests"]), default=0.0))


def _world_in_child(plan: dict, seed: int) -> float:
    import subprocess
    import sys
    import tempfile
    with tempfile.NamedTemporaryFile("w", suffix=".json", delete=False, dir=FOLDER if FOLDER.exists() else None) as fh:
        json.dump(plan, fh)
    try:
        p = subprocess.run([sys.executable, "-m", "bots.tradegenome_sentinel.publiclab", "luck-world", fh.name, str(seed)], cwd=str(publish.REPO),
                           capture_output=True, text=True, check=False, timeout=MAX_MINUTES * 60)
        if p.returncode != 0:
            raise MemoryError if "MemoryError" in p.stderr else RuntimeError(f"a luck world stopped: {p.stderr.strip()[-200:]}")
        return float(json.loads(p.stdout.strip().splitlines()[-1])["best"])
    finally:
        Path(fh.name).unlink(missing_ok=True)


def luck_check(res: dict, plan: dict, ir: dict, mk: str, mins: dict, lo: int, end: int, stopped=None, worlds: int | None = None, world=None) -> dict:
    """search-luck-1 (owner 1 Jan 2027: "Every strategy can not pass … work like a data scientist"): a search of some 300 tries
    always finds something that looks good. The same search runs again on `worlds` price worlds with no edge (bench.luck_minutes);
    its winner must have earned more on the learning days than the best try of every one of them, else it is luck (p below
    1 / (worlds + 1)). Only when the search found a winner; the worlds have no exam."""
    from bots.tradegenome_sentinel.options import position
    from bots.tradegenome_sentinel.strategies import bench
    n = int(plan["checks"].get("luck_worlds", 0) if worlds is None else worlds)
    if res.get("winner") is None or n <= 0:
        return res
    best = res["tests"][res["winner"]]["n"]
    world = world or _world_in_child
    luck = []
    for k in range(n):
        if stopped and stopped():
            raise Stopped()
        luck.append(round(world({**plan, "ir": ir}, 1000 + k)))
        if best <= luck[-1]:
            break  # one luck world did as well: the answer is known
    res = {**res, "luck": {"best": round(best), "worlds": luck, "of": n}}
    if best <= max(luck):
        res["tests"] = [{**t, "w": "luck"} if i == res["winner"] else t for i, t in enumerate(res["tests"])]
        res["winner"] = None
    return res


# ---- the job's side: its own process, the files the page reads, the note at the end

def stop_file(search_id: int, folder: Path | None = None) -> Path:
    return (folder or FOLDER) / f"stop-{int(search_id)}"


def result_of(plan: dict, minutes_of=None, chain=None, progress=None, stopped=None) -> dict:
    from bots.tradegenome_sentinel.options import history, position
    from bots.tradegenome_sentinel.strategies import bench, ir_eval
    ir = {**plan["ir"], "market": plan["market"]}
    mk = ir_eval.market_of(ir)
    lo, end = _ms(plan["learn"]["from"]), _ms((plan.get("exam") or plan["learn"])["to"], 1)
    mins = (minutes_of or bench.load_minutes)(mk, lo - max(6, ir_eval.warm_days(ir)) * bench.DAY_MS, end)
    if (ir.get("position") or {}).get("instrument") != "options":  # a chart rule: no option chain (30 Dec 2026)
        s = Search({**plan, "ir": ir}, ChartPrices(mk, mins), position.day_moves(mins, lo, end), tell=progress.put if progress else None, stopped=stopped)
        res = {**s.go(), "engine": ir_eval.ENGINE_VERSION, "chart": True}
        del s  # its caches go before the luck worlds are made (memory cap)
        return luck_check(res, plan, ir, mk, mins, lo, end, stopped)
    held = ir_eval.long_trade(ir)
    ch = chain or position.chain_for(ir, kind=held_days() if held else history.SharedDays)
    was = history.KEEP_DAYS
    history.KEEP_DAYS = HELD_KEEP_DAYS if held else was  # this process prices one search only
    try:
        return _result(plan, ir, mk, mins, ch, lo, end, progress, stopped)
    finally:
        history.KEEP_DAYS = was


HELD_KEEP_DAYS = 32  # a trade held for weeks reads a month of days, and the next rule reads the same ones


def held_days():
    from bots.tradegenome_sentinel.options import history

    class HeldDays(history.SharedDays):
        """SharedDays that finds a price again without looking it up: every rule walks the same month minute by minute."""

        def __init__(self, *a, **k):
            super().__init__(*a, **k)
            self._found: dict = {}  # expiry -> ms -> its Snap in the days kept
            self._window, self._ours = (0, 0), False

        def focus(self, expiry, strikes, lo_ms, hi_ms, add=False):
            before = set(self._held)
            super().focus(expiry, strikes, lo_ms, hi_ms, add)
            self._window = (lo_ms, hi_ms)  # inside it every kept day has this trade's strikes
            if not before <= set(self._held):  # a day left the memory: it may come back as new Snaps
                self._found = {}

        def snapshot(self, ms, expiry):
            if not self._open or not self._window[0] <= ms <= self._window[1]:
                return super().snapshot(ms, expiry)
            at = self._found.setdefault(expiry, {})
            if ms in at:
                return at[ms]
            self._ours = False
            snap = super().snapshot(ms, expiry)
            if self._ours:
                at[ms] = snap
            return snap

        def _load(self, cid, ms, source):
            for snaps in self._open if source == "intraday" else ():
                if cid in snaps:
                    self._ours = True
                    return snaps[cid]
            return super()._load(cid, ms, source)
    return HeldDays


def _result(plan, ir, mk, mins, ch, lo, end, progress, stopped) -> dict:
    from bots.tradegenome_sentinel.options import position
    from bots.tradegenome_sentinel.strategies import ir_eval
    s = Search({**plan, "ir": ir}, Prices(mk, mins, ch), position.day_moves(mins, lo, end), tell=progress.put if progress else None, stopped=stopped)
    return {**s.go(), "engine": ir_eval.ENGINE_VERSION}


def child(row: dict, runner=artisan, cap=None, folder: Path | None = None, send=None, **kw) -> dict | None:
    """One search in its own process. Stopped by the owner: nothing is reported, the page has it already."""
    from bots.tradegenome_sentinel.publiclab.progress import Progress
    folder = folder or FOLDER
    sid, stop = int(row["id"]), stop_file(row["id"], folder)
    told = Progress(sid, folder)
    try:
        if cap:
            cap()
        plan = json.loads(Path(row["plan_file"]).read_text(encoding="utf-8"))
        res = result_of(plan, progress=told, stopped=stop.exists, **kw)
        path = folder / f"search-{sid}.json"
        path.write_text(json.dumps(res), encoding="utf-8")
        got = runner("finish", str(sid), str(path))[0]
        path.unlink(missing_ok=True)  # Laravel keeps the result
        if got.get("status") == "done":
            _tell_owner(note(plan, res), send)
        return got
    except Stopped:
        return None
    except MemoryError:
        return runner("fail", str(sid), f"Stopped: this search needed more than {MAX_MEMORY_MB:,} MB of memory. Nothing else was affected.")[0]
    except (SystemExit, Exception) as e:  # noqa: BLE001 - the owner sees why on the page
        return runner("fail", str(sid), str(e)[:300] or type(e).__name__)[0]
    finally:
        told.end()
        stop.unlink(missing_ok=True)


def note(plan: dict, res: dict) -> str:
    """The owner's one Telegram note (a conversation, not a dashboard)."""
    n, name = len(res["tests"]), plan.get("name") or "your strategy"
    if res["winner"] is None:
        return f"🔎 {name}: I tested {n} combinations and none of them survived the checks. The page shows why."
    t = res["tests"][res["winner"]]
    labels = {s["id"]: (s["name"], s["values"]) for s in plan["settings"]}
    what = ", ".join(f"{labels[k][0].lower()} {labels[k][1][v]['label']}" for k, v in t["c"])
    exam = "It also passed the final exam." if res["exam"] else "Its exam is still ahead, on new days in paper trading."
    return (f"🔎 {name}: I found a better version in {n} combinations. It changes: {what}. "
            f"₹{t['n']:,} after costs, worst fall ₹{t['f']:,}. {exam} Open the strategy to save it.")


def _tell_owner(text: str, send=None) -> None:
    if send is None:
        from bots.tradegenome_sentinel.publiclab import channel
        tok, owner = channel.token(), channel.owner_chat()
        if not tok or not owner:
            return
        send = lambda t: channel.send(tok, owner, {"caption": t}, None)  # noqa: E731
    try:
        send(text)
    except Exception:  # noqa: BLE001 - the result is saved; the page has it
        pass
