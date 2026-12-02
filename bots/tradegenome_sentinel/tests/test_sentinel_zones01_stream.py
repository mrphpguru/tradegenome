"""zone-0.1 over an arrival stream — Phase 2B Slice 3 (28_FVG_OB_ZONES_ZONE_0_1_SPEC.md revision 6 §8; R5-X1 Option A;
gate G3 of 30_PHASE2B_IMPLEMENTATION_READINESS.md §6).

Covers ZT-15 (recovery), ZT-16 (deadline, late correction, A-1 / A-2 / A-4), ZT-17 (formation withholding, A-3),
ZT-20 (live / replay visibility parity, restart), the `known_at` visibility rule, the insert-only stored form, and
final-data equality with the accepted G5 artifact rows.
"""
from __future__ import annotations

import hashlib
import json
from datetime import datetime, timedelta
from decimal import Decimal as D
from pathlib import Path

import pytest

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data.bars import UTC, Bar, Timeframe
from bots.tradegenome_sentinel.data.session_series import build
from bots.tradegenome_sentinel.facts import zones01 as z, zones01_stream as zs
from bots.tradegenome_sentinel.tests.test_sentinel_facts import noisy, utc

REPO = Path(__file__).resolve().parents[3]
M1, M5, M15 = Timeframe.M1, Timeframe.M5, Timeframe.M15
FAST = (M5, M15)
START, END = utc(2026, 4, 13, 0, 0), utc(2026, 4, 16, 0, 0)  # Monday to Thursday 00:00 UTC
SECOND = timedelta(seconds=1)
DATA = noisy(START, END)
G5_ROWS_SHA256 = "f93151d8db9ecda4a95f90b9c57fb4bb09dd735a67b3cbb82c81ea4094086698"


def delayed(data: dict, delays: dict[datetime, timedelta | None]) -> zs.Stream:
    """Final data except the minutes in `delays`: available `close + delay`, or never (None)."""
    out = {}
    for t, b in data.items():
        if t in delays:
            if delays[t] is None:
                continue
            out[t] = zs.Arrival(b, b.closes_at + delays[t])
        else:
            out[t] = zs.Arrival(b, b.closes_at)
    return zs.Stream(out)


def at_deadline(m: datetime, offset: timedelta = timedelta(0)) -> timedelta:
    return z.deadline(m) + offset - (m + z.MINUTE)


def instants(full: zs.View, marks) -> list[datetime]:
    """Every instant at which visibility can flip near the marks: each mark, each row's at and known_at, +- 1 s."""
    pts = set(marks)
    for zs_ in full.zones.values():
        for k in zs_:
            pts |= {k.known_at, k.zone.confirmed_at, *(e.known_at for e in k.events), *(e.event.at for e in k.events)}
    pts |= {c.known_at for cs in full.counts.values() for c in cs} | {c.known_at for c in full.late}
    lo, hi = min(marks) - timedelta(minutes=30), max(marks) + timedelta(minutes=30)
    return sorted({p + d for p in pts if lo <= p <= hi for d in (-SECOND, timedelta(0), SECOND)
                   if START < p + d <= full.T})


def assert_parity(stream: zs.Stream, T_end: datetime, marks, tfs=FAST) -> zs.View:
    """ZT-20: evaluation at each t equals the later evaluation's rows visible at t (at <= t and known_at <= t)."""
    full = zs.evaluate(stream, T_end, START, tfs)
    for t in instants(full, marks):
        assert zs.rows(zs.evaluate(stream, t, START, tfs)) == zs.rows(zs.visible(full, t)), t
    return full


def zone_by_key(view: zs.View, key: str) -> zs.KnownZone | None:
    return next((k for zs_ in view.zones.values() for k in zs_ if k.zone.key == key), None)


@pytest.fixture(scope="module")
def clean():
    return zs.evaluate(zs.final(DATA), END, START, FAST)


@pytest.fixture(scope="module")
def target(clean):
    """A 5M zone with at least two events, the first at least 10 minutes after confirmation, ending before END."""
    return next(k for k in clean.zones["5M"] if len(k.events) >= 2
                and k.events[0].event.at - k.zone.confirmed_at >= timedelta(minutes=10)
                and k.events[-1].event.kind in z.TERMINAL and k.zone.confirmed_at > START + timedelta(hours=6))


# ---- final data: known_at = at, the G1–G5 outputs unchanged -------------------------------------------------------------

def test_final_data_rows_equal_detection_and_lifecycle_and_known_at_equals_at():
    view = zs.evaluate(zs.final(DATA), END, START)
    series = z.build_series(DATA, END, START)
    with definition.active(z.CALENDAR):
        m1 = build(M1, DATA, None, END, start=START)
    for tf in z.ZONE_TFS:
        det = z.detect(series[tf])
        L = z.lifecycles(det, series[tf], m1, END)
        assert [k.zone for k in view.zones[tf.label]] == det.zones
        assert all(tuple(e.event for e in k.events) == L[k.zone.key].events for k in view.zones[tf.label])
        assert all(k.known_at == k.zone.confirmed_at and all(e.known_at == e.event.at for e in k.events)
                   for k in view.zones[tf.label])
    assert view.unresolved is None and view.late == ()
    assert all(c.known_at == c.count.at for cs in view.counts.values() for c in cs)
    facts, events = zs.records(view)
    assert all(zs.KNOWN_AT not in f["attributes"] for f in facts.values())
    assert all(zs.KNOWN_AT not in a for a in events.values())


def test_final_data_with_a_hole_still_has_known_at_equal_to_at():
    """§8.6 (revision 6): on final data no row waits for a deadline — the post-gap ATR warm-up (14 bars of at least
    5 minutes) outlasts the 60 open minutes of D(u), and a lifecycle reaching the hole ends at z_gap = D(m*)."""
    holes = [START + timedelta(hours=h, minutes=17) for h in (9, 20, 33, 47, 58)]
    view = zs.evaluate(zs.final({t: b for t, b in DATA.items() if t not in holes}), END, START)
    assert any(e.event.kind == z.Z_GAP for zs_ in view.zones.values() for k in zs_ for e in k.events)
    for zs_ in view.zones.values():
        for k in zs_:
            assert k.known_at == k.zone.confirmed_at and all(e.known_at == e.event.at for e in k.events)


def test_final_data_parity_is_the_prefix_property(clean):
    assert_parity(zs.final(DATA), END, [START + timedelta(hours=30), START + timedelta(hours=50, minutes=3)])


@pytest.fixture(scope="module")
def gated_dev():
    from bots.tradegenome_sentinel.data import gate
    if not gate.CACHE_1M.exists():
        pytest.skip("the gated cache is not on this machine")
    from bots.tradegenome_sentinel.research.zones01 import build as zb
    return zb.gated_development()[0]


def test_g5_development_rows_are_reproduced_through_the_stream(gated_dev):
    """The accepted G5 artifact's rows (rows sha256 f93151d8…) from `evaluate` over the final development stream."""
    from bots.tradegenome_sentinel.research.zones01 import build as zb
    view = zs.evaluate(zs.final(gated_dev), zb.DEV_TO)
    assert view.unresolved is None and view.late == ()
    out = {}
    for tf in z.ZONE_TFS:
        ks = view.zones[tf.label]
        assert all(k.known_at == k.zone.confirmed_at and all(e.known_at == e.event.at for e in k.events) for k in ks)
        assert all(c.known_at == c.count.at for c in view.counts[tf.label])
        out[tf.label] = {
            "zones": [zb.zone_row(k.zone, z.Lifecycle(tuple(e.event for e in k.events), k.observation_pending))
                      for k in ks],
            "counts": [[c.count.kind, c.count.key, zb.ms(c.count.at)] for c in view.counts[tf.label]]}
    assert hashlib.sha256(zb.canonical(out)).hexdigest() == G5_ROWS_SHA256


# ---- ZT-15 · recovery ---------------------------------------------------------------------------------------------------

@pytest.mark.parametrize("offset", [-timedelta(minutes=5), timedelta(0)], ids=["before_deadline", "exactly_at_deadline"])
def test_zt15_a_recovered_minute_resumes_with_market_times_and_later_known_at(clean, target, offset):
    m = target.events[0].event.at - 3 * z.MINUTE
    avail = z.deadline(m) + offset
    stream = delayed(DATA, {m: at_deadline(m, offset)})
    full = assert_parity(stream, END, [m, m + z.MINUTE, avail])
    got = zone_by_key(full, target.zone.key)
    assert tuple(e.event for e in got.events) == tuple(e.event for e in target.events)  # same events, same `at`
    assert got.known_at == target.known_at  # confirmed before m: unaffected
    for e in got.events:
        assert e.known_at == (max(e.event.at, avail) if e.event.at >= m + z.MINUTE else e.event.at)
    assert not any(e.event.kind == z.Z_GAP for e in got.events)
    assert full.late == ()  # no late_minute, no REVISION
    waiting = zs.evaluate(stream, avail - SECOND, START, FAST)
    w = zone_by_key(waiting, target.zone.key)
    assert w.observation_pending and all(e.event.at < m + z.MINUTE for e in w.events)
    assert waiting.unresolved == m
    assert not zone_by_key(zs.evaluate(stream, avail, START, FAST), target.zone.key).observation_pending


def test_zt15_closed_minutes_do_not_count_a_hole_before_the_weekend_recovers_at_its_sunday_deadline():
    start, end = utc(2026, 4, 9, 0, 0), utc(2026, 4, 13, 6, 0)
    data = noisy(start, end)
    friday = utc(2026, 4, 10, 20, 30)
    assert z.deadline(friday) == utc(2026, 4, 12, 22, 30)
    clean = zs.evaluate(zs.final(data), end, start, FAST)
    live = [k for k in clean.zones["5M"] if k.zone.confirmed_at <= friday
            and z.state_at(k.zone, tuple(e.event for e in k.events), friday) not in z.STATE_OF.values()]
    assert live
    on_time = zs.evaluate(delayed(data, {friday: at_deadline(friday)}), end, start, FAST)
    late = zs.evaluate(delayed(data, {friday: at_deadline(friday, SECOND)}), end, start, FAST)
    for k in live:
        rec = zone_by_key(on_time, k.zone.key)
        assert tuple(e.event for e in rec.events) == tuple(e.event for e in k.events)
        gap = zone_by_key(late, k.zone.key)
        assert gap.events[-1].event == z.ZoneEvent(z.Z_GAP, utc(2026, 4, 12, 22, 30), (("minute", friday.isoformat()),))
        assert gap.state == z.UNKNOWN
    assert [c.count for c in late.late if c.count.kind == zs.LATE_MINUTE] == \
           [z.Count(zs.LATE_MINUTE, friday.isoformat(), utc(2026, 4, 12, 22, 30) + SECOND)]


# ---- ZT-16 · deadline and late data -------------------------------------------------------------------------------------

@pytest.mark.parametrize("delay", [None, "late"], ids=["never", "after_deadline"])
def test_zt16_a_minute_missing_at_its_deadline_ends_the_zone_unknown_and_a_late_arrival_is_never_applied(
        clean, target, delay):
    m = target.events[0].event.at - 3 * z.MINUTE
    Dm = z.deadline(m)
    stream = delayed(DATA, {m: None if delay is None else at_deadline(m, timedelta(minutes=7))})
    full = assert_parity(stream, END, [m, Dm, Dm + timedelta(minutes=7)])
    got = zone_by_key(full, target.zone.key)
    before = tuple(e for e in target.events if e.event.at <= m)
    assert got.events[:-1] == before
    assert got.events[-1] == zs.KnownEvent(z.ZoneEvent(z.Z_GAP, Dm, (("minute", m.isoformat()),)), Dm)
    assert got.state == z.UNKNOWN
    assert not any(e.event.at > m and e.event.kind != z.Z_GAP for e in got.events)  # nothing in [m*.open, D(m*)]
    late = [c for c in full.late if c.count.kind == zs.LATE_MINUTE]
    if delay is None:
        assert not late
    else:
        assert [c.count for c in late] == [z.Count(zs.LATE_MINUTE, m.isoformat(), Dm + timedelta(minutes=7))]
        never = zs.evaluate(delayed(DATA, {m: None}), END, START, FAST)
        assert never.zones == full.zones  # the late minute changes nothing in this dataset


def test_zt16_a_blocked_expiry_is_not_emitted_and_an_expiry_before_the_hole_is():
    from bots.tradegenome_sentinel.data.aggregate import aggregate
    from bots.tradegenome_sentinel.tests.test_sentinel_zones01 import ABOVE, expiring, m1_bars
    q, E = expiring()
    start = q.confirmed_at
    data = m1_bars(start, [ABOVE] * 100)
    for hole, expect in ((E - 3 * z.MINUTE, (z.Z_GAP, z.deadline(E - 3 * z.MINUTE))), (E + 2 * z.MINUTE, (z.Z_EXPIRED, E))):
        stream = delayed(data, {hole: None})
        T = z.deadline(hole) + SECOND
        present = {t: a.bar for t, a in stream.arrivals.items() if a.bar.closes_at <= T and zs.present(stream, t, T)}
        with definition.active(z.CALENDAR):
            own = build(M5, present, {M5: aggregate(present, M5)}, T, start=start)
            m1 = build(M1, present, None, T, start=start)
        assert [(e.kind, e.at) for e in z.lifecycle(q, own, m1, T).events] == [expect]


def obs(bar: Bar, after: timedelta) -> zs.Observation:
    return zs.Observation(bar, bar.closes_at + after)


def test_zt16_a1_a2_a4_settle_window_freeze_at_presence_and_live_over_archive():
    t = utc(2026, 4, 14, 10, 0)
    a = Bar(M1, t, D(100), D(101), D(99), D(100.5), D(1))
    b = Bar(M1, t, D(100), D(102), D(99), D(101.5), D(1))
    c = Bar(M1, t, D(100), D(103), D(99), D(102.5), D(1))
    s = zs.recorded([obs(b, timedelta(seconds=5)), obs(a, timedelta(seconds=25)), obs(b, timedelta(seconds=40)),
                     obs(c, timedelta(seconds=55))])
    assert s.arrivals[t] == zs.Arrival(a, t + z.MINUTE + timedelta(seconds=25))  # A-1: the 5 s observation is unsettled
    assert s.revisions == (z.Count(zs.LATE_REVISION, t.isoformat(), t + z.MINUTE + timedelta(seconds=40)),)  # once
    assert zs.recorded([obs(b, timedelta(seconds=19))]).arrivals == {}  # never settled: never present
    assert zs.recorded([obs(a, timedelta(seconds=20))]).arrivals[t].available_at == t + z.MINUTE + timedelta(seconds=20)
    u = t + z.MINUTE
    archive = {t: c, u: Bar(M1, u, D(1), D(2), D(0), D(1), D(1))}
    s2 = zs.recorded([obs(a, timedelta(seconds=21))], archive)  # A-4: the LiveCache arrival wins
    assert s2.arrivals[t] == zs.Arrival(a, t + z.MINUTE + timedelta(seconds=21))
    assert s2.arrivals[u] == zs.Arrival(archive[u], u + z.MINUTE)
    view = zs.evaluate(s, t + timedelta(minutes=5), t, ())
    assert [c_.count for c_ in view.late] == list(s.revisions)
    assert zs.evaluate(s, t + z.MINUTE + timedelta(seconds=39), t, ()).late == ()


# ---- ZT-17 · formation withholding (A-3) ---------------------------------------------------------------------------------

@pytest.fixture(scope="module")
def formation(clean):
    """A 5M zone and the last minute of its confirming bar."""
    k = next(k for k in clean.zones["5M"] if k.zone.confirmed_at > START + timedelta(hours=8))
    return k, k.zone.confirmed_at - z.MINUTE


def test_zt17_while_a_minute_is_unresolved_no_formation_at_or_after_its_close_is_emitted_or_counted(clean, formation):
    k, u = formation
    stream = delayed(DATA, {u: at_deadline(u, -timedelta(minutes=10))})
    for T in (u + z.MINUTE, k.zone.confirmed_at + timedelta(minutes=20), z.deadline(u) - timedelta(minutes=10) - SECOND):
        view = zs.evaluate(stream, T, START, FAST)
        assert view.unresolved == u
        assert all(q.zone.confirmed_at < u + z.MINUTE for zs_ in view.zones.values() for q in zs_)
        assert all(c.count.at < u + z.MINUTE for cs in view.counts.values() for c in cs)
        assert zone_by_key(view, k.zone.key) is None


def test_zt17_after_recovery_formations_equal_the_hole_free_data_with_their_original_confirmed_at(clean, formation):
    k, u = formation
    avail = z.deadline(u) - timedelta(minutes=10)
    full = assert_parity(delayed(DATA, {u: at_deadline(u, -timedelta(minutes=10))}), END, [u, avail])
    for tf in clean.zones:
        assert [q.zone for q in full.zones[tf]] == [q.zone for q in clean.zones[tf]]
        for got, ref in zip(full.zones[tf], clean.zones[tf]):
            assert got.known_at == max(ref.known_at, avail) if ref.zone.confirmed_at >= u + z.MINUTE \
                else got.known_at == ref.known_at
    assert zone_by_key(full, k.zone.key).known_at == avail


def test_zt17_after_the_deadline_formations_equal_a_final_build_with_the_hole_and_nothing_withheld_survives(
        clean, formation):
    k, u = formation
    Du = z.deadline(u)
    stream = delayed(DATA, {u: None})
    full = assert_parity(stream, END, [u, Du])
    holed = {t: b for t, b in DATA.items() if t != u}
    series = z.build_series(holed, END, START)
    for tf in FAST:
        assert [q.zone for q in full.zones[tf.label]] == z.detect(series[tf]).zones  # post-gap restart, fresh warm-up
    assert zone_by_key(full, k.zone.key) is None  # the hole-free zone confirmed after u never appears
    assert not any(u < q.zone.confirmed_at < Du for zs_ in full.zones.values() for q in zs_)


def test_zt17_the_a3_guard_withholds_a_formation_inside_the_window_even_though_detection_cannot_make_one(
        monkeypatch, formation):
    """With the current params no formation confirms in [u.close, D(u)) while u is absent (the post-gap ATR warm-up
    outlasts D(u)), so the guard is exercised with an injected formation and count."""
    k, u = formation
    c = u + z.MINUTE
    fake = z.Zone(z.zone_key("fvg", "5M", "bull", c), "fvg", "5M", "bull", D(1), D(0), c, c + 10 * z.MINUTE)
    count = z.Count(z.REJECTED_DISCONTINUITY, "f" * 16, c + 10 * z.MINUTE)
    real = z.detect

    def detect(s):
        d = real(s)
        return z.Detection(d.tf, d.zones + [fake], d.counts + [count]) if s.tf is M5 else d
    monkeypatch.setattr(z, "detect", detect)
    avail = z.deadline(u) - timedelta(minutes=10)
    stream = delayed(DATA, {u: at_deadline(u, -timedelta(minutes=10))})
    for T in (c + 10 * z.MINUTE, c + timedelta(minutes=30), avail - SECOND):
        during = zs.evaluate(stream, T, START, (M5,))
        assert zone_by_key(during, fake.key) is None and count not in [x.count for x in during.counts["5M"]]
    after = zs.evaluate(stream, avail, START, (M5,))
    assert zone_by_key(after, fake.key).known_at == avail
    assert [x.known_at for x in after.counts["5M"] if x.count == count] == [avail]
    assert zone_by_key(zs.evaluate(zs.final(DATA), avail, START, (M5,)), fake.key).known_at == fake.confirmed_at


# ---- ZT-20 · live / replay parity over a recorded arrival stream; restart -------------------------------------------------

class Conflict(AssertionError):
    pass


class Store:
    """Insert-only, keyed like sentinel_facts (zone_key) and sentinel_fact_events (zone_key, kind, at_ms)."""

    def __init__(self) -> None:
        self.facts, self.events, self.first_seen = {}, {}, {}

    def insert(self, view: zs.View) -> None:
        facts, events = zs.records(view)
        for table, rows in ((self.facts, facts), (self.events, events)):
            for key, row in rows.items():
                if key in table:
                    if table[key] != row:
                        raise Conflict(f"{key} exists with different content")
                    continue
                table[key] = json.loads(json.dumps(row))  # what a JSON column returns
                self.first_seen[key] = view.T


def live_observations(data: dict, delays: dict[datetime, timedelta | None]) -> list[zs.Observation]:
    """A LiveCache-like record: each minute seen once unsettled (+5 s) and then settled (+25 s or its delay)."""
    out = []
    for t, b in data.items():
        out.append(obs(b, timedelta(seconds=5)))
        d = delays.get(t, timedelta(seconds=25))
        if d is not None:
            out.append(obs(b, d))
    return out


@pytest.fixture(scope="module")
def recorded_day(formation, target):
    k, u = formation
    m = target.events[0].event.at - 3 * z.MINUTE
    lo = min(u, m) - timedelta(hours=2)
    hi = max(z.deadline(u), z.deadline(m)) + timedelta(hours=2)
    delays = {u: at_deadline(u, -timedelta(minutes=4)) + SECOND, m: None,
              m + timedelta(minutes=90): timedelta(seconds=50)}
    return [o for o in live_observations(DATA, delays) if o.fetched_at < hi], lo, hi, delays


def test_zt20_live_polls_equal_the_replay_of_the_recorded_stream_and_rows_appear_exactly_at_known_at(recorded_day):
    observations, lo, hi, _ = recorded_day
    replay = zs.evaluate(zs.recorded(observations), hi, START, FAST)
    polls = [lo + timedelta(seconds=30 * i) for i in range(int((hi - lo).total_seconds() // 30) + 1)]
    store = Store()
    for T in polls[::7] + [hi]:
        live = zs.evaluate(zs.recorded([o for o in observations if o.fetched_at <= T]), T, START, FAST)
        assert zs.rows(live) == zs.rows(zs.visible(replay, T)), T
        store.insert(live)
    shown = sorted(set(polls[::7] + [hi]))
    facts, events = zs.records(replay)
    for key, row in facts.items():
        if key in store.facts:
            kn = datetime.fromtimestamp(zs.known_at_ms(row["confirmed_at_ms"], row["attributes"]) / 1000, UTC)
            assert store.first_seen[key] == next(p for p in shown if p >= kn), key
    for key, attrs in events.items():
        if key in store.events:
            kn = datetime.fromtimestamp(zs.known_at_ms(key[2], attrs) / 1000, UTC)
            assert store.first_seen[key] == next(p for p in shown if p >= kn), key
    assert any(zs.KNOWN_AT in a for a in store.events.values())  # some rows waited for an arrival
    assert any(e[1] == z.Z_GAP for e in store.events)


def test_zt20_a_restart_from_the_stored_minutes_equals_an_uninterrupted_run(recorded_day):
    observations, lo, hi, _ = recorded_day
    polls = [lo + timedelta(minutes=4 * i) for i in range(int((hi - lo).total_seconds() // 240) + 1)] + [hi]
    one = Store()
    for T in polls:
        one.insert(zs.evaluate(zs.recorded([o for o in observations if o.fetched_at <= T]), T, START, FAST))
    two, cut = Store(), len(polls) // 2
    for T in polls[:cut]:
        two.insert(zs.evaluate(zs.recorded([o for o in observations if o.fetched_at <= T]), T, START, FAST))
    stored = zs.recorded([o for o in observations if o.fetched_at <= polls[cut - 1]])  # what the process had kept
    two.facts, two.events = dict(two.facts), dict(two.events)  # a new process reading the stored rows
    for T in polls[cut:]:
        after = [o for o in observations if polls[cut - 1] < o.fetched_at <= T]
        merged = zs.Stream({**{t: a for t, a in zs.recorded(after).arrivals.items() if t not in stored.arrivals},
                            **stored.arrivals}, stored.revisions)
        two.insert(zs.evaluate(merged, T, START, FAST))
    assert (two.facts, two.events) == (one.facts, one.events)


# ---- insert-only stored form and visibility ------------------------------------------------------------------------------

def test_known_at_is_stored_in_the_existing_attributes_json_and_reads_back(clean, target):
    m = target.events[0].event.at - 3 * z.MINUTE
    view = zs.evaluate(delayed(DATA, {m: at_deadline(m, -timedelta(minutes=5))}), END, START, FAST)
    facts, events = zs.records(view)
    for k in (k for zs_ in view.zones.values() for k in zs_):
        f = json.loads(json.dumps(facts[k.zone.key]))
        assert zs.known_at_ms(f["confirmed_at_ms"], f["attributes"]) == z.ms(k.known_at)
        for e in k.events:
            a = json.loads(json.dumps(events[(k.zone.key, e.event.kind, z.ms(e.event.at))]))
            assert zs.known_at_ms(z.ms(e.event.at), a) == z.ms(e.known_at)
            assert (zs.KNOWN_AT in a) == (e.known_at != e.event.at)
    with pytest.raises(ValueError):
        zs._with_known({zs.KNOWN_AT: 1}, END, END)
    for ddl in ("0008_sentinel_facts.sql", "0009_sentinel_fact_events.sql"):  # Z-6 reuse: no schema change needed
        assert "attributes JSON" in (REPO / "database" / "migrations" / "sentinel" / ddl).read_text()


def test_no_row_is_visible_before_known_at_and_a_published_row_never_changes(recorded_day):
    observations, lo, hi, _ = recorded_day
    replay = zs.evaluate(zs.recorded(observations), hi, START, FAST)
    for zs_ in replay.zones.values():
        for k in zs_:
            assert k.known_at >= k.zone.confirmed_at
            assert all(e.known_at >= max(e.event.at, k.known_at) for e in k.events)
            if k.known_at > k.zone.confirmed_at:
                assert zone_by_key(zs.visible(replay, k.known_at - SECOND), k.zone.key) is None
                assert zone_by_key(zs.evaluate(zs.recorded(observations), k.known_at - SECOND, START, FAST),
                                   k.zone.key) is None
    store = Store()
    for T in (lo + timedelta(minutes=9 * i) for i in range(int((hi - lo).total_seconds() // 540) + 1)):
        store.insert(zs.evaluate(zs.recorded(observations), T, START, FAST))  # Conflict on any changed row


def test_slice3_leaves_the_final_data_layer_and_providers_unchanged():
    root = REPO / "bots" / "tradegenome_sentinel"
    src = (root / "facts" / "zones01_stream.py").read_text(encoding="utf-8")
    assert "recorded_at" not in src.replace("never `recorded_at`", "")
    assert "datetime.now" not in src and "time.time" not in src
