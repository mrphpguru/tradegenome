"""FVG after CHoCH, live signals of rule A on natural gas and crude (58_NATGAS_FVG_AFTER_CHOCH_PAPER_SPEC.md). Read-only, no orders: the trader places the orders.

Rule A: every 15M CHoCH (struct-0.1), the first valid 3M FVG after it, a limit at its middle, first touch from 18:00 to before 23:00 IST,
stop 1 tick beyond the start of the move, target 1R, one trade at a time. Rule B's test is only noted on the message. Ticks are each market's own.

Pure functions; the alert loop (alerts/__main__.py pass_ngfvg) owns state and messages. Each pass recomputes from the minutes, so it restarts
cleanly. Natural gas parity with strategy_library/entries/ng-fvg-choch/research/natgas_choch_2026-11-04/scripts/paper_daily.py is proved by tests/test_sentinel_ngfvg.py.
"""
from __future__ import annotations

import math
from bisect import bisect_left, bisect_right
from datetime import UTC, datetime, timedelta
from decimal import Decimal
from pathlib import Path

from bots.tradegenome_sentinel.alerts.engine import side_head

DAY = 86_400_000
M3, M15 = 180_000, 900_000
HORIZON, MIN_STOP = 14_400, 5
def _ist_offset(hm: str) -> int:
    """HH:MM IST as milliseconds after the CoinDCX day's start (05:30 IST)."""
    h, m = map(int, hm.split(":"))
    return ((h * 60 + m - 330) % 1440) * 60_000


from bots.tradegenome_sentinel import session_catalog  # noqa: E402  the one session catalog (doc 75)

_TESTED = session_catalog.strategy_window("ngfvg_a")  # rule A's frozen window, 18:00 to 23:00 IST
OPEN_AFTER, CLOSE_AFTER = _ist_offset(_TESTED["start"]), _ist_offset(_TESTED["end"])
MAIN_SESSION = "18:00-23:00"
# The IST blocks of the backtest rows (doc 58), from the catalog's ist_blocks; a book's window. Not the analysis standard.
SESSIONS = {name: (_ist_offset(a), _ist_offset(b) or DAY) for name, a, b in session_catalog.catalog()["ist_blocks"]["blocks"]} | {"All day": (0, DAY)}
ALL_DAY = "All day"


def session_of(ms: int) -> str:
    """The world session of an instant (the catalog's standard, doc 75), as its short label."""
    return session_catalog.label(session_catalog.session_of(ms))


_REG: dict = {}


def backtest_line(market: str, session: str) -> str:
    """Rule A's backtest in that session, from the strategy registry (sessions rows, data to 4 Nov 2026)."""
    import json
    from pathlib import Path as _P
    if "rows" not in _REG:
        try:
            reg = json.loads((_P(__file__).resolve().parents[1] / "strategies" / "registry.json").read_text(encoding="utf-8"))
            st = next(x for x in reg["strategies"] if x["id"] == "ng-fvg-choch")
            _REG["rows"] = {k: {r["session"]: r["A"] for r in (v.get("sessions") or {}).get("rows", [])} for k, v in st["markets"].items()}
        except Exception:  # noqa: BLE001 - the message still goes out without the line
            _REG["rows"] = {}
    if market not in _REG:  # doc 76: the all-session baseline, by world session
        _REG[market] = {}
        try:
            path = _P(__file__).resolve().parents[1] / "strategies" / "baselines" / f"ng-fvg-choch_A_{market}_sessions.json"
            for t in json.loads(path.read_text(encoding="utf-8"))["trades"]:
                if t.get("entry_ms") and t.get("status") in ("win", "loss"):
                    _REG[market].setdefault(session_of(int(t["entry_ms"])), []).append(t)
        except Exception:  # noqa: BLE001 - no all-session baseline yet
            pass
    ts = _REG[market].get(session)
    if ts:
        won = sum(t["status"] == "win" for t in ts)
        r = sum(float(t["net_pts"]) / float(t["risk_pts"]) for t in ts if t.get("net_pts") is not None and t.get("risk_pts"))
        return f"all-session backtest here: {len(ts)} trades, {100 * won / len(ts):.0f}% won, {r:+.1f}R"
    a = (_REG["rows"].get(market) or {}).get(session)
    if not a:
        return ""
    return f"backtest A: {a['trades']} trades, {a['win_pct']:.0f}% won, {a['net_r']:+.1f}R"
NAME = "FVG after CHoCH"
VERSION = "A"
WINDOW_DAYS = 21  # days read: the structure settles well inside this
MIN_DAYS = 7  # with fewer days than this the structure cannot be trusted
REPORT_MS, REPORT_WARN_MS = 1_800_000, 300_000
# Rule A2 (owner 1 Dec 2026, research_fvg_wait_2026-12-01 on exp/fvg-wait): a pending limit is VOID once price touches the
# 1R target before the limit fills — the move happened without us. Applies to setups ready from 1 Dec 2026 00:00 IST;
# earlier setups keep rule A's book unchanged (the record before stays as it was).
VOID_FROM_MS = 1_796_063_400_000  # 2026-12-01 00:00 IST
DEFAULTS = {"rule": "A", "session": "18:00-23:00 IST", "target_r": "1", "min_gap_ticks": "1", "void": "target touched before the fill (A2, from 1 Dec 2026)"}
WEEKDAYS = ("MONDAY", "TUESDAY", "WEDNESDAY", "THURSDAY", "FRIDAY")
_archive: dict = {}  # (market, UTC day) -> minutes from the database, read once a day


def settings_of(saved: dict | None = None) -> dict:
    return dict(DEFAULTS)


def body_inside(x, b) -> bool:
    return min(x[0], x[3]) >= b[2] and max(x[0], x[3]) <= b[1]


def ist(ms: int) -> str:
    m = (ms // 60000 + 330) % 1440
    return f"{m // 60:02d}:{m % 60:02d}"


def score(rows) -> dict:
    done = [x for x in rows if x["stage"] == "closed"]
    return {"trades": len(done), "won": sum(x["r"] > 0 for x in done), "net_r": round(sum(x["r"] for x in done), 2)}


class Engine:
    """One market's numbers around the shared rule."""

    def __init__(self, key: str, pair: str, tick: float, dp: int, qty: int, report_day: int, report: str):
        self.key, self.pair, self.tick, self.dp, self.qty = key, pair, tick, dp, qty
        self.report_day, self.report = report_day, report  # the weekly report's weekday and name
        self.report_step = f"{report.lower()} report"
        self.fee = 0.000118
        self.FEE_RATE = Decimal("0.000118")
        self.LOTS = Decimal(qty)  # the tracker's money: points x quantity
        self.PTS_DP = dp
        self.UNITS = {"dp": dp, "size": f"{qty} quantity", "fee": "0.0118 %"}

    def p(self, x: float) -> str:
        return f"{x:.{self.dp}f}"

    def live_dir(self) -> Path:
        from bots.tradegenome_sentinel.data import native

        return native.STORAGE / "instruments" / self.key / "live" / "1m"

    def history_minutes(self, since_ms: int = 0, before_ms: int | None = None) -> dict:
        """The archived minutes from the database."""
        from bots.tradegenome_sentinel.store.db import connect

        conn = connect()
        from bots.tradegenome_sentinel.store import instrument_bars
        rows = instrument_bars.minutes(conn, self.pair, since_ms, before_ms)
        conn.close()
        return {int(t): (Decimal(str(o)), Decimal(str(h)), Decimal(str(lo)), Decimal(str(x))) for t, o, h, lo, x in rows}

    def minutes(self, now: datetime, days: int = WINDOW_DAYS) -> dict:
        """The recorder's minutes, with older days from the database where the recording is shorter than the window."""
        from bots.tradegenome_sentinel.alerts import ema5

        now_ms = int(now.timestamp() * 1000)
        live = {t: v for t, v in ema5.recent_minutes(now, days=days, root=self.live_dir()).items() if t < now_ms}
        start = int((now - timedelta(days=days)).timestamp() * 1000) // DAY * DAY
        first = min(live) if live else now_ms
        if first <= start:
            return live
        key = (self.key, now.strftime("%Y-%m-%d"), days)
        try:
            if key not in _archive:
                for old in [k for k in _archive if k[0] == self.key]:
                    del _archive[old]
                _archive[key] = self.history_minutes(start, first)
        except Exception:
            if first - start > (days - MIN_DAYS) * DAY:
                raise  # too little recorded to trust the structure without the database
            return live
        return {**_archive[key], **live}

    def structure(self, minutes: dict[int, tuple[Decimal, ...]]):
        """The minutes through the same pipeline as the viewer and the research: (minutes, CHoCH marks, 3M bars, 15M bars)."""
        from bots.tradegenome_sentinel import definition
        from bots.tradegenome_sentinel.data.aggregate import aggregate
        from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
        from bots.tradegenome_sentinel.data.session_series import build
        from bots.tradegenome_sentinel.instrument import pipeline, profile
        from bots.tradegenome_sentinel.state.structure_events import CHOCH, classify

        m1 = {}
        for t, (o, h, lo, c) in minutes.items():
            at = datetime.fromtimestamp(t / 1000, UTC)
            m1[at] = Bar(Timeframe.M1, at, o, h, lo, c, Decimal(1))
        filled, _ = pipeline.fill_no_trade(profile.get(self.key), m1)
        keys = sorted(filled)
        start, end = keys[0], keys[-1] + timedelta(minutes=1)
        stamp = lambda z: int(z.timestamp() * 1000)
        with definition.active(definition.LQ05):
            ag = {tf: aggregate(filled, tf) for tf in (Timeframe.M3, Timeframe.M15)}
            s3, s15 = build(Timeframe.M3, filled, ag, end, start=start), build(Timeframe.M15, filled, ag, end, start=start)
            events = [e for e in classify(s15) if e.label == CHOCH and e.status == "confirmed" and e.ref_opened_at is not None]
        marks = [{"t": stamp(e.formed_at), "at": stamp(e.confirmed_at), "dir": e.direction, "price": float(e.ref_price), "ref": stamp(e.ref_opened_at)} for e in events]

        def bars(series):
            return {stamp(e.opened_at): (float(e.bar.open), float(e.bar.high), float(e.bar.low), float(e.bar.close)) for e in series.entries if e.bar is not None and e.valid}

        rows = [(stamp(k), float(filled[k].open), float(filled[k].high), float(filled[k].low), float(filled[k].close)) for k in keys]
        return rows, marks, bars(s3), bars(s15)

    def report_window(self, t: int) -> tuple[int, int] | None:
        """This market's weekly report window on the UTC day holding `t` (10:15 to 10:45 New York), or None on other days."""
        from zoneinfo import ZoneInfo

        d = datetime.fromtimestamp(t / 1000, UTC).date()
        if d.weekday() != self.report_day:
            return None
        a = int(datetime(d.year, d.month, d.day, 10, 15, tzinfo=ZoneInfo("America/New_York")).timestamp() * 1000)
        return a, a + REPORT_MS

    def blackout(self, t: int) -> bool:
        w = self.report_window(t)
        return w is not None and w[0] <= t < w[1]

    def signals(self, rows, marks, b3, b15, since: int):
        times = [m[0] for m in rows]
        keys3, keys15 = sorted(b3), sorted(b15)
        out = []
        for m in sorted(marks, key=lambda x: x["at"]):
            if m["at"] <= since:
                continue
            s = 1 if m["dir"] == "up" else -1
            span = keys15[bisect_left(keys15, m["ref"]):bisect_right(keys15, m["t"])]
            if not span or m["t"] not in b15:
                continue
            origin = min(span, key=lambda k: b15[k][2]) if s == 1 else max(span, key=lambda k: b15[k][1])
            level = b15[origin][2] if s == 1 else b15[origin][1]
            if bisect_left(times, m["at"]) >= len(times):
                continue
            day = (m["at"] - 1) // DAY * DAY
            end_i = bisect_left(times, day + DAY)
            cancel = None
            for k in keys15[bisect_right(keys15, m["t"]):bisect_left(keys15, day + DAY)]:
                if (s == 1 and b15[k][3] < level) or (s == -1 and b15[k][3] > level):
                    end_i = min(end_i, bisect_left(times, k + M15))
                    cancel = k + M15
                    break
            end = times[min(end_i, len(times) - 1)]
            fvg, fvg_b = None, None
            i = bisect_left(keys3, m["at"] - 2 * M3)
            while i < len(keys3) and (fvg is None or fvg_b is None):
                k = keys3[i]
                i += 1
                if k + 3 * M3 > end:
                    break
                b, c = b3.get(k + M3), b3.get(k + 2 * M3)
                if b is None or c is None or k + 2 * M3 < m["at"]:
                    continue
                a = b3[k]
                low, high = (a[1], c[2]) if s == 1 else (c[1], a[2])
                gap = round((high - low) / self.tick)
                if gap < 1 or s * (b[3] - b[0]) <= 0 or (c[1] <= b[1] and c[2] >= b[2]):
                    continue
                age = (k + 3 * M3 - m["at"]) / 60000
                meets_b = age <= 30 and (gap >= 5 or (not body_inside(a, b) and not body_inside(c, b)))
                one = {"gap": gap, "low": low, "high": high, "candle": k + M3, "ready": k + 3 * M3, "rule_b": meets_b}
                fvg = fvg or one
                if meets_b and fvg_b is None:
                    fvg_b = one
            out.append({"s": s, "at": m["at"], "t": m["t"], "ref": m["ref"], "origin": origin, "price": m["price"], "level": level, "day": day, "end_i": end_i, "cancel_ms": cancel, "fvg": fvg, "fvg_b": fvg_b})
        return out, times

    def net(self, s, entry, px, risk, slip):
        x = px - s * slip
        return (s * (x - entry) - (entry + x) * self.fee) / risk

    def run(self, rows, s, i, entry, d):
        risk = d * self.tick
        stop, target = round(entry - s * risk, self.dp), round(entry + s * risk, self.dp)
        if (s == 1 and rows[i][3] <= stop) or (s == -1 and rows[i][2] >= stop):
            return {"x": i, "px": stop, "kind": "stop", "r": self.net(s, entry, stop, risk, self.tick)}
        z = min(len(rows), i + 1 + HORIZON)
        for j in range(i + 1, z):
            _, o, h, lo, _ = rows[j]
            if (s == 1 and lo <= stop) or (s == -1 and h >= stop):
                px = o if (s == 1 and o <= stop) or (s == -1 and o >= stop) else stop
                return {"x": j, "px": px, "kind": "stop", "r": self.net(s, entry, px, risk, self.tick)}
            if (s == 1 and h >= target) or (s == -1 and lo <= target):
                return {"x": j, "px": target, "kind": "target", "r": self.net(s, entry, target, risk, 0)}
        if z == len(rows):
            return None
        return {"x": z - 1, "px": rows[z - 1][4], "kind": "time", "r": self.net(s, entry, rows[z - 1][4], risk, self.tick)}

    def book(self, rows, times, sigs, rule: str = "A", session: str = MAIN_SESSION, exclusive: bool = True) -> list[dict]:
        """One dict per signal, as far as the minutes show: stage waiting (no FVG yet), none, setup, void (A2), dead, cancelled, skipped, open or closed.
        `exclusive`: one trade at a time (the rule, the backtest); False = every signal its own trade (the all-session alerts and the
        signal record, owner 13-11-2026). Each filled row carries `session`, the IST session of its fill."""
        out, waiting, free = [], [], -1
        last = times[-1] if times else 0
        a, z = SESSIONS[session]
        for g in sigs:
            s, f = g["s"], g["fvg"] if rule == "A" else g.get("fvg_b")
            open_ms, close_ms = g["day"] + a, g["day"] + z
            row = {"key": str(g["at"]), "side": "buy" if s == 1 else "sell", "s": s, "at": g["at"], "t": g["t"], "broke": g["price"], "level": g["level"], "open_ms": open_ms, "close_ms": close_ms,
                   "ref": g.get("ref"), "origin": g.get("origin")}  # the swing broken and the swing the stop sits beyond, for "show"
            out.append(row)
            over = g["end_i"] < len(times) or last + 60_000 >= g["day"] + DAY
            if f is None:
                row["stage"] = "none" if over else "waiting"
                continue
            m = round((f["low"] + f["high"]) / 2 / self.tick, 6)
            entry = round((math.floor(m) if s == 1 else math.ceil(m)) * self.tick, self.dp)
            d = round(s * (entry - round(g["level"] - s * self.tick, self.dp)) / self.tick)
            stop = round(entry - s * d * self.tick, self.dp)
            row.update(low=f["low"], high=f["high"], gap=f["gap"], candle=f["candle"], ready=f["ready"], rule_b=f["rule_b"], entry=entry, stop=stop, target=round(entry + s * d * self.tick, self.dp), ticks=d)
            through = round(entry - s * self.tick, self.dp)
            fill = void = None
            check_void = f["ready"] >= VOID_FROM_MS
            for i in range(bisect_left(times, f["ready"]), g["end_i"]):
                if (rows[i][3] <= through if s == 1 else rows[i][2] >= through) and not self.blackout(times[i]):
                    fill = i  # a fill in the same minute as a target touch counts: the order inside the minute is unknown
                    break
                if check_void and (rows[i][2] >= row["target"] if s == 1 else rows[i][3] <= row["target"]):
                    void = i
                    break
            if void is not None:
                row["stage"], row["void_ms"] = "void", times[void]
                continue
            if fill is None:
                if g["end_i"] < len(times) or last + 60_000 >= close_ms:
                    row["stage"], row["cancel_ms"] = "cancelled", g["cancel_ms"] if g["end_i"] < len(times) and g["cancel_ms"] else close_ms
                else:
                    row["stage"] = "setup"
                continue
            row["touch_ms"] = times[fill]
            if not open_ms <= times[fill] < close_ms:
                row["stage"] = "dead"
                continue
            if d < MIN_STOP:
                row["stage"] = "dead"
                row["small_stop"] = True
                continue
            waiting.append((fill, len(waiting), row, s, entry, d))
        for fill, _, row, s, entry, d in sorted(waiting, key=lambda x: (x[0], x[1])):  # the first limit to fill takes the slot, not the oldest signal
            row["session"] = session_of(times[fill])
            if exclusive and fill < free:
                row["stage"] = "skipped"
                continue
            row["fill_ms"] = times[fill]
            res = self.run(rows, s, fill, entry, d)
            if res is None:
                row["stage"] = "open"
                if exclusive:
                    free = 2 ** 62
                continue
            if exclusive:
                free = res["x"] + 1
            row.update(stage="closed", exit_ms=times[res["x"]], exit_kind=res["kind"], px=res["px"], r_exact=res["r"], r=round(res["r"], 2), usdt=round(res["r"] * d * self.tick * self.qty, 2))
        return out

    @staticmethod
    def _head(label: str, x: dict) -> str:
        return side_head(label, x["side"] == "buy")

    def _levels(self, x: dict) -> str:
        return f"Entry limit {self.p(x['entry'])}\nSL {self.p(x['stop'])} ({x['ticks']} ticks)\nTarget {self.p(x['target'])} (1R)\nRisk {x['ticks'] * self.tick * self.qty:.2f} USDT at {self.qty} qty"

    def _report(self, x: dict, now_ms: int) -> str:
        """A warning while the signal's day still has its report window ahead. The rule ignores fills in it, so a limit left in the market could fill when the rule's does not."""
        w = self.report_window(x["open_ms"])
        if w is None or now_ms >= w[1]:
            return ""
        if now_ms >= w[0]:
            return f"\n{self.report} REPORT NOW: do not place the limit until {ist(w[1])} IST, the rule ignores fills until then."
        return f"\n{WEEKDAYS[self.report_day]} {self.report} REPORT: pull the limit from {ist(w[0])} to {ist(w[1])} IST, the rule ignores fills then."

    def report_pull_text(self, label: str, x: dict) -> str:
        w = self.report_window(x["open_ms"])
        return f"{self._head(label, x)}: PULL your limit at {self.p(x['entry'])} now\n{self.report} REPORT at {ist(w[0])} IST. Any trade already open stays as it is.\nNext: place it back at {ist(w[1])} IST if the setup is still alive."

    def report_back_text(self, label: str, x: dict) -> str:
        w = self.report_window(x["open_ms"])
        return f"{self._head(label, x)}: PLACE the limit back\n{self._levels(x)}\n{self._cancel_at(x)}\nThe {self.report.lower()} report window ended at {ist(w[1])} IST.\nNext: the limit fills, or it is cancelled when the window ends"

    def session_line(self, x: dict, at_ms: int) -> str:
        """Owner 13-11-2026: every session is alerted; the message says which one and how rule A did there in the backtest."""
        sess = x.get("session") or session_of(at_ms)
        at = x.get("fill_ms") or at_ms
        tag = "inside the tested 18:00-23:00 IST window" if session_catalog.in_strategy_window("ngfvg_a", at) else "outside the tested 18:00-23:00 IST window"
        bt = backtest_line(self.key, sess)
        return f"\n🕘 Session {sess} · {tag}{' · ' + bt if bt else ''}"

    def _cancel_at(self, x: dict) -> str:
        return "Cancel at 05:30 IST (end of the CoinDCX day) if not filled." if x.get("all_day") else "Cancel at 23:00 IST if not filled."

    @staticmethod
    def _rule_b(x: dict) -> str:
        return "Also meets rule B." if x.get("rule_b") else "Does not meet rule B."

    def setup_text(self, label: str, x: dict, now_ms: int) -> str:
        why = f"{NAME}: 15M CHoCH at {ist(x['at'])} IST broke {self.p(x['broke'])}. 3M FVG {self.p(x['low'])} to {self.p(x['high'])} ({x['gap']} ticks). {self._rule_b(x)} Sentinel places no orders."
        if now_ms < x["open_ms"]:
            return f"{self._head(label, x)}: WAIT, place it at 18:00 IST only if price has not reached it before then\n{self._levels(x)}{self._report(x, now_ms)}\n{why}\nNext: at 18:00 IST this card says PLACE NOW, or NO TRADE if price got there first"
        extra = self.session_line(x, now_ms) + (f"\n{x['open_note']}" if x.get("open_note") else "") if x.get("all_day") else ""
        return (f"{self._head(label, x)}: 🟡 PENDING · PLACE NOW a {x['side'].upper()} LIMIT at {self.p(x['entry'])}\nYou are NOT in the trade until it fills.\n{self._levels(x)}\n{self._cancel_at(x)}{self._report(x, now_ms)}{extra}\n{why}\n"
                f"Next: price comes back to {self.p(x['entry'])} → ENTERED · or price reaches the target {self.p(x['target'])} first → VOID, cancel the limit")

    def place_text(self, label: str, x: dict) -> str:
        return f"{self._head(label, x)}: PLACE NOW\n{self._levels(x)}\nCancel at 23:00 IST if not filled.{self._report(x, x['open_ms'])}\n18:00 IST, price has not reached the limit.\nNext: the limit fills (IN THE TRADE), or this card says CANCEL"

    def filled_text(self, label: str, x: dict) -> str:
        return (f"{self._head(label, x)}: 🟢 ENTERED · IN THE TRADE\nEntry {self.p(x['entry'])}\nSL {self.p(x['stop'])}\nTarget {self.p(x['target'])}\nEntry filled at {ist(x['fill_ms'])} IST, trade open."
                + (self.session_line(x, x["fill_ms"]) if x.get("all_day") else "") + "\nNext: the target or the SL closes it (10 days at most)")

    def result_text(self, label: str, x: dict, sc: dict) -> str:
        word = {"target": "Target hit", "stop": "SL hit", "time": "Closed after 10 days"}[x["exit_kind"]]
        sess = f"\n🕘 Filled in the {x['session']} session." if x.get("all_day") and x.get("session") else ""
        which = "All-session score" if x.get("all_day") else "Live score"
        return f"{self._head(label, x)}: {word} at {ist(x['exit_ms'])} IST, {self.p(x['px'])}\n{x['r']:+.2f}R, {x['usdt']:+.2f} USDT at {self.qty} qty, after fees and slippage.{sess}\n{which}: {sc['trades']} closed, {sc['won']} won, {sc['net_r']:+.2f}R.\nNext: watching for the next CHoCH and FVG"

    def cancelled_text(self, label: str, x: dict) -> str:
        return f"{self._head(label, x)}: CANCEL the limit at {self.p(x['entry'])}\nNot filled at {ist(x['cancel_ms'])} IST.\nNext: watching for the next CHoCH and FVG"

    def void_text(self, label: str, x: dict) -> str:
        return (f"{self._head(label, x)}: ⚪ VOID · CANCEL your limit at {self.p(x['entry'])}\nPrice reached the target {self.p(x['target'])} at {ist(x['void_ms'])} IST "
                f"before your limit filled: the move happened without us, the setup is finished.\nNext: watching for the next CHoCH and FVG")

    def dead_text(self, label: str, x: dict) -> str:
        if x.get("small_stop"):
            return f"{self._head(label, x)}: NO TRADE\nThe stop would be {x['ticks']} ticks, under {MIN_STOP}.\nNext: watching for the next CHoCH and FVG"
        return f"{self._head(label, x)}: NO TRADE\nPrice reached {self.p(x['entry'])} at {ist(x['touch_ms'])} IST, outside 18:00 to 23:00.\nNext: watching for the next CHoCH and FVG"

    def skipped_text(self, label: str, x: dict) -> str:
        return f"{self._head(label, x)}: SKIPPED, cancel the limit at {self.p(x['entry'])}\nAn earlier trade was still open at {ist(x['touch_ms'])} IST.\nNext: watching for the next CHoCH and FVG"

    # ---- the trade's story (89_TRADE_STORY.md) --------------------------------------------------------------------
    def story_of(self, minutes: dict, sid: str, all_from: int | None = None) -> dict | None:
        """The story of one FVG after CHoCH signal by its card id ngfvg|<CHoCH confirm ms>: the alert loop's own book
        (every signal its own trade from `all_from`, rule A's book before it), told in the shared story shape."""
        return self.stories_of(minutes, [sid], all_from).get(sid)

    def stories_of(self, minutes: dict, sids, all_from: int | None = None) -> dict:
        """story_of for many card ids over one structure and one book (the candle lookup reads them all at once)."""
        keys = {sid: sid.partition("|")[2] for sid in sids}
        keys = {sid: k for sid, k in keys.items() if k.isdigit()}
        if not keys:
            return {}
        rows, marks, b3, b15 = self.structure(minutes)
        sigs, times = self.signals(rows, marks, b3, b15, 0)
        every = {x["key"]: x for x in self.book(rows, times, sigs, session=ALL_DAY, exclusive=False)}
        main = {x["key"]: x for x in self.book(rows, times, sigs)}
        out = {}
        for sid, key in keys.items():
            x = every.get(key) if all_from is not None and int(key) >= all_from else main.get(key) or every.get(key)
            if x:
                out[sid] = self.story(x, b3, b15, times[-1] if times else None, rows)
        return out

    def story(self, x: dict, b3: dict, b15: dict, last_ms: int | None, rows) -> dict:
        """The story (doc 89) with doc 102's phases: FORMING → SETUP → PENDING → ENTERED → ENDED, each step numbered on its
        candle with one plain NOW sentence and whether it rings the phone (only actions and the result do)."""
        out = self._story_base(x, b3, b15, last_ms, rows)
        return self._phases(out, x, b15, rows)

    def _phases(self, out: dict, x: dict, b15: dict, rows) -> dict:
        sell, p = x["s"] == -1, self.p
        up, swing = ("down", "higher low") if sell else ("up", "lower high")
        side = "SELL" if sell else "BUY"
        steps = [s for s in out["steps"] if s["step"] not in ("Now",)]
        extra = []
        if x.get("ref") is not None:  # FORMING: the swing the CHoCH will need to break
            extra.append({"ms": x["ref"] + M15, "at": x["ref"], "tf": "15M", "step": f"{swing.capitalize()} {p(x['broke'])}", "phase": "forming", "price": x["broke"],
                          "pos": "below" if sell else "above", "text": f"the last {swing} of the {'up' if sell else 'down'} move (15M {ist(x['ref'])} IST)",
                          "now": f"Watching. The market is moving {'up' if sell else 'down'}; its last {swing} is {p(x['broke'])}. Nothing to do.",
                          "next": f"a 15M close {'below' if sell else 'above'} {p(x['broke'])}"})
        if x.get("origin") is not None and x["origin"] in b15:  # FORMING: where the move starts (the SL's source)
            o = b15[x["origin"]]
            extra.append({"ms": x["origin"] + M15, "at": x["origin"], "tf": "15M", "step": f"Swing {'high' if sell else 'low'} {p(x['level'])}", "phase": "forming",
                          "price": float(o[1] if sell else o[2]), "pos": "above" if sell else "below",
                          "text": f"the start of the {up} move (15M {ist(x['origin'])} IST); a trade's SL would sit 1 tick beyond it",
                          "now": f"Watching. A swing {'high' if sell else 'low'} is in at {p(x['level'])}; if a trade comes, the stop goes just beyond it. Nothing to do.",
                          "next": f"a 15M close {'below' if sell else 'above'} {p(x['broke'])}"})
        extra.append({"ms": x["t"], "at": x["t"], "tf": "15M", "step": f"Testing {p(x['broke'])}", "phase": "forming", "price": x["broke"], "pos": "below" if sell else "above",
                      "text": f"the 15M candle {ist(x['t'])}–{ist(x['t'] + M15)} IST is pushing into {p(x['broke'])}; only its CLOSE counts",
                      "now": f"Watching closely. Price is at {p(x['broke'])}. If this 15M candle closes {'below' if sell else 'above'} it, the setup starts. Still nothing to do.",
                      "next": f"the {ist(x['t'] + M15)} IST close"})
        for s in steps:
            name = s["step"]
            if name == "CHoCH":
                s.update(phase="setup", price=x["broke"], pos="below" if sell else "above", step=f"Turned {up} · CHoCH",
                         now=f"Setup. The 15M candle closed {'below' if sell else 'above'} {p(x['broke'])}: the direction turned {up}. Waiting for a gap to place the order.")
            elif name.startswith("Setup"):
                s.update(phase="pending", ring=True, price=x["entry"], pos="above" if sell else "below", step=f"PENDING · {side} LIMIT {p(x['entry'])}",
                         now=f"ACTION: place a {side} LIMIT at {p(x['entry'])} · SL {p(x['stop'])} · target {p(x['target'])}. You are not in the trade until it fills.")
            elif name.startswith("Filled"):
                s.update(phase="entered", ring=True, price=x["entry"], pos="above" if sell else "below", step=f"ENTERED {p(x['entry'])}",
                         now=f"In the trade at {p(x['entry'])}. SL {p(x['stop'])}, target {p(x['target'])}: the rule waits for one of them.")
            else:
                s.setdefault("phase", "ended")
                s["ring"] = True
                s.setdefault("now", f"{name}: {s['text']}")
                if name.startswith("VOID"):
                    s.update(price=x["target"], pos="below" if sell else "above",
                             now=f"ACTION: cancel your limit. Price hit the target {p(x['target'])} at {ist(x['void_ms'])} IST without filling you. Story over: no trade, 0R.")
                elif x.get("px") is not None and name in ("Target reached", "SL reached", "Closed (time)"):
                    s.update(price=x["px"], pos="above" if (x["exit_kind"] == "target") != sell else "below", now=f"Story over: {s['text']}.")
        if "candle" in x:  # SETUP: the gap the order is placed in
            extra.append({"ms": x["candle"] + M3, "at": x["candle"] - M3, "to": x["candle"] + M3, "tf": "3M", "step": f"Gap {p(x['low'])}–{p(x['high'])}", "phase": "setup",
                          "price": x["high"] if sell else x["low"], "pos": "above" if sell else "below",
                          "text": f"the first 3M fair value gap after the CHoCH, {x['gap']} ticks", "now": f"Setup. A gap (FVG) {p(x['low'])}–{p(x['high'])} formed; the order goes in its middle, {p(x['entry'])}."})
        if "entry" in x and not x.get("fill_ms"):  # PENDING: how close price came to the limit, when that explains the ending
            end = x.get("void_ms") or x.get("cancel_ms") or (rows[-1][0] if rows else None)
            near = [r for r in rows if x["ready"] <= r[0] < (end or 0)]
            if near:
                best = max(near, key=lambda r: float(r[2])) if sell else min(near, key=lambda r: float(r[3]))
                bp = float(best[2] if sell else best[3])
                gap = round(abs(bp - x["entry"]) / self.tick)
                if gap <= max(10, x["ticks"] // 4):
                    extra.append({"ms": best[0], "at": best[0], "tf": "1M", "step": f"Closest {p(bp)} · {gap} ticks short", "phase": "pending", "price": bp, "pos": "above" if sell else "below",
                                  "text": f"the closest price came to the limit {p(x['entry'])}: {p(bp)}, {gap} ticks short",
                                  "now": f"Still pending. Price came to {p(bp)}, {gap} ticks short of your limit. Keep waiting."})
        allsteps = sorted(steps + extra, key=lambda s: (s.get("at") or s["ms"], s["ms"]))
        for i, s in enumerate(allsteps, 1):
            s["n"] = i
            s.setdefault("ring", False)
            s.setdefault("phase", "ended")
            s.setdefault("now", s.get("text", ""))
        now_step = [s for s in out["steps"] if s["step"] == "Now"]
        out["steps"] = allsteps + now_step
        out["phases"] = ["forming", "setup", "pending", "entered", "ended"]
        out["phase"] = allsteps[-1]["phase"] if allsteps else "forming"
        out["now_text"] = allsteps[-1]["now"] if allsteps else ""
        out["numbered"] = True  # doc 102: the numbered steps replace the touches as the chart's marks
        return out

    def _story_base(self, x: dict, b3: dict, b15: dict, last_ms: int | None, rows) -> dict:
        sell, p = x["s"] == -1, self.p
        hm = lambda ms: ist(ms)  # noqa: E731
        swing = "higher low" if sell else "lower high"
        touches, candles, lines, boxes, checks, steps, levels = [], [], [], [], [], [], []
        if x.get("ref") is not None:
            touches.append({"ms": x["ref"], "price": x["broke"], "label": f"{'HL' if sell else 'LH'} {p(x['broke'])}", "pos": "below" if sell else "above",
                            "tip": f"15M {hm(x['ref'])} IST: the last {swing} of the {'up' if sell else 'down'} move, {p(x['broke'])}. A 15M CLOSE through it is the CHoCH"})
            lines.append({"kind": "trend", "points": [[x["ref"], x["broke"]], [x["t"] + M15, x["broke"]]], "label": f"CHoCH level {p(x['broke'])}",
                          "tip": f"the {swing} {p(x['broke'])}: the 15M swing changes {'down' if sell else 'up'} when a 15M candle closes {'below' if sell else 'above'} it"})
        c15 = b15.get(x["t"])
        if c15:
            candles.append({"ms": x["t"], "tf_ms": M15, "kind": "break", "high": c15[1], "low": c15[2],
                            "label": f"CHoCH · 15M close {p(c15[3])}",
                            "tip": f"the {hm(x['t'])}–{hm(x['t'] + M15)} IST 15M candle CLOSED {p(c15[3])} {'below' if sell else 'above'} {p(x['broke'])}: "
                                   f"the CHoCH (a wick through it does not count)"})
        if x.get("origin") is not None and x["origin"] in b15:
            o = b15[x["origin"]]
            touches.append({"ms": x["origin"], "price": o[1] if sell else o[2], "label": f"{'high' if sell else 'low'} {p(x['level'])}",
                            "pos": "above" if sell else "below", "tip": f"15M {hm(x['origin'])} IST: the swing {'high' if sell else 'low'} {p(x['level'])} "
                            f"of the move that broke; the SL sits one tick beyond it"})
        checks.append({"ok": True, "text": f"CHoCH: a 15M close {'below' if sell else 'above'} the last {swing} {p(x['broke'])}"})
        steps.append({"ms": x["at"], "tf": "15M", "step": "CHoCH", "at": x["t"], "text": f"the 15M close broke the {swing} {p(x['broke'])}: the swing turned {'down' if sell else 'up'}"})
        head = f"{'SELL' if sell else 'BUY'} · CHoCH {hm(x['at'])} IST"
        out = {"strategy": "ngfvg", "name": NAME, "side": "short" if sell else "long", "tf": "3M", "tf_ms": M3, "head": head,
               "frame": {"from_ms": (x.get("ref") or x["t"]) - 4 * M15, "to_ms": x.get("exit_ms") or last_ms or x["at"]},
               "lines": lines, "touches": touches, "candles": candles, "boxes": boxes, "series": [], "levels": levels, "path": [],
               "checks": checks, "facts": [], "now": None, "steps": steps, "focus_ms": x["t"] - 2 * M3}
        if "entry" not in x:
            checks.append({"ok": False, "text": "FVG: no 3M fair value gap after the CHoCH yet" if x["stage"] == "waiting" else "FVG: none formed before the day ended"})
            return out
        end = x.get("exit_ms") or x.get("cancel_ms") or x.get("void_ms") or last_ms or x["ready"]
        out["focus_ms"] = max(x["t"] - 2 * M3, x["ready"] - 14 * M3)  # the FVG and the limit always on a phone's screen; the CHoCH too when near
        boxes.append({"from_ms": x["candle"] - M3, "to_ms": x.get("fill_ms") or end, "low": x["low"], "high": x["high"],
                      "label": f"3M FVG {p(x['low'])}–{p(x['high'])}",
                      "tip": f"the first 3M fair value gap after the CHoCH ({x['gap']} ticks): candle 1's {'low' if sell else 'high'} to candle 3's "
                             f"{'high' if sell else 'low'}, the space price left behind. The limit sits in its middle"})
        checks.append({"ok": True, "text": f"FVG: {x['gap']} ticks, the first 3M gap after the CHoCH (ready {hm(x['ready'])} IST)"})
        checks.append({"ok": x["ticks"] >= MIN_STOP, "text": f"SL size: {x['ticks']} ticks (at least {MIN_STOP})"})
        fill_to = x.get("fill_ms") or end
        levels.append({"kind": "entry", "price": x["entry"], "from_ms": x["ready"], "to_ms": x.get("exit_ms") or end,
                       "label": f"ENTERED {p(x['entry'])} · {hm(x['fill_ms'])} IST" if x.get("fill_ms") else f"PENDING · {'SELL' if sell else 'BUY'} LIMIT {p(x['entry'])}",
                       "pending": not x.get("fill_ms"),
                       "tip": f"the limit {p(x['entry'])} in the middle of the FVG: it fills when price comes back into the gap"})
        so = x.get("origin")
        levels.append({"kind": "sl", "price": x["stop"], "from_ms": so if so is not None else x["ready"], "to_ms": x.get("exit_ms") or end,
                       "origin": {"ms": so, "price": (b15[so][1] if sell else b15[so][2])} if so in b15 else {"ms": x["ready"], "price": x["stop"]},
                       "label": f"SL {p(x['stop'])} · beyond the swing {'high' if sell else 'low'}",
                       "tip": f"SL {p(x['stop'])}: one tick beyond the swing {'high' if sell else 'low'} {p(x['level'])} ({x['ticks']} ticks from the limit). "
                              f"A structure SL. It never moves"})
        levels.append({"kind": "target", "price": x["target"], "from_ms": x["ready"], "to_ms": x.get("exit_ms") or end, "label": f"Target {p(x['target'])} · 1R",
                       "tip": f"target {p(x['target'])}: the same distance as the SL, 1 × risk"})
        steps.append({"ms": x["ready"], "tf": "3M", "step": "Setup · place the limit", "at": x["candle"] + M3,
                      "text": f"FVG {p(x['low'])}–{p(x['high'])} · limit {p(x['entry'])} · SL {p(x['stop'])} · target {p(x['target'])}"})
        stage = x["stage"]
        if x.get("fill_ms"):
            steps.append({"ms": x["fill_ms"], "tf": "1M", "step": "Filled · in the trade", "text": f"price came back to {p(x['entry'])}" + (f" ({x.get('session')})" if x.get("session") else "")})
        if stage == "closed":
            steps.append({"ms": x["exit_ms"], "tf": "1M", "step": "Target reached" if x["exit_kind"] == "target" else "SL reached" if x["exit_kind"] == "stop" else "Closed (time)",
                          "text": f"{p(x['px'])} · {x['r']:+.2f}R, {x['usdt']:+.2f} USDT at {self.qty} qty after fees and slippage"})
            levels.append({"kind": "exit", "price": x["px"], "from_ms": x["exit_ms"], "to_ms": x["exit_ms"] + 10 * 60_000, "label": f"Exit {p(x['px'])}",
                           "tip": f"exit {p(x['px'])} at {hm(x['exit_ms'])} IST: {x['r']:+.2f}R"})
        elif stage == "void":
            steps.append({"ms": x["void_ms"], "tf": "1M", "step": "VOID · target reached first",
                          "text": f"price reached the target {p(x['target'])} before the limit {p(x['entry'])} filled: the setup is finished, cancel the limit"})
        elif stage == "cancelled":
            steps.append({"ms": x["cancel_ms"], "tf": "3M", "step": "Cancelled · not filled", "text": "the limit was not filled in time (or a 15M close passed the swing)"})
        elif stage == "dead":
            steps.append({"ms": x.get("touch_ms") or x["ready"], "tf": "1M", "step": "No trade", "text": "the SL was too small" if x.get("small_stop") else "price reached the limit outside the session window"})
        elif stage == "skipped":
            steps.append({"ms": x.get("touch_ms") or x["ready"], "tf": "1M", "step": "Skipped", "text": "another FVG trade was open (rule A: one at a time)"})
        elif stage == "open" and last_ms:
            i = len(rows) - 1
            last = rows[i][4]
            risk = abs(x["entry"] - x["stop"])
            r = (x["entry"] - last if sell else last - x["entry"]) / risk if risk else 0
            out["now"] = {"ms": last_ms, "price": last, "r": round(r, 2), "best_r": round(r, 2), "sl": x["stop"]}
            steps.append({"ms": last_ms, "tf": "1M", "step": "Now", "text": f"{p(last)} · {r:+.2f}R open · SL {p(x['stop'])} · target {p(x['target'])}"})
        out["facts"] = [{"name": "Risk", "value": f"{x['ticks']} ticks = {x['ticks'] * self.tick:.{self.dp}f}"},
                        {"name": "FVG", "value": f"{x['gap']} ticks"}] + ([{"name": "Session", "value": x["session"]}] if x.get("session") else [])
        return out

    def settings_of(self, saved: dict | None = None) -> dict:
        return dict(DEFAULTS)

    HAS_WINDOW = True  # rule A trades only 18:00-23:00 IST: session analysis needs past_all (doc 76)

    def past(self, minutes: dict, s: dict | None = None, days: int = 10_000, session: str = MAIN_SESSION, exclusive: bool = True) -> dict:
        """Every setup on the given minutes for the strategy tracker, in the shape of the other engines' past. A signal with no FVG, a limit that was cancelled and a touch outside the session are not setups."""
        rows, marks, b3, b15 = self.structure(minutes)
        sigs, times = self.signals(rows, marks, b3, b15, 0)
        out = []
        for x in self.book(rows, times, sigs, session=session, exclusive=exclusive):
            side = "long" if x["s"] == 1 else "short"
            base = {"side": side, "skipped": False, "gap_ms": x.get("candle"), "ret_ms": x["t"], "conf_ms": x["at"], "exit": None, "exit_ms": None, "exit_kind": None, "net_pts": None, "net_usd": None, "ratio": None}
            if x["stage"] == "setup":
                out.append({**base, "entry_ms": x["ready"], "entry": None, "stop": None, "target": None, "status": "waiting"})
                continue
            if x["stage"] not in ("open", "closed", "skipped"):
                continue
            base.update(entry=self.p(x["entry"]), stop=self.p(x["stop"]), target=self.p(x["target"]), entry_ms=x.get("fill_ms", x.get("touch_ms")))
            if x["stage"] == "skipped":
                out.append({**base, "skipped": True, "status": "open"})
            elif x["stage"] == "open":
                out.append({**base, "status": "open"})
            else:
                pts = Decimal(str(round(x["r_exact"] * x["ticks"] * self.tick, 6)))
                out.append({**base, "status": "win" if pts > 0 else "loss", "exit": self.p(x["px"]), "exit_ms": x["exit_ms"], "exit_kind": x["exit_kind"], "net_pts": str(pts), "net_usd": str(round(pts * self.LOTS, 2))})
        return {"setups": out}

    def past_all(self, minutes: dict) -> dict:
        """Session analysis (doc 76): every signal as its own trade at any hour of the CoinDCX day, rule A otherwise unchanged."""
        return self.past(minutes, session="All day", exclusive=False)


NATGAS = Engine("natgas", "B-NATGAS_USDT", 0.001, 3, 100, 3, "GAS")  # Thursday: EIA gas storage report
CRUDE = Engine("cl", "B-CL_USDT", 0.01, 2, 3, 2, "CRUDE")  # Wednesday: EIA petroleum status report. 3 quantity is about natural gas's notional at 100
MARKETS = {e.key: e for e in (NATGAS, CRUDE)}


def for_market(key: str) -> Engine:
    return MARKETS[key]


def __getattr__(name: str):
    """Natural gas is the default engine for callers that name no market."""
    return getattr(NATGAS, name)
