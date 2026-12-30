"""Resumable scanners (state/resumable.py) — exact-output equivalence with a fresh full recomputation by the batch
functions (swings → structure → structure_events.classify, regime-0.2 rules) at EVERY step on synthetic data, and at
230 deterministic cut points over 12 real days; recovery after a processed input changes (late gap fill, revised or
retracted bar, moved history start) from checkpoints; the kept-output window; the live store's shadow guard and
fallback; and the regime-0.2 baseline on the full real history. Nothing here writes to disk or the database."""
from __future__ import annotations

import random
from datetime import timedelta
from decimal import Decimal
from types import SimpleNamespace

import pytest

from bots.tradegenome_sentinel import definition, observer_mtf as om
from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
from bots.tradegenome_sentinel.data.session_series import SessionSeries
from bots.tradegenome_sentinel.facts.regime import REGIME_02, REGIME_03, regime
from bots.tradegenome_sentinel.state import structure_events as se
from bots.tradegenome_sentinel.state.resumable import ResumableTf, TfScanner
from bots.tradegenome_sentinel.tests.test_sentinel_facts import M, noisy, series_from, utc

pytestmark = pytest.mark.slow  # full real-history proof: nightly + --slow (tests/conftest.py)

D = Decimal


def batch(s: SessionSeries, events=True, reg=True):
    ev = [e.to_json() for e in se.classify(s)] if events else []
    rg = [om.regime_row(r) for r in regime(s, REGIME_03)] if reg else []
    return ev, rg


def prefix(s: SessionSeries, n: int) -> SessionSeries:
    return SessionSeries(s.tf, s.entries[:n])


def irregular(start, end, seed, step="0.5", gap_every=0):
    """Prices on a coarse grid (ties, exact-level closes, two-sided closes) with occasional jumps; `gap_every` drops
    one minute in every N (invalid buckets → resets)."""
    rnd, out, t, p = random.Random(seed), {}, start, D(4000)
    q = D(step)
    n = 0
    while t < end:
        n += 1
        mv = q * rnd.choice([-2, -1, -1, 0, 1, 1, 2]) * (6 if rnd.random() < 0.01 else 1)
        o, c = p, p + mv
        hi, lo = max(o, c) + q * rnd.choice([0, 0, 1, 2]), min(o, c) - q * rnd.choice([0, 0, 1, 2])
        if not (gap_every and n % gap_every == 0):
            out[t] = Bar(Timeframe.M1, t, o, hi, lo, c, D(1))
        p, t = c, t + M
    return out


def build(data, start, end):
    with definition.active(definition.LQ05):
        s = series_from(data, start, end)
        s[Timeframe.M30] = om.series_m30(data, end, start)
    return s


def every_step(s: SessionSeries, events=True, reg=True, checkpoint_every=50):
    r = ResumableTf(s.tf.label, events, reg, checkpoint_every=checkpoint_every, to_regime=om.regime_row)
    for n in range(1, len(s.entries) + 1):
        r.update(prefix(s, n))
        ev, rg = batch(prefix(s, n), events, reg)
        assert r.event_rows == ev and r.regime_rows == rg, (s.tf.label, n)
    return r


# ---- every step, synthetic ------------------------------------------------------------------------------------------

@pytest.mark.parametrize("tf,days,reg", [(Timeframe.M1, 1, False), (Timeframe.M3, 2, False), (Timeframe.M5, 4, True),
                                         (Timeframe.M15, 9, True), (Timeframe.M30, 12, True)])
def test_every_step_equals_a_fresh_full_recomputation(tf, days, reg):
    start = utc(2026, 4, 6)
    s = build(noisy(start, start + timedelta(days=days)), start, start + timedelta(days=days))[tf]
    r = every_step(s, events=tf in se.TFS, reg=reg)
    assert len(r.event_rows) + len(r.regime_rows) > 50


@pytest.mark.parametrize("seed", [1, 2, 3, 4])
def test_irregular_candles_ties_exact_levels_and_two_sided_closes(seed):
    start = utc(2026, 4, 13)
    s = build(irregular(start, start + timedelta(hours=16), seed), start, start + timedelta(hours=16))
    r1 = every_step(s[Timeframe.M1], reg=False)
    r5 = every_step(s[Timeframe.M5], reg=True)
    labels = {e["label"] for e in r1.event_rows}
    assert {"BOS", "attempt", "break_failed"} <= labels
    keys = [(e["label"], e["direction"], e["ref_opened_at_ms"], e["at_ms"]) for e in r1.event_rows]
    assert len(keys) == len(set(keys))  # duplicate suppression
    assert [e["at_ms"] for e in r1.event_rows] == sorted(e["at_ms"] for e in r1.event_rows)  # ordering
    assert r5.regime_rows


def test_irregular_data_covers_exact_level_closes_mss_and_choch():
    start, seen = utc(2026, 4, 13), set()
    for seed in range(1, 12):
        s = build(irregular(start, start + timedelta(hours=10), seed, step="1"), start, start + timedelta(hours=10))[Timeframe.M1]
        r = ResumableTf("1M", True, False)
        r.update(s)
        assert r.event_rows == batch(s, reg=False)[0], seed
        seen |= {e["label"] for e in r.event_rows}
    assert {"close_at_level", "attempt", "break_failed", "MSS", "CHoCH", "BOS"} <= seen


def test_ambiguous_branch_mirrors_structure_py():
    """A close beyond BOTH references needs an active swing high below an active swing low, which k = 2 swings with
    strict-close breaks do not produce from valid data (none in the real history either). The branch is mirrored from
    state/structure.py anyway; checked here by placing the scanner in that state: ALL states, both references cleared,
    one `ambiguous` event, no break label."""
    from bots.tradegenome_sentinel.data.session_series import Entry
    from bots.tradegenome_sentinel.state.structure import ALL, BULLISH
    from bots.tradegenome_sentinel.state.swings import HIGH, LOW, Swing
    t0 = utc(2026, 4, 14, 8)
    sc = TfScanner("1M", True, False)
    out = []
    sc.on_event = out.append
    h, lo = Swing(HIGH, t0 - 10 * M, D(100), t0 - 8 * M), Swing(LOW, t0 - 6 * M, D(102), t0 - 4 * M)
    sc.s.states, sc.s.run_start = frozenset({BULLISH}), t0 - 20 * M
    sc.s.high, sc.s.high_at, sc.s.low, sc.s.low_at = h.price, h.opened_at, lo.price, lo.opened_at
    sc.s.ref = {HIGH: h, LOW: lo}
    sc.push(Entry(Timeframe.M1, t0, Bar(Timeframe.M1, t0, D(101), D(101), D(101), D(101), D(1))))
    assert [(e.label, e.state_before, e.state_after) for e in out] == [("ambiguous", frozenset({BULLISH}), ALL)]
    assert (sc.s.high, sc.s.low, sc.s.ref) == (None, None, {HIGH: None, LOW: None}) and sc.s.states == ALL


def test_missing_bars_reset_and_stay_equivalent_at_every_step():
    start = utc(2026, 4, 14)
    s = build(irregular(start, start + timedelta(hours=10), 7, gap_every=97), start, start + timedelta(hours=10))
    r1 = every_step(s[Timeframe.M1], reg=False)
    r3 = every_step(s[Timeframe.M3], reg=False)
    assert any(e["label"] == "reset" for e in r1.event_rows) and any(e["label"] == "reset" for e in r3.event_rows)


def test_swing_confirmation_is_stamped_at_pivot_plus_two_and_never_earlier():
    start = utc(2026, 4, 14, 8)
    s = build(noisy(start, start + timedelta(hours=3)), start, start + timedelta(hours=3))[Timeframe.M1]
    sc = TfScanner("1M", True, False)
    seen = []
    sc.on_event = seen.append
    for i, e in enumerate(s.entries):
        sc.push(e)
        for ev in seen:  # every event and its reference are known at or before the entry just pushed
            assert ev.confirmed_at <= e.closes_at
            if ev.ref_opened_at is not None:
                assert ev.ref_opened_at + 2 * M < ev.confirmed_at


# ---- recovery after a processed input changes ---------------------------------------------------------------------

def test_late_gap_fill_restores_a_checkpoint_and_matches_the_new_full_recomputation():
    start, end = utc(2026, 4, 14), utc(2026, 4, 15)
    full = irregular(start, end, 11)
    hole = utc(2026, 4, 14, 18, 7)
    a = build({t: b for t, b in full.items() if t != hole}, start, end)
    b = build(full, start, end)
    for tf in (Timeframe.M1, Timeframe.M3, Timeframe.M5):
        r = ResumableTf(tf.label, True, tf == Timeframe.M5, checkpoint_every=100, to_regime=om.regime_row)
        r.update(a[tf])
        assert any(not e.valid for e in a[tf].entries)
        info = r.update(b[tf])  # the hole is filled: a processed entry changed
        ev, rg = batch(b[tf], reg=tf == Timeframe.M5)
        assert r.event_rows == ev and r.regime_rows == rg, tf
        assert r.stats["rollbacks"] == 1 and info["rolled_back_to"] is not None
        changed = b[tf].first_index_from(hole - (hole - start) % tf.delta)
        assert 0 < info["rolled_back_to"] <= changed and changed - info["rolled_back_to"] < 100  # a checkpoint, not 0


def test_revised_bar_retracted_series_and_moved_history_start_are_recovered():
    start, end = utc(2026, 4, 14), utc(2026, 4, 14, 20)
    data = irregular(start, end, 21)
    s = build(data, start, end)[Timeframe.M1]
    r = ResumableTf("1M", True, False, checkpoint_every=64)
    r.update(s)
    i = len(s.entries) - 300
    e = s.entries[i]
    revised = Bar(Timeframe.M1, e.opened_at, e.bar.open, e.bar.high + 5, e.bar.low, e.bar.close + 3, e.bar.volume)
    s2 = build({**data, e.opened_at: revised}, start, end)[Timeframe.M1]
    r.update(s2)
    assert r.event_rows == batch(s2, reg=False)[0] and r.stats["rollbacks"] == 1
    s3 = prefix(s2, len(s2.entries) - 120)  # retracted tail
    r.update(s3)
    assert r.event_rows == batch(s3, reg=False)[0] and r.stats["rollbacks"] == 2
    later = start + timedelta(hours=2)
    s4 = build({t: b for t, b in data.items() if t >= later}, later, end)[Timeframe.M1]
    r.update(s4)
    assert r.event_rows == batch(s4, reg=False)[0] and r.stats["full_rebuilds"] == 1


def test_kept_window_equals_the_filtered_full_output():
    start, end = utc(2026, 4, 13), utc(2026, 4, 16)
    s = build(noisy(start, end), start, end)[Timeframe.M5]
    keep = int(utc(2026, 4, 15).timestamp() * 1000)
    r = ResumableTf("5M", True, True, keep_from_ms=keep, to_regime=om.regime_row)
    for n in range(100, len(s.entries) + 1, 37):
        r.update(prefix(s, n))
    r.update(s)
    ev, rg = batch(s)
    assert r.event_rows == [x for x in ev if x["at_ms"] >= keep] and r.regime_rows == [x for x in rg if x["at_ms"] >= keep]


def test_a_bucket_straddling_the_trusted_boundary_is_refingerprinted_and_a_change_is_caught_at_once():
    """Trust is by CLOSE time: an entry that opened before `trusted_until` but closes after it holds later minutes
    and must be re-checked. A late change to such a minute is detected at the next update (rollback, exact output)."""
    start, end = utc(2026, 4, 13), utc(2026, 4, 15)
    data = noisy(start, end)
    trusted = utc(2026, 4, 14, 9, 47)  # inside the 08:00-12:00 4H bucket, the 09:45-10:00 15M bucket, ...
    s = build(data, start, end)
    t = utc(2026, 4, 14, 9, 52)  # a minute after the boundary, inside the straddling buckets
    b = data[t]
    s2 = build({**data, t: Bar(Timeframe.M1, t, b.open, b.high + 30, b.low, b.close + 20, b.volume)}, start, end)
    for tf in (Timeframe.M5, Timeframe.M15, Timeframe.M30, Timeframe.H1, Timeframe.H4):
        straddling = [e for e in s[tf].entries if e.opened_at < trusted < e.closes_at]
        assert straddling, tf  # every one of these timeframes has a bucket across the boundary
        r = ResumableTf(tf.label, tf in se.TFS, True, checkpoint_every=10, trusted_until=trusted, to_regime=om.regime_row)
        r.update(s[tf])
        info = r.update(s2[tf])
        assert info["rolled_back_to"] is not None, tf
        assert (r.event_rows, r.regime_rows) == batch(s2[tf], tf in se.TFS, True), tf


def test_a_change_inside_the_trusted_part_is_caught_by_verification_which_disables_the_store():
    start, end = utc(2026, 4, 13), utc(2026, 4, 15)
    data = noisy(start, end)
    s = build(data, start, end)
    store = om.ResumableStore(trusted_until=utc(2026, 4, 14, 12))
    with definition.active(definition.LQ05):
        out = store.compute(s)
        full = om.compute(s)
        assert out["regime"] == full["regime"] and out["events"] == full["events"]
        assert store.verify(s)[0] == [] and store.healthy
        t = utc(2026, 4, 13, 9, 30)  # inside the trusted part: cannot happen in live (read-only gated minutes)
        b = data[t]
        s2 = build({**data, t: Bar(Timeframe.M1, t, b.open, b.high + 50, b.low, b.close + 40, b.volume)}, start, end)
        store.compute(s2)
        bad, _ = store.verify(s2)  # defence in depth: the fresh recomputation exposes it
    assert bad and not store.healthy and store.disabled_reason.startswith("mismatch")


def test_rotation_verifies_every_part_and_a_single_part_mismatch_disables_at_once():
    start, end = utc(2026, 4, 13), utc(2026, 4, 14)
    s = build(noisy(start, end), start, end)
    store = om.ResumableStore()
    with definition.active(definition.LQ05):
        store.compute(s)
        seen = [store.part_name(store.next_part()) for _ in range(len(store.parts))]
        assert sorted(seen) == sorted(["regime:5M", "regime:15M", "regime:30M", "regime:1H", "regime:4H",
                                       "struct:1M", "struct:3M", "struct:5M", "struct:15M"])
        for part in store.parts:
            assert store.verify_part(s, part)
        rows = store.tfs[Timeframe.M3].event_rows
        rows[3] = {**rows[3], "label": "MSS" if rows[3]["label"] != "MSS" else "BOS"}
        assert not store.verify_part(s, ("struct", Timeframe.M3))
    assert not store.healthy and store.mismatches == ["struct:3M"] and len(store.verified_at) == 9


def _fake_live(store):
    return SimpleNamespace(mtf_store=store, mtf_cache=om.TfCache(), _mtf_full_verified=False, mtf_verify=None)


def test_live_source_serves_the_full_recomputation_in_the_same_rebuild_that_detects_a_mismatch(monkeypatch):
    from bots.tradegenome_sentinel.live import source
    from bots.tradegenome_sentinel.live.source import LiveSource
    monkeypatch.setattr(source, "MTF_VERIFY_EVERY", 1)
    start, end = utc(2026, 4, 13), utc(2026, 4, 14)
    s = build(noisy(start, end), start, end)
    with definition.active(definition.LQ05):
        full = om.compute(s)
        fake = _fake_live(om.ResumableStore())
        first = LiveSource._mtf(fake, s)  # first build: every part verified
        assert first["mode"] == "resumable" and fake.mtf_verify["checked"] == "all parts" and fake.mtf_verify["ok"]
        second = LiveSource._mtf(fake, s)  # then one part per rebuild
        assert second["mode"] == "resumable" and fake.mtf_verify["checked"] == "regime:5M"
        rows = fake.mtf_store.tfs[Timeframe.M5].regime_rows
        rows[0] = {**rows[0], "label": "corrupted"}
        fake.mtf_store._next = 0  # the next rotation slot is regime:5M, the corrupted part
        third = LiveSource._mtf(fake, s)
        fourth = LiveSource._mtf(fake, s)
    assert third["mode"] == "full (resumable disabled: mismatch regime:5M)" and fourth["mode"] == third["mode"]
    assert third["regime"] == full["regime"] and third["events"] == full["events"]  # served from the full path


def test_an_exception_in_the_resumable_path_disables_it_and_serves_full(monkeypatch):
    from bots.tradegenome_sentinel.live.source import LiveSource
    start, end = utc(2026, 4, 13), utc(2026, 4, 14)
    s = build(noisy(start, end), start, end)
    store = om.ResumableStore()

    def boom(series):
        raise RuntimeError("boom")

    monkeypatch.setattr(store, "compute", boom)
    with definition.active(definition.LQ05):
        out = LiveSource._mtf(_fake_live(store), s)
        full = om.compute(s)
    assert out["mode"] == "full (resumable disabled: error: RuntimeError: boom)" and out["events"] == full["events"]
    assert not store.healthy


def test_the_live_sources_gated_minutes_are_read_only():
    from bots.tradegenome_sentinel.live.source import LiveSource
    t = utc(2026, 4, 14, 8)
    gated = {t: Bar(Timeframe.M1, t, D(1), D(2), D(0), D(1), D(1))}
    src = LiveSource(gated, t + M, {}, SimpleNamespace(), None,
                     {Timeframe.M1: timedelta(hours=1), Timeframe.H1: timedelta(hours=1)})
    with pytest.raises(TypeError):
        src.gated_m1[t + M] = gated[t]
    with pytest.raises(Exception):
        gated[t].close = D(5)  # Bars are frozen dataclasses
    gated[t + M] = gated[t]  # the caller's dict changing later does not reach the live source
    assert list(src.gated_m1) == [t]


def test_early_history_revision_rolls_back_to_the_first_checkpoint_and_matches():
    start, end = utc(2026, 4, 14), utc(2026, 4, 14, 12)
    data = irregular(start, end, 33)
    s = build(data, start, end)[Timeframe.M1]
    r = ResumableTf("1M", True, False, checkpoint_every=100)
    r.update(s)
    e = s.entries[5]
    s2 = build({**data, e.opened_at: Bar(Timeframe.M1, e.opened_at, e.bar.open, e.bar.high + 9, e.bar.low - 9,
                                         e.bar.close, e.bar.volume)}, start, end)[Timeframe.M1]
    info = r.update(s2)
    assert info["rolled_back_to"] == 0 and r.event_rows == batch(s2, reg=False)[0]


def test_live_source_falls_back_to_full_after_a_mismatch(monkeypatch):
    from bots.tradegenome_sentinel.live import source
    from bots.tradegenome_sentinel.live.source import LiveSource
    monkeypatch.setattr(source, "MTF_VERIFY_EVERY", 1)  # live checks every 3rd rebuild (owner 10 Dec 2026)
    start, end = utc(2026, 4, 13), utc(2026, 4, 14)
    s = build(noisy(start, end), start, end)
    fake = _fake_live(om.ResumableStore())
    with definition.active(definition.LQ05):
        first = LiveSource._mtf(fake, s)
        assert first["mode"] == "resumable" and fake.mtf_verify["ok"]
        monkeypatch.setattr(fake.mtf_store, "verify_part", lambda series, part: fake.mtf_store.disable("mismatch x", ["x"]))
        second = LiveSource._mtf(fake, s)
        third = LiveSource._mtf(fake, s)
    assert second["mode"] == third["mode"] == "full (resumable disabled: mismatch x)"
    assert second["events"] == third["events"] == first["events"]


def test_tfcache_key_changes_when_a_bar_is_revised_with_the_same_count():
    start, end = utc(2026, 4, 14), utc(2026, 4, 14, 6)
    data = noisy(start, end)
    s = build(data, start, end)[Timeframe.M5]
    t = s.entries[10].opened_at
    b = data[t]
    s2 = build({**data, t: Bar(Timeframe.M1, t, b.open, b.high + 1, b.low, b.close, b.volume)}, start, end)[Timeframe.M5]
    assert len(s.entries) == len(s2.entries) and len(s.invalid()) == len(s2.invalid())
    assert om.TfCache.key(s) != om.TfCache.key(s2)  # R3


# ---- real data -------------------------------------------------------------------------------------------------------

def _gated():
    from bots.tradegenome_sentinel.data import gate
    from bots.tradegenome_sentinel.data.loader import load_cache
    if not gate.CACHE_1M.exists():
        pytest.skip("gated 1M cache not present on this machine")
    return load_cache(gate.CACHE_1M, Timeframe.M1)


def test_real_data_incrementally_over_twelve_days_at_230_deterministic_cut_points():
    m1 = _gated()
    end = m1.last + M
    start = (end - timedelta(days=12)).replace(hour=0, minute=0, second=0, microsecond=0)
    data = {t: b for t, b in m1.bars.items() if start <= t}
    s = build(data, start, end)
    span = int((end - start).total_seconds() // 60)
    cuts = sorted({start + M * (span * k // 230) for k in range(1, 231)})
    assert len(cuts) >= 200
    tfs = [(Timeframe.M1, True, False), (Timeframe.M3, True, False), (Timeframe.M5, True, True),
           (Timeframe.M15, True, True), (Timeframe.M30, False, True)]
    rs = {tf: ResumableTf(tf.label, ev, rg, to_regime=om.regime_row) for tf, ev, rg in tfs}
    compared = 0
    for cut in cuts:
        for tf, ev, rg in tfs:
            n = s[tf].first_index_from(cut - tf.delta + M)  # entries closed by the cut
            p = prefix(s[tf], n)
            rs[tf].update(p)
            assert (rs[tf].event_rows, rs[tf].regime_rows) == batch(p, ev, rg), (tf.label, cut)
            compared += 1
    assert compared == len(cuts) * len(tfs)
    # point in time: the prefix at a cut equals a series freshly built from the data available at that cut
    for cut in cuts[::46]:
        fresh = build({t: b for t, b in data.items() if t + M <= cut}, start, cut)
        for tf, _, _ in tfs:
            n = s[tf].first_index_from(cut - tf.delta + M)
            assert fresh[tf].entries == s[tf].entries[:n], (tf.label, cut)


def test_real_full_history_store_equals_full_compute_and_the_regime_02_baseline():
    from bots.tradegenome_sentinel.tests.test_sentinel_regime03_prep import SNAPSHOT, SNAPSHOT_PIN, digest
    if not SNAPSHOT.exists():
        pytest.skip("lq-0.5 snapshot not present on this machine")
    m1 = _gated()
    with definition.active(definition.LQ05):
        s = om.all_series(m1.bars, m1.last + M)
        store = om.ResumableStore()
        out = store.compute(s)
        full = om.compute(s)
    assert out["regime"] == full["regime"] and out["events"] == full["events"]
    pins = {tf: digest([{"tf": tf, **{k: r[k] for k in ("opened_at", "at", "label", "structure", "volatility", "atr")}}
                        for r in out["regime"][tf]]) for tf in ("4H", "1H", "15M")}
    assert pins == SNAPSHOT_PIN  # regime-0.2 baseline exact
    with definition.active(definition.LQ05):
        assert [om.regime_row(r) for r in regime(s[Timeframe.H1], REGIME_02)] == out["regime"]["1H"]


# ---- Gate 5C: verification status semantics ---------------------------------------------------------------------------

def test_verification_status_moves_from_verified_now_to_unverified_and_a_rollback_lowers_the_verified_mark():
    start, end = utc(2026, 4, 13), utc(2026, 4, 14)
    data = noisy(start, end)
    s = build(data, start, end)
    store = om.ResumableStore()
    with definition.active(definition.LQ05):
        store.compute(s)
        assert set(p["state"] for p in store.status()["parts"].values()) == {"never_verified"}
        assert store.verify_part(s, ("struct", Timeframe.M1))
        st = store.status()["parts"]["struct:1M"]
        end_ms = int(s[Timeframe.M1].entries[-1].closes_at.timestamp() * 1000)
        assert (st["state"], st["verified_asof_ms"], st["rebuilds_ago"]) == ("verified_now", end_ms, 0)
        later = end + timedelta(minutes=7)
        s2 = build({**data, **noisy(end, later)}, start, later)
        store.compute(s2)  # newer rows exist now; the old check still covers rows up to end_ms only
        st = store.status()["parts"]["struct:1M"]
        assert (st["state"], st["verified_asof_ms"], st["rebuilds_ago"]) == ("resumable_unverified", end_ms, 1)
        t = utc(2026, 4, 13, 20, 10)  # a processed minute changes: rows from it on are re-scanned, so not verified
        b = data[t]
        s3 = build({**data, **noisy(end, later), t: Bar(Timeframe.M1, t, b.open, b.high + 4, b.low, b.close, b.volume)},
                   start, later)
        store.compute(s3)
        st = store.status()["parts"]["struct:1M"]
        assert st["state"] == "resumable_unverified" and st["verified_asof_ms"] < int((t + M).timestamp() * 1000)


def test_served_payloads_say_how_they_were_produced(monkeypatch):
    from bots.tradegenome_sentinel.live import source
    from bots.tradegenome_sentinel.live.source import LiveSource
    monkeypatch.setattr(source, "MTF_VERIFY_EVERY", 1)  # live checks every 3rd rebuild (owner 10 Dec 2026)
    start, end = utc(2026, 4, 13), utc(2026, 4, 14)
    s = build(noisy(start, end), start, end)
    with definition.active(definition.LQ05):
        fake = _fake_live(om.ResumableStore())
        first = LiveSource._mtf(fake, s)
        assert first["verification"]["mode"] == "resumable" and first["verification"]["healthy"]
        assert {p["state"] for p in first["verification"]["parts"].values()} == {"verified_now"}  # all parts, 1st build
        second = LiveSource._mtf(fake, s)
        states = {k: v["state"] for k, v in second["verification"]["parts"].items()}
        assert states["regime:5M"] == "verified_now" and list(states.values()).count("verified_now") == 1
        fake.mtf_store.disable("mismatch test", ["x"])
        third = LiveSource._mtf(fake, s)
        replay = om.view(om.compute(s), 0, 2**62, {})
    assert third["verification"] == {"mode": "full", "healthy": False, "disabled_reason": "mismatch test", "parts": {}}
    assert replay["verification"]["mode"] == "full"  # replay serves full recomputations


def test_regime_04_extras_resume_exactly_and_a_mismatch_switches_only_the_extras_to_full():
    """doc 72: 1M / 3M / 1D rows beside regime-0.3; their own scanners, check and verification_x."""
    from bots.tradegenome_sentinel.live.source import LiveSource
    start, end = utc(2026, 4, 13), utc(2026, 4, 15)
    data = noisy(start, end)
    with definition.active(definition.LQ05):
        store = om.ResumableStore()
        for cut in (utc(2026, 4, 14), utc(2026, 4, 14, 9), end):  # successive live series
            s = build(data, start, cut)
            got = store.compute_x(s)
            assert got["regime_x"] == om.compute_x(s)["regime_x"] and sorted(got["regime_x"]) == ["1D", "1M", "3M"]
        assert store.check_x(s) == "all extras" and store.x_healthy
        assert {p["state"] for p in store.status_x()["parts"].values()} == {"verified_now"}
        assert len(store.parts) == 9 and store.healthy  # the regime-0.3 / struct rotation is untouched
        fake = SimpleNamespace(mtf_store=store, mtf_cache=om.TfCache())
        store.xtfs[Timeframe.M1].regime_rows[5] = {**store.xtfs[Timeframe.M1].regime_rows[5], "label": "bogus"}
        store._next_x, store.x_rebuild = 0, om.X_VERIFY_EVERY - 1  # the next rebuild checks 1M
        served = LiveSource._mtf_x(fake, s)
    assert not store.x_healthy and store.x_disabled_reason == "mismatch regime:1M" and store.healthy
    assert served["verification_x"]["mode"] == "full" and served["regime_x"] == om.compute_x(s)["regime_x"]
    assert all(r["label"] != "bogus" for r in served["regime_x"]["1M"])


def test_after_the_first_full_check_one_part_is_checked_every_third_rebuild():
    """Owner 10 Dec 2026 "every page is slow": the part check every rebuild was ~¼ of a viewer's CPU."""
    from bots.tradegenome_sentinel.live.source import MTF_VERIFY_EVERY, LiveSource
    start, end = utc(2026, 4, 13), utc(2026, 4, 14)
    s = build(noisy(start, end), start, end)
    with definition.active(definition.LQ05):
        fake = _fake_live(om.ResumableStore())
        checked = []
        for _ in range(1 + 2 * MTF_VERIFY_EVERY):
            before = fake.mtf_store.verifications
            out = LiveSource._mtf(fake, s)
            checked.append(fake.mtf_store.verifications != before)
            assert out["mode"] == "resumable"
    assert MTF_VERIFY_EVERY == 3 and checked == [True, False, False, True, False, False, True]
