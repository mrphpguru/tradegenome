"""sr-0.2 / bo-0.2: the 4H dealing range from the current structure references (12_… §19; lq-0.1 §1.3, lq-0.2 §1.3).

The authority is state/structure.py. `reference_walk` below repeats its walk and records the references after every
close; its events are asserted equal to structure()'s, so it is the frozen walk itself, not a second definition.
`common.structure_references` (what the modules use) must equal it:
- on a synthetic 4H series with up / down breaks, consumed references, same-close replacements and resets;
- at every 4H close of the gated data and at every dealing-range observation of the historical P4 run.
`ambiguous` cannot occur with k = 2 swings (the later-confirmed reference's own confirming close is beyond the other,
which consumes it), so its clearing rule is tested on a hand-written event list.
Then: sr-0.2 and bo-0.2 change nothing but this evidence (real-data window against sr-0.1 / bo-0.1), keep causality,
and the viewer reads the 0.1 and 0.2 runs side by side.
"""
from __future__ import annotations

import bisect
import hashlib
import json
from dataclasses import dataclass
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path
from types import SimpleNamespace

import pytest

from bots.tradegenome_sentinel.context.market_context import PROVIDERS
from bots.tradegenome_sentinel.data import gate
from bots.tradegenome_sentinel.data.bars import UTC, Bar, Timeframe
from bots.tradegenome_sentinel.data.session_series import Entry, SessionSeries
from bots.tradegenome_sentinel.engine.ledger import Ledger
from bots.tradegenome_sentinel.instrument import coindcx_xau as cx
from bots.tradegenome_sentinel.modules import common as cm
from bots.tradegenome_sentinel.modules.breakout_retest import module as bo_mod
from bots.tradegenome_sentinel.modules.sweep_reclaim import module as sr_mod
from bots.tradegenome_sentinel.research import replay as rp
from bots.tradegenome_sentinel.research.replay_context import ReplayHistory
from bots.tradegenome_sentinel.state.structure import (ALL, AMBIGUOUS, DOWN, DOWN_BREAK, RESET, UP, UP_BREAK, Event,
                                                       structure)
from bots.tradegenome_sentinel.state.swings import HIGH, swings
from bots.tradegenome_sentinel.tests import p4_fixtures as fx
from bots.tradegenome_sentinel.viewer import candidates as cv

REAL = gate.CACHE_1M.exists() and rp.SNAPSHOT.exists()
OLD_RUN = rp.OUT / "p4_7450d0eebdb9"
# The frozen ledger is gitignored (43 MB); its against.dealing_range instants are kept in this fixture, bound to the
# ledger sha256 recorded in the tracked summary.json, so a Git-only checkout runs the same assertion.
LEDGER_INSTANTS = Path(__file__).resolve().parent / "data" / "dealing_range_02_ledger_instants.json"
D = Decimal


def ledger_instants() -> set[datetime]:
    """The frozen run's observation instants: from the fixture, which must name the ledger the tracked summary names;
    when the ledger itself is present, its bytes must have that sha256 and its instants must equal the fixture."""
    fixture = json.loads(LEDGER_INSTANTS.read_text(encoding="utf-8"))
    summary = json.loads((OLD_RUN / "summary.json").read_text(encoding="utf-8"))
    assert fixture["ledger_sha256"] == summary["ledger_sha256"]
    got = {datetime.fromisoformat(t) for t in fixture["instants"]}
    assert len(got) == fixture["count"]
    if (OLD_RUN / "ledger.jsonl").exists():
        raw = (OLD_RUN / "ledger.jsonl").read_bytes()
        assert hashlib.sha256(raw).hexdigest() == fixture["ledger_sha256"]
        found = set()
        for line in raw.decode("utf-8").splitlines():
            r = json.loads(line)
            if r["type"] in ("candidate", "transition", "stay") and \
                    any(e["code"] == "against.dealing_range" for e in r["evidence"]):
                found.add(datetime.fromisoformat(r["t"]))
        assert found == got
    return got
H4 = timedelta(hours=4)
M = timedelta(minutes=1)


# ---- the authority: the frozen structure walk, recording its references ----------------------------------------------

def reference_walk(s: SessionSeries) -> list[tuple]:
    """(close, (high price, pivot) | None, (low price, pivot) | None) after every entry: state/structure.structure's
    loop with the references recorded. Asserted to produce structure()'s events exactly."""
    pending = sorted(swings(s), key=lambda w: w.confirmed_at)
    states, high, low, high_at, low_at, run_start, j = ALL, None, None, None, None, None, 0
    events, out = [], []
    for e in s.entries:
        if not e.valid:
            states, high, low, run_start, high_at, low_at = ALL, None, None, None, None, None
            events.append(Event(e.closes_at, RESET, states))
            while j < len(pending) and pending[j].confirmed_at <= e.closes_at:
                j += 1
            out.append((e.closes_at, None, None))
            continue
        if run_start is None:
            run_start = e.opened_at
        up = high is not None and e.bar.close > high
        down = low is not None and e.bar.close < low
        if up and down:
            states, high, low, high_at, low_at = ALL, None, None, None, None
            events.append(Event(e.closes_at, AMBIGUOUS, states))
        elif up:
            states, ref, high, high_at = frozenset(UP_BREAK[x] for x in states), high_at, None, None
            events.append(Event(e.closes_at, UP, states, ref))
        elif down:
            states, ref, low, low_at = frozenset(DOWN_BREAK[x] for x in states), low_at, None, None
            events.append(Event(e.closes_at, DOWN, states, ref))
        while j < len(pending) and pending[j].confirmed_at <= e.closes_at:
            w = pending[j]
            if w.opened_at >= run_start:
                if w.kind == HIGH:
                    high, high_at = w.price, w.opened_at
                else:
                    low, low_at = w.price, w.opened_at
            j += 1
        out.append((e.closes_at, None if high is None else (high, high_at), None if low is None else (low, low_at)))
    assert [(e.at, e.kind, e.states, e.ref) for e in events] == \
        [(e.at, e.kind, e.states, e.ref) for e in structure(s).events], "the walk no longer mirrors structure()"
    return out


def truth_at(walk, t):
    i = bisect.bisect_right([w[0] for w in walk], t) - 1
    return (None, None) if i < 0 else walk[i][1:]


def as_pair(refs):
    hi, lo = refs
    return (None if hi is None else (hi.price, hi.formed_at), None if lo is None else (lo.price, lo.formed_at))


# ---- a context over hand-made swing facts and structure events ---------------------------------------------------------

@dataclass
class FakeCtx:
    t: datetime
    events: list
    levels: list

    def structure_events(self, tf):
        return [e for e in self.events if e.at <= self.t]

    def facts(self, kinds=None):
        return [f for f in self.levels if f.confirmed_at <= self.t and (kinds is None or f.kind in kinds)]


def lvl(side, price, pivot, confirmed, tf="4H"):
    return SimpleNamespace(id=f"{side[0]}{price}", kind="liq.level", tf=tf, side=side, price=D(price),
                           formed_at=pivot, confirmed_at=confirmed)


def ev(at, kind):
    return Event(at, kind, ALL)


T0 = datetime(2026, 3, 2, tzinfo=UTC)


def at(h):
    return T0 + timedelta(hours=h)


H1, L1 = lvl("buy_side", "110", at(0), at(8)), lvl("sell_side", "90", at(4), at(12))


def refs(ctx):
    hi, lo = cm.structure_references(ctx)
    return (hi and hi.id, lo and lo.id), cm.reference_range(ctx)


def test_a_broken_reference_with_no_replacement_gives_no_range():
    up = [ev(at(16), "up")]
    assert refs(FakeCtx(at(15), up, [H1, L1]))[0] == ("b110", "s90")
    (hi, lo), rng = refs(FakeCtx(at(16), up, [H1, L1]))
    assert (hi, lo, rng) == (None, "s90", None)  # consumed at the 16:00 close; the range is undefined, never stale
    (hi, lo), rng = refs(FakeCtx(at(16), [ev(at(16), "down")], [H1, L1]))
    assert (hi, lo, rng) == ("b110", None, None)


def test_a_replacement_counts_from_its_confirmation_never_earlier():
    h2 = lvl("buy_side", "120", at(16), at(24))
    up = [ev(at(20), "up")]
    assert refs(FakeCtx(at(24) - M, up, [H1, L1, h2]))[0] == (None, "s90")
    (hi, lo), rng = refs(FakeCtx(at(24), up, [H1, L1, h2]))
    assert (hi, lo) == ("b120", "s90") and rng[0].price == D("120")


def test_a_swing_confirmed_at_the_breaking_close_becomes_the_new_reference():
    h2 = lvl("buy_side", "115", at(8), at(16))
    assert refs(FakeCtx(at(16), [ev(at(16), "up")], [H1, L1, h2]))[0] == ("b115", "s90")


def test_ambiguous_and_reset_clear_both_and_a_reset_excludes_pivots_before_it():
    assert refs(FakeCtx(at(16), [ev(at(16), "ambiguous")], [H1, L1]))[0] == (None, None)
    assert refs(FakeCtx(at(16), [ev(at(16), "reset")], [H1, L1]))[0] == (None, None)
    straddling = lvl("buy_side", "130", at(14), at(24))  # pivot before the reset, confirmed after it
    after = lvl("sell_side", "80", at(20), at(28))
    (hi, lo), _ = refs(FakeCtx(at(30), [ev(at(16), "reset")], [H1, L1, straddling, after]))
    assert (hi, lo) == (None, "s80")


def test_an_older_swing_never_returns_once_a_newer_one_is_consumed():
    h0 = lvl("buy_side", "140", at(-8), at(0))  # older, still unbroken in price, but no longer the reference
    assert refs(FakeCtx(at(12), [], [h0, H1, L1]))[0] == ("b110", "s90")
    assert refs(FakeCtx(at(16), [ev(at(16), "up")], [h0, H1, L1]))[0] == (None, "s90")


def test_the_historical_0_1_range_is_unchanged_and_stale_by_design():
    hi, lo = cm.dealing_range(FakeCtx(at(16), [ev(at(16), "up")], [H1, L1]))
    assert (hi.id, lo.id) == ("b110", "s90")  # sr-0.1 / bo-0.1 records stay reproducible


# ---- the same rule against the frozen walk on a synthetic 4H series (breaks, replacements, resets) ----------------------

def synthetic_4h(n=420, invalid=(150, 151, 300)) -> SessionSeries:
    def price(i):  # a deterministic zig-zag (period 8) on a drifting base: many breaks both ways
        k = i % 8
        return D(1000) + D((k if k <= 4 else 8 - k) * 5) + D(15) * (i // 24) * (1 if (i // 48) % 2 == 0 else -1)
    out = []
    for i in range(n):
        o, c = price(i), price(i + 1) + D((i * 7) % 3)
        out.append(Entry(Timeframe.H4, T0 + H4 * i, None if i in invalid else
                         Bar(Timeframe.H4, T0 + H4 * i, o, max(o, c) + 1, min(o, c) - 1, c, D(1))))
    return SessionSeries(Timeframe.H4, out)


def test_the_helper_equals_the_frozen_walk_at_every_close_of_a_synthetic_series():
    s = synthetic_4h()
    walk = reference_walk(s)
    events = structure(s).events
    levels = [lvl("buy_side" if w.kind == HIGH else "sell_side", str(w.price), w.opened_at, w.confirmed_at)
              for w in swings(s)]
    missing = [w for w in walk if w[1] is None or w[2] is None]
    assert {UP, DOWN, RESET} <= {e.kind for e in events} and missing  # breaks, resets and unreplaced references occur
    for close, hi, lo in walk:
        for t in (close - M, close):
            got = as_pair(cm.structure_references(FakeCtx(t, list(events), levels)))
            assert got == truth_at(walk, t), t


def test_a_same_close_replacement_on_a_hand_built_series_matches_the_frozen_walk():
    ohlc = [(95, 96, 94, 95), (96, 97, 95, 96), (97, 100, 96, 97), (97, 98, 96, 97), (97, 98, 96, 97),
            (97, 99, 96, 98), (98, 110, 97, 99), (99, 105, 98, 100), (100, 106, 99, 104), (104, 105, 103, 104),
            (104, 105, 103, 104)]
    s = SessionSeries(Timeframe.H4, [Entry(Timeframe.H4, T0 + H4 * i, Bar(Timeframe.H4, T0 + H4 * i, *map(D, b), D(1)))
                                     for i, b in enumerate(ohlc)])
    walk = reference_walk(s)
    events = structure(s).events
    levels = [lvl("buy_side" if w.kind == HIGH else "sell_side", str(w.price), w.opened_at, w.confirmed_at)
              for w in swings(s)]
    brk = T0 + H4 * 9  # bar 8 closes above the 100 high and confirms the 110 swing (pivot bar 6) at the same close
    assert [(e.at, e.kind) for e in events if e.kind == UP] == [(brk, UP)]
    assert truth_at(walk, brk)[0] == (D(110), T0 + H4 * 6) and truth_at(walk, brk - M)[0] == (D(100), T0 + H4 * 2)
    for close, _, _ in walk:
        for t in (close - M, close):
            assert as_pair(cm.structure_references(FakeCtx(t, list(events), levels))) == truth_at(walk, t), t


# ---- real data: parity at every 4H close and every historical observation; 0.2 vs 0.1 on a window -----------------------

@pytest.fixture(scope="module")
def real():
    if not REAL:
        pytest.skip("gated cache or lq-0.5 snapshot not present")
    market = cx.CoinDcxXau()
    hist = rp.history(market)
    return {"market": market, "hist": hist, "walk": reference_walk(hist._series["4H"])}


def test_parity_with_the_frozen_walk_at_every_gated_4h_close_and_every_historical_observation(real):
    hist, walk = real["hist"], real["walk"]
    instants = {w[0] for w in walk} | ledger_instants()
    assert len(instants) > 2500
    for t in sorted(instants):
        assert as_pair(cm.structure_references(hist.at(t))) == truth_at(walk, t), t


def _run(hist, market, mods, frm, to):
    ledger = Ledger(None)
    e = rp.engine(market, hist, ledger, mods)
    for t in rp.instants(hist, market.calendar, frm, to):
        e.evaluate(hist.at(t))
    return e, ledger


WINDOW = (datetime(2026, 2, 23, 0, 0, tzinfo=UTC), datetime(2026, 2, 24, 3, 0, tzinfo=UTC))  # holds sr and bo cases


def _strip(r, ids):
    """A record with the version-derived ids mapped and the dealing-range / confluence evidence removed."""
    r = json.loads(json.dumps(r))
    r.pop("seq", None)
    for k in ("candidate", "used_by", "best"):
        if isinstance(r.get(k), str):
            r[k] = ids.get(r[k], r[k])
    if isinstance(r.get("candidate"), dict):
        r["candidate"] = {k: v for k, v in r["candidate"].items() if k not in ("module_version", "params_hash")}
        r["candidate"]["id"] = ids.get(r["candidate"]["id"])
    for k in ("ranked",):
        if k in r:
            r[k] = [ids.get(x, x) for x in r[k]]
    for holder in (r, r.get("proposal") or {}):  # a `held` record embeds the blocked proposal and its evidence
        if "evidence" in holder:
            holder["evidence"] = [e for e in holder["evidence"]
                                  if e["code"] not in ("against.dealing_range", "for.poi_confluence")]
    if r.get("type") == "assessment":
        r.pop("versions")
        r["rank_keys"] = [{**k, "id": ids.get(k["id"], k["id"])} for k in r["rank_keys"]]
        r["risk"] = {ids.get(k, k): v for k, v in r["risk"].items()}
        r["conflicts"] = [{**c, "a": ids.get(c["a"]), "b": ids.get(c["b"])} for c in r["conflicts"]]
        r["clusters"] = [[ids.get(x) for x in c] for c in r["clusters"]]
        r["closed_since_last"] = [{**c, "id": ids.get(c["id"]), "module": c["module"].split("@")[0]}
                                  for c in r["closed_since_last"]]
    return r


@pytest.fixture(scope="module")
def window_runs(real):
    old = _run(real["hist"], real["market"], rp.modules("0.1"), *WINDOW)
    new = _run(real["hist"], real["market"], rp.modules("0.2"), *WINDOW)
    return old, new


def test_0_2_changes_no_decision_level_rank_or_primary_only_the_dealing_range_evidence(window_runs, real):
    (e1, l1), (e2, l2) = window_runs
    key = lambda c: (c.module_id, c.direction, c.anchors)
    old = {key(c): c for c in e1.candidates()}
    new = {key(c): c for c in e2.candidates()}
    assert old.keys() == new.keys() and len(old) > 10  # the same hypotheses, POI primaries included
    ids = {old[k].id: new[k].id for k in old}
    for k in old:
        assert [(h.at, h.state, h.phase, h.reason) for h in old[k].history] == \
            [(h.at, h.state, h.phase, h.reason) for h in new[k].history]
        assert old[k].levels == new[k].levels
    diff = compare_records(l1.records, l2.records, ids)
    assert diff["records"] == 0 and diff["assessments_other"] == 0, diff
    assert diff["assessments"] > 0  # assessments that differ do so only where two candidates tie on every rank key
    #                                 and the version-derived id decides (12_… §19)


def rank_tie_only(a, b) -> bool:
    """Two assessments differ only in the order of candidates that tie on every rank key except the id."""
    strip_id = lambda k: {x: y for x, y in k.items() if x != "id"}
    ka, kb = [strip_id(k) for k in a["rank_keys"]], [strip_id(k) for k in b["rank_keys"]]
    if ka != kb or a["decision"] != b["decision"]:
        return False
    groups = {}
    for k, ida, idb in zip(ka, a["ranked"], b["ranked"]):
        g = groups.setdefault(json.dumps(k, sort_keys=True), [set(), set()])
        g[0].add(ida); g[1].add(idb)
    return all(x == y for x, y in groups.values())


def compare_records(old_records, new_records, ids) -> dict:
    """Old (0.1) against new (0.2) with ids mapped and the corrected evidence removed. Records are compared per instant
    as multisets (candidates are processed in (detected_at, id) order, and ids change with the version)."""
    def bucket(records, mapping):
        out = {}
        for r in records:
            if r["type"] == "module":
                continue
            n = _strip(r, mapping)
            out.setdefault((r["t"], n["type"] == "assessment"), []).append(n)
        return out
    a, b = bucket(old_records, ids), bucket(new_records, {v: v for v in ids.values()})
    stats = {"instants": len(a), "records": 0, "assessments": 0, "assessments_other": 0, "tie_examples": []}
    if a.keys() != b.keys():
        stats["records"] += len(set(a) ^ set(b))
    for k in set(a) & set(b):
        if not k[1]:
            dump = lambda xs: sorted(json.dumps(x, sort_keys=True) for x in xs)
            stats["records"] += dump(a[k]) != dump(b[k])
            continue
        for x, y in zip(a[k], b[k]):
            if x == y:
                continue
            stats["assessments"] += 1
            if rank_tie_only(x, y):
                if len(stats["tie_examples"]) < 3:
                    stats["tie_examples"].append((k[0], x["reasons"], y["reasons"]))
            else:
                stats["assessments_other"] += 1
    return stats


def _classes(ledger, ids):
    """(candidate id mapped through `ids`, time, record type) → the recorded dealing-range classification."""
    out = {}
    for r in ledger.records:
        if r["type"] not in ("candidate", "transition", "stay"):
            continue
        cid = r["candidate"]["id"] if r["type"] == "candidate" else r["candidate"]
        for e in r["evidence"]:
            if e["code"] == "against.dealing_range":
                cls = "none" if e["inputs"].get("range") == "none" else e["inputs"]["position"]
                out.setdefault((ids.get(cid, cid), r["t"], r["type"]), []).append((cls, e["polarity"], e["inputs"]))
    return out


def test_every_corrected_observation_follows_the_frozen_walk_and_both_modules_use_it(window_runs, real):
    (e1, l1), (e2, l2) = window_runs
    key = lambda c: (c.module_id, c.direction, c.anchors)
    new = {key(c): c for c in e2.candidates()}
    ids = {c.id: new[key(c)].id for c in e1.candidates()}
    module_of = {c.id: (c.module_id, c.direction) for c in e2.candidates()}
    old, cur = _classes(l1, ids), _classes(l2, {})
    assert old.keys() == cur.keys()
    changed = set()
    for k, items in cur.items():
        for (cls, polarity, inputs), (old_cls, _, _) in zip(items, old[k]):
            hi, lo = truth_at(real["walk"], datetime.fromisoformat(k[1]))
            if hi is None or lo is None or hi[0] <= lo[0]:
                want = "none"
            else:
                price, mid = D(inputs["price"]), (hi[0] + lo[0]) / 2
                want = "premium" if price > mid else "discount" if price < mid else "equilibrium"
            assert cls == want, (k, cls, want)
            module, direction = module_of[k[0]]
            assert (polarity == "against") == ((want, direction) in (("premium", "long"), ("discount", "short")))
            if cls != old_cls:
                assert cls == "none", (k, old_cls, cls)  # the only failure shape the audit found
                changed.add(module)
    assert changed == {"sweep_reclaim", "breakout_retest"}
    case = new[("breakout_retest", "long", ("8ddda2cb33c53720",))]
    assert cur[(case.id, "2026-02-23T20:45:00+00:00", "stay")][0][1:] == ("neutral", {"range": "none"})  # e4712259416a8b41


def test_the_sr_confluence_item_uses_the_corrected_range(window_runs, real):
    (_, _), (e2, l2) = window_runs
    walk, hist, seen = real["walk"], real["hist"], 0
    for r in l2.records:
        if r["type"] not in ("candidate", "transition", "stay"):
            continue
        for e in r["evidence"]:
            if e["code"] != "for.poi_confluence" or not e["fact_ids"]:
                continue
            z = hist._by_id[e["fact_ids"][0]]
            hi, lo = truth_at(walk, datetime.fromisoformat(r["t"]))
            zmid = (D(z.attributes["top"]) + D(z.attributes["bottom"])) / 2
            want = hi is not None and lo is not None and hi[0] > lo[0] and (
                zmid < (hi[0] + lo[0]) / 2 if z.side == "bull" else zmid > (hi[0] + lo[0]) / 2)
            got = any(i in ("htf_discount", "htf_premium") for i in e["inputs"]["items"].split(","))
            assert got == want, (r["t"], z.id)
            seen += 1
    assert seen


def test_the_versions_wire_the_right_helper():
    assert sr_mod.SweepReclaim.ranger is cm.dealing_range and bo_mod.BreakoutRetest.ranger is cm.dealing_range
    assert sr_mod.SweepReclaim02.ranger is cm.reference_range and bo_mod.BreakoutRetest02.ranger is cm.reference_range
    assert (sr_mod.MANIFEST_02.version, bo_mod.MANIFEST_02.version) == ("sr-0.2", "bo-0.2")
    for a, b in ((sr_mod.MANIFEST, sr_mod.MANIFEST_02), (bo_mod.MANIFEST, bo_mod.MANIFEST_02)):
        assert {k: v for k, v in vars(a).items() if k != "version"} == {k: v for k, v in vars(b).items() if k != "version"}
    assert [type(m).__name__ for m in rp.modules()] == ["SweepReclaim02", "BreakoutRetest02"]
    assert [type(m).__name__ for m in rp.modules("0.1")] == ["SweepReclaim", "BreakoutRetest"]


def test_t1_truncation_and_t3_forming_bar_perturbation_leave_0_2_records_before_the_cut_unchanged(real):
    market, hist = real["market"], real["hist"]
    frm, cut = datetime(2026, 2, 23, 18, 0, tzinfo=UTC), datetime(2026, 2, 23, 22, 6, tzinfo=UTC)  # mid 4H bar
    _, full = _run(hist, market, rp.modules("0.2"), frm, cut)
    src = market.gated_source().all_m1()
    trunc = {t: b for t, b in src.items() if t < cut}
    cut_hist = ReplayHistory(market.calendar.build_series(trunc, cut), trunc, hist_snapshot(), PROVIDERS)
    _, truncated = _run(cut_hist, market, rp.modules("0.2"), frm, cut)
    shift = D("41.00")
    noisy = {t: (b if t < cut else Bar(b.tf, t, b.open + shift, b.high + 2 * shift, b.low - shift, b.close + shift,
                                       b.volume)) for t, b in src.items() if t < cut + timedelta(days=1)}
    moved_hist = ReplayHistory(market.calendar.build_series(noisy, cut + timedelta(days=1)), noisy, hist_snapshot(),
                               PROVIDERS)
    _, moved = _run(moved_hist, market, rp.modules("0.2"), frm, cut)
    strip = lambda led: [{k: v for k, v in r.items() if k != "seq"} for r in led.records]
    assert strip(truncated) == strip(full) == strip(moved)


_SNAP = {}


def hist_snapshot():
    if "s" not in _SNAP:
        from bots.tradegenome_sentinel.context import snapshot as sm
        _SNAP["s"] = sm.load(rp.SNAPSHOT)
    return _SNAP["s"]


# ---- the viewer reads the 0.1 and 0.2 runs side by side ------------------------------------------------------------------

def test_the_viewer_loads_a_0_1_and_a_0_2_run_independently(tmp_path):
    names = {}
    for version, name in (("0.1", "p4_000000000001"), ("0.2", "p4_000000000002")):
        run = tmp_path / name
        run.mkdir()
        e, _, _ = fx.run(fx.e1(), fx.e1_at("04:00"), fx.e1_at("05:30"), mods=rp.modules(version),
                         ledger_path=run / "ledger.jsonl")
        (run / "summary.json").write_text(json.dumps({"versions": e.versions, "period": ["a", "b"],
                                                      "ledger_sha256": hashlib.sha256((run / "ledger.jsonl").read_bytes()).hexdigest()},
                                                     default=str), encoding="utf-8")
        names[version] = name
    facts = "0" * 64
    l1 = cv.CandidateLedger.load(cv.choose_run(facts, tmp_path, names["0.1"]), facts)
    l2 = cv.CandidateLedger.load(cv.choose_run(facts, tmp_path, names["0.2"]), facts)
    assert {m["version"] for m in l1.modules.values()} == {"sr-0.1", "bo-0.1"}
    assert {m["version"] for m in l2.modules.values()} == {"sr-0.2", "bo-0.2"}
    assert not set(l1.candidates) & set(l2.candidates)  # version-derived ids: verdicts never carry over by accident
    assert len(l1.candidates) == len(l2.candidates)
    assert [r["run"] for r in cv.run_info(tmp_path)][-2:] in ([names["0.2"], names["0.1"]], [names["0.1"], names["0.2"]])
    with pytest.raises(cv.CandidateLedgerError, match="No P4 run named"):
        cv.choose_run(facts, tmp_path, "p4_ffffffffffff")
    with pytest.raises(cv.CandidateLedgerError, match="No P4 run named"):
        cv.choose_run(facts, tmp_path, "../research")


@pytest.mark.skipif(not (OLD_RUN / "ledger.jsonl").exists(), reason="the historical run is not on this machine")
def test_the_historical_0_1_run_is_untouched():
    s = json.loads((OLD_RUN / "summary.json").read_text(encoding="utf-8"))
    assert hashlib.sha256((OLD_RUN / "ledger.jsonl").read_bytes()).hexdigest() == s["ledger_sha256"] == \
        "5c886295d56ecc9f27c7ece7c7d075862fda107b6d397236e7e34e77a74cbafe"
    assert sorted(s["versions"]["modules"]) == ["breakout_retest@bo-0.1", "sweep_reclaim@sr-0.1"]
