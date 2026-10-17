"""ST-3 / BT-3 independent module oracle (19_ST3_BT3_MODULE_ORACLE.md): independence, hand-computed rules,
cross-checks against facts the oracle did not produce, sensitivity to one-rule changes, determinism, truncation
and the published report. Real-data tests skip when the gitignored ledger or the 1M cache is not on this machine.
"""
from __future__ import annotations

import ast
import hashlib
import json
import sys
from decimal import Decimal
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.research.oracle_st3 import calendar as cal
from bots.tradegenome_sentinel.research.oracle_st3 import derived as dv
from bots.tradegenome_sentinel.research.oracle_st3 import engine as en
from bots.tradegenome_sentinel.research.oracle_st3 import inputs as io
from bots.tradegenome_sentinel.research.oracle_st3 import ledger as lg
from bots.tradegenome_sentinel.research.oracle_st3 import run as rn
from bots.tradegenome_sentinel.research.oracle_st3 import series as se
from bots.tradegenome_sentinel.research.oracle_st3.inputs import M1

PKG = Path(rn.__file__).resolve().parent
P = cal.parse


# ------------------------------------------------------------------------------------------- independence

def test_the_oracle_imports_only_the_standard_library_and_itself():
    allowed = set(sys.stdlib_module_names)
    for path in PKG.glob("*.py"):
        tree = ast.parse(path.read_text(encoding="utf-8"))
        for node in ast.walk(tree):
            if isinstance(node, ast.Import):
                names = [a.name for a in node.names]
            elif isinstance(node, ast.ImportFrom):
                if node.level:  # relative: inside the oracle package
                    continue
                names = [node.module]
            else:
                continue
            for name in names:
                assert name.split(".")[0] in allowed, (path.name, name)


# ------------------------------------------------------------------------------------------- calendar

@pytest.mark.parametrize("ny, closed", [
    ("2026-03-06T16:59:00-05:00", None),          # Friday 16:59 NY (EST)
    ("2026-03-06T17:00:00-05:00", "weekend"),
    ("2026-03-08T17:59:00-04:00", "weekend"),     # Sunday 17:59 (EDT from 03-08)
    ("2026-03-08T18:00:00-04:00", None),
    ("2026-03-10T17:00:00-04:00", "daily_break"),
    ("2026-03-10T17:59:00-04:00", "daily_break"),
    ("2026-03-10T18:00:00-04:00", None),
    ("2026-04-02T18:00:00-04:00", "closed_day"),  # lq-0.3: Good Friday's trading day
    ("2026-04-03T16:59:00-04:00", "closed_day"),
])
def test_lq02_lq03_closed_windows_are_half_open_by_minute_open(ny, closed):
    assert cal.closed(P(ny)) == closed


def test_trading_day_and_previous_trading_day_skip_the_closed_day():
    assert cal.trading_day(P("2026-03-08T22:00:00+00:00")).isoformat() == "2026-03-09"  # Sun 18:00 EDT → Monday
    assert cal.previous_trading_day(cal.trading_day(P("2026-04-06T14:00:00+00:00"))).isoformat() == "2026-04-02"


# ------------------------------------------------------------------------------------------- series

def _bars(start, n, price=Decimal("100")):
    return {start + k: M1(price, price + 1, price - 1, price) for k in range(n)}


def test_session_series_omits_closed_buckets_and_keeps_mixed_4h_buckets():
    fri = P("2026-03-06T20:00:00+00:00")   # 15:00 EST: the 4H bucket 20:00–24:00 UTC holds the 17:00 NY close
    m1 = _bars(fri, 240)
    s4 = se.build(m1, "4H", fri, fri + 240)
    assert len(s4.opens) == 1 and s4.valid == [True]
    del m1[fri + 200]                      # a closed minute missing inside the mixed bucket → invalid entry
    assert se.build(m1, "4H", fri, fri + 240).valid == [False]
    sat = P("2026-03-07T12:00:00+00:00")   # wholly inside the weekend: omitted, not invalid
    assert se.build({}, "15M", sat, sat + 60).opens == []


def test_a_missing_open_market_minute_is_an_invalid_entry_that_ends_the_run():
    t0 = P("2026-03-10T14:00:00+00:00")
    m1 = _bars(t0, 30)
    del m1[t0 + 7]
    s = se.build(m1, "3M", t0, t0 + 30)
    assert s.valid == [True, True, False, True, True, True, True, True, True, True]
    assert s.run[:4] == [0, 0, -1, 1]


# ------------------------------------------------------------------------------------------- indicators

def _series(rows, tf="15M", start=P("2026-03-10T14:00:00+00:00")):
    n = se.TFS[tf]
    s = se.Series(tf, n)
    for k, (o, h, l, c) in enumerate(rows):
        s.opens.append(start + k * n); s.closes.append(start + (k + 1) * n)
        s.o.append(Decimal(o)); s.h.append(Decimal(h)); s.l.append(Decimal(l)); s.c.append(Decimal(c))
        s.valid.append(True); s.run.append(0)
    return s


def test_wilder_atr_first_value_at_the_15th_entry_then_smoothed():
    rows = [("10", "11", "9", "10")] * 15 + [("10", "16", "10", "10")]
    a = dv.atr(_series(rows))
    assert a[13] is None and a[14] == Decimal(2)           # 14 true ranges of 2
    assert a[15] == dv.CTX.divide(Decimal(2) * 13 + 6, 14)  # (13·2 + 6) / 14


def test_ema5_is_sma_seeded_and_strict_alpha():
    rows = [(str(c), str(c), str(c), str(c)) for c in (1, 2, 3, 4, 5, 11)]
    e, pos = dv.ema5(_series(rows))
    assert e[3] is None and e[4] == Decimal(3) and pos[5] == 6
    assert abs(e[5] - dv.CTX.divide(17, 3)) < Decimal("1e-50")    # 3 + (11 − 3) / 3


def test_structure_is_a_state_set_with_consumed_references():
    #   swing high at 2 (confirmed at 4), swing low at 6 (confirmed at 8), up break at 9, second high, second break
    highs = [10, 11, 15, 12, 11, 10, 9, 10, 11, 16, 17, 20, 18, 17, 21]
    lows = [h - 3 for h in highs]
    lows[6] = 4
    rows = [(str(h - 1), str(h), str(l), str(h - 1 if k != 9 else 16)) for k, (h, l) in enumerate(zip(highs, lows))]
    rows[14] = ("20", "21", "18", "21")
    s = _series(rows)
    sw = dv.swings(s)
    assert [(x.side, x.pivot) for x in sw if x.side == "high"][:2] == [("high", 2), ("high", 11)]
    st = dv.structure(s, sw)
    ups = [e for e in st.events if e.kind == "up"]
    assert ups[0].bar == 9 and ups[0].ref.pivot == 2
    assert st.state_after[9] == frozenset({"BULLISH", "TRANSITION_UP"})
    assert st.refs_after[9][0] is None                       # the broken reference is consumed
    assert ups[1].bar == 14 and ups[1].ref.pivot == 11
    assert st.state_after[14] == frozenset({"BULLISH"})


def test_fvg_needs_the_atr_known_when_its_first_bar_opens():
    flat = [("100", "101", "99", "100")] * 16
    gap = [("100", "100.5", "99.5", "100"), ("100", "104", "100", "104"), ("104", "105", "101", "104.5")]
    s = _series(flat + gap)
    a = dv.atr(s)
    z = dv.fvgs(s, a)
    assert len(z) == 1 and z[0].side == "bull" and (z[0].bottom, z[0].top) == (Decimal("100.5"), Decimal("101"))
    assert z[0].confirmed_at == s.closes[18]


def test_lifetime_counts_open_market_minutes_across_the_daily_break():
    class M:
        open_minutes = [m for m in range(P("2026-03-10T19:00:00+00:00"), P("2026-03-10T23:30:00+00:00"))
                        if cal.closed(m) is None]
    assert cal.iso(en.Market.om_boundary(M, P("2026-03-10T19:00:00+00:00"), 60)) == "2026-03-10T20:00:00+00:00"
    # 19:00 → 21:00 is 120 open minutes; the 21:00–22:00 UTC break (EDT) is skipped
    assert cal.iso(en.Market.om_boundary(M, P("2026-03-10T19:00:00+00:00"), 150)) == "2026-03-10T22:30:00+00:00"


# ------------------------------------------------------------------------------------------- real data

real = pytest.mark.skipif(not (io.LEDGER.exists() and io.CACHE_1M.exists()),
                          reason="the authoritative ledger or the 1M cache is not on this machine")


@pytest.fixture(scope="module")
def market():
    mk, stats = rn.prepare()
    return mk, stats


@pytest.fixture(scope="module")
def ledger():
    assert io.sha256(io.LEDGER) == io.LEDGER_SHA256
    return lg.load(io.LEDGER)


@real
def test_inputs_identity_and_the_development_clock(market):
    mk, stats = market
    ident = io.identity()
    assert ident["cache_matches_snapshot_identity"] and ident["facts_sha256_matches_run"]
    assert ident["ledger_matches_authoritative"]
    assert len(mk.instants) == 40412
    assert stats["conflicting"] == stats["inconsistent"] == stats["misaligned"] == 0
    assert all(all(s.valid) for s in mk.s.values())        # no reset in history or development


@real
def test_oracle_swings_and_zones_reproduce_every_1h_4h_snapshot_fact(market):
    """An independent check of the oracle's ATR, swing, structure, FVG and OB code: it rebuilds the lq-0.5 facts it
    otherwise only reads."""
    mk, _ = market
    for tf in ("1H", "4H"):
        s = mk.s[tf]
        mine = {("buy_side" if x.side == "high" else "sell_side", s.closes[x.confirmed], x.price)
                for x in mk.d.swings[tf]}
        facts = {(f.side, f.confirmed_at, f.price) for f in mk.facts if f.kind == "liq.level" and f.tf == tf}
        assert mine == facts
        fv = dv.fvgs(s, mk.d.atr[tf])
        for kind, zs in (("fvg", fv), ("ob", dv.order_blocks(s, mk.d.structure[tf], fv))):
            mine = {(z.side, z.confirmed_at, z.top, z.bottom) for z in zs}
            facts = {(f.side, f.confirmed_at, f.top, f.bottom) for f in mk.facts if f.kind == kind and f.tf == tf}
            assert mine == facts, (tf, kind)


@real
def test_derived_context_is_truncation_invariant(market):
    mk, _ = market
    cut = P("2026-04-01T10:00:00+00:00")
    m1, _ = io.load_m1(end=cut)
    part = dv.build(se.build_all(m1, io.HISTORY_START, cut))
    for tf in ("3M", "5M", "15M"):
        n = len(part.series[tf].opens)
        assert part.atr[tf] == mk.d.atr[tf][:n]
        assert part.structure[tf].events == [e for e in mk.d.structure[tf].events if e.at <= cut]
    assert part.fvg["3M"] == [z for z in mk.d.fvg["3M"] if z.confirmed_at <= cut]
    assert part.ob["3M"] == [z for z in mk.d.ob["3M"] if z.confirmed_at <= cut]


LIMIT = 6000  # 2026-02-18 18:33 → early March: SETUPs, holds, risk stays and every window type occur


def _run(market, ledger, limit=LIMIT):
    mk, _ = market
    tally = rn.Tally()
    rn.simulate(mk, ledger, tally, limit=limit)
    return tally


@real
def test_unmodified_oracle_agrees_on_the_sample_except_named_causes(market, ledger):
    tally = _run(market, ledger)
    unexplained = [f for f in tally.findings if f["verdict"] == "DISCREPANCY" and f["unit"] == "candidate_instant"
                   and "cause D" not in f["why"]]
    assert not unexplained
    assert tally.counts[("decision", "PASS")] == LIMIT
    assert not any(v == "DISCREPANCY" for (u, v) in tally.counts if u.startswith("levels"))


@real
@pytest.mark.parametrize("name, value", [("S3_WINDOW", 7), ("TRIGGER", 9), ("MIN_RR", Decimal("1.4")),
                                         ("BUF_FLOOR", Decimal("0.25")), ("CONFLUENCE", 45)])
def test_sensitivity_a_one_rule_change_is_detected(market, ledger, monkeypatch, name, value):
    monkeypatch.setattr(en, name, value)
    tally = _run(market, ledger)
    bad = [f for f in tally.findings if f["verdict"] == "DISCREPANCY" and "cause D" not in f["why"]]
    assert bad or any(v == "DISCREPANCY" and u.startswith("levels") for (u, v) in tally.counts), name


@real
def test_determinism_two_runs_give_identical_verdicts(market, ledger):
    a, b = _run(market, ledger, 2500), _run(market, ledger, 2500)
    assert a.counts == b.counts and a.findings == b.findings


REPORT = rn.OUT / "report.json"


@pytest.mark.skipif(not REPORT.exists(), reason="the oracle run is not built here")
def test_published_report_is_tied_to_its_inputs_and_this_code():
    rep = json.loads(REPORT.read_text(encoding="utf-8"))
    assert rep["inputs"]["ledger_sha256"] == io.LEDGER_SHA256
    assert rep["code_sha256"] == rn.code_identity()
    assert rep["counts"]["decision"] == {"PASS": 40412}
    assert rep["setups"]["documents_only_vs_ledger"]["same"] == 45
    assert not rep["setups"]["documents_only_vs_ledger"]["oracle_only"]
    assert not rep["setups"]["documents_only_vs_ledger"]["ledger_only"]
    findings = (rn.OUT / "findings.jsonl").read_text(encoding="utf-8").splitlines()
    non_pass = sum(n for unit, v in rep["counts"].items() for k, n in v.items() if k != "PASS")
    assert len(findings) <= non_pass
    disc = [json.loads(x) for x in findings if json.loads(x)["verdict"] == "DISCREPANCY"]
    assert all("D1_" in d["why"] or "D2" in d["why"] for d in disc)
