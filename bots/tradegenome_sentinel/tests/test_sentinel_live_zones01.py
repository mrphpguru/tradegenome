"""zone-0.1 on live data (doc 30 Stage 2): the live source evaluates the recorded stream — LiveCache arrivals with their
fetch times (A-1 settled-first, A-4 live over archive) — at the processing instant, and the page shows each row only
once its `known_at` has passed. Covers the feed's arrival times (poll and cache reload), equality with an independent
`zones01_stream` evaluation, live / replay parity at every instant, the payloads and timing the viewer serves, and the
fixed-start contract (later start: same zones after the first day, only the `atr` attribute's decimals differ).
Deterministic fixtures, fake API, manual clock — no network."""
from __future__ import annotations

from datetime import datetime, timedelta, timezone

import pytest

from bots.tradegenome_sentinel.data.bars import UTC
from bots.tradegenome_sentinel.data.session_series import HISTORY_START
from bots.tradegenome_sentinel.facts import zones01 as z, zones01_stream as zs
from bots.tradegenome_sentinel.live import feed as lf
from bots.tradegenome_sentinel.live.source import candle_bar
from bots.tradegenome_sentinel.tests.test_sentinel_facts import noisy
from bots.tradegenome_sentinel.tests.test_sentinel_live import GATED_END, START, live_source, ms
from bots.tradegenome_sentinel.tests.test_sentinel_viewer_zones01 import expected_at, need_node, page_at, sec
from bots.tradegenome_sentinel.viewer import zones01_overlay as zo

FETCH_DELAY = timedelta(seconds=25)  # each poll runs 25 s after a minute closes: settled (>= 20 s), like the real feed
RUN_END = GATED_END + timedelta(hours=6)


def stepwise(src, feed, clock, until):
    """Poll once per minute at close + FETCH_DELAY until `until`."""
    t = GATED_END + timedelta(minutes=1) + FETCH_DELAY
    while t <= until:
        clock.t = t
        feed.poll()
        t += timedelta(minutes=1)


def independent_stream(feed, src) -> zs.Stream:
    obs = [zs.Observation(candle_bar(c), datetime.fromtimestamp(feed.available_ms[t] / 1000, UTC))
           for t, c in feed.candles.items()]
    archive = {t: b for t, b in src.gated_m1.items() if t >= src.z01_start}
    return zs.recorded(obs, archive)


@pytest.fixture(scope="module")
def run():
    T = RUN_END + FETCH_DELAY + timedelta(seconds=5)
    src, feed, api, clock = live_source(T, end=RUN_END + timedelta(minutes=1))
    stepwise(src, feed, clock, RUN_END + FETCH_DELAY)
    clock.t = T
    snap = src.rebuild()
    # the build's instant is when its newest data became known (its arrival), not the wall clock 5 s later (doc 96 W1)
    data_T = datetime.fromtimestamp(max(feed.available_ms.values()) / 1000, timezone.utc)
    assert data_T == RUN_END + FETCH_DELAY < T
    return src, feed, clock, snap, data_T


def test_the_feed_records_each_minutes_settled_fetch_time_and_a_reload_restores_it(tmp_path):
    T = GATED_END + timedelta(minutes=30)
    src, feed, api, clock = live_source(T, end=T)
    feed.cache = lf.LiveCache(tmp_path)
    stepwise(src, feed, clock, GATED_END + timedelta(minutes=20) + FETCH_DELAY)
    assert feed.candles and set(feed.available_ms) == set(feed.candles)
    for t, a in feed.available_ms.items():
        assert a == t + 60_000 + FETCH_DELAY.total_seconds() * 1000  # fetched exactly at close + 25 s
    reloaded = lf.LiveFeed(ms(GATED_END), get=api, clock=clock, cache=lf.LiveCache(tmp_path))
    assert reloaded.available_ms == feed.available_ms


def test_live_zone_rows_equal_an_independent_stream_evaluation_and_none_is_known_after_T(run):
    src, feed, clock, snap, T = run
    ov = snap["zones01"]
    assert src.z01_error is None and ov is not None and ov.view.T == T
    want = zs.evaluate(independent_stream(feed, src), T, src.z01_start)
    assert zs.rows(ov.view) == zs.rows(want)
    assert {k.zone.key: k.state for rs in ov.view.zones.values() for k in rs} == \
           {k.zone.key: k.state for rs in want.zones.values() for k in rs}
    rows = [k for rs in ov.view.zones.values() for k in rs]
    assert all(k.known_at <= T and all(e.known_at <= T for e in k.events) for k in rows)
    live = [k for k in rows if k.zone.confirmed_at > GATED_END]
    assert live and all(k.known_at == k.zone.confirmed_at + FETCH_DELAY for k in live)  # known at the settled fetch
    assert all(e.known_at >= e.event.at + FETCH_DELAY for k in rows for e in k.events if e.event.at > GATED_END)


def test_the_viewer_serves_live_zone_payloads_and_times_the_zone_build(run):
    src, feed, clock, snap, T = run
    assert snap["timing"]["zones01_s"] >= 0
    view = src.live_view()
    p = view["zones01"]
    assert p["status"] == "ready" and p["as_of_ms"] == ms(T) and p["layer"] == z.VERSION
    assert "live (ungated)" in p["source"] and src.z01_start.strftime("%Y-%m-%d") in p["source"]
    day = src.day(datetime(2026, 4, 14, tzinfo=UTC), datetime(2026, 4, 15, tzinfo=UTC))
    assert day["zones01"]["status"] == "ready"
    assert all(r["known_ms"] <= ms(T) for rs in day["zones01"]["zones"].values() for r in rs)
    st = src.status()["mtf"]["zones01"]
    assert st == {"start": src.z01_start.isoformat(), "error": None, "last_seconds": snap["timing"]["zones01_s"]}


def test_a_zone_failure_is_surfaced_and_never_breaks_the_facts_build(run, monkeypatch):
    src, feed, clock, snap, T = run
    monkeypatch.setattr(zo, "evaluate", lambda *a, **k: (_ for _ in ()).throw(RuntimeError("boom")))
    snap2 = src.rebuild()
    assert snap2["zones01"] is None and snap2["source"]["facts"] == snap["source"]["facts"]
    assert src.live_view()["zones01"] == {"status": "error", "error": "RuntimeError: boom",
                                          "reason": "zone-0.1 for live data is computed with each facts build"}
    src.snap = snap  # restore for the other tests
    src.z01_error = None


@need_node
def test_live_and_replay_of_the_recorded_stream_show_the_same_rows_at_every_instant(run):
    src, feed, clock, snap, T = run
    ov = snap["zones01"]
    stream = independent_stream(feed, src)
    p = ov.day(GATED_END, T)
    marks = sorted({k.known_at for rs in ov.view.zones.values() for k in rs if k.zone.confirmed_at > GATED_END})[:6]
    ts = sorted({sec(t + d) for t in marks for d in (-timedelta(seconds=1), timedelta(0))})
    got = page_at(p, ts, [tf.label for tf in z.ZONE_TFS])
    for t, g in zip(ts, got):
        want = expected_at(zs.evaluate(stream, datetime.fromtimestamp(t, UTC), src.z01_start))
        sent = {r["key"] for rs in p["zones"].values() for r in rs}
        assert g == {"zs": {k: v for k, v in want["zs"].items() if k in sent}, "u": want["u"]}, t


def test_the_live_start_is_a_fixed_utc_midnight_two_weeks_before_the_gated_end():
    assert zo.live_start(datetime(2026, 10, 10, 13, 7, tzinfo=UTC)) == datetime(2026, 9, 26, tzinfo=UTC)
    assert zo.live_start(HISTORY_START + timedelta(days=3)) == HISTORY_START
    assert zo.live_start(GATED_END, START) == START


def test_a_later_start_gives_the_same_zones_after_the_first_day_except_the_atr_attribute():
    """The contract behind the fixed live start (measured on the development data in doc 30 Stage 2)."""
    end = START + timedelta(days=8)
    data = noisy(START, end)
    late = START + timedelta(days=2)
    full = zs.evaluate(zs.final(data), end, START)
    part = zs.evaluate(zs.final({t: b for t, b in data.items() if t >= late}), end, late)

    def sig(view, after):
        return {k.zone.key: (k.zone.top, k.zone.bottom, k.zone.formed_at, k.zone.confirmed_at, k.zone.derived_from,
                             tuple((n, v) for n, v in k.zone.attributes if n != "atr"),
                             tuple(e.event for e in k.events))
                for rs in view.zones.values() for k in rs if k.zone.confirmed_at >= after}

    after = late + timedelta(days=1)
    assert sig(part, after) == sig(full, after) and len(sig(full, after)) > 50


# ---- sleep / resume: a catch-up poll after a pause (doc 30 stabilization, Step 3) ------------------------------------------

def test_after_a_sleep_the_catch_up_never_rewrites_what_was_known_and_discloses_what_it_did_not_apply():
    asleep, resume = GATED_END + timedelta(hours=3), GATED_END + timedelta(hours=5, minutes=30)
    end = resume + timedelta(minutes=1)
    src, feed, api, clock = live_source(resume, end=end)
    stepwise(src, feed, clock, asleep + FETCH_DELAY)  # polls every minute until the machine sleeps
    clock.t = asleep + FETCH_DELAY + timedelta(seconds=5)
    before = src.rebuild()
    shown = before["zones01"].day(GATED_END, end)
    clock.t = resume  # wakes 150 minutes later, before its first poll
    assert feed.status()["state"] == "DISCONNECTED"
    feed.poll()  # one catch-up poll pages through the whole gap, every minute fetched now
    assert feed.status()["state"] == "LIVE"
    clock.t = resume + timedelta(seconds=5)
    after = src.rebuild()
    ov = after["zones01"]

    gap = sorted(t for t in (datetime.fromtimestamp(k / 1000, UTC) for k in feed.candles) if t >= asleep)
    late = [t for t in gap if z.deadline(t) < resume]
    applied = [t for t in gap if z.deadline(t) >= resume and t + z.MINUTE <= resume - timedelta(seconds=20)]
    assert late and applied
    # disclosed, never applied (A-3): every late minute is counted with its arrival, nothing else is
    got = {datetime.fromtimestamp(m / 1000, UTC): datetime.fromtimestamp(k / 1000, UTC)
           for m, k in ov.late(GATED_END, end)["in_day"]}
    assert sorted(got) == late and set(got.values()) == {resume}
    # a zone live when the pause began ends UNKNOWN at the first late minute's deadline, known at the resume
    live_then = [k for rs in before["zones01"].view.zones.values() for k in rs
                 if not any(e.event.kind in z.TERMINAL for e in k.events) and k.zone.confirmed_at < asleep]
    assert live_then
    by = {k.zone.key: k for rs in ov.view.zones.values() for k in rs}
    first_gap_end = [k for k in live_then if by[k.zone.key].state == z.UNKNOWN]
    assert first_gap_end
    for k in first_gap_end:
        g = by[k.zone.key].events[-1]
        assert g.event.kind == z.Z_GAP and g.event.at == z.deadline(datetime.fromisoformat(dict(g.event.attributes)["minute"]))
        assert g.known_at <= resume + timedelta(seconds=5)
    # nothing already published changed: every row known before the sleep is identical after it
    old = {r["key"]: r for rs in shown["zones"].values() for r in rs}
    new = {r["key"]: r for rs in ov.day(GATED_END, end)["zones"].values() for r in rs}
    for key, r in old.items():
        assert key in new
        cut = before["zones01"].view.T.timestamp() * 1000
        assert [e for e in new[key]["events"] if e[2] <= cut] == [e for e in r["events"] if e[2] <= cut]
        assert (new[key]["confirmed_ms"], new[key]["known_ms"], new[key]["top"], new[key]["bottom"]) == \
               (r["confirmed_ms"], r["known_ms"], r["top"], r["bottom"])
    # lq-0.5: the catch-up only adds after the last as-of; nothing shown is revised, and the candles have the gap
    assert src.revisions == []
    assert all(t in src.merged_m1() for t in gap)



def test_the_same_data_built_seconds_apart_gives_the_same_zones_and_holes():
    """doc 96 W1, 24 Nov 2026: the worker and the chart page built one minute seconds apart; 24 of 1,402 minutes
    differed (a hole in one, present in the other). The build's instant is its data's arrival, never the wall clock."""
    T = RUN_END + FETCH_DELAY + timedelta(seconds=5)
    src, feed, api, clock = live_source(T, end=RUN_END + timedelta(minutes=1))
    stepwise(src, feed, clock, RUN_END + FETCH_DELAY)
    clock.t = RUN_END + FETCH_DELAY + timedelta(seconds=2)
    a = src.rebuild()["zones01"]
    clock.t = RUN_END + FETCH_DELAY + timedelta(seconds=40)
    b = src.rebuild()["zones01"]
    assert a.view.T == b.view.T and zs.rows(a.view) == zs.rows(b.view)
    assert [(h.minute, h.available_at) for h in a.holes] == [(h.minute, h.available_at) for h in b.holes]


# ---- doc 96 B1a: the zone series history is reused between builds, checked against the full evaluation ------------------

def _fresh(minutes: int):
    T = GATED_END + timedelta(minutes=minutes) + FETCH_DELAY + timedelta(seconds=5)
    src, feed, api, clock = live_source(T, end=GATED_END + timedelta(minutes=minutes + 1))
    return src, feed, clock


def test_live_zone_reuse_is_on_reused_between_builds_and_its_checks_pass():
    src, feed, clock = _fresh(90)
    for k in range(30, 91, 3):  # a build every 3 minutes, like a viewer that keeps rebuilding
        stepwise(src, feed, clock, GATED_END + timedelta(minutes=k) + FETCH_DELAY)
        snap = src.rebuild()
    r = snap["timing"]["zones01_reuse"]
    assert r["on"] and r["off_reason"] is None and r["full"] == 1 and r["reused"] >= 15
    assert r["check"]["ok"] and r["check"]["count"] >= 2  # the first build and every 15th
    stream = independent_stream(feed, src)
    assert snap["zones01"].view == zs.evaluate(stream, snap["zones01"].view.T, src.z01_start)


def test_a_wrong_reused_result_is_caught_switched_off_and_the_full_answer_served(monkeypatch):
    src, feed, clock = _fresh(60)
    stepwise(src, feed, clock, GATED_END + timedelta(minutes=60) + FETCH_DELAY)
    real = src.z01_reuse.build

    def corrupt(*a, **k):
        series, m1 = real(*a, **k)
        tf = next(iter(series))
        return {**series, tf: type(series[tf])(tf, series[tf].entries[:-1])}, m1
    monkeypatch.setattr(src.z01_reuse, "build", corrupt)
    snap = src.rebuild()  # build 1 is always checked
    r = snap["timing"]["zones01_reuse"]
    assert not r["on"] and "mismatch" in r["off_reason"] and r["check"]["ok"] is False
    stream = independent_stream(feed, src)
    assert snap["zones01"].view == zs.evaluate(stream, snap["zones01"].view.T, src.z01_start)
    assert src.z01_error is None


def test_an_error_in_the_reuse_path_falls_back_to_the_full_answer(monkeypatch):
    src, feed, clock = _fresh(45)
    stepwise(src, feed, clock, GATED_END + timedelta(minutes=45) + FETCH_DELAY)
    monkeypatch.setattr(src.z01_reuse, "build", lambda *a, **k: (_ for _ in ()).throw(KeyError("x")))
    snap = src.rebuild()
    r = snap["timing"]["zones01_reuse"]
    assert not r["on"] and r["off_reason"].startswith("error: KeyError") and snap["zones01"] is not None
    assert src.z01_error is None


def test_a_wrong_reused_rejection_result_is_caught_too(monkeypatch):
    """doc 96 B1c: the live check also compares rejections; a wrong reused 3M series switches reuse off."""
    src, feed, clock = _fresh(240)
    stepwise(src, feed, clock, GATED_END + timedelta(minutes=240) + FETCH_DELAY)
    from bots.tradegenome_sentinel.facts import zones01_reject as zr
    stream = independent_stream(feed, src)
    T = datetime.fromtimestamp(max(feed.available_ms.values()) / 1000, timezone.utc)
    assert zr.evaluate(stream, zs.evaluate(stream, T, src.z01_start), src.z01_start), "the fixture must have rejections"
    real = src.z01_reuse.own
    monkeypatch.setattr(src.z01_reuse, "own", lambda tf: type(real(tf))(tf, []))  # a 3M series that lost every bar
    snap = src.rebuild()  # build 1 is always checked
    r = snap["timing"]["zones01_reuse"]
    assert not r["on"] and "mismatch" in r["off_reason"]
    assert snap["zones01"].rejections == zr.evaluate(stream, snap["zones01"].view, src.z01_start)


# ---- doc 96 B3b: the live regime-0.2 rows step by step with the resumable scanners, checked against the batch -------

def _full_regime(src):
    from bots.tradegenome_sentinel import definition
    from bots.tradegenome_sentinel.facts.regime import REGIME_TFS, regime
    from bots.tradegenome_sentinel.live.source import LIVE_DEFINITION, regime_dict
    m1 = src.merged_m1()
    end = max(m1) + timedelta(minutes=1)
    with definition.active(LIVE_DEFINITION):
        series = src._series(m1, end)
        return {tf.label: [regime_dict(r) for r in regime(series[tf], definition.regime_version())] for tf in REGIME_TFS}


def test_live_regime_02_rows_are_resumable_and_equal_the_batch_at_every_build():
    src, feed, clock = _fresh(120)
    for k in range(20, 121, 7):
        stepwise(src, feed, clock, GATED_END + timedelta(minutes=k) + FETCH_DELAY)
        snap = src.rebuild()
        assert snap["source"]["regime"] == _full_regime(src), k
    r = snap["timing"]["regime02_resumable"]
    assert r["on"] and r["off_reason"] is None and r["check"]["ok"] and r["check"]["count"] >= 1
    assert sum(rt.stats["appended"] for rt in src.r02.values()) > 0


def test_a_wrong_or_failing_regime_scanner_is_switched_off_and_the_batch_served(monkeypatch):
    src, feed, clock = _fresh(60)
    stepwise(src, feed, clock, GATED_END + timedelta(minutes=60) + FETCH_DELAY)
    tf = next(iter(src.r02))
    real = src.r02[tf].update

    def wrong(series):
        out = real(series)
        src.r02[tf].regime_rows.append({"label": "bogus"})
        return out
    monkeypatch.setattr(src.r02[tf], "update", wrong)
    snap = src.rebuild()  # build 1 is always checked
    assert snap["timing"]["regime02_resumable"]["on"] is False and "mismatch" in snap["timing"]["regime02_resumable"]["off_reason"]
    assert snap["source"]["regime"] == _full_regime(src)

    src2, feed2, clock2 = _fresh(45)
    stepwise(src2, feed2, clock2, GATED_END + timedelta(minutes=45) + FETCH_DELAY)
    monkeypatch.setattr(src2.r02[next(iter(src2.r02))], "update", lambda s: (_ for _ in ()).throw(ValueError("x")))
    snap2 = src2.rebuild()
    assert snap2["timing"]["regime02_resumable"]["off_reason"].startswith("error: ValueError")
    assert snap2["source"]["regime"] == _full_regime(src2)


# ---- doc 96 B1d: setups' fast target lookup is checked live against the reference rule --------------------------------

def test_setups_fast_lookup_is_checked_and_matches_the_reference():
    src, feed, clock = _fresh(240)
    stepwise(src, feed, clock, GATED_END + timedelta(minutes=240) + FETCH_DELAY)
    snap = src.rebuild()
    s = snap["timing"]["setups_fast"]
    assert s["on"] and s["check"]["ok"] and s["check"]["count"] == 1


def test_a_rule_changed_only_in_the_reference_is_caught_and_the_reference_served(monkeypatch):
    from bots.tradegenome_sentinel.setups import zone_setup as zsu
    src, feed, clock = _fresh(240)
    stepwise(src, feed, clock, GATED_END + timedelta(minutes=240) + FETCH_DELAY)
    first = src.rebuild()
    assert any(a.target is not None for rs in (first["zones01"].setups or {}).values() for a in rs), \
        "the fixture must have setups with a target"
    monkeypatch.setattr(zsu, "nearest_target", lambda facts, side, ref, t: None)  # a new P23 rule: no target at all
    src.z01_builds = 14  # the next build (the 15th) is a check build
    snap = src.rebuild()
    s = snap["timing"]["setups_fast"]
    assert not s["on"] and "mismatch" in s["off_reason"]
    assert all(a.target is None for rs in snap["zones01"].setups.values() for a in rs)  # the reference was served


# ---- doc 96 B3c: finished liquidity lifecycles are kept between builds; the facts equal the full computation ----------

def _full_facts(src):
    from bots.tradegenome_sentinel import definition
    from bots.tradegenome_sentinel.instrument import pipeline
    from bots.tradegenome_sentinel.live.source import LIVE_DEFINITION, fact_dict
    m1 = src.merged_m1()
    end = max(m1) + timedelta(minutes=1)
    with definition.active(LIVE_DEFINITION):
        return [fact_dict(f) for f in pipeline.facts(src.profile, src._series(m1, end))]


def test_live_facts_with_kept_lifecycles_equal_the_full_facts_at_every_build():
    src, feed, clock = _fresh(180)
    for k in range(20, 181, 8):
        stepwise(src, feed, clock, GATED_END + timedelta(minutes=k) + FETCH_DELAY)
        snap = src.rebuild()
        assert snap["source"]["facts"] == _full_facts(src), k
    m = snap["timing"]["liquidity_memo"]
    assert m["on"] and m["off_reason"] is None and m["check"]["ok"] and m["hits"] > 0 and m["kept"] > 0


def test_a_revised_past_minute_drops_the_lifecycles_that_read_it():
    from bots.tradegenome_sentinel import definition
    from bots.tradegenome_sentinel.data.aggregate import MINUTE
    from bots.tradegenome_sentinel.data.bars import Timeframe, bucket_open
    from bots.tradegenome_sentinel.facts.liquidity import LifecycleMemo, liquidity_facts
    from bots.tradegenome_sentinel.live.source import LIVE_DEFINITION, fact_dict
    from bots.tradegenome_sentinel.observer_mtf import all_series
    from dataclasses import replace
    from decimal import Decimal as D
    m1 = noisy(START, START + timedelta(days=3))
    end = max(m1) + MINUTE
    memo = LifecycleMemo()
    with definition.active(LIVE_DEFINITION):
        first = liquidity_facts(all_series(m1, end, START), memo=memo)
        assert memo.done, "some lifecycles must finish in three days"
        # revise a minute that a finished lifecycle read: the earliest terminal event's own minute
        t = min(v[1] for v in memo.done.values()) - MINUTE
        b = m1[t]
        revised = {**m1, t: replace(b, high=b.high + D("5"), low=b.low - D("5"))}
        memo.advance(bucket_open(t, Timeframe.H4))
        got = liquidity_facts(all_series(revised, end, START), memo=memo)
        want = liquidity_facts(all_series(revised, end, START))
    assert [fact_dict(f) for f in got] == [fact_dict(f) for f in want]
    assert [fact_dict(f) for f in got] != [fact_dict(f) for f in first], "the revision must change some fact"


def test_a_wrong_or_failing_lifecycle_memo_is_switched_off_and_the_full_facts_served(monkeypatch):
    src, feed, clock = _fresh(120)
    stepwise(src, feed, clock, GATED_END + timedelta(minutes=60) + FETCH_DELAY)
    src.rebuild()
    assert src.liq_memo.done
    for key in list(src.liq_memo.done):  # corrupt every kept lifecycle: no events at all
        src.liq_memo.done[key] = ((), src.liq_memo.done[key][1])
    stepwise(src, feed, clock, GATED_END + timedelta(minutes=61) + FETCH_DELAY)
    src.liq_builds = 14  # the next build (the 15th) is a check build
    snap = src.rebuild()
    m = snap["timing"]["liquidity_memo"]
    assert not m["on"] and "mismatch" in m["off_reason"]
    assert snap["source"]["facts"] == _full_facts(src)

    src2, feed2, clock2 = _fresh(45)
    stepwise(src2, feed2, clock2, GATED_END + timedelta(minutes=45) + FETCH_DELAY)
    monkeypatch.setattr(src2.liq_memo, "advance", lambda cut: (_ for _ in ()).throw(RuntimeError("x")))
    snap2 = src2.rebuild()
    assert snap2["timing"]["liquidity_memo"]["off_reason"].startswith("error: RuntimeError")
    assert snap2["source"]["facts"] == _full_facts(src2)
