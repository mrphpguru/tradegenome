"""zone-0.1 detection — Phase 2B Slice 1 (28_FVG_OB_ZONES_ZONE_0_1_SPEC.md revision 5; gate G1 of
30_PHASE2B_IMPLEMENTATION_READINESS.md §6).

Covers ZT-1 … ZT-7, ZT-14, ZT-21 (formation part), ZT-22, ZT-23, the formation-level prefix property and the
revision-5 pins A-6 (re-walk = `_order_blocks`), A-7 (params hash) and A-8 (lq-0.5 calendar). Real data: the gated 1M
cache truncated before DEV_TO only; validation and holdout stay sealed.
"""
from __future__ import annotations

import hashlib
import json
from collections import Counter
from datetime import datetime, timedelta
from decimal import Decimal as D
from pathlib import Path

import pytest

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data.bars import UTC, Bar, Timeframe
from bots.tradegenome_sentinel.data.session_series import Entry, SessionSeries
from bots.tradegenome_sentinel.data.sessions import NEW_YORK, closed
from bots.tradegenome_sentinel.facts import zones, zones01 as z
from bots.tradegenome_sentinel.state.structure import UP, Event as StructureEvent
from bots.tradegenome_sentinel.state.structure_events import BOS, CHOCH, MSS, classify
from bots.tradegenome_sentinel.tests.test_sentinel_facts import noisy, utc

PKG = Path(__file__).resolve().parents[1]
REPO = PKG.parents[1]
H1, M5 = Timeframe.H1, Timeframe.M5
T0 = utc(2026, 3, 2, 0, 0)


def attrs(q: z.Zone) -> dict:
    return dict(q.attributes)


def hand(tf: Timeframe, rows, start: datetime = T0, gaps: dict[int, timedelta] | None = None) -> SessionSeries:
    """A session series from (open, high, low, close) rows; `gaps[i]`: extra time before row i (a closed window)."""
    out, t = [], start
    for i, r in enumerate(rows):
        t += (gaps or {}).get(i, timedelta(0))
        out.append(Entry(tf, t, Bar(tf, t, *(D(str(x)) for x in r), D(1))))
        t += tf.delta
    return SessionSeries(tf, out)


WARMUP = [(100, 100.5, 99.5, 100)] * 20  # true range 1.0 → ATR 1.0
BULL = [(100, 100.5, 99.5, 100), (100, 103.2, 99.9, 103), (103, 103.5, 101, 103.2)]  # gap 100.5 … 101
BEAR = [(100, 100.5, 99.5, 100), (100, 100.1, 96.8, 97), (97, 99, 96.5, 96.8)]  # gap 99 … 99.5


# ---- ZT-1 / ZT-2 / ZT-3 · FVG -----------------------------------------------------------------------------------------

@pytest.mark.parametrize("rows, side, top, bottom", [(BULL, "bull", "101", "100.5"), (BEAR, "bear", "99.5", "99")],
                         ids=["bull", "bear"])
def test_zt1_zt2_fvg_boundaries_and_times(rows, side, top, bottom):
    s = hand(M5, WARMUP + rows)
    [f] = z.detect(s).zones
    m, c = s.entries[21], s.entries[22]
    assert (f.kind, f.tf, f.side, f.top, f.bottom) == ("fvg", "5M", side, D(top), D(bottom))
    assert f.formed_at == m.opened_at and f.confirmed_at == c.closes_at
    assert f.key == z.zone_key("fvg", "5M", side, m.opened_at)
    assert attrs(f)["size"] == str(D(top) - D(bottom)) and D(attrs(f)["atr"]) == 1


@pytest.mark.parametrize("m, c", [
    ((100, 103.2, 99.9, 103), (103, 103.5, 100.6, 103.2)),  # size 0.1 < 0.15 × ATR
    ((100, 100.9, 100, 100.8), (100.8, 101.5, 101, 101.2)),  # middle range 0.9 < 1.0 × ATR
    ((100, 103.2, 99.9, 101.5), (101.5, 103.5, 101, 103.2)),  # body 1.5 < 0.5 × range 3.3
    ((103, 103.2, 99.9, 100.2), (100.2, 103.5, 101, 103.2)),  # body against the gap direction
    ((101.5, 103.2, 99.9, 101.5), (101.5, 103.5, 101, 103.2)),  # doji
], ids=["size", "middle_range", "body_share", "body_direction", "doji"])
def test_zt3_each_qualification_failure_gives_no_fvg(m, c):
    assert z.detect(hand(M5, WARMUP + [BULL[0], m, c])).zones == []


def test_zt3_no_atr_gives_no_fvg():
    assert z.detect(hand(M5, BULL)).zones == []
    assert z.detect(hand(M5, WARMUP + BULL)).zones  # the same triple with ATR qualifies


# ---- ZT-4 · Z-2 session discontinuity -----------------------------------------------------------------------------------

@pytest.mark.parametrize("at", [21, 22], ids=["before_middle", "before_third"])
def test_zt4_a_triple_spanning_a_closed_window_is_rejected_counted_once_and_never_kept(at):
    s = hand(M5, WARMUP + BULL, gaps={at: timedelta(hours=1)})  # e.g. the daily break
    d = z.detect(s)
    assert d.zones == []
    [c] = d.counts
    assert (c.kind, c.key, c.at) == (z.REJECTED_DISCONTINUITY, z.zone_key("fvg", "5M", "bull", s.entries[21].opened_at),
                                     s.entries[22].closes_at)


@pytest.fixture(scope="module")
def synthetic():
    start, end = utc(2026, 3, 30, 0, 0), utc(2026, 4, 17, 0, 0)  # daily breaks, two weekends, Good Friday 2026-04-03
    data = noisy(start, end)
    return data, start, end, z.build_series(data, end, start)


def test_zt4_on_the_session_calendar_kept_triples_are_contiguous_and_every_rejection_spans_a_closure(synthetic):
    _, _, _, series = synthetic
    rejected = 0
    for tf in z.ZONE_TFS:
        s = series[tf]
        d = z.detect(s)
        for f in (q for q in d.zones if q.kind == "fvg"):
            i = s.index_of(f.formed_at)
            a, m, c = s.entries[i - 1], s.entries[i], s.entries[i + 1]
            assert a.closes_at == m.opened_at and m.closes_at == c.opened_at
        lq = {z.zone_key("fvg", tf.label, f.side, f.formed_at): f for f, _ in zones._fvgs(s)}
        for c in (c for c in d.counts if c.kind == z.REJECTED_DISCONTINUITY):
            rejected += 1
            f = lq[c.key]
            i = s.index_of(f.formed_at)
            a, m, cc = s.entries[i - 1], s.entries[i], s.entries[i + 1]
            with definition.active(z.CALENDAR):
                assert closed(a.closes_at) or closed(m.closes_at)  # the first minute after a or m is closed
            assert c.at == cc.closes_at
    assert rejected > 0


# ---- ZT-5 / ZT-6 / ZT-7 · OB --------------------------------------------------------------------------------------------

def b1_series(k: int) -> tuple[SessionSeries, int]:
    """A bullish OB whose break bar is bar k counted from the OB candle (the candle is bar 1). Returns (series, candle)."""
    rows, p = list(WARMUP), D(100)
    rows += [(100, 110, 99.5, 100), (100, 100.4, 99.4, 99.8), (99.8, 100.2, 99.2, 99.6)]  # swing high 110
    p = D("99.6")
    for _ in range(8):
        rows.append((p, p + D("0.1"), p - D("1.4"), p - D("1.3")))
        p -= D("1.3")
    candle = len(rows)
    a_high = p + D("0.2")
    rows.append((p, a_high, p - D("1.5"), p - D("1.2")))  # the OB candle (bearish) = the leg's lowest low
    p -= D("1.2")
    rows.append((p + D("0.1"), p + D("3.5"), p, p + D("3.3")))  # displacement middle bar
    p += D("3.3")
    rows.append((p, p + D("0.6"), a_high + D("0.3"), p + D("0.4")))  # FVG third bar
    p += D("0.4")
    n = k - 4  # candle, middle, third, n stairs, break
    step = (D("109.5") - p) / n
    for _ in range(n):  # rising highs and lows: no swing forms, nothing breaks
        rows.append((p, p + step + D("0.05"), p - D("0.05"), p + step))
        p += step
    rows.append((p, D("111.5"), p - D("0.05"), D("111")))  # closes beyond 110: the break
    rows += [(111, 111.2, 110.8, 111)] * 5
    return hand(H1, rows), candle


def fvg_at(d: z.Detection, s: SessionSeries, i: int) -> list[z.Zone]:
    return [q for q in d.zones if q.kind == "fvg" and q.formed_at == s.entries[i].opened_at]


def test_zt5_valid_ob_candle_range_confirmation_and_derived_from():
    s, candle = b1_series(60)
    d = z.detect(s)
    [ob] = [q for q in d.zones if q.kind == "ob"]
    [fvg] = fvg_at(d, s, candle + 1)  # the displacement triple (candle, middle, third)
    e = s.entries[candle]
    assert (ob.side, ob.formed_at, ob.top, ob.bottom) == ("bull", e.opened_at, e.bar.high, e.bar.low)
    assert ob.confirmed_at == s.entries[candle + 59].closes_at
    assert ob.derived_from == (fvg.key,)
    assert attrs(ob)["k"] == "60" and attrs(ob)["break_label"] in (BOS, CHOCH, MSS)
    assert ob.key == z.zone_key("ob", "1H", "bull", e.opened_at)


def test_zt5_every_ob_follows_the_rule_on_the_synthetic_calendar(synthetic):
    _, _, _, series = synthetic
    n = 0
    for tf in z.ZONE_TFS:
        s = series[tf]
        d = z.detect(s)
        by_key = {q.key: q for q in d.zones}
        for ob in (q for q in d.zones if q.kind == "ob"):
            n += 1
            e = s.entries[s.index_of(ob.formed_at)]
            assert (ob.top, ob.bottom) == (e.bar.high, e.bar.low)
            assert (e.bar.close < e.bar.open) if ob.side == "bull" else (e.bar.close > e.bar.open)
            [dk] = ob.derived_from
            f = by_key[dk]  # resolves to a kept zone-0.1 FVG of the same tf and side
            assert (f.kind, f.tf, f.side) == ("fvg", ob.tf, ob.side)
            origin = s.index_of(datetime.fromisoformat(attrs(ob)["leg_origin"]))
            b = s.index_of(ob.confirmed_at - s.tf.delta)
            assert origin - zones.OB_SEARCH_BARS <= s.index_of(ob.formed_at) <= origin
            assert origin <= s.index_of(f.formed_at) - 1 and s.index_of(f.formed_at) + 1 <= b
            assert int(attrs(ob)["k"]) == b - s.index_of(ob.formed_at) + 1
    assert n > 20


def test_zt5_break_label_equals_the_struct_classifier(synthetic):
    _, _, _, series = synthetic
    for tf in z.ZONE_TFS:
        s = series[tf]
        labels = {(e.confirmed_at, e.direction): e.label for e in classify(s) if e.label in (BOS, CHOCH, MSS)}
        for ob in (q for q in z.detect(s).zones if q.kind == "ob"):
            direction = "up" if ob.side == "bull" else "down"
            assert attrs(ob)["break_label"] == labels[(ob.confirmed_at, direction)]


def test_zt6_no_ob_when_the_only_displacement_spans_a_closure():
    s, candle = b1_series(60)
    gapped = hand(H1, [(e.bar.open, e.bar.high, e.bar.low, e.bar.close) for e in s.entries],
                  gaps={candle + 2: timedelta(hours=1)})  # a closed hour between the middle and third bars
    d = z.detect(gapped)
    assert [q for q in d.zones if q.kind == "ob"] == [] and fvg_at(d, gapped, candle + 1) == []
    assert [(c.kind, c.key) for c in d.counts] == [
        (z.REJECTED_DISCONTINUITY, z.zone_key("fvg", "1H", "bull", gapped.entries[candle + 1].opened_at))]
    assert len(zones._order_blocks(gapped, zones._fvgs(gapped))) == 1  # lq-0.5 keeps it (spanning FVGs allowed)


def test_zt6_no_ob_without_an_opposing_candle_or_a_displacement():
    s, candle = b1_series(60)
    assert [q for q in z.detect(s).zones if q.kind == "ob"]  # the unmodified fixture has its OB
    rows = [(e.bar.open, e.bar.high, e.bar.low, e.bar.close) for e in s.entries]
    o, h, l, c = rows[candle]
    no_candle = rows[:candle - 3] + [(r[3], r[1], r[2], r[0]) for r in rows[candle - 3:candle]] + [(c, h, l, o)] + rows[candle + 1:]
    assert [q for q in z.detect(hand(H1, no_candle)).zones if q.kind == "ob"] == []
    m = rows[candle + 1]
    weak = rows[:candle + 1] + [(m[0], m[1], m[2], m[0] + D("0.5"))] + rows[candle + 2:]  # middle bar not displacing
    assert [q for q in z.detect(hand(H1, weak)).zones if q.kind == "ob"] == []


def _with_duplicate(monkeypatch, s):
    """Append to the re-walk a later break resolving to the same candle and side (the A-6 counting path)."""
    real = z._rewalk

    def rewalk(series, kept):
        out = real(series, kept)
        side, origin, ev, disp, label = out[0]
        later = StructureEvent(ev.at + 3 * series.tf.delta, UP, ev.states, ev.ref)
        return out + [(side, origin, later, disp, label)]
    monkeypatch.setattr(z, "_rewalk", rewalk)
    return s


def test_zt7_two_breaks_to_one_candle_give_one_ob_and_a_duplicate_count(monkeypatch):
    s, candle = b1_series(60)
    plain = z.detect(s)
    d = z.detect(_with_duplicate(monkeypatch, s))
    assert d.zones == plain.zones
    [c] = d.counts
    [ob] = [q for q in d.zones if q.kind == "ob"]
    assert (c.kind, c.key, c.at) == (z.DUPLICATE_BREAK, ob.key, ob.confirmed_at + 3 * H1.delta)


def test_a6_the_rewalk_is_checked_against_order_blocks(monkeypatch):
    s, _ = b1_series(60)
    monkeypatch.setattr(zones, "_order_blocks", lambda series, fvgs: [])
    with pytest.raises(z.RewalkMismatch):
        z.detect(s)


# ---- ZT-14 · B-1 ----------------------------------------------------------------------------------------------------------

def test_zt14_k_120_is_not_created_and_counted_once_and_k_119_is_created():
    s119, c119 = b1_series(119)
    [ob] = [q for q in z.detect(s119).zones if q.kind == "ob"]
    assert attrs(ob)["k"] == "119" and ob.formed_at == s119.entries[c119].opened_at
    s120, c120 = b1_series(120)
    d = z.detect(s120)
    assert [q for q in d.zones if q.kind == "ob"] == []
    assert fvg_at(d, s120, c120 + 1)  # FVGs are never excluded (its displacement FVG stays)
    [c] = d.counts
    assert (c.kind, c.key) == (z.EXPIRED_BEFORE_AVAILABLE, z.zone_key("ob", "1H", "bull", s120.entries[c120].opened_at))
    assert c.at == s120.entries[c120 + 119].closes_at  # the would-be confirmation (break bar = bar 120)


def test_zt14_a_second_break_on_an_excluded_candle_adds_no_ob_and_no_second_b1_count(monkeypatch):
    s, _ = b1_series(120)
    d = z.detect(_with_duplicate(monkeypatch, s))
    assert [q for q in d.zones if q.kind == "ob"] == []
    assert Counter(c.kind for c in d.counts) == {z.EXPIRED_BEFORE_AVAILABLE: 1, z.DUPLICATE_BREAK: 1}


def test_zt14_prefix_builds_count_0_before_and_1_from_the_would_be_confirmation_and_rebuilds_agree():
    s, candle = b1_series(120)
    b = candle + 119
    before = SessionSeries(H1, s.entries[:b])  # data ending before the break bar closes
    at = SessionSeries(H1, s.entries[:b + 1])
    assert [c for c in z.detect(before).counts if c.kind == z.EXPIRED_BEFORE_AVAILABLE] == []
    assert len([c for c in z.detect(at).counts if c.kind == z.EXPIRED_BEFORE_AVAILABLE]) == 1
    assert z.detect(at).counts == z.detect(s).upto(s.entries[b].closes_at).counts
    assert z.detect(s) == z.detect(s)  # restart / rebuild


# ---- formation-level prefix property (no look-ahead in detection) -----------------------------------------------------

CUTS = (utc(2026, 4, 2, 13, 17), utc(2026, 4, 3, 12, 0), utc(2026, 4, 9, 21, 30), utc(2026, 4, 12, 22, 7),
        utc(2026, 4, 15, 10, 44))


@pytest.mark.parametrize("cut", CUTS, ids=[c.strftime("%m%d_%H%M") for c in CUTS])
def test_detection_over_data_truncated_at_any_instant_equals_the_full_detection_up_to_it(synthetic, cut):
    data, start, _, series = synthetic
    short = z.build_series({t: b for t, b in data.items() if t < cut}, cut, start)
    for tf in z.ZONE_TFS:
        full = z.detect(series[tf])
        assert z.detect(short[tf]) == full.upto(cut), tf
        assert any(q.confirmed_at > cut for q in full.zones)  # the full build does see later zones


def test_future_candles_cannot_change_formations_confirmed_before_them(synthetic):
    data, start, end, series = synthetic
    cut = utc(2026, 4, 9, 13, 17)
    k, changed = 0, {}
    for t, b in sorted(data.items()):
        if t < cut:
            changed[t] = b
            continue
        k += 1
        o = b.open + D(k) * D("0.7")
        changed[t] = Bar(Timeframe.M1, t, o, o + D("1.3"), o - D("0.4"), o + D("0.9"), b.volume)
    other = z.build_series(changed, end, start)
    for tf in z.ZONE_TFS:
        assert z.detect(other[tf]).upto(cut) == z.detect(series[tf]).upto(cut), tf


# ---- A-7 / A-8 · params hash and calendar ---------------------------------------------------------------------------------

def test_a7_params_hash_is_the_canonical_form_of_the_code_constants(monkeypatch):
    from bots.tradegenome_sentinel.live import feed
    p = z.params()
    assert p == {"fvg_min_atr": "0.15", "displacement_atr": "1.0", "body_share": "0.5", "atr_length": 14,
                 "ob_search_bars": 3, "swing_k": 2, "zone_tfs": ["5M", "15M", "30M", "1H"], "expiry_bars": 120,
                 "deadline_open_minutes": 60, "settle_seconds": 20, "history_start": "2026-01-19T12:00:00+00:00",
                 "closed_days": [["2026-04-03", "thin_market"]]}
    assert z.SETTLE_SECONDS == feed.SETTLE_SECONDS
    canonical = json.dumps(p, sort_keys=True, separators=(",", ":"))
    assert z.params_hash() == hashlib.sha256(canonical.encode()).hexdigest()[:16] == "e9f6cd559bc8a50a"
    monkeypatch.setattr(z, "EXPIRY_BARS", 121)
    assert z.params_hash() != "e9f6cd559bc8a50a"


def test_a8_detection_and_series_use_the_lq05_calendar_whatever_definition_the_caller_has(synthetic):
    data, start, end, series = synthetic
    with definition.active(definition.LQ02):  # lq-0.2 has no closed days
        other = z.build_series(data, end, start)
        for tf in z.ZONE_TFS:
            assert other[tf].entries == series[tf].entries
            assert z.detect(other[tf]) == z.detect(series[tf])
    good_friday = [e for e in series[H1].entries if e.opened_at.astimezone(NEW_YORK).date() == utc(2026, 4, 3).date()
                   and e.opened_at.astimezone(NEW_YORK).hour < 17]
    assert good_friday == []


def test_only_the_approved_timeframes(synthetic):
    with pytest.raises(ValueError):
        z.detect(hand(Timeframe.H4, WARMUP + BULL))


# ---- ZT-22 / ZT-23 · regression and key stability -------------------------------------------------------------------------

def sha(p: Path) -> str:
    """sha256 of the committed (LF) content: a CRLF checkout of the same commit hashes equal."""
    return hashlib.sha256(p.read_bytes().replace(b"\r\n", b"\n")).hexdigest()


def test_zt22_lq05_code_and_frozen_snapshot_are_byte_identical():
    assert sha(PKG / "facts" / "zones.py") == "48e451e231e6487441aef7a89d43e24b249fb5153ed11ede7aa7e8c0876e0d79"
    assert sha(PKG / "facts" / "model.py") == "3f280081f21d50762bb9cfc07c4fbce86ab563ce789ee7ef29b4bb1db3778155"
    snap = REPO / "storage" / "bot-sentinel" / "observer" / "0c6c9a4616ea" / "snapshot_lq-0.5_regime-0.2_dcd2bbfc5e78.json"
    assert sha(snap) == "b12fe1357a8111c0c9aafa824077e5b52acb92f2a80d21b7026283901bff2537"


def test_zt23_zone_key_is_the_spec_hash_and_ignores_thresholds_and_versions(synthetic, monkeypatch):
    t = utc(2026, 4, 6, 13, 5)
    body = json.dumps(["B-XAU_USDT", "fvg", "5M", "bull", int(t.timestamp() * 1000)])
    assert z.zone_key("fvg", "5M", "bull", t) == hashlib.sha256(body.encode()).hexdigest()[:16]
    _, _, _, series = synthetic
    base = {q.key: q for q in z.detect(series[M5]).zones}
    monkeypatch.setattr(zones, "FVG_MIN_ATR", D("0.05"))  # a different threshold: more zones, the same keys
    looser = {q.key: q for q in z.detect(series[M5]).zones}
    assert set(base) < set(looser)
    assert all((looser[k].formed_at, looser[k].side) == (q.formed_at, q.side) for k, q in base.items())


# ---- real data: development period only -------------------------------------------------------------------------------------

DEV_FROM = datetime.fromisoformat("2026-02-19T00:00:00+05:30").astimezone(UTC)
DEV_TO = datetime.fromisoformat("2026-06-24T00:00:00+05:30").astimezone(UTC)
# doc 28 §5.4 (2026-10-18): FVGs before Z-2, rejected by Z-2, OBs after Z-2, max k
MEASURED = {"5M": (2646, 25, 405, 14), "15M": (796, 13, 121, 14), "30M": (349, 11, 41, 11), "1H": (170, 12, 21, 12)}


@pytest.fixture(scope="module")
def gated_dev():
    from bots.tradegenome_sentinel.data import gate
    from bots.tradegenome_sentinel.data.loader import load_cache
    if not gate.CACHE_1M.exists():
        pytest.skip("the gated cache is not on this machine")
    raw = load_cache(gate.CACHE_1M, Timeframe.M1)
    return {t: b for t, b in raw.bars.items() if t < DEV_TO}


@pytest.fixture(scope="module")
def real(gated_dev):
    series = z.build_series(gated_dev, DEV_TO)
    return series, {tf.label: z.detect(series[tf]) for tf in z.ZONE_TFS}


def dev(t: datetime) -> bool:
    return DEV_FROM <= t < DEV_TO


def test_zt21_development_counts_equal_the_doc_28_measurement(real):
    _, det = real
    for tf, (fvgs, rejected, obs, kmax) in MEASURED.items():
        zs = [q for q in det[tf].zones if dev(q.confirmed_at)]
        cs = Counter(c.kind for c in det[tf].counts if dev(c.at))
        kept = [q for q in zs if q.kind == "fvg"]
        ob = [q for q in zs if q.kind == "ob"]
        assert (len(kept) + cs[z.REJECTED_DISCONTINUITY], cs[z.REJECTED_DISCONTINUITY], len(ob)) == (fvgs, rejected, obs), tf
        assert max(int(attrs(q)["k"]) for q in ob) == kmax and cs[z.EXPIRED_BEFORE_AVAILABLE] == 0, tf


def test_zt21_1h_equals_the_frozen_lq05_snapshot_minus_z2(real):
    _, det = real
    snap = json.loads((REPO / "storage" / "bot-sentinel" / "observer" / "0c6c9a4616ea" /
                       "snapshot_lq-0.5_regime-0.2_dcd2bbfc5e78.json").read_text(encoding="utf-8"))
    t = lambda s: datetime.fromisoformat(s)  # noqa: E731
    lq = [f for f in snap["facts"] if f["tf"] == "1H" and f["kind"] in ("fvg", "ob") and dev(t(f["confirmed_at"]))]
    expect = {(f["kind"], f["side"], t(f["formed_at"]), t(f["confirmed_at"]), D(f["attributes"]["top"]),
               D(f["attributes"]["bottom"])) for f in lq if not f["attributes"].get("spans_closure")}
    got = {(q.kind, q.side, q.formed_at, q.confirmed_at, q.top, q.bottom) for q in det["1H"].zones if dev(q.confirmed_at)}
    assert got == expect
    assert len([f for f in lq if f["attributes"].get("spans_closure")]) == MEASURED["1H"][1]


def test_zt21_5m_equals_the_lq05_as_of_detector_minus_the_spanning_triples(real):
    series, det = real
    lq = {(f.side, f.formed_at, f.confirmed_at, D(f.attributes["top"]), D(f.attributes["bottom"]))
          for f, _ in zones._fvgs(series[M5]) if not f.attributes["spans_closure"]}
    assert {(q.side, q.formed_at, q.confirmed_at, q.top, q.bottom) for q in det["5M"].zones if q.kind == "fvg"} == lq


def test_zt7_zt23_real_duplicates_resolve_to_an_earlier_ob_and_keys_never_collide(real):
    _, det = real
    keys = Counter(q.key for d in det.values() for q in d.zones)
    assert max(keys.values()) == 1
    dups = [c for d in det.values() for c in d.counts if c.kind == z.DUPLICATE_BREAK]
    assert dups  # 1 on 5M before the development period (2026-10-18)
    by_key = {q.key: q for d in det.values() for q in d.zones}
    assert all(by_key[c.key].kind == "ob" and by_key[c.key].confirmed_at < c.at for c in dups)


# =========================================================================================================================
# Slice 2 · lifecycle over final data (available_at = each minute's close): ZT-8 … ZT-13, ZT-18, §8.2 deadlines
# =========================================================================================================================

M1 = Timeframe.M1
DAY = utc(2026, 4, 14, 10, 0)  # Tuesday 06:00 New York: open market until 21:00 UTC


def m1_bars(start: datetime, rows) -> dict[datetime, Bar]:
    """Consecutive 1M bars from `start`; a row of None leaves that minute missing."""
    out = {}
    for i, r in enumerate(rows):
        t = start + i * z.MINUTE
        if r is not None:
            out[t] = Bar(M1, t, *(D(str(x)) for x in r), D(1))
    return out


def run(zone: z.Zone, data: dict, T: datetime, start: datetime | None = None) -> z.Lifecycle:
    from bots.tradegenome_sentinel.data.aggregate import aggregate
    from bots.tradegenome_sentinel.data.session_series import build
    start = start or min(data)
    tf = z.TF_OF[zone.tf]
    with definition.active(z.CALENDAR):
        own = build(tf, data, {tf: aggregate(data, tf)}, T, start=start)
        m1 = build(M1, data, None, T, start=start)
    return z.lifecycle(zone, own, m1, T)


def zone(side="bull", tf="5M", top="101", bottom="100", confirmed=DAY, formed=None) -> z.Zone:
    formed = formed or confirmed - 2 * z.TF_OF[tf].delta
    return z.Zone(z.zone_key("fvg", tf, side, formed), "fvg", tf, side, D(top), D(bottom), formed, confirmed)


ABOVE, BELOW = (103, 103.2, 102.8, 103), (98, 98.2, 97.8, 98)


def kinds(lc: z.Lifecycle) -> list[tuple[str, datetime]]:
    return [(e.kind, e.at) for e in lc.events]


# ---- ZT-9 · geometry ------------------------------------------------------------------------------------------------------

@pytest.mark.parametrize("side, rest, touch, mid, far, short", [
    ("bull", ABOVE, (103, 103, 101, 102), (102, 102, 100.5, 101), (101, 101, 100, 100.8), (101, 101, 100.01, 100.8)),
    ("bear", BELOW, (98, 100, 98, 99), (99, 100.5, 99, 99.5), (99.5, 101, 99, 100.2), (99.5, 100.99, 99, 100.2)),
], ids=["bull", "bear"])
def test_zt9_near_edge_wick_touch_midpoint_partial_far_edge_full_and_one_tick_short(side, rest, touch, mid, far, short):
    z0 = zone(side)
    t = lambda i: DAY + (i + 1) * z.MINUTE  # noqa: E731  close of minute i
    lc = run(z0, m1_bars(DAY, [rest, touch, rest, mid, rest, far, rest, rest, rest, rest]), DAY + 10 * z.MINUTE)
    assert kinds(lc) == [(z.Z_TOUCH, t(1)), (z.Z_PARTIAL, t(3)), (z.Z_FULL, t(5))]
    lc = run(z0, m1_bars(DAY, [rest, touch, rest, mid, rest, short, rest, rest, rest, rest]), DAY + 10 * z.MINUTE)
    assert kinds(lc) == [(z.Z_TOUCH, t(1)), (z.Z_PARTIAL, t(3))]  # one tick short of the far edge: no z_mit_full
    lc = run(z0, m1_bars(DAY, [rest, (103, 103, 101.01, 102)] + [rest] * 8), DAY + 10 * z.MINUTE)
    assert kinds(lc) == []  # one tick above the zone: no touch


def test_zt9_progress_needs_a_touch_first_and_the_touch_bar_may_carry_every_level():
    lc = run(zone(), m1_bars(DAY, [ABOVE, (103, 103, 99.9, 100.2)] + [ABOVE] * 8), DAY + 10 * z.MINUTE)
    x = DAY + 2 * z.MINUTE
    assert kinds(lc) == [(z.Z_TOUCH, x), (z.Z_PARTIAL, x), (z.Z_FULL, x)]  # §6.4 rule 2 order on one bar


def test_zt9_minutes_before_confirmation_are_never_observations():
    data = m1_bars(DAY - 5 * z.MINUTE, [(101, 101, 99, 100.5)] * 5 + [ABOVE] * 10)
    assert kinds(run(zone(), data, DAY + 10 * z.MINUTE)) == []


# ---- ZT-10 / ZT-11 · invalidation on the own timeframe only (Z-7) ----------------------------------------------------------

def test_zt10_a_fully_mitigated_zone_is_later_invalidated_and_keeps_both_events():
    rows = [ABOVE] * 5 + [(101, 101, 99.5, 100.4)] + [(100.4, 100.6, 100.2, 100.4)] * 4 + [(100.4, 100.5, 99, 99.5)] * 5
    lc = run(zone(), m1_bars(DAY, rows), DAY + 15 * z.MINUTE)
    full_at, inv_at = DAY + 6 * z.MINUTE, DAY + 15 * z.MINUTE
    assert kinds(lc) == [(z.Z_TOUCH, full_at), (z.Z_PARTIAL, full_at), (z.Z_FULL, full_at), (z.Z_INVALID, inv_at)]
    assert z.state_at(zone(), lc.events, inv_at - z.MINUTE) == z.FULLY_MITIGATED
    assert z.state_at(zone(), lc.events, inv_at) == z.INVALIDATED


def test_zt11_a_1m_close_beyond_the_far_edge_does_not_invalidate_and_an_own_close_does():
    inside = [(101, 101, 99, 99.2), (99.2, 100.6, 99.1, 100.5), ABOVE, ABOVE, (103, 103, 100.4, 100.5)]  # 5M closes 100.5
    beyond = [ABOVE, ABOVE, ABOVE, (103, 103, 99, 99.4), (99.4, 99.6, 99.2, 99.5)]  # 5M closes 99.5 < bottom
    lc = run(zone(), m1_bars(DAY, inside + beyond), DAY + 10 * z.MINUTE)
    assert [k for k, _ in kinds(lc)] == [z.Z_TOUCH, z.Z_PARTIAL, z.Z_FULL, z.Z_INVALID]
    assert lc.events[-1].at == DAY + 10 * z.MINUTE


def test_zt11_the_confirming_bar_never_invalidates_its_zone():
    data = m1_bars(DAY - 5 * z.MINUTE, [(100, 100, 98, 99)] * 5 + [ABOVE] * 10)  # the 5M bar closing at DAY: 99 < bottom
    assert kinds(run(zone(), data, DAY + 10 * z.MINUTE)) == []


# ---- ZT-12 / ZT-13 · precedence and expiry -----------------------------------------------------------------------------------

def expiring(side="bull") -> tuple[z.Zone, datetime]:
    """A 5M zone whose expiry E falls inside the hand-built data (confirmed 30 minutes before E)."""
    probe = zone(side, formed=utc(2026, 4, 14, 1, 0))
    E = z.expiry_at(probe)
    return zone(side, formed=probe.formed_at, confirmed=E - 30 * z.MINUTE), E


def test_zt13_expiry_is_the_close_of_bar_120_and_touched_zones_expire_too():
    z0, E = expiring()
    start = z0.confirmed_at
    lc = run(z0, m1_bars(start, [ABOVE] * 40), start + 40 * z.MINUTE)
    assert kinds(lc) == [(z.Z_EXPIRED, E)] and dict(lc.events[0].attributes)["touched"] == "False"
    lc = run(z0, m1_bars(start, [ABOVE, (103, 103, 100.9, 102)] + [ABOVE] * 38), start + 40 * z.MINUTE)
    assert kinds(lc) == [(z.Z_TOUCH, start + 2 * z.MINUTE), (z.Z_EXPIRED, E)]
    assert dict(lc.events[-1].attributes)["touched"] == "True"
    assert kinds(run(z0, m1_bars(start, [ABOVE] * 40), E - z.MINUTE, start)) == []  # E not reached by T


def test_zt12_invalidation_and_expiry_at_the_same_instant_record_only_z_invalid():
    z0, E = expiring()
    start = z0.confirmed_at
    rows = [ABOVE] * 25 + [(103, 103, 99, 99.5)] * 15  # the 5M bar closing at E closes below the bottom
    lc = run(z0, m1_bars(start, rows), start + 40 * z.MINUTE)
    assert [k for k, _ in kinds(lc)] == [z.Z_TOUCH, z.Z_PARTIAL, z.Z_FULL, z.Z_INVALID]
    assert lc.events[-1].at == E


def test_zt12_touch_and_invalidation_in_one_own_bar_are_both_recorded_at_their_own_instants():
    rows = [ABOVE, (103, 103, 100.8, 101.5), (101.5, 101.6, 99.5, 99.6), (99.6, 99.8, 99.4, 99.5), (99.5, 99.7, 99.3, 99.4)]
    lc = run(zone(), m1_bars(DAY, rows + [ABOVE] * 5), DAY + 10 * z.MINUTE)
    assert kinds(lc) == [(z.Z_TOUCH, DAY + 2 * z.MINUTE), (z.Z_PARTIAL, DAY + 3 * z.MINUTE),
                         (z.Z_FULL, DAY + 3 * z.MINUTE), (z.Z_INVALID, DAY + 5 * z.MINUTE)]


def test_zt13_expiry_counts_session_entries_only_including_the_lq05_closed_day():
    anchor = utc(2026, 4, 2, 12, 0)  # Thursday; Good Friday 2026-04-03 is closed under lq-0.5 (A-8)
    E = z.expiry_at(zone(tf="1H", formed=anchor, confirmed=anchor + 3 * Timeframe.H1.delta))

    def count(version):
        with definition.active(version):
            o, n = anchor, 0
            while True:
                n += closed(o) is None
                if n == 120:
                    return o + Timeframe.H1.delta
                o += Timeframe.H1.delta
    assert E == count(definition.LQ05) and E != count(definition.LQ02)
    assert E - anchor > timedelta(hours=120)  # the weekend, the daily breaks and Good Friday are not counted


def test_zt13_expiry_equals_the_series_calendar_and_follows_every_fvg_confirmation(synthetic):
    _, _, _, series = synthetic
    for tf in z.ZONE_TFS:
        s = series[tf]
        for q in z.detect(s).zones:
            i = s.index_of(q.formed_at)
            E = z.expiry_at(q)
            if i + 119 < len(s.entries):
                assert E == s.entries[i + 119].closes_at
            if q.kind == "fvg":
                assert E > q.confirmed_at


# ---- §8.2 deadlines on final data (A-9) ------------------------------------------------------------------------------------

def test_deadline_counts_60_open_minutes_and_skips_the_weekend():
    assert z.deadline(DAY) == DAY + 60 * z.MINUTE
    friday = utc(2026, 4, 10, 20, 30)  # 16:30 New York: 30 open minutes before the weekend
    assert z.deadline(friday) == utc(2026, 4, 12, 22, 30)  # the other 30 after the Sunday 18:00 New York reopen
    assert z.deadline(utc(2026, 4, 14, 20, 59)) == utc(2026, 4, 14, 22, 59)  # across the daily break


def test_a_missing_minute_pauses_evaluation_until_its_deadline_then_ends_the_zone_unknown():
    rows = [ABOVE, (103, 103, 100.8, 102), ABOVE, None] + [(102, 102, 99, 99.5)] * 70  # m* = minute 3
    data, gap = m1_bars(DAY, rows), DAY + 3 * z.MINUTE
    D_ = z.deadline(gap)
    before = run(zone(), data, D_ - z.MINUTE, DAY)
    assert kinds(before) == [(z.Z_TOUCH, DAY + 2 * z.MINUTE)] and before.observation_pending
    after = run(zone(), data, D_, DAY)
    assert kinds(after) == [(z.Z_TOUCH, DAY + 2 * z.MINUTE), (z.Z_GAP, D_)] and not after.observation_pending
    assert z.state_at(zone(), after.events, D_) == z.UNKNOWN  # nothing in [m*.open, D(m*)] is emitted


def test_an_expiry_before_the_missing_minute_is_emitted_and_the_gap_does_not_matter():
    z0, E = expiring()
    start = z0.confirmed_at
    rows = [ABOVE] * 30 + [None] + [ABOVE] * 70  # the minute opening at E is missing
    lc = run(z0, m1_bars(start, rows), start + 100 * z.MINUTE, start)
    assert kinds(lc) == [(z.Z_EXPIRED, E)]


def test_m1_must_cover_the_processing_instant():
    from bots.tradegenome_sentinel.data.aggregate import aggregate
    from bots.tradegenome_sentinel.data.session_series import build
    data, end = m1_bars(DAY, [ABOVE] * 10), DAY + 10 * z.MINUTE
    with definition.active(z.CALENDAR):
        m1 = build(M1, data, None, end, start=DAY)
        own = build(M5, data, {M5: aggregate(data, M5)}, end, start=DAY)
    with pytest.raises(ValueError):
        z.lifecycle(zone(), own, m1, DAY + 20 * z.MINUTE)


# ---- ZT-8 · no look-ahead ------------------------------------------------------------------------------------------------------

def test_zt8_a_zone_is_invisible_one_minute_before_confirmation_and_visible_at_it():
    z0 = zone()
    assert z.state_at(z0, (), z0.confirmed_at - z.MINUTE) == z.PENDING
    assert z.state_at(z0, (), z0.confirmed_at) == z.ACTIVE


def _lifecycles_at(data, start, T):
    from bots.tradegenome_sentinel.data.session_series import build
    series = z.build_series(data, T, start)
    with definition.active(z.CALENDAR):
        m1 = build(M1, data, None, T, start=start)
    return {tf.label: z.lifecycles(z.detect(series[tf]), series[tf], m1, T) for tf in (Timeframe.M15, Timeframe.H1)}


@pytest.fixture(scope="module")
def full_lifecycles(synthetic):
    data, start, end, _ = synthetic
    return _lifecycles_at(data, start, end)


@pytest.mark.parametrize("cut", CUTS[2:], ids=[c.strftime("%m%d_%H%M") for c in CUTS[2:]])
def test_zt8_lifecycles_at_any_instant_equal_the_full_lifecycles_up_to_it(synthetic, full_lifecycles, cut):
    data, start, _, _ = synthetic
    short = _lifecycles_at({t: b for t, b in data.items() if t < cut}, start, cut)
    for tf, full in full_lifecycles.items():
        assert short[tf] and set(short[tf]) <= set(full)  # the zone sets themselves: the Slice 1 prefix test
        assert {k: lc.events for k, lc in short[tf].items()} ==                {k: tuple(e for e in full[k].events if e.at <= cut) for k in short[tf]}, tf
        assert not any(lc.observation_pending for lc in short[tf].values())
    assert any(e.at > cut for lc in full_lifecycles["15M"].values() for e in lc.events)


def test_zt8_future_candles_cannot_change_events_before_them(synthetic, full_lifecycles):
    data, start, end, _ = synthetic
    cut = utc(2026, 4, 9, 13, 17)
    changed, k = {}, 0
    for t, b in sorted(data.items()):
        if t < cut:
            changed[t] = b
            continue
        k += 1
        o = b.open - D(k) * D("0.7")
        changed[t] = Bar(M1, t, o, o + D("0.4"), o - D("1.3"), o - D("0.9"), b.volume)
    other = _lifecycles_at(changed, start, end)
    for tf, full in full_lifecycles.items():
        for key, lc in full.items():
            if key in other[tf]:
                assert tuple(e for e in other[tf][key].events if e.at <= cut) == \
                       tuple(e for e in lc.events if e.at <= cut)
    assert other != full_lifecycles  # the substituted future does change later events


# ---- ZT-18 · overlap ------------------------------------------------------------------------------------------------------------

def test_zt18_overlapping_zones_keep_both_keys_and_overlap_only_while_both_are_live():
    fvg = zone("bull", top="101", bottom="100")
    ob = z.Zone(z.zone_key("ob", "5M", "bull", DAY - 20 * z.MINUTE), "ob", "5M", "bull", D("102"), D("100.5"),
                DAY - 20 * z.MINUTE, DAY + 5 * z.MINUTE)
    assert fvg.key != ob.key
    assert z.overlaps(fvg, (), ob, (), DAY + 4 * z.MINUTE) is None  # the OB is not yet visible
    o = z.overlaps(fvg, (), ob, (), DAY + 5 * z.MINUTE)
    assert (o.bottom, o.top, o.share_a, o.share_b) == (D("100.5"), D("101"), D("0.5"), D("0.5") / D("1.5"))
    ended = (z.ZoneEvent(z.Z_INVALID, DAY + 30 * z.MINUTE),)
    assert z.overlaps(fvg, ended, ob, (), DAY + 29 * z.MINUTE) is not None
    assert z.overlaps(fvg, ended, ob, (), DAY + 30 * z.MINUTE) is None
    touching = zone("bull", top="100", bottom="99")
    assert z.overlaps(fvg, (), touching, (), DAY + 10 * z.MINUTE) is None  # a shared edge has no height


# ---- real data: lifecycle consistency on the development period ---------------------------------------------------------------

def test_development_lifecycles_are_ordered_with_one_terminal_and_never_pass_expiry(gated_dev, real):
    from bots.tradegenome_sentinel.data.session_series import build
    series, det = real
    with definition.active(z.CALENDAR):
        m1 = build(M1, gated_dev, None, DEV_TO)
    assert m1.invalid() == []  # the gated development data has no missing minute (2026-10-18)
    summary = {}
    for tf in (Timeframe.H1, Timeframe.M15):
        s = series[tf]
        L = z.lifecycles(det[tf.label], s, m1, DEV_TO)
        by_key = {q.key: q for q in det[tf.label].zones}
        for key, lc in L.items():
            q, ev = by_key[key], lc.events
            assert list(ev) == sorted(ev, key=lambda e: (e.at, z.EVENT_ORDER.index(e.kind)))
            assert len({e.kind for e in ev}) == len(ev)
            assert sum(e.kind in z.TERMINAL for e in ev) <= 1 and all(e.kind not in z.TERMINAL for e in ev[:-1])
            assert all(q.confirmed_at < e.at <= z.expiry_at(q) for e in ev)
            assert all(s.index_of(e.at - s.tf.delta) is not None for e in ev if e.kind == z.Z_INVALID)
        summary[tf.label] = Counter(e.kind for lc in L.values() for e in lc.events)
    assert summary["1H"] == {z.Z_TOUCH: 187, z.Z_PARTIAL: 180, z.Z_FULL: 171, z.Z_INVALID: 162, z.Z_EXPIRED: 50}


# =========================================================================================================================
# Slice 4 · consumer view over a point-in-time context (ZT-21, consumer part). `context/` is frozen core (P3 freeze,
# test_sentinel_modules_p4) and the MarketContext API is pinned (test_sentinel_instrument_context): both stay unchanged.
# =========================================================================================================================

from bots.tradegenome_sentinel.context.market_context import PROVIDERS, MarketContext, MarketHistory  # noqa: E402
from bots.tradegenome_sentinel.context.snapshot import Snapshot  # noqa: E402

CTX_TIMES = (utc(2026, 4, 2, 13, 17), utc(2026, 4, 9, 21, 30), utc(2026, 4, 15, 10, 44))


def ctx_history(synthetic) -> MarketHistory:
    from bots.tradegenome_sentinel import observer_mtf
    from bots.tradegenome_sentinel.instrument import coindcx_xau as cx
    data, start, end, _ = synthetic
    series = cx.CoinDcxCalendar().build_series(data, end, start=start)
    with definition.active(z.CALENDAR):
        series["30M"] = observer_mtf.series_m30(data, end, start)
    snap = Snapshot("synthetic", definition.LQ05, "regime-0.2", "synthetic", "0" * 64, (), {})
    return MarketHistory(series, data, snap, PROVIDERS)


def test_zt21_the_context_core_is_unchanged():
    assert PROVIDERS == frozenset({"atr", "ema5", "structure", "fvg", "ob"})
    assert not hasattr(MarketContext, "zones01")


@pytest.mark.parametrize("t", CTX_TIMES, ids=[c.strftime("%m%d_%H%M") for c in CTX_TIMES])
def test_zt21_zones_at_a_context_equal_detection_and_lifecycle_on_data_truncated_at_t(synthetic, t):
    data, start, _, series = synthetic
    ctx = ctx_history(synthetic).at(t)
    independent = _lifecycles_at({k: v for k, v in data.items() if k < t}, start, t)
    for tf in z.ZONE_TFS:
        got = z.zones_at(ctx, tf.label)
        assert [v.zone for v in got] == z.detect(series[tf]).upto(t).zones, tf
        assert all(v.layer == "zone-0.1" and all(e.at <= t for e in v.events) for v in got)
        if tf.label in independent:
            assert {v.zone.key: v.events for v in got} == {k: lc.events for k, lc in independent[tf.label].items()}
            assert all(v.state == z.state_at(v.zone, v.events, t) for v in got)
    assert any(v.state != z.ACTIVE for v in z.zones_at(ctx, "15M"))


@pytest.mark.parametrize("t", CTX_TIMES, ids=[c.strftime("%m%d_%H%M") for c in CTX_TIMES])
def test_zt21_5m_formations_equal_ctx_fvgs_minus_the_spanning_triples(synthetic, t):
    ctx = ctx_history(synthetic).at(t)
    lq = {(f.side, f.formed_at, f.confirmed_at, D(f.attributes["top"]), D(f.attributes["bottom"]))
          for f in ctx.fvgs("5M") if not f.attributes["spans_closure"]}
    got = {(v.zone.side, v.zone.formed_at, v.zone.confirmed_at, v.zone.top, v.zone.bottom)
           for v in z.zones_at(ctx, "5M") if v.zone.kind == "fvg"}
    assert got == lq
    if t == CTX_TIMES[-1]:  # by then the fixture has spanning triples, so the difference is real
        assert len(lq) < len(ctx.fvgs("5M"))


def test_zt21_existing_providers_are_unchanged_by_zone_reads(synthetic):
    plain, read = ctx_history(synthetic), ctx_history(synthetic)
    for t in CTX_TIMES:
        r = read.at(t)
        for tf in ("5M", "15M", "1H"):
            z.zones_at(r, tf)  # read first, on the same history
        p = plain.at(t)
        for tf in ("5M", "15M", "1H"):
            assert r.fvgs(tf) == p.fvgs(tf) and r.order_blocks(tf) == p.order_blocks(tf), (t, tf)
            assert (r.atr(tf), r.ema5(tf), r.structure_state(tf)) == (p.atr(tf), p.ema5(tf), p.structure_state(tf))


# =========================================================================================================================
# Slice 5 · build artifact (ZT-19)
# =========================================================================================================================

def test_zt19_two_builds_are_byte_identical_and_the_artifact_is_write_once(synthetic, tmp_path):
    from bots.tradegenome_sentinel.research.zones01 import build as zb
    data, start, end, _ = synthetic
    ident = {"lq02_dataset_id": "synthetic"}
    one, two = zb.artifact(data, end, ident, start), zb.artifact(data, end, ident, start)
    assert zb.canonical(one) == zb.canonical(two)
    assert one["rows_sha256"] == hashlib.sha256(zb.canonical(one["rows"])).hexdigest()
    assert one["params_hash"] == z.params_hash() and set(one["rows"]) == {"5M", "15M", "30M", "1H"}
    assert all(one["counts"][tf]["zones"] > 0 for tf in one["rows"])
    path = zb.write(one, tmp_path)
    assert zb.write(two, tmp_path) == path and path.read_bytes() == zb.canonical(one)  # a rerun is a no-op
    other = dict(one, params_hash="0" * 16)
    path.write_bytes(zb.canonical(other))
    with pytest.raises(zb.WriteOnceConflict):
        zb.write(one, tmp_path)


# ---- `lifecycle` reads the precomputed closes (CTO decision after G5) ---------------------------------------------------

def _reference_lifecycle(z0: z.Zone, own: SessionSeries, m1: SessionSeries, T: datetime) -> z.Lifecycle:
    """The G5 `lifecycle` loop verbatim (Entry.closes_at per minute, break at the first close after T)."""
    z._check_horizon(m1, T)
    bull = z0.side == zones.BULL
    mid, E = z0.price, z.expiry_at(z0)
    delta = own.tf.delta
    out, seen = [], set()

    def emit(kind, at, **attributes):
        seen.add(kind)
        out.append(z.ZoneEvent(kind, at, z._attrs(attributes)))

    for e in m1.entries[m1.first_index_from(z0.confirmed_at):]:
        if e.closes_at > T:
            break
        if not e.valid:
            d = z.deadline(e.opened_at)
            if T < d:
                return z.Lifecycle(tuple(out), True)
            emit(z.Z_GAP, d, minute=e.opened_at.isoformat())
            return z.Lifecycle(tuple(out), False)
        b, x = e.bar, e.closes_at
        if z.Z_TOUCH not in seen and b.low <= z0.top and b.high >= z0.bottom:
            emit(z.Z_TOUCH, x)
        if z.Z_TOUCH in seen:
            if z.Z_PARTIAL not in seen and (b.low <= mid if bull else b.high >= mid):
                emit(z.Z_PARTIAL, x)
            if z.Z_FULL not in seen and (b.low <= z0.bottom if bull else b.high >= z0.top):
                emit(z.Z_FULL, x)
        i = own.index_of(x - delta)
        o = own.entries[i] if i is not None and x - delta >= z0.confirmed_at else None
        if o is not None:
            if not o.valid:
                raise ValueError(f"{z0.tf} bar {o.opened_at} is invalid although its minutes are present")
            if o.bar.close < z0.bottom if bull else o.bar.close > z0.top:
                emit(z.Z_INVALID, x)
                return z.Lifecycle(tuple(out), False)
        if x == E:
            emit(z.Z_EXPIRED, x, touched=z.Z_TOUCH in seen)
            return z.Lifecycle(tuple(out), False)
    return z.Lifecycle(tuple(out), False)


def _boundaries(z0: z.Zone, events, end: datetime) -> set[datetime]:
    """Every instant where `x <= T` flips: each event and E exactly, one second before and after, and the CUTS."""
    second = timedelta(seconds=1)
    marks = {z0.confirmed_at, z.expiry_at(z0), *(e.at for e in events), *CUTS}
    return {t + d for t in marks for d in (-second, timedelta(0), second) if z0.confirmed_at <= t + d <= end}


def test_lifecycle_on_precomputed_closes_equals_the_reference_at_every_boundary_instant(synthetic):
    from bots.tradegenome_sentinel.data.session_series import build
    data, start, end, series = synthetic
    with definition.active(z.CALENDAR):
        m1 = build(M1, data, None, end, start=start)
    calls = 0
    for tf in z.ZONE_TFS:
        own = series[tf]
        for z0 in z.detect(own).zones[::3]:
            full = _reference_lifecycle(z0, own, m1, end)
            assert z.lifecycle(z0, own, m1, end) == full
            for T in sorted(_boundaries(z0, full.events, end)):
                assert z.lifecycle(z0, own, m1, T) == _reference_lifecycle(z0, own, m1, T), (tf, z0.key, T)
                calls += 1
    assert calls > 1000


@pytest.mark.parametrize("dT", [-1, 0, 1], ids=["deadline_minus_1s", "deadline", "deadline_plus_1s"])
def test_lifecycle_on_precomputed_closes_equals_the_reference_around_a_gap_deadline(dT):
    from bots.tradegenome_sentinel.data.aggregate import aggregate
    from bots.tradegenome_sentinel.data.session_series import build
    rows = [ABOVE, (103, 103, 100.8, 102), ABOVE, None] + [(102, 102, 99, 99.5)] * 70
    data = m1_bars(DAY, rows)
    T = z.deadline(DAY + 3 * z.MINUTE) + timedelta(seconds=dT)
    with definition.active(z.CALENDAR):
        own = build(M5, data, {M5: aggregate(data, M5)}, T, start=DAY)
        m1 = build(M1, data, None, T, start=DAY)
    for T_ in (T, DAY, DAY + 2 * z.MINUTE, DAY + 3 * z.MINUTE):
        assert z.lifecycle(zone(), own, m1, T_) == _reference_lifecycle(zone(), own, m1, T_)
    assert z.lifecycle(zone(), own, m1, T).observation_pending is (dT < 0)
