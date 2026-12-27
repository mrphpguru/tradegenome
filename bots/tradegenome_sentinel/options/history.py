"""THE stored option chain, read for tests, replay and paper (SC-1 R19 library first; multi-leg plan M3, owner 20 Dec
2026). Read-only: Laravel's `option_chain_captures` ⨝ `option_chain_strikes` (written by the chain capture jobs and
`market:backfill-bhavcopy`; doc 18), never a copy.

Two kinds of price, never mixed in one test (doc 18 R2, memory no-vendor-mixing):
  · intraday: the live captures (sources kotak, then smartapi), NIFTY's nearest ~3 weeklies from 12 Jun 2026, bid / ask
    from 7 Aug 2026, monthly / quarterly from 8 Dec 2026. A leg opens or closes at the newest capture at most
    STALE_MS old; none → no price → no trade (never a made-up premium).
  · daily_close: NSE's bhavcopy closes, every expiry from Aug 2021: for rules that act once a day at the close (RSI 52/32's
    research). A minute that is not the day's close has no price in this mode.

A source gives `expiries(day)`, `snapshot(ms, expiry)` → Snap and `times(expiry, lo, hi)` (the capture moments, where
the position's own exits are checked). Tests pass a fake with the same three methods.
"""
from __future__ import annotations

from bisect import bisect_left, bisect_right
from collections import OrderedDict
from dataclasses import dataclass, field
from datetime import UTC, date, datetime, time, timedelta, timezone

IST = timezone(timedelta(hours=5, minutes=30))
INTRADAY = ("kotak", "smartapi")  # Kotak first (primary), SmartAPI only where Kotak has no capture (doc 18)
STALE_MS = 10 * 60_000
# Memory caps (22 Dec 2026: an MCX test kept every chain minute of 5 months and reached 6.6 GB on the T40). A test walks
# forward in time, so a few days of capture lists and the last chains are all it ever re-reads.
KEEP_DAYS = 8
KEEP_SNAPS = 64
CLOSE = time(15, 30)


@dataclass
class Snap:
    ms: int  # when it was captured
    chain: dict[float, dict] = field(default_factory=dict)  # strike → {"CE": quote, "PE": quote}
    future: float | None = None  # the front future's price at that moment (future_ref)
    source: str = ""


def day_close(day: date, venue: str = "nse") -> time:
    """The venue's close on `day` (IST), from the one session catalog (config/sessions.json, SC-1 R17): NSE / BSE 15:30;
    MCX 23:30 while New York is on daylight saving time, else 23:55 (owner 22 Dec 2026: "MCX will follow the MCX time")."""
    if venue == "mcx":
        from bots.tradegenome_sentinel import session_catalog
        h, m = session_catalog.mcx_close(datetime.combine(day, time(12), IST)).split(":")
        return time(int(h), int(m))
    return CLOSE


def expiry_ms(expiry: date, venue: str = "nse") -> int:
    """An option's last moment: the venue's close on its expiry day (NSE 15:30 IST; MCX 23:30 / 23:55 IST)."""
    return int(datetime.combine(expiry, day_close(expiry, venue), IST).timestamp() * 1000)


def ist_day(ms: int) -> date:
    return datetime.fromtimestamp(ms / 1000, IST).date()


def _utc(ms: int) -> str:
    return datetime.fromtimestamp(ms / 1000, UTC).strftime("%Y-%m-%d %H:%M:%S")


def _ms(v) -> int:
    d = v if isinstance(v, datetime) else datetime.fromisoformat(str(v))
    return int(d.replace(tzinfo=UTC).timestamp() * 1000)


def _f(v) -> float | None:
    return None if v is None else float(v)


class Chain:
    """The stored chain of one underlying (its `chain` name in config/option_underlyings.json)."""

    KEEP_EXPIRY_DAYS = 64
    keep = KEEP_DAYS

    def __init__(self, conn, underlying: str, mode: str = "intraday"):
        if mode not in ("intraday", "daily_close"):
            raise ValueError(f"unknown price mode {mode!r}")
        self.conn, self.u, self.mode = conn, underlying, mode
        self._exp: OrderedDict[date, list[date]] = OrderedDict()
        self._snap: OrderedDict[int, Snap] = OrderedDict()
        self._days: OrderedDict[tuple, tuple[list[int], list[int]]] = OrderedDict()
        self._focus: dict[int, Snap] = {}

    def refresh(self) -> None:
        """For a chain kept across minutes (paper): forget which captures and expiries exist, so the newest are seen. The
        chains already read stay: a past capture never changes."""
        self.conn.rollback()  # autocommit off: end the read snapshot
        self._exp.clear()
        self._days.clear()

    def _sources(self) -> tuple[str, ...]:
        return INTRADAY if self.mode == "intraday" else ("bhavcopy",)

    def expiries(self, day: date) -> list[date]:
        """The expiries listed on `day` (any capture of the day names them; the bhavcopy names every one)."""
        if day not in self._exp:
            lo = datetime.combine(day, time(0), IST).astimezone(UTC).strftime("%Y-%m-%d %H:%M:%S")
            hi = datetime.combine(day + timedelta(days=1), time(0), IST).astimezone(UTC).strftime("%Y-%m-%d %H:%M:%S")
            with self.conn.cursor() as c:
                c.execute("SELECT DISTINCT expiry_date FROM option_chain_captures WHERE underlying=%s AND captured_at >= %s "
                          "AND captured_at < %s AND expiry_date >= %s ORDER BY expiry_date", (self.u, lo, hi, day))
                self._exp[day] = [r[0] if isinstance(r[0], date) else date.fromisoformat(str(r[0])[:10]) for r in c.fetchall()]
            while len(self._exp) > self.KEEP_EXPIRY_DAYS:
                self._exp.popitem(last=False)
        return self._exp[day]

    def _day(self, expiry: date, day: date) -> tuple[list[int], list[int]]:
        """(ms list, capture id list) of one IST day of one expiry, one per minute (the first source that has it);
        only the last KEEP_DAYS stay in memory."""
        k = (expiry, day)
        if k in self._days:
            self._days.move_to_end(k)
            return self._days[k]
        src = self._sources()
        lo = int(datetime.combine(day, time(0), IST).timestamp() * 1000)
        with self.conn.cursor() as c:
            c.execute("SELECT id, captured_at, source FROM option_chain_captures WHERE underlying=%s AND expiry_date=%s "
                      "AND source IN %s AND captured_at >= %s AND captured_at < %s ORDER BY captured_at",
                      (self.u, expiry, src, _utc(lo), _utc(lo + 86_400_000)))
            by_min: dict[int, tuple[int, int, int]] = {}
            for cid, at, s in c.fetchall():
                ms = _ms(at)
                rank = src.index(s) if s in src else len(src)
                m = ms - ms % 60_000
                if m not in by_min or rank < by_min[m][2]:
                    by_min[m] = (cid, ms, rank)
        rows = sorted(by_min.values(), key=lambda x: x[1])
        self._days[k] = ([ms for _, ms, _ in rows], [cid for cid, _, _ in rows])
        while len(self._days) > self.keep:
            self._days.popitem(last=False)
        return self._days[k]

    def _captures(self, expiry: date, lo_ms: int, hi_ms: int) -> list[tuple[int, int]]:
        """(capture id, ms) of the mode's sources in [lo, hi], one per minute, read a day at a time."""
        out: list[tuple[int, int]] = []
        d, last = ist_day(lo_ms), ist_day(hi_ms)
        while d <= last:
            mss, ids = self._day(expiry, d)
            a, b = bisect_left(mss, lo_ms), bisect_right(mss, hi_ms)
            out.extend(zip(ids[a:b], mss[a:b]))
            d += timedelta(days=1)
        return out

    def unfocus(self) -> None:
        self._focus = {}

    def focus(self, expiry: date, strikes, lo_ms: int, hi_ms: int, add: bool = False) -> None:
        """Read the given strikes of every capture of `expiry` in [lo − STALE_MS, hi] in a few queries, for one trade
        followed minute by minute (T40 24 Dec 2026: an MCX story read the whole chain of 852 captures one by one, 3–11 s).
        snapshot() then answers those captures from this set with only these strikes (and the future): a leg reads
        nothing else. Captures with no future_ref keep the full read (its fallback query). Replaces the previous focus
        unless `add` (a second expiry of the same trade)."""
        if self.mode != "intraday":
            return
        caps = self._captures(expiry, lo_ms - STALE_MS, hi_ms)
        ks = sorted({float(k) for k in strikes if k is not None})
        got: dict[int, Snap] = {}
        for i in range(0, len(caps), 500):
            part = caps[i:i + 500]
            ids = tuple(cid for cid, _ in part)
            at = dict(part)
            with self.conn.cursor() as c:
                c.execute("SELECT id, future_ref FROM option_chain_captures WHERE id IN %s", (ids,))
                for cid, fut in c.fetchall():
                    if _f(fut) is not None:
                        got[int(cid)] = Snap(ms=at[int(cid)], source="intraday", future=_f(fut))
                if ks:
                    c.execute("SELECT capture_id, strike, ce_ltp, ce_bid, ce_ask, pe_ltp, pe_bid, pe_ask, ce_oi, pe_oi FROM option_chain_strikes "
                              "WHERE capture_id IN %s AND strike IN %s", (ids, tuple(ks)))
                    for row in c.fetchall():
                        snap = got.get(int(row[0]))
                        if snap is None:
                            continue
                        k, cl, cb, ca, pl, pb, pa, co, po = row[1:10]
                        snap.chain[float(k)] = {"CE": {"ltp": _f(cl), "bid": _f(cb), "ask": _f(ca), "oi": int(co) if co else None},
                                                "PE": {"ltp": _f(pl), "bid": _f(pb), "ask": _f(pa), "oi": int(po) if po else None}}
        self._focus = {**self._focus, **got} if add else got

    def _load(self, cid: int, ms: int, source: str) -> Snap:
        if source == "intraday" and cid in self._focus:
            return self._focus[cid]
        if cid in self._snap:
            self._snap.move_to_end(cid)
        else:
            snap = Snap(ms=ms, source=source)
            with self.conn.cursor() as c:
                c.execute("SELECT future_ref FROM option_chain_captures WHERE id=%s", (cid,))
                row = c.fetchone()
                snap.future = _f(row[0]) if row else None
                if snap.future is None:  # a weekly capture may carry no future: the newest one stored for the underlying, ≤ STALE_MS old
                    c.execute("SELECT future_ref FROM option_chain_captures WHERE underlying=%s AND future_ref IS NOT NULL "
                              "AND captured_at >= %s AND captured_at <= %s ORDER BY captured_at DESC LIMIT 1",
                              (self.u, _utc(ms - STALE_MS), _utc(ms)))
                    row = c.fetchone()
                    snap.future = _f(row[0]) if row else None
                c.execute("SELECT strike, ce_ltp, ce_bid, ce_ask, pe_ltp, pe_bid, pe_ask, ce_oi, pe_oi FROM option_chain_strikes "
                          "WHERE capture_id=%s", (cid,))
                for row in c.fetchall():
                    k, cl, cb, ca, pl, pb, pa = row[:7]
                    co, po = (row[7], row[8]) if len(row) > 8 else (None, None)  # open interest: the chain's OI bars
                    snap.chain[float(k)] = {"CE": {"ltp": _f(cl), "bid": _f(cb), "ask": _f(ca), "oi": int(co) if co else None},
                                            "PE": {"ltp": _f(pl), "bid": _f(pb), "ask": _f(pa), "oi": int(po) if po else None}}
            self._snap[cid] = snap
            while len(self._snap) > KEEP_SNAPS:
                self._snap.popitem(last=False)
        return self._snap[cid]

    def snapshot(self, ms: int, expiry: date) -> Snap | None:
        """The chain of `expiry` as known at `ms`: intraday = the newest capture at most STALE_MS old; daily_close = the
        day's bhavcopy, only at or after the day's 15:30 close."""
        if self.mode == "daily_close":
            d = ist_day(ms)
            close = int(datetime.combine(d, CLOSE, IST).timestamp() * 1000)
            if ms < close:
                return None
            got = self._captures(expiry, close - 12 * 3600_000, close + 12 * 3600_000)
            return self._load(got[-1][0], close, "bhavcopy") if got else None
        got = [x for x in self._captures(expiry, ms - STALE_MS, ms) if x[1] <= ms]
        return self._load(got[-1][0], got[-1][1], "intraday") if got else None

    def latest_ms(self, before_ms: int) -> int | None:
        with self.conn.cursor() as c:
            c.execute("SELECT MAX(captured_at) FROM option_chain_captures WHERE underlying=%s AND source IN %s AND captured_at <= %s",
                      (self.u, self._sources(), _utc(before_ms)))
            row = c.fetchone()
        return _ms(row[0]) if row and row[0] is not None else None

    def times(self, expiry: date, lo_ms: int, hi_ms: int) -> list[int]:
        if self.mode == "daily_close":
            out, d = [], ist_day(lo_ms)
            while (c := int(datetime.combine(d, CLOSE, IST).timestamp() * 1000)) <= hi_ms:
                if c >= lo_ms:
                    out.append(c)
                d += timedelta(days=1)
            return out
        return [ms for _, ms in self._captures(expiry, lo_ms, hi_ms)]


class SharedDays(Chain):
    """The same chain for many rules priced on the same days (publiclab/search.py, 26 Dec 2026): the strikes one rule
    follows are read once per day and kept for the next rule, instead of once per trade. Same answers as Chain. Walk
    the days in order; the last KEEP_DAYS expiry days stay in memory, with only the strikes that were asked for."""

    KEEP_EXPIRY_DAYS = 512

    def __init__(self, conn, underlying: str, mode: str = "intraday"):
        super().__init__(conn, underlying, mode)
        self._held: OrderedDict[tuple, tuple[dict[int, Snap], set[float]]] = OrderedDict()
        self._futs: OrderedDict[date, tuple[list[int], list[float]]] = OrderedDict()
        self._open: list[dict[int, Snap]] = []

    def unfocus(self) -> None:
        self._open = []

    def focus(self, expiry: date, strikes, lo_ms: int, hi_ms: int, add: bool = False) -> None:
        if self.mode != "intraday":
            return
        ks = {float(k) for k in strikes if k is not None}
        days, d, last = [], ist_day(lo_ms - STALE_MS), ist_day(hi_ms)
        while d <= last:
            days.append(self._hold(expiry, d, ks))
            d += timedelta(days=1)
        self._open = self._open + days if add else days

    def _hold(self, expiry: date, day: date, ks: set[float]) -> dict[int, Snap]:
        k = (expiry, day)
        if k not in self._held:
            mss, ids = self._day(expiry, day)
            snaps = {cid: Snap(ms=ms, source="intraday") for ms, cid in zip(mss, ids)}
            for i in range(0, len(ids), 500):
                with self.conn.cursor() as c:
                    c.execute("SELECT id, future_ref FROM option_chain_captures WHERE id IN %s", (tuple(ids[i:i + 500]),))
                    for cid, fut in c.fetchall():
                        snaps[int(cid)].future = _f(fut)
            for s in snaps.values():
                if s.future is None:
                    s.future = self._future_at(s.ms)
            self._held[k] = (snaps, set())
            while len(self._held) > self.keep:
                self._held.popitem(last=False)
        self._held.move_to_end(k)
        snaps, have = self._held[k]
        new, ids = tuple(sorted(ks - have)), list(snaps)
        for i in range(0, len(ids) if new else 0, 500):
            with self.conn.cursor() as c:
                c.execute("SELECT capture_id, strike, ce_ltp, ce_bid, ce_ask, pe_ltp, pe_bid, pe_ask, ce_oi, pe_oi FROM option_chain_strikes "
                          "WHERE capture_id IN %s AND strike IN %s", (tuple(ids[i:i + 500]), new))
                for cid, strike, cl, cb, ca, pl, pb, pa, *_ in c.fetchall():
                    snaps[int(cid)].chain[float(strike)] = {"CE": {"ltp": _f(cl), "bid": _f(cb), "ask": _f(ca)}, "PE": {"ltp": _f(pl), "bid": _f(pb), "ask": _f(pa)}}
        have.update(new)
        return snaps

    def _future_at(self, ms: int) -> float | None:
        """The newest future stored for the underlying, at most STALE_MS old (a weekly capture may carry none)."""
        day = ist_day(ms)
        if day not in self._futs:
            lo = int(datetime.combine(day, time(0), IST).timestamp() * 1000)
            with self.conn.cursor() as c:
                c.execute("SELECT captured_at, future_ref FROM option_chain_captures WHERE underlying=%s AND future_ref IS NOT NULL "
                          "AND captured_at >= %s AND captured_at < %s ORDER BY captured_at", (self.u, _utc(lo), _utc(lo + 86_400_000)))
                rows = [(_ms(at), float(f)) for at, f in c.fetchall()]
            self._futs[day] = ([t for t, _ in rows], [f for _, f in rows])
            while len(self._futs) > self.keep:
                self._futs.popitem(last=False)
        ts, fs = self._futs[day]
        i = bisect_right(ts, ms) - 1
        return fs[i] if i >= 0 and ts[i] >= ms - STALE_MS else None

    def _load(self, cid: int, ms: int, source: str) -> Snap:
        for snaps in self._open if source == "intraday" else ():
            if cid in snaps:
                return snaps[cid]
        return super()._load(cid, ms, source)


class HeldDays(SharedDays):
    """SharedDays for rules whose trades stay open for weeks (28 Dec 2026): a whole month of days stays in memory, and the price
    a leg would close at (options/position._quote_close) is worked out once for all rules that hold the same contract."""

    keep = 32

    def __init__(self, conn, underlying: str, mode: str = "intraday"):
        super().__init__(conn, underlying, mode)
        self.closes: dict[str, dict[tuple, dict[int, tuple]]] = {}  # expiry -> (strike, kind, bought) -> ms -> its closing price

    def focus(self, expiry: date, strikes, lo_ms: int, hi_ms: int, add: bool = False) -> None:
        for e in [e for e in self.closes if e < ist_day(lo_ms).isoformat()]:
            del self.closes[e]
        super().focus(expiry, strikes, lo_ms, hi_ms, add)


def connect():
    from bots.tradegenome_sentinel.store import db
    return db.connect()

