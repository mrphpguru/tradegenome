"""SIM-OR-1: an independent, straight-line P6 simulator, written from lq-0.1 §3.1 / §4 and
15_P6_SIMULATION_SPEC_SIM_0_1.md only. It shares no code with `research/` or `engine/risk.py`: it parses the ledger
itself, takes ATR(15M) from the recorded stop-sanity text, and walks the raw 1M bars minute by minute (closed
minutes skipped, a missing open-market minute is a gap). The only shared pieces are the frozen session calendar
(`data/sessions`) and the bar type. Used by the real-data tests to check the simulator record for record.
"""
from __future__ import annotations

import json
import re
from datetime import datetime, timedelta
from decimal import ROUND_CEILING, ROUND_FLOOR, Decimal

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data import sessions

ONE = timedelta(minutes=1)
TICK = Decimal("0.01")
FEES = {"coindcx-fee-1": Decimal("0.0001"), "coindcx-fee-gst-1": Decimal("0.000118")}
SLIPS = (Decimal("0.00"), Decimal("0.10"), Decimal("0.25"), Decimal("0.50"))
ATR_RE = re.compile(r"ATR\(15M\) (\S+)$")


def load_setups(ledger_path):
    cands, acts, assess, want = {}, [], {}, set()
    with open(ledger_path, encoding="utf-8") as f:
        for line in f:
            r = json.loads(line)
            if r["type"] == "candidate":
                cands[r["candidate"]["id"]] = r["candidate"]
            elif r["type"] == "transition" and r["to"][0] == "ACTIONABLE":
                acts.append(r)
                want.add(r["t"])
            elif r["type"] == "assessment" and r["t"] in want:
                assess[r["t"]] = r
    out = []
    for a in acts:
        c = cands[a["candidate"]]
        risk = assess[a["t"]]["risk"][a["candidate"]]
        detail = next(x["detail"] for x in risk["checks"] if x["name"] == "stop_sanity")
        ranked = assess[a["t"]]["ranked"]
        out.append({"id": a["candidate"], "module": c["module_id"], "long": c["direction"] == "long",
                    "C": datetime.fromisoformat(a["t"]), "rank": ranked.index(a["candidate"]),
                    "stop": Decimal(a["levels"]["stop"]), "target": Decimal(a["levels"]["targets"][0]["price"]),
                    "atr": Decimal(ATR_RE.search(detail).group(1))})
    return out


class Oracle:
    def __init__(self, m1: dict, end: datetime, max_hold=180, trade_through=Decimal(0), limits=True):
        self.m1, self.end = m1, end
        self.max_hold, self.tt, self.limits = max_hold, trade_through, limits

    def closed(self, t):
        with definition.active(definition.LQ05):
            return sessions.closed(t)

    def day(self, t):
        with definition.active(definition.LQ05):
            return sessions.trading_day(t)

    def book(self, setups):
        done, out = [], {}
        for s in sorted(setups, key=lambda s: (s["C"], s["rank"], s["id"])):
            r = self.one(s, done)
            out[s["id"]] = r
            if r["kind"] in ("trade", "unresolved"):
                done.append(r)
        return out

    def one(self, s, done):
        C = s["C"]
        e_at = C + timedelta(seconds=20)
        e_at = e_at.replace(second=0) + (ONE if e_at.second else timedelta(0))
        while self.closed(e_at):
            e_at += ONE
        if e_at >= self.end:
            return {"kind": "excluded", "code": "ENTRY_AFTER_PERIOD_END"}
        w = e_at
        while not self.closed(w):
            w += ONE
        codes = []
        if e_at > w - self.max_hold * ONE:
            codes.append("SESSION_END_NEAR")
        if any(d["known"] > C for d in done):
            codes.append("POSITION_OPEN")
        today = [d for d in done if d["day"] == self.day(e_at)]
        realised = sum((d["gross_r"] for d in today if d["kind"] == "trade" and d["known"] <= C), Decimal(0))
        if self.limits and (len(today) >= 4 or realised <= -3):
            codes.append("DAILY_LIMIT")
        if codes:
            return {"kind": "blocked", "code": codes[0]}
        L, stop, target = s["long"], s["stop"], s["target"]
        p = self.m1.get(C)
        if p is None:
            return {"kind": "cancelled", "code": "ENTRY_BAR_MISSING"}
        if (p.low <= stop) if L else (p.high >= stop):
            return {"kind": "cancelled", "code": "STOP_HIT_BEFORE_ENTRY"}
        if (p.high >= target) if L else (p.low <= target):
            return {"kind": "cancelled", "code": "TARGET_TAKEN_BEFORE_ENTRY"}
        e = self.m1.get(e_at)
        if e is None:
            return {"kind": "cancelled", "code": "ENTRY_BAR_MISSING"}
        o = e.open
        if (o <= stop) if L else (o >= stop):
            return {"kind": "cancelled", "code": "STOP_HIT_BEFORE_ENTRY"}
        if (o >= target) if L else (o <= target):
            return {"kind": "cancelled", "code": "TARGET_TAKEN_BEFORE_ENTRY"}
        room, sd = abs(target - o), abs(o - stop)
        fails = [c for c, ok in (("ENTRY_ROOM_LOST", room >= Decimal("10.00")),
                                 ("ENTRY_STOP_TOO_TIGHT", sd >= Decimal("0.25") * s["atr"]),
                                 ("ENTRY_RR_LOST", room >= Decimal("1.5") * sd)) if not ok]
        if fails:
            return {"kind": "cancelled", "code": fails[0]}
        r = self.walk(L, e_at, o, stop, target, sd)
        r.update(day=self.day(e_at), entry=o, entry_at=e_at, one_r=sd, room=room, long=L)
        return r

    def walk(self, L, start, o, stop, target, sd):
        tt = target + self.tt if L else target - self.tt
        m, n, last = start, 0, None
        while True:
            if m >= self.end:
                return {"kind": "unresolved", "reason": "PERIOD_END", "known": last[0] if last else None}
            b = self.m1.get(m)
            if b is None:
                return {"kind": "unresolved", "reason": "DATA_GAP", "known": last[0] if last else None}
            n += 1
            nxt = m + ONE
            if (b.open <= stop) if L else (b.open >= stop):
                return self.closed_trade(L, o, sd, "stop", b.open, nxt)
            if (b.open >= tt) if L else (b.open <= tt):
                return self.closed_trade(L, o, sd, "target", target, nxt)
            if self.closed(nxt):
                return self.closed_trade(L, o, sd, "session_close", b.open, nxt)
            if (b.low <= stop) if L else (b.high >= stop):
                price = stop.quantize(TICK, rounding=ROUND_FLOOR if L else ROUND_CEILING)
                return self.closed_trade(L, o, sd, "stop", price, nxt)
            if (b.high >= tt) if L else (b.low <= tt):
                return self.closed_trade(L, o, sd, "target", target, nxt)
            if n == self.max_hold:
                return self.closed_trade(L, o, sd, "time", b.close, nxt)
            last = (nxt, b.close)
            m = nxt
            while self.closed(m):
                m += ONE

    def closed_trade(self, L, o, sd, reason, price, known):
        gross = (price - o) if L else (o - price)
        rows = {}
        fills = 2 if reason != "target" else 1
        for name, rate in FEES.items():
            fee = rate * o + rate * price
            for s in SLIPS:
                net = gross - fee - s * fills
                rows[(name, s)] = (net, net / sd)
        return {"kind": "trade", "reason": reason, "price": price, "known": known, "gross": gross,
                "gross_r": gross / sd, "rows": rows}

    def mirror(self, trades: dict):
        out = {}
        for cid, r in trades.items():
            if r["kind"] not in ("trade", "unresolved"):
                continue
            L = not r["long"]
            stop = r["entry"] - r["one_r"] if L else r["entry"] + r["one_r"]
            target = r["entry"] + r["room"] if L else r["entry"] - r["room"]
            out[cid] = self.walk(L, r["entry_at"], r["entry"], stop, target, r["one_r"])
        return out
