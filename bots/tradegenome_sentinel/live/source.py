"""Live source for the replay viewer: the gated history, the archived 1M candles (MySQL) and the live 1M feed, run
through the unchanged lq-0.5 builders. It produces exactly the shapes db_source produces (facts with
confirmed_at_ms / events with at_ms, regime rows), so the page's existing replay clock, stateAt projection,
markers and inspector are reused — there is no second replay engine.

Precedence per minute: gated cache > archive > live (an earlier source is never overwritten; differing later copies
are counted as conflicts). Higher timeframes are built only by data/session_series.build from completed 1M minutes,
so a bucket that has not closed (or has a missing minute) is never a completed bar. Provisional minutes (forming, or
closed but not yet settled — live/feed.py) make each timeframe's unfinished candle(s), for display only, flagged
`forming`.

Facts are rebuilt in the background whenever new completed minutes arrive (one build at a time; a full lq-0.5 build
takes ~35 s). Each rebuild is checked against the previous one: a fact or event already shown that changes is
recorded as a REVISION and surfaced — never applied silently. On the first build, facts confirmed within the gated
period are compared with the loaded lq-0.5 snapshot (`consistency`). Live facts are NOT a gated research dataset and
are never written to the database.
"""
from __future__ import annotations

import threading
import time
from types import MappingProxyType
from datetime import datetime, timedelta, timezone
from decimal import Decimal

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data import calendars
from bots.tradegenome_sentinel.data.aggregate import MINUTE, Aggregated, aggregate
from bots.tradegenome_sentinel.data.bars import AGGREGATED, Bar, Timeframe, bucket_open
from bots.tradegenome_sentinel.data.session_series import HISTORY_START, SessionSeries, build
from bots.tradegenome_sentinel.data.sessions import WEEKEND, bar_closed, closed
from bots.tradegenome_sentinel.instrument import pipeline
from bots.tradegenome_sentinel.instrument import profile as ip
from bots.tradegenome_sentinel.facts.regime import REGIME_02, REGIME_TFS, regime
from bots.tradegenome_sentinel.live.feed import LiveFeed
from bots.tradegenome_sentinel import observer_mtf
from bots.tradegenome_sentinel.viewer import gc_watch
from bots.tradegenome_sentinel.viewer.db_source import day_view
from bots.tradegenome_sentinel.facts import zones01_reject as zr
from bots.tradegenome_sentinel.setups import zone_setup as zsu
from bots.tradegenome_sentinel.facts import zones01_stream as zs
from bots.tradegenome_sentinel.viewer import zones01_overlay as z01
from bots.tradegenome_sentinel.viewer import entry_overlay as eo
from bots.tradegenome_sentinel.facts import entry_zones as ez

UTC = timezone.utc
LIVE_DEFINITION = definition.LQ05
LIVE_SPAN = timedelta(days=1)  # open-market time a Live view covers, ending at the newest completed minute
# Chart candle modes (display only; facts, regime, zones and alerts always use market-hours bars). Owner rule, 16 Nov
# 2026: OANDA style is the default; the CoinDCX weekend is an option.
#   market  — session bars: the weekend, the daily break and listed closed days left out, like TradingView OANDA
#   weekend — market hours plus the Saturday / Sunday candles CoinDCX trades; the daily break and holidays stay out
#   all     — every CoinDCX candle, 24/7: the weekend, holidays and the daily break too (matches CoinDCX exactly)
HOURS_MARKET, HOURS_WEEKEND, HOURS_ALL = "market", "weekend", "all"
HOURS = (HOURS_MARKET, HOURS_WEEKEND, HOURS_ALL)
OLDER_MAX = 1000  # candles per scroll-back request
_QUARTER = timedelta(minutes=15)
_EPOCH = datetime(1970, 1, 1, tzinfo=UTC)
_MS_CACHE: dict[tuple[datetime, timedelta], datetime] = {}


def market_start(end: datetime, span: timedelta) -> datetime:
    """The latest instant t such that [t, end) holds at least `span` of open-market time, so a Live window counts
    market hours, not clock hours (a Monday morning reaches back into Friday). Counted in quarter-hour steps: closed
    windows start and end on whole hours, so only the step cut by `end` itself is approximate (at most 15 minutes)."""
    hit = _MS_CACHE.get((end, span))
    if hit is not None:
        return hit
    t = end - (end - _EPOCH) % _QUARTER
    acc = end - t if closed(t) is None else timedelta(0)
    stop = end - span - timedelta(days=60)  # far beyond any closed window; a guard, never reached in practice
    while acc < span and t > stop:
        t -= _QUARTER
        if closed(t) is None:
            acc += _QUARTER
    if len(_MS_CACHE) > 256:
        _MS_CACHE.clear()
    _MS_CACHE[(end, span)] = t
    return t


def weekend_shown(opened_at: datetime, tf: Timeframe) -> bool:
    """A `tf` bucket drawn in HOURS_WEEKEND: any session bucket, plus a bucket lying in the weekend. A bucket wholly
    inside the daily break or a listed closed day stays out, as in market hours."""
    return bar_closed(opened_at, tf) in (None, WEEKEND)


def extra_rows(m1: dict[datetime, Bar], tf: Timeframe, ws: datetime, end: datetime, hours: str) -> list[dict]:
    """The complete `tf` buckets of the stored minutes in [ws, end) shown in HOURS_WEEKEND (session + weekend) or
    HOURS_ALL (every bucket). A bucket with a missing minute is left out, as for session bars; nothing is filled."""
    sub = {t: b for t, b in m1.items() if ws <= t < end}
    rows = []
    for o, b in sorted(aggregate(sub, tf).bars.items()):
        c = o + tf.delta
        if o >= ws and c <= end and (hours == HOURS_ALL or weekend_shown(o, tf)):
            rows.append(bar_row(o, c, b))
    return rows


def ms(t: datetime) -> int:
    return int(t.timestamp() * 1000)


def candle_bar(c) -> Bar:
    return Bar(Timeframe.M1, datetime.fromtimestamp(c.open_ms / 1000, UTC), c.open, c.high, c.low, c.close, c.volume)


class BarRows:
    """A series' valid candles as (open time, close time, bar), read from its entries when asked: a list of tuples per
    build held ~50 MB per chart (doc 96 §7.5)."""

    def __init__(self, series: SessionSeries) -> None:
        self._entries = series.entries
        self._n = sum(1 for e in series.entries if e.valid)

    def __iter__(self):
        return ((e.opened_at, e.closes_at, e.bar) for e in self._entries if e.valid)

    def __len__(self) -> int:
        return self._n

    def __getitem__(self, i):
        return list(self)[i]


def fact_dict(f) -> dict:
    return {"id": f.id, "kind": f.kind, "tf": f.tf, "side": f.side, "price": str(f.price),
            "formed_at": f.formed_at.isoformat(), "confirmed_at": f.confirmed_at.isoformat(),
            "confirmed_at_ms": ms(f.confirmed_at), "derived_from": list(f.derived_from),
            "attributes": {k: (v.isoformat() if isinstance(v, datetime) else v) for k, v in f.attributes.items()},
            "events": [{"kind": e.kind, "at": e.at.isoformat(), "at_ms": ms(e.at),
                        "attributes": {k: str(v) if isinstance(v, Decimal) else v for k, v in e.attributes.items()}}
                       for e in f.events]}


def regime_dict(r) -> dict:
    return {"opened_at": r.opened_at.isoformat(), "at": r.at.isoformat(), "at_ms": ms(r.at), "label": r.label,
            "structure": r.structure, "volatility": r.volatility, "atr": None if r.atr is None else str(r.atr)}


def bar_row(o: datetime, c: datetime, b: Bar) -> dict:
    return {"t": int(o.timestamp()), "ct": int(c.timestamp()), "o": str(b.open), "h": str(b.high), "l": str(b.low),
            "c": str(b.close), "v": None if b.volume is None else str(b.volume)}


def fact_signature(f: dict, upto_ms: int) -> tuple:
    return (f["kind"], f["tf"], f["side"], Decimal(f["price"]), f["formed_at"][:19], f["confirmed_at_ms"],
            tuple((e["kind"], e["at_ms"]) for e in f["events"] if e["at_ms"] <= upto_ms))


def compare_facts(old: list[dict], new: list[dict], upto_ms: int) -> list[str]:
    """Ids of facts confirmed by `upto_ms` in `old` whose content or events up to `upto_ms` differ (or vanished) in
    `new` — plus facts in `new` that claim a confirmation by `upto_ms` but were absent from `old`."""
    a = {f["id"]: fact_signature(f, upto_ms) for f in old if f["confirmed_at_ms"] <= upto_ms}
    b = {f["id"]: fact_signature(f, upto_ms) for f in new if f["confirmed_at_ms"] <= upto_ms}
    return sorted(k for k in a.keys() | b.keys() if a.get(k) != b.get(k))


SESSION_LOOKBACK = timedelta(days=10)  # longer than any closed window (weekend joined to a listed closed day)


def last_session_minute(m1: dict[datetime, Bar], end: datetime) -> datetime | None:
    """Open time of the newest stored open-market minute before `end`: the last completed session bar closes one minute
    later. Minutes inside a closed window (weekend, daily break, listed closed day) are skipped; they are fresh feed
    data but never complete a session bar."""
    t, stop = end - MINUTE, end - SESSION_LOOKBACK
    while t >= stop:
        if t in m1 and closed(t) is None:
            return t
        t -= MINUTE
    return None


def provisional_bars(m1: dict[datetime, Bar], pending: list, tf: Timeframe) -> list[dict]:
    """Unfinished candles of `tf` (display only), oldest first: one per bucket touched by a provisional minute (the
    forming minute, and a closed minute still settling), built from the stored minutes of that bucket plus the
    provisional ones. Every such candle is flagged `forming`; it is never a completed bar."""
    by_bucket: dict[datetime, list[Bar]] = {}
    for c in pending:
        b = candle_bar(c)
        by_bucket.setdefault(bucket_open(b.opened_at, tf), []).append(b)
    out = []
    for start, prov in sorted(by_bucket.items()):
        last = max(b.opened_at for b in prov)
        minutes, missing, t = [], 0, start
        prov_at = {b.opened_at: b for b in prov}
        while t <= last:
            if t in prov_at:
                minutes.append(prov_at[t])
            elif t in m1:
                minutes.append(m1[t])
            elif closed(t) is None:
                missing += 1
            t += MINUTE
        vol = None if any(b.volume is None for b in minutes) else sum((b.volume for b in minutes), Decimal(0))
        out.append({"t": int(start.timestamp()), "ct": int((start + tf.delta).timestamp()), "o": str(minutes[0].open),
                    "h": str(max(b.high for b in minutes)), "l": str(min(b.low for b in minutes)),
                    "c": str(minutes[-1].close), "v": None if vol is None else str(vol), "forming": True,
                    "missing_minutes": missing, "provisional_minutes": len(prov)})
    return out


MTF_VERIFY_EVERY = 3  # owner 10 Dec 2026 "every page is slow": the MTF part check ran every rebuild (~¼ of a viewer's
# CPU, py-spy); now every 3rd rebuild, each part still checked every 27 rebuilds (the other speed-ups: every 15)
Z01_CHECK_EVERY = 15  # doc 96 D2: compare zone reuse with the full evaluation every 15 builds (~15 min)


class LiveSource:
    def __init__(self, gated_m1: dict[datetime, Bar], gated_end: datetime, archive_m1: dict[datetime, Bar],
                 feed: LiveFeed, gated_source: dict | None, windows: dict[Timeframe, timedelta],
                 history_start: datetime = HISTORY_START, profile: ip.Profile | None = None) -> None:
        self.history_start = history_start
        self.profile = profile or ip.get()  # the market's price-unit values (instrument/profile.py); default gold
        self.synthetic: list[datetime] = []  # filled no-trade minutes of the newest build (profile rule)
        # read-only: the resumable path trusts that gated minutes never change in this process (Bars are frozen)
        self.gated_m1, self.gated_end, self.archive_m1 = MappingProxyType(dict(gated_m1)), gated_end, archive_m1
        self.feed, self.gated_source, self.windows = feed, gated_source, windows
        self.lock = threading.Lock()
        self.snap: dict | None = None
        self.building = False
        self.building_since: datetime | None = None  # when the running build started (live/build_watch.py)
        self.watch = None  # live/build_watch.BuildWatch, started by the viewer
        self.on_built, self.publish_error = None, None  # doc 96 W1: called with each finished build
        self.build_error: str | None = None
        self.revisions: list[dict] = []
        self.consistency: dict | None = None
        self.conflicts = 0
        self._again = False
        self._live_bars: dict[int, Bar] = {}  # per recorded minute (open ms), see _bar_of
        self.after_build: list = []  # called after each finished build (viewer/state.py: idle EMA rows dropped)
        self._bars_cache: dict[str, tuple] = {}  # per candle mode (HOURS)
        self._m1_cache: tuple | None = None  # (feed version, archive size, merged m1)
        self._heavy_cache: tuple | None = None  # live_view's facts / regime / mtf / zones for (build, start, end)
        self._series_cache: tuple | None = None  # the previous build's (m1, aggregated bars, series, end), see _series
        self.last_session_open: datetime | None = None  # newest open-market minute, set by latest_bars
        self.latest_close: tuple[datetime, Decimal] | None = None  # newest completed minute (open, close)
        self.mtf_cache = observer_mtf.TfCache()
        self.timings: list[dict] = []  # last rebuilds' timings (D-8 measurement)
        # Resumable path (state/resumable.py): keeps only rows live can serve (the live span plus each timeframe's
        # look-back before the gated end) and re-fingerprints only entries after the gated end.
        look = {tf.label: w for tf, w in windows.items()}
        look.setdefault("30M", look.get("1H", timedelta(0)))
        span_start = market_start(gated_end, LIVE_SPAN)  # the earliest Live window start (live ends after gated_end)
        keep = {tf: ms(span_start - w) for tf, w in look.items()}
        self.mtf_store = observer_mtf.ResumableStore(keep, gated_end) if observer_mtf.RESUMABLE else None
        self._mtf_full_verified = False
        self.mtf_verify: dict | None = None
        # zone-0.1 over the recorded live stream (viewer/zones01_overlay.py), from a fixed start
        self.z01_start = z01.live_start(gated_end, history_start)
        self.z01_error: str | None = None
        # doc 96 B1a: the zone series history is reused between builds (exact). Every Z01_CHECK_EVERY-th build also
        # runs the full evaluation and compares; a mismatch or an error switches reuse off for this process and the
        # same build serves the full answer (D3: the worst case is "as before", never "wrong").
        self.z01_reuse = zs.SeriesReuse()
        self.z01_reuse_off: str | None = None
        self.z01_builds = 0
        self.z01_check: dict = {}
        # doc 96 B3b: the regime-0.2 rows (15M / 1H / 4H) step by step with the proven resumable scanners (the same
        # rules as the batch regime(); tests/test_sentinel_resumable.py), checked against the full batch on the first
        # and every Z01_CHECK_EVERY-th build; a mismatch or an error switches them off and serves the full rows.
        from bots.tradegenome_sentinel.state.resumable import ResumableTf
        self.r02 = {tf: ResumableTf(tf.label, False, True, trusted_until=gated_end, to_regime=regime_dict) for tf in REGIME_TFS}
        self.r02_off: str | None = None
        self.r02_builds = 0
        self.r02_check: dict = {}
        # doc 96 B3c: finished liquidity lifecycles kept between builds (exact), checked like the others
        from bots.tradegenome_sentinel.facts.liquidity import LifecycleMemo
        self.liq_memo = LifecycleMemo()
        self.liq_memo_off: str | None = None
        self.liq_builds = 0
        self.liq_check: dict = {}
        self._series_cut = None
        self.zsu_fast_off: str | None = None  # doc 96 B1d: setups' fast target lookup, checked like the zones
        self.zsu_check: dict = {}
        self.ez_error: str | None = None  # ez-0.1 entry / exit zones (viewer/entry_overlay.py)
        self._ez_days: dict = {}  # completed live days' payloads, by day start

    def _bar_of(self, c) -> Bar:
        """candle_bar, one Bar per recorded minute kept for as long as its candle's values are the same objects: every
        build used to make a second copy of every live minute (doc 96 §7.5)."""
        b = self._live_bars.get(c.open_ms)
        if b is None or b.open is not c.open or b.high is not c.high or b.low is not c.low or b.close is not c.close \
                or b.volume is not c.volume:
            b = self._live_bars[c.open_ms] = candle_bar(c)
        return b

    # ---- 1M history ------------------------------------------------------------------------------------------
    def merged_m1(self) -> dict[datetime, Bar]:
        m = dict(self.gated_m1)
        conflicts = 0
        for t, b in self.archive_m1.items():
            if t >= self.gated_end and t not in m:
                m[t] = b
        with self.feed.lock:
            live = list(self.feed.candles.values())
        for c in live:
            b = self._bar_of(c)
            if b.opened_at < self.gated_end:
                continue
            have = m.get(b.opened_at)
            if have is None:
                m[b.opened_at] = b
            elif (have.ohlc, have.volume) != (b.ohlc, b.volume):
                conflicts += 1
        self.conflicts = conflicts
        m, self.synthetic = pipeline.fill_no_trade(self.profile, m)  # no-trade minutes (profile rule; gold: none)
        return m

    # ---- session series ---------------------------------------------------------------------------------------
    def _series(self, m1: dict[datetime, Bar], end: datetime) -> dict[Timeframe, SessionSeries]:
        """aggregate + build over `m1`, reusing the previous build for every 4H bucket before the first minute that
        differs from it (every timeframe's buckets fit inside a 4H bucket). A removed minute, or a change at the start
        of the history, recomputes everything. The result equals the full computation (tests/test_sentinel_live.py)."""
        prev = self._series_cache
        cut = None
        if prev is not None and all(t in m1 for t in prev[0]):
            old = prev[0]
            first = min((t for t, b in m1.items() if (was := old.get(t)) is not b and was != b), default=end)
            cut = bucket_open(min(first, prev[3] - MINUTE), Timeframe.H4)  # never past the old end: a hole keeps its entries
            if cut <= self.history_start:
                cut = None
        if cut is None:
            bars = {tf: aggregate(m1, tf).bars for tf in AGGREGATED}
            series = {tf: build(tf, m1, {t: Aggregated(t, bars[t]) for t in AGGREGATED}, end, start=self.history_start)
                      for tf in (Timeframe.M1, *AGGREGATED)}
        else:
            recent = {t: b for t, b in m1.items() if t >= cut}
            bars = {}
            for tf in AGGREGATED:
                bars[tf] = {t: b for t, b in prev[1][tf].items() if t < cut}
                bars[tf].update(aggregate(recent, tf).bars)
            aggs = {tf: Aggregated(tf, bars[tf]) for tf in AGGREGATED}
            series = {}
            for tf in (Timeframe.M1, *AGGREGATED):
                kept = prev[2][tf]
                series[tf] = SessionSeries(tf, kept.entries[:kept.first_index_from(cut)] + build(tf, m1, aggs, end, start=cut).entries)
        self._series_cache = (m1, bars, series, end)
        self._series_cut = cut  # doc 96 B3c: the first instant whose data may differ from the previous build (None: all)
        return series

    # ---- mtf display layer ------------------------------------------------------------------------------------
    def _mtf(self, series: dict) -> dict:
        """Resumable when enabled and healthy, verified against fresh full recomputations: every part on the first
        build, then one part per rebuild in rotation (regime 5M/15M/30M/1H/4H, events 1M/3M/5M/15M — every part every
        9 rebuilds; the proposed struct-0.2 events in their own rotation, one of 1M/3M/5M/15M per rebuild). A mismatch
        or any exception disables the resumable path on the spot, and the SAME rebuild serves the full recomputation —
        unverified resumable rows are never served after a detected problem."""
        store = self.mtf_store
        if store is not None and store.healthy:
            try:
                out = store.compute(series)
                self._mtf_builds = getattr(self, "_mtf_builds", 0) + 1 if self._mtf_full_verified else 0
                t0 = time.perf_counter()
                if not self._mtf_full_verified:
                    _, full = store.verify(series)
                    if store.healthy:
                        store.verify_v2(series, full)
                    self._mtf_full_verified, what, what_v2 = True, "all parts", "all parts"
                elif getattr(self, "_mtf_builds", 0) % MTF_VERIFY_EVERY:
                    what = what_v2 = None
                else:
                    part = store.next_part()
                    store.verify_part(series, part)
                    what, what_v2 = store.part_name(part), None
                    if store.healthy:
                        part_v2 = store.next_part_v2()
                        store.verify_part(series, part_v2)
                        what_v2 = store.part_name(part_v2)
                if what is None:  # not this rebuild's turn: the last check stands
                    return {**out, "verification": store.status()}
                self.mtf_verify = {"at": datetime.now(UTC).isoformat(), "checked": what, "ok": store.healthy,
                                   "count": store.verifications, "seconds": round(time.perf_counter() - t0, 2),
                                   "checked_v2": what_v2}
            except Exception as e:  # the resumable path never fails a rebuild: it is switched off instead
                store.disable(f"error: {type(e).__name__}: {e}"[:200])
            if store.healthy:  # status taken after this rebuild's check: verified_now / resumable_unverified per part
                return {**out, "verification": store.status()}
        mode = "full" if store is None else f"full (resumable disabled: {store.disabled_reason})"
        return {**observer_mtf.compute(series, self.mtf_cache), "mode": mode,
                "verification": {**observer_mtf.FULL_VERIFICATION, "healthy": None if store is None else store.healthy,
                                 "disabled_reason": None if store is None else store.disabled_reason}}

    def _mtf_x(self, series: dict) -> dict:
        """regime-0.4 extras (1M / 3M / 1D, doc 72) beside the regime-0.3 rows: resumable 1M / 3M scanners checked
        against full recomputations (all on the first build, then one every X_VERIFY_EVERY rebuilds); a mismatch or
        an exception switches the extras to full recomputation in the same rebuild, as for the main parts."""
        store = self.mtf_store
        if store is not None and store.x_healthy:
            try:
                out = store.compute_x(series)
                store.check_x(series)
            except Exception as e:  # never fails a rebuild
                store.disable_x(f"error: {type(e).__name__}: {e}"[:200])
            if store.x_healthy:
                return {**out, "verification_x": store.status_x()}
        reason = None if store is None else store.x_disabled_reason
        return {**observer_mtf.compute_x(series, self.mtf_cache),
                "verification_x": {**observer_mtf.FULL_VERIFICATION, "healthy": None if store is None else store.x_healthy,
                                   "disabled_reason": reason}}

    # ---- zone-0.1 ---------------------------------------------------------------------------------------------
    def _stream(self, start: datetime):
        """The recorded stream from `start` (LiveCache arrivals with their fetch times over the gated and archived
        minutes, A-1/A-4) and the processing instant T (the feed clock)."""
        with self.feed.lock:
            live = {(b := self._bar_of(c)).opened_at: (b, self.feed.available_ms.get(t)) for t, c in self.feed.candles.items()}
        T = self._instant(live)
        archive = {t: b for t, b in self.gated_m1.items() if t >= start}
        for t, b in self.archive_m1.items():
            if t >= self.gated_end and t >= start and t not in archive:
                archive[t] = b
        bars = {t: b for t, (b, a) in live.items() if t >= self.gated_end}
        avail = {t: datetime.fromtimestamp(a / 1000, UTC) for t, (b, a) in live.items() if a is not None}
        if self.profile.fills:  # a filled minute is known when the next present minute after it arrives
            full, syn = pipeline.fill_no_trade(self.profile, {**archive, **bars})
            for t in syn:
                if t < self.gated_end:
                    archive[t] = full[t]
                    continue
                nxt = t + MINUTE
                while nxt not in bars and nxt not in archive:
                    nxt += MINUTE
                bars[t] = full[t]
                if nxt in avail:
                    avail[t] = avail[nxt]
        return z01.live_stream(bars, avail, archive, start), T

    def _instant(self, live: dict | None = None) -> datetime:
        """The processing instant of a build: when the newest data it holds became known (its bus arrival), never the
        wall clock (doc 96 W1, 24 Nov 2026: the worker and the chart page built the same minute seconds apart, and a
        bar arriving between the two was a hole in one and present in the other — 24 of 1,402 minutes differed). The
        same data now gives the same answer in every process; nothing is shown before it was knowable."""
        if live is None:
            with self.feed.lock:
                avail = list(self.feed.available_ms.values())
        else:
            avail = [int(a.timestamp() * 1000) if isinstance(a, datetime) else a for _, a in live.values() if a is not None]
        now = self.feed.clock()
        if not avail:
            return now
        return min(now, datetime.fromtimestamp(max(avail) / 1000, UTC))

    def _facts(self, series: dict) -> list:
        """pipeline.facts with finished liquidity lifecycles kept between builds (doc 96 B3c); identical facts."""
        if self.liq_memo_off is not None:
            return pipeline.facts(self.profile, series)
        try:
            self.liq_memo.advance(self._series_cut)
            facts = pipeline.facts(self.profile, series, memo=self.liq_memo)
        except Exception as e:  # never fails a rebuild: switched off, the full facts are served
            self.liq_memo_off = f"error: {type(e).__name__}: {e}"[:200]
            return pipeline.facts(self.profile, series)
        self.liq_builds += 1
        if self.liq_builds == 1 or self.liq_builds % Z01_CHECK_EVERY == 0:
            t0 = time.perf_counter()
            want = pipeline.facts(self.profile, series)
            ok = [fact_dict(f) for f in want] == [fact_dict(f) for f in facts]
            self.liq_check = {"at": datetime.now(UTC).isoformat(), "ok": ok, "seconds": round(time.perf_counter() - t0, 2),
                              "count": self.liq_check.get("count", 0) + 1}
            if not ok:
                self.liq_memo_off = "mismatch with the full liquidity facts"
                return want
        return facts

    def _regimes(self, series: dict) -> dict:
        """regime-0.2 rows per REGIME_TFS: resumable when on (doc 96 B3b), else the full batch; identical either way."""
        def full() -> dict:
            return {tf.label: [regime_dict(r) for r in regime(series[tf], definition.regime_version())] for tf in REGIME_TFS}
        if self.r02_off is not None or definition.regime_version() != REGIME_02:
            return full()
        try:
            for tf, rt in self.r02.items():
                rt.update(series[tf])
            out = {tf.label: list(rt.regime_rows) for tf, rt in self.r02.items()}
        except Exception as e:  # never fails a rebuild: switched off, the full rows are served
            self.r02_off = f"error: {type(e).__name__}: {e}"[:200]
            return full()
        self.r02_builds += 1
        if self.r02_builds == 1 or self.r02_builds % Z01_CHECK_EVERY == 0:
            t0 = time.perf_counter()
            want = full()
            ok = want == out
            self.r02_check = {"at": datetime.now(UTC).isoformat(), "ok": ok, "seconds": round(time.perf_counter() - t0, 2),
                              "count": self.r02_check.get("count", 0) + 1}
            if not ok:
                self.r02_off = "mismatch with the full regime-0.2 rows"
                return want
        return out

    def _zones01(self):
        """zone-0.1 of the recorded stream at the processing instant T (the feed clock): every row carries `known_at`
        from the LiveCache fetch times, so nothing is shown before it was knowable. A failure is surfaced, never fatal."""
        try:
            stream, T = self._stream(self.z01_start)
            label = z01.live_source_label(self.z01_start)
            reuse = None if self.z01_reuse_off else self.z01_reuse
            try:
                ov = z01.evaluate(stream, T, label, self.z01_start, reuse=reuse)
            except Exception as e:  # the reuse path never fails a build: switched off, the full answer is served
                if reuse is None:
                    raise
                self.z01_reuse_off = f"error: {type(e).__name__}: {e}"[:200]
                reuse, ov = None, z01.evaluate(stream, T, label, self.z01_start)
            self.z01_builds += 1
            if reuse is not None and (self.z01_builds == 1 or self.z01_builds % Z01_CHECK_EVERY == 0):
                t0 = time.perf_counter()
                full = zs.evaluate(stream, T, self.z01_start)
                ok = full == ov.view and zr.evaluate(stream, full, self.z01_start) == (ov.rejections or {})
                self.z01_check = {"at": datetime.now(UTC).isoformat(), "ok": ok, "seconds": round(time.perf_counter() - t0, 2),
                                  "count": self.z01_check.get("count", 0) + 1}
                if not ok:
                    self.z01_reuse_off = f"mismatch with the full evaluation at {T.isoformat()}"
                    ov = z01.evaluate(stream, T, label, self.z01_start)
            self.z01_error = None
            return ov
        except Exception as e:  # surfaced in the status and the zone panel, never fatal to the facts build
            self.z01_error = f"{type(e).__name__}: {e}"[:300]
            return None

    def _entryzones(self):
        """ez-0.1 at the processing instant over the recorded stream from T's window start. Never fatal."""
        try:
            t0 = time.perf_counter()
            start = ez.window_start(self._instant(), self.history_start)
            stream, T = self._stream(start)
            res = ez.evaluate(stream, T, start, self.profile.units.ez_stop_buffer)
            self.ez_error = None
            return res, round(time.perf_counter() - t0, 2)
        except Exception as e:  # surfaced in the panel, never fatal to the facts build
            self.ez_error = f"{type(e).__name__}: {e}"[:300]
            return None, None

    def entryzones_view(self, snap: dict | None, start: datetime, end: datetime) -> dict:
        r = None if snap is None else snap.get("entryzones")
        if r is None:
            return {"status": "error" if self.ez_error else "pending", "error": self.ez_error,
                    "reason": f"{ez.VERSION} for live data is computed with each facts build"}
        return eo.payload(r, start, end, eo.LIVE_SOURCE, snap["timing"].get("entryzones_s"))

    def entryzones_day(self, start: datetime, end: datetime) -> dict:
        """A live-period UTC day: the current evaluation when the window of the newest build is the day's own, else the
        day's window over the recorded stream evaluated at the day's end (kept once the day is complete)."""
        snap = self.snap
        r = None if snap is None else snap.get("entryzones")
        if r is not None and r.start == ez.window_start(start, self.history_start):
            return self.entryzones_view(snap, start, end)
        if start in self._ez_days:
            return self._ez_days[start]
        T = self.feed.clock()
        try:
            t0 = time.perf_counter()
            w = ez.window_start(start, self.history_start)
            stream, _ = self._stream(w)
            res = ez.evaluate(stream, min(end, T), w, self.profile.units.ez_stop_buffer)
            p = eo.payload(res, start, end, eo.LIVE_SOURCE, round(time.perf_counter() - t0, 2))
        except Exception as e:
            return {"status": "error", "error": f"{type(e).__name__}: {e}"[:300]}
        if end <= T:
            self._ez_days[start] = p
            while len(self._ez_days) > 8:
                self._ez_days.pop(min(self._ez_days))
        return p

    def zones01_view(self, snap: dict | None, start: datetime, end: datetime) -> dict:
        ov = None if snap is None else snap.get("zones01")
        if ov is None:
            return {"status": "error" if self.z01_error else "pending", "error": self.z01_error,
                    "reason": "zone-0.1 for live data is computed with each facts build"}
        return ov.day(start, end)

    # ---- facts ----------------------------------------------------------------------------------------------
    def rebuild(self) -> dict:
        t0 = time.perf_counter()
        m1 = self.merged_m1_cached()  # the page reads the same minutes: one copy, not two
        end = max(m1) + MINUTE
        with definition.active(LIVE_DEFINITION):
            series = self._series(m1, end)
            facts = self._facts(series)  # = liquidity + zone facts, ordered; gold's values by default
            regimes = self._regimes(series)
            t1 = time.perf_counter()
            # regime-0.3 + struct-0.1 display layer (24_…): per-timeframe cache, recomputed only when a timeframe changes
            mtf_series = {**series, Timeframe.M30: observer_mtf.series_m30(m1, end, start=self.history_start)}
            mtf = {**self._mtf(mtf_series), **self._mtf_x(mtf_series)}
        t2 = time.perf_counter()
        source = {"facts": [fact_dict(f) for f in facts], "regime": regimes, "mtf": mtf}
        zones = self._zones01()
        if zones is not None:
            try:  # zsu-0.1 over this build's facts and regime-0.3 rows: rejections closing after `end` wait
                fast = self.zsu_fast_off is None
                zones.add_setups(source["facts"], mtf["regime"], end, fast)
                if fast and (self.z01_builds == 1 or self.z01_builds % Z01_CHECK_EVERY == 0):
                    t_chk = time.perf_counter()
                    ref = zsu.assess_all(zones.view, zones.rejections or {}, source["facts"], mtf["regime"], end, False)
                    ok = ref == zones.setups
                    self.zsu_check = {"at": datetime.now(UTC).isoformat(), "ok": ok,
                                      "seconds": round(time.perf_counter() - t_chk, 2), "count": self.zsu_check.get("count", 0) + 1}
                    if not ok:  # the reference rule wins: fast lookup off for this process, served from now on
                        self.zsu_fast_off = "mismatch with the reference nearest_target"
                        zones.setups = ref
            except Exception as e:
                self.z01_error = f"setups: {type(e).__name__}: {e}"[:300]
        t3 = time.perf_counter()
        entryzones, ez_s = self._entryzones()
        bars = {tf: BarRows(series[tf]) for tf in self.windows}
        missing = [e.opened_at.isoformat() for e in series[Timeframe.M1].entries
                   if not e.valid and e.opened_at >= self.gated_end]
        snap = {"asof": end, "asof_ms": ms(end), "source": source, "bars": bars, "missing_open_minutes": missing,
                "built_at": datetime.now(UTC).isoformat(), "zones01": zones, "entryzones": entryzones,
                "timing": {"facts_and_regime_02_s": round(t1 - t0, 2), "mtf_s": round(t2 - t1, 2),
                           "zones01_s": round(t3 - t2, 2), "entryzones_s": ez_s,
                           "zones01_setups_s": getattr(zones, "setup_seconds", None) if zones is not None else None,
                           "liquidity_memo": {"on": self.liq_memo_off is None, "off_reason": self.liq_memo_off,
                                              "kept": len(self.liq_memo.done), "hits": self.liq_memo.hits,
                                              "misses": self.liq_memo.misses, "check": self.liq_check},
                           "setups_fast": {"on": self.zsu_fast_off is None, "off_reason": self.zsu_fast_off,
                                           "check": self.zsu_check},
                           "regime02_resumable": {"on": self.r02_off is None, "off_reason": self.r02_off,
                                                  "check": self.r02_check},
                           "zones01_reuse": {"on": self.z01_reuse_off is None, "off_reason": self.z01_reuse_off,
                                             "reused": self.z01_reuse.reused, "full": self.z01_reuse.full,
                                             "check": self.z01_check},
                           "mtf_steps_s": mtf["timings"], "mtf_cache_hits": mtf["cache_hits"],
                           "mtf_mode": mtf.get("mode"), "mtf_verify": self.mtf_verify}}
        self.timings = (self.timings + [snap["timing"]])[-30:]
        with self.lock:
            prev = self.snap
            if prev is not None:
                changed = compare_facts(prev["source"]["facts"], source["facts"], prev["asof_ms"])
                if changed:
                    self.revisions.append({"detected_at": snap["built_at"], "upto": prev["asof"].isoformat(),
                                           "fact_ids": changed[:50], "count": len(changed)})
            if self.consistency is None and self.gated_source is not None:
                upto = ms(self.gated_end)
                diff = compare_facts(self.gated_source["facts"], source["facts"], upto)
                self.consistency = {"compared_upto": self.gated_end.isoformat(), "differing_facts": len(diff),
                                    "examples": diff[:10]}
            self.snap = snap
        return snap

    def request_rebuild(self) -> None:
        with self.lock:
            if self.building:
                self._again = True
                return
            self.building, self._again = True, False
            self.building_since = datetime.now(UTC)
            gen = self._gen = getattr(self, "_gen", 0) + 1
        threading.Thread(target=self._build_loop, args=(gen,), daemon=True).start()

    def force_rebuild(self) -> None:
        """A fresh build beside a hung one (live/build_watch.py): the hung thread, if it ever ends, changes nothing."""
        with self.lock:
            self.building, self._again = True, False
            self.building_since = datetime.now(UTC)
            gen = self._gen = getattr(self, "_gen", 0) + 1
        threading.Thread(target=self._build_loop, args=(gen,), daemon=True).start()

    def _build_loop(self, gen: int = 0) -> None:
        while True:
            try:
                snap = self.rebuild()
                self.build_error = None
                if self.on_built is not None:  # doc 96 W1: the build's result leaves the process (shadow / worker)
                    try:
                        self.on_built(snap)
                    except Exception as e:  # noqa: BLE001 - publishing never breaks the build
                        self.publish_error = f"{type(e).__name__}: {e}"[:300]
                self._bias_sync(snap)
                for f in self.after_build:
                    f()
                gc_watch.trim()
            except Exception as e:  # surfaced in the status and the build log (live/build_watch.py), never hidden
                self.build_error = f"{type(e).__name__}: {e}"[:300]
            with self.lock:
                if gen != getattr(self, "_gen", 0):
                    return  # a fresh build replaced this (hung) one
                if not getattr(self, "_again", False):
                    self.building = False
                    self.building_since = None
                    return
                self._again = False
                self.building_since = datetime.now(UTC)

    def feed_newest_minute(self) -> datetime | None:
        """Close time of the newest recorded minute (what a complete build reaches: rebuild's `asof`)."""
        newest = self.feed.newest_ms()
        return None if newest is None else datetime.fromtimestamp(newest / 1000, UTC) + MINUTE

    # ---- views ----------------------------------------------------------------------------------------------
    def status(self) -> dict:
        s = self.feed.status()
        snap = self.snap
        watch = getattr(self, "watch", None)
        s.update({"build_health": None if watch is None else watch.health(),
                  "facts_asof": None if snap is None else snap["asof"].isoformat(), "facts_building": self.building,
                  "facts_error": self.build_error, "fact_revisions": self.revisions[-5:],
                  "fact_revision_count": sum(r["count"] for r in self.revisions), "consistency": self.consistency,
                  "source_conflicts": self.conflicts, "definition": LIVE_DEFINITION, "bias_sync": getattr(self, "bias_sync", None),
                  "regime_version": definition.REGIME_VERSION[LIVE_DEFINITION], "gated_end": self.gated_end.isoformat(),
                  "last_session_bar_close": None if self.last_session_open is None
                  else (self.last_session_open + MINUTE).isoformat(),
                  "missing_open_minutes": [] if snap is None else snap["missing_open_minutes"][-20:],
                  "missing_open_minute_count": 0 if snap is None else len(snap["missing_open_minutes"]),
                  "mtf": {"regime_version": observer_mtf.REGIME_03, "struct_version": observer_mtf.se.VERSION,
                          **observer_mtf.v2_header(), **observer_mtf.x_header(),
                          "last_timing": self.timings[-1] if self.timings else None,
                          "rebuilds_timed": len(self.timings),
                          "zones01": {"start": self.z01_start.isoformat(), "error": self.z01_error,
                                      "last_seconds": self.timings[-1].get("zones01_s") if self.timings else None},
                          "resumable": None if self.mtf_store is None else {
                              "healthy": self.mtf_store.healthy, "disabled_reason": self.mtf_store.disabled_reason,
                              "mismatches": self.mtf_store.mismatches, "last_verify": self.mtf_verify,
                              "verification": self.mtf_store.status()}},
                  "label": "ungated live data — lq-0.5 rules applied for observation; not a research dataset"})
        return s

    def day(self, start: datetime, end: datetime, snap: dict | None = None) -> dict | None:
        """Replay day from the latest facts build, or the given one (bars and facts only up to that build's as-of time)."""
        snap = snap if snap is not None else self.snap
        if snap is None:
            return None
        bars = {tf.label: [bar_row(o, c, b) for o, c, b in snap["bars"][tf] if start - w <= o and c <= end]
                for tf, w in self.windows.items()}
        view = day_view(snap["source"], ms(start), ms(end), int(self.windows[Timeframe.H4].total_seconds() * 1000))
        return {"date": start.date().isoformat(), "start": int(start.timestamp()), "end": int(end.timestamp()),
                "bars": bars, **view, "mtf": self.mtf_view(snap, start, end), "source": "live",
                "zones01": self.zones01_view(snap, start, end), "data_end": int(snap["asof"].timestamp())}

    def mtf_lookbacks(self) -> dict[str, int]:
        out = {tf.label: int(w.total_seconds() * 1000) for tf, w in self.windows.items()}
        out.setdefault("30M", out.get("1H", 0))
        return out

    def mtf_view(self, snap: dict | None, start: datetime, end: datetime) -> dict:
        if snap is None or "mtf" not in snap["source"]:
            return {"status": "pending"}
        return {"status": "ready", "source": "live (ungated, closed candles only)",
                **observer_mtf.view(snap["source"]["mtf"], ms(start), ms(end), self.mtf_lookbacks())}

    def _m1_key(self) -> tuple:
        f = self.feed
        return (f.version, getattr(f, "revisions", 0), len(f.candles), len(self.archive_m1))

    def merged_m1_cached(self) -> dict[datetime, Bar]:
        """merged_m1, reused while no stored minute changed (callers only read it)."""
        key = self._m1_key()
        hit = self._m1_cache
        if hit is not None and hit[0] == key:
            return hit[1]
        m1 = self.merged_m1()
        self._m1_cache = (key, m1)
        return m1

    def window_start(self, end: datetime, span: timedelta, hours: str = HOURS_MARKET) -> datetime:
        """Where a window of `span` ending at `end` starts, counted in market hours (both modes: the weekend's candles
        then add to the window rather than crowd out market candles); never before the history."""
        ws = market_start(end, span)
        return max(self.history_start, ws)

    def _rows(self, m1: dict[datetime, Bar], tf: Timeframe, ws: datetime, end: datetime, hours: str) -> list[dict]:
        if hours != HOURS_MARKET:
            return extra_rows(m1, tf, ws, end, hours)
        sub = {t: b for t, b in m1.items() if ws <= t < end}
        s = build(tf, sub, {tf: aggregate(sub, tf)}, end, start=ws)
        return [bar_row(e.opened_at, e.closes_at, e.bar) for e in s.entries if e.valid]

    def latest_bars(self, hours: str = HOURS_MARKET) -> tuple[datetime, dict, dict, dict]:
        """Completed bars of every timeframe up to the newest completed minute (fresher than the facts build), plus
        each timeframe's forming candle. Each timeframe reaches back LIVE_SPAN plus its look-back window, counted in
        market hours; `hours` = weekend adds the Saturday / Sunday candles inside it, all every CoinDCX candle. Completed bars are cached per stored minutes (the same
        object while nothing closed), forming candles per provisional minutes."""
        with self.feed.lock:
            pending = list(self.feed.pending)
        m1key = self._m1_key()
        key = (m1key, tuple(c.content_sha256 for c in pending))
        hit = self._bars_cache.get(hours)
        if hit and hit[0] == key:
            return hit[1]
        m1 = self.merged_m1_cached()
        end = max(m1) + MINUTE
        self.last_session_open = last_session_minute(m1, end)
        self.latest_close = (end - MINUTE, m1[end - MINUTE].close)
        if hit and hit[0][0] == m1key:
            bars = hit[1][1]  # nothing closed since: the same completed bars
        else:
            bars = {tf.label: self._rows(m1, tf, self.window_start(end, LIVE_SPAN + w, hours), end, hours)
                    for tf, w in self.windows.items()}
        forming, settling = {}, {}
        for tf in self.windows:
            prov = provisional_bars(m1, pending, tf)
            forming[tf.label] = prov[-1] if prov else None
            settling[tf.label] = prov[:-1]
        out = (end, bars, forming, settling)
        self._bars_cache[hours] = (key, out)
        return out

    def older_bars(self, tf: Timeframe, before: datetime, n: int, hours: str = HOURS_MARKET) -> dict:
        """Up to `n` completed `tf` candles opening before `before` (scrolling back on the Live chart). Display only:
        no facts or labels come with them. `more` is false once the history start is reached."""
        n = max(1, min(n, OLDER_MAX))
        ws = self.window_start(before, tf.delta * n, hours)
        rows = self._rows(self.merged_m1_cached(), tf, ws, before, hours)
        return {"tf": tf.label, "hours": hours, "before": int(before.timestamp()), "bars": rows[-n:],
                "more": ws > self.history_start}

    def live_view(self, hours: str = HOURS_MARKET) -> dict:
        end, bars, forming, settling = self.latest_bars(hours)
        start = self.window_start(end, LIVE_SPAN)
        snap = self.snap
        hk = None if snap is None else (snap["built_at"], start, end)
        heavy = self._heavy_cache[1] if hk is not None and self._heavy_cache and self._heavy_cache[0] == hk else None
        if heavy is None:
            if snap is None:
                facts, regime_rows = [], {}
            else:
                v = day_view(snap["source"], ms(start), ms(end), int(self.windows[Timeframe.H4].total_seconds() * 1000))
                facts, regime_rows = v["facts"], v["regime"]
            heavy = {"facts": facts, "regime": regime_rows, "mtf": self.mtf_view(snap, start, end),
                     "zones01": self.zones01_view(snap, start, end), "entryzones": self.entryzones_view(snap, start, end)}
            self._heavy_cache = (hk, heavy)
        status = self.status()
        return {"mode": "live", "date": end.date().isoformat(), "start": int(start.timestamp()),
                "end": int(end.timestamp()), "asof": int(end.timestamp()), "hours": hours, "bars": bars,
                "forming": forming, "settling": settling,
                "facts": heavy["facts"], "regime": heavy["regime"], "mtf": heavy["mtf"], "source": "live",
                "zones01": heavy["zones01"], "entryzones": heavy["entryzones"],
                "session": self.session_view(status, forming), "status": status}

    def bias_view(self) -> dict:
        """The trader view (context/trader_view.py, doc 72) at the newest completed minute: every timeframe's newest
        closed label (regime-0.3 rows + regime-0.4 extras), the sentence, the meter and yesterday / last-days location.
        A few hundred bytes for Telegram /bias; read-only."""
        from bots.tradegenome_sentinel.context import trader_view
        from bots.tradegenome_sentinel.data.sessions import last_open_start
        end, bars, forming, _ = self.latest_bars()
        snap = self.snap
        if snap is None or "mtf" not in snap["source"]:
            return {"status": "pending"}
        mtf = snap["source"]["mtf"]
        now_s = int(end.timestamp())
        f1 = forming.get("1M")
        price = float(f1["c"]) if f1 else float(bars["1M"][-1]["c"]) if bars.get("1M") else None
        try:
            open_s = int(last_open_start(end).timestamp())
        except ValueError:
            open_s = now_s
        m1 = [b for b in bars.get("1M", []) if b["t"] >= open_s] + ([f1] if f1 and f1["t"] >= open_s else [])
        today = ({"open": float(m1[0]["o"]), "high": max(float(b["h"]) for b in m1), "low": min(float(b["l"]) for b in m1)}
                 if m1 else None)
        out = trader_view.view({**mtf.get("regime", {}), **mtf.get("regime_x", {})}, mtf.get("bars_1d", []), price, now_s, today)
        status = self.status()
        return {"status": "ready", "feed": status.get("state"), "session_open": status.get("session_open"), **out}

    def record_view(self, trades: list[dict], days: int) -> dict:
        """Your closed journal trades of this market (last `days`) against the labels known at each entry: 4H, and the
        agreement meter of 1D / 4H / 1H / 30M / 15M (context/trader_view.py::record, doc 72 §7). Read-only."""
        from bots.tradegenome_sentinel.context import trader_view
        snap = self.snap
        if snap is None or "mtf" not in snap["source"]:
            return {"status": "pending"}
        mtf = snap["source"]["mtf"]
        regime = {**mtf.get("regime", {}), **mtf.get("regime_x", {}), **snap["source"].get("regime", {})}  # regime-0.2 wins
        return {"status": "ready", "days": days, **trader_view.record(trades, regime)}

    BIAS_SYNC_S = 60

    def _bias_sync(self, snap: dict) -> None:
        """Doc 106: this market's regime labels into market_bias_runs (runs only), at most once a minute. The first
        sync after a start writes the whole history the chart holds; later ones only what changed. Never breaks a build."""
        now = time.monotonic()
        if now - getattr(self, "_bias_synced", -1e9) < self.BIAS_SYNC_S or "mtf" not in snap["source"]:
            return
        self._bias_synced = now
        try:
            from bots.tradegenome_sentinel.alerts import store as alert_store
            from bots.tradegenome_sentinel.context import bias_record
            from bots.tradegenome_sentinel.store import instrument_bars
            from bots.tradegenome_sentinel.store.db import connect
            mtf = snap["source"]["mtf"]
            regime = {**mtf.get("regime", {}), **mtf.get("regime_x", {}), **snap["source"].get("regime", {})}
            if getattr(self, "_bias_conn", None) is None:
                self._bias_conn = connect()
            conn = self._bias_conn
            iid = instrument_bars.instrument_id(conn, alert_store.MARKETS[self.profile.key].pair)
            self.bias_sync = {"at": datetime.now(UTC).isoformat(timespec="seconds"), "written": bias_record.sync(conn, iid, regime), "error": None}
        except Exception as e:  # noqa: BLE001 - the store may be away: said in the status, retried next minute
            self.bias_sync = {"at": datetime.now(UTC).isoformat(timespec="seconds"), "error": f"{type(e).__name__}: {e}"[:200]}
            try:
                self._bias_conn.close()
            except Exception:  # noqa: BLE001
                pass
            self._bias_conn = None

    def bias_at(self, at_ms: list[int]) -> dict:
        """The labels known at each instant (rows closed at or before it, never later ones) for every timeframe, from
        this viewer's own regime rows — the same rows /api/live/bias reads now, so a setup's recorded bias equals the
        chart's (doc 106). Read-only."""
        from bots.tradegenome_sentinel.context import trader_view
        snap = self.snap
        if snap is None or "mtf" not in snap["source"]:
            return {"status": "pending"}
        mtf = snap["source"]["mtf"]
        regime = {**mtf.get("regime", {}), **mtf.get("regime_x", {}), **snap["source"].get("regime", {})}  # as record_view
        first = min((rows[0]["at_ms"] for rows in regime.values() if rows), default=None)
        return {"status": "ready", "first_ms": first,
                "at": {str(ms): [trader_view.row(tf, regime.get(tf, []), ms // 1000) for tf in trader_view.ORDER] for ms in at_ms}}

    def session_view(self, status: dict, forming: dict) -> dict:
        """Market-session state beside feed freshness (epoch seconds, like the view's other times). `latest_price` is
        the newest observed CoinDCX price — the forming minute's close, else the newest completed minute's; while the
        session is closed it is an off-session observation and is in no completed session bar."""
        f1 = forming.get("1M")
        if f1 is not None:
            price, at, provisional = f1["c"], f1["t"], True
        elif self.latest_close is not None:
            price, at, provisional = str(self.latest_close[1]), int(self.latest_close[0].timestamp()), False
        else:
            price = at = provisional = None
        last = self.last_session_open
        around = getattr(calendars.current(), "session_at_or_after", None)  # exchange calendars (NSE) only
        sess = around(datetime.now(timezone.utc)) if around else None
        return {"open": status["session_open"], "window": status["market_window"],
                "session_start": None if sess is None else int(sess[0].timestamp()),
                "session_end": None if sess is None else int(sess[1].timestamp()),
                "feed_fresh": status["feed_fresh"],
                "last_session_bar_close": None if last is None else int((last + MINUTE).timestamp()),
                "latest_price": price, "latest_price_at": at, "latest_price_provisional": provisional}


def archive_m1(conn, since: datetime, pair: str = "B-XAU_USDT") -> dict[datetime, Bar]:
    """Stored 1M candles (the platform's instrument_bars, api-work 14 P3) opening at/after `since`."""
    from bots.tradegenome_sentinel.store import instrument_bars
    rows = instrument_bars.minutes(conn, pair, ms(since), volume=True)
    out = {}
    for t, o, h, lo, cl, v in rows:
        at = datetime.fromtimestamp(t / 1000, UTC)
        out[at] = Bar(Timeframe.M1, at, Decimal(o), Decimal(h), Decimal(lo), Decimal(cl), None if v is None else Decimal(v))
    return out
